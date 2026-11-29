"""Vendor pinned media wheels and report the interpreter's actual native runtime."""
import ctypes
import hashlib
import importlib.metadata
import json
import platform
import re
import ssl
import stat
import struct
import sys
import zipfile
from pathlib import Path, PurePosixPath
from xml.parsers import expat
import zlib


def digest(path):
    with path.open("rb") as handle:
        return hashlib.file_digest(handle, "sha256").hexdigest()


def install(lock, downloads):
    root = Path(sys.executable).resolve().parent
    if platform.python_version() != lock["version"] or struct.calcsize("P") != 8 or not sys.flags.isolated:
        raise RuntimeError("Expected the verified isolated x64 CPython runtime")
    packages = root / "Lib" / "site-packages"
    packages.mkdir(parents=True, exist_ok=False)
    installed = set()
    for entry in lock["wheels"]:
        wheel = downloads / entry["archive"]
        if wheel.name != entry["archive"] or digest(wheel) != entry["sha256"]:
            raise ValueError(f"Wheel failed SHA-256: {wheel.name}")
        with zipfile.ZipFile(wheel) as archive:
            for member in archive.infolist():
                path = PurePosixPath(member.filename)
                if (path.is_absolute() or not path.parts or ".." in path.parts or ":" in member.filename
                    or "\\" in member.filename or path.parts[0].endswith(".data") or path.suffix == ".pth"
                    or stat.S_ISLNK(member.external_attr >> 16)):
                    raise ValueError(f"Unexpected wheel layout: {wheel.name}")
                if not member.is_dir():
                    key = path.as_posix().casefold()
                    if key in installed:
                        raise ValueError(f"Duplicate installed file: {wheel.name}")
                    installed.add(key)
            archive.extractall(packages)


def qpdf_binary(pikepdf):
    root = Path(pikepdf.__file__).resolve().parent
    kernel = ctypes.WinDLL("kernel32", use_last_error=True)
    get_handle = kernel.GetModuleHandleW
    get_handle.argtypes = (ctypes.c_wchar_p,)
    get_handle.restype = ctypes.c_void_p
    get_path = kernel.GetModuleFileNameW
    get_path.argtypes = (ctypes.c_void_p, ctypes.c_wchar_p, ctypes.c_uint)
    get_path.restype = ctypes.c_uint
    found = []
    for folder in (root, root.parent / "pikepdf.libs"):
        for candidate in folder.rglob("*qpdf*.dll"):
            handle = get_handle(candidate.name)
            if not handle:
                continue
            path = ctypes.create_unicode_buffer(32768)
            if not get_path(handle, path, len(path)) or Path(path.value).resolve() != candidate.resolve():
                raise RuntimeError("qpdf was loaded from an unexpected location")
            data = candidate.read_bytes()
            banners = sorted({m.decode("ascii") for m in re.findall(rb"OpenSSL [0-9]+\.[0-9]+\.[0-9]+[a-z]?", data)})
            found.append({"file": candidate.name, "sha256": digest(candidate), "openssl_banners": banners})
    return found


def inspect(lock=None):
    import PIL
    import pikepdf
    from PIL import features
    from lxml import etree

    modules = (PIL, pikepdf, etree)
    prefix = Path(sys.prefix).resolve()
    if any(not Path(module.__file__).resolve().is_relative_to(prefix) for module in modules):
        raise RuntimeError("Media dependencies came from outside the selected runtime")
    packages = {d.metadata["Name"].lower().replace("_", "-"): d.version for d in importlib.metadata.distributions()}
    if lock is not None:
        root = Path(sys.executable).resolve().parent
        expected = {entry["name"]: entry["version"] for entry in lock["wheels"]}
        if (prefix != root or not sys.flags.isolated or not sys.flags.ignore_environment
            or platform.python_version() != lock["version"] or struct.calcsize("P") != 8
            or platform.machine().upper() not in ("AMD64", "X86_64") or packages != expected
            or any(not Path(path).resolve().is_relative_to(root) for path in sys.path)):
            raise RuntimeError("Runtime version, wheel set or embedded search path did not match the pin")
    return {
        "python": platform.python_version(), "machine": platform.machine(), "bits": struct.calcsize("P") * 8,
        "isolated": bool(sys.flags.isolated), "executable": sys.executable, "openssl": ssl.OPENSSL_VERSION,
        "expat": expat.EXPAT_VERSION, "stdlib_zlib": zlib.ZLIB_RUNTIME_VERSION,
        "stdlib_zlib_ng": getattr(zlib, "ZLIBNG_VERSION", None), "packages": packages,
        "qpdf": pikepdf.__libqpdf_version__, "qpdf_binaries": qpdf_binary(pikepdf),
        "libxml": etree.LIBXML_VERSION, "libxslt": etree.LIBXSLT_VERSION,
        "pillow_native": {key: features.version(key) for key in ("jpg", "libjpeg_turbo", "zlib", "zlib_ng", "webp", "littlecms2")},
    }


if __name__ == "__main__":
    command = sys.argv[1]
    lock = json.loads(Path(sys.argv[2]).read_text(encoding="utf-8-sig")) if len(sys.argv) > 2 else None
    if command == "install":
        install(lock, Path(sys.argv[3]))
    elif command == "inspect":
        print(json.dumps(inspect(lock)))
    else:
        raise SystemExit("Unknown media runtime operation")
