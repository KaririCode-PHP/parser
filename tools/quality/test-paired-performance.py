import importlib.util
from pathlib import Path
import unittest
from tempfile import TemporaryDirectory

spec = importlib.util.spec_from_file_location('paired', Path(__file__).with_name('paired-performance.py'))
paired = importlib.util.module_from_spec(spec)
spec.loader.exec_module(paired)


def row(**changes):
    return dict(dict(manifest=[['a', 'hash']], acceptance=[True], revision='sha', php='8.4',
                     opcache_active=False, jit_active=False, nikic_reference='ref',
                     p50_ms=90, p95_ms=100, peak_rss_bytes=1000), **changes)


class PairedTest(unittest.TestCase):
    def test_lock_comparison_ignores_only_the_root_hash(self):
        with TemporaryDirectory() as tree:
            path = Path(tree) / 'composer.lock'
            path.write_text('{"content-hash":"a","packages":[{"version":"1"}]}')
            original = paired.locked_inputs(Path(tree))
            path.write_text('{"content-hash":"b","packages":[{"version":"1"}]}')
            self.assertEqual(original, paired.locked_inputs(Path(tree)))
            path.write_text('{"content-hash":"b","packages":[{"version":"2"}]}')
            self.assertNotEqual(original, paired.locked_inputs(Path(tree)))

    def check(self, **changes):
        return paired.assess([dict(base=row(), candidate=row(**changes)) for _ in range(10)])

    def test_slower_but_still_ahead_of_100ms_rival(self):
        self.assertEqual('regression', self.check(p50_ms=99)['status'])

    def test_tail_and_memory(self):
        self.assertEqual('regression', self.check(p95_ms=106)['status'])
        self.assertEqual('regression', self.check(peak_rss_bytes=1051)['status'])

    def test_ambiguous_control(self):
        self.assertEqual('review', paired.interval([0.95, 1.1] * 5, 1.02)['status'])

    def test_coverage(self):
        self.assertEqual(['a'], self.check(acceptance=[False])['lost'])

    def test_invalid_measurement(self):
        for changes in (dict(peak_rss_bytes=None), dict(p50_ms=float('nan')), dict(jit_active=True)):
            with self.assertRaises(ValueError):
                self.check(**changes)

    def test_balanced_control(self):
        calls = []

        def runner(name):
            def measure(engine):
                calls.append(name)
                return 90, row()
            return measure
        self.assertEqual('pass', paired.sample(runner('A'), runner('B'), 10)['status'])
        self.assertEqual(list('ABBA') * 5, calls)


if __name__ == '__main__':
    unittest.main()
