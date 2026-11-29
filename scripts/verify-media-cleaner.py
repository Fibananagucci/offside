"""Actual file/decoder tests, not a browser or a malicious-content audit."""
import hashlib
import io
import json
import subprocess
import sys
import zlib
from pathlib import Path

import pikepdf
from PIL import Image, ImageChops, ImageCms, PngImagePlugin
from reportlab.pdfgen import canvas
from pypdf import PdfReader

ROOT = Path(__file__).resolve().parents[1]
DIR = ROOT / '.local' / 'clean-fixtures'
WORKER = ROOT / 'wp-content/plugins/offside-core/tools/media-clean.py'
DIR.mkdir(parents=True, exist_ok=True)
TOKEN = 'OFFSIDE_PRIVATE_METADATA_CANARY_20261112'
checks = []


def check(condition, label):
    if not condition:
        raise AssertionError(label)
    checks.append(label)
    print('PASS:', label)


def clean(path, ext=None, accepted=True):
    out = path.with_name(path.stem + '-clean' + path.suffix)
    result = subprocess.run([sys.executable, str(WORKER), str(path), str(out), ext or path.suffix], capture_output=True, text=True, timeout=50)
    response = json.loads(result.stdout)
    check(response['ok'] == accepted and (result.returncode == 0) == accepted, 'Worker decision: ' + path.name)
    if accepted:
        check(TOKEN.encode() not in out.read_bytes(), 'No original metadata token in bytes: ' + path.name)
    else:
        check(not out.exists(), 'Failure leaves no output: ' + path.name)
    return out


