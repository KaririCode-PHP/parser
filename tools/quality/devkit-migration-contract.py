#!/usr/bin/env python3
"""Compare old and published inventory against the same seven-path fixture."""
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
        path = f'/repo/src/{prefix}/A.php'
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
        old, new = root / 'old.csv', root / 'new.csv'
        subprocess.run(['python3', 'tools/quality/mutation-inventory.py', str(archive),
                        'revision', '1:1', str(old)], check=True)
        subprocess.run(['kcode', '--no-docker', 'evidence', 'inventory', str(archive),
                        'revision', '1:1', str(new), '--priority-map',
                        'tools/quality/mutation-priorities.json'], check=True)
        with old.open(encoding='utf-8-sig', newline='') as a, new.open(encoding='utf-8-sig', newline='') as b:
            if list(csv.DictReader(a)) != list(csv.DictReader(b)):
                raise RuntimeError('inventory priority or classification drift')
    bom = json.loads(pathlib.Path('sbom.cdx.json').read_text())
    refs = [row['bom-ref'] for row in bom['components']]
    if not refs or len(refs) != len(set(refs)):
        raise RuntimeError('SBOM duplicate or missing components')
    print('Inventory policy parity and SBOM component uniqueness verified')


if __name__ == '__main__':
    main()
