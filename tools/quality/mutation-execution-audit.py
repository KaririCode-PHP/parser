#!/usr/bin/env python3
"""Independently lint unresolved Infection sources without executing mutants."""
import argparse
import collections
import hashlib
import json
import pathlib
import subprocess
import tempfile
import zipfile

CATEGORIES = {'timeouted': 'timeOutCount', 'errored': 'errorCount', 'syntaxErrors': 'syntaxErrorCount'}


def digest(data):
    return hashlib.sha256(data).hexdigest()


def lint(source):
    with tempfile.TemporaryDirectory() as directory:
        pathlib.Path(directory, 'source.php').write_bytes(source.encode('utf-8'))
        result = subprocess.run(['php', '-n', '-d', 'memory_limit=128M', '-l', 'source.php'],
                                cwd=directory, capture_output=True, text=True, timeout=10, check=False)
    return {'exit_code': result.returncode, 'output': (result.stdout + result.stderr).strip()}


def audit(archive, revision, run_id):
    with zipfile.ZipFile(archive) as bundle:
        raw = bundle.read('mutations.json')
        report = json.loads(raw)
        summary = json.loads(bundle.read('summary.json'))['stats']
    stats = report['stats']
    if any(stats.get(key) != value for key, value in summary.items()):
        raise ValueError('summary and detailed report disagree')
    rows = []
    originals = {}
    seen = set()
    counts = collections.Counter()
    for category, metric in CATEGORIES.items():
        entries = report[category]
        if type(stats.get(metric)) is not int or not isinstance(entries, list) or len(entries) != stats[metric]:
            raise ValueError(f'mutation population mismatch: {category}')
        for entry in entries:
            mutant = entry['mutator']
            path = mutant['originalFilePath'].split('/src/', 1)[-1]
            if not path or path.startswith('/') or '..' in pathlib.PurePosixPath(path).parts:
                raise ValueError('invalid source path')
            path = 'src/' + path
            original = mutant['originalSourceCode']
            changed = mutant['mutatedSourceCode']
            if not isinstance(original, str) or not isinstance(changed, str) or not original or original == changed:
                raise ValueError('missing or unchanged mutant source')
            original_hash = digest(original.encode('utf-8'))
            changed_hash = digest(changed.encode('utf-8'))
            fingerprint = digest(json.dumps([path, mutant['originalStartLine'], mutant['mutatorName'], entry['diff'].strip()], ensure_ascii=False).encode('utf-8'))
            identity = (category, fingerprint, changed_hash)
            if identity in seen:
                raise ValueError('duplicate mutant evidence')
            seen.add(identity)
            if original_hash not in originals:
                originals[original_hash] = lint(original)
            if originals[original_hash]['exit_code'] != 0:
                raise ValueError(f'original source fails lint: {path}')
            result = lint(changed)
            status = 'lint_passed' if result['exit_code'] == 0 else 'lint_failed'
            counts[f'{category}:{status}'] += 1
            rows.append(dict(reported_status=category, file=path, line=mutant['originalStartLine'],
                             operator=mutant['mutatorName'], fingerprint=fingerprint,
                             original_sha256=original_hash, mutated_sha256=changed_hash,
                             lint_status=status, lint=result))
    return dict(revision=revision, run_id=run_id, report_sha256=digest(raw),
                php=subprocess.check_output(['php', '-n', '-r', 'echo PHP_VERSION;'], text=True),
                diagnostic_only=True, mutation_count=len(rows), counts=dict(sorted(counts.items())), rows=rows)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('archive', type=pathlib.Path)
    parser.add_argument('revision')
    parser.add_argument('run_id')
    parser.add_argument('output', type=pathlib.Path)
    args = parser.parse_args()
    report = audit(args.archive, args.revision, args.run_id)
    with args.output.open('x', encoding='utf-8') as destination:
        json.dump(report, destination, indent=2)
        destination.write('\n')
    print(json.dumps(report['counts'], indent=2))


if __name__ == '__main__':
    main()
