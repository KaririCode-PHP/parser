#!/usr/bin/env python3
"""Regression contracts for coverage overlap candidates."""
import importlib.util
import pathlib
import unittest

spec = importlib.util.spec_from_file_location(
    'overlap', pathlib.Path(__file__).with_name('test-coverage-overlap.py'))
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)


class CoverageOverlapTest(unittest.TestCase):
    def setUp(self):
        self.profile = dict(revision='abc', run_id='1', tests=[
            dict(class_name='T', test=name, seconds=seconds)
            for name, seconds in [('a', 2), ('b', 3), ('c', 1), ('d', 4)]])
        self.a, self.b, self.c = [dict(class_name='T', test=name) for name in 'abc']
        self.coverage = dict(revision='abc', run_id='1', lines={
            'src/A.php': {'1': [self.a, self.b, self.c], '2': [self.a, self.b]}})

    def test_only_identical_nonempty_sets_grouped(self):
        result = module.candidates(self.profile, self.coverage)
        self.assertEqual(1, len(result['groups']))
        group = result['groups'][0]
        self.assertEqual(['a', 'b'], [test['test'] for test in group['tests']])
        self.assertEqual(2, group['line_count'])
        self.assertEqual(5, group['total_baseline_seconds'])
        self.assertEqual(1, result['tests_without_resolved_coverage'])

    def test_file_identity_matters(self):
        self.coverage['lines']['src/B.php'] = {'2': [self.a]}
        self.assertEqual([], module.candidates(self.profile, self.coverage)['groups'])

    def test_ambiguous_timing_not_grouped(self):
        self.profile['tests'].append(self.profile['tests'][0])
        result = module.candidates(self.profile, self.coverage)
        self.assertEqual([], result['groups'])
        self.assertEqual(1, result['unresolved_identity_count'])

    def test_mixed_provenance_rejected(self):
        self.coverage['run_id'] = '2'
        with self.assertRaises(ValueError):
            module.candidates(self.profile, self.coverage)

    def test_unresolved_dataset_counted(self):
        self.coverage['lines']['src/A.php']['1'].append(
            dict(class_name='@unresolved-coverage-id', test='T::test#0'))
        self.assertEqual(1, module.candidates(self.profile, self.coverage)['unresolved_identity_count'])


if __name__ == '__main__':
    unittest.main()
