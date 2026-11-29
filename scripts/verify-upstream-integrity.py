"""Compare installed packages with official HTTPS checksum APIs; no update/install."""
import hashlib
import json
from pathlib import Path
from urllib.request import Request, urlopen

ROOT = Path(__file__).resolve().parents[1]
WEB = ROOT / '.local/wordpress'


def fetch(url):
    with urlopen(Request(url, headers={'User-Agent': 'OffsideLocalAudit/1.0'}), timeout=45) as r:
        return json.load(r)


def main():
    inv = json.loads((ROOT / '.local/audit/inventory.json').read_text())
    rows = []
    version = inv['versions']['wordpress']
    targets = [('wordpress', WEB, f'https://api.wordpress.org/core/checksums/1.0/?version={version}&locale=en_US')]
    for slug in ('polylang', 'wp-2fa'):
        version = inv['plugins'][f'{slug}/{slug}.php']['version']
        targets.append((slug, WEB / 'wp-content/plugins' / slug,
                        f'https://downloads.wordpress.org/plugin-checksums/{slug}/{version}.json'))
    for label, base, url in targets:
        row = {'package': label, 'source': url, 'checked_files': 0, 'differences': []}
        try:
            manifest = fetch(url)
            files = manifest.get('checksums') or manifest.get('files')
            if not isinstance(files, dict) or not files:
                raise ValueError('Official checksum manifest missing')
            for rel, expected in files.items():
                path = base / rel
                if not path.resolve().is_relative_to(base.resolve()):
                    raise ValueError('Unsafe upstream path')
                algorithm = 'sha256' if isinstance(expected, dict) and expected.get('sha256') else 'md5'
                digest = expected[algorithm] if isinstance(expected, dict) else expected
                if not path.is_file() or hashlib.new(algorithm, path.read_bytes()).hexdigest() != digest:
                    row['differences'].append(rel)
                row['checked_files'] += 1
            row['status'] = 'passed' if not row['differences'] else 'different'
        except Exception as e:
            row['status'] = 'not_verified'
            row['error_type'] = type(e).__name__
        rows.append(row)
        print(json.dumps(row))
    report = {'status': 'passed' if all(x['status'] == 'passed' for x in rows) else 'review_required',
              'packages': rows, 'limits': 'official package integrity, not absence of vulnerabilities'}
    (ROOT / '.local/audit/upstream-integrity.json').write_text(json.dumps(report, indent=2), encoding='utf-8')
    return 0 if report['status'] == 'passed' else 1


if __name__ == '__main__':
    raise SystemExit(main())
