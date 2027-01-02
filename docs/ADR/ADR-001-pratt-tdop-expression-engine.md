# ADR-001: Pratt TDOP Expression Engine

## Status

Accepted

## Date

2026-03-07

**Spec:** V4.0  
**Supersedes:** —  
**Related:** ADR-006 (IIFE elimination), SPEC-004 §3 (GAP-10, GAP-N4)  
**Amended:** 2026-12-04 (spans around parentheses), 2026-12-10 (operands of prefix
variables and dereferences), 2027-01-01 (the right side of `instanceof`)

## Context

PHP defines **17 operator precedence levels** with mixed associativity
(left, right, non-associative) and a number of special-case rules:

- `instanceof` is left-associative and may be chained (`$a instanceof B instanceof C` compiles on PHP 8.4)
- Ternary `? :` is historically non-associative in PHP (deprecated chaining
  as of PHP 7.4, fatal in PHP 8.0)
- `??` (null-coalescing) is right-associative
- Assignment operators are right-associative with lower precedence than all
  binary operators
- `throw` is an expression in PHP 8.0 (RFC: throw expression), requiring it
  to appear at the correct precedence level inside arbitrarily nested contexts

A naive recursive-descent implementation would encode precedence through
**grammar rule stratification**: one non-terminal per precedence level
(e.g., `assignment_expr`, `null_coalescing_expr`, `ternary_expr`, `or_expr`,
…). This requires 17 mutually-recursive functions for expressions alone, each
introducing one function call per token regardless of the expression's actual
precedence structure. The deepest call stack for a simple `$a + $b` expression
would be 17 frames deep.

The KaririCode Parser serves as the core for LSP, PHPStan, and Psalm bridges.
In interactive IDE usage, `parseExpression()` is called thousands of times per
second (one call per expression node, per keystroke, across all open files).
The performance and code-volume cost of 17-level stratified recursion is
unacceptable for this use case.

## Decision

Use **Pratt Top-Down Operator Precedence (TDOP)** for all expression parsing.
Statement and declaration parsing remain recursive descent because:

- Statements dispatch on a leading keyword — O(1) `match` with no precedence
  concept.
- Declaration structure (`class`, `function`, `interface` bodies) is
  irregular and not operator-driven.

### 3.1 Protocol

Every token kind has two integer binding powers, stored in `BindingPower`:

| Binding power | Role |
|---------------|------|
| `lbp` (left) | Minimum precedence required for this token to *continue* an expression to its left (infix/postfix role) |
| `rbp` (right) | Precedence used when this token *begins* a sub-expression to its right (prefix or right-operand recursion) |

Core loop:

```php
private function parseExpression(TokenCursor $cursor, int $minBp = 0): Node
{
    $token = $cursor->consume();
    $left  = $this->nud($token, $cursor);           // prefix role

    while (BindingPower::left($cursor->peek()->kind) > $minBp) {
        $token = $cursor->consume();
        $left  = $this->led($token, $left, $cursor); // infix/postfix role
    }

    return $left;
}
```

The `while` condition — `lbp > minBp` — encodes all 17 precedence levels in
one integer comparison. Adding a new operator requires one entry in
`BindingPower::build()` and one match arm in `nud()` or `led()`.

### 3.2 Associativity encoding

| Associativity | `rbp` value | Effect |
|---------------|------------|--------|
| Left | `rbp = lbp` | Right operand parses at same level; same-level operator to the right has `lbp = lbp`, which is not `> minBp` (it equals it), so loop exits — left binds |
| Right | `rbp = lbp − 1` | Right operand parses at `lbp − 1`; same-level operator to the right has `lbp > lbp − 1` → loop continues — right binds |
| Non-associative | `rbp = lbp + 1` | Right operand parses at `lbp + 1`; same-level operator to the right has `lbp == lbp`, which is not `> lbp + 1 − 1 = lbp` — wait, loop check in `parseExpression` uses `> minBp`, so `lbp == lbp` fails → exits cleanly |

