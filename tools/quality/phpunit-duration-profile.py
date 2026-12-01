#!/usr/bin/env python3
"""Summarize PHPUnit JUnit timings; not a mutation timeout predictor."""
import argparse
import collections
import json
import math
import xml.etree.ElementTree as ET


def percentile(values, percent):
    """Nearest-rank percentile, or None for an empty sample."""
    return sorted(values)[math.ceil(len(values) * percent / 100) - 1] if values else None


def profile(path, threshold):
    if not math.isfinite(threshold) or threshold <= 0:
        raise ValueError('threshold must be finite and positive')
    root = ET.parse(path).getroot()
    if root.tag not in ('testsuites', 'testsuite'):
        raise ValueError('expected a JUnit report')
    rows = []
    classes = collections.defaultdict(list)
    for case in root.iter('testcase'):
        name = case.get('name')
        owner = case.get('class') or case.get('classname')
        if not name or not owner or case.get('time') is None:
            raise ValueError('testcase missing identity or duration')
        seconds = float(case.attrib['time'])
        if not math.isfinite(seconds) or seconds < 0:
            raise ValueError('invalid testcase duration')
        outcome = next((tag for tag in ('error', 'failure', 'skipped') if case.find(tag) is not None), 'passed')
        row = dict(test=name, class_name=owner, seconds=seconds, outcome=outcome)
        rows.append(row)
        classes[owner].append(seconds)
    if not rows:
        raise ValueError('JUnit report contains no testcases')
    rows.sort(key=lambda row: (-row['seconds'], row['class_name'], row['test']))
    values = [row['seconds'] for row in rows]
    groups = [dict(class_name=owner, count=len(times), total_seconds=math.fsum(times),
                   max_seconds=max(times)) for owner, times in classes.items()]
    groups.sort(key=lambda row: (-row['total_seconds'], row['class_name']))
    return dict(test_count=len(rows), total_test_seconds=math.fsum(values),
                p50_seconds=percentile(values, 50), p95_seconds=percentile(values, 95),
                p99_seconds=percentile(values, 99), threshold_seconds=threshold,
                at_or_above_threshold=sum(value >= threshold for value in values),
                outcomes=dict(collections.Counter(row['outcome'] for row in rows)),
                classes=groups, tests=rows)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('junit')
    parser.add_argument('output')
    parser.add_argument('--threshold', type=float, default=5.0)
    parser.add_argument('--revision', required=True)
    parser.add_argument('--run-id', required=True)
    args = parser.parse_args()
    result = profile(args.junit, args.threshold)
    result.update(revision=args.revision, run_id=args.run_id)
    with open(args.output, 'w', encoding='utf-8') as output:
        json.dump(result, output, indent=2, allow_nan=False)
        output.write('\n')


if __name__ == '__main__':
    main()
