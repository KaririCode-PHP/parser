# Comparison examples — Edition 0.3

Runnable PHP 8.4 programs behind the micro-benchmark tables of
*Evidence-Driven Performance Engineering*, edition 0.3. Each one times the
"before" and "after" shape of one strategy from the KaririCode Parser round of
PR #145, with no dependency except where noted.

| File | Strategy | What it compares |
|---|---|---|
| `01-enum-dispatch.php` | 3 | `match` over enum cases vs. `match` over `->name` vs. a table keyed by name |
| `02-objects-vs-columns.php` | 2 | one `Token` + `Span` + 2 `Position` objects per token vs. four column appends |
| `03-spans-on-demand.php` | 2 | a `Position` for every token vs. on demand, cached per token index |
| `04-named-arguments.php` | gates | positional vs. named constructor arguments |
| `05-method-vs-column.php` | 4 | `$cursor->kind()` vs. `$cursor->kinds[$pos] ?? $cursor->kind()` |
| `06-lookup-sets.php` | 3 | `in_array()` vs. `isset(CONST[$name])` vs. `match` for a small set |
| `07-engine-tokenizer.php` | 1 | `PhpLexer` vs. `PhpToken::tokenize()` vs. `NativeTokenStream::columns()` (needs a parser checkout) |
| `08-steady-state-instructions.*` | method | instructions per steady-state parse pass under Valgrind Cachegrind (needs a parser checkout) |

`bench.php` is the shared harness: it calibrates each variant to about 50 ms,
runs 15 interleaved rounds in rotating order and prints the minimum and the
median in nanoseconds per operation.

## Running

Pin the process to one core and disable OPcache to compare with the book:

```bash
taskset -c 1 php -d opcache.enable_cli=0 01-enum-dispatch.php
taskset -c 1 php -d opcache.enable_cli=0 02-objects-vs-columns.php /path/to/some/file.php
taskset -c 1 php -d opcache.enable_cli=0 07-engine-tokenizer.php /path/to/parser [file.php]
./08-steady-state-instructions.sh /path/to/parser /path/to/corpus [/path/to/corpus ...]
```

The book's numbers come from PHP 8.4.28 (NTS, no OPcache, no JIT) on a
2-vCPU virtual machine, process pinned to core 1, on 2026-12-02. Expect
different absolute times on other hosts; the ratios are what the book compares,
and repeated runs moved them by a few points.
