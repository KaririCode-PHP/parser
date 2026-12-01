#!/usr/bin/env python3
"""Contracts for exposure-weighted hotspot ranking."""
import importlib.util
import pathlib
import unittest

spec = importlib.util.spec_from_file_location(
    'hotspots', pathlib.Path(__file__).with_name('mutation-test-hotspots.py'))
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)


class HotspotTest(unittest.TestCase):
    def setUp(self):
        self.profile = dict(revision='abc', run_id='1', tests=[
            dict(class_name='T', test='a', seconds=2),
            dict(class_name='T', test='b', seconds=3)])
        a = dict(class_name='T', test='a', seconds=2, timing_status='matched')
        b = dict(class_name='T', test='b', seconds=3, timing_status='matched')
        self.correlation = dict(revision='abc', run_id='1', mutations=[
            dict(fingerprint='x', observed_status='timed_out', covering_tests=[a, a, b]),
            dict(fingerprint='y', observed_status='escaped', covering_tests=[a])])

    def test_rank_and_deduplicate_exposure(self):
        rows = module.hotspots(self.profile, self.correlation)['hotspots']
        self.assertEqual(['a', 'b'], [row['test'] for row in rows])
        self.assertEqual(4, rows[0]['exposure_weighted_seconds'])
        self.assertEqual({'timed_out': 1, 'escaped': 1}, rows[0]['observed_statuses'])

    def test_mixed_provenance_rejected(self):
        self.correlation['run_id'] = '2'
        with self.assertRaises(ValueError):
            module.hotspots(self.profile, self.correlation)

    def test_ambiguous_fingerprints_rejected(self):
        self.correlation['mutations'][1]['fingerprint'] = 'x'
        with self.assertRaises(ValueError):
            module.hotspots(self.profile, self.correlation)

    def test_unsupported_timing_rejected(self):
        self.profile['tests'][0]['seconds'] = 9
        with self.assertRaises(ValueError):
            module.hotspots(self.profile, self.correlation)


if __name__ == '__main__':
    unittest.main()
