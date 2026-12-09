"""Render the evidence-backed technical report, dashboard, and publication figures."""
import argparse
from collections import Counter, defaultdict
import html
import json
import math
from pathlib import Path
import re
import statistics as stat

from summarize import lane_summary
from collect import ENGINES, CORPORA

MIB = 1024 ** 2
PALETTE = ['#11666f', '#ad4b2f', '#4651a2', '#706010']


def load(path):
    return json.loads(path.read_text())


def records(path):
    for item in sorted(path.glob('*.json')):
        if not item.stat().st_size:
            continue
        if item.with_suffix('.json.exit').exists() and item.with_suffix('.json.exit').read_text().strip() != '0':
            continue
        yield item, load(item)


def table(headers, rows):
    return ['| ' + ' | '.join(headers) + ' |', '| ' + ' | '.join(['---'] * len(headers)) + ' |',
            *('| ' + ' | '.join(map(str, row)) + ' |' for row in rows), '']


def section(lines, heading, detail=()):
    lines.extend([f'## {heading}', '', *detail, ''])


def stage_median(runs, stage, key='ms'):
    return stat.median(run['stages'][stage][key] for run in runs)


def report(raw, matrix, output):
    lines = ['# Competitive engineering results', '']
    acceptance = defaultdict(dict)
    for p, r in records(raw / 'acceptance'):
        corpus, name = p.stem.split('-', 1)
        acceptance[corpus][name] = (sum(x['accepted'] for x in r['files'].values()), len(r['files']))
    section(lines, 'Acceptance and capabilities', [
        'KaririCode is measured in syntax-only configuration and targets PHP 8.6 in the timing matrix. '
        'nikic is configured for its newest supported grammar. The Microsoft and Phpactor forks expose '
        'a tolerant syntax tree plus a separate diagnostics traversal. Their diagnostic scan runs in '
        'the warm-ups only, while KaririCode produces diagnostics inline and nikic throws on syntax errors.',
        '',
        *table(['Corpus', 'KaririCode 8.4', 'KaririCode 8.5', 'KaririCode 8.6', 'nikic newest', 'Microsoft', 'Phpactor'], [
            [corpus, *('/'.join(map(str, versions[name])) if name in versions else '—'
                       for name in ('kariricode-8.4', 'kariricode-8.5', 'kariricode-8.6', 'nikic', 'microsoft', 'phpactor'))]
            for corpus, versions in sorted(acceptance.items())
        ]),
        'The acceptance evidence contains paths, hashes, diagnostic records and AST availability. '
        'An equal acceptance vector establishes equal file acceptance under these policies. '
        'AST structure, diagnostics and feature coverage remain engine-specific.',
        'For the forks, the fixed snapshots and their observed outcomes establish the tested coverage. '
        'The audit has no independently certified maximum grammar version for either fork.',
    ])
    zend_rows = []
    for p, results in records(raw / 'zend'):
        build, corpus = p.stem.split('-', 1)
        ours = raw / 'acceptance' / f'{corpus}-kariricode-{".".join(build.split(".")[:2])}.json'
        if not ours.exists():
            continue
        own = load(ours)['files']
        assert own.keys() == results.keys()
        assert all(own[name]['sha256'] == row['sha256'] for name, row in results.items())
        accepted_by_zend = sum(row['accepted'] is True for row in results.values())
        only_parser = sum(own[name]['accepted'] and row['accepted'] is False for name, row in results.items())
        only_zend = sum(not own[name]['accepted'] and row['accepted'] is True for name, row in results.items())
        unknown = sum(row['accepted'] is None for row in results.values())
        zend_rows.append([build, corpus, accepted_by_zend, len(results), only_parser, only_zend, unknown])
    if zend_rows:
        section(lines, 'Zend compile acceptance', [
            "Zend CLI lint compiles files in isolation. Parser-only and Zend-only columns compare "
            "target-matched KaririCode syntax mode with compile acceptance, so they can include semantic differences.",
            '',
            *table(['Zend', 'Corpus', 'Accepted', 'Files', 'Parser only', 'Zend only', 'Timeouts'], zend_rows),
        ])
    common = defaultdict(list)
    for _, r in records(raw / 'common'):
        if isinstance(r, dict) and r.get('exit') == 0 and not r.get('invalid'):
            common[(r['corpus'], r['mode'])].append(r)
    common_rows = []
    for (corpus, mode), group in sorted(common.items()):
        info = lane_summary(group)
        if info['engines']:
            common_rows.append([corpus, mode, info['rounds'], info['engines']['kariricode']['accepted'],
                                *(f"{info['engines'][e]['p50_ms']:.2f}" for e in ENGINES)])
    if common_rows:
        section(lines, 'Common acceptance subset (PHP 8.4.28)', [
            'Warm P50 in milliseconds. Each file was selected by a separate diagnostic pass and checked '
            'against its original SHA-256. These smaller corpora have their own manifests.',
            '',
            *table(['Corpus', 'Mode', 'Rounds', 'Files', 'KaririCode', 'nikic', 'Microsoft', 'Phpactor'], common_rows),
        ])
    lanes = [lane for lane in matrix['lanes'] if lane['rounds']]
    supplementary = []
    for path, row in records(raw / 'extra-corpora'):
        label, engine = path.stem.split('-', 1)
        supplementary.append([label, engine, row['files'], row['accepted'], f"{row['p50_ms']:.2f}",
                              f"{row['peak_rss_bytes']/MIB:.2f}", row['jit_active']])
    if supplementary:
        section(lines, 'Additional packages and function JIT', [
            'PHP 8.4.28, one process per cell and five measured passes. PHPUnit and Psalm use OPcache '
            'and the Devkit dependency snapshots. Function JIT uses the frozen nikic corpus. '
            'Comparisons with different acceptance are non-equivalent.',
            '',
            *table(['Workload', 'Engine', 'Files', 'Accepted', 'P50 ms', 'Peak RSS MiB', 'JIT active'], supplementary),
        ])
    section(lines, 'Competitive scorecard', [
        'The following are descriptive median leads between KaririCode and nikic on paired, '
        'acceptance-equivalent full-corpus lanes. See the latency table for Microsoft and Phpactor. '
        'A descriptive median lead remains unresolved as an inferential win until the paired interval '
        'clears the practical margin.',
        '',
        *table(['Category', 'Comparable scope', 'Observed lead or evidence'], [
            [label, 'Matching acceptance across all frozen KaririCode–nikic pairs',
             f"{sum(pair['ratio'] < 1 for pair in pairs)} KaririCode / "
             f"{sum(pair['ratio'] > 1 for pair in pairs)} nikic / {sum(pair['ratio'] == 1 for pair in pairs)} exact ties"]
            for key, label in [('plain', 'Plain parsing'), ('opcache', 'OPcache parsing'), ('tracing', 'Tracing JIT')]
            for pairs in [[lane['kariricode_pairs']['nikic'] for lane in lanes if lane['mode'] == key
                           and lane['kariricode_pairs']['nikic']['equivalent_acceptance']]]
        ] + [
            ['P95 / P99', 'Per-lane distributions', 'See latency table. P99 exploratory'],
            ['Throughput', 'Identical bytes and acceptance', 'Follows median latency at fixed bytes'],
            ['Peak RSS', 'Per-lane process high-water', 'CSV and dashboard'],
            ['Retained AST', 'KaririCode / nikic lifecycle', 'Separate AST forms and node counts'],
            ['Large files', 'Exact-byte generated fixtures', 'No universal leader'],
            ['Error recovery', 'Seeded mutants with recovery enabled', 'Engine policies differ'],
            ['Positions / serialization', 'KaririCode / nikic lifecycle', 'Different position models and payload semantics'],
            ['Grammar conformance', 'Acceptance and independent checks', 'No composite score'],
        ]),
    ])
    jit = []
    for lane in lanes:
        if lane['mode'] != 'tracing':
            continue
        no_jit = next((other for other in lanes if other['php'] == lane['php']
                       and other['corpus'] == lane['corpus'] and other['mode'] == 'opcache'), None)
        if not no_jit:
            continue
        k, n = lane['engines']['kariricode'], lane['engines']['nikic']
        jit.append([lane['php'], lane['corpus'], f"{k['p50_ms']:.2f}", f"{n['p50_ms']:.2f}",
                    f"{no_jit['engines']['kariricode']['p50_ms'] / k['p50_ms']:.2f}×",
                    f"{no_jit['engines']['nikic']['p50_ms'] / n['p50_ms']:.2f}×",
                    lane['kariricode_pairs']['nikic']['decision']])
    section(lines, 'Tracing JIT and instruction counts', [
        'Speedup is OPcache P50 divided by tracing P50. Ratios across modes are descriptive.',
        '',
        *table(['PHP', 'Corpus', 'KaririCode P50 ms', 'nikic P50 ms', 'KaririCode speedup', 'nikic speedup', 'Paired decision'], jit),
        'Instruction counts use OPcache with JIT disabled. The simulated steady instruction count '
        'cannot explain tracing latency by itself. SPEC-004 §§5.15–5.17 contains earlier matched native '
        'helper attribution for type checks, cursor span creation, immutable cloning and Pratt dispatch. '
        'Those profiles describe their recorded revisions. Their costs cannot be added to the current wall-clock measurements.',
    ])
    if (raw / 'instructions.json').exists():
        instruction = load(raw / 'instructions.json')
        verdict = load(raw / 'instruction-verdict.log')
        lines += [f"ADR-021 gate result on the local Debian build was **{verdict['status']}**.",
                  '', *table(['Corpus', 'KaririCode instructions', 'nikic instructions', 'Ratio', 'Locked limit'], [
            [name, f"{row['steady']['kariricode']:,}", f"{row['steady']['nikic']:,}",
             f"{verdict['lanes'][name]['ratio']:.6f}", f"{verdict['lanes'][name]['limit']:.6f}"]
            for name, row in instruction['corpora'].items()
        ])]
    trace_rows = []
    roots = []
    for path in sorted((raw / 'jit').glob('*.log')):
        text = path.read_text(errors='replace')
        trace_rows.append([path.stem, text.count('too many side exits'), text.count(' blacklisted'), path.stat().st_size])
        starts = {}
        aborts = Counter()
        for line in text.splitlines():
            start = re.match(r'^---- TRACE (\d+) start \(.*?\) (.+?) /.*?/(src|vendor)/(.*:\d+)$', line)
            if start:
                trace, method, prefix, location = start.groups()
                starts[trace] = (method, prefix + '/' + location)
            elif match := re.match(r'^---- TRACE (\d+) abort \(too many side exits\)$', line):
                aborts[starts.get(match[1], ('Unmapped', '—'))] += 1
        roots.extend([path.stem, method, location, count] for (method, location), count in aborts.most_common(8))
    if trace_rows:
        lines += ['JIT diagnostic counts describe emitted compilation messages. '
                  'They are neither native hardware counters nor dynamic side-exit totals.', '',
                  *table(['Engine', 'Side-exit exhaustion messages', 'Blacklisted messages', 'Log bytes'], trace_rows),
                  *table(['Engine', 'Trace start method', 'Location', 'Abort messages'], roots)]
    cachegrind_rows = []
    for mode in ('opcache', 'tracing'):
        for engine in ('kariricode', 'nikic'):
            profile = []
            for passes in (1, 2):
                log = raw / 'cachegrind' / f'{mode}-{engine}-{passes}.log'
                status = log.with_suffix('.exit')
                if not status.exists() or status.read_text().strip() != '0':
                    break
                fields = dict(re.findall(r'^==\d+== ([\w ]+):\s+([\d,]+)', log.read_text(), re.M))
                profile.append({' '.join(k.split()): int(v.replace(',', '')) for k, v in fields.items()})
            if len(profile) == 2 and all(k in profile[0] and k in profile[1] for k in
                    ('I refs', 'I1 misses', 'D1 misses', 'LL misses', 'Branches', 'Mispredicts')):
                cachegrind_rows.append([mode, engine, *(f"{profile[1][k] - profile[0][k]:,}" for k in
                    ('I refs', 'I1 misses', 'D1 misses', 'LL misses', 'Branches', 'Mispredicts'))])
    if cachegrind_rows:
        lines += ['Cachegrind simulations use the two-pass minus one-pass difference on the nikic '
                  'corpus. The tracing difference can include changes in compiled-code coverage. '
                  'These are simulations under Valgrind, with no physical cycles or IPC measurements.', '',
                  *table(['Mode', 'Engine', 'Instructions', 'L1i misses', 'L1d misses', 'LL misses', 'Branches', 'Branch misses'],
                         cachegrind_rows)]
    history = defaultdict(list)
    for p, row in records(raw / 'history'):
        mode, label, _ = p.stem.split('-')
        history[(mode, label)].append(row)
    history_rows = []
    for mode in ('opcache', 'tracing'):
        for label in ('351cb69', '42193b8', 'a0c4bd3', 'current'):
            runs = history[(mode, label)]
            if runs:
                assert len({x['revision'] for x in runs}) == 1
                assert len({x['corpus_digest'] for x in runs}) == 1
                history_rows.append([mode, runs[0]['revision'][:7], len(runs),
                                     f"{stat.median(x['p50_ms'] for x in runs):.2f}",
                                     f"{stat.median(x['p95_ms'] for x in runs):.2f}",
                                     f"{stat.median(x['peak_php_bytes'] for x in runs)/MIB:.2f}"])
    section(lines, 'Historical integrated comparison', [
        'PHP 8.4.28, nikic frozen corpus, isolated checkouts and three rotated process rounds '
        'where completed. Each cell uses the median of process quantiles.',
        '',
        *table(['Mode', 'Revision', 'Processes', 'P50 ms', 'P95 ms', 'Peak allocated heap MiB'], history_rows),
        '`351cb69` precedes PR #191; `42193b8` includes it; `a0c4bd3` adds PR #192; '
        '`0e1428b` is post-PR #193 and the production reference. Measured change across a merge '
        'combines its changes. These processes do not isolate a private method or an individual commit.',
    ])
    life = defaultdict(list)
    for p, row in records(raw / 'lifecycle'):
        life[(row['engine'], row['access'])].append(row)
    life_rows = []
    for (engine, endpoint), runs in sorted(life.items()):
        life_rows.append([engine, endpoint, len(runs), runs[0]['nodes'],
                          *(f"{stage_median(runs, stage):.2f}" for stage in (
                              'parse', 'traverse', 'access_' + endpoint, 'serialize', 'deserialize', 'pretty', 'release', 'gc')),
                          f"{runs[0]['serialized_bytes']/MIB:.2f}"])
    section(lines, 'AST lifecycle and memory', [
        'The retained-forest experiment intentionally keeps all 268 ASTs live. Endpoint modes '
        'start in separate processes, so reading the start does not prime the end-only experiment. '
        'Parse is the first corpus pass, with input loading outside the timer. GC is explicit after release. '
        'nikic exposes offsets and lines through attributes. KaririCode materializes Position objects '
        'and reads both line and column. Node classes, counts and serialization formats differ.',
        '',
        *table(['Engine', 'Access', 'Runs', 'Nodes', 'Parse ms', 'Traverse ms', 'Access ms', 'Serialize ms',
                'Deserialize ms', 'Pretty ms', 'Release ms', 'GC ms', 'Wire MiB'], life_rows),
        *table(['Engine', 'Access', 'Live after parse', 'Live after access', 'Serialization peak live',
                'Deserialization peak live', 'Live after release + GC'], [
            [engine, access, *(f"{stage_median(runs, stage, key)/MIB:.2f} MiB" for stage, key in (
              ('parse', 'live'), ('access_' + access, 'live'), ('serialize', 'peak_live'),
              ('deserialize', 'peak_live'), ('gc', 'live')))]
            for (engine, access), runs in sorted(life.items())
        ]),
        'Live heap includes the process baseline and referenced data. The parse row still holds the '
        'input strings. Stage-local PHP highs are reset before timing. RSS is a process high-water '
        'mark and cannot be reset between stages. Retained heap after release includes runtime metadata.',
    ])
    retention = []
    for p, row in records(raw / 'large-retention'):
        parsed = row['stages']['parse']
        retention.append([p.stem, row['bytes'], row['nodes'], f"{parsed['ms']:.1f}", f"{parsed['live']/MIB:.2f}",
                          f"{parsed['peak_allocated']/MIB:.2f}", f"{parsed['rss_peak']/MIB:.2f}",
                          f"{row['stages']['gc']['live']/MIB:.2f}"])
    if retention:
        lines += ['Large-source retention, one first parse per checkout on the same exact 4 MiB input.', '',
                  *table(['Revision or engine', 'Bytes', 'Nodes', 'Parse ms', 'Live MiB', 'Peak allocated MiB', 'RSS MiB',
                          'Live after GC MiB'], retention)]
    section(lines, 'Scaling, robustness and semantic processing', [
        'See the evidence bundle for the exact-byte fixtures, per-file hashes and parse failures. '
        'Generated sources are diagnostic scenarios. They are separate from production corpora.',
    ])
    scaling = defaultdict(list)
    for p, r in records(raw / 'scaling'):
        engine, shape, label = p.stem.split('-')
        scaling[(engine, shape)].append((int(label), r))
    scale_rows = []
    for (engine, shape), items in sorted(scaling.items()):
        items.sort(key=lambda x: x[0])
        for label, r in items:
            scale_rows.append([engine, shape, f'{label:,}', f"{r['p50_ms']:.2f}",
                               f"{r['peak_php_bytes']/MIB:.1f}", r['accepted']])
    if scale_rows:
        lines += table(['Engine', 'Fixture', 'Bytes or token count', 'P50 ms', 'Peak allocated MiB', 'Accepted'], scale_rows)
        lines += ['Local growth exponents are reported separately for the indexed fast-path regime '
                  '(<= 65,536 bytes) and the streaming regime (>= 262,144 bytes) on accepted inputs. '
                  'Threshold-crossing cliffs (`65,536 -> 65,537` bytes and `16,384 -> 16,385` tokens) are tracked separately.', '']
        growth = []
        for (engine, shape), items in sorted(scaling.items()):
            if shape == 'tokens':
                continue
            indexed = [(x, r) for x, r in items if 16384 <= x <= 65536 and r['accepted'] == 1]
            if len(indexed) >= 2 and indexed[-1][0] > indexed[0][0]:
                (a, left), (b, right) = indexed[0], indexed[-1]
                slope = math.log(right['p50_ms'] / left['p50_ms']) / math.log(b / a)
                growth.append([engine, shape, 'indexed', f'{a:,}–{b:,}', f'{slope:.2f}'])
            large = [(x, r) for x, r in items if x >= 262144 and r['accepted'] == 1]
            if len(large) >= 2:
                (a, left), (b, right) = large[-2:]
                slope = math.log(right['p50_ms'] / left['p50_ms']) / math.log(b / a)
                growth.append([engine, shape, 'streaming', f'{a:,}–{b:,}', f'{slope:.2f}'])
        lines += table(['Engine', 'Shape', 'Regime', 'Byte interval', 'Local exponent'], growth)
    failures = []
    has_php86_inheritance = (raw / 'quality' / 'inheritance-php86.log.exit').exists() and (raw / 'quality' / 'inheritance-php86.log.exit').read_text().strip() == '0'
    stale_inheritance_note = False
    for path in sorted(raw.glob('*/*.exit')):
        if path.read_text().strip() != '0':
            if path.parent.name == 'lifecycle-first-attempt':
                continue  # Harness error, retained separately from measured engine outcomes.
            if path.parent.name == 'quality' and path.stem == 'inheritance.log' and has_php86_inheritance:
                stale_inheritance_note = True
                continue
            diagnostic = path.with_suffix('.stderr')
            if not diagnostic.exists():
                diagnostic = path.with_suffix('.log')
            raw_error = diagnostic.read_text(errors='replace').strip() if diagnostic.exists() else ''
            error = (raw_error[:240].rstrip() + '…') if len(raw_error) > 240 else raw_error
            failures.append([path.parent.name + '/' + path.stem, path.read_text().strip(),
                             error.replace('|', '/').replace('\n', ' ') or 'See the output and stderr in the evidence package'])
    if (raw / 'lifecycle-first-attempt').exists():
        lines += ['The first lifecycle attempt had a nikic namespace-resolution error in the audit '
                  'driver. The fixed driver was rerun for both engines with rotated ordering. '
                  'The evidence retains the earlier attempt separately.', '']
    if stale_inheritance_note:
        lines += ['An earlier invocation of `tools/quality/inheritance-oracle.php` under PHP 8.4 exited 255 '
                  '(`Requires Zend PHP 8.6`); the PHP 8.6 run (`inheritance-php86.log`) passed with 469 sources and 0 differences.', '']
    if failures:
        lines += table(['Failed or limited run', 'Exit', 'Evidence'], failures)
    extras = {p.stem: r for p, r in records(raw / 'profile')}
    profiles = {name: r for name, r in extras.items() if name in ('lex','cursor','syntax','semantic','warm-cache')}
    if profiles:
        lines += table(['Mode', 'P50 ms', 'Tokens when counted', 'Files'], [
            [name, f"{data['p50_ms']:.2f}", data['tokens'], data['files']] for name, data in profiles.items()
        ])
    if 'semantic' in profiles:
        lines += table(['Semantic instrumented pass', 'P50 ms'], [
            [pass_name, f"{metrics['p50_ms']:.3f}"] for pass_name, metrics in profiles['semantic']['passes'].items()
        ])
    if 'dataflow' in extras:
        lines += [f"The isolated cyclic data-flow scenario measured {extras['dataflow']['median_ms']:.2f} ms median per ten iterations.", '']
    for scenario in ('inheritance', 'inheritance-empty', 'inheritance-wide', 'controls', 'cache', 'external', 'worker'):
        if scenario in extras:
            results = extras[scenario]['results']
            lines += table([scenario.capitalize() + ' scenario', 'Samples', 'Median ms', 'Last output'], [
                [name, len(r['samples']), f"{stat.median(x['ms'] for x in r['samples']):.6f}",
                 json.dumps(r['last_result'], separators=(',', ':'))[:190] if scenario != 'worker'
                 else f"{r['last_result'][0]['live']/MIB:.2f} → {r['last_result'][-1]['live']/MIB:.2f} MiB live"]
                for name, r in results.items() if isinstance(r, dict) and 'samples' in r
            ])
    recovery = []
    for engine in ('kariricode', 'nikic'):
        data = extras.get(f'recovery-{engine}')
        if data:
            for case, row in data['results'].items():
                if isinstance(row, dict):
                    outputs = row['last_result']
                    recovery.append([engine, case, outputs['bytes'], outputs['ast'], outputs['diagnostics'],
                                     f"{stat.median(x['ms'] for x in row['samples']):.4f}"])
    if recovery:
        lines += ['Recovery explicitly enables nikic’s Collecting handler. KaririCode uses the default '
                  'error budget. Both produce engine-specific diagnostics and partial ASTs. '
                  'Latency depends on output produced under each policy.', '',
                  *table(['Engine', 'Fixture', 'Bytes', 'AST', 'Diagnostics', 'Median ms'], recovery)]
    native_rows = []
    for path, native in records(raw / 'native'):
        if path.stem.startswith('tree-sitter'):
            native_rows.append([path.stem, f"{stat.median(native['samples_ms']):.2f}",
                                f"{native['accepted']}/{native['files']} clean trees"])
        else:
            native_rows.extend([name, f"{stat.median(r['ms'] for r in value['samples']):.2f}", value['last_result']]
                               for name, value in native['results'].items() if isinstance(value, dict))
    if native_rows:
        lines += ['Native references are separate from the pure-PHP ranking. The tokenizer returns tokens, '
                  'php-ast delegates AST construction to Zend, and Tree-sitter produces a concrete syntax '
                  'tree with error nodes. Tree-sitter receives no previous tree in this measurement.', '',
                  *table(['Native operation', 'Median ms', 'Last result or clean trees'], native_rows)]
    quality_rows = [
        [path.stem, path.read_text().strip()]
        for path in sorted((raw / 'quality').glob('*.exit'))
        if not (path.stem == 'inheritance.log' and has_php86_inheritance and path.read_text().strip() != '0')
    ]
    section(lines, 'Quality evidence', [
        *table(['Executed check', 'Exit'], quality_rows),
        'The production PR #193 selective result (17 of 17 killed) concerns its changed lines. '
        'It cannot be used as a full-library mutation score for this audit.',
    ])
    return lines, history_rows, life, scaling


