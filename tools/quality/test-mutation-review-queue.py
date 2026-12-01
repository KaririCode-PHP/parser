#!/usr/bin/env python3
import importlib.util
import pathlib
import unittest

spec = importlib.util.spec_from_file_location(
    'queue', pathlib.Path(__file__).with_name('mutation-review-queue.py'))
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)


class ReviewQueueTest(unittest.TestCase):
    def evidence(self):
        rows = [dict(revision='abc', run_id='1:1', fingerprint=str(i),
                     mutant_id=str(i), file='src/A.php', line=str(i + 1),
                     operator='Example', observed_status=status,
                     execution_cause='observed', cause_evidence='example')
                for i, status in enumerate(module.ROUTES)]
        correlation = dict(revision='abc', run_id='1:1', mutation_count=len(rows),
                           mutations=[dict(row, coverage_status='covered',
                                           baseline_test_seconds=1) for row in rows])
        validation = dict(revision='abc', run_id='1:1', mutation_count=len(rows),
                          validation='structural_consistency_verified')
        return rows, correlation, validation

    def test_all_observed_statuses_remain_pending(self):
        result = module.triage(*self.evidence())
        self.assertEqual(set(module.ROUTES.values()), set(result['routes']))
        self.assertTrue(all(row['disposition'] == 'pending_review' for row in result['queue']))

    def test_reject_unmatched_or_unvalidated_evidence(self):
        rows, correlation, validation = self.evidence()
        correlation['mutations'][0]['fingerprint'] = 'different'
        with self.assertRaises(ValueError):
            module.triage(rows, correlation, validation)
        rows, correlation, validation = self.evidence()
        validation['validation'] = 'unknown'
        with self.assertRaises(ValueError):
            module.triage(rows, correlation, validation)


if __name__ == '__main__':
    unittest.main()
