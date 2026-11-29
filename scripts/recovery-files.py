"""Private directory snapshots; paths and SHA256 are integrity checks, not signatures."""
import hashlib
import json
import os
import shutil
import subprocess
import sys
from datetime import datetime, timezone
from pathlib import Path, PurePosixPath


def python_layout(runtime):
    tag = f'python{sys.version_info.major}{sys.version_info.minor}'
    if (runtime / (tag + '.zip')).is_file() and (runtime / (tag + '._pth')).is_file():
        return 'windows-embeddable'
    return 'windows-venv'


def sha(path):
    h=hashlib.sha256()
    with path.open('rb') as f:
        for b in iter(lambda:f.read(1024*1024),b''): h.update(b)
    return h.hexdigest()


def regular_files(root):
    result=[]
    for directory, dirs, files in os.walk(root):
        for name in dirs+files:
            p=Path(directory)/name
            if p.is_symlink() or p.is_junction(): raise ValueError('Reparse point is not a supported backup input: '+str(p))
        result.extend(Path(directory)/name for name in files)
    return sorted(result)


def verify(root, prepared=False):
    if (root/'INVALID').exists(): raise ValueError('Backup rejected by an actual restore test')
    manifest=root/'manifest.json'
    if not manifest.is_file(): raise ValueError('Missing manifest')
    data=json.loads(manifest.read_text(encoding='utf-8-sig'))
    if data.get('format') != 'offside-recovery-v1': raise ValueError('Unsupported backup format')
    if not prepared and (data.get('status')!='complete' or not (root/'COMPLETE').is_file() or (root/'COMPLETE').read_text().strip()!=sha(manifest)):
        raise ValueError('Incomplete backup or manifest checksum mismatch')
    expected=set()
    for row in data['files']:
        rel=PurePosixPath(row['path'])
        if rel.is_absolute() or '..' in rel.parts or not rel.parts or rel.parts[0]!='payload' or ':' in str(rel): raise ValueError('Unsafe manifest path')
        name=str(rel)
        if name in expected: raise ValueError('Duplicate manifest path')
        expected.add(name)
    actual={p.relative_to(root).as_posix() for p in regular_files(root/'payload')}
    if actual!=expected: raise ValueError('Missing or unexpected payload files')
    for row in data['files']:
        p=root/row['path']
        if p.stat().st_size!=row['bytes'] or sha(p)!=row['sha256']: raise ValueError('Checksum mismatch: '+row['path'])
    required={'payload/database.sql','payload/snapshot.json','payload/project/Offside.pdf','payload/project/scripts/router.php','payload/wordpress/wp-config.php','payload/config/credentials.json','payload/config/php.ini','payload/php/php.exe','payload/mariadb/bin/mariadbd.exe','payload/python-runtime/python.exe'}
    storage = data.get('mfa_key_storage')
    if storage == 'private-config-v1':
        required.update({'payload/config/mfa-key/encryption.key', 'payload/project/scripts/mfa-key-bootstrap.php',
                         'payload/project/scripts/mfa-key-readonly.php'})
    elif storage not in (None, 'native-db'):
        raise ValueError('Unknown MFA key storage mode')
    if not required.issubset(expected) or not any(x.startswith('payload/private-media/.offside-clean-v1/') for x in expected): raise ValueError('Required recovery component missing')
    return data


