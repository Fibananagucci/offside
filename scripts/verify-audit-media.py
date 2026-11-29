"""Independent parsing of actual public HTTP bytes saved by verify-audit-media.php."""
import json
from pathlib import Path
from PIL import Image
import pikepdf
from pypdf import PdfReader

ROOT = Path(__file__).resolve().parents[1]
report = json.loads((ROOT / '.local/audit/media-http.json').read_text())
if report['status'] != 'passed':
    raise ValueError('Successful actual HTTP collection required')
checks = []
for name in report['served']:
    path = Path(name)
    if path.suffix.lower() == '.pdf':
        with pikepdf.open(path, attempt_recovery=False) as pdf:
            assert not pdf.docinfo
            assert '/Metadata' not in pdf.Root
            for obj in pdf.objects:
                if isinstance(obj, pikepdf.Dictionary):
                    assert '/Metadata' not in obj
                    assert obj.get('/Type') != '/Metadata'
        text = ''.join(page.extract_text() or '' for page in PdfReader(path).pages)
        assert text.strip()
        checks.append('PDF document/nested XMP absent; searchable text retained')
    else:
        with Image.open(path) as image:
            image.load()
            assert not image.getexif()
            assert not any(key in image.info for key in ('exif', 'xmp', 'icc_profile', 'comment', 'Author', 'XML:com.adobe.xmp'))
        checks.append('HTTP image decodes without EXIF/GPS/XMP/profile/comments')
out = {'status': 'passed', 'actual_http_files': len(report['served']), 'checks': checks,
       'limits': 'sample inspection, not content redaction or antivirus'}
(ROOT / '.local/audit/media-independent.json').write_text(json.dumps(out, indent=2), encoding='utf-8')
print(json.dumps(out))