This is the standard TDOP convention from Crockford (2007) and Nystrom (2021
§17).

### 3.3 PHP precedence table (17 levels, implemented in `BindingPower`)

In Pratt TDOP, **higher binding power = tighter binding = higher precedence**.
The table below maps PHP operator precedence to `lbp` values. Multiples of 10
are used — gaps accommodate future operators without renumbering.

Note: `clone`, `new`, `throw`, `yield` are **nud-only** tokens (prefix). They
do not appear in the `BindingPower` table because they have no left binding
power — they never appear as infix operators between two expressions.

| PHP prec. | Operators | Assoc. | `lbp` in code |
|-----------|-----------|--------|--------------|
| 20 (loosest) | `or`, `xor`, `and` | Left | 10–30 |
| 19 | `yield`, `yield from` | n/a | nud-only |
| 18 | `=`, `+=`, `-=`, … | Right | 50 |
| 17 | `?:` | Non-assoc | 60 |
| 16 | `??` | Right | 70 |
| 15 | `\|\|` | Left | 80 |
| 14 | `&&` | Left | 90 |
| 13 | `\|` | Left | 100 |
| 12 | `^` | Left | 110 |
| 11 | `&` | Left | 120 |
| 10 | `==`, `!=`, `===`, `!==`, `<=>` | Non-assoc | 130 |
| 9 | `<`, `<=`, `>`, `>=` | Non-assoc | 140 |
| — | `.` (PHP ≥ 8.0: below `<<`/`>>` and `+`/`-`) | Left | 145 |
| 8 | `<<`, `>>` | Left | 150 |
| 7 | `+`, `-` | Left | 160 |
| 6 | `*`, `/`, `%` | Left | 170 |
| 5 | `!` — prefix operand bp | n/a | 175 |
| 4 | `instanceof` | Left (chains) | 180 |
| 3 | `~`, casts, `@`, unary `+`/`-` — operand bp | n/a | 195 |
| 2 | `**` | Right | 200 |
| — | prefix `++`/`--`, `&` — operand bp (a variable; amendment of 2026-12-10) | n/a | 240 |
| 1 (tightest) | `clone`, `new` | n/a | nud-only |
| — | `()`, `[]`, `->`, `?->`, `::` | Left | 250 |

`lbp` values use multiples of 10 — gaps accommodate future operators without
renumbering the existing table.

### 3.4 Special-case handling

**`instanceof` chains to the left:** `$a instanceof B instanceof C` is valid
PHP — `php -l` (8.4.12) and nikic/php-parser both accept it — and groups as
`($a instanceof B) instanceof C`, because the right operand of `instanceof`
is a `class_name_reference`, never another `instanceof` expression. An
earlier revision of this ADR called it a parse error; that was wrong, and
diagnostic 9621 is reserved but never emitted.

**Prefix-operator precedence is NOT uniform (PHP levels 3 vs 5):** PHP's manual
splits prefix operators across two precedence levels relative to `instanceof`
(level 4):

- Level 3 (binds *tighter* than `instanceof`): `~`, casts `(int)`/`(string)`/…,
  prefix `++`/`--`, and unary `+`/`-`. These call `parseExpression(195)`.
- Level 5 (binds *looser* than `instanceof`): logical `!`. This calls
  `parseExpression(175)`.

The observable consequence: `~$a instanceof Foo` parses as `(~$a) instanceof Foo`
while `!$a instanceof Foo` parses as `!($a instanceof Foo)`. A naïve uniform
prefix binding power gets one of these two cases wrong. The Zend grammar encodes
this via `'+' expr %prec '~'` for unary arithmetic and a separate rule for `!`.
Ref: zend_language_parser.y.

**`clone` (level 1, tightest prefix):** `clone` calls `parseExpression(210)`,
above `**` (200), so `clone $a ** $b` parses as `(clone $a) ** $b`.

