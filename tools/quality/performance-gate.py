"""Instruction-count gate: KaririCode's parse against nikic/php-parser's (ADR-021).

Valgrind Cachegrind counts the instructions of one steady parse-only pass
of each engine over each corpus: a run of a warm-up pass and two passes
less a run of a warm-up pass and one (tools/quality/parser-instructions.php).
Counts are deterministic for one PHP build, so the gate needs no repeats;
they move with the build, so it compares ratios, not counts: KaririCode's
instructions over nikic/php-parser's, both measured in the same job.

    performance-gate.py measure [--php PHP] [--jobs N] [--nikic-cache FILE] --out FILE CORPUS=PATH...
    performance-gate.py check MEASUREMENT [--baseline FILE]
    performance-gate.py update MEASUREMENT [--baseline FILE]

nikic/php-parser's counts depend only on the PHP binary and its flags, the
harness, nikic/php-parser's version and the corpus: --nikic-cache keeps them
under a digest of all five, so a second run on one host measures this
parser alone (tools/quality/pre-push.py uses it).

`check` fails when a corpus's ratio exceeds the baseline's by more than the
tolerance, or when a corpus is not the one the baseline measured. It says
so, and how much room is left, when the ratio improved past the tolerance:
`update` then records the new ratios, which only a reviewed commit changes.
"""
import argparse
from concurrent.futures import ThreadPoolExecutor
import hashlib
import json
from pathlib import Path
import re
import shutil
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[2]
HARNESS = ROOT / 'tools/quality/parser-instructions.php'
BASELINE = ROOT / 'tools/quality/performance-baseline.json'
ENGINES = ('kariricode', 'nikic')
TOLERANCE = 0.01
PHP_FLAGS = ('-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=disable', '-d', 'opcache.jit_buffer_size=0',
             '-d', 'memory_limit=2G', '-d', 'pcov.enabled=0', '-d', 'xdebug.mode=off')
VALGRIND = ('valgrind', '--tool=cachegrind', '--cache-sim=no', '--cachegrind-out-file=/dev/null')
REFS = re.compile(r'I\s+refs:\s+([\d,]+)')


class GateError(Exception):
    pass


def instructions(stderr):
    """The total of Valgrind's `I refs` line."""
    match = REFS.search(stderr)
    if match is None:
        raise GateError('Valgrind reported no instruction count')
    return int(match.group(1).replace(',', ''))


def run(php, engine, corpus, passes):
    """One Valgrind run: (identity printed by the harness, instructions)."""
    command = [*VALGRIND, php, *PHP_FLAGS, str(HARNESS), engine, corpus, str(passes)]
    done = subprocess.run(command, capture_output=True, text=True, cwd=ROOT)
    if done.returncode != 0:
        raise GateError(f'{engine} on {corpus} ({passes} passes) failed: {done.stderr[-2000:]}')
    return json.loads(done.stdout.strip().splitlines()[-1]), instructions(done.stderr)


def steady(one, two):
    """One steady pass: the run with two passes less the run with one."""
    if two <= one:
        raise GateError(f'a second pass cost nothing ({one} then {two} instructions)')
    return two - one


def fingerprint(php):
    """The PHP side of a cached count: the binary, its version line, the flags and the harness."""
    binary = Path(shutil.which(php) or php).resolve()
    version = subprocess.run([php, '-v'], capture_output=True, text=True).stdout.splitlines()[:1]
    return {'php': hashlib.sha256(binary.read_bytes()).hexdigest(), 'version': version, 'flags': list(PHP_FLAGS),
            'harness': hashlib.sha256(HARNESS.read_bytes()).hexdigest()}


def cache_key(php_side, identity):
    """The key of nikic/php-parser's counts on one corpus."""
    material = {**php_side, 'corpus': identity['corpus_digest'], 'nikic': identity.get('nikic')}
    return hashlib.sha256(json.dumps(material, sort_keys=True).encode()).hexdigest()


def measure(php, corpora, jobs, cache=None, php_side=None):
    """Steady passes and ratios per corpus; `cache` (a dict) holds nikic/php-parser's runs by cache_key()."""
    def runs(tasks):
        with ThreadPoolExecutor(max_workers=jobs) as pool:
            return list(pool.map(lambda t: (t, run(php, t[2], t[1], t[3])), tasks))

    own = runs([(name, path, 'kariricode', passes) for name, path in corpora for passes in (1, 2)])
    report = {'php': None, 'corpora': {}}
    for (name, path, engine, passes), (identity, count) in own:
        entry = report['corpora'].setdefault(name, {'path': path, 'files': identity['files'], 'bytes': identity['bytes'],
                                                    'corpus_digest': identity['corpus_digest'], 'nikic': identity.get('nikic'),
                                                    'runs': {}})
        entry['runs'].setdefault(engine, {})[str(passes)] = count
        report['php'] = identity['php']
    missing = []
    for name, path in corpora:
        entry = report['corpora'][name]
        key = cache_key(php_side, entry) if cache is not None else None
        if key is not None and key in cache:
            entry['runs']['nikic'] = dict(cache[key])
            entry['cached'] = True
        else:
            missing += [(name, path, 'nikic', passes) for passes in (1, 2)]
    for (name, path, engine, passes), (identity, count) in runs(missing):
        entry = report['corpora'][name]
        if identity['corpus_digest'] != entry['corpus_digest']:
            raise GateError(f'{name}: the engines read different files')
        entry['runs'].setdefault(engine, {})[str(passes)] = count
        if cache is not None and len(entry['runs'][engine]) == 2:
            cache[cache_key(php_side, entry)] = dict(entry['runs'][engine])
    for entry in report['corpora'].values():
        entry['steady'] = {engine: steady(runs_['1'], runs_['2']) for engine, runs_ in entry['runs'].items()}
        entry['ratio'] = entry['steady']['kariricode'] / entry['steady']['nikic']
    return report


