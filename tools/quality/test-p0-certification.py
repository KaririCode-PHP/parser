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

    def test_missing_or_failed_stage_rejects_certification(self):
        del self.stages['fuzz']
        self.assertFalse(module.verdict(self.stages, [], {}, 0)['gates_pass'])
        self.stages['fuzz'] = 1
        self.assertEqual('pending', module.verdict(self.stages, [], {}, 0)['integral_certification'])


if __name__ == '__main__':
    unittest.main()
