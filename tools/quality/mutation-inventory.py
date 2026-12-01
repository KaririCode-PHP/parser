#!/usr/bin/env python3
"""Reconcile pinned Infection JSON and text artifacts; never infer equivalence."""
import argparse
import collections
import csv
import hashlib
import json
import re
import zipfile

HEADER = re.compile(r'^\d+\) .*/(src/[^:\n]+):(\d+)\s+\[M\] (\S+) \[ID\] ([a-f0-9]+)$', re.M)
SECTIONS = re.compile(r'^(Escaped|Timed Out|Skipped) mutants:\n=+\n', re.M)


def priority(path):
    if path.startswith('src/Semantic/'):
        return 'P0-semantic'
    if path.startswith(('src/Lexer/', 'src/Parser/', 'src/Token/')):
        return 'P0-syntax'
    if path.startswith(('src/AST/', 'src/Visitor/')):
        return 'P0-structure'
    return 'review'


FIELDS = ['revision', 'run_id', 'mutant_id', 'fingerprint', 'file', 'line', 'operator',
          'observed_status', 'review_priority', 'disposition', 'diff', 'process_output',
          'execution_cause', 'cause_evidence']


def execution_cause(status, output):
    """Classify observed evidence, not conjectured root causes."""
    if status == 'escaped':
        return 'not_execution_failure', 'Infection escaped status'
    if status == 'timed_out':
        return 'timeout_observed', 'Infection timed-out status'
    if status == 'syntax_error':
        return 'syntax_error_observed', 'Infection syntax-error status'
    if status == 'skipped':
        return 'skip_reason_unreported', 'Infection skipped status; no per-mutant cause in text report'
    if status != 'errored':
        raise ValueError(f'unsupported mutation status: {status}')
    patterns = [
        ('php_memory_limit', r'Allowed memory size of \d+ bytes exhausted'),
        ('php_parse_error', r'(?:PHP )?Parse error:'),
        ('php_fatal_error', r'(?:PHP )?Fatal error:'),
    ]
    for cause, pattern in patterns:
        match = re.search(pattern, output, re.I)
        if match:
            return cause, match.group(0)
    return 'execution_error_unclassified', 'Infection errored status; no recognized process evidence'


def inventory(archive, revision, run):
    with zipfile.ZipFile(archive) as z:
        summary = json.loads(z.read('summary.json'))['stats']
        report = json.load(z.open('mutations.json'))
        log = z.read('infection.log').decode('utf-8')
    stats = report['stats']
    for key, value in summary.items():
        if stats.get(key) != value:
            raise ValueError(f'summary mismatch: {key}')
    rows = []
    def add(path, line, operator, mutant_id, status, diff, output=''):
        diff = diff.strip()
        fingerprint = hashlib.sha256(json.dumps([path, int(line), operator, diff], ensure_ascii=False).encode()).hexdigest()
        cause, evidence = execution_cause(status, output)
        rows.append(dict(revision=revision, run_id=run, mutant_id=mutant_id, fingerprint=fingerprint,
                         file=path, line=int(line), operator=operator, observed_status=status,
                         review_priority=priority(path), disposition='pending_review' if status == 'escaped' else 'execution_inconclusive',
                         diff=diff, process_output=output, execution_cause=cause, cause_evidence=evidence))
    sections = SECTIONS.split(log)
    for i in range(1, len(sections), 2):
        status = sections[i].lower().replace(' ', '_')
        body = sections[i + 1]
        matches = list(HEADER.finditer(body))
        for j, match in enumerate(matches):
            path, line, op, mutant_id = match.groups()
            end = matches[j + 1].start() if j + 1 < len(matches) else len(body)
            add(path, line, op, mutant_id, status, body[match.end():end])
    for status, key in [('errored', 'errored'), ('syntax_error', 'syntaxErrors')]:
        for item in report[key]:
            mutant = item['mutator']
            path = 'src/' + mutant['originalFilePath'].rsplit('/src/', 1)[1]
            # JSON does not expose the actual Infection ID. Keep it blank.
            add(path, mutant['originalStartLine'], mutant['mutatorName'], '', status,
                item['diff'], item.get('processOutput', ''))
    counts = collections.Counter(row['observed_status'] for row in rows)
    expected = {'escaped': stats['escapedCount'], 'timed_out': stats['timeOutCount'],
                'skipped': stats['skippedCount'], 'errored': stats['errorCount'],
                'syntax_error': stats['syntaxErrorCount']}
    if any(counts[k] != v for k, v in expected.items()):
        raise ValueError(f'count mismatch: {counts} != {expected}')
    ids = [row['mutant_id'] for row in rows if row['mutant_id']]
    if len(ids) != len(set(ids)):
        raise ValueError('duplicate reported mutation ID')
    # Match JSON records to exact text-log diffs, not just the totals.
    for status, key in [('escaped', 'escaped'), ('timed_out', 'timeouted')]:
        actual = collections.Counter((row['file'], row['line'], row['operator'], row['diff'])
                                     for row in rows if row['observed_status'] == status)
        reference = collections.Counter(('src/' + x['mutator']['originalFilePath'].rsplit('/src/', 1)[1],
                                         x['mutator']['originalStartLine'], x['mutator']['mutatorName'], x['diff'].strip())
                                        for x in report[key])
        if actual != reference:
            raise ValueError(f'JSON/log diff mismatch: {status}')
    return rows, stats


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('archive')
    parser.add_argument('revision')
    parser.add_argument('run')
    parser.add_argument('output')
    args = parser.parse_args()
    rows, stats = inventory(args.archive, args.revision, args.run)
    with open(args.output, 'w', encoding='utf-8-sig', newline='') as f:
        writer = csv.DictWriter(f, fieldnames=FIELDS)
        writer.writeheader()
        writer.writerows(rows)
    print(json.dumps({'stats': stats, 'inventory_rows': len(rows), 'counts': dict(collections.Counter(row['observed_status'] for row in rows)), 'execution_causes': dict(collections.Counter(row['execution_cause'] for row in rows))}, indent=2))


if __name__ == '__main__':
    main()
