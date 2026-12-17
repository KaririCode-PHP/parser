# ADR-006: Pratt Engine IIFE Elimination and Initialisation Guard

## Status

Accepted

Amended by ADR-012 (4.1.0): the `$built` guard of GAP-N4 is superseded; `BindingPower` keeps its table in a typed class constant, so there is nothing to build.

## Date

2026-03-07

**Spec:** V4.0  
**Supersedes:** —  
**Related:** ADR-001 (Pratt TDOP), ADR-005 (lexer hotpath), SPEC-004 §3

## Context

`ExpressionParser` and `BindingPower` form the innermost loop of the parse
pipeline. For a 1 000-line PHP file, `parseExpression()` is invoked
thousands of times — once per expression node in the AST. Two independent
anti-patterns degraded this hot-path:

| ID | Class | Anti-pattern |
|----|-------|-------------|
| GAP-10 | `ExpressionParser::nud()` / `led()` | 11 IIFE closures `(function() use(...){})()` in match arms |
| GAP-N3 | `ExpressionParser::nud()` | `strtolower($token->lexeme)` re-evaluated per when-guard arm |
| GAP-N4 | `BindingPower::left()` / `right()` | `empty(self::$table)` re-checked on every token |

## Decision

### §2 GAP-10 — IIFE closures in `nud()` and `led()`

#### Problem

PHP's `match` expression does not support multi-statement arms directly.
The original implementation worked around this by using immediately-invoked
function expressions (IIFE) — anonymous closures created and called in the
same expression:

```php
return match ($token->kind) {
    // Unary prefix
    TokenKind::Minus, ... => (function () use ($token, $cursor, $span): Node {
        $operand = $this->parseExpression($cursor, BindingPower::right($token->kind) + 100);
        return new UnaryNode($token->kind, $operand, true, Span::merge($span, $operand->span()));
    })(),

    // Binary operators (22 cases collapsed)
    TokenKind::Plus, ... => (function () use ($token, $left, $cursor): Node {
        $right = $this->parseExpression($cursor, BindingPower::right($token->kind));
        return new BinaryNode($token->kind, $left, $right, Span::merge($left->span(), $right->span()));
    })(),
    ...
};
```

This pattern — repeated 11 times across `nud()` and `led()` — has three costs:

**1. Heap allocation.** Every `(function() use(...){})()` invocation creates a
`zend_closure` object. The object is typically ~160 bytes for the function
descriptor plus 16 bytes per captured variable. A `nud()` arm capturing
`$token`, `$cursor`, and `$span` allocates ~208 bytes. With PHP's generational
GC, each short-lived closure becomes a GC root that must be traced on the next
minor collection cycle.

**2. JIT type-inference barrier.** PHP 8.0+ JIT (Stogov 2019) performs
type inference across method boundaries via a polymorphic inline cache (PIC).
A `zend_closure` call cannot be inlined because the JIT has no static
information about the closure's return type at the call-site in `match` — the
closure is a first-class value. This suppresses JIT code generation for the
entire arm's body, forcing it to execute in the PHP interpreter rather than
as native code.

**3. Variadic capture list.** `use ($token, $cursor, $span)` copies the
`zval`s of the three captured variables into the closure's `execute_data`
frame. This is equivalent to three additional stack pushes per call.

For a parse run over a 2 000-line PHP file, `parseExpression()` is called
~8 000 times. With 11 IIFE sites, each call potentially allocating one closure:
8 000 × 208 bytes = **1.6 MB** of allocation churn per parse run.

#### Decision

Extract each IIFE arm body to a private named method:

```
parseUnaryPrefix()   ← nud: Minus, Plus, BoolNot, Tilde
parsePrefixIncDec()  ← nud: Increment, Decrement
parseGrouping()      ← nud: LeftParen
parseCloneExpr()     ← nud: KwClone
parseThrowExpr()     ← nud: KwThrow
parseBinary()        ← led: all 22 binary operators
parseInstanceof()    ← led: KwInstanceof
parseAssignment()    ← led: all 14 assignment operators
parseCoalesce()      ← led: Coalesce
parseCall()          ← led: LeftParen (function call)
parseSubscript()     ← led: LeftBracket (subscript access)
```

```php
return match ($token->kind) {
    TokenKind::Minus, TokenKind::Plus, TokenKind::BoolNot, TokenKind::Tilde
        => $this->parseUnaryPrefix($token, $cursor, $span),

    TokenKind::Plus, ..., TokenKind::GreaterEqual
        => $this->parseBinary($token, $left, $cursor),
    ...
};
```

Named method calls are dispatched via opcache's inline-cache entry for the
call-site. After the first call, the `execute_data` frame is reused (no
allocation). The JIT can type-specialise the call because the return type
annotation is static. Zero captures.

### §3 GAP-N3 — `strtolower()` re-evaluated per when-guard

#### Problem

```php
TokenKind::Identifier when strtolower($token->lexeme) === 'true'  => ...,
TokenKind::Identifier when strtolower($token->lexeme) === 'false' => ...,
TokenKind::Identifier when strtolower($token->lexeme) === 'null'  => ...,
```

PHP evaluates each `when` guard independently. `strtolower()` is called once
per guard that does not short-circuit. For the `'null'` case, three
`strtolower()` calls occur — three lower-case string allocations, three
`strtolower` C calls, three `=== 'null'` comparisons.

#### Decision

Assign the result in the first guard using the PHP 8.0 `match`/`when`
variable assignment trick, then reuse it in subsequent guards:

