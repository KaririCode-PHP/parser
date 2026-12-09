"""Build audit datasets and the equivalent-workload scorecard from raw process records."""
import argparse
from collections import defaultdict
import csv
import json
import math
from pathlib import Path
import random
import statistics as stat

from collect import CORPORA, ENGINES, MODES, write_json

MIB = 1024 ** 2


def percentile(samples, probability):
    return sorted(samples)[max(0, math.ceil(len(samples) * probability) - 1)]


def bootstrap(values):
    if len(values) < 5:
        return None
    rng = random.Random(20261208)
    replicates = [stat.median(rng.choices(values, k=len(values))) for _ in range(10000)]
    return [percentile(replicates, .025), percentile(replicates, .975)]


def summarize_processes(records):
    samples = [time for record in records for time in record['data']['samples_ms']]
    mean = stat.mean(samples)
    median = stat.median(samples)
    p50 = percentile(samples, .5)
    sd = stat.stdev(samples) if len(samples) > 1 else 0
    p10, p90 = [percentile(samples, p) for p in (.1, .9)]
    p25, p75 = [percentile(samples, p) for p in (.25, .75)]
    fence = 1.5 * (p75 - p25)
    process_medians = [stat.median(record['data']['samples_ms']) for record in records]
    round_spread = max(process_medians) / min(process_medians) if process_medians and min(process_medians) > 0 else 1.0
    first = records[0]['data']
    for field in ('corpus_digest', 'acceptance_digest', 'accepted', 'files', 'bytes'):
        if any(record['data'][field] != first[field] for record in records):
            raise ValueError(f'Unstable process identity for {field}: {records[0]["engine"]}')
    return {
        'processes': len(records), 'n': len(samples), 'accepted': first['accepted'], 'files': first['files'],
        'bytes': first['bytes'], 'acceptance_digest': first['acceptance_digest'], 'corpus_digest': first['corpus_digest'],
        'min_ms': min(samples), 'max_ms': max(samples), 'mean_ms': mean, 'median_ms': median,
        'p10_ms': p10, 'p50_ms': p50, 'p90_ms': p90,
        'p95_ms': percentile(samples, .95), 'p99_ms': percentile(samples, .99),
        'p99_exploratory': len(samples) < 1000,
        'sd_ms': sd, 'mad_ms': stat.median(abs(x - median) for x in samples), 'cv': sd / mean,
        'outlier_count': sum(x < p25 - fence or x > p75 + fence for x in samples),
        'process_median_ms': stat.median(process_medians), 'process_median_ci_ms': bootstrap(process_medians),
        'process_medians_ms': process_medians, 'round_spread_ratio': round_spread,
        'contention_warning': round_spread > 1.15,
        'mib_s': first['bytes'] * 1000 / (MIB * p50), 'files_s': first['files'] * 1000 / p50,
        'php_peak_alloc_mib': max(record['data']['peak_php_bytes'] for record in records) / MIB,
        'rss_peak_mib': max(record['data']['peak_rss_bytes'] for record in records) / MIB,
        'process_wall_ms': stat.median(record['process_ms'] for record in records),
        'samples_ms': sorted(samples),
    }


