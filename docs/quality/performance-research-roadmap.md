# P0 consolidated review and performance research roadmap

Review date: 2026-12-01. This is an engineering review, not a release certificate.

## Integration scope

Main base: 4652de33285b50ed08a01013cd2a30ac557cae9e. The integration tree combines PRs #125–138 plus the method/reference-signature candidate. Seven source heads cover the changes; the two overlapping paths (preflight workflow and node-kind census) use the later PHP86 chain, which includes the earlier changes. No experimental whitespace, Position sharing, Span sharing, timing or Pratt candidates are promoted. Original branches are retained until the consolidated PR passes all gates and is merged.

Review findings and remediation:

- Psalm rejected indexing a possibly empty variadic parameter list (run 46717445818). Use a proven non-null last key.
- PartialMethodSignatures scanned all class members on every lookup. Build a per-class method index once, preserve duplicate ambiguity, public/static/abstract eligibility, trait barriers, cycle detection, 256-step bound and resource checkpoints. Expected lookup cost changes from O(D * M) to O(D) after O(total members) indexing, where D is ancestry depth and M is members per visited class; validate rather than claim a measured speedup.
- OverrideConstantRules copied the growing declarations array on every braced namespace. Append entries rather than repeatedly copying the prefix. More work remains: constant membership index and memoized trait composition, with bounded caches and explicit unknown states.
- The selected performance branch had the older cachegrind event reader. Restore the validated Time_(10ns) reader and fixture from f216c6e8aa667c9d8eb3e3e1780689d0bc1d1295.
- PHP86 readiness text was stale; update status, keep experimental target and no certification claim.
- Benchmark now records the installed nikic version/reference and JIT configuration. Existing composer.lock pins v5.9.0; latest v5.10.0 is a distinct comparison, installed only into an isolated temporary benchmark project.
- Historical normal/strict mutation comparison 46714192803 is not evidence for the combined tree. Final normal and strict mutation, exact-head CI, security, SBOM, independent G3 and effective required checks remain mandatory. No thresholds lowered.

## Measured baseline

Same-runner consolidated experiment 46713125727: 266 frozen files, matching serialized syntax identity between internal variants, matching acceptance with nikic. Median paired reductions: lexer 28.01%, lexer+cursor 23.94%, syntax 15.38%, semantic 12.16%. Syntax p50: 408.043 -> 346.346 ms; nikic 159.954 ms. More than 53.82% further reduction needed to match that reference. These values belong to that experiment, not the integrated head.

The previous retained AST census 46712731673 found 227474 reachable objects: 94775 Position and 65244 Span (70.35% of objects, not bytes). Sharing Position regressed syntax 2.50%; Span sharing removed 644 spans and did not improve time. Do not repeat those micro-optimizations without a new representation hypothesis.

## External research and competitor scope