def main():
    im = Image.new('RGB', (160, 96), (20, 80, 130))
    for x in range(80):
        for y in range(45):
            im.putpixel((x, y), (210, 110, 30))
    exif = Image.Exif(); exif[315] = TOKEN; exif[270] = TOKEN; exif[274] = 1
    exif[34853] = {1: 'N', 2: (10, 20, 30), 3: 'E', 4: (40, 50, 0)}
    png = DIR/'metadata.png'; info = PngImagePlugin.PngInfo(); info.add_text('Author', TOKEN); info.add_itxt('XML:com.adobe.xmp', TOKEN); info.add_text('Comment', TOKEN, zip=True)
    im.save(png, pnginfo=info, exif=exif)
    im.resize((3200, 1800)).save(DIR/'metadata-large.png', pnginfo=info, exif=exif)
    out = clean(png)
    with Image.open(out) as result:
        check(not result.getexif() and not result.info, 'PNG EXIF/GPS/text/XMP removed')
        check(ImageChops.difference(im, result).getbbox() is None, 'PNG pixels identical')
    jpg = DIR/'metadata.jpg'; im.save(jpg, quality=95, exif=exif, comment=TOKEN)
    data = jpg.read_bytes(); extra = TOKEN.encode()
    jpg.write_bytes(data[:2] + b'\xff\xed' + (len(extra)+2).to_bytes(2, 'big') + extra + b'\xff\xe1' + (len(extra)+2).to_bytes(2, 'big') + extra + data[2:] + TOKEN.encode())
    out = clean(jpg)
    with Image.open(jpg) as before, Image.open(out) as after:
        check(not after.getexif() and not after.info, 'JPEG EXIF/GPS/IPTC/XMP/COM/trailing removed')
        check(ImageChops.difference(before, after).getbbox() is None, 'JPEG entropy/pixels unchanged without transform')
    orientation = DIR/'rotated.jpg'; exif[274] = 6; im.save(orientation, quality=95, exif=exif)
    out = clean(orientation)
    with Image.open(out) as after:
        check(after.size == (96, 160) and not after.getexif(), 'EXIF orientation applied before removing EXIF')
        check(after.getpixel((80, 30))[0] > 180 and after.getpixel((20, 120))[2] > 100, 'Oriented image has correct coloured regions')
    icc = ImageCms.ImageCmsProfile(ImageCms.createProfile('sRGB')).tobytes()
    colour = DIR/'profile.png'; im.save(colour, icc_profile=icc)
    out = clean(colour)
    with Image.open(out) as after:
        check('icc_profile' not in after.info and ImageChops.difference(im, after).getbbox() is None, 'Colour normalized to sRGB with profile metadata removed')
    webp = DIR/'metadata.webp'; im.save(webp, lossless=True, exif=exif, xmp=TOKEN.encode())
    out = clean(webp)
    with Image.open(out) as after:
        check(not after.getexif() and 'xmp' not in after.info and after.size == (96,160), 'WebP EXIF/XMP removed, orientation retained visually')
    pdf = DIR/'metadata.pdf'; c = canvas.Canvas(str(pdf)); c.setAuthor(TOKEN); c.setCreator(TOKEN); c.setTitle(TOKEN)
    c.drawString(50, 740, 'OFFSIDE SEARCHABLE PUBLIC TEXT'); c.linkURL('https://example.org/offside-link', (50,700,280,720)); c.drawImage(str(jpg),50,500,160,96); c.save()
    with pikepdf.open(pdf) as p:
        p.Root.Metadata = p.make_stream(b'<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:description>' + TOKEN.encode() + b'</dc:description></rdf:Description></rdf:RDF></x:xmpmeta>')
        p.pages[0].obj.Metadata = p.make_stream(TOKEN.encode())
        p.pages[0].Annots[0]['/T'] = TOKEN; p.pages[0].Annots[0]['/M'] = TOKEN
        p.save(DIR/'pdf-staged.pdf', fix_metadata_version=False)
    pdf.write_bytes((DIR/'pdf-staged.pdf').read_bytes()); out = clean(pdf)
    with pikepdf.open(out) as after:
        check(not after.docinfo and '/Metadata' not in after.Root and '/Metadata' not in after.pages[0].obj, 'PDF document Info and nested XMP absent')
        check(str(after.pages[0].Annots[0].A.URI) == 'https://example.org/offside-link', 'PDF hyperlink retained')
        check('/T' not in after.pages[0].Annots[0] and '/M' not in after.pages[0].Annots[0], 'PDF link author/time removed')
        check(b'OFFSIDE SEARCHABLE PUBLIC TEXT' in after.pages[0].Contents.read_bytes(), 'PDF searchable text stream retained')
        for obj in after.objects:
            if isinstance(obj, pikepdf.Stream):
                try: raw = obj.read_bytes(decode_level=pikepdf.StreamDecodeLevel.generalized)
                except pikepdf.PdfError: raw = obj.read_raw_bytes()
                check(TOKEN.encode() not in raw, 'No canary in any decoded PDF stream')
    check('OFFSIDE SEARCHABLE PUBLIC TEXT' in PdfReader(out).pages[0].extract_text(), 'Independent PDF reader extracts searchable text')
    clean(out)  # Repeated processing must stay valid.
    form = DIR/'form.pdf'
    with pikepdf.open(pdf) as p:
        p.Root.AcroForm = pikepdf.Dictionary(Fields=pikepdf.Array()); p.save(form)
    clean(form, accepted=False)
    signed = DIR/'signed.pdf'
    with pikepdf.open(pdf) as p:
        p.Root.TestSignature = pikepdf.Dictionary(Type=pikepdf.Name.Sig, ByteRange=pikepdf.Array([0,1,2,3])); p.save(signed)
    clean(signed, accepted=False)
    encrypted = DIR/'encrypted.pdf'
    with pikepdf.open(pdf) as p: p.save(encrypted, encryption=pikepdf.Encryption(owner='synthetic', user='synthetic'))
    clean(encrypted, accepted=False)
    archive = DIR/'archive.pdf'
    with pikepdf.open(pdf) as p:
        p.Root.Metadata = p.make_stream(b'<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description rdf:about="" xmlns:archive="http://www.aiim.org/pdfa/ns/id/" archive:part="2"/></rdf:RDF></x:xmpmeta>'); p.save(archive, fix_metadata_version=False)
    clean(archive, accepted=False)
    hdr = DIR/'hdr.png'; data = png.read_bytes(); payload = b'cICP'+bytes([1,16,0,1]); hdr.write_bytes(data[:33]+(4).to_bytes(4,'big')+payload+(zlib.crc32(payload)&0xffffffff).to_bytes(4,'big')+data[33:]); clean(hdr, accepted=False)
    malformed = DIR/'broken.pdf'; malformed.write_bytes(b'%PDF-1.4\nBROKEN ' + TOKEN.encode()); clean(malformed, accepted=False)
    animation = DIR/'animated.png'; im.save(animation, save_all=True, append_images=[Image.new('RGB', im.size, 'red')], duration=100, loop=0); clean(animation, accepted=False)
    clean(png, ext='.jpg', accepted=False)
    svg = DIR/'vector.svg'; svg.write_text('<svg>'+TOKEN+'</svg>'); clean(svg, accepted=False)
    (ROOT/'.local/media-cleaner-verification.json').write_text(json.dumps({'status':'passed','checks':checks,'fixtures':str(DIR)}, indent=2))
    print('Cleaner checks:', len(checks), 'passed')


if __name__ == '__main__': main()
