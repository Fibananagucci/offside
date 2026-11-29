"""Independent inspection of prepared legacy copies or actual HTTP response files."""
import hashlib
import io
import json
import sys
from pathlib import Path
from PIL import Image, ImageOps, ImageCms
from pypdf import PdfReader

ROOT = Path(__file__).resolve().parents[1]
PRIVATE = ROOT/'.local/private-media'
checks = []


def check(ok, label):
    if not ok: raise AssertionError(label)
    checks.append(label)


def inspect(path, before=None):
    if path.suffix.lower() == '.pdf':
        p = PdfReader(path)
        check(not p.metadata, 'PDF Info absent: '+path.name)
        check('/Metadata' not in p.trailer['/Root'], 'PDF XMP absent: '+path.name)
        if before:
            old = PdfReader(before)
            check(len(p.pages) == len(old.pages) and [x.extract_text() for x in p.pages] == [x.extract_text() for x in old.pages], 'PDF pages/searchable text preserved: '+path.name)
            links = lambda doc: [[str(a.get_object().get('/A', {}).get('/URI','')) for a in page.get('/Annots', [])] for page in doc.pages]
            check(links(p) == links(old), 'PDF hyperlink destinations retained: '+path.name)
    else:
        with Image.open(path) as im:
            im.load()
            check(not im.getexif() and not any(k in im.info for k in ('xmp','exif','icc_profile','comment','Author','XML:com.adobe.xmp')), 'Image metadata absent: '+path.name)
            if before:
                with Image.open(before) as old:
                    normalized = ImageOps.exif_transpose(old)
                    if old.info.get('icc_profile'):
                        normalized = ImageCms.profileToProfile(normalized.convert('RGB'), ImageCms.ImageCmsProfile(io.BytesIO(old.info['icc_profile'])), ImageCms.createProfile('sRGB'), outputMode='RGB')
                    check(im.size == normalized.size and im.convert('RGBA').tobytes() == normalized.convert('RGBA').tobytes(), 'Library image pixels identical: '+path.name)


mode = sys.argv[1] if len(sys.argv)>1 else 'legacy'
if mode == 'legacy':
    report = json.loads((ROOT/'.local/media-clean-prepared.json').read_text())
    for item in report['records']:
        source = PRIVATE/item['path']
        check(hashlib.sha256(source.read_bytes()).hexdigest() == item['source_sha256'], 'Legacy source unchanged: '+source.name)
        if item['state'] == 'needs-processing-or-review': continue
        ext = source.suffix.lower(); receipt_path = PRIVATE/'.offside-clean-v1'/(item['source_sha256']+ext+'.json')
        clean = receipt_path.with_suffix('')
        check(hashlib.sha256(clean.read_bytes()).hexdigest() == item['output_sha256'], 'Prepared clean checksum valid: '+source.name)
        inspect(clean, source)
    check(report['cms_and_snapshots_unchanged'] and report['sources_untouched'], 'CMS and frozen snapshots unchanged by library preparation')
else:
    report = json.loads((ROOT/'.local/media-clean-integration.json').read_text())
    for path in report['served']:
        p = Path(path); check(b'OFFSIDE_PRIVATE_METADATA_CANARY_20261112' not in p.read_bytes(), 'No canary in actual HTTP response: '+p.name); inspect(p)
out = {'status':'passed','mode':mode,'checks':checks}
(ROOT/('.local/media-clean-'+mode+'-verification.json')).write_text(json.dumps(out,indent=2))
print(mode, 'checks:',len(checks),'passed')
