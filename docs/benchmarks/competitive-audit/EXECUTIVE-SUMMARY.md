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
- **Tracing JIT is mixed.** KaririCode had the lower paired median in
  four of nine matching-acceptance lanes against nikic. In the
  ten-round PHP 8.4.28 nikic-corpus comparison, pooled P50 was
  51.60 ms for KaririCode and 50.29 ms for nikic. The paired ratio
  was 1.039 with an interval of 1.005–1.044, which crosses the 3%
  practical margin. KaririCode led both tolerant forks in this
  equivalent-acceptance tracing lane. These results do not establish
  a universal pure-PHP winner.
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

Lazy spans move some work into consumers. On the 268-file retained-forest
experiment, KaririCode's live heap rose from 14.85 MiB after parse to
20.17 MiB after reading both coordinates. Its median endpoint stage
was 43.64 ms versus 19.82 ms for nikic, which reads line attributes.
The AST representations differ. KaririCode's live heap after endpoint
access was still below nikic's 24.80 MiB at that stage, while KaririCode's
serialization peak live heap was higher, at 49.88 versus 35.61 MiB.
The stronger claim that deferred positions save memory at every lifecycle
stage is unsupported.

On the historical PHP 8.4.28 tracing runs, the median of process P50s
moved from 57.65 ms before PR #191 to 53.03 ms after it, 51.26 ms after
PR #192 and 52.51 ms at production. Three rounds per revision support
a directional observation. They do not isolate a statistically defensible
PR #192 end-to-end gain. The OPcache-only historical medians were
closely grouped.

The exact token boundary remains a focused follow-up candidate.
KaririCode moved from 9.15 ms at 16,384 tokens to 36.74 ms at 16,385
on adjacent semicolon fixtures. The 4–8 MiB echo interval exhibited
near-linear latency growth on the completed KaririCode points, with
high memory growth and an eventual cap failure. The inheritance
measurements separate empty subclasses from chains that each add members.
The latter continue to exercise different copying costs, and need
allocation attribution before further structural changes are justified.

## Validation and limits

ADR-021's unchanged instruction gate passed on all three frozen corpora.
On the nikic corpus, non-JIT Cachegrind observed about 30% fewer
KaririCode instructions and more simulated L1 cache misses. Those
counters describe the OPcache interpreter lane. Tracing diagnosis
recorded side-exit exhaustion at current PHP roots, and attributes
no physical cycle share to them. The 8.4 tracing speedup relative
to OPcache was larger for nikic.

Local PHPUnit completed 3,582 tests, 168,483 assertions and 23 skips.
Conformance, differential, round-trip, fuzz, static analysis, complexity
and style checks passed. The selective rerun for PR #193 killed 17 of
17 mutants. A new full-library mutation result is outside this evidence.

Publish the scoped results on accepted input bytes, historical memory
and the instruction gate. Keep P99 exploratory, and qualify most
cross-runtime comparisons as descriptive. The four-engine timings on the full Symfony and own corpora
have differing acceptance. Use the common-subset table for
observations on uniformly accepted input.

See the [engineering report](ENGINEERING-REPORT.md) for measured
trade-offs and the [evidence register](EVIDENCE.md) for gaps and
environment details.
