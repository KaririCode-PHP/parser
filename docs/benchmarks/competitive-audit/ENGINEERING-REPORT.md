# Competitive engineering results

## Acceptance and capabilities

KaririCode is measured in syntax-only configuration and targets PHP 8.6 in the timing matrix. nikic is configured for its newest supported grammar. The Microsoft and Phpactor forks expose a tolerant syntax tree plus a separate diagnostics traversal. Their diagnostic scan runs in the warm-ups only, while KaririCode produces diagnostics inline and nikic throws on syntax errors.

| Corpus | KaririCode 8.4 | KaririCode 8.5 | KaririCode 8.6 | nikic newest | Microsoft | Phpactor |
| --- | --- | --- | --- | --- | --- | --- |
| nikic | 268/268 | 268/268 | 268/268 | 268/268 | 268/268 | 268/268 |
| own | 308/308 | 308/308 | 308/308 | 308/308 | 238/308 | 302/308 |
| symfony | 360/360 | 360/360 | 360/360 | 360/360 | 355/360 | 359/360 |

The acceptance evidence contains paths, hashes, diagnostic records and AST availability. An equal acceptance vector establishes equal file acceptance under these policies. AST structure, diagnostics and feature coverage remain engine-specific.
For the forks, the fixed snapshots and their observed outcomes establish the tested coverage. The audit has no independently certified maximum grammar version for either fork.

## Zend compile acceptance

Zend CLI lint compiles files in isolation. Parser-only and Zend-only columns compare target-matched KaririCode syntax mode with compile acceptance, so they can include semantic differences.

| Zend | Corpus | Accepted | Files | Parser only | Zend only | Timeouts |
| --- | --- | --- | --- | --- | --- | --- |
| 8.4.28 | nikic | 268 | 268 | 0 | 0 | 0 |
| 8.4.28 | own | 308 | 308 | 0 | 0 | 0 |
| 8.4.28 | symfony | 360 | 360 | 0 | 0 | 0 |
| 8.5.13 | nikic | 268 | 268 | 0 | 0 | 0 |
| 8.5.13 | own | 308 | 308 | 0 | 0 | 0 |
| 8.5.13 | symfony | 360 | 360 | 0 | 0 | 0 |
| 8.6.0 | nikic | 268 | 268 | 0 | 0 | 0 |
| 8.6.0 | own | 308 | 308 | 0 | 0 | 0 |
| 8.6.0 | symfony | 360 | 360 | 0 | 0 | 0 |


## Common acceptance subset (PHP 8.4.28)

Warm P50 in milliseconds. Each file was selected by a separate diagnostic pass and checked against its original SHA-256. These smaller corpora have their own manifests.

| Corpus | Mode | Rounds | Files | KaririCode | nikic | Microsoft | Phpactor |
| --- | --- | --- | --- | --- | --- | --- | --- |
| nikic | opcache | 1 | 268 | 58.25 | 76.69 | 78.48 | 84.72 |
| nikic | plain | 1 | 268 | 72.02 | 87.67 | 80.94 | 79.09 |
| nikic | tracing | 1 | 268 | 54.89 | 52.53 | 75.14 | 74.31 |
| own | opcache | 1 | 238 | 63.67 | 81.80 | 93.87 | 94.74 |
| own | plain | 1 | 238 | 70.47 | 89.08 | 90.26 | 91.22 |
| own | tracing | 1 | 238 | 56.45 | 56.02 | 83.61 | 82.30 |
| symfony | opcache | 1 | 355 | 211.11 | 273.62 | 313.27 | 325.77 |
| symfony | plain | 1 | 355 | 232.93 | 291.36 | 327.22 | 320.24 |
| symfony | tracing | 1 | 355 | 178.10 | 180.52 | 288.77 | 289.98 |


## Additional packages and function JIT

PHP 8.4.28, one process per cell and five measured passes. PHPUnit and Psalm use OPcache and the Devkit dependency snapshots. Function JIT uses the frozen nikic corpus. Comparisons with different acceptance are non-equivalent.

