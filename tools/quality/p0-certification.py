#!/usr/bin/env python3
"""Run P0 certification checks and report unresolved evidence without waivers."""
import collections
import csv
import json
import pathlib
import subprocess
import sys

STAGES = {
    'style': ['composer', 'cs-check'],
    'phpstan': ['composer', 'phpstan'],
    'psalm': ['composer', 'psalm'],
    'complexity': ['composer', 'complexity'],
    'tests': ['composer', 'test'],
    'fuzz': ['composer', 'fuzz-isolated'],
    'differential': ['php', 'tools/quality/differential.php'],
    'roundtrip': ['php', 'tools/quality/roundtrip.php'],
    'node_kind_census': ['php', 'tools/quality/node-kind-census.php'],
    'security': ['composer', 'security'],
    'strict_mutation': [sys.executable, 'tools/quality/mutation-timeout-benchmark.py', '--timeouts', '5'],
    'mutation_manifest': [sys.executable, 'tools/quality/verify-mutation-manifest.py', 'build/timeout-benchmark'],
}


def verdict(stages, unobserved, unresolved, strict_exit):
    gates_pass = set(stages) == set(STAGES) and all(type(code) is int and code == 0 for code in stages.values())
    strict_pass = type(strict_exit) is int and strict_exit == 0
    complete = gates_pass and strict_pass and unobserved == [] and unresolved == {}
    return dict(gates_pass=gates_pass, strict_mutation_pass=strict_pass,
                integral_certification='passed' if complete else 'pending',
                unobserved_node_kinds=unobserved, unresolved_mutation_counts=unresolved)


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
    unresolved = None
    strict_exit = None
    if stages['node_kind_census'] == 0:
        census = json.loads((root / 'node_kind_census.log').read_text())
        unobserved = census['unobserved']
    case = pathlib.Path('build/timeout-benchmark/timeout-5')
    if stages['strict_mutation'] == 0 and stages['mutation_manifest'] == 0:
        metadata = json.loads((case / 'metadata.json').read_text())
        if metadata['revision'] != revision or metadata['threads'] != 2 or metadata['timeout_seconds'] != 5:
            raise ValueError('strict mutation provenance or configuration mismatch')
        strict_exit = metadata['exit_code']
        with (case / 'inventory.csv').open(encoding='utf-8-sig', newline='') as source:
            rows = list(csv.DictReader(source))
        if any((row['revision'], row['run_id']) != (revision, metadata['run_id']) for row in rows):
            raise ValueError('mutation inventory provenance mismatch')
        unresolved = dict(collections.Counter(row['observed_status'] for row in rows))
    report = dict(revision=revision, stage_exit_codes=stages,
                  host_php=subprocess.check_output(['php', '-r', 'echo PHP_VERSION;'], text=True),
                  **verdict(stages, unobserved, unresolved, strict_exit))
    (root / 'certification.json').write_text(json.dumps(report, indent=2) + '\n')
    print(json.dumps(report, indent=2))
    return 0 if report['integral_certification'] == 'passed' else 1


if __name__ == '__main__':
    sys.exit(main())