def lane_summary(group):
    # Compare only matched process rounds. Retain incomplete and failed lanes separately.
    rounds = defaultdict(dict)
    for record in group:
        rounds[record['round']][record['engine']] = record
    matched = [entries for _, entries in sorted(rounds.items()) if set(entries) == set(ENGINES)]
    best_legacy = None
    engines = {}
    if matched:
        engines = {name: summarize_processes([entries[name] for entries in matched]) for name in ENGINES}
        best_legacy = min(ENGINES, key=lambda name: engines[name]['min_ms'])
    digests = {entry['corpus_digest'] for entry in engines.values()}
    comparable = len(digests) == 1 and len({e['acceptance_digest'] for e in engines.values()}) == 1
    kar = engines.get('kariricode', {})
    comparisons = {}
    for name, entry in engines.items():
        if name == 'kariricode':
            continue
        same = (len(digests) == 1 and kar['acceptance_digest'] == entry['acceptance_digest'])
        ratios = [
            stat.median(entries['kariricode']['data']['samples_ms']) / stat.median(entries[name]['data']['samples_ms'])
            for entries in matched
        ]
        ci = bootstrap(ratios) if same else None
        ratio = stat.median(ratios)
        sign_disagreement = any(r < 1.0 for r in ratios) and any(r > 1.0 for r in ratios)
        decision = 'different acceptance'
        if same:
            decision = 'insufficient independent rounds' if ci is None else 'unresolved at 3% practical margin'
            if ci and ci[1] < .97:
                decision = 'kariricode faster'
            elif ci and ci[0] > 1.03:
                decision = f'{name} faster'
            elif ci and ci[0] >= .97 and ci[1] <= 1.03:
                decision = 'practical tie'
        comparisons[name] = {'equivalent_acceptance': same, 'ratio': ratio, 'ratios': ratios, 'ci': ci,
                             'sign_disagreement': sign_disagreement, 'decision': decision}
    return {'rounds': len(matched), 'unfinished_rounds': len(rounds) - len(matched),
            'equivalent_acceptance': comparable, 'legacy_fastest_raw': best_legacy,
            'contention_warning': any(entry['contention_warning'] for entry in engines.values()),
            'engines': engines, 'kariricode_pairs': comparisons}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('raw', type=Path)
    parser.add_argument('output', type=Path)
    args = parser.parse_args()
    args.output.mkdir(parents=True, exist_ok=True)
    groups = defaultdict(list)
    failures = []
    for path in sorted((args.raw / 'matrix').glob('*.json')):
        record = json.loads(path.read_text())
        if record['exit'] != 0 or record.get('invalid'):
            failures.append({'file': path.name, 'exit': record['exit'], 'invalid': record.get('invalid')})
            continue
        groups[(record['build'], record['mode'], record['corpus'])].append(record)
    lanes = [{'php': build, 'mode': mode, 'corpus': name,
              **lane_summary(groups[(build, mode, name)])}
             for build in ('8.4.28', '8.5.13', '8.6.0') for mode in MODES for name in CORPORA]
    report = {'lanes': lanes, 'failed_processes': failures, 'valid_processes': sum(map(len, groups.values()))}
    write_json(args.output / 'results.json', report)
    rows = [{'php': lane['php'], 'mode': lane['mode'], 'corpus': lane['corpus'], 'engine': engine,
             **{k: v for k, v in stats.items() if k not in ('samples_ms', 'process_medians_ms')}}
            for lane in lanes for engine, stats in lane['engines'].items()]
    if rows:
        with (args.output / 'results.csv').open('w', newline='') as output:
            writer = csv.DictWriter(output, fieldnames=list(rows[0]), lineterminator="\n")
            writer.writeheader()
            writer.writerows(rows)
    lines = ['# Frozen-corpus latency', '',
             'Values are pooled warm P50 / P95 / P99 in milliseconds, followed by accepted files.',
             'All P99 results with fewer than 1,000 samples are exploratory. '
             'A `†` marker flags a lane or engine with inter-round median spread > 1.15× (host/cgroup contention). '
             'See `results.csv` for spread, throughput (at P50) and memory.', '',
             '| PHP | Mode | Corpus | Matched rounds | KaririCode | nikic | Microsoft | Phpactor |',
             '|---|---|---|---:|---:|---:|---:|---:|']
    for lane in lanes:
        cells = []
        for engine in ENGINES:
            e = lane['engines'].get(engine)
            flag = '†' if e and e['contention_warning'] else ''
            cells.append(f"{e['p50_ms']:.1f} / {e['p95_ms']:.1f} / {e['p99_ms']:.1f} ({e['accepted']}/{e['files']}){flag}"
                         if e else '—')
        lines.append('| ' + ' | '.join(map(str, [lane['php'], lane['mode'], lane['corpus'], lane['rounds'], *cells])) + ' |')
    (args.output / 'LATENCY-REPORT.md').write_text('\n'.join(lines) + '\n')


if __name__ == '__main__':
    main()