| Workload | Engine | Files | Accepted | P50 ms | Peak RSS MiB | JIT active |
| --- | --- | --- | --- | --- | --- | --- |
| function | kariricode | 268 | 268 | 59.14 | 33.74 | True |
| function | microsoft | 268 | 268 | 78.73 | 32.44 | True |
| function | nikic | 268 | 268 | 74.71 | 35.42 | True |
| function | phpactor | 268 | 268 | 74.88 | 32.33 | True |
| phpunit | kariricode | 814 | 814 | 160.77 | 29.26 | False |
| phpunit | microsoft | 814 | 814 | 228.71 | 29.85 | False |
| phpunit | nikic | 814 | 814 | 239.35 | 30.66 | False |
| phpunit | phpactor | 814 | 814 | 232.24 | 30.12 | False |
| psalm | kariricode | 1181 | 1181 | 469.92 | 33.16 | False |
| psalm | microsoft | 1181 | 1181 | 743.92 | 35.41 | False |
| psalm | nikic | 1181 | 1181 | 625.60 | 34.54 | False |
| psalm | phpactor | 1181 | 1181 | 738.72 | 35.20 | False |


## Competitive scorecard

The following are descriptive median leads between KaririCode and nikic on paired, acceptance-equivalent full-corpus lanes. See the latency table for Microsoft and Phpactor. A descriptive median lead remains unresolved as an inferential win until the paired interval clears the practical margin.

| Category | Comparable scope | Observed lead or evidence |
| --- | --- | --- |
| Plain parsing | Matching acceptance across all frozen KaririCode–nikic pairs | 9 KaririCode / 0 nikic / 0 exact ties |
| OPcache parsing | Matching acceptance across all frozen KaririCode–nikic pairs | 9 KaririCode / 0 nikic / 0 exact ties |
| Tracing JIT | Matching acceptance across all frozen KaririCode–nikic pairs | 4 KaririCode / 5 nikic / 0 exact ties |
| P95 / P99 | Per-lane distributions | See latency table. P99 exploratory |
| Throughput | Identical bytes and acceptance | Follows median latency at fixed bytes |
| Peak RSS | Per-lane process high-water | CSV and dashboard |
| Retained AST | KaririCode / nikic lifecycle | Separate AST forms and node counts |
| Large files | Exact-byte generated fixtures | No universal leader |
| Error recovery | Seeded mutants with recovery enabled | Engine policies differ |
| Positions / serialization | KaririCode / nikic lifecycle | Different position models and payload semantics |
| Grammar conformance | Acceptance and independent checks | No composite score |


## Tracing JIT and instruction counts

Speedup is OPcache P50 divided by tracing P50. Ratios across modes are descriptive.

| PHP | Corpus | KaririCode P50 ms | nikic P50 ms | KaririCode speedup | nikic speedup | Paired decision |
| --- | --- | --- | --- | --- | --- | --- |
| 8.4.28 | nikic | 51.60 | 50.29 | 1.15× | 1.52× | unresolved at 3% practical margin |
| 8.4.28 | symfony | 189.09 | 186.99 | 1.13× | 1.53× | insufficient independent rounds |
| 8.4.28 | own | 136.31 | 131.72 | 1.21× | 1.61× | insufficient independent rounds |
| 8.5.13 | nikic | 51.10 | 50.31 | 1.16× | 1.50× | insufficient independent rounds |
| 8.5.13 | symfony | 177.79 | 197.03 | 1.22× | 1.49× | insufficient independent rounds |
| 8.5.13 | own | 137.68 | 132.20 | 1.19× | 1.56× | insufficient independent rounds |
| 8.6.0 | nikic | 51.94 | 53.38 | 1.13× | 1.41× | insufficient independent rounds |
| 8.6.0 | symfony | 174.85 | 187.32 | 1.21× | 1.52× | insufficient independent rounds |
| 8.6.0 | own | 130.29 | 182.89 | 1.27× | 1.17× | insufficient independent rounds |

Instruction counts use OPcache with JIT disabled. The simulated steady instruction count cannot explain tracing latency by itself. SPEC-004 §§5.15–5.17 contains earlier matched native helper attribution for type checks, cursor span creation, immutable cloning and Pratt dispatch. Those profiles describe their recorded revisions. Their costs cannot be added to the current wall-clock measurements.

