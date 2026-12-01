#!/usr/bin/env python3
"""Verify exact membership and SHA-256 integrity of a benchmark bundle."""
import argparse
import hashlib
import json
import pathlib
import re


def verify(root):
    root = pathlib.Path(root)
    manifest_path = root / 'manifest.json'
    if manifest_path.is_symlink():
        raise ValueError('symlink manifest')
    manifest = json.loads(manifest_path.read_text(encoding='utf-8'))
    if not manifest.get('revision') or manifest.get('diagnostic_only') is not True:
        raise ValueError('invalid provenance')
    expected = manifest['files']
    if not isinstance(expected, dict) or not expected:
        raise ValueError('empty manifest')
    actual = {}
    for path in root.rglob('*'):
        if path.is_symlink():
            raise ValueError('symlink in bundle')
        if path.is_file() and path != manifest_path:
            relative = path.relative_to(root).as_posix()
            actual[relative] = hashlib.sha256(path.read_bytes()).hexdigest()
    if actual.keys() != expected.keys():
        raise ValueError('bundle membership mismatch')
    for name, digest in actual.items():
        if not isinstance(expected[name], str) or not re.fullmatch('[a-f0-9]{64}', expected[name]) or expected[name] != digest:
            raise ValueError(f'artifact digest mismatch: {name}')
    return dict(revision=manifest['revision'], verified_files=len(actual),
                interpretation='Byte integrity only; not proof of semantic correctness or authenticated origin.')


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('bundle')
    args = parser.parse_args()
    print(json.dumps(verify(args.bundle), indent=2))
