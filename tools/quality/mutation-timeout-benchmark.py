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


def concurrency_configuration(original, threads):
    if configuration(original, 5) != original:
        raise ValueError('expected fixed timeout')
    result, count = re.subn(r'("threads"\s*:\s*)2(?=\s*,)', lambda m: m[1] + str(threads), original)
    if count != 1:
        raise ValueError('expected exactly one baseline of two threads')
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    axis = parser.add_mutually_exclusive_group()
    axis.add_argument('--timeouts', nargs='+', type=int, choices=(5, 10, 15, 30))
    axis.add_argument('--threads', nargs='+', type=int, choices=(1, 2, 4))
    args = parser.parse_args()
    concurrency = args.threads is not None
    values = args.threads if concurrency else (args.timeouts or [5, 10, 15])
    if len(set(values)) != len(values):
        parser.error('duplicate experiment value')
    config = pathlib.Path('infection.json5')
    original = config.read_bytes()
    if subprocess.check_output(['git', 'status', '--porcelain', '--', str(config)]).strip():
        raise ValueError('configuration must start clean')
    revision = subprocess.check_output(['git', 'rev-parse', 'HEAD'], text=True).strip()
    output = pathlib.Path('build/concurrency-benchmark' if concurrency else 'build/timeout-benchmark')
    output.mkdir(parents=True, exist_ok=False)
    reports = pathlib.Path('build/infection')
    for value in values:
        seconds, threads = (5, value) if concurrency else (value, 2)
        case = output / (f'threads-{threads}' if concurrency else f'timeout-{seconds}')
        case.mkdir()
        modified = (concurrency_configuration(original.decode(), threads) if concurrency else configuration(original.decode(), seconds)).encode()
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
        metadata = dict(revision=revision, timeout_seconds=seconds, threads=threads,
                        configuration_sha256=hashlib.sha256(modified).hexdigest(),
                        baseline_configuration_sha256=hashlib.sha256(original).hexdigest(),
                        exit_code=result.returncode, elapsed_seconds=time.monotonic() - start,
                        diagnostic_only=True, reports=[name for name in names if (case / name).is_file()])
        (case / 'metadata.json').write_text(json.dumps(metadata, indent=2) + '\n')
        if not {'summary.json', 'mutations.json', 'infection.log'}.issubset(metadata['reports']):
            raise RuntimeError(f'incomplete Infection reports for {case.name}')


if __name__ == '__main__':
    main()
