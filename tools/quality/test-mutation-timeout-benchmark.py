#!/usr/bin/env python3
"""Regression contracts for controlled timeout configuration."""
import importlib.util
import pathlib
import unittest

spec = importlib.util.spec_from_file_location(
    'benchmark', pathlib.Path(__file__).with_name('mutation-timeout-benchmark.py'))
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)


class TimeoutBenchmarkTest(unittest.TestCase):
    def test_only_timeout_changes(self):
        original = '{"threads": 2, "timeout": 5, "minMsi": 90, "minCoveredMsi": 90}'
        for seconds in (5, 10, 15, 30):
            with self.subTest(seconds=seconds):
                self.assertEqual(original.replace('"timeout": 5', f'"timeout": {seconds}'),
                                 module.configuration(original, seconds))

    def test_changed_or_duplicate_baseline_rejected(self):
        for original in ('{"timeout": 10, "threads": 2}',
                         '{"timeout": 5, "timeout": 5, "threads": 2}', '{}'):
            with self.subTest(original=original), self.assertRaises(ValueError):
                module.configuration(original, 15)


if __name__ == '__main__':
    unittest.main()