def pack(root, project, maria_directory):
    payload=root/'payload'; sources={}
    snap=json.loads((payload/'snapshot.json').read_text())
    def copy(src,dst):
        if src.is_symlink() or src.is_junction(): raise ValueError('Symlink/junction input rejected')
        dst.parent.mkdir(parents=True,exist_ok=True)
        old=sha(src); shutil.copyfile(src,dst)
        if sha(dst)!=old: raise ValueError('Copy checksum mismatch')
        sources[str(src)]=old
    def tree(src,dst,exclude=None):
        for f in regular_files(src):
            rel=f.relative_to(src)
            if exclude and exclude(rel): continue
            copy(f,dst/rel)
    names=subprocess.check_output(['git','-C',str(project),'ls-files','--cached','--others','--exclude-standard','-z']).decode().split('\0')
    for name in sorted(set(x for x in names if x)):
        rel=PurePosixPath(name)
        if rel.is_absolute() or '..' in rel.parts or any(x in rel.parts for x in ('.local','.git','.agents','.codex','.aws')): raise ValueError('Unsafe project input')
        if (project/name).is_file(): copy(project/name,payload/'project'/name)
    local=project/'.local'
    if not (local / maria_directory).is_dir() or Path(maria_directory).name != maria_directory:
        raise ValueError('Invalid project MariaDB directory')
    for src,dst in [('wordpress','wordpress'),('private-media','private-media'),('php','php'),(maria_directory,'mariadb')]:
        tree(local/src,payload/dst,lambda p: '__pycache__' in p.parts or (src=='wordpress' and p.parts[:2] in (('wp-content','cache'),('wp-content','upgrade'))))
    for name in ('credentials.json','editorial-accounts.json','design-demo.json','design-retired-access.json','php.ini','mariadb.ini','db-admin.ini','mfa/fixtures.json'):
        if (local/name).is_file(): copy(local/name,payload/'config'/name)
    if snap.get('mfa_key_storage') == 'private-config-v1':
        key = local/'mfa-key'
        if key.is_symlink() or key.is_junction():
            raise ValueError('Linked MFA key directory rejected')
        copy(key/'encryption.key', payload/'config/mfa-key/encryption.key')
    runtime = Path(sys.executable).resolve().parent
    layout = python_layout(runtime)
    if layout == 'windows-embeddable':
        if not sys.flags.isolated or runtime != Path(sys.prefix).resolve():
            raise ValueError('Expected the isolated embedded Python that serves uploads')
        tree(runtime, payload/'python-runtime', lambda p: '__pycache__' in p.parts)
    else:
        base=Path(sys.base_prefix)
        for f in base.iterdir():
            if f.is_file() and (f.suffix.lower() in ('.exe','.dll') or f.name.lower().startswith('license')): copy(f,payload/'python-runtime'/f.name)
        tree(base/'DLLs',payload/'python-runtime/DLLs')
        tree(base/'Lib',payload/'python-runtime/Lib',lambda p:'site-packages' in p.parts or '__pycache__' in p.parts)
        tree(Path(sys.prefix)/'Lib/site-packages',payload/'python-runtime/Lib/site-packages',lambda p:'__pycache__' in p.parts)
    # Preserve project history without local tool checkpoints or other private refs.
    subprocess.run(['git','-C',str(project),'bundle','create',str(payload/'repository.bundle'),'HEAD','--branches','--tags'],check=True,capture_output=True)
    for source,digest in sources.items():
        if sha(Path(source))!=digest: raise ValueError('Source changed during backup: '+str(source))
    import PIL, pikepdf
    data={'format':'offside-recovery-v1','status':'prepared','created_utc':datetime.now(timezone.utc).isoformat(),'source':{'project':str(project),'origin':snap['origin'],'media_root':snap['media_root']},'git_commit':subprocess.check_output(['git','-C',str(project),'rev-parse','HEAD']).decode().strip(),'git_dirty':bool(subprocess.check_output(['git','-C',str(project),'status','--porcelain']).strip()),'versions':dict(snap['versions'],python=sys.version.split()[0],pillow=PIL.__version__,pikepdf=pikepdf.__version__),'consistency':'web maintenance + drained single PHP worker + MariaDB FTWRL + source/copy checksums','files':[]}
    for f in regular_files(payload): data['files'].append({'path':f.relative_to(root).as_posix(),'bytes':f.stat().st_size,'sha256':sha(f)})
    from importlib.metadata import distributions
    data['python_layout']=layout
    data['mfa_key_storage']=snap.get('mfa_key_storage')
    data['python_packages']={d.metadata['Name']:d.version for d in distributions()}
    data['plugins']=snap['plugins']; data['themes']=snap['themes']
    (root/'manifest.json').write_text(json.dumps(data,indent=2),encoding='utf-8')
    print('Prepared files:',len(data['files']))


def main():
    mode=sys.argv[1]; root=Path(sys.argv[2]).resolve()
    if mode=='pack': pack(root,Path(sys.argv[3]).resolve(),sys.argv[4])
    elif mode=='finalize':
        data=verify(root,prepared=True); data['status']='complete'
        (root/'manifest.json').write_text(json.dumps(data,indent=2),encoding='utf-8'); (root/'COMPLETE').write_text(sha(root/'manifest.json')+'\n'); verify(root)
        print('Integrity verified; complete files:',len(data['files']))
    elif mode=='verify':
        data=verify(root); print('PASS: complete backup;',len(data['files']),'checksummed files; commit',data['git_commit'][:7])
    elif mode=='runtime':
        import PIL, pikepdf
        from lxml import etree
        runtime=(root/'.local/python-runtime').resolve()
        if (Path(sys.prefix).resolve()!=runtime or not sys.flags.isolated
            or any(not Path(module.__file__).resolve().is_relative_to(runtime) for module in (PIL,pikepdf,etree))
            or (len(sys.argv)>3 and sys.version.split()[0]!=sys.argv[3])):
            raise ValueError('Restored Python dependencies are not isolated')
        print('Restored isolated Python/Pillow/pikepdf:',sys.version.split()[0],PIL.__version__,pikepdf.__version__)
    else: raise ValueError('Unknown operation')


if __name__=='__main__':
    try: main()
    except Exception as exc: print('RECOVERY ERROR:',str(exc),file=sys.stderr); raise SystemExit(1)