ADR-021 gate result on the local Debian build was **passed**.

| Corpus | KaririCode instructions | nikic instructions | Ratio | Locked limit |
| --- | --- | --- | --- | --- |
| nikic | 498,396,335 | 712,272,388 | 0.699727 | 0.700573 |
| symfony | 1,832,370,692 | 2,637,493,633 | 0.694739 | 0.698783 |
| own | 1,373,424,017 | 1,943,246,508 | 0.706768 | 0.708883 |

JIT diagnostic counts describe emitted compilation messages. They are neither native hardware counters nor dynamic side-exit totals.

| Engine | Side-exit exhaustion messages | Blacklisted messages | Log bytes |
| --- | --- | --- | --- |
| kariricode | 330 | 859 | 632581 |
| nikic | 0 | 161 | 775177 |

| Engine | Trace start method | Location | Abort messages |
| --- | --- | --- | --- |
| kariricode | KaririCode\Parser\Parser\Pratt\ExpressionParser::parse() | src/Parser/Pratt/ExpressionParser.php:260 | 6 |
| kariricode | KaririCode\Parser\Parser\Pratt\ExpressionParser::parse() | src/Parser/Pratt/ExpressionParser.php:303 | 6 |
| kariricode | KaririCode\Parser\Parser\Pratt\ExpressionParser::parse() | src/Parser/Pratt/ExpressionParser.php:317 | 5 |
| kariricode | KaririCode\Parser\Parser\Pratt\ExpressionParser::parse() | src/Parser/Pratt/ExpressionParser.php:414 | 3 |
| kariricode | KaririCode\Parser\AST\Decl\ParamNode::__construct() | src/AST/Decl/ParamNode.php:44 | 3 |
| kariricode | KaririCode\Parser\AST\Stmt\IfNode::__construct() | src/AST/Stmt/IfNode.php:33 | 2 |
| kariricode | KaririCode\Parser\Parser\Pratt\ExpressionParser::parse() | src/Parser/Pratt/ExpressionParser.php:294 | 2 |
| kariricode | KaririCode\Parser\Parser\Pratt\ExpressionParser::parseArrayItem() | src/Parser/Pratt/ExpressionParser.php:1164 | 2 |

Cachegrind simulations use the two-pass minus one-pass difference on the nikic corpus. The tracing difference can include changes in compiled-code coverage. These are simulations under Valgrind, with no physical cycles or IPC measurements.

| Mode | Engine | Instructions | L1i misses | L1d misses | LL misses | Branches | Branch misses |
| --- | --- | --- | --- | --- | --- | --- | --- |
| opcache | kariricode | 498,395,186 | 3,224,725 | 11,001,121 | 6,273 | 91,404,976 | 12,020,302 |
| opcache | nikic | 712,273,364 | 2,769,398 | 8,301,640 | 49 | 126,430,844 | 15,307,577 |

## Historical integrated comparison

PHP 8.4.28, nikic frozen corpus, isolated checkouts and three rotated process rounds where completed. Each cell uses the median of process quantiles.

| Mode | Revision | Processes | P50 ms | P95 ms | Peak allocated heap MiB |
| --- | --- | --- | --- | --- | --- |
| opcache | 351cb69 | 3 | 58.36 | 62.17 | 8.00 |
| opcache | 42193b8 | 3 | 58.59 | 87.91 | 8.00 |
| opcache | a0c4bd3 | 3 | 57.90 | 62.80 | 8.00 |
| opcache | 0e1428b | 3 | 58.26 | 88.58 | 8.00 |
| tracing | 351cb69 | 3 | 57.65 | 62.69 | 10.00 |
| tracing | 42193b8 | 3 | 53.03 | 57.08 | 10.00 |
| tracing | a0c4bd3 | 3 | 51.26 | 57.52 | 8.00 |
| tracing | 0e1428b | 3 | 52.51 | 56.68 | 8.00 |

`351cb69` precedes PR #191; `42193b8` includes it; `a0c4bd3` adds PR #192; `0e1428b` is post-PR #193 and the production reference. Measured change across a merge combines its changes. These processes do not isolate a private method or an individual commit.

## AST lifecycle and memory

