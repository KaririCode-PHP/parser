#!/usr/bin/env python3
"""Regression contracts for the evidence-only mutation classifier."""
import importlib.util
import pathlib
import unittest

spec = importlib.util.spec_from_file_location(
    'mutation_inventory', pathlib.Path(__file__).with_name('mutation-inventory.py'))
inventory = importlib.util.module_from_spec(spec)
spec.loader.exec_module(inventory)


class ExecutionCauseTest(unittest.TestCase):
    def test_observed_status_takes_precedence(self):
        for status, expected in [
            ('escaped', 'not_execution_failure'),
            ('timed_out', 'timeout_observed'),
            ('syntax_error', 'syntax_error_observed'),
            ('skipped', 'skip_reason_unreported'),
        ]:
            with self.subTest(status=status):
                cause, evidence = inventory.execution_cause(status, 'PHP Fatal error: example')
                self.assertEqual(expected, cause)
                self.assertTrue(evidence)

    def test_process_evidence(self):
        for output, expected in [
            ('PHP Fatal error: Allowed memory size of 123 bytes exhausted', 'php_memory_limit'),
            ('PHP Parse error: unexpected token', 'php_parse_error'),
            ('PHP Fatal error: Uncaught Exception', 'php_fatal_error'),
            ('', 'execution_error_unclassified'),
            ('Killed', 'execution_error_unclassified'),
            ('timeout may be responsible', 'execution_error_unclassified'),
        ]:
            with self.subTest(output=output):
                cause, evidence = inventory.execution_cause('errored', output)
                self.assertEqual(expected, cause)
                self.assertTrue(evidence)

    def test_unknown_status_is_rejected(self):
        with self.assertRaises(ValueError):
            inventory.execution_cause('unknown', '')


if __name__ == '__main__':
    unittest.main()
