#!/usr/bin/env python3
import importlib.util
import pathlib
import unittest
import hashlib
import json
import tempfile

spec = importlib.util.spec_from_file_location(
    'certification', pathlib.Path(__file__).with_name('p0-certification.py'))
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)


class CertificationTest(unittest.TestCase):
    def setUp(self):
        self.stages = dict.fromkeys(module.STAGES, 0)

    def test_complete_evidence_required(self):
        self.assertEqual('passed', module.verdict(self.stages, [], {}, 0)['integral_certification'])
        for kinds, mutations, exit_code in [
            (None, {}, 0), (['Error'], {}, 0), ([], None, 0),
            ([], {'escaped': 1}, 0), ([], {'timed_out': 1}, 0),
            ([], {}, 1), ([], {}, None),
        ]:
            with self.subTest(kinds=kinds, mutations=mutations, exit_code=exit_code):
                self.assertEqual('pending', module.verdict(
                    self.stages, kinds, mutations, exit_code)['integral_certification'])

    def stats(self):
        stats = dict.fromkeys((*module.AGGREGATE_METRICS, *module.STATUS_METRICS.values()), 0)
        return dict(stats, totalMutantsCount=2, killedCount=2)

    def test_real_summary_schema_omits_static_analysis_count(self):
        stats = self.stats()
        report = dict(stats=stats, **{key: [None] * stats[metric] for metric, key in module.REPORT_LISTS.items()})
        summary = dict(stats={key: value for key, value in stats.items() if key != 'killedByStaticAnalysisCount'})
        self.assertEqual(stats, module.reconciled_report_stats(summary, report))
        report['killed'].pop()
        with self.assertRaisesRegex(ValueError, 'detail count mismatch'):
            module.reconciled_report_stats(summary, report)
        report['killed'].append(None)
        summary['stats']['totalMutantsCount'] = 3
        with self.assertRaisesRegex(ValueError, 'reports? disagree|summary and detailed report disagree'):
            module.reconciled_report_stats(summary, report)

    def test_complete_population_reconciliation(self):
        self.assertEqual({}, module.reconcile_outcomes(self.stats(), []))
        stats = dict(self.stats(), killedCount=1, notCoveredCount=1)
        self.assertEqual({'not_covered': 1}, module.reconcile_outcomes(stats, []))
        stats = dict(self.stats(), killedCount=1, ignoredCount=1)
        self.assertEqual({'ignored': 1}, module.reconcile_outcomes(stats, []))
        stats = dict(self.stats(), killedCount=1, killedByStaticAnalysisCount=1)
        self.assertEqual({'static_analysis_killed': 1}, module.reconcile_outcomes(stats, []))

    def test_empty_inconsistent_or_missing_population_rejected(self):
        for stats in [dict(self.stats(), totalMutantsCount=0, killedCount=0),
                      dict(self.stats(), killedCount=1),
                      dict(self.stats(), killedCount=True),
                      dict(self.stats(), killedCount=1, escapedCount=1)]:
            with self.subTest(stats=stats), self.assertRaises(ValueError):
                module.reconcile_outcomes(stats, [])
        stats = self.stats()
        del stats['notCoveredCount']
        with self.assertRaises(ValueError):
            module.reconcile_outcomes(stats, [])

    def test_inventory_cannot_hide_unresolved_mutation(self):
        stats = dict(self.stats(), killedCount=1, escapedCount=1)
        rows = [{'observed_status': 'escaped'}]
        self.assertEqual({'escaped': 1}, module.reconcile_outcomes(stats, rows))
        with self.assertRaises(ValueError):
            module.reconcile_outcomes(stats, [{'observed_status': 'skipped'}])

    def test_missing_or_failed_stage_rejects_certification(self):
        del self.stages['fuzz']
        self.assertFalse(module.verdict(self.stages, [], {}, 0)['gates_pass'])
        self.stages['fuzz'] = 1
        self.assertEqual('pending', module.verdict(self.stages, [], {}, 0)['integral_certification'])


    def test_successful_exit_does_not_certify_unresolved_mutants(self):
        for unresolved in (None, {'escaped': 1}, {'skipped': 1}, {'timed_out': 1}, {'syntax_error': 1}):
            with self.subTest(unresolved=unresolved):
                result = module.verdict(self.stages, [], unresolved, 0)
                self.assertTrue(result['strict_mutation_exit_pass'])
                self.assertFalse(result['strict_mutation_pass'])
                self.assertEqual('pending', result['integral_certification'])
        self.assertTrue(module.verdict(self.stages, [], {}, 0)['strict_mutation_pass'])

    def test_missing_executable_retains_diagnostic_log(self):
        with tempfile.TemporaryDirectory() as directory:
            log = pathlib.Path(directory, 'stage.log')
            self.assertEqual(127, module.run_stage([str(pathlib.Path(directory, 'missing'))], log))
            self.assertIn('Unable to launch stage:', log.read_text())

    def strict_fixture(self, root):
        config = root / 'infection.json5'
        config.write_text('{}')
        digest = hashlib.sha256(config.read_bytes()).hexdigest()
        metadata = dict(revision='revision', run_id='run', threads=2, timeout_seconds=5,
                        diagnostic_only=True, exit_code=0, configuration_sha256=digest,
                        baseline_configuration_sha256=digest)
        (root / 'metadata.json').write_text(json.dumps(metadata))
        stats = dict(self.stats(), killedCount=1, skippedCount=1)
        (root / 'summary.json').write_text(json.dumps(dict(stats=stats)))
        (root / 'mutations.json').write_text(json.dumps(dict(stats=stats, **{
            key: [None] * stats[metric] for metric, key in module.REPORT_LISTS.items()})))
        (root / 'inventory.csv').write_text('revision,run_id,observed_status\nrevision,run,skipped\n')
        return config, digest, metadata

    def test_strict_evidence_reconciles_nonzero_unresolved_count(self):
        with tempfile.TemporaryDirectory() as directory:
            root = pathlib.Path(directory)
            _, digest, metadata = self.strict_fixture(root)
            self.assertEqual((0, {'skipped': 1}), module.strict_evidence(root, 'revision', digest))
            metadata['exit_code'] = 1
            (root / 'metadata.json').write_text(json.dumps(metadata))
            self.assertEqual((1, {'skipped': 1}), module.strict_evidence(root, 'revision', digest))

    def test_strict_evidence_rejects_wrong_provenance_and_config(self):
        with tempfile.TemporaryDirectory() as directory:
            root = pathlib.Path(directory)
            _, digest, metadata = self.strict_fixture(root)
            for field, value in [('revision', 'other'), ('threads', 2.0), ('timeout_seconds', 10),
                                 ('diagnostic_only', False), ('exit_code', False), ('run_id', ''),
                                 ('configuration_sha256', 'other')]:
                with self.subTest(field=field), self.assertRaises(ValueError):
                    (root / 'metadata.json').write_text(json.dumps(dict(metadata, **{field: value})))
                    module.strict_evidence(root, 'revision', digest)
            (root / 'metadata.json').write_text(json.dumps(metadata))
            (root / 'inventory.csv').write_text('revision,run_id,observed_status\nrevision,other,skipped\n')
            with self.assertRaisesRegex(ValueError, 'inventory provenance'):
                module.strict_evidence(root, 'revision', digest)

    def test_corrupt_census_does_not_hide_independent_mutation_evidence(self):
        with tempfile.TemporaryDirectory() as directory:
            root = pathlib.Path(directory)
            config, _, _ = self.strict_fixture(root)
            (root / 'node_kind_census.log').write_text('{broken')
            result = module.collect_evidence(root, root, 'revision', self.stages, config)
            self.assertIn('node_kind_census', result['evidence_errors'])
            self.assertEqual({'skipped': 1}, result['unresolved_mutation_counts'])
            self.assertEqual('pending', result['integral_certification'])
            (root / 'summary.json').unlink()
            result = module.collect_evidence(root, root, 'revision', self.stages, config)
            self.assertIn('strict_mutation', result['evidence_errors'])
            self.assertIsNone(result['unresolved_mutation_counts'])
            self.assertFalse(result['strict_mutation_pass'])

    def test_failed_manifest_prevents_reading_mutation_evidence(self):
        with tempfile.TemporaryDirectory() as directory:
            root = pathlib.Path(directory)
            config, _, _ = self.strict_fixture(root)
            self.stages['mutation_manifest'] = 1
            result = module.collect_evidence(root, root, 'revision', self.stages, config)
            self.assertIsNone(result['unresolved_mutation_counts'])
            self.assertFalse(result['strict_mutation_exit_pass'])
            self.assertEqual('pending', result['integral_certification'])


if __name__ == '__main__':
    unittest.main()