The retained-forest experiment intentionally keeps all 268 ASTs live. Endpoint modes start in separate processes, so reading the start does not prime the end-only experiment. Parse is the first corpus pass, with input loading outside the timer. GC is explicit after release. nikic exposes offsets and lines through attributes. KaririCode materializes Position objects and reads both line and column. Node classes, counts and serialization formats differ.

| Engine | Access | Runs | Nodes | Parse ms | Traverse ms | Access ms | Serialize ms | Deserialize ms | Pretty ms | Release ms | GC ms | Wire MiB |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| kariricode | both | 3 | 33628 | 78.00 | 10.19 | 43.64 | 94.86 | 172.14 | 32.78 | 5.15 | 0.04 | 20.08 |
| kariricode | end | 3 | 33628 | 80.15 | 10.65 | 40.90 | 94.04 | 166.84 | 29.79 | 4.77 | 0.03 | 20.08 |
| kariricode | offset | 3 | 33628 | 80.50 | 10.31 | 11.22 | 99.00 | 164.70 | 30.51 | 4.36 | 0.02 | 20.08 |
| kariricode | start | 3 | 33628 | 77.54 | 10.79 | 38.88 | 90.40 | 164.42 | 29.82 | 4.78 | 0.03 | 20.08 |
| nikic | both | 3 | 43692 | 112.94 | 18.12 | 19.82 | 28.70 | 56.76 | 30.32 | 5.62 | 0.02 | 10.81 |
| nikic | end | 3 | 43692 | 102.55 | 19.11 | 20.41 | 26.94 | 56.53 | 29.68 | 5.52 | 0.02 | 10.81 |
| nikic | offset | 3 | 43692 | 101.67 | 17.47 | 20.06 | 26.80 | 56.85 | 29.91 | 5.34 | 0.02 | 10.81 |
| nikic | start | 3 | 43692 | 101.42 | 17.58 | 19.17 | 27.64 | 56.61 | 29.74 | 5.45 | 0.02 | 10.81 |

| Engine | Access | Live after parse | Live after access | Serialization peak live | Deserialization peak live | Live after release + GC |
| --- | --- | --- | --- | --- | --- | --- |
| kariricode | both | 14.85 MiB | 20.17 MiB | 49.88 MiB | 137.40 MiB | 3.05 MiB |
| kariricode | end | 14.85 MiB | 20.17 MiB | 49.88 MiB | 137.40 MiB | 3.05 MiB |
| kariricode | offset | 14.85 MiB | 14.69 MiB | 49.88 MiB | 137.40 MiB | 3.05 MiB |
| kariricode | start | 14.85 MiB | 20.17 MiB | 49.88 MiB | 137.40 MiB | 3.05 MiB |
| nikic | both | 25.75 MiB | 24.80 MiB | 35.61 MiB | 98.40 MiB | 2.14 MiB |
| nikic | end | 25.75 MiB | 24.80 MiB | 35.61 MiB | 98.40 MiB | 2.14 MiB |
| nikic | offset | 25.75 MiB | 24.80 MiB | 35.61 MiB | 98.40 MiB | 2.14 MiB |
| nikic | start | 25.75 MiB | 24.80 MiB | 35.61 MiB | 98.40 MiB | 2.14 MiB |

Live heap includes the process baseline and referenced data. The parse row still holds the input strings. Stage-local PHP highs are reset before timing. RSS is a process high-water mark and cannot be reset between stages. Retained heap after release includes runtime metadata.

Large-source retention, one first parse per checkout on the same exact 4 MiB input.

| Revision or engine | Bytes | Nodes | Parse ms | Live MiB | Peak allocated MiB | RSS MiB | Live after GC MiB |
| --- | --- | --- | --- | --- | --- | --- | --- |
| 351cb69 | 4194304 | 986893 | 4348.3 | 492.47 | 502.01 | 518.67 | 32.67 |
| 42193b8 | 4194304 | 986893 | 3411.0 | 340.95 | 348.01 | 369.05 | 16.67 |
| a0c4bd3 | 4194304 | 986893 | 3332.6 | 340.95 | 348.01 | 368.95 | 16.67 |
| current | 4194304 | 986893 | 3494.6 | 340.94 | 348.01 | 369.14 | 16.66 |
| nikic | 4194304 | 986892 | 5217.0 | 850.30 | 878.01 | 862.21 | 32.61 |

