# ADR-012: Corrections Before the First Release

## Status

Accepted — V4.1.0. Amended on 2026-12-03 for the height of the tree (below).

## Date

2026-11-28

## Context

4.1.0 was never released. Its review measured the parser against
nikic/php-parser on a library corpus (ADR-002, SPEC-003); the move to the
KaririCode Specification V4.3.3 gates (ADR-010, ADR-011) and a fixture with
one of every PHP 8.4 construct (`tests/Fixture/constructs.php`) found
defects of three kinds:

- state and API that the Spec forbids or that had no effect: lookup tables
  built lazily into static properties, three `ParseConfig` fields nothing
  read, a ring buffer nothing used, trivia token kinds the lexer never
  emits;
- behaviour that contradicted its own documentation: a traverser that
  discarded replacements below the root, a cache that served one source's
  tree for another with the same 64-bit hash, an external cache key that
  PSR-16 rejects, an event no PSR-14 listener could subscribe to, a token
  stream that kept every token, positions printed twice;
- constructs the corpus never exercised: `<>`, `<?=`, `<?PHP`, trait
  conflict rules, by-reference arrow functions; and, once the toolchain's
  6,514 files became the corpus, floats such as `.5`, the newline a close
  tag takes, and typed use lists.

Since nothing was released, every correction lands in 4.1.0 itself.

## Decision

| Area | Before | Now |
|---|---|---|
| Lookup tables of `PhpGrammar`, `KeywordMap`, `BindingPower`, `SynchronizationSet`, `IncrementalParser` | built on first use into static properties behind a `$built` flag | typed class constants keyed by `TokenKind` names; no type keeps mutable static state (§5) |
| `BuiltinRegistry` | static, filled by `register()`, two static runtime memos | an instance, owned by `NameBinder`; the curated tiers are constants; the running PHP's internal constants are read once per instance |
| `ParseConfig` | `phpVersion`, `incremental`, `symbolResolver`, read by nothing | removed; the resolver reaches the binder through `NameBinder`'s constructor |
| `TokenBuffer`, `TokenCursor::skipTrivia()`, `TokenKind::Whitespace`, `Comment`, `DocComment` | unused: recovery rewinds `TokenCursor`, the lexer drops trivia | removed |
| `AstCache` | keyed by the xxh3 hash of the source, which it did not keep | keyed by the source text: a hit is exact |
| `KaririCodeCacheBridge` | external key `parser:<xxh3>` | `parser.<sha224>`: PSR-16 reserves `:`, and a crafted collision cannot poison a shared cache |
| `KaririCodeEventDispatcherBridge` | an anonymous event class, the pass as a string | `Event\PassCompleted` with a `PassKind`; `emitResult()` reports every timed pass |
| `KaririCodeDataFlowBridge` | read through `TokenCursor`, which keeps every token | yields from the new `PhpLexer::tokens()` generator |
| `NodeTraverser` | replacements below the root were discarded | each ancestor of a replacement is rebuilt around it; the input tree is unchanged |
| `NameResolver` | `use function` and `use const` mapped onto class names | class imports only |
| Diagnostic messages | ended with their own position; `DefaultDiagnosticFormatter` added the span's again | say what failed; the formatter prints the span's position once, the column counted from 1 |
| `ErrorRecovery::recover()`, `parseBody()`, `parseStatementsUntil()` | variadic token kinds, which no named argument may precede | lists, so every call with three or more arguments names them (§30) |
| Core\Lexer | `<>` an error, `<?=` read as `<?` and `=`, `<?PHP` a short tag, `.5` a concatenation and an integer, the newline after a close tag left in the inline HTML | `TokenKind::NotEqual`, `TokenKind::OpenTagWithEcho` (an echo statement), `TokenKind::OpenTag` in any case, a float, and a close tag that takes that newline as PHP's does |
| Trait conflict rules | skipped by the parser, so the printer dropped them | `TraitPrecedenceNode` and `TraitAliasNode`, which `NodeKind` already declared; printed back |
| `PrettyPrinter` | dropped the `&` of `fn&($x) => $x`; printed `use function a, function b;` | prints the `&`; a plain use list names its type once; a newline after every close tag it writes |
| Tests | the oracle suites under `tests/Conformance`, outside mutation testing | under `tests/Integration`; `tests/Conformance` holds the Spec checks |

