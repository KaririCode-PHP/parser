# Why a broken file still has a tree

An editor parses a file at almost every keystroke, and most of those versions
are not valid PHP: a statement is half typed, a brace is not closed yet. A
parser that stops at the first error gives such a tool nothing to work with.
This parser reports the error and goes on: it repairs what one token can
repair, skips what it cannot to a point where parsing can resume, and marks
the place it gave up with an `ErrorNode`. The result is a tree of everything
it could read, and diagnostics that say what it could not.

## Repair one token

When the next token is not one the grammar allows, the parser first tries two
repairs ([ADR-002](../ADR/ADR-002-error-recovery-cpct-plus.md), phase 1):

- **Delete** the token, when the one after it is what was expected: a stray
  `)`.
- **Insert** the expected token, when the unexpected one starts a new line and
  can start a statement: the classic missing `;`.

A repair is accepted only if the next three tokens lex cleanly, the criterion
of Corchuelo et al.'s algorithm, on which CPCT+ builds (Diekmann and Tratt,
ECOOP 2020); the parser borrows that idea, not CPCT+'s search, which needs an
LR automaton this hand-written parser does not have. The error is reported
either way, since the source is invalid, and the repair adds a hint, code 9600,
that says what was assumed:

```php
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;

$messages = static fn (string $source): array => array_map(
    static fn ($diagnostic): string => $diagnostic->code . ' ' . $diagnostic->message,
    (new PhpParser())->parse($source)->diagnostics->all(),
);

// A stray parenthesis is deleted.
$source = "<?php\n\$total = \$price * \$quantity );\necho \$total;\n";

assert($messages($source) === ["9610 Expected Semicolon, got ')'", "9600 Repair: delete ')'"]);
assert((new PrettyPrinter())->printFile((new PhpParser())->parse($source)->ast) === "<?php\n\n\$total = (\$price * \$quantity);\necho \$total;\n");

// A missing semicolon is inserted.
$source = "<?php\n\$a = 1\n\$b = 2;\n";

assert($messages($source) === ["9610 Expected Semicolon, got '\$b'", "9600 Repair: insert Semicolon before '\$b'"]);
```

## Skip to where parsing can resume

When no single-token repair works, the parser skips tokens up to one that
reliably begins something in the current context: `;`, `{`, `}` or a statement
keyword inside a function, `class` or `function` at the top of a file, `)`,
`]` or `,` inside an expression (phase 2). Where it gave up, it leaves an
`ErrorNode` (phase 3), which the printer writes as `/* error */`. What comes
after the point of resumption is parsed as usual:

```php
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;

$source = "<?php\nfunction f() {\n    return 1 +;\n}\nfunction g() { return 2; }\n";
$result = (new PhpParser())->parse($source);

assert($result->diagnostics->errors()[0]->message === "Expected expression, got ';' (Semicolon)");
assert((new PrettyPrinter())->printFile($result->ast) === <<<'PHP'
<?php

function f() {
    return (1 + /* error */);
}
function g() {
    return 2;
}

PHP);
```

The tokens skipped are not in the tree. An `ErrorNode` keeps the span of the
token that stopped the parser, the code and message of its diagnostic and,
where the parser knew them, the kinds of token it expected there
(`expected()`), which a completion engine can offer.

## One error, not thirty

A parser that resumes after an error often trips again on the tokens right
after it, because it resumed in the wrong place. Those errors say nothing new.
For the ten tokens after a repair or a skip, the parser demotes errors to information,
with code 9603 and the prefix `(cascade)` ([ADR-002](../ADR/ADR-002-error-recovery-cpct-plus.md) §5).
`errors()` then holds the error to fix, and `all()` keeps the rest for a tool
that wants them:

```php
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;
use KaririCode\Parser\Enum\Severity;

$source = "<?php\nclass Cart {\n    public function add( {\n    }\n    public function total() {}\n}\n";
$result = (new PhpParser())->parse($source);

assert(count($result->diagnostics->errors()) === 1);
assert($result->diagnostics->errors()[0]->message === "Expected 'Identifier', got 'LeftBrace'");

$cascades = array_filter($result->diagnostics->all(), static fn ($diagnostic): bool => $diagnostic->code === 9603);

assert($cascades !== []);
foreach ($cascades as $cascade) {
    assert($cascade->severity === Severity::Info);
    assert(str_starts_with($cascade->message, '(cascade) '));
}

// Recovery resumed inside the class in a state where the next method did not parse.
assert(! str_contains((new PrettyPrinter())->printFile($result->ast), 'total'));
```

## What recovery cannot do

Recovery guesses what the author meant from a few tokens, and a guess can be
wrong:

- The example above loses the method `total()`, as its last assertion shows:
  the parser resumed inside the class body in a state where the rest of it did
  not parse as members. The tree is a tree of what was read, not of what was
  meant.
- A repair of two tokens, such as a missing `)` followed by a missing `;`, is
  not tried: it falls through to skipping.
- The parser makes at most 50 repair attempts per parse by default
  (`ParseConfig::$errorBudget`); after that it only skips, so a file of noise
  cannot make it probe forever.
- Errors close together after the first are demoted as cascades even when they
  are independent: the first is reported, then the next after it is fixed.

For a linter that reports, a guess is good enough: the first error is exact
and the rest follow when it is fixed. For a tool that changes code, it is not:
check `hasErrors()` first, or print with a strict `PrettyPrinter`, which
refuses a tree with an `ErrorNode` ([Rewrite code](../how-to/rewrite-code.md)).

## Further reading

- [ADR-002](../ADR/ADR-002-error-recovery-cpct-plus.md): the three phases, the
  synchronisation sets, the cascade window and the budget, with the
  measurements and the alternatives.
- [ADR-007](../ADR/ADR-007-diagnosticbag-o1-bucket-architecture.md): how the
  diagnostic bag files diagnostics by pass and severity.
- [Report errors to an editor](../how-to/report-errors-to-an-editor.md):
  leaving the cascades out of what an editor shows.
- L. Diekmann and L. Tratt,
  [*Don't Panic! Better, Fewer, Syntax Errors for LR Parsers*](https://doi.org/10.4230/LIPIcs.ECOOP.2020.6),
  ECOOP 2020, LIPIcs 166, 6:1–6:32.
