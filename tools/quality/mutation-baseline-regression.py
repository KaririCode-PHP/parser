#!/usr/bin/env python3
"""Compare reconciled mutation inventories without inferring individual kills."""
import argparse
import collections
import csv
import json
import re

METRICS = ('escapedCount', 'timeOutCount', 'skippedCount', 'errorCount', 'syntaxErrorCount')
STATUSES = dict(zip(('escaped', 'timed_out', 'skipped', 'errored', 'syntax_error'), METRICS))


def validate(rows, stats, metadata):
    for field in ('revision', 'baseline_configuration_sha256', 'configuration_sha256',
                  'threads', 'timeout_seconds', 'diagnostic_only', 'run_id', 'environment'):
        if field not in metadata:
            raise ValueError(f'missing metadata: {field}')
    for field in ('baseline_configuration_sha256', 'configuration_sha256'):
        if not re.fullmatch(r'[0-9a-f]{64}', metadata[field]):
            raise ValueError(f'invalid configuration digest: {field}')
    if not isinstance(metadata['run_id'], str) or not metadata['run_id']:
        raise ValueError('missing run identity')
    counts = collections.Counter()
    groups = collections.defaultdict(list)
    for row in rows:
        if (row['revision'], row['run_id']) != (metadata['revision'], metadata['run_id']):
            raise ValueError('inventory provenance mismatch')
        if row['observed_status'] not in STATUSES:
            raise ValueError('unexpected inventory status')
        if not re.fullmatch(r'[0-9a-f]{64}', row['fingerprint']):
            raise ValueError('invalid fingerprint')
        counts[row['observed_status']] += 1
        groups[row['fingerprint']].append(row)
    for status, metric in STATUSES.items():
        if type(stats[metric]) is not int or stats[metric] < 0 or counts[status] != stats[metric]:
            raise ValueError(f'inventory count mismatch: {metric}')
    return groups


def compare(before, after, old_stats, new_stats, old_meta, new_meta, axis='baseline'):
    old = validate(before, old_stats, old_meta)
    new = validate(after, new_stats, new_meta)
    if old_meta['run_id'] == new_meta['run_id']:
        raise ValueError('cannot compare an execution to itself')
    for key in ('platform', 'python', 'php', 'composer', 'php_modules', 'cpu_count', 'dependency_digests'):
        if key not in old_meta['environment'] or key not in new_meta['environment']:
            raise ValueError(f'missing environment evidence: {key}')
        if old_meta['environment'][key] != new_meta['environment'][key]:
            raise ValueError(f'incompatible environment: {key}')
    if axis != 'baseline' and (not old_meta['environment'].get('execution_id') or
            old_meta['environment']['execution_id'] != new_meta['environment'].get('execution_id')):
        raise ValueError('controlled experiment requires one benchmark session')
    if old_meta['baseline_configuration_sha256'] != new_meta['baseline_configuration_sha256']:
        raise ValueError('baseline configuration mismatch')
    if old_meta['diagnostic_only'] is not True or new_meta['diagnostic_only'] is not True:
        raise ValueError('expected diagnostic executions')
    changed = {key for key in ('threads', 'timeout_seconds') if old_meta[key] != new_meta[key]}
    allowed = {'baseline': set(), 'timeout': {'timeout_seconds'}, 'concurrency': {'threads'}}[axis]
    if changed != allowed:
        raise ValueError('unexpected experimental parameter change')
    if axis == 'baseline' and old_meta['configuration_sha256'] != new_meta['configuration_sha256']:
        raise ValueError('configuration mismatch')
    if axis != 'baseline' and old_meta['revision'] != new_meta['revision']:
        raise ValueError('controlled experiment requires same revision')
    if axis != 'baseline' and old_meta['configuration_sha256'] == new_meta['configuration_sha256']:
        raise ValueError('changed experiment has identical configuration digest')
    transitions = collections.Counter()
    details = []
    for fingerprint in sorted(old.keys() | new.keys()):
        left, right = old.get(fingerprint, []), new.get(fingerprint, [])
        if len(left) > 1 or len(right) > 1:
            transition = 'ambiguous_fingerprint'
        elif not left:
            transition = 'newly_reported'
        elif not right:
            transition = 'no_longer_reported'
        else:
            transition = left[0]['observed_status'] + '->' + right[0]['observed_status']
        transitions[transition] += 1
        details.append(dict(fingerprint=fingerprint, transition=transition,
                            before=[row['observed_status'] for row in left],
                            after=[row['observed_status'] for row in right]))
    return dict(axis=axis, before_revision=old_meta['revision'], after_revision=new_meta['revision'],
                metric_deltas={metric: new_stats[metric] - old_stats[metric] for metric in METRICS},
                transition_counts=dict(transitions), transitions=details,
                interpretation='Unreported mutations are not proven killed; fingerprints include line and diff.')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('before_inventory')
    parser.add_argument('after_inventory')
    parser.add_argument('before_summary')
    parser.add_argument('after_summary')
    parser.add_argument('before_metadata')
    parser.add_argument('after_metadata')
    parser.add_argument('output')
    parser.add_argument('--axis', choices=('baseline', 'timeout', 'concurrency'), default='baseline')
    args = parser.parse_args()
    inventories = []
    for path in (args.before_inventory, args.after_inventory):
        with open(path, encoding='utf-8-sig', newline='') as source:
            inventories.append(list(csv.DictReader(source)))
    documents = []
    for path in (args.before_summary, args.after_summary, args.before_metadata, args.after_metadata):
        with open(path, encoding='utf-8') as source:
            documents.append(json.load(source))
    result = compare(*inventories, documents[0]['stats'], documents[1]['stats'],
                     documents[2], documents[3], args.axis)
    with open(args.output, 'w', encoding='utf-8') as target:
        json.dump(result, target, indent=2, allow_nan=False)
        target.write('\n')


if __name__ == '__main__':
    main()
