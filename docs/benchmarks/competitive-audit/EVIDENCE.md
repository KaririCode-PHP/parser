# Environment and evidence coverage

## Versions

| Engine | Audit version | Source reference | Snapshot and grammar scope |
|---|---|---|---|
| KaririCode | Production baseline | `0e1428b2794c906e4c010ffb9152bdf091033a66` | PHP 8.4, 8.5 and 8.6 targets. The matrix uses 8.6 syntax mode. |
| nikic/php-parser | v5.10.0 | `95d3450d7b8421795182fb4e310aa3c949423fa7` | Newest release observed. The installed `PhpVersion::getNewestSupported()` returns PHP 8.5. |
| Microsoft tolerant-php-parser | v0.1.2 | `3eccfd273323aaf69513e2f1c888393f5947804b` | Newest tag observed. Tolerant concrete tree with separate diagnostics. PHP 8.4+ host deprecations were captured. |
| Phpactor tolerant-php-parser | Pinned dev-main | `e2b5a43cbc6521f14f801ca26a02f385fcee2164` | No tagged release returned. Tolerant concrete tree with separate diagnostics. |
| Zend tokenizer | PHP 8.4.28 | CLI build in environment manifest | Tokenization only. |
| php-ast | Installed extension version in raw evidence | PHP extension and CLI build | Zend-backed AST. |
| Tree-sitter PHP | Tree-sitter 0.25.2, grammar 0.24.1 | Pinned Python wheel versions | Native concrete tree. Timing uses full parses without an old tree. |

GitHub repository metadata reported all three competitor repositories as
unarchived at collection. Repository pushes were last reported on 2026-11-28
for nikic, 2026-08-31 for Microsoft, and 2026-11-25 for Phpactor. These are
observed repository dates, distinct from release dates and dated grammar
support. The audit does not assign a maintenance score. The manifests include
the pinned dependency locks and the fetched release metadata. No newer stable
release was found for a separate matrix.

## Host and matrix conditions

Debian 13.7, Linux 6.18.64 x86-64, AMD EPYC 9V74 guest. Three CPUs were
visible. The cgroup allowed two CPUs' worth of quota and 8 GiB memory, with
CPU IDs 0–2 available. Matrix processes were pinned to CPU 0. A second
pinned slot ran, in sequence, instruction profiling or supplementary
experiments. This is a shared guest, so process variability is retained
and clock-rate isolation is unavailable. All primary parser lanes used a
1 GiB PHP memory cap. The instruction gate kept its existing 2 GiB cap.

| CLI build | PHP API | Build type |
|---|---:|---|
| PHP 8.4.28 | 20240924 | NTS |
| PHP 8.5.13 | 20250925 | NTS |
| PHP 8.6.0 | 20261112 | NTS |

The evidence package carries the binary hashes, configure arguments and
optimization flags reported by `php-config`, loaded extensions, CLI
OPcache/JIT settings, kernel and cgroup details. Composer 2.11.3 and
Valgrind 3.24.0 were used. PHP 8.4.27 hosted Devkit/Composer quality checks.
The comparison used OPcache disabled, OPcache with zero JIT buffer,
and tracing JIT with a 128 MiB buffer. Each retained benchmark record
checks effective JIT state. Runtime builds and grammar targets are
independent.

## Corpora and checkpoint policy

The three ADR-021 corpus counts and digests matched the lock before
the first timed process. The full package includes relative-path and
per-file SHA-256 manifests, plus all 19 clean Symfony source checkouts'
commit references. The own corpus is the archived `src` from
`e66b3530b8e0c7cf0875a20e13c310af93b0a6c9`. Additional PHPUnit and
Psalm observations use the Devkit lock and independently hashed inputs.

The first complete matrix round was retained. The collector paused early
in round two when review found that its rotation could repeat the
same engine order for a lane. The completed process from the old
rotation was archived under `prerotation/` and excluded on that
protocol ground before inspecting its latency. Round two restarted
with the corrected rotation. The started process that was interrupted
before producing a record is noted in the collection log. Display-only
PHP deprecation notices are directed to stderr, with a uniform flag
for all engines.

## Missing or qualified evidence

| Requested evidence | Coverage and limitation |
|---|---|
| Ten independent rounds across every lane | The full matrix has two matched rounds of 20 warm samples per engine and lane. The PHP 8.4.28 OPcache and tracing lanes on the nikic corpus have ten independent rounds. See the latency table for exact counts. Running CPU-1 supplementary workloads concurrently with CPU-0 matrix processes on a 2-CPU-quota guest introduced inter-round contention spikes (`> 1.15×`, marked `†`) in 7 of 27 lanes; rerun on an idle host for clean 10-round CIs. |
| Precise tails and universally fastest engine | P99 is exploratory. Narrow paired conclusions apply only to the tested lane and sample count. Equal accepted-file digests still allow different AST content. |
| CPU cycles, IPC and physical CPU events | The Linux userspace hardware-counter probe returned `EPERM`. Cachegrind supplies non-JIT simulated counters and locked instruction counts. The tracing Cachegrind attempt was stopped after 180 s (`exit 143`) without completing a pass. Tracing debug logs remain available. |
| Cold CLI startup, allocator internals and tracing helper cycle attribution | First retained-forest parse and isolated stage peaks are measured. Standalone cold CLI startup, `tokens/s`, object-allocation counts and per-helper physical cycles have no direct measurement in this audit. The earlier call-site evidence is referenced with its historical scope. |
| Multi-version PHPUnit and common-subset breadth | PHPUnit ran on PHP 8.4.27 only (`3,582` tests); PHP 8.5 and 8.6 suites were not rerun in this audit. Common-subset timing ran on PHP 8.4.28 (`1 round × 5 samples`). |
| All real-world corpora and language forms | Three complete frozen corpora and the two pinned Devkit packages are covered. Laravel, Doctrine ORM, API Platform, WordPress, Composer, standalone Symfony applications, legacy applications and PHPStan source were outside completed timing coverage. Grammar fixtures and Zend lint provide a separate correctness layer. |
| Large and pathological inputs | Exact-size sweeps and threshold probes cover the measured shapes (`echo`, `interpolation`, `malformed`, `tokens`; `heredoc`, `expressions`, `arrays` and `closures` were omitted from the initial table and enabled in `report.py` for future runs). Synthetic work uses one process and five warm samples per point. OOM and incomplete runs are preserved. |
| Cache semantics and workers | In-process cache, a local serialized bridge, limits and 100,000 parse/release cycles were measured. The initial `cache` run mixed 1 cold parse with 100 warm hits in one median (`scenarios.php` is now fixed to separate `cold_parse` from `warm_hit_parse` and include 4 KiB payloads on rerun). A remote backend, network latency and cross-engine cache equivalence were outside coverage. |
| Full-library mutation | PR #193's changed lines were rerun locally with PCOV (`17/17` killed). Full-library mutation is a separate campaign and has no new audit score. |

The compressed core process records in [matrix evidence](matrix-evidence.tar.gz)
are reviewable directly from Git. [SHA-256 checksums](SHA256SUMS) verify every
published artifact committed in this directory (`sha256sum -c SHA256SUMS`).
The extended offline evidence archive (`kariricode-competitive-audit-evidence.tar.gz`,
containing full profiles, acceptance records, quality logs, historical samples
and environment snapshots) is excluded from Git to avoid committing multi-megabyte
binaries and is therefore not listed in `SHA256SUMS`.