- [nikic lexer architecture](https://github.com/nikic/PHP-Parser/blob/master/doc/component/Lexer.markdown): native ext/tokenizer with PhpToken, version emulation and token offsets. [Packagist](https://packagist.org/packages/nikic/php-parser) records v5.10.0, 2026-11-28.
- [2026 independent PHP parser comparison](https://github.com/TomasVotruba/php-parser-speed-comparison-2026): Laravel plus vendor, five runs, shared GitHub runner; single core Mago Syntax 1.50 Rust 1193 ms, ext-ast 1925 ms, nikic 5.9 30646 ms. Different AST formats and feature contracts; no transitive ranking of KaririCode. Mago is the fastest of the listed tools, not a proven universal champion. [Mago benchmarks](https://mago.carthage.software/latest/en/benchmarks/) describe per-thread arena allocation; [mago-syntax](https://docs.rs/crate/mago-syntax/1.58.2) includes lexer, parser and AST/CST.
- Langdale and Lemire, [Parsing Gigabytes of JSON per Second](https://lemire.me/en/publication/arxiv190208318/), VLDB Journal 2019: separate structural classification from parsing; use native bulk operations. JSON speed cannot be extrapolated to PHP.
- Li, Yang and Mamouras, [Static Analysis for Efficient Streaming Tokenization](https://doi.org/10.1145/3779212.3790227), ASPLOS 2026: analyze maximal-munch tokenization to constrain backtracking and retained buffers. Relevance: provable streaming scanner bounds, not a guaranteed speed multiplier.
- Lemire, [Faster JSON parsing with SVE2 on ARM processors](https://lemire.me/blog/2026/09/18/faster-json-parsing-with-sve2-on-arm-processors/), 2026: stage-local gains do not imply equal end-to-end gains; require end-to-end measurement.
- Gareau and Lemire, [Parsing Streams of JSON Documents at Over a Hundred Gigabytes per Second on CPUs](https://www.jaelgareau.com/en/publication/gareau_lemire-vldb26/), 2026: inspiration for batched classification and instruction-level parallelism; distinct workload.
- [CPython parser internals](https://github.com/python/cpython/blob/main/InternalDocs/parser.md): arena-backed AST construction. [Tree-sitter](https://tree-sitter.github.io/tree-sitter/): incremental CST reuse for edit latency, separate from cold full parsing.

## Prioritized experiments (none considered implemented unless separately evidenced)

| ID | Hypothesis | Experiment and preservation contract |
|---|---|---|
| PERF-A | Native lexical classification | PhpToken::tokenize without TOKEN_PARSE as experimental host-version adapter; compare custom lexer, native tokenization and mapping separately. Differential token IDs/text/offsets, UTF-8, comments, heredoc, interpolation, close tags, malformed source, all targets. Keep custom fallback and resource-budget path. |
| PERF-B | Compact token buffer | Internal offset/kind representation, lazy lexemes and spans; compare generator vs batches vs compact index/ring. Public Token/Position/Span values and identity contracts, mark/restore/recovery, bounded buffer. Measure conversion and materialization costs, not just core loop. |
| PERF-C | Instrumentation policy | Explicit profiling mode versus normal API with unchanged default timing contract; aggregate batches instead of per-token clocks where justified. Never silently report estimated phase times as exact. |
| PERF-D | Compact AST arena | Prototype integer node IDs, packed kind/offset arrays or native arena and lazy immutable facade. Full AST materialization included in comparable benchmark. Preserve visitor, serializer, printer, source positions and error tolerance. No object pooling of live immutable nodes. |
| PERF-E | Semantic indexing | Shared per-unit declaration index, signature layout caching, constant/trait closure memoization and single traversal or demand-driven queries. Include cache invalidation, unknown/cycle handling, cancellation, adversarial fan-out and memory cap. |
| PERF-F | Parser architecture | Compare generated predictive dispatch, grammar tables and current Pratt/recursive-descent mix; measure call overhead and branch behavior. Avoid wholesale algorithm rewrite based on microbenchmarks. |
| PERF-G | Incremental / batch | Separate editor edits and cold batch. File-level workers, deterministic order, per-worker parser/cache, cancellation and bounded memory; incremental dependency graph requires equivalence with full reparse. |
| PERF-H | Optional native core | If pure PHP misses target, prototype Rust/C backend with stable versioned bridge, batch crossing rather than per-token FFI, same output and recovery; optional fallback and portable packaging. Do not confuse native recognizer-only with fully materialized AST. |

## Benchmark and acceptance protocol

1. Exact commits; PHP version, CPU model/affinity, architecture, allocator, opcache/JIT, dependency lock and engine commit. Independent processes; warm-up separated; balanced ordering and repeated runs. Prefer dedicated runner and confidence intervals. Record p50/p95/p99, MB/s, tokens/s, peak RSS, allocated/retained counts, CPU instructions/byte when perf is available.
2. Frozen self corpus plus pinned Laravel/Symfony and WordPress, long files, generated code, malformed edits, mixed PHP/HTML, large literals/heredoc, deeply nested and adversarial inputs. Existing corpus helper excludes >=60 KiB and tests/fixtures; report this explicitly, do not extrapolate to arbitrary inputs. Publish manifest SHA-256.
3. Compare syntax-only complete AST with identical target and source mapping obligations; compare tolerant/invalid behavior separately. Same acceptance alone does not prove AST equivalence. Use normalized common AST invariants, diagnostic/recovery measures and own exact structural digest. Compare native parse-only and conversion-inclusive separately.
4. Benchmarks: pure PHP target first beat nikic 5.10.0; native competitive class includes ext-ast, Mago, Go and Tree-sitter (CST, incremental lane). Run single-core and equal-core multi-file lanes separately; report both and include complete output costs. No claim of fastest until equivalent published independent reproducible evidence.
5. Candidate acceptance: no semantic/structural regressions, no weakened resource or security contracts, meaningful repeatable end-to-end gain (proposed performance experiment target >=5% median paired improvement with no material p95/RSS regression; this is not a replacement for existing quality gates). Keep lower gains only with compelling architectural simplification and evidence. Reject noise and isolated gains that regress full parsing.

The consolidated-head benchmark uses the main revision's frozen source corpus and compares whole main/candidate checkouts and both pinned and latest nikic versions. It remains diagnostic, not a substitute for CI or release evidence.
