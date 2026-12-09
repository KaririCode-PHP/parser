"""Regression tests for integration scope routing."""
import importlib.util
from pathlib import Path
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


if __name__ == '__main__':
    unittest.main()
