#!/usr/bin/env python3
"""Validate correlated mutation evidence without claiming mutation kills."""
import argparse
import collections
import csv
import json
import importlib.util
import pathlib
import math


def validate(inventory, profile, coverage, correlation):
    revision = profile['revision']
    run = profile['run_id']
    if not revision or not run:
        raise ValueError('missing provenance')
    for document in (coverage, correlation):
        if (document['revision'], document['run_id']) != (revision, run):
            raise ValueError('document provenance mismatch')
    if any((row['revision'], row['run_id']) != (revision, run) for row in inventory):
        raise ValueError('inventory provenance mismatch')

    def identity(row):
        return (row['mutant_id'], row['fingerprint'], row['file'],
                int(row['line']), row['observed_status'])

    # Recompute the expected join from the original inputs, including the
    # dataset resolution contract, to catch substitutions with valid timings.
    spec = importlib.util.spec_from_file_location(
        'correlation', pathlib.Path(__file__).with_name('mutation-test-correlation.py'))
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    expected_join = module.correlate(inventory, profile, coverage, revision, run)
    if correlation != expected_join:
        raise ValueError('correlation differs from recomputed evidence join')
    mutations = correlation['mutations']
    if correlation['mutation_count'] != len(mutations):
        raise ValueError('mutation count mismatch')
    if collections.Counter(map(identity, inventory)) != collections.Counter(map(identity, mutations)):
        raise ValueError('inventory/correlation identity mismatch')
    if profile['test_count'] != len(profile['tests']) or not profile['tests']:
        raise ValueError('invalid profile test count')
    durations = collections.defaultdict(list)
    for test in profile['tests']:
        seconds = test['seconds']
        if isinstance(seconds, bool) or not isinstance(seconds, (int, float)) or not math.isfinite(seconds) or seconds < 0:
            raise ValueError('invalid test duration')
        durations[(test['class_name'], test['test'])].append(seconds)
    counts = collections.Counter()
    timing_counts = collections.Counter()
    for row in mutations:
        source = coverage['lines'].get(row['file'], {}).get(str(row['line']))
        expected = 'missing' if source is None else 'covered' if source else 'no_covering_tests_reported'
        if row['coverage_status'] != expected:
            raise ValueError('coverage status mismatch')
        counts[expected] += 1
        tests = row['covering_tests']
        raw_count = len({(item['class_name'], item['test']) for item in source or []})
        if len(tests) != raw_count:
            raise ValueError('covering test count mismatch')
        for test in tests:
            timing_counts[test['timing_status']] += 1
            samples = durations.get((test['class_name'], test['test']), [])
            if test['timing_status'] == 'matched':
                if len(samples) != 1 or test['seconds'] != samples[0]:
                    raise ValueError('matched duration not supported by profile')
            elif test['timing_status'] in ('missing', 'ambiguous'):
                if test['seconds'] is not None:
                    raise ValueError('unresolved timing has a duration')
            else:
                raise ValueError('invalid timing status')
        expected_total = math.fsum(test['seconds'] for test in tests) if tests and all(test['seconds'] is not None for test in tests) else None
        if row['baseline_test_seconds'] != expected_total:
            raise ValueError('baseline duration mismatch')
    if dict(counts) != correlation['coverage_counts']:
        raise ValueError('coverage aggregate mismatch')
    return dict(revision=revision, run_id=run, mutation_count=len(mutations),
                coverage_counts=dict(counts), timing_counts=dict(timing_counts),
                validation='structural_consistency_verified',
                interpretation='No claim of complete coverage, actual mutant selection or semantic equivalence.')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ('inventory', 'profile', 'coverage', 'correlation', 'output'):
        parser.add_argument(name)
    args = parser.parse_args()
    with open(args.inventory, encoding='utf-8-sig', newline='') as source:
        inventory = list(csv.DictReader(source))
    documents = []
    for path in (args.profile, args.coverage, args.correlation):
        with open(path, encoding='utf-8') as source:
            documents.append(json.load(source))
    result = validate(inventory, *documents)
    with open(args.output, 'w', encoding='utf-8') as target:
        json.dump(result, target, indent=2, allow_nan=False)
        target.write('\n')


if __name__ == '__main__':
    main()
