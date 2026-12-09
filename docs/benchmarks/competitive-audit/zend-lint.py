"""Collect Zend compile acceptance without executing any corpus source."""
import argparse
import json
from pathlib import Path
import subprocess

from collect import CORPORA, ROOT, write_json


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--runtime', action='append', required=True)
    parser.add_argument('--work', type=Path, default=Path('build/audit'))
    args = parser.parse_args()
    work = args.work.resolve()
    output = work / 'raw' / 'zend'
    output.mkdir(parents=True, exist_ok=True)
    for executable in args.runtime:
        build = subprocess.check_output([executable, '-r', 'echo PHP_VERSION;'], text=True)
        for corpus, root in CORPORA.items():
            target = output / f'{build}-{corpus}.json'
            if target.exists():
                continue
            files = json.loads((work / f'{corpus}-sha256.json').read_text())
            results = {}
            for name, digest in files:
                path = ROOT / root / name
                command = [executable, '-d', 'opcache.enable_cli=0', '-d', 'memory_limit=1G',
                           '-l', str(path)]
                try:
                    run = subprocess.run(command, capture_output=True, text=True, timeout=10)
                    results[name] = {'sha256': digest, 'accepted': run.returncode == 0, 'exit': run.returncode,
                                     'diagnostic': run.stderr.strip()}
                except subprocess.TimeoutExpired:
                    results[name] = {'sha256': digest, 'accepted': None, 'timeout_seconds': 10}
            write_json(target, results)


if __name__ == '__main__':
    main()