`tests/Integration/ConstructsOracleTest` keeps the fixture honest: it
parses through every pass without a diagnostic, its tree equals the
recorded `tests/Fixture/constructs.dump`, and nikic/php-parser builds the
same AST from the reprint as from the source.

## Consequences

### Positive

- No mutable static state: parsers in one long-running worker share
  nothing but constants.
- A cache hit can no longer be another source's tree, and the bridge's keys
  work with any compliant PSR-16 cache.
- The documented visitor contract, event and streaming behaviour hold.
- Every construct of the fixture parses, binds, checks and reprints.

### Negative

- Breaking changes before the first release: `BuiltinRegistry::has()` is
  an instance method and `register()` is gone; three `ParseConfig`
  parameters, `TokenBuffer`, `TokenCursor::skipTrivia()` and three token
  kinds are removed; `emitPassCompleted()` takes a `PassKind`;
  `ErrorRecovery::recover()` takes a list. Code written against the 4.1.0
  tarball adapts once.
- `AstCache` keeps its sources alive while their trees are cached; PHP
  shares the strings, and a source is small next to its tree.
- `NodeTraverser` rebuilds parents through reflection, the one place the
  package creates a node without its constructor.

## Alternatives Considered

| Alternative | Why not |
|---|---|
| Keep the static tables behind `$built` | mutable static state, which §5 forbids; a constant needs no guard and no branch |
| Keep `ParseConfig::$incremental` for a future incremental mode | a flag that does nothing invites callers to rely on it; it can return with the mode |
| xxh128 keys for `AstCache` | still not collision resistant against crafted input; the source string costs little next to its tree |
| A read-only `NodeTraverser` | gives up the replacement contract that `NodeVisitor` documents; the rebuild touches only ancestors of replacements |
| Strip positions in the formatter instead of in the messages | the LSP bridge shows messages verbatim, and every new message would have to follow a convention no check enforces |

## Amendment — the height of the tree (2026-12-03)

PHP frees a tree recursively, in C: releasing a node releases the nodes
it holds before it returns, a few frames of C stack per level. Two limits
keep the parser from building a tree that PHP cannot free; several
documents cited this ADR for the first, which it had not recorded.

1. `ErrorRecovery::MAX_DEPTH` (1024) bounds recursion: statements, and
   expressions, nest at most that deep. Deeper input is one error, 9625,
   and the rest of the source is skipped.
2. `ErrorRecovery::MAX_CHAIN` (8192) bounds the operator nodes stacked on
   one path of an expression. The infix loop of `ExpressionParser::parse()`
   builds them without recursion: a left-associative chain, `$a . $b . …`,
   or a call chain, `$o->a()->b()…`; so do the tail of `clone (…)` and the
   class reference of `new`. Before this amendment nothing bounded them: a
   chain of 100,000 operators parsed without an error, and PHP crashed
   with a segmentation fault when it freed the tree. On PHP 8.4.28 a chain
   takes about 110 bytes of C stack per operator: 74,375 operators exhaust
   the default 8 MiB stack of a CLI or FPM process, 18,331 a 2 MiB one,
   8,929 a 1 MiB one. Zend's compiler takes a chain of 50,000 operands
   with 8 MiB and stops at 60,000 (`Maximum call stack size … reached
   during compilation`).

The count is exact. Each frame of `parse()` adds one per node its infix
loop builds to the larger of what its operands report, through operands
of every kind (parentheses, interpolations, closures, `${…}`, attributed
operands, references), and leaves the larger of its count and its
siblings' to the frame that holds it: array elements, arguments and
statements do not add up. A frame whose operand is a leaf touches the
count only when it builds a node. Past the limit there is one error, 9625
(`More than 8192 operators chained in one expression; the rest of the
source is skipped`); the tree built so far stays, and the frames above
keep only their own counts, so they report nothing more.

