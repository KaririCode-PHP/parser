# Chapter 4 — Hidden Algorithmic Cliffs & Copy-on-Write Traps

> **Core thesis:** Micro-optimizing a 5% hot path cannot compete with discovering an accidental $O(N^2)$ or repeated propagation trap hidden behind clean, idiomatic PHP syntax.

---

## 4.1 Quadratic Copy-on-Write Separation (`PR #195` / `KC-PERF-001`)

One of the subtlest performance bugs in PHP occurs when mutating an **object property** through an element of a **pass-by-value array**:

```php
// illustrative: two versions of one function, side by side
// BEFORE (O(N) separation per call; O(N^2) across O(N) calls): $native has refcount >= 2 (shared with caller)
function skip(array $native, int $i, int $last): void
{
    for ($k = $i; $k < $last;) {
        $native[++$k]->id = \T_WHITESPACE;
    }
}

// AFTER (linear total skipped tokens): read object handle first via ZEND_FETCH_DIM_R
function skip(array $native, int $i, int $last): void
{
    for ($k = $i; $k < $last;) {
        $token = $native[++$k];
        $token->id = \T_WHITESPACE;
    }
}
```

```mermaid
sequenceDiagram
    participant Caller
    participant Skip as skip(array $native)
    participant Zend as Zend Engine

    rect rgb(255, 235, 235)
        Note over Caller,Zend: BEFORE — $native[$i]->id = T_WHITESPACE
        Caller->>Skip: pass $native (refcount = 2)
        Skip->>Zend: ZEND_FETCH_DIM_W($native, $i)
        Zend->>Zend: refcount > 1 -> zend_array_dup() copies ALL N buckets!
        Zend-->>Skip: mutates object on duplicated array, then frees copy on return
    end

    rect rgb(230, 250, 235)
        Note over Caller,Zend: AFTER (PR #195) — $t = $native[$i]; $t->id = T_WHITESPACE
        Caller->>Skip: pass $native (refcount = 2)
        Skip->>Zend: ZEND_FETCH_DIM_R($native, $i)
        Zend-->>Skip: returns object handle with ZERO array duplication
        Skip->>Zend: ZEND_ASSIGN_OBJ($t, 'id', T_WHITESPACE)
    end
```

Reproduce the isolated mechanism with [`examples/09-cow-array-object-separation.php`](../examples/09-cow-array-object-separation.php). The [historical post-195 focused model](../../benchmarks/competitive-audit/POST-195-REEXECUTION.md) records 48 author-reported independent processes on PHP 8.4.24; at 64 KiB, the interpolation medians were 570.6622 → 0.4958 ms and heredoc 636.0772 → 0.3968 ms. The underlying raw records are unavailable in that branch: these are isolated loop timings, not full-parser speedups. The [official instruction-gate evidence](../../benchmarks/competitive-audit/POST-195-INSTRUCTION-GATE.md) records a separate before/after CI comparison, not a paired causal estimate.

---

## 4.2 Quadratic Comment Remapping (`rekeyed()`, `253×` Faster)

In `NativeTokenStream::rekeyed()` (`SPEC-004 §5.17`), remapping comment row indices after merging namespace-name tokens called `array_filter($dropped, fn($gone) => $gone < $row)` inside `foreach ($comments as $row => $list)` — $O(C \times D)$:

- **Trigger:** Dense comments interleaved with adjacent namespace names (`/*c*/a\ `).
- **Observed scaling:** `4,033.7 ms` at $N = 7{,}500$ (empirical exponent **`1.99`**).
- **Fix:** Merge name tokens in place (`array_pop` + append to previous column row), eliminating `$dropped` and `rekeyed()` completely: **`4,033.7 → 15.96 ms` (`253×`)**, verified with `0` diffs against `PhpLexer`.

---

## 4.3 Native String Scanners vs PHP Byte Loops (`146×` & `149×` Peak RAM)

Inspecting `PhpLexer` and `LiteralRules::indentation()` revealed two massive text-scanning cliffs:

1. **Nested interpolation (`PhpLexer` byte-by-byte scanning + unconditional `preg_replace_callback`):**
   - At depth $D = 40$ with a 32 KiB inner string payload, PHP byte loops took **`984.8 ms`**.
   - Replacing byte-by-byte runs with unbudgeted `strcspn()` + `substr_count()` bulk runs and guarding `StringInterpolation::decode()` with `!str_contains($raw, '\\')` dropped latency to **`6.74 ms` (`146×`)**, verified across `63` structured + `1,000` randomized byte-level lexer fuzz tests (`0` diffs).
2. **Heredoc indentation (`LiteralRules::indentation()`):**
   - `explode("\n", substr(...))` allocated a full array of line strings: `97.44 ms` and **`+10.43 MiB`** peak allocation delta on a 4 MiB heredoc.
   - Offset-based `strpos()` + `strspn()` scanning dropped this to **`32.56 ms` (`3.0×`)** and **`0.07 MiB` peak delta (`149×` less peak allocation)**.

Reproduce both with [`examples/14-c-simd-scanners-vs-php-loops.php`](../examples/14-c-simd-scanners-vs-php-loops.php).

---

## 4.4 Graph & Semantic Scalability (`10.1×`, `5.4×`, `3.39×`)

| Component | Bottleneck | Fix | Measured Gain |
|---|---|---|---|
| `DataFlowWorklist::take()` | LIFO `array_pop()` caused repeated re-evaluation on sequential CFG diamonds | FIFO queue with $O(1)$ `$head++` cursor (never `array_shift()`!) | **`21.1 → 2.1 ms` at $D=14$ (`10.1×`)** — see [`15-fifo-vs-lifo-diamond-worklist.php`](../examples/15-fifo-vs-lifo-diamond-worklist.php) |
| `EscapeState::mayEscape()` | Built full `escapedRegions()` set + `ksort()` (including traversal and sorting) just to answer a boolean predicate | Early-exit key DFS stopping at first escaping region | **`79.9 → 14.8 ms` at $K=400$ (`5.4×`)**, `0/53,630` mismatches across 2,000 random graphs |
| `CompileTimeLinker` / `Inheritance` / `Variance` | $O(\text{parent})$ scans per class, 3 closures per `specialSubtype()`, copying inherited tables on empty subclasses | $O(1)$ `canEarlyBind()`, bitmask guards without closures, CoW table sharing for empty children (`PR #192 §5.26`) | **`302.2 → 89.2 ms` at 1,000 classes (`3.39×`)**, `0/321` + `469/469` Zend oracle diffs |
| `AstCache` external key | `hash('sha224', $prefix . $source)` copied multi-MiB strings | Streaming `hash_init()` + `hash_update()` above 1 MiB threshold (`PR #192 §5.24`) | Zero $O(N)$ temporary string copy on large sources |

The teaching diamond fixture has visit counts LIFO `(3D² + 5D + 2)/2`, FIFO `3D + 1` (D=4,8,12,14: 35/13,117/25,247/37,330/43). It checks identical final states; it illustrates quadratic versus linear visits, not exponential complexity or universal FIFO superiority. Transfer functions, lattice height and graph ordering determine convergence [R9]. Historical production timings above are not measurements of the toy. CoW behavior is implementation-specific and assumes repeated shared-array calls [R10, E4]. Native scanning is not evidence of SIMD; verify machine code before making that attribution.

Sources: [References R9–R10, E4](../REFERENCES.md).
