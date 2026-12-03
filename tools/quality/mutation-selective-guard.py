#!/usr/bin/env python3
"""Fail-closed guard for a selective Infection run (ADR-017).

The selective lane mutates what a change touched. Its reports must come
from the pinned Infection version and configuration, mutate nothing outside
the selection, reconcile with Infection's own summary, and meet the thresholds
of the full gate on the selected population: no uncovered or ignored mutant,
normal and strict MSI and covered-code MSI of at least 90 %. Time-skipped
mutants leave the population, as in the full gate. The share of mutants
killed by tests is reported; the weekly and release full runs enforce it.
No runtime limit applies here; the job's timeout bounds the run.
"""
import argparse
import hashlib
import importlib.util
import json
import math
import os
from pathlib import Path

spec = importlib.util.spec_from_file_location('runtime_guard', Path(__file__).with_name('mutation-runtime-guard.py'))
runtime_guard = importlib.util.module_from_spec(spec)
spec.loader.exec_module(runtime_guard)

CONFIG_SHA256 = runtime_guard.CONFIG_SHA256
INFECTION = runtime_guard.INFECTION
MIN_MSI = runtime_guard.MIN_MSI
COUNTS = runtime_guard.COUNTS
SELECTIVE = ('changed', 'changed-files', 'paths')
# Infection ends a filtered run that finds no source, such as a change that
# only deletes lines, with exit 0, one of these messages and no report.
NO_SOURCE = ('Could not find any modified files', 'Could not find any modified lines',
             'No source file found for the filter')
# Report sections of mutations.json and the summary counts they back.
SECTIONS = {
    'killed': 'killedCount', 'killedByStaticAnalysis': 'killedByStaticAnalysisCount',
    'uncovered': 'notCoveredCount', 'escaped': 'escapedCount', 'errored': 'errorCount',
    'syntaxErrors': 'syntaxErrorCount', 'ignored': 'ignoredCount', 'timeouted': 'timeOutCount',
}


def require(condition, message):
    if not condition:
        raise ValueError(message)


def mutated_files(mutations, root):
    files = set()
    for section in SECTIONS:
        for entry in mutations.get(section, []):
            path = Path(entry['mutator']['originalFilePath'])
            files.add(os.path.relpath(path, root) if path.is_absolute() else str(path))
    return files


def load(reports, console, exit_code):
    """Infection's summary and report, or an empty population for a run that found no source."""
    summary, mutations = reports / 'summary.json', reports / 'mutations.json'
    if summary.is_file() and mutations.is_file():
        return json.loads(summary.read_text()), json.loads(mutations.read_text())
    flat = ' '.join(console.split())  # the console wraps long messages
    require(exit_code == 0 and any(message in flat for message in NO_SOURCE), 'Infection wrote no report')
    empty = dict.fromkeys(COUNTS + ('totalMutantsCount',), 0)
    return {'stats': dict(empty)}, {'stats': dict(empty)}


def validate(scope, summary, mutations, console, exit_code, seconds, config_sha, root):
    require(config_sha == CONFIG_SHA256, 'Infection config changed; explicit quality-policy review required')
    require(INFECTION in console, 'Infection version changed; requalify toolchain')
    require(scope.get('mode') in SELECTIVE, 'not a selective scope: ' + str(scope.get('mode')))
    require(scope.get('files'), 'empty selection')
    require(type(exit_code) is int and exit_code == 0, f'Infection exited with {exit_code}')
    require(type(seconds) in (int, float) and math.isfinite(seconds) and seconds > 0, 'invalid run duration')
    # mutations.json carries every count; summary.json omits static analysis.
    counts = {k: mutations.get('stats', {}).get(k) for k in COUNTS + ('totalMutantsCount',)}
    require(all(type(v) is int and v >= 0 for v in counts.values()), 'invalid mutant counts')
    total = counts['totalMutantsCount']
    require(total == sum(counts[k] for k in COUNTS), 'unreconciled mutant population')
    for key, value in summary['stats'].items():
        require(key not in counts or value == counts[key], f'mutations.json and summary.json disagree on {key}')
    for section, field in SECTIONS.items():
        require(len(mutations.get(section, [])) == counts[field], f'the {section} section disagrees with its count')
    outside = sorted(mutated_files(mutations, root) - set(scope['files']))
    require(not outside, 'mutants outside the selection: ' + ', '.join(outside))

    notes = []
    base = {'mode': scope['mode'], 'base': scope.get('base'), 'files': scope['files'], 'seconds': seconds,
            'counts': counts, 'certification': 'selective acceptance of a change; full runs certify releases'}
    if total == 0:
        notes.append('no mutable code in the selection')
        return {**base, 'status': 'passed', 'notes': notes}
    require(counts['notCoveredCount'] == 0, 'uncovered mutants in the selection: changed code needs tests')
    require(counts['ignoredCount'] == 0, 'ignored mutants are not allowed')
    active = total - counts['skippedCount'] - counts['ignoredCount']
    covered = active - counts['notCoveredCount']
    if active == 0:
        notes.append('every mutant was time-skipped: each covering test class runs past the timeout')
        return {**base, 'status': 'passed', 'notes': notes}
    detected = sum(counts[k] for k in ('killedCount', 'killedByStaticAnalysisCount', 'errorCount', 'syntaxErrorCount'))
    metrics = {}
    for key, hits in (('metrics', detected + counts['timeOutCount']), ('strict_metrics', detected)):
        metrics[key] = {'msi': 100 * hits / active, 'coveredCodeMsi': 100 * hits / covered}
        require(min(metrics[key].values()) >= MIN_MSI, f'{key} below {MIN_MSI:g}%: {metrics[key]}')
    if counts['skippedCount']:
        notes.append(f"{counts['skippedCount']} time-skipped mutant(s) left the population")
    return {**base, **metrics, 'status': 'passed', 'notes': notes,
            'test_kill_rate': 100 * counts['killedCount'] / active}


def main():
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument('scope', type=Path)
    cli.add_argument('reports', type=Path, help='the directory of Infection logs (build/infection)')
    cli.add_argument('console', type=Path, help="Infection's console output")
    cli.add_argument('output', type=Path)
    cli.add_argument('--exit-code', type=int, required=True)
    cli.add_argument('--seconds', type=float, required=True)
    args = cli.parse_args()
    root = Path.cwd()
    console = args.console.read_text()
    summary, mutations = load(args.reports, console, args.exit_code)
    config_sha = hashlib.sha256((root / 'infection.json5').read_bytes()).hexdigest()
    verdict = validate(json.loads(args.scope.read_text()), summary, mutations, console,
                       args.exit_code, args.seconds, config_sha, root)
    args.output.write_text(json.dumps(verdict, indent=2) + '\n')
    print(json.dumps(verdict, indent=2))


if __name__ == '__main__':
    main()
