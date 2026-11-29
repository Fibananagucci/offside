"""Offside controlled-media normalizer. JSON only; no source metadata in diagnostics."""
import argparse
import hashlib
import io
import json
import os
import warnings
import zlib
from pathlib import Path

import pikepdf
from PIL import Image, ImageCms, ImageOps

VERSION = '1'
Image.MAX_IMAGE_PIXELS = 24_000_000
warnings.simplefilter('error', Image.DecompressionBombWarning)
FORMATS = {'.jpg': 'JPEG', '.jpeg': 'JPEG', '.png': 'PNG', '.webp': 'WEBP', '.pdf': 'PDF'}


class Rejected(Exception):
    pass


def jpeg_strip(data):
    if not data.startswith(b'\xff\xd8'):
        raise Rejected('Invalid JPEG')
    out, i = bytearray(data[:2]), 2
    # Preserve entropy-coded scans, remove APP/COM segments and data after EOI.
    while i < len(data):
        if data[i] != 255:
            raise Rejected('Invalid JPEG structure')
        start = i
        while i < len(data) and data[i] == 255:
            i += 1
        marker = data[i]; i += 1
        if marker == 0xD9:
            out.extend(b'\xff\xd9'); return bytes(out)
        if marker in range(0xD0, 0xD9) or marker == 1:
            out.extend(data[start:i]); continue
        length = int.from_bytes(data[i:i+2], 'big')
        if length < 2 or i + length > len(data):
            raise Rejected('Truncated JPEG')
        payload = data[i+2:i+length]
        if marker == 0xEE and payload.startswith(b'Adobe') and len(payload) == 12:
            out.extend(data[start:i+length])  # Pixel colour interpretation, no free text.
        elif not (0xE0 <= marker <= 0xEF or marker == 0xFE):
            out.extend(data[start:i+length])
        i += length
        if marker == 0xDA:
            scan = i
            while i + 1 < len(data):
                if data[i] == 255 and data[i+1] not in (0, *range(0xD0, 0xD8)):
                    break
                i += 2 if data[i] == 255 else 1
            out.extend(data[scan:i])
    raise Rejected('JPEG lacks EOI')


def png_strip(data):
    if data[:8] != b'\x89PNG\r\n\x1a\n':
        raise Rejected('Invalid PNG')
    out, i = bytearray(data[:8]), 8
    while i + 12 <= len(data):
        n = int.from_bytes(data[i:i+4], 'big'); kind = data[i+4:i+8]
        if i+n+12 > len(data) or zlib.crc32(data[i+4:i+8+n]) & 0xffffffff != int.from_bytes(data[i+8+n:i+12+n], 'big'):
            raise Rejected('Invalid PNG chunk')
        if kind in (b'acTL', b'fcTL', b'fdAT'):
            raise Rejected('Animated images require an editorial export to a static image')
        if kind in (b'cICP', b'mDCv', b'cLLi'):
            raise Rejected('HDR PNG requires a reviewed SDR publication export')
        if kind in (b'IHDR', b'PLTE', b'IDAT', b'IEND', b'tRNS', b'sRGB', b'gAMA', b'cHRM'):
            out.extend(data[i:i+n+12])
        elif not kind[0] & 32:
            raise Rejected('Unknown critical PNG chunk')
        i += n + 12
        if kind == b'IEND':
            return bytes(out)
    raise Rejected('PNG lacks IEND')


def webp_strip(data):
    if data[:4] != b'RIFF' or data[8:12] != b'WEBP' or int.from_bytes(data[4:8], 'little')+8 != len(data):
        raise Rejected('Invalid WebP container')
    out, i = bytearray(b'WEBP'), 12
    while i + 8 <= len(data):
        kind = data[i:i+4]; n = int.from_bytes(data[i+4:i+8], 'little'); payload = data[i+8:i+8+n]
        if len(payload) != n:
            raise Rejected('Truncated WebP')
        if kind in (b'ANIM', b'ANMF'):
            raise Rejected('Animated images require an editorial export to a static image')
        if kind == b'VP8X':
            if n != 10 or payload[0] & 2:
                raise Rejected('Unsupported WebP features')
            payload = bytes([payload[0] & ~0x2C]) + payload[1:]
        elif kind not in (b'VP8 ', b'VP8L', b'ALPH', b'EXIF', b'XMP ', b'ICCP'):
            raise Rejected('Unsupported WebP chunk')
        if kind in (b'VP8X', b'VP8 ', b'VP8L', b'ALPH'):
            out.extend(kind + len(payload).to_bytes(4, 'little') + payload + (b'\0' if n % 2 else b''))
        i += n + 8 + (n % 2)
    if i != len(data):
        raise Rejected('Invalid WebP end')
    return b'RIFF' + len(out).to_bytes(4, 'little') + bytes(out)


