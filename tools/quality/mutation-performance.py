#!/usr/bin/env python3
"""Compare diagnostic Infection trials; never infer kills from missing IDs."""
import argparse
import collections
import json
import pathlib
import re
import xml.etree.ElementTree as ET

HEADER = re.compile(r'^\d+\) .*/(src/[^:\n]+):(\d+)\s+\[M\] (\S+) \[ID\] ([a-f0-9]+)$', re.M)
SECTIONS = re.compile(r'^(Escaped|Timed Out|Skipped) mutants:\n=+\n', re.M)
COUNTS = ('killedCount', 'notCoveredCount', 'escapedCount', 'errorCount',
          'syntaxErrorCount', 'skippedCount', 'ignoredCount', 'timeOutCount')


def timings(junit):
    classes = collections.defaultdict(lambda: {'tests': 0, 'seconds': 0.0})
    for node in ET.parse(junit).iter('testcase'):
        name = node.get('class') or node.get('classname')
        if not name:
            raise ValueError('JUnit testcase has no class')
        value = classes[name]
        value['tests'] += 1
        value['seconds'] += float(node.get('time', '0'))
    if not classes:
        raise ValueError('JUnit contains no test cases')
    return [{'class': name, **value} for name, value in
            sorted(classes.items(), key=lambda x: (-x[1]['seconds'], x[0]))]


def trial(directory):
    stats = json.loads((directory / 'summary.json').read_text())['stats']
    if sum(stats[key] for key in COUNTS) != stats['totalMutantsCount']:
        raise ValueError('inconsistent mutation totals')
    config = (directory / 'infection.json5').read_text()
    log = (directory / 'infection.log').read_text()
    sections = SECTIONS.split(log)
    by_id = {}
    counts = collections.Counter()
    paths = collections.Counter()
    for i in range(1, len(sections), 2):
        status = sections[i].lower().replace(' ', '_')
        for match in HEADER.finditer(sections[i + 1]):
            path, _, _, mutation = match.groups()
            if mutation in by_id:
                raise ValueError('duplicate mutation ID in text log')
            by_id[mutation] = status
            counts[status] += 1
            if status == 'skipped':
                paths[path] += 1
    for status, key in [('escaped', 'escapedCount'), ('timed_out', 'timeOutCount'), ('skipped', 'skippedCount')]:
        if counts[status] != stats[key]:
            raise ValueError(f'mutation log count mismatch: {status}')
    total = stats['totalMutantsCount']
    result = dict(stats=stats, test_kill_ratio=round(100 * stats['killedCount'] / total, 4),
                  skipped_by_file=dict(paths.most_common()),
                  exit_code=int((directory / 'exit-code.txt').read_text()))
    return result, by_id, config


def compare(root):
    baseline, baseline_ids, baseline_config = trial(root / 'strict-5')
    candidate, candidate_ids, candidate_config = trial(root / 'strict-15')
    expected, count = re.subn(r'("timeout"\s*:\s*)5\b', r'\g<1>15', baseline_config)
    if count != 1 or expected != candidate_config:
        raise ValueError('experiments must differ only in timeout')
    if baseline['stats']['totalMutantsCount'] != candidate['stats']['totalMutantsCount']:
        raise ValueError('different mutation population')
    transitions = collections.Counter(candidate_ids.get(mid, 'not_in_residual_text')
                                      for mid, status in baseline_ids.items() if status == 'skipped')
    return dict(baseline=baseline, candidate=candidate,
                baseline_skipped_transitions=dict(transitions),
                warning='not_in_residual_text is not evidence of a kill; inspect JSON for individual outcomes')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest='command', required=True)
    timing = commands.add_parser('timings')
    timing.add_argument('junit', type=pathlib.Path)
    comparison = commands.add_parser('compare')
    comparison.add_argument('root', type=pathlib.Path)
    args = parser.parse_args()
    result = timings(args.junit) if args.command == 'timings' else compare(args.root)
    print(json.dumps(result, indent=2))


if __name__ == '__main__':
    main()
