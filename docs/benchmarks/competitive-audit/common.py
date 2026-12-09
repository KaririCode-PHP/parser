"""Re-run the four parsers on each frozen corpus's commonly accepted files."""
import argparse
import hashlib
import json
import os
from pathlib import Path

from collect import CORPORA, ENGINES, MODES, ROOT, capture, write_json


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('php')
    parser.add_argument('--work', type=Path, default=Path('build/audit'))
    parser.add_argument('--pin', type=int)
    parser.add_argument('--rounds', type=int, default=3)
    parser.add_argument('--samples', type=int, default=10)
    options = parser.parse_args()
    os.chdir(ROOT)
    output = options.work / 'raw' / 'common'
    output.mkdir(parents=True, exist_ok=True)
    prefix = ['taskset', '-c', str(options.pin)] if options.pin is not None else []
    for corpus, source in CORPORA.items():
        manifests = []
        for engine in ENGINES:
            name = f'{corpus}-{engine}' + ('-8.6' if engine == 'kariricode' else '')
            rows = json.loads((options.work / 'raw' / 'acceptance' / f'{name}.json').read_text())
            manifests.append(rows['files'])
        if any(m.keys() != manifests[0].keys() for m in manifests):
            raise SystemExit(f'{corpus} acceptance inputs differ')
        common_root = options.work / 'common' / corpus
        expected = []
        for file, row in manifests[0].items():
            if all(manifest[file]['accepted'] and manifest[file]['sha256'] == row['sha256']
                   for manifest in manifests):
                data = (Path(source) / file).read_bytes()
                if hashlib.sha256(data).hexdigest() != row['sha256']:
                    raise SystemExit(f'{file} changed after acceptance check')
                target = common_root / file
                target.parent.mkdir(parents=True, exist_ok=True)
                target.write_bytes(data)
                expected.append([file, row['sha256']])
        if set(common_root.rglob('*.php')) != {common_root / path for path, _ in expected}:
            raise SystemExit(f'{corpus} common corpus contains stale or missing files')
        write_json(output / f'{corpus}-files.json', expected)
        corpus_index = list(CORPORA).index(corpus)
        for number in range(options.rounds):
            for mode_index, (mode, flags) in enumerate(MODES.items()):
                order = (number + corpus_index * len(MODES) + mode_index) % len(ENGINES)
                for engine in ENGINES[order:] + ENGINES[:order]:
                    target = output / f'{corpus}_{mode}_{number+1:02}_{engine}.json'
                    if target.exists():
                        continue
                    env = dict(os.environ)
                    driver = engine
                    if engine in ('microsoft', 'phpactor'):
                        driver = 'tolerant'
                        env['TOLERANT_AUTOLOAD'] = str(options.work.resolve() / engine / 'vendor/autoload.php')
                    command = [*prefix, options.php, '-d', 'memory_limit=1G', '-d', 'display_errors=stderr',
                               *[part for flag in flags for part in ('-d', flag)],
                               'tools/quality/parser-benchmark.php', driver, str(common_root), str(options.samples)]
                    result = capture(command, env)
                    if result['exit'] == 0:
                        data = json.loads(result.pop('stdout'))
                        result['data'] = data
                        if data['files'] != len(expected) or data['accepted'] != len(expected):
                            result['invalid'] = 'common subset acceptance failed'
                    write_json(target, result | {'command': command, 'engine': engine, 'corpus': corpus,
                                                'mode': mode, 'round': number + 1})


if __name__ == '__main__':
    main()
