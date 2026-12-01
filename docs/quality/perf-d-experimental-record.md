# PERF-D.1 / PERF-D.2 experimental record

Baseline: [10bf2afb](https://github.com/KaririCode-PHP/parser/commit/10bf2afb039e7a3206b5c5e1c8b34e23f174ffd9). [Frozen baseline](https://github.com/KaririCode-PHP/parser/actions/runs/46743089245).

## D.1 — decision: reject materialized arena
[Experiment](https://github.com/KaririCode-PHP/parser/actions/runs/46743707597): 517 restricted expressions, five unsupported cases, serialized AST identity against Pratt. Median paired latency regressions: PHP 8.4 21.92%, PHP 8.5 20.51%. Compact-only representation is not equivalent to the public AST. Keep the direct object builder in production. Revisit only if consumers can operate directly on compact IDs. The experimental code-style failure was whitespace, not a production failure; fix independently.

## D.2 — offset-only position resolution
Evaluate a per-source newline index over real token offsets. Verify exact serialized Span against the original lexer, including malformed and mixed PHP/HTML, CRLF, bare CR, UTF-8 and EOF. Measure eager and full lazy materialization with balanced independent process ordering. Sparse materialization is diagnostic only and cannot be compared as an equivalent result. This is not a parser integration or an AST allocation benchmark: inputs are already lexed and shared fixture allocation affects RSS. Do not change Position, Span, token or AST contracts. No production promotion without exact full pipeline A/B and existing quality gates.

## D.2 — measured decision: reject full offset reconstruction
[Run 46748333256](https://github.com/KaririCode-PHP/parser/actions/runs/46748333256) passed on both hosts. Own corpus plus fixtures: 282 inputs, 130124 spans, identical serialized position digest across hosts; external identity checks also passed. Median P50 eager/full/sparse: PHP 8.4 48.31/115.78/17.33 ms; PHP 8.5 58.27/151.07/22.65 ms. Median paired full-materialization regressions: 140.19% and 158.42%. Sparse materialized 13140 spans and is not equivalent output. Reject binary-search reconstruction for the full public AST. This is a prelexed microbenchmark, not full-parser timing. Preserve production contracts. Next: generated parser dispatch (PERF-F), measuring full parser on the frozen baseline; do not infer a speedup from isolated dispatch alone.
