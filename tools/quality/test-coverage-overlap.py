#!/usr/bin/env python3
"""Identify identical observed line-coverage sets, not equivalent tests."""
import argparse
import collections
import json
import math


def candidates(profile, coverage):
    if any(profile[key] != coverage[key] for key in ('revision', 'run_id')):
        raise ValueError('evidence provenance mismatch')
    timings = collections.defaultdict(list)
    for test in profile['tests']:
        seconds = test['seconds']
        if isinstance(seconds, bool) or not isinstance(seconds, (int, float)) or not math.isfinite(seconds) or seconds < 0:
            raise ValueError('invalid duration')
        timings[(test['class_name'], test['test'])].append(seconds)
    lines = collections.defaultdict(set)
    unresolved = set()
    for file, entries in coverage['lines'].items():
        for line, tests in entries.items():
            for test in tests:
                identity = (test['class_name'], test['test'])
                if identity[0] == '@unresolved-coverage-id':
                    unresolved.add(identity)
                    continue
                if len(timings.get(identity, [])) != 1:
                    unresolved.add(identity)
                    continue
                lines[identity].add((file, int(line)))
    groups = collections.defaultdict(list)
    for identity, observed in lines.items():
        if observed:
            groups[frozenset(observed)].append(identity)
    result = []
    for observed, identities in groups.items():
        if len(identities) < 2:
            continue
        tests = [dict(class_name=owner, test=name, seconds=timings[(owner, name)][0])
                 for owner, name in sorted(identities)]
        result.append(dict(line_count=len(observed), tests=tests,
                           total_baseline_seconds=math.fsum(t['seconds'] for t in tests)))
    result.sort(key=lambda group: (-group['total_baseline_seconds'],
                                   [(t['class_name'], t['test']) for t in group['tests']]))
    return dict(revision=profile['revision'], run_id=profile['run_id'],
                groups=result, unresolved_identity_count=len(unresolved),
                tests_without_resolved_coverage=sum(identity not in lines for identity in timings),
                interpretation='Identical observed line coverage only; no test is proven redundant or removable.')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ('profile', 'coverage', 'output'):
        parser.add_argument(name)
    args = parser.parse_args()
    with open(args.profile, encoding='utf-8') as source:
        profile = json.load(source)
    with open(args.coverage, encoding='utf-8') as source:
        coverage = json.load(source)
    with open(args.output, 'w', encoding='utf-8') as target:
        json.dump(candidates(profile, coverage), target, indent=2, allow_nan=False)
        target.write('\n')


if __name__ == '__main__':
    main()
