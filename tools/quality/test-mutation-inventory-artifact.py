#!/usr/bin/env python3
"""Exercise the real inventory CLI against a minimal Infection artifact."""
import csv
import json
import pathlib
import subprocess
import sys
import tempfile
import unittest
import zipfile

TOOL = pathlib.Path(__file__).with_name('mutation-inventory.py')


class InventoryArtifactTest(unittest.TestCase):
    def test_reconciles_archive_and_rejects_mismatched_counts(self):
        stats = dict(escapedCount=1, timeOutCount=0, skippedCount=0,
                     errorCount=0, syntaxErrorCount=0)
        diff = '- old\n+ new'
        record = dict(mutator=dict(originalFilePath='/repo/src/A.php',
                                   originalStartLine=12, mutatorName='Example'), diff=diff)
        report = dict(stats=stats, escaped=[record], timeouted=[], errored=[], syntaxErrors=[])
        log = 'Escaped mutants:\n================\n1) /repo/src/A.php:12 [M] Example [ID] abc\n' + diff + '\n'
        with tempfile.TemporaryDirectory() as directory:
            root = pathlib.Path(directory)
            archive, output = root / 'infection.zip', root / 'inventory.csv'
            def write(summary):
                with zipfile.ZipFile(archive, 'w') as target:
                    target.writestr('summary.json', json.dumps(dict(stats=summary)))
                    target.writestr('mutations.json', json.dumps(report))
                    target.writestr('infection.log', log)
            write(stats)
            command = [sys.executable, str(TOOL), str(archive), 'revision', '1:1', str(output)]
            subprocess.run(command, check=True, capture_output=True)
            with output.open(encoding='utf-8-sig', newline='') as source:
                rows = list(csv.DictReader(source))
            self.assertEqual(1, len(rows))
            self.assertEqual(('abc', 'escaped', '1:1'), tuple(rows[0][key] for key in
                             ('mutant_id', 'observed_status', 'run_id')))
            write(dict(stats, escapedCount=2))
            failed = subprocess.run(command, capture_output=True)
            self.assertNotEqual(0, failed.returncode)


if __name__ == '__main__':
    unittest.main()
