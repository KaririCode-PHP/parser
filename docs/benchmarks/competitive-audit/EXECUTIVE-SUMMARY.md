# Executive summary

The audit ran 280 independent PHP processes and retained 5,600 timed
corpus passes on production commit `0e1428b2794c906e4c010ffb9152bdf091033a66`.
All four pure-PHP engines ran on three frozen corpora in plain PHP,
OPcache and tracing JIT across PHP 8.4.28, 8.5.13 and 8.6.0.

## Competitive verdict

- **OPcache without JIT is the strongest publishable lead.** On PHP
  8.4.28 and the frozen nikic corpus, all four engines accepted 268/268
  files. KaririCode's pooled P50 was 59.09 ms, compared with 76.45 ms
  for nikic, 81.63 ms for Microsoft and 81.99 ms for Phpactor.
  Across ten paired process rounds, the KaririCode/nikic ratio was
  0.768, with an exploratory 95% paired bootstrap interval of
  0.750–0.783. This result applies to this corpus, configuration and host.
- **Plain PHP and the other OPcache runs showed a consistent descriptive
  advantage against nikic.** KaririCode had the lower paired median in
  all nine plain lanes and all nine OPcache lanes with matching
  acceptance. Most lanes have two independent rounds.
- **Tracing JIT is mixed, and several lanes carry host-contention noise.**
  KaririCode had the lower paired median in four of nine matching-acceptance
  lanes against nikic (`8.5.13` Symfony, and all three `8.6.0` corpora),
  **but two of those four 2-round lanes were visibly distorted by single-round
  host/cgroup contention**: on `8.5.13` Symfony the two rounds disagreed in
  sign (`r01 = 0.795` with nikic stalled at `223.3 ms`, `r02 = 1.023` with
  nikic winning at `176.8 ms` vs `180.7 ms`), and on `8.6.0` own nikic spiked
  `1.58×` in `r01` (`210.5 ms` vs `133.3 ms` in `r02`, where nikic's minimum
  `126.9 ms` was faster than KaririCode's `127.9 ms`). In the ten-round PHP
  `8.4.28` nikic-corpus comparison, pooled P50 was `51.60 ms` for KaririCode
  and `50.29 ms` for nikic (`pooled ratio 1.026`). Across the ten paired
  rounds, the median ratio of per-process medians was `1.039` with an
  exploratory 95% bootstrap interval of `1.005–1.044`, which crosses the 3%
  practical margin; round 2 hit a `1.76×–1.83×` stall across all engines
  (`88.5 ms` KaririCode, `88.0 ms` nikic, `107.5 ms` Microsoft), inflating
  pooled P95 to `88.0 ms` (`r03–r10` clean rounds: median `1.041`, interval
  `1.029–1.047`, nikic ahead in 7 of 8 rounds). KaririCode led both tolerant
  forks in this equivalent-acceptance tracing lane. These results do not
  establish a universal pure-PHP winner.
- **Acceptance changes the four-engine comparison.** The two tolerant
  forks accepted all files on the nikic corpus but fewer files on the
  frozen KaririCode and Symfony corpora. The separate 8.4 common-subset
  experiment identifies each accepted subset and excludes rejected
  files symmetrically. Zend lint and target-matched KaririCode
  accepted all 936 frozen files per tested runtime. The separate Zend
  inheritance oracle reported 469 sources and zero differences.

## Memory, architecture and historical impact

On an exact 4 MiB repeated-echo fixture, the current KaririCode
retained-forest parse used 340.94 MiB live PHP heap, compared with
492.47 MiB before PR #191 and 850.30 MiB for nikic. This is about
31% below the historical KaririCode measurement and 60% below
nikic for this shape and lifecycle point. The warm scaling workload
separately measured 3.47 s for KaririCode and 2.77 s for nikic, with
peak allocated heap of 352 MiB and 894 MiB respectively. KaririCode
completed the 8 MiB fixture under the 1 GiB limit; nikic exhausted
it. Both exhausted the limit at 16 MiB.

Lazy spans move significant work and memory into consumers. On the
268-file retained-forest experiment, KaririCode's live heap rose from
14.85 MiB after parse (which still holds inputs and parser state;
14.69 MiB in offset-only mode after releasing them) to 20.17 MiB after
reading **either** `start` alone, `end` alone, or `both`, because `Span`
materializes both `Position` endpoints on the first coordinate read
(`+5.48 MiB`). Its median endpoint stage was `38.88–43.64 ms` versus
`19.17–20.41 ms` for nikic, which reads pre-populated line attributes.
KaririCode's live heap after endpoint access remained below nikic's
24.80 MiB, **but serialization and deserialization were substantially
more expensive for KaririCode**: `serialize()` took `90.40–99.00 ms`
versus `26.80–28.70 ms` for nikic (`3.3×` slower), produced a `20.08 MiB`
wire payload versus `10.81 MiB` (`1.86×` larger, materializing spans even
in `offset`-only mode), peaked at `49.88` versus `35.61 MiB` live heap,
and `unserialize()` took `164.42–172.14 ms` versus `56.53–56.85 ms`
(`3.0×` slower) with a `137.40` versus `98.40 MiB` peak live heap
(`+39.6%`). The claim that deferred positions save memory or latency at
every lifecycle stage is unsupported.

On the historical PHP 8.4.28 tracing runs, the median of process P50s
moved from 57.65 ms before PR #191 to 53.03 ms after it, 51.26 ms after
PR #192 and 52.51 ms at production. Three rounds per revision support
a directional observation. They do not isolate a statistically defensible
PR #192 end-to-end gain. The OPcache-only historical medians were
closely grouped (with noisy P95 spikes at `42193b8` and `0e1428b`).

Two concrete scaling cliffs justify separate follow-up production work:

- **64 KiB `NativeTokenStream::skip()` quadratic cliff (highest priority):**
  On the `interpolation` scaling fixture, KaririCode exhibited superlinear
  growth inside the indexed fast path (`1 KiB: 0.83 ms`, `4 KiB: 3.67 ms`,
  `16 KiB: 20.85 ms`, `65,536 B: 204.00 ms`, local exponent `1.65` on
  `16–64 KiB`) and then became **3.27× faster** one byte past
  `MAX_INDEXED_SOURCE_BYTES = 65536` (`65,537 B: 62.30 ms`; `echo` also
  dropped `51.75 -> 48.87 ms` and `14 -> 8 MiB`). In
  `src/Core/Lexer/NativeTokenStream.php`, `skip(array $native, int $i, int $last)`
  writes `$native[++$k]->id = \T_WHITESPACE` on a by-value array parameter,
  causing Zend (`FETCH_DIM_W`) to copy-on-write separate the entire
  `PhpToken` array on every interpolated string, heredoc, spelled cast or
  pipe token — `O(N²)` up to 64 KiB. Reading the element into a local
  variable before writing `->id` avoids array separation without changing
  semantics (proposed for a separate production PR).
- **Exact 16,384-token indexed boundary:** KaririCode moved from `9.15 ms`
  at `16,384` tokens to `36.74 ms` at `16,385` on adjacent semicolon
  fixtures when falling off `MAX_INDEXED_TOKENS`.
- **Inheritance scenarios:** `n=1000` in `inheritance` (`71,553 B`) and
  `inheritance-wide` (`69,665 B`) crossed the 64 KiB lexer threshold
  (`Lex` jumped `1.54 -> 23.09 ms`, `Parse` `4.34 -> 22.62 ms`), whereas
  `inheritance-empty` (`28,812 B`) stayed below 64 KiB (`Lex 1.72 ms`).
  Separating `TypeCheck` alone shows `42.87 ms` (deep with methods) versus
  `15.84 ms` (wide) and `9.95 ms` (empty subclasses) at `n=1000`, while
  `inheritance n=100` (`22.17 ms` median vs `4.82 ms` summed pass timings)
  reflects a host-contention spike in its 3-sample run.

## Validation and limits

ADR-021's unchanged instruction gate passed on all three frozen corpora.
On the nikic corpus, non-JIT Cachegrind observed about 30% fewer
KaririCode instructions and more simulated L1 cache misses. Those
counters describe the OPcache interpreter lane. Tracing diagnosis
recorded side-exit exhaustion at current PHP roots, and attributes
no physical cycle share to them. The 8.4 tracing speedup relative
to OPcache was larger for nikic.

Local PHPUnit completed 3,582 tests, 168,483 assertions and 23 skips on
PHP 8.4.27 (PHP 8.5 and 8.6 PHPUnit suites were not rerun in this audit).
Conformance, differential, round-trip, fuzz, static analysis, complexity,
PHP 8.6 inheritance oracle (`469` sources, `0` diffs) and style checks
passed. The selective rerun for PR #193 killed 17 of 17 mutants. A new
full-library mutation result is outside this evidence.

Publish the scoped results on accepted input bytes, historical memory
and the instruction gate. Keep P99 exploratory, qualify 2-round lanes as
descriptive, flag lanes with inter-round spread `> 1.15×` (`†`), and do
not present contention-affected 2-round tracing lanes (`8.5.13` Symfony,
`8.6.0` own) as established leads. The four-engine timings on the full
Symfony and own corpora have differing acceptance. Use the common-subset
table for observations on uniformly accepted input.

See the [engineering report](ENGINEERING-REPORT.md) for measured
trade-offs and the [evidence register](EVIDENCE.md) for gaps and
environment details.
