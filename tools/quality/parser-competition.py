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
import math
import platform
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


def lane(engines, rounds, measure, require_fastest):
    """Retain all observations, including the confirmation rounds."""
    best, identity, observations = {}, {}, []
    for r in range(2 * rounds):
        if r == rounds and (not require_fastest or verdict(best)[0] < 1):
            break
        for engine in rotated(engines, r):
            ms, info = measure(engine)
            if not math.isfinite(ms) or ms <= 0:
                raise CompetitionError('invalid timing')
            signature = {key: info[key] for key in
                         ('corpus_digest', 'files', 'acceptance_digest', 'accepted', 'version')}
            signature.update({key: info.get(key) for key in
                              ('php', 'revision', 'nikic_reference', 'tolerant', 'opcache_active', 'jit_active')})
            if identity.setdefault(engine, signature) != signature:
                raise CompetitionError(f'{engine}: identity changed between rounds')
            observations.append(dict(info, engine_name=engine, round=r + 1))
            best[engine] = min(best.get(engine, ms), ms)
    ratio, fastest = verdict(best)
    if len({(v['corpus_digest'], v['files']) for v in identity.values()}) != 1:
        raise CompetitionError('the engines read different files')
    comparable = len({v['acceptance_digest'] for v in identity.values()}) == 1
    return {'ms': best, 'ratio': ratio if comparable else None, 'whole_ratio': ratio,
            'fastest_other': fastest, 'confirmation_rounds': len(observations) > rounds * len(engines),
            'observations': observations, 'files': observations[0]['files'],
            'accepted': {name: info['accepted'] for name, info in identity.items()},
            'versions': {name: info['version'] for name, info in identity.items()}}


def compare(engines, rounds, runner, path, required):
    whole = lane(engines, rounds, runner(path), required)
    if whole['ratio'] is not None:
        return whole
    first = whole['observations'][:len(engines)]
    excluded = {}
    indices = []
    for i, (file, _) in enumerate(first[0]['manifest']):
        rejected = [row['engine_name'] for row in first if not row['acceptance'][i]]
        if rejected:
            excluded[file] = rejected
        else:
            indices.append(i)
    if not indices:
        raise CompetitionError('no commonly accepted files')
    common = lane(engines, rounds, runner(path, indices), required)
    expected = [first[0]['manifest'][i] for i in indices]
    if any(row['manifest'] != expected or row['accepted'] != len(indices) for row in common['observations']):
        raise CompetitionError('unstable common subset')
    common.update(whole=whole, rejected_by=excluded)
    return common


def benchmark(php, ini, pin, samples, tolerant, root=ROOT):
    """measure(corpus) -> measure(engine) running one benchmark process."""
    prefix = ['taskset', '-c', str(pin)] if pin is not None and shutil.which('taskset') else []
    flags = [arg for pair in ini for arg in ('-d', pair)]

    def for_corpus(corpus, indices=None):
        def measure(engine):
            env = dict(os.environ)
            env.pop('COMPETITION_INDICES', None)
            if indices is not None:
                env['COMPETITION_INDICES'] = json.dumps(indices)
            name = 'tolerant' if engine in tolerant else engine
            if engine in tolerant:
                env['TOLERANT_AUTOLOAD'] = tolerant[engine]
            command = [*prefix, php, '-d', 'memory_limit=1G', *flags, str(root / BENCHMARK.relative_to(ROOT)), name, corpus, str(samples)]
            done = subprocess.run(command, capture_output=True, text=True, cwd=root, env=env)
            if done.returncode != 0:
                raise CompetitionError(f'{engine} on {corpus} failed: {done.stderr[-2000:]}')
            data = json.loads(done.stdout)
            version = data['tolerant']['version'] if data.get('tolerant') else data.get('nikic_version') if engine == 'nikic' else None
            if len(data['samples_ms']) != samples or any(
                    not math.isfinite(t) or t <= 0 for t in data['samples_ms']):
                raise CompetitionError('invalid samples')
            settings = dict(item.split('=', 1) for item in ini)
            if 'opcache.enable_cli' in settings and (
                    data['opcache_active'] != (settings['opcache.enable_cli'] == '1')
                    or data['jit_active'] != (settings.get('opcache.jit') == 'tracing')):
                raise CompetitionError('unexpected OPcache/JIT mode')
            if data['engine'] != name or (engine in ('microsoft', 'phpactor') and
                    data['tolerant']['package'] != engine + '/tolerant-php-parser'):
                raise CompetitionError('unexpected engine')
            return min(data['samples_ms']), dict(data, version=version)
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
    if args.rounds < 1 or len(dict(args.corpus)) != len(args.corpus):
        parser.error('positive rounds and unique corpora required')
    tolerant = dict(args.tolerant)
    if len(tolerant) != len(args.tolerant) or {'nikic', 'kariricode'} & tolerant.keys():
        parser.error('duplicate engine')
    engines = ['kariricode', 'nikic', *tolerant]
    runner = benchmark(args.php, args.ini, args.pin, args.samples, tolerant)
    try:
        lanes = {name: compare(engines, args.rounds, runner, path, args.require_fastest) for name, path in args.corpus}
    except CompetitionError as error:
        print(f'parser competition: {error}', file=sys.stderr)
        return 2
    php = subprocess.run([args.php, '-r', 'echo PHP_VERSION;'], capture_output=True, text=True).stdout
    report = {'host': platform.uname()._asdict(), 'pin': args.pin, 'php': php, 'ini': args.ini, 'rounds': args.rounds, 'samples': args.samples, 'lanes': lanes}
    failures = [f'{name}: {result["ratio"]:.3f} of {result["fastest_other"]}\'s time'
                for name, result in lanes.items() if result['ratio'] >= 1]
    failures.extend(f"{name}: whole corpus ratio {result['whole']['whole_ratio']:.3f}"
                    for name, result in lanes.items() if 'whole' in result and result['whole']['whole_ratio'] >= 1)
    report['status'] = 'failed' if args.require_fastest and failures else 'passed'
    report['failures'] = failures
    if args.out:
        args.out.parent.mkdir(parents=True, exist_ok=True)
        args.out.write_text(json.dumps(report, indent=2) + '\n')
    print(f'PHP {report["php"]} {" ".join(args.ini)}'.rstrip())
    for name, result in lanes.items():
        if 'whole' in result:
            print(f"{name}: common subset {result['files']}/{result['whole']['files']}, see rejected_by")
    print(table(report))
    for failure in failures:
        print('not the fastest: ' + failure)
    return 1 if report['status'] == 'failed' else 0


if __name__ == '__main__':
    sys.exit(main())
