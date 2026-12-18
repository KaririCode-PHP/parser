#!/usr/bin/env python3
"""Replay exact historical mutation sources in a disposable Linux checkout.

Only trusted CI artifacts should be used: mutant code is executed. The
results describe this probe, never Infection kills or an adjusted MSI.
"""
import argparse
import collections
import hashlib
import json
import os
import pathlib
import selectors
import signal
import subprocess
import time
import zipfile

CATEGORIES = {'errored': 'errorCount', 'timeouted': 'timeOutCount', 'syntaxErrors': 'syntaxErrorCount'}
OUTPUT_LIMIT = 2 * 1024 * 1024
CAPTURE_LIMIT = 64 * 1024


def digest(data):
    return hashlib.sha256(data).hexdigest()


def capture(command, root, timeout):
    started = time.monotonic()
    output = {'stdout': bytearray(), 'stderr': bytearray()}
    sizes = dict.fromkeys(output, 0)
    termination = 'exited'
    with subprocess.Popen(command, cwd=root, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                          start_new_session=True) as process, selectors.DefaultSelector() as selector:
        assert process.stdout is not None and process.stderr is not None
        selector.register(process.stdout, selectors.EVENT_READ, 'stdout')
        selector.register(process.stderr, selectors.EVENT_READ, 'stderr')
        try:
            while selector.get_map() or process.poll() is None:
                remaining = timeout - (time.monotonic() - started)
                if remaining <= 0:
                    termination = 'timeout'
                    break
                if not selector.get_map():
                    try:
                        process.wait(timeout=remaining)
                    except subprocess.TimeoutExpired:
                        termination = 'timeout'
                    break
                for key, _ in selector.select(remaining):
                    chunk = os.read(key.fd, 65536)
                    name = key.data
                    if not chunk:
                        selector.unregister(key.fileobj)
                        continue
                    sizes[name] += len(chunk)
                    output[name].extend(chunk[:max(0, CAPTURE_LIMIT - len(output[name]))])
                if sum(sizes.values()) > OUTPUT_LIMIT:
                    termination = 'output_limit'
                    break
        finally:
            if termination != 'exited' or process.poll() is None:
                try:
                    os.killpg(process.pid, signal.SIGKILL)
                except ProcessLookupError:
                    pass
            process.wait()
        code = process.returncode
    return dict(termination=termination, exit_code=code if code >= 0 else None,
                signal=-code if code < 0 else None, elapsed_seconds=time.monotonic() - started,
                **{name: data.decode('utf-8', errors='replace') for name, data in output.items()},
                bytes_observed=sizes,
                truncated={name: sizes[name] > len(data) or termination != 'exited' for name, data in output.items()})


def population(archive, source_path, original):
    with zipfile.ZipFile(archive) as bundle:
        raw = bundle.read('mutations.json')
        report = json.loads(raw)
        summary = json.loads(bundle.read('summary.json'))['stats']
    stats = report['stats']
    if any(stats.get(key) != value for key, value in summary.items()):
        raise ValueError('summary and detailed report disagree')
    entries = []
    for status, count in CATEGORIES.items():
        if type(stats.get(count)) is not int or len(report[status]) != stats[count]:
            raise ValueError(f'mutation population mismatch: {status}')
        for entry in report[status]:
            mutant = entry['mutator']
            path = mutant['originalFilePath']
            if '/src/' not in path or 'src/' + path.rsplit('/src/', 1)[1] != source_path:
                continue
            old = mutant['originalSourceCode'].encode('utf-8')
            changed = mutant['mutatedSourceCode'].encode('utf-8')
            if old != original or old == changed:
                raise ValueError('stale or unchanged mutation source')
            fingerprint = digest(json.dumps([source_path, mutant['originalStartLine'], mutant['mutatorName'],
                                              entry['diff'].strip()], ensure_ascii=False).encode('utf-8'))
            entries.append((dict(reported_status=status, file=source_path, line=mutant['originalStartLine'],
                                 operator=mutant['mutatorName'], fingerprint=fingerprint,
                                 mutated_sha256=digest(changed)), changed))
    if not entries or len({row['fingerprint'] for row, _ in entries}) != len(entries):
        raise ValueError('empty or ambiguous replay population')
    return digest(raw), entries


