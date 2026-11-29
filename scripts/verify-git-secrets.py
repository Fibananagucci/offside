"""Read-only current files, all local Git objects, refs and logs; no secret values printed."""
import json
import re
import subprocess
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
LOCAL = ROOT / '.local'


def git(*args):
    return subprocess.check_output(['git', '-C', str(ROOT), *args])


def known_values():
    if (LOCAL / 'run/recovery.pause').exists():
        raise RuntimeError('Wait for consistent backup to finish before runtime key inspection.')
    found = set()
    def walk(value, key=''):
        if isinstance(value, dict):
            for k, v in value.items():
                walk(v, k if re.search(r'pass|secret|seed|salt|token|codes|_key$', k, re.I) else key)
        elif isinstance(value, list):
            for v in value:
                walk(v, key)
        elif isinstance(value, str) and len(value) >= 8 and re.search(r'pass|secret|seed|salt|token|codes|_key$', key, re.I):
            found.add(value.encode())
    for p in [*LOCAL.glob('*.json'), *(LOCAL / 'mfa').glob('*.json')]:
        try:
            walk(json.loads(p.read_text(encoding='utf-8-sig')))
        except (ValueError, OSError):
            continue
    config = (LOCAL / 'wordpress/wp-config.php').read_bytes()
    for value in re.findall(rb"define\s*\(\s*['\"]WP2FA_ENCRYPT_KEY['\"]\s*,\s*['\"]([^'\"]+)['\"]", config):
        found.add(value)
    # The provider may define this constant from its native DB fallback. A
    # config-text search alone would silently omit that effective secret.
    code = "define('WP_ADMIN',true);require $argv[1].'/scripts/load-local-wordpress.php';echo json_encode(WP2FA_ENCRYPT_KEY);"
    result = subprocess.run([str(LOCAL / 'php/php.exe'), '-c', str(LOCAL / 'php.ini'),
                             '-r', code, str(ROOT)], capture_output=True, timeout=90)
    try:
        key = json.loads(result.stdout) if result.returncode == 0 else None
    except ValueError:
        key = None
    if not isinstance(key, str) or len(key) < 16:
        raise RuntimeError('Cannot check effective MFA key; start the prepared local environment. No subprocess output is printed.')
    found.add(key.encode())
    return found


PATTERNS = {
    'private_key': rb'-----BEGIN (?:RSA |EC |OPENSSH |DSA )?PRIVATE KEY-----',
    'aws_access': rb'\b(?:AKIA|ASIA)[A-Z0-9]{16}\b',
    'github_token': rb'\b(?:gh[pousr]_[A-Za-z0-9]{30,}|github_pat_[A-Za-z0-9_]{50,})\b',
    'service_token': rb'\b(?:xox[baprs]-[A-Za-z0-9-]{20,}|sk-(?:proj-)?[A-Za-z0-9_-]{35,})\b',
    'literal_wp_secret': rb"define\s*\(\s*['\"](?:DB_PASSWORD|AUTH_KEY|SECURE_AUTH_KEY|LOGGED_IN_KEY|NONCE_KEY|WP2FA_ENCRYPT_KEY)['\"]\s*,\s*['\"][^'\"]{12,}['\"]",
    'literal_totp_seed': rb"['\"](?:seed|totp_secret|mfa_secret)['\"]\s*(?:=>|:)\s*['\"][A-Z2-7]{16,}['\"]",
    'otpauth_secret': rb'otpauth://[^\s\"<>]+[?&]secret=[A-Z2-7]{16,}',
    'literal_random_password': rb"['\"](?:admin_password|db_password|db_root_password|password)['\"]\s*(?:=>|:)\s*['\"][a-fA-F0-9]{32,}['\"]",
    'url_password': rb'https?://[^\s:/@]+:[^\s/@]+@',
}


def main():
    values = known_values()
    hits = []
    def inspect(body, scope, ident):
        rules = [name for name, pattern in PATTERNS.items() if re.search(pattern, body)]
        if any(value in body for value in values):
            rules.append('known_local_secret')
        if rules:
            hits.append({'scope': scope, 'object_or_path': ident, 'rules': rules})
    paths = set(git('ls-files', '--cached', '--others', '--exclude-standard', '-z').decode().split('\0'))
    current = 0
    for name in sorted(paths - {''}):
        p = ROOT / name
        if p.is_file():
            inspect(name.encode(), 'current_path', name)
            inspect(p.read_bytes(), 'current', name)
            current += 1
    # Includes dangling/unreachable objects, beyond commits reachable from all refs.
    proc = subprocess.Popen(['git', '-C', str(ROOT), 'cat-file', '--batch-all-objects', '--batch'], stdout=subprocess.PIPE)
    blobs = total = 0
    while header := proc.stdout.readline():
        oid, kind, size = header.decode().split()
        body = proc.stdout.read(int(size))
        if len(body) != int(size) or proc.stdout.read(1) != b'\n':
            raise ValueError('Incomplete Git object stream')
        total += 1
        if kind == 'blob':
            blobs += 1
        inspect(body, 'git_' + kind, oid)
    if proc.wait():
        raise ValueError('Git object enumeration failed')
    inspect(git('for-each-ref', '--format=%(refname)'), 'git_refs', 'all refs')
    git_dir = Path(git('rev-parse', '--absolute-git-dir').decode().strip())
    local_metadata = [git_dir / 'config'] + list((git_dir / 'logs').rglob('*'))
    for path in local_metadata:
        if path.is_file():
            inspect(path.read_bytes(), 'git_metadata', str(path.relative_to(git_dir)))
    report = {'status': 'passed' if not hits else 'review_required', 'current_files': current,
              'git_objects': total, 'git_blobs': blobs, 'known_values': len(values), 'hits': hits,
              'scope': 'current files/paths; all local objects including unreachable and commit/tag/tree metadata; refs/config/reflogs; known values and high-confidence patterns',
              'limits': 'not OCR/QR decoding or proof against unknown/encoded secrets; chat is outside Git'}
    (LOCAL / 'audit').mkdir(exist_ok=True)
    (LOCAL / 'audit/git-secrets.json').write_text(json.dumps(report, indent=2), encoding='utf-8')
    print(json.dumps(report))
    return 0 if not hits else 1


if __name__ == '__main__':
    raise SystemExit(main())