## Scaling, robustness and semantic processing

See the evidence bundle for the exact-byte fixtures, per-file hashes and parse failures. Generated sources are diagnostic scenarios. They are separate from production corpora.

| Engine | Fixture | Bytes or token count | P50 ms | Peak allocated MiB | Accepted |
| --- | --- | --- | --- | --- | --- |
| kariricode | echo | 1,024 | 0.21 | 4.0 | 1 |
| kariricode | echo | 4,096 | 0.84 | 4.0 | 1 |
| kariricode | echo | 16,384 | 3.49 | 6.0 | 1 |
| kariricode | echo | 65,535 | 52.20 | 14.0 | 1 |
| kariricode | echo | 65,536 | 51.75 | 14.0 | 1 |
| kariricode | echo | 65,537 | 48.87 | 8.0 | 1 |
| kariricode | echo | 262,144 | 211.97 | 24.0 | 1 |
| kariricode | echo | 1,048,576 | 852.83 | 88.0 | 1 |
| kariricode | echo | 4,194,304 | 3473.52 | 352.0 | 1 |
| kariricode | echo | 8,388,608 | 7121.14 | 700.0 | 1 |
| kariricode | interpolation | 1,024 | 0.83 | 4.0 | 1 |
| kariricode | interpolation | 4,096 | 3.67 | 4.0 | 1 |
| kariricode | interpolation | 16,384 | 20.85 | 6.0 | 1 |
| kariricode | interpolation | 65,535 | 203.06 | 14.0 | 1 |
| kariricode | interpolation | 65,536 | 204.00 | 14.0 | 1 |
| kariricode | interpolation | 65,537 | 62.30 | 10.0 | 1 |
| kariricode | interpolation | 262,144 | 277.88 | 32.0 | 1 |
| kariricode | interpolation | 1,048,576 | 1137.80 | 122.0 | 1 |
| kariricode | interpolation | 4,194,304 | 4417.76 | 480.0 | 1 |
| kariricode | malformed | 1,024 | 0.40 | 4.0 | 0 |
| kariricode | malformed | 4,096 | 1.63 | 4.0 | 0 |
| kariricode | malformed | 16,384 | 6.62 | 6.0 | 0 |
| kariricode | malformed | 65,535 | 72.47 | 18.0 | 0 |
| kariricode | malformed | 65,536 | 67.38 | 18.0 | 0 |
| kariricode | malformed | 65,537 | 66.40 | 10.0 | 0 |
| kariricode | malformed | 262,144 | 285.19 | 36.0 | 0 |
| kariricode | tokens | 16,383 | 9.54 | 10.0 | 1 |
| kariricode | tokens | 16,384 | 9.15 | 10.0 | 1 |
| kariricode | tokens | 16,385 | 36.74 | 10.0 | 1 |
| nikic | echo | 1,024 | 0.31 | 6.0 | 1 |
| nikic | echo | 4,096 | 1.28 | 6.0 | 1 |
| nikic | echo | 16,384 | 5.09 | 6.0 | 1 |
| nikic | echo | 65,535 | 23.02 | 16.0 | 1 |
| nikic | echo | 65,536 | 23.19 | 16.0 | 1 |
| nikic | echo | 65,537 | 23.54 | 16.0 | 1 |
| nikic | echo | 262,144 | 116.55 | 60.0 | 1 |
| nikic | echo | 1,048,576 | 584.02 | 226.0 | 1 |
| nikic | echo | 4,194,304 | 2771.10 | 894.0 | 1 |
| nikic | interpolation | 1,024 | 0.28 | 6.0 | 1 |
| nikic | interpolation | 4,096 | 1.20 | 6.0 | 1 |
| nikic | interpolation | 16,384 | 4.73 | 6.0 | 1 |
| nikic | interpolation | 65,535 | 21.20 | 16.0 | 1 |
| nikic | interpolation | 65,536 | 21.60 | 16.0 | 1 |
| nikic | interpolation | 65,537 | 21.27 | 16.0 | 1 |
| nikic | interpolation | 262,144 | 108.98 | 52.0 | 1 |
| nikic | interpolation | 1,048,576 | 548.95 | 198.0 | 1 |
| nikic | interpolation | 4,194,304 | 2594.26 | 788.0 | 1 |
| nikic | malformed | 1,024 | 0.05 | 6.0 | 0 |
| nikic | malformed | 4,096 | 0.16 | 6.0 | 0 |
| nikic | malformed | 16,384 | 0.63 | 6.0 | 0 |
| nikic | malformed | 65,535 | 2.59 | 10.0 | 0 |
| nikic | malformed | 65,536 | 4.86 | 10.0 | 0 |
| nikic | malformed | 65,537 | 2.65 | 10.0 | 0 |
| nikic | malformed | 262,144 | 13.44 | 32.0 | 0 |
| nikic | tokens | 16,383 | 10.56 | 6.0 | 1 |
| nikic | tokens | 16,384 | 16.60 | 6.0 | 1 |
| nikic | tokens | 16,385 | 10.73 | 6.0 | 1 |