def charts(matrix, history, life, scaling, output):
    import matplotlib
    matplotlib.use('Agg')
    from matplotlib.lines import Line2D
    import matplotlib.pyplot as plt

    fig, axs = plt.subplots(2, 2, figsize=(11.7, 8.3), layout='constrained')
    ratio, ecdf, trend, memory = axs.flat
    names = list(CORPORA)
    php_markers = {'8.4.28': 'o', '8.5.13': 's', '8.6.0': '^'}
    php_offsets = {'8.4.28': -0.03, '8.5.13': 0.0, '8.6.0': 0.03}
    for m, color in zip(('plain', 'opcache', 'tracing'), PALETTE):
        selected = [l for l in matrix['lanes'] if l['mode'] == m and l['rounds'] and l['kariricode_pairs']['nikic']['equivalent_acceptance']]
        for l in selected:
            x = names.index(l['corpus']) + .18 * ('plain', 'opcache', 'tracing').index(m) - .18 + php_offsets.get(l['php'], 0.0)
            row = l['kariricode_pairs']['nikic']
            ratio.scatter(x, row['ratio'], color=color, marker=php_markers.get(l['php'], 'o'), s=34, alpha=.88)
            if row['ci']:
                ratio.vlines(x, *row['ci'], color=color, linewidth=1.3)
    ratio.axhline(1, color='#555555', linestyle=':')
    ratio.set(xticks=range(len(names)), xticklabels=names, ylabel='KaririCode / nikic (paired median)',
              title='Paired median latency ratios by corpus and PHP build')
    legend_handles = [
        *[Line2D([0], [0], marker='o', color='w', markerfacecolor=c, markersize=7, label=m)
          for m, c in zip(('plain', 'opcache', 'tracing'), PALETTE)],
        *[Line2D([0], [0], marker=mk, color='w', markerfacecolor='#444444', markersize=6, label=f'PHP {ver}')
          for ver, mk in php_markers.items()],
    ]
    ratio.legend(handles=legend_handles, frameon=False, ncol=2, fontsize=8, loc='lower left')
    selected = next((l for l in matrix['lanes'] if l['rounds'] and l['php']=='8.4.28'
                     and l['mode']=='tracing' and l['corpus']=='nikic'), None)
    if selected:
        for name, color in zip(ENGINES, PALETTE):
            xs = selected['engines'][name]['samples_ms']
            ecdf.step(xs, [i / len(xs) for i in range(1,len(xs)+1)], where='post', label=name, color=color)
    ecdf.set(xlabel='Pass latency (ms)', ylabel='Cumulative fraction', title='PHP 8.4.28 tracing, nikic corpus (r02 stall visible at 0.85–0.90)')
    ecdf.legend(frameon=False)
    for i, mode in enumerate(('opcache', 'tracing')):
        rows = [row for row in history if row[0] == mode]
        if rows:
            trend.plot([row[1] for row in rows], [float(row[3]) for row in rows], 'o-', color=PALETTE[i], label=mode)
    trend.set(ylabel='P50 (ms)', title='Historical integrated latency')
    trend.legend(frameon=False)
    all_stages = ['ready', 'parse', 'access_both', 'serialize', 'deserialize', 'gc']
    for i, engine in enumerate(('kariricode', 'nikic')):
        runs = life.get((engine, 'both'))
        if runs:
            stages = [s for s in all_stages if s in runs[0]['stages']]
            memory.plot(stages, [stage_median(runs, s, 'peak_live') / MIB for s in stages],
                        'o-', color=PALETTE[i], label=engine)
    memory.tick_params(axis='x', rotation=30)
    memory.set(ylabel='Stage peak live PHP heap (MiB)', title='Retained AST lifecycle (stage peak live)')
    memory.legend(frameon=False)
    for ax in axs.flat:
        ax.grid(alpha=.16)
    fig.savefig(output / 'competitive-figures.png', dpi=180)
    fig.savefig(output / 'competitive-figures.pdf')
    plt.close(fig)

    fig, axs = plt.subplots(2, 2, figsize=(11.7, 8.3), layout='constrained')
    throughput, boxes, scale, pareto = axs.flat
    if selected:
        engines = list(selected['engines'])
        stats = [selected['engines'][name] for name in engines]
        throughput.bar(engines, [row['mib_s'] for row in stats], color=PALETTE)
        throughput.set(ylabel='MiB/s (at P50)', title='Throughput, PHP 8.4.28 tracing, nikic corpus')
        boxes.boxplot([row['samples_ms'] for row in stats], tick_labels=engines, orientation='horizontal')
        boxes.set(xlabel='Pass latency (ms)', title='Latency spread, PHP 8.4.28 tracing')
        mid_x = (min(r['p50_ms'] for r in stats) + max(r['p50_ms'] for r in stats)) / 2
        offsets = {'kariricode': (6, 6, 'left'), 'nikic': (6, -12, 'left'),
                   'microsoft': (-6, -13, 'right'), 'phpactor': (-6, 7, 'right')}
        for engine, row, color in zip(engines, stats, PALETTE):
            pareto.scatter(row['p50_ms'], row['rss_peak_mib'], color=color, s=42)
            dx, dy, ha = offsets.get(engine, (-6 if row['p50_ms'] > mid_x else 6, 6, 'right' if row['p50_ms'] > mid_x else 'left'))
            pareto.annotate(f"{engine} ({row['accepted']}/{row['files']})",
                            (row['p50_ms'], row['rss_peak_mib']), xytext=(dx, dy),
                            textcoords='offset points', ha=ha, fontsize=8.5)
        pareto.margins(.22, .25)
        pareto.set(xlabel='P50 (ms)', ylabel='Peak RSS (MiB)', title='Latency, RSS and accepted files')
    for engine, color in zip(('kariricode', 'nikic'), PALETTE):
        for shape, style in [('echo', '-'), ('interpolation', '--')]:
            points = sorted((x, row['p50_ms']) for x, row in scaling[(engine, shape)] if row['accepted'])
            if points:
                scale.loglog(*zip(*points), marker='o', linestyle=style, color=color, label=engine + ' ' + shape)
    scale.axvline(65536, color='#888888', linestyle=':', linewidth=1)
    scale.text(65536 * 1.12, 0.35, '64 KiB cliff', color='#555555', fontsize=8)
    scale.set(xlabel='Source bytes', ylabel='P50 (ms)', title='Exact-byte scalability')
    scale.legend(frameon=False, fontsize=8.5)
    for ax in axs.flat:
        ax.grid(alpha=.16)
    fig.savefig(output / 'scaling-figures.png', dpi=180)
    fig.savefig(output / 'scaling-figures.pdf')
    plt.close(fig)