def check(measurement, baseline):
    """The verdict: per corpus, the measured ratio against the baseline's."""
    tolerance = baseline.get('tolerance', TOLERANCE)
    lanes, failures, notes = {}, [], []
    for name, expected in baseline['corpora'].items():
        found = measurement['corpora'].get(name)
        if found is None:
            failures.append(f'{name}: not measured')
            continue
        if found['corpus_digest'] != expected['corpus_digest']:
            failures.append(f'{name}: the corpus changed ({found["files"]} files, digest {found["corpus_digest"][:12]}); '
                            'measure the baseline again from main and review it')
            continue
        limit = expected['ratio'] * (1 + tolerance)
        lanes[name] = {'ratio': found['ratio'], 'baseline': expected['ratio'], 'limit': limit,
                       'change': found['ratio'] / expected['ratio'] - 1}
        if found['ratio'] > limit:
            failures.append(f'{name}: {found["ratio"]:.4f} of nikic/php-parser\'s instructions, '
                            f'{lanes[name]["change"]:+.2%} over the baseline\'s {expected["ratio"]:.4f} (limit {limit:.4f})')
        elif found['ratio'] < expected['ratio'] * (1 - 2 * tolerance):
            notes.append(f'{name}: {lanes[name]["change"]:+.2%} against the baseline; `update` records it')
    return {'status': 'failed' if failures else 'passed', 'php': measurement.get('php'), 'tolerance': tolerance,
            'lanes': lanes, 'failures': failures, 'notes': notes}


def updated(measurement, baseline):
    """The baseline with the measured ratios and corpora."""
    result = {key: value for key, value in baseline.items() if key != 'corpora'}
    result['php'] = measurement['php']
    result['corpora'] = {name: {'path': entry['path'], 'files': entry['files'], 'corpus_digest': entry['corpus_digest'],
                                'steady': entry['steady'], 'ratio': round(entry['ratio'], 6)}
                         for name, entry in measurement['corpora'].items()}
    return result


def corpus_argument(text):
    name, sep, path = text.partition('=')
    if not sep or not name or not path:
        raise argparse.ArgumentTypeError('expected NAME=PATH')
    return name, path


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    sub = parser.add_subparsers(dest='command', required=True)
    m = sub.add_parser('measure')
    m.add_argument('corpora', nargs='+', type=corpus_argument)
    m.add_argument('--php', default='php')
    m.add_argument('--jobs', type=int, default=2)
    m.add_argument('--out', type=Path, required=True)
    m.add_argument('--nikic-cache', type=Path)
    for name in ('check', 'update'):
        c = sub.add_parser(name)
        c.add_argument('measurement', type=Path)
        c.add_argument('--baseline', type=Path, default=BASELINE)
    args = parser.parse_args(argv)
    try:
        if args.command == 'measure':
            cache = json.loads(args.nikic_cache.read_text()) if args.nikic_cache and args.nikic_cache.is_file() else {}
            php_side = fingerprint(args.php) if args.nikic_cache else None
            report = measure(args.php, args.corpora, args.jobs, cache if args.nikic_cache else None, php_side)
            if args.nikic_cache:
                args.nikic_cache.parent.mkdir(parents=True, exist_ok=True)
                args.nikic_cache.write_text(json.dumps(cache, indent=1) + '\n')
            args.out.parent.mkdir(parents=True, exist_ok=True)
            args.out.write_text(json.dumps(report, indent=2) + '\n')
            print(json.dumps({name: round(entry['ratio'], 4) for name, entry in report['corpora'].items()}))
            return 0
        measurement = json.loads(args.measurement.read_text())
        baseline = json.loads(args.baseline.read_text())
        if args.command == 'update':
            args.baseline.write_text(json.dumps(updated(measurement, baseline), indent=2) + '\n')
            return 0
        verdict = check(measurement, baseline)
        print(json.dumps(verdict, indent=2))
        return 0 if verdict['status'] == 'passed' else 1
    except GateError as error:
        print(f'performance gate: {error}', file=sys.stderr)
        return 2


if __name__ == '__main__':
    sys.exit(main())
