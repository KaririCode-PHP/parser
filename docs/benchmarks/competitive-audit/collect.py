"""Collect independent, resumable samples using the ADR-021 PHP benchmark."""
import argparse
from datetime import datetime, timezone
import hashlib
import json
import os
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


def capture(command, env):
    started = datetime.now(timezone.utc).isoformat(timespec='seconds')
    start = time.monotonic()
    try:
        result = subprocess.run(command, env=env, capture_output=True, text=True, timeout=180)
        return {'exit': result.returncode, 'stdout': result.stdout, 'stderr': result.stderr,
                'started_utc': started, 'finished_utc': datetime.now(timezone.utc).isoformat(timespec='seconds'),
                'process_ms': (time.monotonic() - start) * 1000}
    except subprocess.TimeoutExpired as error:
        return {'exit': None, 'stdout': (error.stdout or b'').decode(errors='replace'),
                'stderr': (error.stderr or b'').decode(errors='replace'),
                'started_utc': started, 'finished_utc': datetime.now(timezone.utc).isoformat(timespec='seconds'),
                'timeout_seconds': 180}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--runtime', action='append', required=True, help='PHP executable, in desired order')
    parser.add_argument('--work', type=Path, default=Path('build/audit'))
    parser.add_argument('--pin', type=int)
    parser.add_argument('--rounds', type=int, default=10)
    parser.add_argument('--samples', type=int, default=20)
    parser.add_argument('--corpus', action='append', choices=CORPORA)
    parser.add_argument('--mode', action='append', choices=MODES)
    args = parser.parse_args()
    os.chdir(ROOT)
    revision = subprocess.check_output(['git', 'rev-parse', 'HEAD^{tree}'], text=True).strip()
    baseline = subprocess.check_output(['git', 'rev-parse', REVISION + '^{tree}'], text=True).strip()
    if revision != baseline and subprocess.run(
        ['git', 'diff', '--quiet', REVISION, '--', '.', ':(exclude)docs/benchmarks/competitive-audit']
    ).returncode:
        parser.error('checkout must match the production baseline outside audit deliverables')
    evidence = args.work.resolve()
    raw = evidence / 'raw' / 'matrix'
    raw.mkdir(parents=True, exist_ok=True)
    prefix = ['taskset', '-c', str(args.pin)] if args.pin is not None else []
    locked = json.loads(Path('tools/quality/performance-baseline.json').read_text())['corpora']
    expected_digests = {}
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
        write_json(evidence / f'{name}-sha256.json', entries)
        expected_digests[name] = digest([[str(root / p), sha] for p, sha in entries])
    runtimes = []
    for item in args.runtime:
        runtime = str(Path(item).resolve())
        build = subprocess.check_output([runtime, '-r', 'echo PHP_VERSION;'], text=True)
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
                    if target.exists():
                        continue
                    env = dict(os.environ)
                    driver = engine
                    if engine in ('microsoft', 'phpactor'):
                        driver = 'tolerant'
                        env['TOLERANT_AUTOLOAD'] = str(evidence / engine / 'vendor/autoload.php')
                    command = [*prefix, runtime, '-d', 'memory_limit=1G', '-d', 'display_errors=stderr', *flags,
                               'tools/quality/parser-benchmark.php', driver, path, str(args.samples)]
                    record = capture(command, env)
                    record.update(engine=engine, build=build, mode=mode, corpus=name,
                                  round=round_number + 1, command=command)
                    if record['exit'] == 0:
                        try:
                            data = json.loads(record['stdout'])
                        except json.JSONDecodeError:
                            record['invalid'] = 'benchmark did not emit valid JSON'
                            write_json(target, record)
                            continue
                        del record['stdout']
                        record['data'] = data
                        expected = locked[name]
                        if (data['files'] != expected['files'] or data['jit_active'] != (mode == 'tracing')
                                or data['corpus_digest'] != expected_digests[name]):
                            record['invalid'] = 'corpus digest, file count or JIT state differs from the protocol'
                        if engine == 'nikic' and data['nikic_reference'] != REFERENCES[engine]:
                            record['invalid'] = 'nikic reference differs from the lock'
                        if engine in ('microsoft', 'phpactor') and data['tolerant']['reference'] != REFERENCES[engine]:
                            record['invalid'] = f'{engine} reference differs from the lock'
                    write_json(target, record)
            print(f'{build} round {round_number + 1} complete', flush=True)


if __name__ == '__main__':
    main()