def technical_pdf(lines, output):
    from reportlab.lib import colors
    from reportlab.lib.enums import TA_LEFT
    from reportlab.lib.styles import getSampleStyleSheet
    from reportlab.lib.units import mm
    from reportlab.platypus import SimpleDocTemplate, Paragraph, Spacer, Table, TableStyle, Image
    from reportlab.lib.pagesizes import landscape, A4

    styles = getSampleStyleSheet()
    styles['Title'].keepWithNext = True
    styles['Heading2'].keepWithNext = True
    styles['BodyText'].fontSize = 8.8
    styles['BodyText'].leading = 11.8
    cell = styles['BodyText'].clone('table cell', fontSize=6.9, leading=8.4, alignment=TA_LEFT)
    doc = SimpleDocTemplate(str(output / 'technical-report.pdf'), pagesize=landscape(A4),
                            leftMargin=14*mm, rightMargin=14*mm, topMargin=13*mm, bottomMargin=14*mm,
                            title='KaririCode competitive performance audit')
    items = []
    raw_rows = []
    for line in lines + ['']:
        if line.startswith('|'):
            if not re.fullmatch(r'[| :\-]+', line):
                raw_rows.append([x.strip() for x in line.strip('|').split('|')])
            continue
        if raw_rows:
            ncols = len(raw_rows[0])
            weights = [max(min(max(len(r[c]) for r in raw_rows if c < len(r)), 56), 6) for c in range(ncols)]
            total_w = sum(weights)
            col_widths = [doc.width * (w / total_w) for w in weights]
            rows = [[Paragraph(html.escape(val), cell) for val in r] for r in raw_rows]
            t = Table(rows, colWidths=col_widths, repeatRows=1)
            t.setStyle(TableStyle([('BACKGROUND',(0,0),(-1,0),colors.HexColor('#e3edf0')),
                                   ('ROWBACKGROUNDS',(0,1),(-1,-1),[colors.white,colors.HexColor('#f3f6f8')]),
                                   ('VALIGN',(0,0),(-1,-1),'TOP'),
                                   ('LEFTPADDING',(0,0),(-1,-1),4),
                                   ('RIGHTPADDING',(0,0),(-1,-1),4)]))
            items.extend([t,Spacer(1,5)])
            raw_rows = []
        if line.startswith('# '):
            items.append(Paragraph(html.escape(line[2:]), styles['Title']))
        elif line.startswith('## '):
            items.append(Paragraph(html.escape(line[3:]), styles['Heading2']))
        elif line.startswith('- '):
            items.append(Paragraph('• ' + html.escape(line[2:].replace('**','').replace('`','')), styles['BodyText']))
        elif line:
            items.append(Paragraph(html.escape(line.replace('**','').replace('`','')), styles['BodyText']))
    image = Image(str(output / 'competitive-figures.png'), width=190*mm, height=135*mm)
    items.extend([Spacer(1,6), image, Image(str(output / 'scaling-figures.png'), width=190*mm, height=135*mm)])
    doc.build(items)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('raw', type=Path)
    parser.add_argument('output', type=Path)
    args = parser.parse_args()
    data = load(args.output/'results.json')
    lines, history, life, scaling = report(args.raw, data, args.output)
    (args.output/'ENGINEERING-REPORT.md').write_text('\n'.join(lines).rstrip() + '\n')
    template = (Path(__file__).parent/'dashboard-template.html').read_text()
    payload = json.dumps(data, separators=(',', ':')).replace('<', '\\u003c')
    (args.output/'dashboard.html').write_text(template.replace('__AUDIT_DATA__',payload))
    charts(data, history, life, scaling, args.output)
    pdf_lines = []
    for extra_name in ('EXECUTIVE-SUMMARY.md',):
        extra_path = args.output / extra_name
        if not extra_path.exists():
            extra_path = Path(__file__).parent / extra_name
        if extra_path.exists():
            pdf_lines += extra_path.read_text().splitlines() + ['']
    pdf_lines += lines + [''] + (args.output/'LATENCY-REPORT.md').read_text().splitlines()
    for extra_name in ('EVIDENCE.md',):
        extra_path = args.output / extra_name
        if not extra_path.exists():
            extra_path = Path(__file__).parent / extra_name
        if extra_path.exists():
            pdf_lines += [''] + extra_path.read_text().splitlines()
    technical_pdf(pdf_lines, args.output)


if __name__ == '__main__':
    main()
