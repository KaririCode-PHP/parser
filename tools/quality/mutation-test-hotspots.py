#!/usr/bin/env python3
"""Rank baseline test hotspots by exposure to unresolved mutation outcomes."""
import argparse
import collections
import json
import math


def hotspots(profile, correlation):
    if any(profile[key] != correlation[key] for key in ('revision', 'run_id')):
        raise ValueError('evidence provenance mismatch')
    samples = collections.defaultdict(list)
    for test in profile['tests']:
        seconds = test['seconds']
        if isinstance(seconds, bool) or not isinstance(seconds, (float, int)) or not math.isfinite(seconds) or seconds < 0:
            raise ValueError('invalid duration')
        samples[(test['class_name'], test['test'])].append(seconds)
    exposure = collections.defaultdict(collections.Counter)
    seen = set()
    for mutant in correlation['mutations']:
        key = mutant['fingerprint']
        if key in seen:
            raise ValueError('ambiguous mutation fingerprint')
        seen.add(key)
        identities = set()
        for test in mutant['covering_tests']:
            if test['timing_status'] != 'matched':
                continue
            identity = (test['class_name'], test['test'])
            values = samples.get(identity, [])
            if len(values) != 1 or test['seconds'] != values[0]:
                raise ValueError('correlation timing mismatch')
            identities.add(identity)
        for identity in identities:
            exposure[identity][mutant['observed_status']] += 1
    rows = []
    for identity, counts in exposure.items():
        seconds = samples[identity][0]
        count = sum(counts.values())
        rows.append(dict(class_name=identity[0], test=identity[1], baseline_seconds=seconds,
                         mutation_exposure=count, observed_statuses=dict(counts),
                         exposure_weighted_seconds=seconds * count))
    rows.sort(key=lambda row: (-row['exposure_weighted_seconds'], row['class_name'], row['test']))
    return dict(revision=profile['revision'], run_id=profile['run_id'], hotspots=rows,
                interpretation='Ranking proxy from baseline coverage; not measured mutant execution cost.')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ('profile', 'correlation', 'output'):
        parser.add_argument(name)
    args = parser.parse_args()
    with open(args.profile, encoding='utf-8') as source:
        profile = json.load(source)
    with open(args.correlation, encoding='utf-8') as source:
        correlation = json.load(source)
    result = hotspots(profile, correlation)
    with open(args.output, 'w', encoding='utf-8') as target:
        json.dump(result, target, indent=2, allow_nan=False)
        target.write('\n')


if __name__ == '__main__':
    main()
