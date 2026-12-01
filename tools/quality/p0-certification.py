#!/usr/bin/env python3
"""Run P0 certification checks and report unresolved evidence without waivers."""
import collections
import csv
import json
import hashlib
import pathlib
import subprocess
import sys

from node_kind_validation import validate_node_kind_census

STAGES = {
    'style': ['composer', 'cs-check'],
    'phpstan': ['composer', 'phpstan'],
    'psalm': ['composer', 'psalm'],
    'complexity': ['composer', 'complexity'],
    'tests': ['composer', 'test'],
    'fuzz': ['composer', 'fuzz-isolated'],
    'differential': ['php', 'tools/quality/differential.php'],
    'roundtrip': ['php', 'tools/quality/roundtrip.php'],
    'node_kind_validation_tests': [sys.executable, 'tools/quality/test-node-kind-validation.py'],
    'node_kind_census': ['php', 'tools/quality/node-kind-census.php'],
    'security': ['composer', 'security'],
    'semantic_performance': ['php', 'tools/quality/semantic-performance.php'],
    'strict_mutation': [sys.executable, 'tools/quality/mutation-timeout-benchmark.py', '--timeouts', '5'],
    'mutation_manifest': [sys.executable, 'tools/quality/verify-mutation-manifest.py', 'build/timeout-benchmark'],
}


STATUS_METRICS = {
    'escaped': 'escapedCount', 'timed_out': 'timeOutCount',
    'skipped': 'skippedCount', 'errored': 'errorCount',
    'syntax_error': 'syntaxErrorCount',
}
AGGREGATE_METRICS = ('killedCount', 'killedByStaticAnalysisCount', 'notCoveredCount', 'ignoredCount')


REPORT_LISTS = {
    'killedCount': 'killed', 'killedByStaticAnalysisCount': 'killedByStaticAnalysis',
    'notCoveredCount': 'uncovered', 'ignoredCount': 'ignored',
    'escapedCount': 'escaped', 'timeOutCount': 'timeouted',
    'errorCount': 'errored', 'syntaxErrorCount': 'syntaxErrors',
}


def reconciled_report_stats(summary, report):
    """Use detailed stats; the pinned Infection summary omits static-analysis kills."""
    stats = report['stats']
    summary_stats = summary['stats']
    required = {'totalMutantsCount', 'skippedCount', *REPORT_LISTS} - {'killedByStaticAnalysisCount'}
    if not required.issubset(summary_stats) or any(
            key not in stats or stats[key] != value for key, value in summary_stats.items()):
        raise ValueError('mutation summary and detailed report disagree')
    for metric, key in REPORT_LISTS.items():
        if type(stats.get(metric)) is not int or not isinstance(report.get(key), list) or len(report[key]) != stats[metric]:
            raise ValueError(f'mutation detail count mismatch: {key}')
    return stats


def reconcile_outcomes(stats, rows):
    fields = ('totalMutantsCount', *AGGREGATE_METRICS, *STATUS_METRICS.values())
    if any(type(stats.get(key)) is not int or stats[key] < 0 for key in fields):
        raise ValueError('invalid or missing mutation counts')
    total = stats['totalMutantsCount']
    if total == 0 or sum(stats[key] for key in fields[1:]) != total:
        raise ValueError('empty or unreconciled generated mutation population')
    observed = collections.Counter(row['observed_status'] for row in rows)
    expected = {status: stats[metric] for status, metric in STATUS_METRICS.items() if stats[metric]}
    if dict(observed) != expected:
        raise ValueError('inventory and aggregate mutation counts differ')
    for status, metric in [('not_covered', 'notCoveredCount'), ('ignored', 'ignoredCount'),
                           ('static_analysis_killed', 'killedByStaticAnalysisCount')]:
        if stats[metric]:
            expected[status] = stats[metric]
    return expected


def verdict(stages, unobserved, unresolved, strict_exit):
    gates_pass = set(stages) == set(STAGES) and all(type(code) is int and code == 0 for code in stages.values())
    strict_pass = type(strict_exit) is int and strict_exit == 0
    complete = gates_pass and strict_pass and unobserved == [] and unresolved == {}
    return dict(gates_pass=gates_pass, strict_mutation_pass=strict_pass,
                integral_certification='passed' if complete else 'pending',
                unresolved_node_kinds=unobserved, unresolved_mutation_counts=unresolved)


def main():
    root = pathlib.Path('build/p0-certification')
    root.mkdir(parents=True, exist_ok=False)
    revision = subprocess.check_output(['git', 'rev-parse', 'HEAD'], text=True).strip()
    stages = {}
    for name, command in STAGES.items():
        with (root / f'{name}.log').open('wb') as log:
            stages[name] = subprocess.run(command, stdout=log, stderr=subprocess.STDOUT, check=False).returncode
        print(f'{name}: {stages[name]}', flush=True)

    unobserved = None
    raw_unobserved = None
    representations = None
    unresolved = None
    strict_exit = None
    if stages['node_kind_census'] == 0:
        census = json.loads((root / 'node_kind_census.log').read_text())
        unobserved = validate_node_kind_census(census)
        raw_unobserved = census['unobserved']
        representations = census['verified_alternative_representations']
    case = pathlib.Path('build/timeout-benchmark/timeout-5')
    if stages['strict_mutation'] == 0 and stages['mutation_manifest'] == 0:
        metadata = json.loads((case / 'metadata.json').read_text())
        if metadata['revision'] != revision or metadata['threads'] != 2 or metadata['timeout_seconds'] != 5:
            raise ValueError('strict mutation provenance or configuration mismatch')
        config_digest = hashlib.sha256(pathlib.Path('infection.json5').read_bytes()).hexdigest()
        if metadata['configuration_sha256'] != config_digest or metadata['baseline_configuration_sha256'] != config_digest:
            raise ValueError('strict mutation configuration digest mismatch')
        strict_exit = metadata['exit_code']
        with (case / 'inventory.csv').open(encoding='utf-8-sig', newline='') as source:
            rows = list(csv.DictReader(source))
        if any((row['revision'], row['run_id']) != (revision, metadata['run_id']) for row in rows):
            raise ValueError('mutation inventory provenance mismatch')
        summary = json.loads((case / 'summary.json').read_text())
        details = json.loads((case / 'mutations.json').read_text())
        stats = reconciled_report_stats(summary, details)
        unresolved = reconcile_outcomes(stats, rows)
    report = dict(revision=revision, stage_exit_codes=stages,
                  unobserved_node_kinds=raw_unobserved, verified_alternative_node_kinds=representations,
                  host_php=subprocess.check_output(['php', '-r', 'echo PHP_VERSION;'], text=True),
                  **verdict(stages, unobserved, unresolved, strict_exit))
    (root / 'certification.json').write_text(json.dumps(report, indent=2) + '\n')
    print(json.dumps(report, indent=2))
    return 0 if report['integral_certification'] == 'passed' else 1


if __name__ == '__main__':
    sys.exit(main())
