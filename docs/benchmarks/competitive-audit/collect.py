"""Collect independent, resumable samples using the ADR-021 PHP benchmark."""
import argparse
from datetime import datetime, timezone
import hashlib
import json
import math
import os
import platform
from pathlib import Path
import subprocess
import time

ROOT = Path(__file__).resolve().parents[3]
REVISION = '0e1428b2794c906e4c010ffb9152bdf091033a66'
CORPORA = {'nikic': 'vendor/nikic/php-parser/lib', 'symfony': 'build/perf/symfony', 'own': 'build/perf/own/src'}
MODES = {
    'plain': ['opcache.enable_cli=0', 'opcache.jit_buffer_size=0'],
    'opcache': ['opcache.enable_cli=1', 'opcache.jit_buffer_size=0'],
    'tracing': ['opcache.enable_cli=1', 'opcache.jit_buffer_size=128M', 'opcache.jit=tracing'],
}
ENGINES = ['kariricode', 'nikic', 'microsoft', 'phpactor']
REFERENCES = {
    'nikic': '95d3450d7b8421795182fb4e310aa3c949423fa7',
    'microsoft': '3eccfd273323aaf69513e2f1c888393f5947804b',
    'phpactor': 'e2b5a43cbc6521f14f801ca26a02f385fcee2164',
}


def write_json(path, value):
    temp = path.with_suffix('.tmp')
    temp.write_text(json.dumps(value, indent=2) + '\n')
    temp.replace(path)


def sha256_file(path):
    with Path(path).open('rb') as stream:
        return hashlib.file_digest(stream, 'sha256').hexdigest() if hasattr(hashlib, 'file_digest') else hash_stream(stream)


def hash_stream(stream):
    digest = hashlib.sha256()
    for chunk in iter(lambda: stream.read(1024 * 1024), b''):
        digest.update(chunk)
    return digest.hexdigest()


def fingerprint_tree(root):
    root = Path(root)
    if not root.is_dir():
        raise ValueError(f'missing dependency directory: {root}')
    digest = hashlib.sha256()
    for path in sorted(root.rglob('*')):
        if path.is_symlink():
            raise ValueError(f'symlink in dependency tree: {path}; use an isolated installation')
        if path.is_file():
            row = [path.relative_to(root).as_posix(), sha256_file(path)]
            digest.update((json.dumps(row, separators=(',', ':')) + '\n').encode())
    return digest.hexdigest()


def runtime_identity(runtime):
    # Hash the wrapper AND the actual PHP executable; the wrapper may set INI paths.
    raw = subprocess.check_output([runtime, '-r',
        'echo json_encode([PHP_VERSION, PHP_BINARY, php_ini_loaded_file(), php_ini_scanned_files(), get_loaded_extensions()], JSON_THROW_ON_ERROR);'], text=True)
    build, executable, ini, scanned, extensions = json.loads(raw)
    configs = ([ini] if ini else []) + ([p.strip() for p in scanned.split(',') if p.strip()] if scanned else [])
    return {'version': build, 'command': runtime, 'command_sha256': sha256_file(runtime),
            'binary': str(Path(executable).resolve()), 'binary_sha256': sha256_file(executable),
            'ini': [[p, sha256_file(p)] for p in configs], 'extensions': sorted(extensions)}


def ensure_protocol(path, raw, protocol):
    if path.exists():
        if json.loads(path.read_text()) != protocol:
            raise ValueError('existing matrix protocol differs; select a new --work directory')
    elif any(raw.glob('*.json')):
        raise ValueError('existing matrix records have no protocol; select a new --work directory')
    else:
        write_json(path, protocol)


def invalid_reason(record, identity, expected, digest, samples, checkout):
    if record.get('exit') != 0 or record.get('invalid'):
        return 'failed or invalid attempt'
    if any(record.get(key) != value for key, value in identity.items()):
        return 'record identity or command differs'
    data = record.get('data')
    if not isinstance(data, dict):
        return 'missing benchmark data'
    mode, engine = identity['mode'], identity['engine']
    if (data.get('files') != expected['files'] or data.get('corpus_digest') != digest
            or data.get('jit_active') is not (mode == 'tracing')
            or str(data.get('opcache_cli')) != ('0' if mode == 'plain' else '1')
            or data.get('revision') != checkout or data.get('php') != identity['build']
            or data.get('engine') != ('tolerant' if engine in ('microsoft', 'phpactor') else engine)):
        return 'benchmark revision, build, engine, corpus or execution mode differs'
    timings = data.get('samples_ms')
    if not isinstance(timings, list) or len(timings) != samples or any(
        type(x) not in (int, float) or not math.isfinite(x) or x <= 0 for x in timings
    ):
        return 'invalid timing samples'
    if (type(data.get('accepted')) is not int or not 0 <= data['accepted'] <= data['files']
            or type(data.get('bytes')) is not int or data['bytes'] <= 0
            or not isinstance(data.get('acceptance_digest'), str)
            or len(data['acceptance_digest']) != 64
            or any(ch not in '0123456789abcdef' for ch in data['acceptance_digest'])
            or type(data.get('peak_php_bytes')) is not int or data['peak_php_bytes'] <= 0
            or (data.get('peak_rss_bytes') is not None
                and (type(data['peak_rss_bytes']) is not int or data['peak_rss_bytes'] <= 0))):
        return 'invalid acceptance or memory metrics'
    if engine == 'nikic' and data.get('nikic_reference') != REFERENCES[engine]:
        return 'nikic reference differs from the lock'
    if engine in ('microsoft', 'phpactor'):
        tolerant = data.get('tolerant')
        if not isinstance(tolerant, dict) or tolerant.get('reference') != REFERENCES[engine]:
            return f'{engine} reference differs from the lock'
    return None


