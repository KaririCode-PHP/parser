"""Compare the candidate to independent worktrees, retaining every paired process."""
import argparse
import importlib.util
import json
import math
from pathlib import Path
import random
from statistics import median
import sys

spec = importlib.util.spec_from_file_location('competition', Path(__file__).with_name('parser-competition.py'))
competition = importlib.util.module_from_spec(spec)
spec.loader.exec_module(competition)

LIMITS = {'p50_ms': 1.02, 'p95_ms': 1.05, 'peak_rss_bytes': 1.05}


def interval(values, limit):
    # Resample independent process pairs, never the passes within a process.
    rng = random.Random(20261211)
    draws = sorted(median(rng.choices(values, k=len(values))) for _ in range(4000))
    low, high = draws[99], draws[3899]
    status = 'regression' if low > limit else 'pass' if high <= limit else 'review'
    return dict(ratio=median(values), low=low, high=high, limit=limit, status=status)


def assess(pairs):
    reference = pairs[0]['base']
    losses = set()
    for pair in pairs:
        for side in ('base', 'candidate'):
            row = pair[side]
            for key in ('manifest', 'php', 'opcache_active', 'jit_active', 'nikic_reference'):
                if row[key] != reference[key]:
                    raise ValueError(f'unmatched {key}')
            if len(row['acceptance']) != len(reference['manifest']):
                raise ValueError('incomplete acceptance vector')
            for key in ('revision', 'acceptance'):
                if row[key] != pairs[0][side][key]:
                    raise ValueError(f'unstable {key}')
            for key in LIMITS:
                if not row[key] or not math.isfinite(row[key]) or row[key] < 0:
                    raise ValueError(f'invalid {key}')
        for i, accepted in enumerate(pair['base']['acceptance']):
            if accepted and not pair['candidate']['acceptance'][i]:
                losses.add(reference['manifest'][i][0])
    metrics = {key: interval([p['candidate'][key] / p['base'][key] for p in pairs], limit)
               for key, limit in LIMITS.items()}
    states = {metric['status'] for metric in metrics.values()}
    status = 'coverage-loss' if losses else 'regression' if 'regression' in states else (
        'review' if 'review' in states or reference['acceptance'] != pairs[0]['candidate']['acceptance'] else 'pass')
    return dict(status=status, lost=sorted(losses), metrics=metrics, pairs=pairs)


def sample(base, candidate, count):
    pairs = []
    for i in range(count):
        order = [('base', base), ('candidate', candidate)]
        if i % 2:
            order.reverse()
        pairs.append({side: measure('kariricode')[1] for side, measure in order})
    return assess(pairs)


def locked_inputs(tree):
    # Root package metadata (including the declared specification) changes
    # the content hash without changing any installed package.
    lock = json.loads((tree / 'composer.lock').read_text())
    del lock['content-hash']
    return lock


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--base', type=competition.pair, action='append', required=True)
    parser.add_argument('--corpus', type=competition.pair, action='append', required=True)
    parser.add_argument('--ini', action='append', default=[])
    parser.add_argument('--php', default='php')
    parser.add_argument('--pin', type=int)
    parser.add_argument('--pairs', type=int, default=10)
    parser.add_argument('--out', type=Path, required=True)
    parser.add_argument('--enforce', action='store_true', help='block on provisional timing limits too')
    args = parser.parse_args()
    if args.pairs < 10 or args.pairs % 2:
        parser.error('at least ten balanced pairs required')
    if len(dict(args.base)) != len(args.base) or len(dict(args.corpus)) != len(args.corpus):
        parser.error('duplicate comparison names')
    root = competition.ROOT
    report = {}
    failed = False
    args.out.parent.mkdir(parents=True, exist_ok=True)
    for name, path in args.base:
        base = Path(path).resolve()
        if locked_inputs(base) != locked_inputs(root):
            raise ValueError(f'{name}: mismatched locked dependencies')
        for file in ('tools/quality/parser-benchmark.php', 'tools/quality/bootstrap.php', 'tools/quality/parser-lifecycle.php'):
            if (base / file).read_bytes() != (root / file).read_bytes():
                raise ValueError(f'{name}: mismatched {file}')
        report[name] = {}
        for corpus, directory in args.corpus:
            runners = [competition.benchmark(args.php, args.ini, args.pin, 20, {}, tree)(
                str(Path(directory).resolve())) for tree in (base, root)]
            result = sample(*runners, args.pairs)
            report[name][corpus] = result
            print(name, corpus, result['status'], flush=True)
            args.out.write_text(json.dumps(report, indent=2) + '\n')
            failed |= result['status'] == 'coverage-loss' or (args.enforce and result['status'] != 'pass')
    return int(failed)


if __name__ == '__main__':
    sys.exit(main())
