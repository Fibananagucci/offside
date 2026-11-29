"""Build-time only. Pinned public archives; no laptop configuration is copied."""
import hashlib
import io
import json
from pathlib import Path, PurePosixPath
import urllib.request
import zipfile

ROOT = Path(__file__).resolve().parents[1]
DEST = Path('/opt/offside/vendor')


def extract(url, expected, target):
    with urllib.request.urlopen(url, timeout=120) as response:
        raw = response.read(100_000_001)
    if len(raw) > 100_000_000 or hashlib.sha256(raw).hexdigest() != expected.lower():
        raise RuntimeError('Official package checksum mismatch')
    with zipfile.ZipFile(io.BytesIO(raw)) as archive:
        for entry in archive.infolist():
            path = PurePosixPath(entry.filename)
            if path.is_absolute() or '..' in path.parts or '\\' in entry.filename or ':' in entry.filename:
                raise RuntimeError('Unsafe archive path')
            if (entry.external_attr >> 16) & 0o170000 == 0o120000:
                raise RuntimeError('Archive symlinks are not allowed')
        archive.extractall(target)


if __name__ == '__main__':
    extract('https://wordpress.org/wordpress-7.1.5.zip',
            'cd44160a3fcce179fe170331132fcfc05e84e2f9284e2aad38df2aea6edaeab1', DEST)
    plugins = DEST / 'wordpress/wp-content/plugins'
    pin = json.loads((ROOT / 'config/polylang-package.json').read_text())
    extract(pin['url'], pin['sha256'], plugins)
    extract('https://downloads.wordpress.org/plugin/wp-2fa.4.3.0.zip',
            'af5b307881031fd8ff320871cd283ed02b643187277841cdeb1c166e97e19cbc', plugins)
    print('WordPress, Polylang and WP 2FA archives verified and unpacked')