Local growth exponents use the last completed adjacent measured sizes for a shape of at least 256 KiB. Threshold-crossing intervals and rejected inputs are identified separately.

| Engine | Shape | Byte interval | Local exponent |
| --- | --- | --- | --- |
| kariricode | echo | 4,194,304–8,388,608 | 1.04 |
| kariricode | interpolation | 1,048,576–4,194,304 | 0.98 |
| nikic | echo | 1,048,576–4,194,304 | 1.12 |
| nikic | interpolation | 1,048,576–4,194,304 | 1.12 |

The first lifecycle attempt had a nikic namespace-resolution error in the audit driver. The fixed driver was rerun for both engines with rotated ordering. The evidence retains the earlier attempt separately.

| Failed or limited run | Exit | Evidence |
| --- | --- | --- |
| cachegrind/tracing-kariricode-1 | 143 | ==58688== Cachegrind, a high-precision tracing profiler ==58688== Copyright (C) 2002-2024, and GNU GPL'd, by Nicholas Nethercote et al. ==58688== Using Valgrind-3.24.0 and LibVEX; rerun with -h for copyright info ==58688== Command: /tmp/parser-tools/php-8.4/usr/bin/php8.4 -d memory_limit=1G -d opcac |
| quality/inheritance.log | 255 | See the output and stderr in the evidence package |
| scaling/kariricode-echo-16777216.json | 255 | See the output and stderr in the evidence package |
| scaling/nikic-echo-16777216.json | 255 | See the output and stderr in the evidence package |
| scaling/nikic-echo-8388608.json | 255 | See the output and stderr in the evidence package |

| Mode | P50 ms | Tokens when counted | Files |
| --- | --- | --- | --- |
| cursor | 94.93 | 60000 | 268 |
| lex | 66.19 | 60000 | 268 |
| semantic | 109.20 | None | 268 |
| syntax | 58.05 | None | 268 |
| warm-cache | 0.31 | None | 268 |

| Semantic instrumented pass | P50 ms |
| --- | --- |
| Lex | 16.037 |
| Parse | 44.227 |
| Bind | 9.579 |
| TypeCheck | 32.806 |
| Residual | 5.085 |

The isolated cyclic data-flow scenario measured 3.81 ms median per ten iterations.

| Inheritance scenario | Samples | Median ms | Last output |
| --- | --- | --- | --- |
| 10 | 3 | 0.460481 | {"errors":false,"bytes":635,"passes":{"Lex":0.037416,"Parse":0.105809,"Bind":0.022203,"TypeCheck":0.18638}} |
| 50 | 3 | 1.392932 | {"errors":false,"bytes":3354,"passes":{"Lex":0.161082,"Parse":0.422514,"Bind":0.09358,"TypeCheck":0.684218}} |
| 100 | 3 | 22.167784 | {"errors":false,"bytes":6754,"passes":{"Lex":0.472891,"Parse":1.488556,"Bind":0.383756,"TypeCheck":2.478473}} |
| 250 | 3 | 8.039956 | {"errors":false,"bytes":17553,"passes":{"Lex":0.694964,"Parse":2.051311,"Bind":0.473521,"TypeCheck":4.609483}} |
| 500 | 3 | 21.570317 | {"errors":false,"bytes":35553,"passes":{"Lex":1.536538,"Parse":4.340669,"Bind":1.064739,"TypeCheck":13.225654}} |
| 1000 | 3 | 94.308684 | {"errors":false,"bytes":71553,"passes":{"Lex":23.08510999999969,"Parse":22.617481000000307,"Bind":2.73031,"TypeCheck":42.866932}} |