**Ternary `?:`:** the middle operand is parsed with `minBp = 0`, the else
operand with `rbp = lbp + 1`. PHP 8 rejects an unparenthesized nested full
ternary (`a ? b : c ? d : e`: compile error "Unparenthesized … is not
supported"); the parser keeps the left-nested AST and reports **9620**.
Pure short-ternary chains (`a ?: b ?: c`) are valid and not reported.

**Non-associative comparisons:** `1 < 2 > 1` and `$a == $b == $c` are
syntax errors (`%nonassoc` in the Zend grammar). A Pratt loop silently
builds a left-nested tree for them, so the binary handler reports **9622**
when an unparenthesized left operand sits on the same non-associative
level. `1 <= 1 == 1` spans two levels and stays valid.

**Assignment binds to the nearest variable:** the Zend rule is
`variable '=' expr`, and no production lets `=` follow an `expr`; after
`!` `$a` the parser can only shift `=`. Hence `!$a = f()` is `!($a = f())`,
`$a && $b = 1` is `$a && ($b = 1)`, and `$a + $b = 5` is `$a + ($b = 5)`.
The Pratt loop reproduces this with one extra rule: an assignment operator
is consumed even when its lbp is below `minBp` if the left operand is
assignable (variable, property/array/static-property access, call,
list/array destructuring) and not parenthesized.

**Verification:** every expected shape in
`tests/Integration/PrecedenceConformanceTest` was produced by
nikic/php-parser (generated from `zend_language_parser.y`) and is stored as
data; the suite has no runtime dependency on the oracle.

**`throw` as expression (PHP 8.0, RFC: throw expression):** `throw` acts as
a nud token with `rbp = 0` — it consumes the entire remainder of the
expression. This correctly parses `$x = throw new Exception()` and
`$x ?? throw new Exception()`.

**First-class callable `(...)` (PHP 8.1):** When an argument list is exactly
a lone ellipsis followed by `)`, the call/method/static-call sub-parsers emit
a `VariadicPlaceholderNode` instead of a spread argument, marking the call as
a closure-creation expression. Ref: wiki.php.net/rfc/first_class_callable_syntax.

### §4 File structure

```
src/Parser/Pratt/
├── ExpressionParser.php      — nud(), led(), 11 private sub-parsers (ADR-006)
├── BindingPower.php          — OPERATORS constant, left(), right(), associativity()
└── StringInterpolation.php   — parts of "…", heredoc and `…` literals
src/Enum/
└── OperatorAssociativity.php — Left / Right / None enum
```

`BindingPower` is the **canonical and sole source of truth** for PHP operator
precedence in this codebase. Any consumer needing precedence data — formatters,
LSP hover hints, code-folding — must query `BindingPower`, not maintain a
parallel table.

`ExpressionParser` keeps four counters of the parse in progress — the
nesting of the array literal being read, whether holes are allowed, the
expression depth that ADR-012 bounds at 1024, and the operators stacked on
the longest path of the operands just parsed, which it bounds at 8192 —
and passes everything else
through `TokenCursor` and the call stack. Each invocation produces a new
subtree without mutating existing nodes (ARFA 1.3 P1), so `parse()` is safe
to call re-entrantly within one parse (e.g., from the `match` arm parser,
which may itself contain arbitrary expressions); one instance serves one
parse at a time.

### §6 Performance note (V4.0 optimisations)

`BindingPower::left()` and `::right()` are called on every token in the
expression loop. Two optimisations documented in ADR-006:

1. **GAP-N4** — `empty(self::$table)` guard replaced with `private static
   bool $built`; eliminates one `zend_hash_num_elements()` call per token.
   Superseded by ADR-012: the table is a typed class constant.
2. **GAP-11 (deferred to v4.1)** — `$table[$kind->name]` string-keyed lookup
   will become `$table[$kind->value]` int-keyed once `TokenKind` receives
   `int` backing; reduces per-call overhead from ~12 ns to ~3 ns.

## Consequences

### Positive

- **O(1) per-token dispatch** — one integer comparison per token regardless
  of precedence level; eliminates the O(17) frame depth of stratified descent.
- **Single point of change** — adding an operator requires one `BindingPower`
  entry and one match arm in `nud()` or `led()`.
- **Error recovery integration** — the CPCT+ repair phase (ADR-002) probes
  alternative nud/led dispatches without duplicating the precedence model.
- **Re-entrant and stateless** — safe to call from any grammar extension
  registered via `GrammarRegistry` (P4 — Protocol Agnostic).

### Neutral

- `ExpressionParser` grows as new PHP expression forms are added. Each
  addition is one named method — no structural change to the engine.

### Negative / Trade-offs

- The `nud`/`led` naming convention is idiomatic to Pratt and opaque to
  readers without compiler-construction background.  
  **Mitigation:** This ADR, ADR-006, and inline code comments provide
  cross-references to Pratt (1973) and Nystrom (2021).
- Error messages are less naturally precise than from named-rule recursive
  descent. The CPCT+ layer (ADR-002) compensates with repair hints.

## Alternatives Considered

| Option | Description | Tradeoff |
|--------|-------------|----------|
| Stratified recursive descent | 17 grammar-rule functions, one per precedence level | Textbook-simple; O(17) frame depth per expression; 17× code duplication of the descent skeleton |
| Operator-precedence (Dijkstra shunting yard) | Converts infix to postfix; interprets via stack | Correct; requires separate evaluation pass; non-trivial to extend with prefix/postfix; poor error-recovery integration |
| Precedence climbing | `parseExpr(minPrec)` with recursive call when `prec(op) >= minPrec` | Compact; conflates left- and right-binding powers into a single integer; harder to express non-associativity cleanly |
| **Pratt TDOP (chosen)** | Two binding powers per operator (`lbp`, `rbp`); nud/led protocol | O(1) dispatch per token; naturally handles prefix, infix, postfix, ternary; two binding powers express all three associativity modes cleanly |
| PEG / packrat parser | Memoised recursive descent with backtracking | Handles ambiguous grammars; O(n) space for memoisation table; backtracking semantics complicate error recovery; PHP grammar is unambiguous |

## Amendment — spans around parentheses (2026-12-04)

`(expr)` builds no node of its own: the expression keeps its span and
carries the `parenthesized` attribute. It now also carries
`parenthesizedSpan`, the span from its outermost `(` to the matching `)`,
and `Node::extent()` returns that span when it is set, `span()` otherwise.
A node built on a parenthesized operand covers those parentheses, as
nikic/php-parser positions it: `(new A)->m()` spans from `(`, and
`$x |> (f(...))` and `new (f())` up to the last `)`, so slicing the source
by a span gives balanced text. Before, such a node started or ended inside
the parentheses (finding S1 of `docs/quality/php86-review.md`).

Every node built from operands takes the extents of its first and last
ones: binary, coalesce, assignment and ternary operations, calls and
fetches, unary operations, casts, `include`, `print`, `yield`, spreads,
array items, named arguments, arrow function bodies, match arms,
expression statements and the members of union, intersection and DNF
types. The `${…}` interpolation forms span from `${` to `}`, as in nikic;
the name in `${name[expr]}` keeps its own span.

The infix rules do not ask each operand for its extent, a call per
operand on the hot path. `parse()` keeps where its operand starts: the
span of the leaf a fast path consumed, or else the operand's extent(),
asked at the first operator, and the infix rules start their node there.
A right operand is the last thing parsed before the node built on it, so
the node covers parentheses only when that operand is the last
parenthesized expression `parseGrouping()` built
(`ExpressionParser::$group`), compared by identity. The `&&`, `||`, `and`
and `or` rule moved out of `parseBinary()` into `parseShortCircuit()`.

`tools/quality/php86-review.php ast` compares the spans of calls, `new`,
partial applications, fetches, binary and coalesce operations,
assignments, ternaries and `${…}` variables of every source of the
conformance corpus Zend 8.6 compiles with nikic's: 0 of 1,487,911 differ.
`ParenthesizedSpanTest` pins 20 statements on the indexed and the streamed
routes. `KaririCodeCacheBridge` moves external entries to `ast-v5`, since
a tree cached before carries the former spans. Cost: SPEC-004 §5.10.

## Amendment — operands of prefix variables and dereferences (2026-12-10)

The operand of a prefix `++`, `--` or `&` is a variable in Zend's grammar
(`T_INC variable`, `'&' variable`). It is parsed at
`BindingPower::PREFIX_VARIABLE`, the postfix level (240), so only
dereferences bind to it: `++$a ** 2` is `(++$a) ** 2` and `$a = &$b ** 2`
is `($a = &$b) ** 2`, as in Zend. The table of §3.3 lists them at that
level.

A dereference, `(`, `[`, `->`, `?->` or `::`, applies only to what
Zend's grammar dereferences (`callable_expr`,
`array_object_dereferenceable`, `class_name`, `variable_class_name`). A
closure, a `match`, `isset()`, `empty()`, `exit()`, `eval()`, a number, a
heredoc, a nowdoc, backticks, a postfix `++` or `--` and `exit(...)` take
none; a magic constant takes `[`, `->` and `?->`, and `static` takes `::`
alone. Those are syntax errors. `::` after a class Zend folds into a
value that is no string (a number in parentheses, and before a member
other than `class` an array of literals or `true`, `false`, `null` or
`__LINE__` in parentheses) is Zend's compile error "Illegal class name",
reported unless the operand is one Zend does not compile. The tree keeps
the dereference, so recovery and printing do not change.