The smallest stack under which the CLI parses and frees the tallest
trees the two limits allow, on PHP 8.4.28 (about 0.1 MiB of it is the
CLI's own before parsing):

| Tree | Stack |
|---|---|
| A chain of 8,192 operators | 0.92 MiB |
| The chain under 1,022 nested arrow functions | 1.03 MiB |
| The chain under 1,023 blocks and 1,022 keyed arrays | 1.35 MiB |
| The chain under 1,023 `switch` and 1,022 `match` | 1.49 MiB |
| The chain under 1,022 nested anonymous classes | 1.56 MiB |
| The chain under 1,022 anonymous classes nested through property hooks | 1.72 MiB |

The heaviest case measured fits in the 2 MiB that a Fiber gets by default
(`fiber.stack_size` on 64-bit builds). Inside a Fiber with that default,
the heaviest of these trees parses and frees, as do the chain alone and
chains of 20,000 and 100,000 operators, cut at the limit; before this
amendment, a Fiber crashed on the chain of 20,000. The figures hold with PCOV and Xdebug off: an extension that
replaces `zend_execute_ex` puts every userland call on the C stack too,
and the parser's own recursion at MAX_DEPTH then takes 2.3 to 3.3 MiB.

Consequences:

- Valid PHP the parser rejects: a chain of more than 8,192 operators on
  one path, which Zend compiles up to about 50,000. None of the 46,360
  files of the conformance and benchmark corpora comes near; the tallest
  tree is 885 levels, a concatenation of 878 parts in
  `Tests/Fixtures/dumper/compiled_url_matcher10.php` of symfony/routing.
- The count costs about 1 % more instructions per parse (SPEC-004 §5.8).
- To keep `parse()` within the cognitive complexity of Spec §13, `&`
  became an operand class of its own, the infix dispatch names the
  assignment operators instead of testing their binding power, and
  `parseArrayLiteral()` checks for empty elements, where both callers of
  `nud()` checked after it.
- Other recursions in C still see the height. On PHP 8.4.28 `serialize()`
  takes about 1.3 KiB of C stack per level: it stops at about 6,100
  levels on 8 MiB and 1,500 in the 2 MiB of a Fiber, with `Maximum call
  stack size … reached`; `unserialize()` refuses more than 4,096 levels
  (`unserialize_max_depth`). A level is an object or a nonempty array, so
  a node, its span and the span's positions are three, and nesting alone
  reaches those depths within the parser's limits: arrays nested to
  MAX_DEPTH are about 3,080 levels. `KaririCodeCacheBridge` therefore
  hands the external cache only trees that nest at most 512 levels
  (`KaririCodeCacheBridge::MAX_DEPTH`), a third of what a Fiber's stack
  serializes, counted as `serialize()` counts them; a deeper tree stays
  in process. Of the 46,360 files of the corpora, three nest deeper: two
  php-src tests the parser cuts at MAX_DEPTH (3,081 and 1,032 levels) and
  the symfony/routing matcher above (890 levels); at the 99.9th
  percentile a file nests 46 levels. The walk costs about a fifth of the
  instructions of a parse and a sixth of its time (SPEC-004 §5.9).

| Alternative | Why not |
|---|---|
| Count only in `ResourceBudget` | opt-in, and the crash needs no budget |
| Count only the nodes of each frame's own loop | a chain in parentheses, or under any other operand, would start the count again, and nesting would multiply the height |
| A destructor that takes a chain apart before PHP frees it | a destructor on every node slows every free, and it does not help `serialize()` |
| One n-ary node for a chain of one operator | changes the tree every consumer reads |
| A limit of 4,096 | half the room for generated code, such as route matchers, which grow with an application's routes; 8,192 already frees inside a Fiber's stack |
| In `KaririCodeCacheBridge`, catch the `Error` that `serialize()` throws | PHP throws it only where it checks the stack (`zend.max_allowed_stack_size`), and a tree of 4,097 to 6,100 levels serializes on 8 MiB and then never reads back |
| A bridge limit of 1,024 levels | two thirds of what a Fiber's stack serializes, a third left for the frames under `set()` |

## References

- KaririCode Specification V4.3.3 §5, §17, §30.
- PSR-16 §1.2 (key characters); PSR-14 (listener providers).
- ADR-002, ADR-004, ADR-006, ADR-008, ADR-009 (amended here), ADR-010,
  ADR-011.
- `tests/Integration/ConstructsOracleTest.php`, `tests/Fixture/constructs.php`.
- PHP manual: [runtime configuration](https://www.php.net/manual/en/info.configuration.php)
  (`fiber.stack_size`, `zend.max_allowed_stack_size`),
  [variable handling configuration](https://www.php.net/manual/en/var.configuration.php)
  (`unserialize_max_depth`).
- `tests/Unit/ChainLimitTest.php`, `tests/Unit/ChainWithinLimitTest.php`,
  `ParserTest::testNestingDeeperThanTheLimitIsOneErrorNotACrash`,
  `tests/Unit/KaririCodeCacheBridgeTest.php`.