| Inheritance-empty scenario | Samples | Median ms | Last output |
| --- | --- | --- | --- |
| 10 | 3 | 0.295844 | {"errors":false,"bytes":284,"passes":{"Lex":0.021633,"Parse":0.050776,"Bind":0.011347,"TypeCheck":0.080551}} |
| 50 | 3 | 0.549634 | {"errors":false,"bytes":1363,"passes":{"Lex":0.054362,"Parse":0.136554,"Bind":0.032589,"TypeCheck":0.308523}} |
| 100 | 3 | 1.038888 | {"errors":false,"bytes":2713,"passes":{"Lex":0.100501,"Parse":0.260501,"Bind":0.062053,"TypeCheck":0.577996}} |
| 250 | 3 | 2.571615 | {"errors":false,"bytes":7062,"passes":{"Lex":0.261212,"Parse":0.629704,"Bind":0.152148,"TypeCheck":1.440619}} |
| 500 | 3 | 8.384699 | {"errors":false,"bytes":14312,"passes":{"Lex":0.850636,"Parse":1.979017,"Bind":0.592188,"TypeCheck":4.790922}} |
| 1000 | 3 | 17.291050 | {"errors":false,"bytes":28812,"passes":{"Lex":1.715161,"Parse":4.004242,"Bind":1.202503,"TypeCheck":9.951469}} |

| Inheritance-wide scenario | Samples | Median ms | Last output |
| --- | --- | --- | --- |
| 10 | 3 | 0.383185 | {"errors":false,"bytes":635,"passes":{"Lex":0.03337,"Parse":0.105127,"Bind":0.022273,"TypeCheck":0.165969}} |
| 50 | 3 | 1.429413 | {"errors":false,"bytes":3315,"passes":{"Lex":0.139259,"Parse":0.418037,"Bind":0.090486,"TypeCheck":0.649514}} |
| 100 | 3 | 2.701110 | {"errors":false,"bytes":6665,"passes":{"Lex":0.291387,"Parse":0.842142,"Bind":0.181362,"TypeCheck":1.26767}} |
| 250 | 3 | 6.708637 | {"errors":false,"bytes":17165,"passes":{"Lex":0.706219,"Parse":2.08819,"Bind":0.465738,"TypeCheck":3.233127}} |
| 500 | 3 | 14.220467 | {"errors":false,"bytes":34665,"passes":{"Lex":1.617615,"Parse":4.458083,"Bind":1.06125,"TypeCheck":6.478241}} |
| 1000 | 3 | 63.350698 | {"errors":false,"bytes":69665,"passes":{"Lex":23.46471299999987,"Parse":23.369445000000134,"Bind":3.100207,"TypeCheck":15.835098}} |

| Controls scenario | Samples | Median ms | Last output |
| --- | --- | --- | --- |
| unbudgeted | 20 | 1.345553 | {"ast":true,"errors":false,"codes":[]} |
| budgeted | 20 | 7.088256 | {"ast":true,"errors":false,"codes":[]} |
| cancellation | 20 | 0.002914 | {"ast":false,"errors":true,"codes":[9626]} |
| token_limit | 20 | 0.041628 | {"ast":false,"errors":true,"codes":[9626]} |
| node_limit | 20 | 0.060466 | {"ast":false,"errors":true,"codes":[9626]} |
| recursion_limit | 20 | 0.029339 | {"ast":false,"errors":true,"codes":[9626]} |
| deadline | 20 | 0.003005 | {"ast":false,"errors":true,"codes":[9626]} |
| reuse_after_limits | 20 | 1.371347 | {"ast":true,"errors":false,"codes":[]} |