def replay(root, source_path, archive, command, timeout):
    root = root.resolve()
    source = root / source_path
    if not source_path.startswith('src/') or source.suffix != '.php' or source.resolve() != source or not source.is_file():
        raise ValueError('invalid replay source path')
    original = source.read_bytes()
    report_sha, entries = population(archive, source_path, original)
    baseline = capture(command, root, timeout)
    if baseline['termination'] != 'exited' or baseline['exit_code'] != 0:
        raise RuntimeError('unmutated replay probe failed: ' + json.dumps(baseline))
    rows = []
    try:
        for row, changed in entries:
            if source.read_bytes() != original:
                raise ValueError('source changed before replay')
            try:
                source.write_bytes(changed)
                result = capture(command, root, timeout)
                rows.append(dict(row, process=result))
            finally:
                source.write_bytes(original)
    finally:
        if source.read_bytes() != original:
            raise RuntimeError('original source was not restored')
    counts = collections.Counter((row['reported_status'], row['process']['termination'],
                                  str(row['process']['exit_code']), str(row['process']['signal'])) for row in rows)
    return dict(report_sha256=report_sha, original_sha256=digest(original), timeout_seconds=timeout,
                command=command, baseline=baseline, count=len(rows), diagnostic_only=True,
                counts=[dict(reported_status=s, termination=t, exit_code=c, signal=g, count=n)
                        for (s, t, c, g), n in sorted(counts.items())], rows=rows)


def tracked_clean(root):
    if subprocess.check_output(['git', 'status', '--porcelain', '--untracked-files=no'], cwd=root).strip():
        raise ValueError('tracked checkout must be clean')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('archive', type=pathlib.Path)
    parser.add_argument('output', type=pathlib.Path)
    parser.add_argument('--evidence-run', required=True)
    parser.add_argument('--evidence-revision', required=True)
    parser.add_argument('--source', default='src/Core/Lexer/PhpLexer.php')
    parser.add_argument('--test', default='tests/Integration/LexerProgressCertificationTest.php')
    parser.add_argument('--timeout', type=int, default=5, choices=range(1, 31))
    parser.add_argument('--disposable-checkout', action='store_true', required=True)
    args = parser.parse_args()
    root = pathlib.Path.cwd().resolve()
    tracked_clean(root)
    if not args.test.startswith('tests/') or not (root / args.test).is_file() or (root / args.test).resolve() != root / args.test:
        raise ValueError('invalid test path')
    if args.output.exists():
        raise ValueError('output already exists')
    revision = subprocess.check_output(['git', 'rev-parse', 'HEAD'], text=True).strip()
    command = ['php', '-d', 'memory_limit=128M', '.kcode/vendor/bin/phpunit', '--configuration', 'phpunit.xml.dist',
               '--colors=never', '--order-by=default', '--fail-on-empty-test-suite', args.test]
    report = replay(root, args.source, args.archive, command, args.timeout)
    tracked_clean(root)
    report.update(revision=revision, evidence_revision=args.evidence_revision, evidence_run=args.evidence_run,
                  php=subprocess.check_output(['php', '-r', 'echo PHP_VERSION;'], text=True),
                  test_sha256=digest((root / args.test).read_bytes()),
                  interpretation='Independent test-process reproduction; no Infection outcome is reclassified.')
    with args.output.open('x', encoding='utf-8') as target:
        json.dump(report, target, indent=2, allow_nan=False)
        target.write('\n')
    print(json.dumps(report['counts'], indent=2))


if __name__ == '__main__':
    main()
