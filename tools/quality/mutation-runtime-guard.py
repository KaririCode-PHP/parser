#!/usr/bin/env python3
"""Fail-closed consumer quality and runtime guard for the ten-shard Infection lane.

DevKit authenticates reports against the exact plan, source partition and toolchain.
This guard checks the resulting global metrics; it does not claim full mutant
identity parity with a monolithic run.
"""
import argparse
import hashlib
import json
import math
import os
from pathlib import Path
import subprocess

CONFIG_SHA256 = '5e936d16ce1805a931d06f81591929e6570fec9f7193cad15a3898036cb503bd'
INFECTION = 'Infection - PHP Mutation Testing Framework version 0.35.10'
SHARDS = 10
MAX_SECONDS = 600
MAX_WORKER_SECONDS = 4500
MIN_MSI = 90.0
MIN_TEST_KILL_RATE = 90.0
COUNTS = ('killedCount', 'killedByStaticAnalysisCount', 'notCoveredCount',
          'escapedCount', 'errorCount', 'syntaxErrorCount', 'ignoredCount',
          'timeOutCount', 'skippedCount')


def require(condition, message):
    if not condition:
        raise ValueError(message)


def validate(plan, report, revision, run, sources, config_sha):
    require(config_sha == CONFIG_SHA256, 'Infection config changed; explicit quality-policy review required')
    identity = plan['identity']
    require(identity['revision'] == revision and identity['run'] == run, 'stale or foreign plan')
    require(identity['infection'] == INFECTION, 'Infection version changed; requalify toolchain')
    require(identity['files']['infection.json5'] == config_sha, 'plan config mismatch')
    require(plan['schema'] == 1 and plan['weight_model'] == 'measured_process_runtime',
            'measured history is mandatory; byte fallback is not accepted')
    require(plan['sources'] == sorted(sources) and len(sources) > 0, 'full tracked PHP source set required')
    groups = plan['groups']
    require([g['index'] for g in groups] == list(range(SHARDS)), 'ten nonempty shards required')
    require(all(g['paths'] for g in groups), 'empty shard')
    partition = [p for g in groups for p in g['paths']]
    require(sorted(partition) == sorted(sources) and len(partition) == len(set(partition)),
            'missing or overlapping source partition')
    require(report['all_exits_zero'] is True and report['global_thresholds_pass'] is True,
            'failed Infection execution or global MSI gate')
    shards = report['shards']
    require([s['index'] for s in shards] == list(range(SHARDS)), 'missing shard reports')
    require(all(type(s['exit_code']) is int and s['exit_code'] == 0 for s in shards), 'nonzero shard exit')
    seconds = [s['seconds'] for s in shards]
    require(all(type(s) in (int, float) and math.isfinite(s) and s > 0 for s in seconds),
            'invalid shard duration')
    require(math.isclose(report['seconds'], max(seconds)) and math.isclose(report['worker_seconds'], sum(seconds)),
            'inconsistent runtime aggregation')
    require(max(seconds) <= MAX_SECONDS, 'mutation critical path exceeds 600 seconds')
    require(sum(seconds) <= MAX_WORKER_SECONDS, f'mutation aggregate execution exceeds {MAX_WORKER_SECONDS} runner-seconds')
    counts = report['counts']
    require(all(type(counts[k]) is int and counts[k] >= 0 for k in COUNTS), 'invalid mutant counts')
    total = counts['totalMutantsCount']
    require(type(total) is int and total > 0 and total == sum(counts[k] for k in COUNTS),
            'unreconciled mutant population')
    require(counts['notCoveredCount'] == 0 and counts['ignoredCount'] == 0,
            'uncovered or ignored mutants are not allowed')
    active = total - counts['skippedCount'] - counts['ignoredCount']
    covered = active - counts['notCoveredCount']
    require(active > 0 and covered > 0, 'empty evaluated population')
    detected = sum(counts[k] for k in ('killedCount', 'killedByStaticAnalysisCount', 'errorCount', 'syntaxErrorCount'))
    for key, hits in (('metrics', detected + counts['timeOutCount']), ('strict_metrics', detected)):
        metric = report[key]
        expected = {'msi': 100 * hits / active, 'coveredCodeMsi': 100 * hits / covered,
                    'mutationCodeCoverage': 100 * covered / active}
        require(all(math.isclose(metric[k], v) for k, v in expected.items()), 'inconsistent global score')
        require(min(metric['msi'], metric['coveredCodeMsi']) >= MIN_MSI, key + ' below 90%')
        require(metric['mutationCodeCoverage'] == 100.0, 'mutation coverage below 100%')
    kill_rate = 100 * counts['killedCount'] / total
    require(kill_rate >= MIN_TEST_KILL_RATE, 'actual test kills below 90% of entire population')
    return {'revision': revision, 'run': run, 'status': 'passed', 'shards': SHARDS,
            'critical_seconds': max(seconds), 'worker_seconds': sum(seconds), 'test_kill_rate': kill_rate,
            'counts': counts, 'metrics': report['metrics'], 'strict_metrics': report['strict_metrics'],
            'reference_status': report['reference_status'],
            'certification': 'routine distributed acceptance; full reference parity and release certification not established'}


def main():
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument('plan', type=Path)
    cli.add_argument('report', type=Path)
    cli.add_argument('output', type=Path)
    args = cli.parse_args()
    revision = subprocess.check_output(['git', 'rev-parse', 'HEAD'], text=True).strip()
    run = os.environ['GITHUB_RUN_ID'] + ':' + os.environ['GITHUB_RUN_ATTEMPT']
    sources = [s for s in subprocess.check_output(['git', 'ls-files', '-z', 'src'], text=True).split('\0') if s.endswith('.php')]
    config_sha = hashlib.sha256(Path('infection.json5').read_bytes()).hexdigest()
    result = validate(json.loads(args.plan.read_text()), json.loads(args.report.read_text()), revision, run, sources, config_sha)
    args.output.write_text(json.dumps(result, indent=2) + '\n')
    print(json.dumps(result, indent=2))


if __name__ == '__main__':
    main()
