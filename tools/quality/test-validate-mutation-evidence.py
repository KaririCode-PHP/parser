#!/usr/bin/env python3
"""End-to-end evidence validation contracts with synthetic artifacts."""
import copy
import importlib.util
import pathlib
import unittest


def load(name):
    spec = importlib.util.spec_from_file_location(
        name, pathlib.Path(__file__).with_name(name + '.py'))
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


validator = load('validate-mutation-evidence')
correlator = load('mutation-test-correlation')


class EvidenceValidationTest(unittest.TestCase):
    def setUp(self):
        self.inventory = [dict(revision='abc', run_id='1:1', mutant_id='a',
                               fingerprint='hash', file='src/A.php', line='12',
                               observed_status='skipped')]
        self.profile = dict(revision='abc', run_id='1:1', test_count=1, tests=[
            dict(class_name='T', test='testA with data set #0', seconds=2)])
        self.coverage = dict(revision='abc', run_id='1:1', lines={
            'src/A.php': {'12': [dict(class_name='@unresolved-coverage-id', test='T::testA#0')]}})
        self.correlation = correlator.correlate(
            self.inventory, self.profile, self.coverage, 'abc', '1:1')

    def validate(self):
        return validator.validate(self.inventory, self.profile, self.coverage, self.correlation)

    def test_consistent_dataset_join(self):
        self.assertEqual('structural_consistency_verified', self.validate()['validation'])

    def test_tampering_rejected(self):
        for field, value in [('baseline_test_seconds', 3), ('fingerprint', 'other'),
                             ('covering_tests', []), ('coverage_status', 'missing')]:
            with self.subTest(field=field):
                original = copy.deepcopy(self.correlation)
                self.correlation['mutations'][0][field] = value
                with self.assertRaises(ValueError):
                    self.validate()
                self.correlation = original

    def test_missing_mutant_rejected(self):
        self.correlation['mutations'] = []
        self.correlation['mutation_count'] = 0
        with self.assertRaises(ValueError):
            self.validate()

    def test_different_attempt_rejected(self):
        self.coverage['run_id'] = '1:2'
        with self.assertRaises(ValueError):
            self.validate()

    def test_missing_coverage_remains_inconclusive(self):
        self.coverage['lines'] = {}
        self.correlation = correlator.correlate(
            self.inventory, self.profile, self.coverage, 'abc', '1:1')
        self.assertEqual({'missing': 1}, self.validate()['coverage_counts'])


if __name__ == '__main__':
    unittest.main()
