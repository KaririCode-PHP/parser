#!/usr/bin/env python3
"""Regression contracts for JUnit duration profiling."""
import importlib.util
import pathlib
import tempfile
import unittest

spec = importlib.util.spec_from_file_location(
    'duration_profile', pathlib.Path(__file__).with_name('phpunit-duration-profile.py'))
profiler = importlib.util.module_from_spec(spec)
spec.loader.exec_module(profiler)


class DurationProfileTest(unittest.TestCase):
    def profile(self, xml, threshold=5):
        with tempfile.TemporaryDirectory() as directory:
            path = pathlib.Path(directory) / 'junit.xml'
            path.write_text(xml, encoding='utf-8')
            return profiler.profile(path, threshold)

    def test_nested_suites_and_class_aggregation(self):
        result = self.profile('''<testsuites><testsuite><testsuite>
          <testcase name="a" class="A" time="1"/>
          <testcase name="b" class="A" time="5"><failure/></testcase>
          <testcase name="c" classname="B" time="3"><skipped/></testcase>
          </testsuite></testsuite></testsuites>''')
        self.assertEqual(3, result['test_count'])
        self.assertEqual(9, result['total_test_seconds'])
        self.assertEqual(3, result['p50_seconds'])
        self.assertEqual(5, result['p95_seconds'])
        self.assertEqual(5, result['p99_seconds'])
        self.assertEqual(1, result['at_or_above_threshold'])
        self.assertEqual('b', result['tests'][0]['test'])
        self.assertEqual('A', result['classes'][0]['class_name'])
        self.assertEqual(6, result['classes'][0]['total_seconds'])
        self.assertEqual({'passed': 1, 'failure': 1, 'skipped': 1}, result['outcomes'])

    def test_invalid_samples_are_rejected(self):
        for value in ('-1', 'nan', 'inf', 'invalid'):
            with self.subTest(value=value), self.assertRaises(ValueError):
                self.profile(f'<testsuite><testcase name="a" class="A" time="{value}"/></testsuite>')
        with self.assertRaises(ValueError):
            self.profile('<testsuite/>')
        with self.assertRaises(ValueError):
            self.profile('<testsuite><testcase name="a" time="1"/></testsuite>')
        with self.assertRaises(ValueError):
            self.profile('<testsuite/>', 0)


if __name__ == '__main__':
    unittest.main()
