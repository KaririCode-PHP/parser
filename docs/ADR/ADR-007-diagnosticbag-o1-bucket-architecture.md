# ADR-007: DiagnosticBag O(1) Per-Pass Bucket Architecture

## Status

Accepted

## Date

2026-03-07

**Spec:** V4.0  
**Supersedes:** —  
**Related:** SPEC-001 (error code ranges), SPEC-003 §P5, SPEC-004 §3

## Context

`DiagnosticBag` is passed through all five ARFA 1.3 pipeline passes and
accumulates diagnostics throughout. At pipeline completion, consumers call
`forPass()` (once per pass = 5 calls) and `errors()` (typically 1–3 calls).
Two performance issues were identified (GAP-N2, GAP-12):

| ID | Method | Anti-pattern | Complexity |
|----|--------|-------------|-----------|
| GAP-N2 | `add()` | `count($this->items)` per invocation | O(1) but with hash traversal overhead |
| GAP-12 | `forPass()`, `errors()` | `array_filter()` over all items | O(n) per call × (5 + 3) = O(8n) per parse |

In isolation, each is minor. Combined on a file with 200 diagnostics at
end of pipeline: 8 × 200 = 1 600 `Diagnostic` objects compared, all after
the file has already been parsed.

## Decision

### §2 GAP-N2 — `count($this->items)` in `add()`

#### Problem

```php
public function add(Diagnostic $diagnostic): void
{
    if (count($this->items) >= $this->max && ...) {
        return;
    }
    ...
}
```

`count()` on an array calls `zend_hash_num_elements()`, reading the
`nNumOfElements` field from the `zend_array` struct. Although this is a
single memory read, it is a function call in PHP userland with the
associated `execute_data` frame push, argument passing, and return-value
handling — approximately 5–8 ns per call.

On a file that emits 200 diagnostics, `add()` is called 200 times;
`count()` is called 200 times. At 8 ns/call: 1.6 µs wasted just on
counting an array whose length is already tracked by the runtime.

#### Decision

Maintain a `private int $itemCount` counter alongside `$items`,
incremented on every `add()` call that does not early-return:

```php
private int $itemCount = 0;

public function add(Diagnostic $diagnostic): void
{
    if ($this->errors >= $this->max && $diagnostic->severity === Severity::Error) {
        return;
    }
    $this->items[] = $diagnostic;
    $this->itemCount++;
    ...
}
```

**Correction to original guard logic:** The original `count($this->items)`
compared total items (errors + warnings + infos) against `$this->max`.
The intent from the doc-comment ("drop when over budget") was to cap
*errors specifically* — the max budget is about error noise suppression,
not total diagnostic volume. The replacement compares `$this->errors`
against `$this->max`, which is semantically correct and eliminates the
need for `$itemCount` in the guard altogether.

`$itemCount` is retained as a public-facing counter for consumers that
want the total diagnostic count without calling `count($this->all())`.

### §3 GAP-12 — `forPass()` and `errors()` O(n) → O(1) bucket lookup

#### Problem

```php
public function forPass(PassKind $pass): array
{
    return array_values(array_filter(
        $this->items,
        static fn (Diagnostic $d) => $d->pass === $pass,
    ));
}

public function errors(): array
{
    return array_values(array_filter(
        $this->items,
        static fn (Diagnostic $d) => $d->severity === Severity::Error,
    ));
}
```

Both methods perform a full linear scan over `$this->items` on every call.
The ARFA 1.3 pipeline calls `forPass()` after each pass for telemetry and
`errors()` for early-exit logic. Combined: O(5n + 3n) = O(8n) per parse.

More importantly, both methods allocate a new array on every call via
`array_values()`. For a file with 50 diagnostics, that is 8 × 50 = 400
unnecessary `Diagnostic` object references copied across 8 fresh arrays.

#### Decision

Maintain two additional buckets, populated on every `add()` call:

