#!/usr/bin/env python3
"""Join same-revision mutation inventory, PHPUnit timing and line coverage evidence.

Coverage input is a JSON object with revision, run_id and lines:
{"src/Foo.php": {"12": [{"class_name": "ExampleTest", "test": "testFoo"}]}}.
This is an explicit interchange contract, not a claim of Infection test selection.
"""
import argparse
import collections
import csv
import json
import math
import pathlib


def resolve_identity(owner, name, timings):
    if owner != '@unresolved-coverage-id':
        return owner, name, 'direct'
    cls, separator, method_dataset = name.partition('::')
    method, marker, dataset = method_dataset.partition('#')
    if not separator or not marker or not cls or not method:
        return owner, name, 'unresolved'
    candidates = [(cls, f'{method} with data set "{dataset}"')]
    if dataset.isascii() and dataset.isdecimal() and str(int(dataset)) == dataset:
        candidates.append((cls, f'{method} with data set #{dataset}'))
    matches = [candidate for candidate in candidates if candidate in timings]
    if len(matches) != 1:
        return owner, name, 'ambiguous' if matches else 'unresolved'
    return *matches[0], 'dataset_resolved'


def correlate(rows, profile, coverage, revision, run_id):
    for document in (profile, coverage):
        if document.get('revision') != revision or str(document.get('run_id')) != run_id:
            raise ValueError('evidence revision/run mismatch')
    timings = collections.defaultdict(list)
    for test in profile['tests']:
        seconds = test['seconds']
        if not isinstance(seconds, (int, float)) or isinstance(seconds, bool) or not math.isfinite(seconds) or seconds < 0:
            raise ValueError('invalid duration')
        timings[(test['class_name'], test['test'])].append(seconds)
    result = []
    for row in rows:
        if row['revision'] != revision or row['run_id'] != run_id:
            raise ValueError('inventory revision/run mismatch')
        path = row['file']
        if not path.startswith('src/') or '..' in pathlib.PurePosixPath(path).parts:
            raise ValueError('invalid source path')
        line = str(int(row['line']))
        covered = coverage['lines'].get(path, {}).get(line)
        tests = []
        for owner, name in sorted({(item['class_name'], item['test']) for item in covered or []}):
            owner, name, identity_status = resolve_identity(owner, name, timings)
            samples = timings.get((owner, name), []) if identity_status not in ('ambiguous', 'unresolved') else []
            tests.append(dict(class_name=owner, test=name,
                              identity_status=identity_status,
                              seconds=samples[0] if len(samples) == 1 else None,
                              timing_status='matched' if len(samples) == 1 else 'ambiguous' if samples else 'missing'))
        complete = bool(tests) and all(test['seconds'] is not None for test in tests)
        result.append(dict(mutant_id=row['mutant_id'], fingerprint=row['fingerprint'],
                           file=path, line=int(line), observed_status=row['observed_status'],
                           coverage_status='missing' if covered is None else 'covered' if covered else 'no_covering_tests_reported',
                           covering_tests=tests,
                           baseline_test_seconds=math.fsum(test['seconds'] for test in tests) if complete else None))
    return dict(revision=revision, run_id=run_id, mutation_count=len(result),
                coverage_counts=dict(collections.Counter(row['coverage_status'] for row in result)),
                interpretation='Baseline line coverage and timing only; not actual mutant execution or root cause.',
                mutations=result)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('inventory')
    parser.add_argument('profile')
    parser.add_argument('coverage')
    parser.add_argument('revision')
    parser.add_argument('run_id')
    parser.add_argument('output')
    args = parser.parse_args()
    with open(args.inventory, encoding='utf-8-sig', newline='') as source:
        rows = list(csv.DictReader(source))
    with open(args.profile, encoding='utf-8') as source:
        profile = json.load(source)
    with open(args.coverage, encoding='utf-8') as source:
        coverage = json.load(source)
    result = correlate(rows, profile, coverage, args.revision, args.run_id)
    with open(args.output, 'w', encoding='utf-8') as target:
        json.dump(result, target, indent=2, allow_nan=False)
        target.write('\n')


if __name__ == '__main__':
    main()
