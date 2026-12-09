# Reproducing the audit

Run from the repository root. The production revision is
`0e1428b2794c906e4c010ffb9152bdf091033a66`. The audit branch adds only this
directory. For exact revision fields in raw records, copy the audit drivers to
a checkout of the production commit without committing them in that checkout.
The collector checks the production tree outside the audit directory.

Use Linux, Python 3.10+, Composer, and three PHP CLI builds with OPcache.
The audit used CPU 0 for the core matrix and CPU 1 as the supplementary slot.
Use CPU numbers in your own affinity mask. Results on another host are a new
experiment. For chart and PDF generation, install Matplotlib 3.10+ and
ReportLab in an isolated Python environment.

## Dependencies and frozen inputs

```sh
composer install --no-interaction --no-progress --prefer-dist
mkdir -p build/audit/{microsoft,phpactor,runtime} build/perf/own
composer require --working-dir=build/audit/microsoft --no-interaction --no-progress \
  --prefer-dist microsoft/tolerant-php-parser:0.1.2
printf '%s\n' '{"minimum-stability":"dev","prefer-stable":true}' > build/audit/phpactor/composer.json
composer require --working-dir=build/audit/phpactor --no-interaction --no-progress \
  --prefer-dist 'phpactor/tolerant-php-parser:dev-main#e2b5a43cbc6521f14f801ca26a02f385fcee2164'
git archive e66b3530b8e0c7cf0875a20e13c310af93b0a6c9 src | tar -x -C build/perf/own
python3 tools/quality/conformance-packages.py fetch --manifest tools/quality/performance-corpus.json \
  --dest build/perf/symfony
python3 tools/quality/test-parser-competition.py
```

Place runnable PHP executables or wrappers at `build/audit/runtime/php-8.4`,
`php-8.5`, and `php-8.6`, or pass the paths directly. Reuse the dependency
lock snapshots in the evidence bundle when installing a previously measured run.
The collector checks the lock's file counts and path-relative corpus hashes
before executing any timing process.

## Core matrix and continuation

```sh
audit=docs/benchmarks/competitive-audit
python3 "$audit/collect.py" --pin 0 --rounds 10 --samples 20 \
  --runtime build/audit/runtime/php-8.4 \
  --runtime build/audit/runtime/php-8.5 \
  --runtime build/audit/runtime/php-8.6
```

Each process record is an atomic checkpoint. New runs must use a fresh
`--work` directory; legacy records without a protocol are not resumable.
`--revision` selects the production commit (default: original audit); check
out that commit and copy only the audit drivers into its audit directory.
For schema-2 resume, the collector checks the revision, corpus digests,
binary/wrapper and INI hashes, dependency-tree and lockfile hashes, runtime
flags, affinity and execution parameters. It also validates each existing
checkpoint's identity and data before skipping it. Failed or malformed
records must be preserved and moved aside explicitly before retrying.
Install dependencies in independent non-symlinked vendor directories.
These checks detect selected provenance changes, not all shared-library,
CPU-frequency or contention changes. Run the fast collector tests with:

```sh
python3 -m unittest discover -s docs/benchmarks/competitive-audit -p test_collect.py
```

To reproduce the instruction counts, put Valgrind on `PATH` and name the
actual PHP executable in `--php`. Export its ini and shared libraries first
when using an unpacked distribution. Valgrind must start the PHP binary
directly, because a shell wrapper can cause the profiler to observe only
the shell.

```sh
python3 tools/quality/performance-gate.py measure --php /path/to/php84 --jobs 1 \
  --out build/audit/raw/instructions.json nikic=vendor/nikic/php-parser/lib \
  symfony=build/perf/symfony own=build/perf/own/src
python3 tools/quality/performance-gate.py check build/audit/raw/instructions.json
```

Save the check output to `build/audit/raw/instruction-verdict.log` when producing
the report. Keep the checked-in baseline and 1% tolerance unchanged.

## Supplementary checks

Run supplementary checks **sequentially after** `collect.py` completes (do not
overlap CPU-1 profiling or quality suites with CPU-0 matrix timing on a
2-CPU-quota guest, or cgroup throttling will contaminate inter-round latency).

```sh
python3 "$audit/scaling.py" build/audit/fixtures
for revision in 351cb69 42193b8 a0c4bd3; do
  git worktree add --detach "build/audit/history/$revision" "$revision"
  composer install --working-dir="build/audit/history/$revision" --no-interaction --no-progress
done
taskset -c 1 bash "$audit/run-supplements.sh"
taskset -c 1 python3 "$audit/common.py" build/audit/runtime/php-8.4 --pin 1 --rounds 1 --samples 5
taskset -c 1 python3 "$audit/zend-lint.py" \
  --runtime build/audit/runtime/php-8.4 --runtime build/audit/runtime/php-8.5 \
  --runtime build/audit/runtime/php-8.6
```

