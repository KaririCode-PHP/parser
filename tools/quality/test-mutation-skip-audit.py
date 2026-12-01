#!/usr/bin/env python3
import importlib.util
import pathlib
import unittest

spec = importlib.util.spec_from_file_location('audit', pathlib.Path(__file__).with_name('mutation-skip-audit.py'))
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)


class SkipAuditTest(unittest.TestCase):
    def setUp(self):
        self.provenance = dict(revision='revision', run_id='run')
        self.row = dict(self.provenance, mutant_id='m', fingerprint='f', file='src/A.php', line=1, observed_status='skipped')
        self.profile = dict(self.provenance, tests=[dict(class_name=owner, test=name, seconds=seconds)
                            for owner, name, seconds in [('A', 'a', 2), ('A', 'b', 1), ('B', 'c', 2)]])
        self.tests = [dict(class_name=owner, test=name, seconds=seconds, timing_status='matched')
                      for owner, name, seconds in [('A', 'a', 2), ('B', 'c', 2)]]
        self.correlation = dict(self.provenance, mutation_count=1, mutations=[dict(self.row, covering_tests=self.tests)])
        self.validation = dict(self.provenance, mutation_count=1, validation='structural_consistency_verified')

    def audit(self):
        return module.audit([self.row], self.profile, self.correlation, self.validation, 5)

    def test_inclusive_class_budget_not_case_sum(self):
        result = self.audit()
        self.assertEqual(1, result['skipped_count'])
        self.assertEqual(1, result['counts']['compatible_with_aggregate_skip'])
        self.assertEqual(0, result['counts']['known_case_sum_at_or_above_timeout'])
        self.assertEqual(5, result['rows'][0]['known_class_seconds'])
        self.assertEqual(2, result['rows'][0]['fastest_known_class_seconds'])
        self.assertTrue(result['diagnostic_only'])

    def test_duplicates_do_not_inflate_timing(self):
        self.tests.append(self.tests[0])
        self.assertEqual(4, self.audit()['rows'][0]['known_case_seconds'])

    def test_missing_and_partial_are_distinct(self):
        self.tests.append(dict(class_name='C', test='x', seconds=None, timing_status='missing'))
        self.assertEqual('partial', self.audit()['rows'][0]['evidence'])
        self.tests.clear()
        row = self.audit()['rows'][0]
        self.assertEqual('missing', row['evidence'])
        self.assertIsNone(row['known_class_seconds'])
        self.assertFalse(row['compatible_with_aggregate_skip'])

    def test_rejects_provenance_population_and_duration_mismatch(self):
        self.validation['run_id'] = 'other'
        with self.assertRaisesRegex(ValueError, 'provenance'):
            self.audit()
        self.validation['run_id'] = 'run'
        self.correlation['mutations'][0]['line'] = 2
        with self.assertRaisesRegex(ValueError, 'population'):
            self.audit()
        self.correlation['mutations'][0]['line'] = 1
        self.tests[0]['seconds'] = 1
        with self.assertRaisesRegex(ValueError, 'timing mismatch'):
            self.audit()

    def test_slow_only_class_not_candidate(self):
        self.tests.pop()
        self.profile['tests'][1]['seconds'] = 3
        self.assertFalse(self.audit()['rows'][0]['compatible_with_aggregate_skip'])


if __name__ == '__main__':
    unittest.main()
