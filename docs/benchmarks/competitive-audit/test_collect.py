"""Fast regression tests for checkpoint provenance (no PHP or corpora required)."""
import copy
import json
from pathlib import Path
import shutil
import tempfile
import unittest

from collect import ensure_protocol, fingerprint_tree, invalid_reason, runtime_identity, sha256_file, decode_timeout


class ProtocolTest(unittest.TestCase):
    def test_fresh_and_identical_protocol(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            path = root / 'protocol.json'
            ensure_protocol(path, root, {'schema': 2})
            ensure_protocol(path, root, {'schema': 2})
            self.assertEqual(json.loads(path.read_text()), {'schema': 2})
            with self.assertRaisesRegex(ValueError, 'protocol differs'):
                ensure_protocol(path, root, {'schema': 3})

    def test_legacy_records_without_protocol_refused(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / 'old.json').write_text('{}')
            with self.assertRaisesRegex(ValueError, 'no protocol'):
                ensure_protocol(root / 'protocol.json', root, {'schema': 2})

    def test_dependency_bytes_and_names(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            path = root / 'file'
            path.write_bytes(b'a')
            before = fingerprint_tree(root)
            path.write_bytes(b'b')
            self.assertNotEqual(before, fingerprint_tree(root))
            path.write_bytes(b'a')
            self.assertEqual(before, fingerprint_tree(root))
            path.rename(root / 'renamed')
            self.assertNotEqual(before, fingerprint_tree(root))
            self.assertEqual(len(sha256_file(root / 'renamed')), 64)
            (root / 'alias').symlink_to(root / 'renamed')
            with self.assertRaisesRegex(ValueError, 'symlink'):
                fingerprint_tree(root)

    @unittest.skipUnless(shutil.which('php'), 'PHP CLI unavailable')
    def test_runtime_fingerprint(self):
        binary = shutil.which('php')
        with tempfile.TemporaryDirectory() as tmp:
            wrapper = Path(tmp) / 'php'
            wrapper.write_text('#!/bin/sh\nexec "' + binary + '" "$@"\n')
            wrapper.chmod(0o755)
            first = runtime_identity(str(wrapper))
            self.assertEqual(first['command_sha256'], sha256_file(wrapper))
            self.assertEqual(first['binary_sha256'], sha256_file(first['binary']))
            wrapper.write_text(wrapper.read_text() + '# modified wrapper\n')
            self.assertNotEqual(first, runtime_identity(str(wrapper)))

    def test_timeout_decoding(self):
        self.assertEqual(decode_timeout(b'abc'), 'abc')
        self.assertEqual(decode_timeout('abc'), 'abc')
        self.assertEqual(decode_timeout(None), '')

    def test_checkpoint_contract(self):
        identity = {'engine': 'kariricode', 'mode': 'plain', 'build': '8.4.28',
                    'corpus': 'own', 'round': 1, 'command': ['php'], 'production_revision': 'base'}
        record = dict(identity, exit=0, data={'engine': 'kariricode', 'php': '8.4.28',
                      'revision': 'checkout', 'opcache_cli': '0', 'jit_active': False,
                      'files': 2, 'corpus_digest': 'digest', 'samples_ms': [1, 2, 3, 4, 5],
                      'accepted': 2, 'bytes': 100, 'acceptance_digest': 'a' * 64,
                      'peak_php_bytes': 1024, 'peak_rss_bytes': 2048})
        check = lambda row: invalid_reason(row, identity, {'files': 2}, 'digest', 5, 'checkout')
        self.assertIsNone(check(record))
        for key, value in [('exit', 1), ('round', 2), ('invalid', 'bad'), ('command', ['other']),
                           ('production_revision', 'other'), ('data', None)]:
            broken = copy.deepcopy(record)
            broken[key] = value
            self.assertIsNotNone(check(broken), key)
        for key, value in [('revision', 'other'), ('php', '8.5'), ('jit_active', True),
                           ('opcache_cli', '1'), ('corpus_digest', 'other'), ('files', 3),
                           ('engine', 'nikic'), ('samples_ms', [1, 2]), ('samples_ms', [1, 2, 3, 4, float('nan')]),
                           ('samples_ms', [1, 2, 3, 4, 0]), ('accepted', 3), ('bytes', 0),
                           ('acceptance_digest', 'invalid'), ('peak_php_bytes', -1), ('peak_rss_bytes', 0)]:
            broken = copy.deepcopy(record)
            broken['data'][key] = value
            self.assertIsNotNone(check(broken), key)


if __name__ == '__main__':
    unittest.main()
