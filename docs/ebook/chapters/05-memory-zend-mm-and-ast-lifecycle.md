# Chapter 5 — Memory Architecture, Zend MM Bins & the 12-Stage AST Lifecycle

> **Core thesis:** Reducing parse-time memory is only half the engineering story — you must measure all 12 lifecycle stages to prove you actually reduced retained memory rather than merely deferring allocations onto consumers or breaking native equality and serialization.

---

## 5.1 Anatomy of a 4 MiB Parse (`494.05 MiB` Baseline)

Parsing a 4 MiB repeated-echo fixture (`246,723` statements, `1,233,617` tokens) on the streaming path retained:

| Retained Category | Object Count | Estimated Shallow Live Heap |
|---|---:|---:|
| AST nodes | `986,893` | `105.4 MiB` |
| `Span` objects | `986,893` | **`150.6 MiB`** |
| `Position` objects | `1,480,338` | **`135.5 MiB`** |
| Total peak live PHP heap | — | **`494.05 MiB`** (lexer-only peaked at `8.0 MiB`!) |

Over **58% of retained AST memory (`286.1 MiB`)** lived exclusively inside `Span` and `Position` metadata!

---

## 5.2 Zend MM Size-Class Bin Alignment (`160 B → 128 B`)

In the studied 64-bit Zend Engine build, the modeled object header contribution is `40` bytes (`sizeof(zend_object) - sizeof(zval)` + alignment) and each declared property occupies one `16`-byte `zval` slot:

$$\text{object\_size}(P) = 40 + 16 \cdot P \text{ bytes}$$

The studied Zend MM allocator uses size-class bins (`..., 96, 112, 128, 160, 192, 224, 256` bytes):

- **6 properties:** $40 + 6 \times 16 = 136\text{ B}$ → rounded up to the **`160 B` bin** (`24 B` wasted per object!).
- **5 properties:** $40 + 5 \times 16 = 120\text{ B}$ → fits inside the **`128 B` bin** (**−32 B per `Span`!**).

Removing `Span::$blank` dropped `Span` from 6 properties to 5 properties, saving `32 B × 986,893 = ~30.1 MiB` on a single 4 MiB parse — subject to the tested observable contracts. The size formula is an environment-specific model, not a PHP language guarantee.

---

## 5.3 63-Bit Packed Coordinates & Lazy `Position` Materialization (`ADR-020`, `PR #191`)

Instead of allocating two `Position` objects (`start`, `end`) for every streaming `Span`, `Span::pack()` packs four coordinates into a single non-negative 63-bit integer stored inside `Span::$lines` (`SourceLines|int|bool|null`):

```text
Bit:  62          42 41        28 27         14 13          0
     +--------------+------------+-------------+-------------+
     |  startLine   |  startCol  |  deltaLine  |   endCol    |
     |   (21 bits)  |  (14 bits) |  (14 bits)  |  (14 bits)  |
     |  max 2,097,151| max 16,383|  max 16,383 |  max 16,383 |
     +--------------+------------+-------------+-------------+
```

- When any coordinate exceeds its field width or on 32-bit PHP (`PHP_INT_SIZE < 8`), `Span::pack()` returns `null` and falls back seamlessly to eager `Position` objects.
- `Span::merge()` can merge two compatible packed spans directly (`mergePacked()`), avoiding Position allocation on that branch; fallback paths can allocate.
- `Span::translateFrom()` (`PR #192 §5.20`) translates relative fragment coordinates directly during string interpolation without materializing relative endpoints.
- **Result on the 4 MiB SPEC-004 fixture:** Peak live heap fell from **`494.05 MiB → 342.56 MiB` (−151.49 MiB / −30.7%)**; allocated peak fell from `506.01 → 350.01 MiB`.
- **Generator teardown (`P2.2`):** Clearing `$source`, `$bag`, `$comments`, and `$checkpointSpan` inside `PhpLexer::tokens()` and `fragment()` `finally` blocks immediately frees the `4.01 MiB` input string upon caller `unset($source)` (`342.56 → 338.55 MiB`).

Reproduce both effects with [`examples/13-zend-mm-bin-cliffs-and-bitpacking.php`](../examples/13-zend-mm-bin-cliffs-and-bitpacking.php).

---

## 5.4 The 12-Stage AST Lifecycle & Subtle Contract Traps (`§5.18–§5.24`)

A lazy representation must be audited across **all 12 lifecycle stages**:
1. Parse → 2. Retain AST → 3. Traverse all nodes → 4. Read offsets only → 5. Materialize `start` only → 6. Materialize `end` only → 7. Materialize both → 8. `serialize()` → 9. `unserialize()` → 10. Pretty-print → 11. `unset($ast)` → 12. `gc_collect_cycles()`.

### Honest Trade-Offs & Rejected Shortcuts

- **Full 100% consumer materialization trade-off:** If a consumer reads `$span->start` and `$span->end` on **every single node** of the 4 MiB AST, merged packed spans materialize distinct `Position` objects (adding `+39.31 MiB` relative to eagerly shared endpoints on that 100%-read synthetic workload, while saving `−151.49 MiB` for parse/offset/traversal/pretty-print workloads).
- **Why endpoint pooling was REJECTED (`ANTI-05`, `§5.21`):** Pooling `Position` instances alters PHP's `serialize()` wire format by emitting object backreferences (`r:`), breaking byte-identical cache/serialization contracts.
- **Why partial materialization was REJECTED (`ANTI-05`, `§5.22`):** Materializing only `$this->start` on a read while leaving `$this->end` uninitialized changes native PHP `==` equality (which compares internal property slots directly!). Materializing both endpoints together and setting `$this->lines = true` preserves the tested equality contracts.

The standalone example measures current RSS (`VmRSS`) where Linux procfs is available, live heap delta and reserved heap; it does not reproduce the full 12-stage parser lifecycle. See [References R10–R11, E4](../REFERENCES.md).
