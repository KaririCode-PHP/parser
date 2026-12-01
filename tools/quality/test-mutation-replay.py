#!/usr/bin/env python3
import importlib.util
import json
import pathlib
import sys
import tempfile
import unittest
import zipfile

spec = importlib.util.spec_from_file_location('replay', pathlib.Path(__file__).with_name('mutation-replay.py'))
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)


class MutationReplayTest(unittest.TestCase):
    def test_captures_both_streams_and_nonzero_exit(self):
        with tempfile.TemporaryDirectory() as directory:
            result = module.capture([sys.executable, '-c', 'import sys; print("out"); print("err", file=sys.stderr); sys.exit(7)'], pathlib.Path(directory), 5)
            self.assertEqual(('exited', 7, None), (result['termination'], result['exit_code'], result['signal']))
            self.assertEqual('out\n', result['stdout'])
            self.assertEqual('err\n', result['stderr'])

    def test_reports_timeout_and_signal(self):
        with tempfile.TemporaryDirectory() as directory:
            result = module.capture([sys.executable, '-c', 'import time; time.sleep(30)'], pathlib.Path(directory), 0.1)
            self.assertEqual(('timeout', None, 9), (result['termination'], result['exit_code'], result['signal']))

    def test_output_is_bounded(self):
        with tempfile.TemporaryDirectory() as directory:
            result = module.capture([sys.executable, '-c', 'import sys; exec("while True: sys.stderr.write(\'x\'*65536); sys.stderr.flush()")'], pathlib.Path(directory), 5)
            self.assertEqual('output_limit', result['termination'])
            self.assertLessEqual(len(result['stderr']), module.CAPTURE_LIMIT)
            self.assertTrue(result['truncated']['stderr'])

    def bundle(self, root, original='original', changed='changed'):
        archive = root / 'fixture.zip'
        stats = dict(errorCount=1, timeOutCount=0, syntaxErrorCount=0)
        entry = dict(mutator=dict(originalFilePath='/runner/src/Probe.php', originalStartLine=1,
                                  mutatorName='TestMutation', originalSourceCode=original, mutatedSourceCode=changed),
                     diff='-original\n+changed')
        with zipfile.ZipFile(archive, 'w') as bundle:
            bundle.writestr('summary.json', json.dumps(dict(stats=stats)))
            bundle.writestr('mutations.json', json.dumps(dict(stats=stats, errored=[entry], timeouted=[], syntaxErrors=[])))
        return archive

    def test_exact_source_and_restoration(self):
        with tempfile.TemporaryDirectory() as directory:
            root = pathlib.Path(directory)
            source = root / 'src/Probe.php'
            source.parent.mkdir()
            source.write_text('original')
            archive = self.bundle(root)
            command = [sys.executable, '-c', 'import pathlib,sys; sys.exit(0 if pathlib.Path("src/Probe.php").read_text()=="original" else 2)']
            result = module.replay(root, 'src/Probe.php', archive, command, 5)
            self.assertEqual(1, result['count'])
            self.assertEqual(2, result['rows'][0]['process']['exit_code'])
            self.assertEqual('original', source.read_text())
            source.write_text('stale')
            with self.assertRaisesRegex(ValueError, 'stale'):
                module.replay(root, 'src/Probe.php', archive, command, 5)
            self.assertEqual('stale', source.read_text())

    def test_failing_baseline_prevents_mutation(self):
        with tempfile.TemporaryDirectory() as directory:
            root = pathlib.Path(directory)
            source = root / 'src/Probe.php'
            source.parent.mkdir()
            source.write_text('original')
            archive = self.bundle(root)
            with self.assertRaisesRegex(RuntimeError, 'unmutated replay probe failed'):
                module.replay(root, 'src/Probe.php', archive, [sys.executable, '-c', 'raise SystemExit(2)'], 5)
            self.assertEqual('original', source.read_text())


if __name__ == '__main__':
    unittest.main()
