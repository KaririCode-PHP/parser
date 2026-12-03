import copy
import importlib.util
import json
from pathlib import Path
import tempfile
import unittest

spec = importlib.util.spec_from_file_location('selective', Path(__file__).with_name('mutation-selective-guard.py'))
guard = importlib.util.module_from_spec(spec)
spec.loader.exec_module(guard)

ROOT = Path('/work/parser')


def mutant(path):
    return {'mutator': {'originalFilePath': str(ROOT / path)}}


class SelectiveGuardTest(unittest.TestCase):
    def setUp(self):
        self.scope = {'mode': 'changed', 'base': 'abc', 'files': ['src/A.php', 'src/B.php'], 'reason': '2 file(s)'}
        counts = dict.fromkeys(guard.COUNTS, 0)
        counts.update(totalMutantsCount=102, killedCount=96, escapedCount=3, timeOutCount=1, skippedCount=2)
        self.mutations = {'stats': counts, 'killed': [mutant('src/A.php')] * 92 + [mutant('src/B.php')] * 4,
                          'escaped': [mutant('src/B.php')] * 3, 'timeouted': [mutant('src/A.php')]}
        self.summary = {'stats': {k: v for k, v in counts.items() if k != 'killedByStaticAnalysisCount'}}

    def stats(self, **changes):
        """Both reports with the same counts changed."""
        summary, mutations = copy.deepcopy(self.summary), copy.deepcopy(self.mutations)
        summary['stats'].update(changes)
        mutations['stats'].update(changes)
        return summary, mutations

    def check(self, scope=None, summary=None, mutations=None, **kwargs):
        args = {'console': 'Infection - PHP Mutation Testing Framework version 0.35.10\n', 'exit_code': 0,
                'seconds': 120.0, 'config_sha': guard.CONFIG_SHA256, 'root': ROOT}
        args.update(kwargs)
        pick = lambda value, default: default if value is None else value
        return guard.validate(pick(scope, self.scope), pick(summary, self.summary), pick(mutations, self.mutations), **args)

    def test_policy_comes_from_the_full_gate(self):
        self.assertEqual((90.0, 'Infection - PHP Mutation Testing Framework version 0.35.10'), (guard.MIN_MSI, guard.INFECTION))

    def test_a_valid_selective_run_passes(self):
        verdict = self.check()
        self.assertEqual('passed', verdict['status'])
        self.assertAlmostEqual(97.0, verdict['metrics']['msi'])
        self.assertAlmostEqual(96.0, verdict['strict_metrics']['msi'])
        self.assertAlmostEqual(96.0, verdict['test_kill_rate'])
        self.assertIn('2 time-skipped mutant(s) left the population', verdict['notes'])

    def test_nothing_mutable_passes(self):
        zero = {**dict.fromkeys(guard.COUNTS, 0), 'totalMutantsCount': 0}
        verdict = self.check(summary={'stats': dict(zero)}, mutations={'stats': dict(zero), 'killed': []})
        self.assertEqual(('passed', ['no mutable code in the selection']), (verdict['status'], verdict['notes']))

    def test_only_time_skipped_mutants_pass_with_a_note(self):
        stats = {**dict.fromkeys(guard.COUNTS, 0), 'totalMutantsCount': 3, 'skippedCount': 3}
        verdict = self.check(summary={'stats': dict(stats)}, mutations={'stats': dict(stats)})
        self.assertEqual('passed', verdict['status'])
        self.assertIn('time-skipped', verdict['notes'][0])

    def test_a_run_without_source_reads_as_an_empty_population(self):
        with tempfile.TemporaryDirectory() as directory:
            reports = Path(directory)
            message = ' [OK] Could not find any modified\n lines for the git filter "AMR" and the base "abc".'
            summary, mutations = guard.load(reports, message, 0)
            self.assertEqual((0, 0), (summary['stats']['totalMutantsCount'], mutations['stats']['totalMutantsCount']))
            self.assertEqual('passed', self.check(summary=summary, mutations=mutations)['status'])
            for console, code in (('', 0), (message, 1)):
                with self.subTest(console=console, code=code), self.assertRaises(ValueError):
                    guard.load(reports, console, code)
            (reports / 'summary.json').write_text(json.dumps(self.summary))
            (reports / 'mutations.json').write_text(json.dumps(self.mutations))
            self.assertEqual(self.summary, guard.load(reports, '', 1)[0], 'reports win over the exit code')

    def test_rejects_a_changed_toolchain_or_failed_run(self):
        for kwargs in ({'config_sha': 'changed'}, {'console': 'Infection 0.29'}, {'exit_code': 1},
                       {'exit_code': None}, {'seconds': 0}, {'seconds': float('nan')}):
            with self.subTest(kwargs=kwargs), self.assertRaises(ValueError):
                self.check(**kwargs)

    def test_rejects_a_scope_that_is_not_selective(self):
        for change in ({'mode': 'full'}, {'mode': 'none'}, {'files': []}):
            with self.subTest(change=change), self.assertRaises(ValueError):
                self.check(scope={**self.scope, **change})

    def test_rejects_mutants_outside_the_selection(self):
        mutations = copy.deepcopy(self.mutations)
        mutations['escaped'][0] = mutant('src/C.php')
        with self.assertRaisesRegex(ValueError, 'src/C.php'):
            self.check(mutations=mutations)

    def test_rejects_reports_that_disagree(self):
        summary, mutations = self.stats(totalMutantsCount=101)
        with self.assertRaisesRegex(ValueError, 'unreconciled'):
            self.check(summary=summary, mutations=mutations)
        summary = copy.deepcopy(self.summary)
        summary['stats']['escapedCount'] = 4
        with self.assertRaisesRegex(ValueError, 'disagree on escapedCount'):
            self.check(summary=summary)
        mutations = copy.deepcopy(self.mutations)
        mutations['escaped'].pop()
        with self.assertRaisesRegex(ValueError, 'escaped section'):
            self.check(mutations=mutations)
        mutations = copy.deepcopy(self.mutations)
        del mutations['stats']['killedByStaticAnalysisCount']
        with self.assertRaisesRegex(ValueError, 'invalid mutant counts'):
            self.check(mutations=mutations)

    def test_rejects_quality_regressions(self):
        for change in ('uncovered', 'ignored', 'msi', 'strict'):
            if change == 'uncovered':
                summary, mutations = self.stats(notCoveredCount=1, killedCount=95)
                mutations['uncovered'] = [mutations['killed'].pop()]
            elif change == 'ignored':
                summary, mutations = self.stats(ignoredCount=1, killedCount=95)
                mutations['ignored'] = [mutations['killed'].pop()]
            elif change == 'msi':
                summary, mutations = self.stats(escapedCount=12, killedCount=87)
                mutations['escaped'] += [mutations['killed'].pop() for _ in range(9)]
            else:
                summary, mutations = self.stats(timeOutCount=10, killedCount=87)
                mutations['timeouted'] += [mutations['killed'].pop() for _ in range(9)]
            with self.subTest(change=change), self.assertRaises(ValueError):
                self.check(summary=summary, mutations=mutations)


if __name__ == '__main__':
    unittest.main()