def image_clean(source, target, fmt):
    with Image.open(source) as im:
        if im.format != fmt or getattr(im, 'n_frames', 1) != 1:
            raise Rejected('Actual image format differs from extension, or image is animated')
        im.load()
        if im.width * im.height > Image.MAX_IMAGE_PIXELS or im.mode not in ('RGB', 'RGBA', 'L', 'LA', 'P', '1'):
            raise Rejected('Unsupported colour mode/bit depth or image exceeds 24 megapixels')
        orientation = im.getexif().get(274, 1)
        if orientation not in range(1, 9):
            raise Rejected('Invalid orientation')
        profile = im.info.get('icc_profile')
        if orientation != 1 or profile:
            normalized = ImageOps.exif_transpose(im)
            alpha = normalized.convert('RGBA').getchannel('A') if 'A' in normalized.getbands() or 'transparency' in normalized.info else None
            if profile:
                normalized = ImageCms.profileToProfile(normalized.convert('RGB'), ImageCms.ImageCmsProfile(io.BytesIO(profile)), ImageCms.createProfile('sRGB'), outputMode='RGB')
            else:
                normalized = normalized.convert('RGB')
            if alpha is not None and fmt != 'JPEG':
                normalized.putalpha(alpha)
            # A fresh raster carries no source info/exif/XMP/profile text.
            fresh = Image.frombytes(normalized.mode, normalized.size, normalized.tobytes())
            options = {'quality': 95, 'subsampling': 0} if fmt == 'JPEG' else ({'lossless': True, 'method': 6} if fmt == 'WEBP' else {})
            fresh.save(target, format=fmt, **options)
            width, height = fresh.size
        else:
            data = Path(source).read_bytes()
            clean = {'JPEG': jpeg_strip, 'PNG': png_strip, 'WEBP': webp_strip}[fmt](data)
            Path(target).write_bytes(clean); width, height = im.size
    with Image.open(target) as check:
        check.load()
        if check.format != fmt or check.size != (width, height) or check.getexif() or any(k in check.info for k in ('exif', 'xmp', 'icc_profile', 'comment', 'XML:com.adobe.xmp')):
            raise Rejected('Output metadata verification failed')
    return {'format': fmt, 'width': width, 'height': height, 'orientation_normalized': orientation != 1, 'colour_converted': bool(profile)}


def pdf_objects(pdf):
    # Reach direct dictionaries/arrays too, without cycles through parent references.
    seen = set()
    def walk(obj, depth=0):
        if depth > 100:
            raise Rejected('PDF object graph too deep')
        if not isinstance(obj, (pikepdf.Dictionary, pikepdf.Stream, pikepdf.Array)):
            return
        identity = obj.objgen if obj.is_indirect else id(obj)
        if identity in seen:
            return
        seen.add(identity)
        yield obj
        for val in (list(obj.values()) if isinstance(obj, (pikepdf.Dictionary, pikepdf.Stream)) else list(obj)):
            yield from walk(val, depth+1)
    yield from walk(pdf.trailer)
    for obj in pdf.objects:
        yield from walk(obj)


