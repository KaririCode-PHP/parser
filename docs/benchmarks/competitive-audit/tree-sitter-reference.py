"""Measure a native Tree-sitter reference separately from the pure-PHP matrix."""
import argparse
import hashlib
from importlib.metadata import version
import json
from pathlib import Path
import resource
import time

from tree_sitter import Language, Parser
import tree_sitter_php


def main():
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument('root', type=Path)
    ap.add_argument('manifest', type=Path)
    args = ap.parse_args()
    manifest = json.loads(args.manifest.read_text())
    inputs = [(name, (args.root / name).read_bytes()) for name, _ in manifest]
    if any(hashlib.sha256(data).hexdigest() != expected for (_, data), (_, expected) in zip(inputs, manifest)):
        ap.error('input differs from frozen SHA-256 manifest')
    parser = Parser(Language(tree_sitter_php.language_php()))
    accepted = {name: not parser.parse(source).root_node.has_error for name, source in inputs}
    for _ in range(2):
        for _, source in inputs:
            parser.parse(source)
    samples = []
    for _ in range(20):
        start = time.perf_counter_ns()
        for _, source in inputs:
            parser.parse(source)
        samples.append((time.perf_counter_ns() - start) / 1e6)
    print(json.dumps({'tree_sitter': version('tree-sitter'), 'grammar': version('tree-sitter-php'),
                      'files': len(inputs), 'accepted': sum(accepted.values()), 'acceptance': accepted,
                      'samples_ms': samples, 'rss_peak_bytes': resource.getrusage(resource.RUSAGE_SELF).ru_maxrss * 1024},
                     indent=2))


if __name__ == '__main__':
    main()
