"""The competition's rounds, lane ratios and confirmation rule, without PHP."""
import importlib.util
from pathlib import Path
import unittest

spec = importlib.util.spec_from_file_location('competition', Path(__file__).with_name('parser-competition.py'))
competition = importlib.util.module_from_spec(spec)
spec.loader.exec_module(competition)


def scripted(times, digest=lambda engine: 'd'):
    """measure(engine) returning each engine's times in turn, and the calls made."""
    calls = []
    queues = {name: list(values) for name, values in times.items()}

    def measure(engine):
        calls.append(engine)
        return queues[engine].pop(0), {'corpus_digest': digest(engine), 'files': 3, 'acceptance_digest': 'all', 'accepted': 3, 'version': None}
    return measure, calls


class ParserCompetitionTest(unittest.TestCase):
    def test_rounds_rotate_the_order(self):
        engines = ['kariricode', 'nikic', 'ms']
        self.assertEqual(['kariricode', 'nikic', 'ms'], competition.rotated(engines, 0))
        self.assertEqual(['nikic', 'ms', 'kariricode'], competition.rotated(engines, 1))
        self.assertEqual(['kariricode', 'nikic', 'ms'], competition.rotated(engines, 3))

    def test_the_ratio_is_against_the_fastest_other_engine(self):
        ratio, fastest = competition.verdict({'kariricode': 90.0, 'nikic': 100.0, 'ms': 95.0})
        self.assertAlmostEqual(90 / 95, ratio)
        self.assertEqual('ms', fastest)
        with self.assertRaises(competition.CompetitionError):
            competition.verdict({'nikic': 1.0})

    def test_a_lane_keeps_each_engines_fastest_sample(self):
        measure, calls = scripted({'kariricode': [9, 8], 'nikic': [10, 12]})
        result = competition.lane(['kariricode', 'nikic'], 2, measure, require_fastest=True)
        self.assertEqual({'kariricode': 8, 'nikic': 10}, result['ms'])
        self.assertAlmostEqual(0.8, result['ratio'])
        self.assertFalse(result['confirmation_rounds'])
        self.assertEqual(['kariricode', 'nikic', 'nikic', 'kariricode'], calls)

    def test_a_lane_kariricode_does_not_lead_plays_again(self):
        measure, calls = scripted({'kariricode': [11, 11, 9, 9], 'nikic': [10, 10, 10, 10]})
        result = competition.lane(['kariricode', 'nikic'], 2, measure, require_fastest=True)
        self.assertTrue(result['confirmation_rounds'])
        self.assertAlmostEqual(0.9, result['ratio'])
        self.assertEqual(8, len(calls))

    def test_without_the_requirement_a_slower_lane_is_only_reported(self):
        measure, calls = scripted({'kariricode': [11, 11], 'nikic': [10, 10]})
        result = competition.lane(['kariricode', 'nikic'], 2, measure, require_fastest=False)
        self.assertAlmostEqual(1.1, result['ratio'])
        self.assertEqual(4, len(calls))

    def test_engines_must_read_the_same_files(self):
        measure, _ = scripted({'kariricode': [9], 'nikic': [10]}, digest=lambda engine: engine)
        with self.assertRaises(competition.CompetitionError):
            competition.lane(['kariricode', 'nikic'], 1, measure, require_fastest=False)

    def test_equal_counts_different_files_repeat_on_intersection(self):
        def runner(path, indices=None):
            def measure(engine):
                bits = [True, engine == 'nikic', engine != 'nikic']
                selected = indices if indices is not None else range(3)
                accepted = [bits[i] for i in selected]
                return (1 if indices is None or engine == 'nikic' else 2), {
                    'manifest': [(str(i), 'hash') for i in selected], 'acceptance': accepted,
                    'acceptance_digest': str(accepted), 'files': len(accepted),
                    'corpus_digest': str(selected), 'accepted': sum(accepted), 'version': None}
            return measure
        result = competition.compare(['kariricode', 'nikic'], 1, runner, 'src', False)
        self.assertIsNone(result['whole']['ratio'])
        self.assertEqual(2, result['ratio'])
        self.assertEqual(1, result['files'])
        self.assertEqual({'1': ['kariricode'], '2': ['nikic']}, result['rejected_by'])

    def test_drift_in_regular_and_confirmation_rounds(self):
        for rounds in (1, 2):
            values = iter(['a', 'a', 'b', 'b'])
            measure, _ = scripted({'kariricode': [11, 11], 'nikic': [10, 10]}, lambda _: next(values))
            with self.assertRaises(competition.CompetitionError):
                competition.lane(['kariricode', 'nikic'], rounds, measure, True)

    def test_bad_timings(self):
        for value in (0, -1, float('nan'), float('inf')):
            measure, _ = scripted({'kariricode': [value], 'nikic': [10]})
            with self.assertRaises(competition.CompetitionError):
                competition.lane(['kariricode', 'nikic'], 1, measure, False)

    def test_the_table_has_one_row_per_corpus(self):
        report = {'lanes': {'own': {'ms': {'kariricode': 9.0, 'nikic': 10.0}, 'ratio': 0.9}}}
        self.assertEqual('| Corpus | kariricode | nikic | ratio |\n|---|---|---|---|\n| own | 9.0 | 10.0 | 0.900 |',
                         competition.table(report))


if __name__ == '__main__':
    unittest.main()