The check costs the hot path nothing. It runs where the loop already
asks for the first operator on an operand none of its fast paths built
(`firstOperator()`): one `nud()` built, a string, or a number, which
leaves the start of the nodes built on it to that operator. There the
usual operands (variables, calls, fetches, class constants, `new`,
partial applications, error nodes) pass with one `isset()` of their
class, and `checkBase()` decides the others. The fast paths' variables,
names, `true`, `false` and `null` take every dereference and are never
asked. A postfix `++` or `--` checks the token after it, a read the loop
makes again, and `exit(...)` is checked where it is parsed.

`tests/Fixtures/dereference-cases.php` holds Zend 8.4–8.6's verdicts on
381 sources, which `DereferenceConformanceTest` checks on both routes and
`tools/quality/php86-conformance.php` against Zend 8.6. Not checked: what
only Zend's constant folding finds (`(1 + 2)::C`, `[-1]::C`,
`(PHP_INT_MAX)::C`), and `::class` on the other values, whose messages
depend on where it stands ("Cannot use "::class" on array" in code,
"(expression)::class cannot be used in constant expressions" in a
constant expression, which `ConstantExpressionRules` checks).

## Amendment — the right side of `instanceof` (2027-01-01)

The engine read an expression on the right of `instanceof`, with the
binding power of the operator. An operator that binds tighter went into it:
`$a instanceof $b ** 2` became `$a instanceof ($b ** 2)`, and the printer
wrote that code.

Zend's grammar has a `class_name_reference` there, the rule of `new`.
`parseInstanceof()` now calls `parseClassReference()`, as `parseNew()` does:
a name, a variable with property, array and static-property fetches, or an
expression in parentheses. A call, a class constant or a literal without
parentheses is an error (9601).

## References

- Pratt, Vaughan R. — "Top Down Operator Precedence"
  (POPL 1973, dl.acm.org/doi/10.1145/512927.512931)
- Crockford, Douglas — "Top Down Operator Precedence" (2007, crockford.com/tdop)
- Nystrom, Robert — *Crafting Interpreters* §17 "Compiling Expressions"
  (craftinginterpreters.com, 2021)
- PHP Language Specification §11.3 — Operator Precedence
  (github.com/php/php-langspec)
- `src/Parser/Pratt/ExpressionParser.php`
- `src/Parser/Pratt/BindingPower.php`
- ADR-006 — Pratt Engine IIFE Elimination (GAP-10, GAP-N3, GAP-N4)
- SPEC-004 §3 — Gap inventory with complexity deltas
