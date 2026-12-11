"""Regression tests for integration scope routing."""
import importlib.util
import os
from pathlib import Path
import subprocess
import textwrap
import unittest

spec = importlib.util.spec_from_file_location('scope', Path(__file__).with_name('integration-scope.py'))
scope = importlib.util.module_from_spec(spec)
spec.loader.exec_module(scope)


class ScopeTest(unittest.TestCase):
    def test_documentation_pr(self):
        self.assertEqual('docs', scope.classify('pull_request', ['README.md', 'docs/example.php']))

    def test_full_fail_closed(self):
        for paths in ([], ['README.md', 'src/A.php'], ['.github/workflows/ci.yml'], ['docsx/a.md'], ['composer.lock']):
            self.assertEqual('full', scope.classify('pull_request', paths))

    def test_all_non_pr_events_are_full(self):
        for event in ('push', 'schedule', 'workflow_dispatch'):
            self.assertEqual('full', scope.classify(event, ['README.md']))


class VerdictTest(unittest.TestCase):
    def test_actual_workflow_shell_fails_closed(self):
        workflow = Path(__file__).resolve().parents[2] / '.github/workflows/ci.yml'
        verdict = workflow.read_text().split('  integration-verdict:\n', 1)[1]
        script = textwrap.dedent(verdict.split('        run: |\n', 1)[1])
        full = dict(CLASSIFY='success', KIND='full', DOCS='skipped', EXAMPLES='success', GATES='success',
                    LOWEST='success', DEPENDENCY='success', PREFLIGHT='success', SCOPE='success',
                    MODE='full', FAST='success', SELECTIVE='skipped', EVENT='pull_request')
        docs = dict(full, KIND='docs', DOCS='success', GATES='skipped', LOWEST='skipped',
                    PREFLIGHT='skipped', SCOPE='skipped', MODE='', FAST='skipped')
        selective = dict(full, MODE='changed', FAST='skipped', SELECTIVE='success')
        none = dict(full, MODE='none', FAST='skipped')
        cases = [
            (full, True), (selective, True), (none, True), (docs, True),
            (dict(full, FAST='failure'), False),
            (dict(full, FAST='cancelled'), False),
            (dict(full, FAST='skipped'), False),
            (dict(full, SELECTIVE='success'), False),
            (dict(full, DEPENDENCY='skipped'), False),
            (dict(full, CLASSIFY='failure'), False),
            (dict(full, PREFLIGHT='failure'), False),
            (dict(full, KIND='unknown'), False),
            (dict(full, EXAMPLES='failure'), False),
            (dict(full, EXAMPLES='skipped'), False),
            (dict(selective, SELECTIVE='failure'), False),
            (dict(selective, FAST='success'), False),
            (dict(none, FAST='failure'), False),
            (dict(none, SELECTIVE='success'), False),
            (dict(docs, DOCS='failure'), False),
            (dict(docs, EXAMPLES='failure'), False),
            (dict(docs, GATES='success'), False),
            (dict(docs, DEPENDENCY='failure'), False),
            (dict(docs, EVENT='push'), False),
        ]
        for environment, expected in cases:
            with self.subTest(environment=environment):
                result = subprocess.run(['bash', '-c', script], env={**os.environ, **environment},
                                        capture_output=True, text=True)
                self.assertEqual(expected, result.returncode == 0, result.stdout + result.stderr)


if __name__ == '__main__':
    unittest.main()