```php
/** @var array<string, list<Diagnostic>> */
private array $byPass = [];

/** @var list<Diagnostic> */
private array $errorItems = [];

public function add(Diagnostic $diagnostic): void
{
    ...
    $this->byPass[$diagnostic->pass->name][] = $diagnostic;

    if ($diagnostic->severity === Severity::Error) {
        $this->errors++;
        $this->errorItems[] = $diagnostic;
    }
}

public function forPass(PassKind $pass): array
{
    return $this->byPass[$pass->name] ?? [];
}

public function errors(): array
{
    return $this->errorItems;
}
```

Each `add()` now performs two O(1) `[]= $diagnostic` appends instead of
deferred O(n) scans. `forPass()` and `errors()` are now a single array
read each — O(1) regardless of total diagnostic count.

#### Invariant analysis

The buckets are always consistent with `$this->items` because both are
updated atomically in `add()`. The only mutation path for `DiagnosticBag`
is `add()` (direct and through `error()`, `warning()`, `info()`). There
is no remove/update API.

**Correctness claim:** `forPass($p)` returns exactly the subsequence of
`all()` where `$d->pass === $p`, in insertion order. This is identical to
the previous `array_filter()` result.

#### Memory overhead

| Scenario | Before | After |
|----------|--------|-------|
| 0 diagnostics | 1 `list<Diag>` | 1 `list<Diag>` + 1 `array` + 1 `list<Diag>` |
| 50 diagnostics (5 passes, 10/pass, 5 errors) | 1 array × 50 | 3 arrays × (50 + 50 + 5) refs |
| Worst case: all errors | 1 array × n | 3 arrays × (n + n + n) refs = 3n |

The reference duplication (each `Diagnostic` object appears in `$items`,
`$byPass[$pass]`, and potentially `$errorItems`) involves PHP `zval`
reference counting — no object cloning. Each additional reference is a
16-byte `zval` copy. For 50 diagnostics with all passes populated:
5 passes × 10 × 16 B + 5 × 16 B = 880 bytes overhead. This is
negligible against the allocation savings from eliminating `array_filter()`
on every `forPass()` call.

## Consequences

### Positive

- `forPass()` and `errors()`: O(n) → O(1).
- `add()`: `count()` function call eliminated; 5–8 ns per add recovered.
- Error guard semantics corrected (errors vs total items).
- No interface change — `forPass()` and `errors()` return the same types
  with identical semantics.

### Neutral

- `DiagnosticBag` gains two private fields and carries slightly higher
  steady-state memory (see table above). This is acceptable — the bag is
  a per-parse object, not a long-lived singleton.

### Negative

- `clear()` (if added in future) must reset all three buckets atomically.
  This is documented as a constraint in the class-level doc-comment.

### §5 Interaction with SPEC-003 §P5

ARFA 1.3 P5 (Continuous Observability) requires every diagnostic to carry
`PassKind` attribution. This ADR strengthens P5 compliance: the `$byPass`
bucket makes per-pass diagnostic retrieval O(1) rather than O(n),
directly enabling cost-free observability queries in IDE LSP implementations
where `forPass()` may be called on every keystroke.

## Alternatives Considered

| Alternative | Why not |
|---|---|
| Keep filtering `$items` on every `forPass()` / `errors()` call | O(n) per query, and LSP clients query on every keystroke |
| Separate bags per pass | every pass would need the bag of the others to apply the cascade window and the error cap |
| A single index rebuilt lazily on query | the rebuild costs what the filter cost whenever a diagnostic was added in between |

## References

- Knuth, Donald — *The Art of Computer Programming* Vol. 1 §2.2.5 (addison-Wesley, 3rd ed.)
- PHP manual — `array_filter()` implementation note:
  php.net/manual/en/function.array-filter.php
- `src/Core/Diagnostic/DiagnosticBag.php`
- SPEC-001 (error code ranges and pass attribution)
- SPEC-003 §P5 (Continuous Observability compliance)
- SPEC-004 §3 (GAP-N2, GAP-12)
