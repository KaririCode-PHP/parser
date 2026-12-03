"""The package half of the conformance corpus (tools/quality/conformance.php):
Packagist's most popular packages at their latest stable release, pinned by
commit in tools/quality/conformance-packages.json, fetched with git.

refresh: python3 tools/quality/conformance-packages.py refresh --top 100 --out tools/quality/conformance-packages.json
fetch:   python3 tools/quality/conformance-packages.py fetch --manifest tools/quality/conformance-packages.json --dest DIR
"""
import argparse, json, os, re, subprocess, sys, time, urllib.request

STABLE = re.compile(r'^v?\d+(\.\d+)*$')

def get(url):
    with urllib.request.urlopen(url, timeout=60) as r:
        return json.load(r)

def expand(versions):
    """Composer v2 minified metadata: each entry holds the keys that change."""
    out, cur = [], {}
    for v in versions:
        cur = {**cur, **v}
        cur = {k: x for k, x in cur.items() if x != '__unset'}
        out.append(dict(cur))
    return out

def refresh(top, out):
    names, url = [], 'https://packagist.org/explore/popular.json?per_page=100'
    while len(names) < top and url:
        page = get(url)
        names += [p['name'] for p in page['packages']]
        url = page.get('next')
    rows = []
    for name in names[:top]:
        meta = get(f'https://repo.packagist.org/p2/{name}.json')['packages'][name]
        stable = [v for v in expand(meta) if STABLE.match(v['version'])]
        if not stable:
            rows.append({'name': name, 'skipped': 'no stable release'}); continue
        v = stable[0]
        src = v.get('source') or {}
        if src.get('type') != 'git':
            rows.append({'name': name, 'version': v['version'], 'skipped': 'no git source'}); continue
        rows.append({'name': name, 'version': v['version'], 'url': src['url'], 'reference': src['reference']})
    json.dump({'source': 'https://packagist.org/explore/popular.json, latest stable release of each, pinned by commit',
               'refreshed': time.strftime('%Y-%m-%d'), 'packages': rows}, open(out, 'w'), indent=1)
    print(len([r for r in rows if 'skipped' not in r]), 'pinned,', len([r for r in rows if 'skipped' in r]), 'skipped')

def fetch(manifest, dest):
    rows = json.load(open(manifest))['packages']
    failed = []
    for r in rows:
        if 'skipped' in r:
            continue
        d = os.path.join(dest, r['name'])
        if os.path.isdir(os.path.join(d, '.git')):
            head = subprocess.run(['git', '-C', d, 'rev-parse', 'HEAD'], capture_output=True, text=True).stdout.strip()
            if head == r['reference']:
                continue
        os.makedirs(d, exist_ok=True)
        cmds = [['git', 'init', '-q', d], ['git', '-C', d, 'fetch', '-q', '--depth', '1', r['url'], r['reference']],
                ['git', '-C', d, 'checkout', '-q', '--detach', 'FETCH_HEAD']]
        for c in cmds:
            p = subprocess.run(c, capture_output=True, text=True, timeout=600)
            if p.returncode != 0:
                failed.append((r['name'], p.stderr.strip()[:200])); break
    for f in failed:
        print('FAILED', *f, file=sys.stderr)
    print(len(rows) - len(failed), 'present,', len(failed), 'failed')

if __name__ == '__main__':
    cli = argparse.ArgumentParser(description=__doc__)
    sub = cli.add_subparsers(dest='cmd', required=True)
    a = sub.add_parser('refresh'); a.add_argument('--top', type=int, default=100); a.add_argument('--out', required=True)
    b = sub.add_parser('fetch'); b.add_argument('--manifest', required=True); b.add_argument('--dest', required=True)
    args = cli.parse_args()
    refresh(args.top, args.out) if args.cmd == 'refresh' else fetch(args.manifest, args.dest)
