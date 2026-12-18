#!/usr/bin/env python3
"""Verify the consumer-owned mutation priorities and release evidence contracts."""
import csv
import json
import pathlib
import subprocess
import tempfile
import zipfile


def main():
    stats = dict(escapedCount=7, timeOutCount=0, skippedCount=0,
                 errorCount=0, syntaxErrorCount=0)
    records, lines = [], ['Escaped mutants:', '================']
    diff = '- old\n+ new'
    for i, prefix in enumerate(['Semantic', 'Lexer', 'Parser', 'Token', 'AST', 'Visitor', 'Other'], 1):
        # The folders of the domain sit under src/Core/ since 5.0.0 (§31).
        path = f'/repo/src/{prefix}/A.php' if prefix == 'Other' else f'/repo/src/Core/{prefix}/A.php'
        records.append(dict(mutator=dict(originalFilePath=path,
                            originalStartLine=12, mutatorName='Example'), diff=diff))
        lines.extend([f'{i}) {path}:12 [M] Example [ID] abc{i}', diff])
    with tempfile.TemporaryDirectory() as directory:
        root = pathlib.Path(directory)
        archive = root / 'infection.zip'
        with zipfile.ZipFile(archive, 'w') as target:
            target.writestr('summary.json', json.dumps(dict(stats=stats)))
            target.writestr('mutations.json', json.dumps(dict(stats=stats, escaped=records,
                              timeouted=[], errored=[], syntaxErrors=[])))
            target.writestr('infection.log', '\n'.join(lines) + '\n')
        new = root / 'inventory.csv'
        subprocess.run(['kcode', '--no-docker', 'evidence', 'inventory', str(archive),
                        'revision', '1:1', str(new), '--priority-map',
                        'tools/quality/mutation-priorities.json'], check=True)
        with new.open(encoding='utf-8-sig', newline='') as stream:
            rows = list(csv.DictReader(stream))
        expected = dict(zip(
            ['Semantic', 'Lexer', 'Parser', 'Token', 'AST', 'Visitor', 'Other'],
            ['P0-semantic', 'P0-syntax', 'P0-syntax', 'P0-syntax',
             'P0-structure', 'P0-structure', 'review'],
        ))
        observed = {}
        for row in rows:
            prefix = row['file'].split('/')[-2]
            if row['observed_status'] != 'escaped' or row['run_id'] != '1:1':
                raise RuntimeError('inventory classification or provenance drift')
            observed[prefix] = row['review_priority']
        if len(rows) != 7 or observed != expected:
            raise RuntimeError('inventory priority drift')
    bom = json.loads(pathlib.Path('sbom.cdx.json').read_text())
    refs = [row['bom-ref'] for row in bom['components']]
    if not refs or len(refs) != len(set(refs)):
        raise RuntimeError('SBOM duplicate or missing components')
    print('Inventory policy parity and SBOM component uniqueness verified')


if __name__ == '__main__':
    main()
