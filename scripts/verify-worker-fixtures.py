"""Synthetic upgrade fixtures, output parity, and private receipt verification."""
import hashlib
import json
import secrets
import subprocess
import sys
from pathlib import Path

from PIL import Image, ImageChops, PngImagePlugin
from pypdf import PdfReader
from reportlab.pdfgen import canvas

root = Path(sys.argv[2]).resolve()
mode = sys.argv[1]
work = root / ".local" / "worker-update"
media = root / ".local" / "private-media"
if not (root / ".local" / "wordpress" / "wp-config.php").is_file() or not media.is_dir():
    raise SystemExit("A prepared local Offside environment is required")
fixtures = work / "fixtures"
core = root / "wp-content/plugins/offside-core/tools/media-clean.py"
names = ("worker.jpg", "worker.png", "worker.webp", "worker.pdf")


def sha(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def make():
    fixtures.mkdir(parents=True, exist_ok=True)
    token = "OFFSIDE_WORKER_TEST_META_" + secrets.token_hex(12)
    image = Image.new("RGB", (128, 72), (10, 90, 200))
    image.paste((235, 100, 32), (0, 0, 45, 27))
    exif = Image.Exif()
    exif[274] = 6
    exif[315] = token
    image.save(fixtures / "worker.jpg", exif=exif)
    image.save(fixtures / "worker.webp", lossless=True, exif=exif, xmp=token.encode())
    for name in ("worker.png", "missing.png", "timeout.png"):
        meta = PngImagePlugin.PngInfo()
        meta.add_text("Author", token + name)
        image.save(fixtures / name, pnginfo=meta)
    pdf = canvas.Canvas(str(fixtures / "worker.pdf"))
    pdf.setAuthor(token)
    pdf.drawString(70, 740, "OFFSIDE SYNTHETIC TEXT")
    pdf.drawImage(str(fixtures / "worker.jpg"), 100, 515, 128, 72)
    pdf.linkURL("https://example.org/offside-worker-test", (60, 700, 245, 720))
    pdf.save()


def outputs(label):
    files = {}
    folder = work / ("outputs-" + label)
    folder.mkdir(exist_ok=False)
    for name in names:
        original = fixtures / name
        processed = folder / name
        result = subprocess.run(
            [sys.executable, "-B", str(core), str(original), str(processed), original.suffix],
            capture_output=True, text=True, check=True, timeout=15,
        )
        info = json.loads(result.stdout)
        assert info["ok"] and info["version"] == "1" and info["sha256"] == sha(processed)
        files[name] = info["sha256"]
    return files


def receipt_snapshot(label):
    cache = media / ".offside-clean-v1"
    valid = []
    for path in sorted(cache.glob("*.json")):
        receipt = json.loads(path.read_text(encoding="utf-8"))
        output = path.with_suffix("")
        assert len(receipt.get("source_sha256", "")) == 64
        assert output.name.split(".", 1)[0] == receipt["source_sha256"]
        assert receipt.get("version") == "1" and receipt.get("sha256") == sha(output)
        valid.append((path.name, sha(path), receipt["sha256"]))
    assert valid
    check = hashlib.sha256(json.dumps(valid).encode()).hexdigest()
    payload = {"status": "passed", "receipts": len(valid), "digest": check}
    (work / ("cache-" + label + ".json")).write_text(json.dumps(payload))
    print(json.dumps(payload))
    if label == "after":
        previous = json.loads((work / "cache-before.json").read_text())
        assert payload == previous


def verify_fresh():
    result = json.loads((work / "fresh.json").read_text(encoding="utf-8"))
    assert result["status"] == "passed" and len(result["checks"]) == 4
    cache = media / ".offside-clean-v1"
    for name in names:
        source = fixtures / name
        cleaned = cache / (sha(source) + source.suffix)
        assert b"OFFSIDE_WORKER_TEST_META_" not in cleaned.read_bytes()
        if source.suffix == ".pdf":
            before, after = (PdfReader(path).pages[0] for path in (source, cleaned))
            assert before.extract_text() == after.extract_text()
            assert before["/Annots"][0].get_object()["/A"]["/URI"] == after["/Annots"][0].get_object()["/A"]["/URI"]
            if len(sys.argv) > 3:
                rasters = []
                for i, path in enumerate((source, cleaned)):
                    output = work / f"pdf-raster-{i}"
                    subprocess.run([sys.argv[3], "-f", "1", "-l", "1", "-r", "96", "-png", "-singlefile", str(path), str(output)],
                                   check=True, capture_output=True, timeout=30)
                    rasters.append(Image.open(output.with_suffix(".png")).convert("RGB"))
                assert rasters[0].size == rasters[1].size and ImageChops.difference(*rasters).getbbox() is None
        else:
            with Image.open(cleaned) as after:
                assert not after.getexif()
                if source.suffix in (".jpg", ".webp"):
                    assert after.size == (72, 128)
                else:
                    with Image.open(source) as before:
                        assert ImageChops.difference(before, after).getbbox() is None
    print("PHP results: v1 receipts, image dimensions and metadata, text, links and available PDF render passed")


if mode == "make":
    make()
elif mode == "old":
    (work / "worker-old-hashes.json").write_text(json.dumps(outputs("old")))
elif mode == "parity":
    before = json.loads((work / "worker-old-hashes.json").read_text())
    assert before == outputs("new"), "Output bytes differ between workers"
    print("Identical worker output bytes in four formats")
elif mode in ("cache-before", "cache-after"):
    receipt_snapshot(mode.split("-")[1])
elif mode == "verify-fresh":
    verify_fresh()
else:
    raise SystemExit("Unknown acceptance operation")
