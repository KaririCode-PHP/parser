#!/usr/bin/env python3
import importlib.util
import pathlib
import unittest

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


if __name__ == '__main__':
    unittest.main()