| Cache scenario | Samples | Median ms | Last output |
| --- | --- | --- | --- |
| cold_then_warm_parse | 101 | 0.001172 | true |
| changed_source_parse | 101 | 0.009765 | true |
| insert | 1 | 0.000541 | null |
| get_hit | 101 | 0.000160 | true |
| get_miss | 101 | 0.000130 | true |
| insert_eviction | 101 | 0.000301 | null |

| External scenario | Samples | Median ms | Last output |
| --- | --- | --- | --- |
| hash_and_external_miss_1024 | 20 | 0.001231 | true |
| hash_and_external_miss_65536 | 20 | 0.041537 | true |
| hash_and_external_miss_1048575 | 20 | 0.703249 | true |
| hash_and_external_miss_1048576 | 20 | 0.684467 | true |
| hash_and_external_miss_1048577 | 20 | 0.664442 | true |
| hash_and_external_miss_4194304 | 20 | 2.703803 | true |
| serialize_and_store | 20 | 0.004642 | null |
| external_hit_and_decode | 20 | 0.006320 | true |

| Worker scenario | Samples | Median ms | Last output |
| --- | --- | --- | --- |
| 1000 | 1 | 12.067845 | 0.71 → 0.71 MiB live |
| 10000 | 1 | 89.698268 | 0.72 → 0.73 MiB live |
| 100000 | 1 | 919.587847 | 0.73 → 0.88 MiB live |

Recovery explicitly enables nikic’s Collecting handler. KaririCode uses the default error budget. Both produce engine-specific diagnostics and partial ASTs. Latency depends on output produced under each policy.

| Engine | Fixture | Bytes | AST | Diagnostics | Median ms |
| --- | --- | --- | --- | --- | --- |
| kariricode | missing_delimiter | 65 | True | 1 | 0.0250 |
| kariricode | unclosed_interpolation | 6012 | True | 200 | 13.7870 |
| kariricode | invalid_character | 23 | True | 3 | 0.0432 |
| kariricode | invalid_comment | 27 | True | 1 | 0.0298 |
| kariricode | truncated | 34 | True | 2 | 0.0159 |
| kariricode | dense_malformed_1k | 996 | True | 90 | 0.4318 |
| kariricode | dense_malformed_16k | 16385 | True | 801 | 7.1952 |
| nikic | missing_delimiter | 65 | True | 1 | 0.0297 |
| nikic | unclosed_interpolation | 6012 | False | 1 | 5.2300 |
| nikic | invalid_character | 23 | True | 1 | 0.0116 |
| nikic | invalid_comment | 27 | True | 1 | 0.0113 |
| nikic | truncated | 34 | False | 1 | 0.0222 |
| nikic | dense_malformed_1k | 996 | True | 90 | 0.5479 |
| nikic | dense_malformed_16k | 16385 | True | 1489 | 8.6399 |

Native references are separate from the pure-PHP ranking. The tokenizer returns tokens, php-ast delegates AST construction to Zend, and Tree-sitter produces a concrete syntax tree with error nodes. Tree-sitter receives no previous tree in this measurement.

| Native operation | Median ms | Last result or clean trees |
| --- | --- | --- |
| tree-sitter-nikic | 44.97 | 268/268 clean trees |
| tree-sitter-own | 124.89 | 302/308 clean trees |
| tree-sitter-symfony | 186.51 | 360/360 clean trees |
| zend_tokenizer | 5.91 | 94206 |
| php_ast | 7.72 | 268 |

## Quality evidence

| Executed check | Exit |
| --- | --- |
| complexity.log | 0 |
| conformance.log | 0 |
| differential-nikic.log | 0 |
| differential-own.log | 0 |
| differential-symfony.log | 0 |
| fuzz.log | 0 |
| inheritance-php86.log | 0 |
| inheritance.log | 255 |
| mutation-pr193.log | 0 |
| php86-conformance.json | 0 |
| phpstan.log | 0 |
| phpunit.log | 0 |
| psalm.log | 0 |
| recovery.log | 0 |
| roundtrip-nikic.log | 0 |
| roundtrip-own.log | 0 |
| roundtrip-symfony.log | 0 |
| style.log | 0 |

The production PR #193 selective result (17 of 17 killed) concerns its changed lines. It cannot be used as a full-library mutation score for this audit.
