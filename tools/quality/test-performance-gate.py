"""The instruction-count gate's arithmetic and verdicts, without Valgrind."""
import importlib.util
from pathlib import Path
import unittest

spec = importlib.util.spec_from_file_location('gate', Path(__file__).with_name('performance-gate.py'))
gate = importlib.util.module_from_spec(spec)
spec.loader.exec_module(gate)


def measurement(ratio=0.73, digest='d1', files=268):
    return {'php': '8.4.28', 'corpora': {'nikic': {'path': 'vendor/nikic/php-parser/lib', 'files': files, 'bytes': 1,
                                                   'corpus_digest': digest, 'steady': {'kariricode': int(ratio * 1000), 'nikic': 1000},
                                                   'ratio': ratio}}}


BASELINE = {'tolerance': 0.01, 'corpora': {'nikic': {'corpus_digest': 'd1', 'ratio': 0.73}}}


class PerformanceGateTest(unittest.TestCase):
    def test_reads_valgrinds_instruction_total(self):
        self.assertEqual(1234567, gate.instructions('==9== Collected : 1\n==9== I   refs:      1,234,567\n'))
        self.assertEqual(42, gate.instructions('I refs: 42'))
        with self.assertRaises(gate.GateError):
            gate.instructions('==9== no summary')

    def test_a_steady_pass_is_the_difference_of_two_runs(self):
        self.assertEqual(700, gate.steady(1000, 1700))
        with self.assertRaises(gate.GateError):
            gate.steady(1000, 1000)

    def test_a_ratio_within_the_tolerance_passes(self):
        verdict = gate.check(measurement(0.7372), BASELINE)
        self.assertEqual('passed', verdict['status'])
        self.assertAlmostEqual(0.7373, verdict['lanes']['nikic']['limit'])
        self.assertEqual([], verdict['notes'])

    def test_a_ratio_past_the_tolerance_fails(self):
        verdict = gate.check(measurement(0.7374), BASELINE)
        self.assertEqual('failed', verdict['status'])
        self.assertIn('over the baseline', verdict['failures'][0])

    def test_a_changed_or_missing_corpus_fails(self):
        self.assertIn('the corpus changed', gate.check(measurement(digest='d2'), BASELINE)['failures'][0])
        self.assertEqual(['nikic: not measured'], gate.check({'php': '8.4', 'corpora': {}}, BASELINE)['failures'])

    def test_an_improvement_past_twice_the_tolerance_is_noted(self):
        verdict = gate.check(measurement(0.70), BASELINE)
        self.assertEqual('passed', verdict['status'])
        self.assertIn('`update` records it', verdict['notes'][0])
        self.assertEqual([], gate.check(measurement(0.716), BASELINE)['notes'])

    def test_update_records_the_measured_corpora(self):
        result = gate.updated(measurement(0.712345678), {'tolerance': 0.01, 'protocol': 'p', 'corpora': {}})
        self.assertEqual({'tolerance': 0.01, 'protocol': 'p', 'php': '8.4.28'}, {k: v for k, v in result.items() if k != 'corpora'})
        self.assertEqual(0.712346, result['corpora']['nikic']['ratio'])
        self.assertEqual('d1', result['corpora']['nikic']['corpus_digest'])

    def test_measure_takes_steady_passes_and_ratios(self):
        counts = {('kariricode', 1): 1300, ('kariricode', 2): 1850, ('nikic', 1): 1700, ('nikic', 2): 2450}

        def fake(php, engine, corpus, passes):
            return {'php': '8.4.28', 'files': 2, 'bytes': 10, 'corpus_digest': 'x'}, counts[(engine, passes)]

        original, gate.run = gate.run, fake
        try:
            report = gate.measure('php', [('nikic', 'lib')], jobs=1)
        finally:
            gate.run = original
        entry = report['corpora']['nikic']
        self.assertEqual({'kariricode': 550, 'nikic': 750}, entry['steady'])
        self.assertAlmostEqual(550 / 750, entry['ratio'])

    def test_measure_rejects_engines_that_read_different_files(self):
        def fake(php, engine, corpus, passes):
            return {'php': '8.4.28', 'files': 2, 'bytes': 10, 'corpus_digest': engine}, passes * 1000

        original, gate.run = gate.run, fake
        try:
            with self.assertRaises(gate.GateError):
                gate.measure('php', [('nikic', 'lib')], jobs=1)
        finally:
            gate.run = original


    def test_a_cached_nikic_count_is_not_measured_again(self):
        counts = {('kariricode', 1): 1300, ('kariricode', 2): 1850, ('nikic', 1): 1700, ('nikic', 2): 2450}
        calls = []

        def fake(php, engine, corpus, passes):
            calls.append(engine)
            return {'php': '8.4.28', 'files': 2, 'bytes': 10, 'corpus_digest': 'x', 'nikic': 'v5'}, counts[(engine, passes)]

        original, gate.run = gate.run, fake
        cache, side = {}, {'php': 'p', 'version': ['PHP 8.4'], 'flags': [], 'harness': 'h'}
        try:
            first = gate.measure('php', [('nikic', 'lib')], 1, cache, side)
            self.assertEqual(4, len(calls))
            second = gate.measure('php', [('nikic', 'lib')], 1, cache, side)
            self.assertEqual(['kariricode', 'kariricode'], calls[4:])
            self.assertTrue(second['corpora']['nikic']['cached'])
            self.assertEqual(first['corpora']['nikic']['ratio'], second['corpora']['nikic']['ratio'])
            gate.measure('php', [('nikic', 'lib')], 1, cache, {**side, 'php': 'another binary'})
            self.assertEqual(4, calls[6:].__len__())
        finally:
            gate.run = original

    def test_the_cache_key_covers_corpus_and_nikic_version(self):
        side = {'php': 'p', 'version': [], 'flags': [], 'harness': 'h'}
        keys = {gate.cache_key(side, {'corpus_digest': c, 'nikic': n}) for c in ('x', 'y') for n in ('v5', 'v6')}
        self.assertEqual(4, len(keys))

if __name__ == '__main__':
    unittest.main()
