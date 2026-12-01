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
    strict_exit_pass = type(strict_exit) is int and strict_exit == 0
    strict_pass = strict_exit_pass and unresolved == {}
    complete = gates_pass and strict_pass and unobserved == []
    return dict(gates_pass=gates_pass, strict_mutation_exit_pass=strict_exit_pass,
                strict_mutation_pass=strict_pass,
                integral_certification='passed' if complete else 'pending',
                unresolved_node_kinds=unobserved, unresolved_mutation_counts=unresolved)


def run_stage(command, log_path):
    with log_path.open('wb') as log:
        try:
            return subprocess.run(command, stdout=log, stderr=subprocess.STDOUT, check=False).returncode
        except OSError as exc:
            log.write(f'Unable to launch stage: {exc}\n'.encode('utf-8'))
            return 127


def read_json(path):
    return json.loads(path.read_text(encoding='utf-8'))


def strict_evidence(case, revision, config_digest):
    metadata = read_json(case / 'metadata.json')
    if (metadata['revision'] != revision or type(metadata['threads']) is not int
            or metadata['threads'] != 2 or type(metadata['timeout_seconds']) is not int
            or metadata['timeout_seconds'] != 5 or metadata['diagnostic_only'] is not True
            or not isinstance(metadata['run_id'], str) or not metadata['run_id']
            or type(metadata['exit_code']) is not int):
        raise ValueError('strict mutation provenance or configuration mismatch')
    if metadata['configuration_sha256'] != config_digest or metadata['baseline_configuration_sha256'] != config_digest:
        raise ValueError('strict mutation configuration digest mismatch')
    with (case / 'inventory.csv').open(encoding='utf-8-sig', newline='') as source:
        rows = list(csv.DictReader(source))
    if any((row['revision'], row['run_id']) != (revision, metadata['run_id']) for row in rows):
        raise ValueError('mutation inventory provenance mismatch')
    stats = reconciled_report_stats(read_json(case / 'summary.json'), read_json(case / 'mutations.json'))
    return metadata['exit_code'], reconcile_outcomes(stats, rows)


def collect_evidence(root, case, revision, stages, config_path):
    errors = {}
    unobserved = raw_unobserved = representations = unresolved = strict_exit = None
    if stages.get('node_kind_census') == 0:
        try:
            census = read_json(root / 'node_kind_census.log')
            unobserved = validate_node_kind_census(census)
            raw_unobserved = census['unobserved']
            representations = census['verified_alternative_representations']
        except (OSError, ValueError, KeyError, TypeError, AttributeError, OverflowError) as exc:
            errors['node_kind_census'] = str(exc)
    if stages.get('strict_mutation') == 0 and stages.get('mutation_manifest') == 0:
        try:
            config_digest = hashlib.sha256(config_path.read_bytes()).hexdigest()
            strict_exit, unresolved = strict_evidence(case, revision, config_digest)
        except (OSError, ValueError, KeyError, TypeError, AttributeError, OverflowError) as exc:
            errors['strict_mutation'] = str(exc)
    report = dict(revision=revision, stage_exit_codes=stages,
                  unobserved_node_kinds=raw_unobserved, verified_alternative_node_kinds=representations,
                  evidence_errors=errors, **verdict(stages, unobserved, unresolved, strict_exit))
    if errors:
        report['integral_certification'] = 'pending'
    return report


def main():
    root = pathlib.Path('build/p0-certification')
    root.mkdir(parents=True, exist_ok=False)
    revision = subprocess.check_output(['git', 'rev-parse', 'HEAD'], text=True).strip()
    stages = {}
    for name, command in STAGES.items():
        stages[name] = run_stage(command, root / f'{name}.log')
        print(f'{name}: {stages[name]}', flush=True)

    report = collect_evidence(root, pathlib.Path('build/timeout-benchmark/timeout-5'),
                              revision, stages, pathlib.Path('infection.json5'))
    try:
        report['host_php'] = subprocess.check_output(['php', '-r', 'echo PHP_VERSION;'], text=True).strip()
    except (OSError, subprocess.SubprocessError) as exc:
        report['host_php'] = None
        report['evidence_errors']['host_php'] = str(exc)
        report['integral_certification'] = 'pending'
    (root / 'certification.json').write_text(json.dumps(report, indent=2) + '\n', encoding='utf-8')
    print(json.dumps(report, indent=2))
    return 0 if report['integral_certification'] == 'passed' else 1


if __name__ == '__main__':
    sys.exit(main())
