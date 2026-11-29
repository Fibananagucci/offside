"""Pinned official ZIP, official per-file manifest and optional installed tree."""
import argparse
import hashlib
import json
from pathlib import Path, PurePosixPath
from zipfile import ZipFile

ROOT = Path(__file__).resolve().parents[1]


def main():
    p = argparse.ArgumentParser()
    p.add_argument('--root', type=Path)
    p.add_argument('--report', type=Path)
    args = p.parse_args()
    lock = json.loads((ROOT / 'config/polylang-package.json').read_text())
    archive = ROOT / f'.local/downloads/polylang.{lock["version"]}.zip'
    manifest = json.loads((ROOT / f'.local/dep-01/checksums-{lock["version"]}.json').read_text())
    if hashlib.sha256(archive.read_bytes()).hexdigest() != lock['sha256']:
        raise ValueError('Pinned ZIP checksum mismatch')
    if manifest.get('plugin') != lock['slug'] or manifest.get('version') != lock['version']:
        raise ValueError('Official manifest identity mismatch')
    expected = manifest['files']
    if len(expected) != lock['files']:
        raise ValueError('Unexpected official file count')
    with ZipFile(archive) as z:
        entries = {}
        for entry in z.infolist():
            path = PurePosixPath(entry.filename)
            if path.is_absolute() or '..' in path.parts or not path.parts or path.parts[0] != 'polylang':
                raise ValueError('Unsafe package member')
            if entry.is_dir():
                continue
            rel = path.relative_to('polylang').as_posix()
            if rel in entries or (entry.external_attr >> 16) & 0o170000 == 0o120000:
                raise ValueError('Duplicate or symlink package member')
            entries[rel] = hashlib.sha256(z.read(entry)).hexdigest()
        if set(entries) != set(expected) or any(entries[n] != e['sha256'] for n, e in expected.items()):
            raise ValueError('ZIP files do not match official checksums')
    if args.root:
        base = args.root.resolve() / '.local/wordpress/wp-content/plugins/polylang'
        actual = {p.relative_to(base).as_posix(): hashlib.sha256(p.read_bytes()).hexdigest()
                  for p in base.rglob('*') if p.is_file()}
        if actual != entries:
            raise ValueError('Installed tree differs from verified official ZIP')
    report = {'status': 'passed', 'version': lock['version'], 'sha256': lock['sha256'],
              'official_files': len(entries), 'installed_checked': bool(args.root),
              'limits': 'package integrity, not proof of absence of all vulnerabilities'}
    if args.report:
        args.report.parent.mkdir(parents=True, exist_ok=True)
        args.report.write_text(json.dumps(report, indent=2), encoding='utf-8')
    print(json.dumps(report))


if __name__ == '__main__':
    main()
