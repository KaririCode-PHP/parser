# Comparison Examples — Edition 1.0

Runnable PHP 8.4–8.6 programs backing the tables, profiles, and architectural
decisions of *Evidence-Driven Performance Engineering*, **Edition 1.0**
(covering `PR #141` through `PR #198` and `SPEC-004 §5.1–§5.30`).

| File | Chapter | What it demonstrates |
|---|---|---|
| [`01-enum-dispatch.php`](01-enum-dispatch.php) | Ch. 2 / Ch. 3 | `match ($enum)` vs `match ($enum->name)` vs `CONST[$enum->name]` |
| [`02-objects-vs-columns.php`](02-objects-vs-columns.php) | Ch. 3 | AoS (`Token` + `Span` + 2 `Position` objects) vs columnar SoA arrays |
| [`03-spans-on-demand.php`](03-spans-on-demand.php) | Ch. 3 / Ch. 5 | Eager per-token `Position` allocation vs lazy on-demand caching |
| [`04-named-arguments.php`](04-named-arguments.php) | Ch. 2 / Ch. 6 | Positional vs named arguments in hot constructors |
| [`05-method-vs-column.php`](05-method-vs-column.php) | Ch. 3 / Ch. 6 | `$cursor->kind()` vs `??` (`ZEND_COALESCE`) vs `isset() ? :` (`ADR-022`) |
| [`06-lookup-sets.php`](06-lookup-sets.php) | Ch. 3 | `in_array()` vs `isset(CONST[$name])` vs `match ($name)` |
| [`07-engine-tokenizer.php`](07-engine-tokenizer.php) | Ch. 3 | `PhpLexer` vs `PhpToken::tokenize()` vs `NativeTokenStream::columns()` (needs repo checkout) |
| [`08-steady-state-instructions.sh`](08-steady-state-instructions.sh) | Ch. 1 / Ch. 6 | Deterministic steady-state `Ir` under Valgrind Cachegrind (`--mode=plain\|opcache\|tracing`) |
| [`09-cow-array-object-separation.php`](09-cow-array-object-separation.php) | Ch. 4 | Quadratic CoW `zend_array_dup()` on `$arr[$i]->pos = ...` vs `$c = $arr[$i]; $c->pos = ...` (`PR #195`) |
| [`10-coalesce-vs-isset-jit.php`](10-coalesce-vs-isset-jit.php) | Ch. 6 | `??` + `min()`/`max()` vs `isset() ? :` + inline ternary under Tracing JIT (`ADR-022` / `PR #197`) |
| [`11-finally-and-hooks-in-loops.php`](11-finally-and-hooks-in-loops.php) | Ch. 6 | `try/finally` (`FAST_CALL`) and PHP 8.4 property hooks in hot loops vs `try/catch` and hoisting |
| [`12-megamorphic-dispatch-vs-context.php`](12-megamorphic-dispatch-vs-context.php) | Ch. 6 / Ch. 8 | Polymorphic `$node->span()` vs `parent::__construct()` (`ANTI-14`) vs monomorphic `$cursor->spanAfter()` (rejected candidate; identity counterexample) |
| [`13-zend-mm-bin-cliffs-and-bitpacking.php`](13-zend-mm-bin-cliffs-and-bitpacking.php) | Ch. 5 | Zend MM `160 B` vs `128 B` bin cliff (6 vs 5 props) + 63-bit coordinate packing (`ADR-020` / `PR #191`) |
| [`14-c-simd-scanners-vs-php-loops.php`](14-c-simd-scanners-vs-php-loops.php) | Ch. 4 | Byte-by-byte PHP loops & `explode("\n")` vs native `strcspn`, `strpos`+`strspn`, and `!str_contains()` PCRE guards |
| [`15-fifo-vs-lifo-diamond-worklist.php`](15-fifo-vs-lifo-diamond-worklist.php) | Ch. 4 | Sequential diamond CFG worklist: LIFO `array_pop()` ($O(D^2)$) vs FIFO `$head++` ($O(D)$) |
| [`16-tracing-jit-cachegrind-and-debug.sh`](16-tracing-jit-cachegrind-and-debug.sh) | Ch. 6 / Ch. 8 | Exploratory `opcache.jit_debug=0x3b000` forensic summary + dual OPcache vs Tracing JIT Cachegrind (`ANTI-15`) |

## Harness (`bench.php`)

The teaching harness checks the actual execution mode in every worker. JIT runs use fresh processes automatically; `--isolated` requests the same behavior in other modes. Order rotates by round. Set `EBOOK_SAMPLES=/path/to/samples.json` to retain raw ns/op, and `EBOOK_ROUNDS` / `EBOOK_TARGET_SECONDS` to control duration. The reported nearest-rank P50/P95/P99 and seeded paired bootstrap interval (5,000 resamples, median of ratios) are exploratory; fewer than 10 rounds suppress the interval. Small-sample P99 is effectively a maximum. Compare only semantically matched variants (examples 11 and 14 contain separate pairs); the displayed ratio uses the first row as a descriptive reference, not a cross-task speedup. Affinity is optional and not exclusive-core certification. The official project performance gates are separate.

The smoke runner tests plain, OPcache and active Tracing JIT. Full mode requires a complete checkout, dependencies and Valgrind; `EBOOK_STANDALONE_ONLY=1` reports an explicitly partial result. No benchmark claim follows from smoke execution. The native tokenizer example reports time per file, not per equivalent token or AST. Example 12 includes a negative identity/serialization counterexample. Example 15 validates both fixed points and visit counts.

## Running

```bash
# Plain PHP (baseline, no OPcache)
taskset -c 0 php -d opcache.enable_cli=0 01-enum-dispatch.php

# OPcache without JIT
taskset -c 0 php -d opcache.enable_cli=1 -d opcache.jit=off 09-cow-array-object-separation.php

# Tracing JIT (ALWAYS pass --isolated to prevent cross-variant trace contamination!)
taskset -c 0 php -d opcache.enable_cli=1 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M \
  12-megamorphic-dispatch-vs-context.php --isolated

# Exploratory adjacent-pass instruction differences (OPcache & Tracing JIT)
./08-steady-state-instructions.sh --mode=opcache /path/to/parser /path/to/corpus
./16-tracing-jit-cachegrind-and-debug.sh /path/to/parser /path/to/corpus

# Verify all examples lint and execute cleanly
./smoke-test.sh php /path/to/parser
```

See [References](../REFERENCES.md) for source provenance and evidence classification.