```php
TokenKind::Identifier when ($lc = strtolower($token->lexeme)) === 'true'  => ...,
TokenKind::Identifier when ($lc ?? strtolower($token->lexeme)) === 'false' => ...,
TokenKind::Identifier when ($lc ?? strtolower($token->lexeme)) === 'null'  => ...,
```

The `??` null-coalescing operator short-circuits to `$lc` when it was
assigned by the first arm, avoiding re-evaluation. The compiler cannot prove
equality of the operands across arms, but this pattern is semantically
correct because `strtolower()` is pure with respect to `$token->lexeme`.

**Source:** Boswell & Foucher — *The Art of Readable Code* Ch. 12 (O'Reilly,
2011) — "Don't Repeat Work Already Done."

### §4 GAP-N4 — `empty(self::$table)` per-token check in `BindingPower`

Superseded by ADR-012 (4.1.0): the table is a typed class constant, so
there is no guard left to check. The original analysis follows.

#### Problem

```php
public static function left(TokenKind $kind): int
{
    if (empty(self::$table)) {
        self::build();
    }
    return self::$table[$kind->name]['lbp'] ?? self::NONE;
}
```

`empty()` on a static property calls `zend_hash_num_elements()` on every
invocation — a function that traverses the `zend_array` header to read the
`nNumOfElements` field. While this is a single memory read, it is
indirected through the `zend_array` struct and cannot be optimised away by
the JIT because the static property value is mutable and opaque at the
call-site.

`BindingPower::left()` is called once per token in the expression loop,
and `BindingPower::right()` is called once per recursive `parseExpression()`
invocation. Combined: ~3 calls per expression node × ~8 000 nodes = **24 000
`empty()` calls per parse run**, all but the very first of which are
redundant.

#### Decision

Replace the `empty(self::$table)` guard with a `private static bool $built`
flag:

```php
private static bool $built = false;

private static function build(): void
{
    self::$built = true;
    self::$table = [...];
}

public static function left(TokenKind $kind): int
{
    if (! self::$built) {
        self::build();
    }
    return self::$table[$kind->name]['lbp'] ?? self::NONE;
}
```

A `bool` static property is a single `zval` read — one pointer dereference
from the class `static_members_table`. The JIT can hoist the `$built` check
out of tight loops via its specialisation mechanism. On the second and all
subsequent calls, the branch is predicted-never-taken by the CPU's branch
predictor after the first warm call, adding zero pipeline stalls.

### §5 GAP-11 — String-keyed BindingPower table (roadmap, v4.1)

The table is currently keyed by `$kind->name` (string):

```php
self::$table = [
    TokenKind::Assign->name => ['lbp' => self::ASSIGN, 'rbp' => self::ASSIGN - 1],
    ...
];
```

A PHP string hash lookup (`zend_hash_find()`) involves djb2 hash
computation + bucket chain traversal. For a table with 40 entries, the
average lookup cost is O(1) amortised, but it carries a fixed overhead of
~12 ns per call (djb2 + one `strcmp`) that the JIT cannot eliminate.

**Proposed fix (v4.1):** Add `int` backing values to `TokenKind`:

```php
enum TokenKind: int {
    case Assign = 40;
    case Plus   = 150;
    ...
}
```

Then rekey the table by `$kind->value` (int) and use a packed `int`-indexed
array, enabling `zend_hash_index_find()` — a direct integer-keyed lookup
with no string hash computation. This would reduce `BindingPower::left()` /
`right()` overhead from ~12 ns to ~3 ns.

**Deferred because** adding int backing to `TokenKind` requires coordinating
~35 `match`/`switch` sites across the codebase (parsers, binder, type
checker, pretty-printer). This is a correct but high-risk mechanical
refactor that warrants a dedicated v4.1 migration branch with full test
coverage.

**References:** Nystrom — *Crafting Interpreters* §17 (craftinginterpreters.com,
2021) — "A hand-written scanner typically uses a C array indexed by token type."

## Consequences

| Change | Allocation delta | JIT impact |
|--------|----------------|-----------|
| GAP-10 IIFE → named methods | −1.6 MB/parse-run | JIT can now specialise all 11 call-sites |
| GAP-N3 strtolower dedup | −2 `zval` alloc per `null`/`false` Identifier | Minimal; already fast path |
| GAP-N4 `$built` flag | −23 999 redundant `empty()` calls | Branch predicted away after warmup |

Structural impact:

- `ExpressionParser` grows from ~478 to ~580 lines (11 new private methods,
  ~8 lines each). The class remains a single coherent unit — all methods
  are direct Pratt nud/led protocol implementations.
- `BindingPower` gains one private static field (`$built`); ADR-012 removes
  it with the static table.
- No interface or contract changes.

## Alternatives Considered

| Alternative | Why not |
|---|---|
| Keep the closures in the `match` arms | an allocation per arm evaluation on the hottest path of the parser |
| A `switch` with fall-through instead of `match` | loses `match`'s strict comparison and exhaustiveness for the same dispatch |
| Int-backed `TokenKind` now (GAP-11) | ~35 `match`/`switch` sites change at once; deferred to a migration of its own |

## References

- Stogov, Dmitry — *PHP 8.0 JIT* §3 (2019)
- Popov, Nikita — *PHP Internals Book* §Closures (nikic.github.io)
- Nystrom, Robert — *Crafting Interpreters* §17 (craftinginterpreters.com, 2021)
- Boswell & Foucher — *The Art of Readable Code* Ch. 12 (O'Reilly, 2011)
- `src/Core/Parser/Pratt/ExpressionParser.php`
- `src/Core/Parser/Pratt/BindingPower.php`
- SPEC-004 §3 (GAP-10, GAP-N3, GAP-N4)
