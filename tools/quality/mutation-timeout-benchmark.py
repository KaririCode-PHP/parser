#!/usr/bin/env python3
"""Run a diagnostic Infection timeout sweep in a disposable checkout.

The committed configuration is restored after each experiment, including
failures. A nonzero Infection exit is recorded, not treated as a passing gate.
"""
import argparse
import hashlib
import json
import pathlib
import re
import subprocess
import time


def configuration(original, seconds):
    result, count = re.subn(r'("timeout"\s*:\s*)5(?=\s*,)', lambda m: m[1] + str(seconds), original)
    if count != 1:
        raise ValueError('expected exactly one baseline timeout of five seconds')
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--timeouts', nargs='+', type=int, choices=(5, 10, 15, 30), default=[5, 10, 15])
    args = parser.parse_args()
    if len(set(args.timeouts)) != len(args.timeouts):
        parser.error('duplicate timeout')
    config = pathlib.Path('infection.json5')
    original = config.read_bytes()
    if subprocess.check_output(['git', 'status', '--porcelain', '--', str(config)]).strip():
        raise ValueError('configuration must start clean')
    revision = subprocess.check_output(['git', 'rev-parse', 'HEAD'], text=True).strip()
    output = pathlib.Path('build/timeout-benchmark')
    output.mkdir(parents=True, exist_ok=False)
    reports = pathlib.Path('build/infection')
    for seconds in args.timeouts:
        case = output / f'timeout-{seconds}'
        case.mkdir()
        modified = configuration(original.decode(), seconds).encode()
        reports.mkdir(parents=True, exist_ok=True)
        names = ('infection.log', 'summary.log', 'mutations.json', 'summary.json', 'per-mutator.md', 'debug.log')
        for name in names:
            (reports / name).unlink(missing_ok=True)
        start = time.monotonic()
        try:
            config.write_bytes(modified)
            with (case / 'console.log').open('wb') as log:
                result = subprocess.run(['composer', 'mutation-strict'], stdout=log, stderr=subprocess.STDOUT, check=False)
        finally:
            config.write_bytes(original)
        for name in names:
            source = reports / name
            if source.is_file():
                (case / name).write_bytes(source.read_bytes())
        metadata = dict(revision=revision, timeout_seconds=seconds, threads=2,
                        configuration_sha256=hashlib.sha256(modified).hexdigest(),
                        baseline_configuration_sha256=hashlib.sha256(original).hexdigest(),
                        exit_code=result.returncode, elapsed_seconds=time.monotonic() - start,
                        diagnostic_only=True, reports=[name for name in names if (case / name).is_file()])
        (case / 'metadata.json').write_text(json.dumps(metadata, indent=2) + '\n')
        if not {'summary.json', 'mutations.json', 'infection.log'}.issubset(metadata['reports']):
            raise RuntimeError(f'incomplete Infection reports for timeout {seconds}')


if __name__ == '__main__':
    main()
