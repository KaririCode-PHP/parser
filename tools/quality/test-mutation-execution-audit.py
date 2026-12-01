#!/usr/bin/env python3
import importlib.util
import json
import pathlib
import tempfile
import unittest
import zipfile

spec = importlib.util.spec_from_file_location('audit', pathlib.Path(__file__).with_name('mutation-execution-audit.py'))
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)


class ExecutionAuditTest(unittest.TestCase):
    def fixture(self, directory, invalid_original=False, mismatch=False):
        original = '<?php function f(): int { return 1; }' if not invalid_original else '<?php function f( {'
        entries = {}
        stats = {}
        for category, metric in module.CATEGORIES.items():
            changed = '<?php function f(): int { return 2; }' if category != 'errored' else '<?php function f( {'
            if original == changed:
                changed = '<?php broken syntax;'
            entries[category] = [dict(mutator=dict(originalFilePath='/runner/src/F.php', originalStartLine=1,
                                                   mutatorName='Example', originalSourceCode=original,
                                                   mutatedSourceCode=changed), diff=category)]
            stats[metric] = 1
        path = pathlib.Path(directory, 'evidence.zip')
        with zipfile.ZipFile(path, 'w') as bundle:
            bundle.writestr('mutations.json', json.dumps(dict(stats=stats, **entries)))
            bundle.writestr('summary.json', json.dumps(dict(stats=dict(stats, errorCount=2) if mismatch else stats)))
        return path

    def test_preserves_reported_status_and_records_lint_separately(self):
        with tempfile.TemporaryDirectory() as directory:
            report = module.audit(self.fixture(directory), 'revision', 'run')
        self.assertEqual(3, report['mutation_count'])
        self.assertEqual({'errored:lint_failed': 1, 'syntaxErrors:lint_passed': 1, 'timeouted:lint_passed': 1}, report['counts'])
        self.assertTrue(report['diagnostic_only'])
        self.assertTrue(all(len(row['mutated_sha256']) == 64 for row in report['rows']))

    def test_original_must_compile(self):
        with tempfile.TemporaryDirectory() as directory, self.assertRaisesRegex(ValueError, 'original source fails lint'):
            module.audit(self.fixture(directory, invalid_original=True), 'revision', 'run')

    def test_inconsistent_summary_is_rejected(self):
        with tempfile.TemporaryDirectory() as directory, self.assertRaisesRegex(ValueError, 'report disagree'):
            module.audit(self.fixture(directory, mismatch=True), 'revision', 'run')

    def test_lint_does_not_execute_source(self):
        self.assertEqual(0, module.lint('<?php throw new RuntimeException("must not execute");')['exit_code'])


if __name__ == '__main__':
    unittest.main()
