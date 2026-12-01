#!/usr/bin/env python3
"""Compare skipped mutations with baseline timing; never infer actual selection."""
import argparse
import collections
import csv
import json
import math


def identity(row):
    return row['mutant_id'], row['fingerprint'], row['file'], int(row['line']), row['observed_status']


def audit(rows, profile, correlation, validation, timeout):
    if not math.isfinite(timeout) or timeout <= 0:
        raise ValueError('invalid timeout')
    provenance = (profile['revision'], profile['run_id'])
    if any((doc['revision'], doc['run_id']) != provenance for doc in (correlation, validation, *rows)):
        raise ValueError('evidence provenance mismatch')
    mutations = correlation['mutations']
    ids = [row['mutant_id'] for row in rows if row['mutant_id']]
    if (validation['validation'] != 'structural_consistency_verified'
            or len(rows) != correlation['mutation_count'] or len(rows) != validation['mutation_count']
            or collections.Counter(map(identity, rows)) != collections.Counter(map(identity, mutations))
            or len(set(ids)) != len(ids)
            or any(not row['mutant_id'] for row in rows if row['observed_status'] == 'skipped')):
        raise ValueError('mutation population mismatch')
    timings = collections.defaultdict(list)
    classes = collections.defaultdict(list)
    for test in profile['tests']:
        seconds = test['seconds']
        if type(seconds) not in (float, int) or not math.isfinite(seconds) or seconds < 0:
            raise ValueError('invalid baseline duration')
        timings[(test['class_name'], test['test'])].append(seconds)
        classes[test['class_name']].append(seconds)
    class_totals = {owner: math.fsum(values) for owner, values in classes.items()}
    counts = collections.Counter()
    by_file = collections.Counter()
    details = []
    for mutant in mutations:
        if mutant['observed_status'] != 'skipped':
            continue
        tests = mutant['covering_tests']
        matched = {}
        complete = bool(tests)
        for test in tests:
            if test['timing_status'] != 'matched':
                complete = False
                continue
            key = (test['class_name'], test['test'])
            samples = timings.get(key, [])
            if len(samples) != 1 or test['seconds'] != samples[0]:
                raise ValueError('baseline timing mismatch')
            matched[key] = samples[0]
        totals = [class_totals[owner] for owner in {key[0] for key in matched}]
        total = math.fsum(totals) if totals else None
        fastest = min(totals) if totals else None
        evidence = 'complete' if complete else 'partial' if tests else 'missing'
        candidate = total is not None and total >= timeout and fastest < timeout
        counts[evidence] += 1
        counts['compatible_with_aggregate_skip'] += candidate
        counts['known_case_sum_at_or_above_timeout'] += math.fsum(matched.values()) >= timeout
        by_file[mutant['file']] += 1
        details.append(dict(mutant_id=mutant['mutant_id'], fingerprint=mutant['fingerprint'],
                            file=mutant['file'], line=mutant['line'], evidence=evidence,
                            matched_tests=len(matched), matched_classes=len(totals),
                            known_case_seconds=math.fsum(matched.values()) if matched else None,
                            known_class_seconds=total, fastest_known_class_seconds=fastest,
                            compatible_with_aggregate_skip=candidate))
    return dict(revision=provenance[0], run_id=provenance[1], timeout_seconds=timeout,
                skipped_count=len(details), counts=dict(counts), by_file=dict(by_file), rows=details,
                diagnostic_only=True,
                interpretation='Baseline proxy for the nominal class-time heuristic; not actual Infection selection, root cause or proof of a kill.')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ('inventory', 'profile', 'correlation', 'validation', 'output'):
        parser.add_argument(name)
    parser.add_argument('--timeout', type=float, required=True)
    args = parser.parse_args()
    with open(args.inventory, encoding='utf-8-sig', newline='') as source:
        rows = list(csv.DictReader(source))
    docs = []
    for name in ('profile', 'correlation', 'validation'):
        with open(getattr(args, name), encoding='utf-8') as source:
            docs.append(json.load(source))
    result = audit(rows, *docs, args.timeout)
    with open(args.output, 'x', encoding='utf-8') as target:
        json.dump(result, target, indent=2, allow_nan=False)
        target.write('\n')
    print(json.dumps(result['counts'], indent=2))


if __name__ == '__main__':
    main()