`run-supplements.sh` now captures `external`, `inheritance-empty`,
`inheritance-wide`, `recovery-{kariricode,nikic}`, and `large-retention` (the
exact 4 MiB retained-forest check via `lifecycle.php ... retain` across
`351cb69`, `42193b8`, `a0c4bd3`, `current`, and `nikic`) with rotated engine
ordering for `lifecycle` and `scaling`.

The historical worktrees use the same `composer.lock` and distinct autoload
maps. A symlink to the live checkout's entire `vendor` can load that
checkout's parser classes and invalidate the experiment.

Collect JIT diagnostics separately from latency measurements.

```sh
mkdir -p build/audit/raw/jit
for engine in kariricode nikic; do
  taskset -c 1 build/audit/runtime/php-8.4 -d opcache.enable_cli=1 \
    -d opcache.jit=tracing -d opcache.jit_buffer_size=128M -d opcache.jit_debug=0x3b000 \
    tools/quality/parser-benchmark.php "$engine" vendor/nikic/php-parser/lib 5 \
    > "build/audit/raw/jit/$engine.json" 2> "build/audit/raw/jit/$engine.log"
done
```

## Regenerate the published outputs

```sh
python3 "$audit/summarize.py" build/audit/raw build/audit/report
MPLCONFIGDIR=/tmp/kariricode-audit-mpl \
  python3 "$audit/report.py" build/audit/raw build/audit/report
```

The dataset includes nearest-rank P50, P90, P95 and P99, arithmetic mean,
median, standard deviation, median absolute deviation, coefficient of
variation, minima/maxima, Tukey-fence outlier counts, per-round process
medians, and inter-round spread ratio (`max/min` process median; values
`> 1.15×` set `contention_warning` and emit `†` in `LATENCY-REPORT.md`).
Throughput (`mib_s`, `files_s`) is computed at nearest-rank P50, matching
`parser-benchmark.php`'s `bytes_per_second_p50`. Paired ratios use
the median within each process, then the median across matched rounds.
Bootstrap draws resample whole rounds, with 10,000 replicates and seed
20261208. Lanes with fewer than five rounds have no interval. An interval
must clear a 3% margin to support a lead. With few independent rounds,
intervals remain exploratory even if narrow. P99 is exploratory below
1,000 total samples.

Memory summaries separate live PHP heap, allocator-reserved PHP heap and
RSS. The core harness reports allocator-reserved peak heap and RSS; live
heap and retained trees are measured by the lifecycle driver (including an
explicit `retained` checkpoint after `unset($inputs, $parser)`).
The ADR-021 minimum is retained as a compatibility observation. Warm passes
exclude file loading, while the lifecycle includes the first parse pass and
preloads files. Full cold CLI startup is not timed as a standalone stage.

The repository's benchmark emits sorted samples. The raw files preserve
those values, their process-round boundaries, and (from this revision onward)
UTC start/finish timestamps. They carry no temporal ordering within each process.

Further local diagnostics used these commands.

```sh
taskset -c 1 bash "$audit/extra-corpora.sh"
mkdir -p build/audit/raw/profile
for engine in kariricode nikic; do
  build/audit/runtime/php-8.4 -d opcache.enable_cli=1 "$audit/scenarios.php" recovery "$engine" \
    > "build/audit/raw/profile/recovery-$engine.json"
done
kcode --no-docker run infection --only-covering-test-cases --no-progress --show-mutations=0 \
  --threads=2 --ignore-msi-with-no-mutations --git-diff-filter=AMR \
  --git-diff-base=a0c4bd35147276711dc1e9c82cebfbf9d7552769
```

Enable PCOV for the selective mutation command. Its base selects the
PR #193 production diff. The same source is benchmarked without PCOV
or Xdebug loaded. The complete-library mutation suite is separate.

For the optional Tree-sitter reference, install `tree-sitter==0.25.2` and
`tree-sitter-php==0.24.1` in an isolated Python environment. Invoke the
driver with each frozen directory and its SHA-256 manifest, redirecting output
into `build/audit/raw/native/`:

```sh
mkdir -p build/audit/raw/native
taskset -c 1 python3 "$audit/tree-sitter-reference.py" \
  vendor/nikic/php-parser/lib build/audit/nikic-sha256.json \
  > build/audit/raw/native/tree-sitter-nikic.json
taskset -c 1 python3 "$audit/tree-sitter-reference.py" \
  build/perf/own/src build/audit/own-sha256.json \
  > build/audit/raw/native/tree-sitter-own.json
taskset -c 1 python3 "$audit/tree-sitter-reference.py" \
  build/perf/symfony build/audit/symfony-sha256.json \
  > build/audit/raw/native/tree-sitter-symfony.json
```

For branch and cache simulations, run `native-profile.sh /path/to/php84`
with Valgrind on `PATH` and the same ini and shared libraries as the gate.
The tracing simulation was limited by runtime (`exit 143` after 180 s). The
audit has a separate, completed OPcache simulation for both engines and the
tracing diagnostic logs.
