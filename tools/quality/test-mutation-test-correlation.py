#!/usr/bin/env python3
"""Regression tests for conservative mutation/test evidence joins."""
import importlib.util
import pathlib
import unittest

spec = importlib.util.spec_from_file_location(
    'correlation', pathlib.Path(__file__).with_name('mutation-test-correlation.py'))
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)


class CorrelationTest(unittest.TestCase):
    def setUp(self):
        self.row = dict(revision='abc', run_id='1', file='src/Foo.php', line='12',
                        mutant_id='id', fingerprint='hash', observed_status='skipped')
        self.profile = dict(revision='abc', run_id='1', tests=[
            dict(class_name='T', test='testA', seconds=2)])
        self.coverage = dict(revision='abc', run_id='1', lines={
            'src/Foo.php': {'12': [dict(class_name='T', test='testA')]}})

    def join(self):
        return module.correlate([self.row], self.profile, self.coverage, 'abc', '1')['mutations'][0]

    def test_exact_match(self):
        result = self.join()
        self.assertEqual('covered', result['coverage_status'])
        self.assertEqual(2, result['baseline_test_seconds'])
        self.assertEqual('matched', result['covering_tests'][0]['timing_status'])

    def test_missing_coverage_is_not_uncovered(self):
        self.coverage['lines'] = {}
        self.assertEqual('missing', self.join()['coverage_status'])
        self.assertIsNone(self.join()['baseline_test_seconds'])
        self.coverage['lines'] = {'src/Foo.php': {'12': []}}
        self.assertEqual('no_covering_tests_reported', self.join()['coverage_status'])

    def test_ambiguous_or_missing_timings_are_not_estimated(self):
        self.profile['tests'] *= 2
        self.assertEqual('ambiguous', self.join()['covering_tests'][0]['timing_status'])
        self.assertIsNone(self.join()['baseline_test_seconds'])
        self.profile['tests'] = []
        self.assertEqual('missing', self.join()['covering_tests'][0]['timing_status'])

    def test_dataset_identity_resolves_only_observed_names(self):
        for raw, name in [
            ('T::testA#0', 'testA with data set #0'),
            ('T::testA#named', 'testA with data set "named"'),
            ('T::testA#a#b', 'testA with data set "a#b"'),
            ('T::testA#01', 'testA with data set "01"'),
        ]:
            with self.subTest(raw=raw):
                self.coverage['lines']['src/Foo.php']['12'] = [
                    dict(class_name='@unresolved-coverage-id', test=raw)]
                self.profile['tests'] = [dict(class_name='T', test=name, seconds=2)]
                result = self.join()
                self.assertEqual('dataset_resolved', result['covering_tests'][0]['identity_status'])
                self.assertEqual(name, result['covering_tests'][0]['test'])
                self.assertEqual(2, result['baseline_test_seconds'])

    def test_dataset_collision_remains_unresolved(self):
        self.coverage['lines']['src/Foo.php']['12'] = [
            dict(class_name='@unresolved-coverage-id', test='T::testA#0')]
        self.profile['tests'] = [
            dict(class_name='T', test='testA with data set #0', seconds=2),
            dict(class_name='T', test='testA with data set "0"', seconds=3)]
        result = self.join()
        self.assertEqual('ambiguous', result['covering_tests'][0]['identity_status'])
        self.assertIsNone(result['baseline_test_seconds'])
        self.profile['tests'] = []
        self.assertEqual('unresolved', self.join()['covering_tests'][0]['identity_status'])

    def test_mixed_revision_rejected(self):
        self.coverage['revision'] = 'other'
        with self.assertRaises(ValueError):
            self.join()

    def test_invalid_duration_rejected(self):
        self.profile['tests'][0]['seconds'] = float('nan')
        with self.assertRaises(ValueError):
            self.join()


if __name__ == '__main__':
    unittest.main()
