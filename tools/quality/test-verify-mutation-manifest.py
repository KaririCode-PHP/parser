#!/usr/bin/env python3
"""Contracts for benchmark bundle integrity."""
import hashlib
import importlib.util
import json
import pathlib
import tempfile
import unittest

spec = importlib.util.spec_from_file_location(
    'manifest', pathlib.Path(__file__).with_name('verify-mutation-manifest.py'))
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)


class ManifestTest(unittest.TestCase):
    def test_exact_membership_and_hash(self):
        with tempfile.TemporaryDirectory() as directory:
            root = pathlib.Path(directory)
            artifact = root / 'summary.json'
            artifact.write_bytes(b'{}')
            (root / 'manifest.json').write_text(json.dumps(dict(
                revision='abc', diagnostic_only=True,
                files={'summary.json': hashlib.sha256(b'{}').hexdigest()})))
            self.assertEqual(1, module.verify(root)['verified_files'])
            artifact.write_bytes(b'changed')
            with self.assertRaisesRegex(ValueError, 'digest mismatch'):
                module.verify(root)
            artifact.write_bytes(b'{}')
            (root / 'unexpected').touch()
            with self.assertRaisesRegex(ValueError, 'membership mismatch'):
                module.verify(root)
            (root / 'unexpected').unlink()
            artifact.unlink()
            with self.assertRaisesRegex(ValueError, 'membership mismatch'):
                module.verify(root)


if __name__ == '__main__':
    unittest.main()
