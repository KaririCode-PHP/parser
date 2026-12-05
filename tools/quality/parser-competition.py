"""Wall-clock competition: KaririCode against the other complete pure-PHP parsers (ADR-021).

Runs tools/quality/parser-benchmark.php once per engine, corpus and round,
one engine per process, in an order that rotates every round, and keeps
each engine's fastest sample over all rounds. A lane is one corpus under
one PHP binary and set of ini flags; its ratio is KaririCode's time over
the fastest other engine's. With --require-fastest a lane whose ratio is
1 or more gets as many rounds again before it fails, since one slow round
on a shared runner should not decide it.

    parser-competition.py --corpus NAME=PATH... [--tolerant NAME=AUTOLOAD...]
        [--php PHP] [--ini KEY=VALUE...] [--rounds N] [--samples N] [--pin CPU]
        [--require-fastest] [--out FILE]
"""
import argparse
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[2]
BENCHMARK = ROOT / 'tools/quality/parser-benchmark.php'


class CompetitionError(Exception):
    pass


def rotated(engines, round_index):
    """The order of one round: the engine list rotated by the round's index."""
    k = round_index % len(engines)
    return engines[k:] + engines[:k]


def verdict(mins):
    """(ratio, fastest other engine) of one lane from each engine's fastest sample."""
    others = {name: value for name, value in mins.items() if name != 'kariricode'}
    if 'kariricode' not in mins or not others:
        raise CompetitionError('a lane needs kariricode and at least one other engine')
    fastest = min(others, key=others.get)
    return mins['kariricode'] / others[fastest], fastest


def play(engines, rounds, measure, start=0):
    """Each engine's fastest sample over `rounds` rounds; measure(engine) -> (ms, identity)."""
    best, identity = {}, {}
    for r in range(start, start + rounds):
        for engine in rotated(engines, r):
            ms, info = measure(engine)
            best[engine] = min(best.get(engine, ms), ms)
            identity[engine] = info
    return best, identity


def lane(engines, rounds, measure, require_fastest):
    """One lane's result; with require_fastest, a lane KaririCode does not lead plays as many rounds again."""
    best, identity = play(engines, rounds, measure)
    ratio, fastest = verdict(best)
    confirmed = False
    if require_fastest and ratio >= 1:
        more, identity = play(engines, rounds, measure, start=rounds)
        best = {name: min(best[name], more[name]) for name in best}
        ratio, fastest = verdict(best)
        confirmed = True
    digests = {info['corpus_digest'] for info in identity.values()}
    if len(digests) != 1:
        raise CompetitionError('the engines read different files')
    return {'ms': best, 'ratio': ratio, 'fastest_other': fastest, 'confirmation_rounds': confirmed,
            'files': next(iter(identity.values()))['files'],
            'accepted': {name: info['accepted'] for name, info in identity.items()},
            'versions': {name: info.get('version') for name, info in identity.items()}}


def benchmark(php, ini, pin, samples, tolerant):
    """measure(corpus) -> measure(engine) running one benchmark process."""
    prefix = ['taskset', '-c', str(pin)] if pin is not None and shutil.which('taskset') else []
    flags = [arg for pair in ini for arg in ('-d', pair)]

    def for_corpus(corpus):
        def measure(engine):
            env = dict(os.environ)
            name = 'tolerant' if engine in tolerant else engine
            if engine in tolerant:
                env['TOLERANT_AUTOLOAD'] = tolerant[engine]
            command = [*prefix, php, '-d', 'memory_limit=1G', *flags, str(BENCHMARK), name, corpus, str(samples)]
            done = subprocess.run(command, capture_output=True, text=True, cwd=ROOT, env=env)
            if done.returncode != 0:
                raise CompetitionError(f'{engine} on {corpus} failed: {done.stderr[-2000:]}')
            data = json.loads(done.stdout)
            version = data['tolerant']['version'] if data.get('tolerant') else data.get('nikic_version') if engine == 'nikic' else None
            return min(data['samples_ms']), {'corpus_digest': data['corpus_digest'], 'files': data['files'],
                                             'accepted': data['accepted'], 'php': data['php'], 'version': version}
        return measure
    return for_corpus


def table(report):
    engines = list(next(iter(report['lanes'].values()))['ms'])
    lines = ['| Corpus | ' + ' | '.join(engines) + ' | ratio |', '|---|' + '---|' * (len(engines) + 1)]
    for corpus, result in report['lanes'].items():
        cells = ' | '.join('%.1f' % result['ms'][name] for name in engines)
        lines.append(f'| {corpus} | {cells} | {result["ratio"]:.3f} |')
    return '\n'.join(lines)


def pair(text):
    name, sep, value = text.partition('=')
    if not sep or not name or not value:
        raise argparse.ArgumentTypeError('expected NAME=VALUE')
    return name, value


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument('--corpus', action='append', type=pair, required=True)
    parser.add_argument('--tolerant', action='append', type=pair, default=[])
    parser.add_argument('--php', default='php')
    parser.add_argument('--ini', action='append', default=[])
    parser.add_argument('--rounds', type=int, default=5)
    parser.add_argument('--samples', type=int, default=5)
    parser.add_argument('--pin', type=int)
    parser.add_argument('--require-fastest', action='store_true')
    parser.add_argument('--out', type=Path)
    args = parser.parse_args(argv)
    tolerant = dict(args.tolerant)
    engines = ['kariricode', 'nikic', *tolerant]
    runner = benchmark(args.php, args.ini, args.pin, args.samples, tolerant)
    try:
        lanes = {name: lane(engines, args.rounds, runner(path), args.require_fastest) for name, path in args.corpus}
    except CompetitionError as error:
        print(f'parser competition: {error}', file=sys.stderr)
        return 2
    php = subprocess.run([args.php, '-r', 'echo PHP_VERSION;'], capture_output=True, text=True).stdout
    report = {'php': php, 'ini': args.ini, 'rounds': args.rounds, 'samples': args.samples, 'lanes': lanes}
    failures = [f'{name}: {result["ratio"]:.3f} of {result["fastest_other"]}\'s time'
                for name, result in lanes.items() if result['ratio'] >= 1]
    report['status'] = 'failed' if args.require_fastest and failures else 'passed'
    report['failures'] = failures
    if args.out:
        args.out.parent.mkdir(parents=True, exist_ok=True)
        args.out.write_text(json.dumps(report, indent=2) + '\n')
    print(f'PHP {report["php"]} {" ".join(args.ini)}'.rstrip())
    print(table(report))
    for failure in failures:
        print('not the fastest: ' + failure)
    return 1 if report['status'] == 'failed' else 0


if __name__ == '__main__':
    sys.exit(main())
