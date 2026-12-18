#!/usr/bin/env python3
import importlib.util
import pathlib
import unittest

spec = importlib.util.spec_from_file_location('validation', pathlib.Path(__file__).with_name('node_kind_validation.py'))
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)


class NodeKindValidationTest(unittest.TestCase):
    def fixture(self):
        alternatives = module.ALTERNATIVES
        counts = {kind: 0 for kind in alternatives} | {kind: 1 for kind in alternatives.values()}
        return dict(counts=counts, enum_cases=len(counts), observed_cases=len(counts) - len(alternatives),
                    parsed_files=1, unobserved=sorted(alternatives), unresolved=[],
                    ast_kind_references={kind: [] if count == 0 else ['src/Core/AST/Node.php'] for kind, count in counts.items()},
                    verified_alternative_representations={kind: dict(source='<?php example;', representation=representation)
                                                          for kind, representation in alternatives.items()})

    def test_preserves_raw_zero_counts_and_accepts_verified_alternatives(self):
        census = self.fixture()
        self.assertEqual([], module.validate_node_kind_census(census))
        self.assertEqual(7, len(census['unobserved']))

    def test_new_unobserved_kind_stays_unresolved(self):
        census = self.fixture()
        census['counts']['NewKind'] = 0
        census['ast_kind_references']['NewKind'] = []
        census['enum_cases'] += 1
        census['unobserved'] = sorted(census['unobserved'] + ['NewKind'])
        census['unresolved'] = ['NewKind']
        self.assertEqual(['NewKind'], module.validate_node_kind_census(census))
        census['unresolved'] = []
        with self.assertRaisesRegex(ValueError, 'unresolved population'):
            module.validate_node_kind_census(census)

    def test_rejects_alternative_when_direct_producer_exists(self):
        census = self.fixture()
        census['ast_kind_references']['Clone_'] = ['src/Core/AST/CloneNode.php']
        with self.assertRaisesRegex(ValueError, 'alternative evidence'):
            module.validate_node_kind_census(census)

    def test_rejects_missing_or_wrong_representation(self):
        census = self.fixture()
        del census['verified_alternative_representations']['Instanceof']
        with self.assertRaisesRegex(ValueError, 'representation evidence'):
            module.validate_node_kind_census(census)
        census = self.fixture()
        census['verified_alternative_representations']['Clone_']['representation'] = 'Binary'
        with self.assertRaisesRegex(ValueError, 'alternative evidence'):
            module.validate_node_kind_census(census)

    def test_rejects_forged_counts_or_empty_corpus(self):
        census = self.fixture()
        census['observed_cases'] += 1
        with self.assertRaisesRegex(ValueError, 'observation count'):
            module.validate_node_kind_census(census)
        census = self.fixture()
        census['parsed_files'] = 0
        with self.assertRaisesRegex(ValueError, 'census population'):
            module.validate_node_kind_census(census)


if __name__ == '__main__':
    unittest.main()
