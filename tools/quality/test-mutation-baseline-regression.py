#!/usr/bin/env python3
"""Regression contracts for conservative mutation outcome comparisons."""
import importlib.util
import pathlib
import unittest

spec = importlib.util.spec_from_file_location(
    'regression', pathlib.Path(__file__).with_name('mutation-baseline-regression.py'))
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)


class RegressionTest(unittest.TestCase):
    def meta(self, timeout=5, threads=2, revision='abc'):
        return dict(revision=revision, baseline_configuration_sha256='a'*64,
                    configuration_sha256=('a' if (timeout, threads) == (5, 2) else 'b')*64,
                    timeout_seconds=timeout, threads=threads, diagnostic_only=True)

    def row(self, fingerprint, status):
        return dict(revision='abc', fingerprint=fingerprint*64, observed_status=status)

    def stats(self, rows):
        return {metric: sum(row['observed_status'] == status for row in rows)
                for status, metric in module.STATUSES.items()}

    def compare(self, before, after, old=None, new=None, axis='baseline'):
        return module.compare(before, after, self.stats(before), self.stats(after),
                              old or self.meta(), new or self.meta(), axis)

    def test_disappearing_mutant_is_not_killed(self):
        result = self.compare([self.row('a', 'skipped')], [])
        self.assertEqual({'no_longer_reported': 1}, result['transition_counts'])
        self.assertEqual(-1, result['metric_deltas']['skippedCount'])

    def test_observed_transition_and_new_mutant(self):
        result = self.compare([self.row('a', 'timed_out')],
                              [self.row('a', 'escaped'), self.row('b', 'skipped')],
                              new=self.meta(timeout=15), axis='timeout')
        self.assertEqual({'timed_out->escaped': 1, 'newly_reported': 1}, result['transition_counts'])

    def test_ambiguous_fingerprint_not_matched(self):
        row = self.row('a', 'skipped')
        result = self.compare([row, row], [row])
        self.assertEqual({'ambiguous_fingerprint': 1}, result['transition_counts'])

    def test_incompatible_experiments_rejected(self):
        for meta, axis in [(self.meta(timeout=15), 'baseline'),
                           (self.meta(timeout=15, threads=4), 'timeout'),
                           (self.meta(threads=4, revision='other'), 'concurrency')]:
            with self.subTest(meta=meta, axis=axis), self.assertRaises(ValueError):
                self.compare([], [], new=meta, axis=axis)

    def test_incomplete_inventory_rejected(self):
        stats = self.stats([])
        stats['skippedCount'] = 1
        with self.assertRaises(ValueError):
            module.compare([], [], stats, self.stats([]), self.meta(), self.meta())


if __name__ == '__main__':
    unittest.main()