def pdf_clean(source, target):
    if not Path(source).read_bytes().startswith(b'%PDF-'):
        raise Rejected('Invalid PDF signature')
    with pikepdf.open(source, attempt_recovery=False) as pdf:
        if pdf.is_encrypted or not len(pdf.pages) or len(pdf.pages) > 500 or pdf.check_pdf_syntax():
            raise Rejected('Encrypted, empty, damaged or over-500-page PDF requires editorial export')
        objects = list(pdf_objects(pdf))
        if any(isinstance(obj, pikepdf.Array) and any(str(x) == '/ICCBased' for x in obj if isinstance(x, pikepdf.Name)) for obj in objects):
            raise Rejected('PDF colour profiles require a reviewed publication export')
        # Do not silently break signatures, forms, annotations, attachments or archival guarantees.
        special = {'/ByteRange', '/AcroForm', '/XFA', '/EmbeddedFiles', '/EF', '/AF', '/Collection', '/JavaScript', '/JS', '/AA', '/OpenAction', '/OCProperties', '/OutputIntents'}
        for obj in objects:
            if not isinstance(obj, (pikepdf.Dictionary, pikepdf.Stream)):
                continue
            if special.intersection(str(k) for k in obj.keys()) or str(obj.get('/Type', '')) in ('/Sig', '/EmbeddedFile') or str(obj.get('/S', '')) in ('/Launch', '/GoToR', '/GoToE', '/SubmitForm', '/ImportData'):
                raise Rejected('Special/active PDF requires a separately reviewed publication export')
            if str(obj.get('/Type', '')) == '/Annot' and str(obj.get('/Subtype', '')) != '/Link':
                raise Rejected('PDF annotations other than links require editorial export')
            if '/Metadata' in obj:
                raw = obj['/Metadata'].read_bytes()
                raw = raw.replace(b'\0', b'')
                if b'pdfaid:' in raw or b'pdfuaid:' in raw or b'www.aiim.org/pdfa/ns/id' in raw or b'www.aiim.org/pdfua/ns/id' in raw:
                    raise Rejected('PDF/A or PDF/UA requires an explicit editorial decision')
        for page in pdf.pages:
            for instruction in pikepdf.parse_content_stream(page):
                if isinstance(instruction, pikepdf.ContentStreamInlineImage):
                    raise Rejected('Inline PDF images need a reviewed export')
        for obj in objects:
            if not isinstance(obj, (pikepdf.Dictionary, pikepdf.Stream)):
                continue
            for key in ('/Metadata', '/PieceInfo', '/LastModified'):
                if key in obj:
                    del obj[key]
            if str(obj.get('/Type', '')) == '/Annot':
                for key in ('/T', '/M', '/CreationDate', '/Subj', '/NM'):
                    if key in obj:
                        del obj[key]
            if isinstance(obj, pikepdf.Stream) and str(obj.get('/Subtype', '')) == '/Image':
                filters = str(obj.get('/Filter', ''))
                if 'JPXDecode' in filters or 'JBIG2Decode' in filters:
                    raise Rejected('Unsupported embedded PDF image codec')
                if 'DCTDecode' in filters:
                    stream = io.BytesIO()
                    if pikepdf.PdfImage(obj).extract_to(stream=stream) != '.jpg':
                        raise Rejected('Embedded JPEG cannot be losslessly extracted')
                    obj.write(jpeg_strip(stream.getvalue()), filter=pikepdf.Name.DCTDecode)
        if '/Info' in pdf.trailer:
            del pdf.docinfo
        if '/ID' in pdf.trailer:
            del pdf.trailer['/ID']
        pdf.save(target, fix_metadata_version=False, preserve_pdfa=False, static_id=True, object_stream_mode=pikepdf.ObjectStreamMode.generate)
        pages = len(pdf.pages)
    with pikepdf.open(target, attempt_recovery=False) as check:
        if check.docinfo or '/Metadata' in check.Root or len(check.pages) != pages or check.check_pdf_syntax():
            raise Rejected('PDF output validation failed')
        if any('/Metadata' in obj for obj in pdf_objects(check) if isinstance(obj, (pikepdf.Dictionary, pikepdf.Stream))):
            raise Rejected('PDF nested metadata remains')
    return {'format': 'PDF', 'pages': pages}


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('source'); parser.add_argument('target'); parser.add_argument('extension')
    args = parser.parse_args(); source, target = Path(args.source), Path(args.target)
    if source.resolve() == target.resolve():
        print(json.dumps({'ok': False, 'error': 'Source and output must be different files'})); return 1
    try:
        fmt = FORMATS.get(args.extension.lower())
        if not fmt or source.stat().st_size > 32 * 1024 * 1024:
            raise Rejected('Only static JPEG/PNG/WebP and ordinary PDF up to 32 MiB are supported')
        details = pdf_clean(source, target) if fmt == 'PDF' else image_clean(source, target, fmt)
        if target.stat().st_size > 32 * 1024 * 1024:
            raise Rejected('Processed output exceeds 32 MiB; prepare a smaller publication export')
        details.update({'ok': True, 'version': VERSION, 'source_sha256': hashlib.sha256(source.read_bytes()).hexdigest(), 'sha256': hashlib.sha256(target.read_bytes()).hexdigest()})
        print(json.dumps(details)); return 0
    except Exception as exc:
        target.unlink(missing_ok=True)
        message = str(exc) if isinstance(exc, Rejected) else 'Parser/decoder rejected the file; export an ordinary supported file and retry'
        print(json.dumps({'ok': False, 'error': message})); return 1


if __name__ == '__main__':
    raise SystemExit(main())
