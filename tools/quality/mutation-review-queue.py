#!/usr/bin/env python3
"""Build an actionable review queue without deciding equivalence or causality."""
import argparse
import collections
import csv
import json

ROUTES = {
    'timed_out': 'timeout_reproduction',
    'errored': 'execution_error_reproduction',
    'syntax_error': 'invalid_mutant_review',
    'skipped': 'skip_reason_investigation',
    'escaped': 'semantic_counterexample_or_equivalence_review',
}


def triage(inventory, correlation, validation):
    revision, run = correlation['revision'], correlation['run_id']
    if (validation['revision'], validation['run_id']) != (revision, run):
        raise ValueError('validation provenance mismatch')
    if validation['validation'] != 'structural_consistency_verified':
        raise ValueError('unvalidated evidence')
    if len(inventory) != correlation['mutation_count'] or len(inventory) != validation['mutation_count']:
        raise ValueError('mutation count mismatch')
    def identity(row):
        return (row['fingerprint'], row['mutant_id'], row['file'],
                int(row['line']), row['observed_status'])
    indexed = collections.defaultdict(list)
    for row in correlation['mutations']:
        indexed[identity(row)].append(row)
    queue = []
    for row in inventory:
        if (row['revision'], row['run_id']) != (revision, run):
            raise ValueError('inventory provenance mismatch')
        matches = indexed[identity(row)]
        if not matches:
            raise ValueError('unmatched inventory identity')
        match = matches.pop()
        status = row['observed_status']
        queue.append(dict(fingerprint=row['fingerprint'], mutant_id=row['mutant_id'],
                          file=row['file'], line=int(row['line']), operator=row['operator'],
                          observed_status=status, route=ROUTES[status],
                          execution_cause=row['execution_cause'],
                          cause_evidence=row['cause_evidence'],
                          coverage_status=match['coverage_status'],
                          baseline_test_seconds=match['baseline_test_seconds'],
                          disposition='pending_review'))
    if any(indexed.values()):
        raise ValueError('unmatched correlation identity')
    queue.sort(key=lambda row: (row['route'], row['file'], row['line'], row['fingerprint']))
    return dict(revision=revision, run_id=run, count=len(queue),
                routes=dict(collections.Counter(row['route'] for row in queue)),
                queue=queue, interpretation='Review routing only; no mutant is certified equivalent or killed.')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ('inventory', 'correlation', 'validation', 'output'):
        parser.add_argument(name)
    args = parser.parse_args()
    with open(args.inventory, encoding='utf-8-sig', newline='') as source:
        rows = list(csv.DictReader(source))
    with open(args.correlation, encoding='utf-8') as source:
        correlation = json.load(source)
    with open(args.validation, encoding='utf-8') as source:
        validation = json.load(source)
    result = triage(rows, correlation, validation)
    with open(args.output, 'w', encoding='utf-8') as target:
        json.dump(result, target, indent=2, allow_nan=False)
        target.write('\n')


if __name__ == '__main__':
    main()