def decode_timeout(value):
    return value.decode(errors='replace') if isinstance(value, bytes) else (value or '')


def capture(command, env):
    started = datetime.now(timezone.utc).isoformat(timespec='seconds')
    start = time.monotonic()
    try:
        result = subprocess.run(command, env=env, capture_output=True, text=True, timeout=180)
        return {'exit': result.returncode, 'stdout': result.stdout, 'stderr': result.stderr,
                'started_utc': started, 'finished_utc': datetime.now(timezone.utc).isoformat(timespec='seconds'),
                'process_ms': (time.monotonic() - start) * 1000}
    except subprocess.TimeoutExpired as error:
        return {'exit': None, 'stdout': decode_timeout(error.stdout),
                'stderr': decode_timeout(error.stderr),
                'started_utc': started, 'finished_utc': datetime.now(timezone.utc).isoformat(timespec='seconds'),
                'timeout_seconds': 180}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--runtime', action='append', required=True, help='PHP executable, in desired order')
    parser.add_argument('--work', type=Path, default=Path('build/audit'))
    parser.add_argument('--revision', default=REVISION, help='Exact production commit; defaults to original audit')
    parser.add_argument('--pin', type=int)
    parser.add_argument('--rounds', type=int, default=10)
    parser.add_argument('--samples', type=int, default=20)
    parser.add_argument('--corpus', action='append', choices=CORPORA)
    parser.add_argument('--mode', action='append', choices=MODES)
    args = parser.parse_args()
    if args.rounds < 1 or not 5 <= args.samples <= 100:
        parser.error('rounds must be positive and samples must be between 5 and 100')
    if args.pin is not None and hasattr(os, 'sched_getaffinity') and args.pin not in os.sched_getaffinity(0):
        parser.error('CPU is outside the available affinity mask')
    os.chdir(ROOT)
    checkout = subprocess.check_output(['git', 'rev-parse', 'HEAD'], text=True).strip()
    revision = subprocess.check_output(['git', 'rev-parse', 'HEAD^{tree}'], text=True).strip()
    production = subprocess.check_output(['git', 'rev-parse', args.revision + '^{commit}'], text=True).strip()
    baseline = subprocess.check_output(['git', 'rev-parse', production + '^{tree}'], text=True).strip()
    if subprocess.run(
        ['git', 'diff', '--quiet', production, '--', '.', ':(exclude)docs/benchmarks/competitive-audit']
    ).returncode:
        parser.error('checkout must match the production baseline outside audit deliverables')
    evidence = args.work.resolve()
    raw = evidence / 'raw' / 'matrix'
    raw.mkdir(parents=True, exist_ok=True)
    prefix = ['taskset', '-c', str(args.pin)] if args.pin is not None else []
    locked = json.loads(Path('tools/quality/performance-baseline.json').read_text())['corpora']
    expected_digests, manifests = {}, {}
    for name, directory in CORPORA.items():
        root = Path(directory)
        files = sorted((p for p in root.rglob('*.php') if p.stat().st_size < 61440
                       and not {'test', 'tests', 'fixture', 'fixtures', 'kariricode'}
                       .intersection(part.lower() for part in p.parts[:-1])), key=str)
        entries = [[str(p.relative_to(root)), hashlib.sha256(p.read_bytes()).hexdigest()] for p in files]
        def digest(manifest):
            encoded = json.dumps(manifest, separators=(',', ':')).replace('/', r'\/')
            return hashlib.sha256(encoded.encode()).hexdigest()
        if digest(entries) != locked[name]['corpus_digest'] or len(files) != locked[name]['files']:
            parser.error(f'{name}: does not match the ADR-021 corpus lock')
        manifests[name] = entries
        expected_digests[name] = digest([[str(root / p), sha] for p, sha in entries])
    try:
        identities = [runtime_identity(str(Path(p).resolve())) for p in args.runtime]
        if len({x['version'] for x in identities}) != len(identities):
            raise ValueError('duplicate PHP versions would collide in checkpoint filenames')
        dependency_roots = {'parser': Path('vendor'),
                            'microsoft': evidence / 'microsoft' / 'vendor',
                            'phpactor': evidence / 'phpactor' / 'vendor'}
        dependencies = {name: fingerprint_tree(path) for name, path in dependency_roots.items()}
        locks = {'parser': sha256_file('composer.lock'),
                 **{name: sha256_file(evidence / name / 'composer.lock') for name in ('microsoft', 'phpactor')}}
        protocol = {
            'schema': 2, 'production_revision': production, 'production_tree': baseline,
            'checkout_commit': checkout, 'checkout_tree': revision,
            'collector_sha256': sha256_file(__file__),
            'runtimes': identities, 'dependency_sha256': dependencies, 'lock_sha256': locks,
            'environment': {'host': platform.node(), 'kernel': platform.release(),
                            'machine': platform.machine(),
                            'cpu_model': [line for line in Path('/proc/cpuinfo').read_text().splitlines()
                                          if line.startswith(('model name', 'Hardware'))][:1] if Path('/proc/cpuinfo').is_file() else [],
                            'affinity': sorted(os.sched_getaffinity(0)) if hasattr(os, 'sched_getaffinity') else None,
                            'runtime_env': {key: os.environ.get(key) for key in ('PHPRC', 'PHP_INI_SCAN_DIR', 'LD_LIBRARY_PATH', 'LD_PRELOAD')}},
            'pin': args.pin, 'rounds': args.rounds, 'samples': args.samples,
            'corpora': list(args.corpus or CORPORA), 'corpus_digests': expected_digests,
            'modes': list(args.mode or MODES), 'competitor_references': REFERENCES,
            'runtime_flags': MODES,
        }
        ensure_protocol(evidence / 'matrix-protocol.json', raw, protocol)
    except (ValueError, OSError, subprocess.CalledProcessError) as error:
        parser.error(str(error))
    for name, entries in manifests.items():
        write_json(evidence / f'{name}-sha256.json', entries)
    runtimes = []
    for item in identities:
        runtime, build = item['command'], item['version']
        runtimes.append((build, runtime))
        info = subprocess.check_output([runtime, '-i'], text=True)
        lines = info.split('Configuration')[0].splitlines()
        keys = ('Configure Command', 'PHP API', 'Zend Extension Build', 'Compiler', 'Loaded Configuration')
        (raw / f'{build}-runtime.txt').write_text('\n'.join(lines + [
            line for line in info.splitlines() if line.startswith(keys)
        ]) + '\n\n' + subprocess.check_output([runtime, '-m'], text=True))
    for round_number in range(args.rounds):
        for build, runtime in runtimes:
            lanes = [(mode, name, CORPORA[name]) for mode in (args.mode or MODES)
                     for name in (args.corpus or CORPORA)]
            shift = round_number % len(lanes)
            for mode, name, path in lanes[shift:] + lanes[:shift]:
                lane_index = list(MODES).index(mode) * len(CORPORA) + list(CORPORA).index(name)
                order = (round_number + lane_index) % len(ENGINES)
                flags = [arg for flag in MODES[mode] for arg in ('-d', flag)]
                for engine in ENGINES[order:] + ENGINES[:order]:
                    target = raw / f'{build}_{mode}_{name}_{round_number + 1:02}_{engine}.json'
                    env = dict(os.environ)
                    driver = engine
                    if engine in ('microsoft', 'phpactor'):
                        driver = 'tolerant'
                        env['TOLERANT_AUTOLOAD'] = str(evidence / engine / 'vendor/autoload.php')
                    command = [*prefix, runtime, '-d', 'memory_limit=1G', '-d', 'display_errors=stderr', *flags,
                               'tools/quality/parser-benchmark.php', driver, path, str(args.samples)]
                    identity = dict(engine=engine, build=build, mode=mode, corpus=name,
                                    round=round_number + 1, command=command,
                                    production_revision=production)
                    expected = locked[name]
                    if target.exists():
                        try:
                            previous = json.loads(target.read_text())
                            problem = invalid_reason(previous, identity, expected, expected_digests[name], args.samples, checkout)
                        except (ValueError, OSError, TypeError, AttributeError) as error:
                            problem = f'unreadable checkpoint: {error}'
                        if problem:
                            parser.error(f'{target}: {problem}; preserve and move the attempt aside before retry')
                        continue
                    record = capture(command, env)
                    record.update(identity)
                    if record['exit'] == 0:
                        try:
                            data = json.loads(record['stdout'])
                        except json.JSONDecodeError:
                            record['invalid'] = 'benchmark did not emit valid JSON'
                            write_json(target, record)
                            parser.error(f'{target}: invalid JSON; preserve the attempt before retry')
                        del record['stdout']
                        record['data'] = data
                        problem = invalid_reason(record, identity, expected, expected_digests[name], args.samples, checkout)
                        if problem:
                            record['invalid'] = problem
                    write_json(target, record)
                    if record['exit'] != 0 or record.get('invalid'):
                        parser.error(f'{target}: failed attempt preserved; inspect before retry')
            print(f'{build} round {round_number + 1} complete', flush=True)


if __name__ == '__main__':
    main()
