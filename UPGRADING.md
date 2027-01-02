# Upgrading

What a consumer of `kariricode/parser` has to change, or may notice, from
one release to the next, newest first. What the compatibility promise
covers is in [ADR-019](docs/ADR/ADR-019-public-api-and-compatibility.md);
every change is in the [CHANGELOG](CHANGELOG.md).

## From 5.1 to 5.2

5.2 requires `kariricode/contract` ^3.0 and no longer accepts 2.x. Composer
selects Exception 3.1 or later with it. While another package of the
application asks for Contract 2.x, Composer keeps 5.1.

5.2 reports syntax errors that 5.1 took for valid code, with 9601 or 9624;
`php -l` refuses each of them. A tool that uses the parser as a syntax check
may report files it let pass. `$a instanceof $b ** 2` is now read as
`($a instanceof $b) ** 2`, as in PHP. The [CHANGELOG](CHANGELOG.md) has the list.

## From 5.0 to 5.1

5.1 requires `kariricode/exception` ^3.0 and no longer accepts 2.x. The
exceptions of this package keep their classes, families, codes and
messages. Code that uses `InvalidCodeBlockException`,
`InvalidErrorCodeTableException` or `InvalidFailureException` of
`kariricode/exception` may have to change: see its
[upgrade guide](https://github.com/KaririCode-PHP/exception/blob/main/UPGRADE.md#upgrading-from-2x-to-30).
An application that still needs 2.x stays on 5.0.

Composer now asks for `ext-ctype`, which a default build of PHP enables; the
package already called it.

`LexicalContextIndex` and `NominalTypeIndex` (experimental) now put what follows
`namespace App;` in that namespace, as they did for `namespace App { … }`: look
up `app\order`, where 5.0 had `order`.

## From 4.15 to 5.0

5.0 conforms to KaririCode Specification 4.8.1 (ADR-024). Three changes
break code that uses the stable API; `tools/quality/public-api.php`
compares 5.0 with an installed 4.15.0 and finds no other.

1. The folders of the domain move under `Core/` (§31). Update the
   imports: `KaririCode\Parser\AST\`, `Diagnostic\`, `Grammar\`,
   `Lexer\`, `Optimization\`, `Parser\`, `Semantic\`, `Token\` and
   `Visitor\` become `KaririCode\Parser\Core\AST\` and so on. The
   classes keep their names and their code.
2. Each configuration failure has its own final class (§8.4):

   | 4.15 | 5.0 |
   |---|---|
   | `ConfigurationException::duplicateGrammar($id)` | `DuplicateGrammarException::alreadyRegistered($id)`, with `$grammarId` |
   | `ConfigurationException::missingStatementContext()` | `MissingStatementContextException::inExpressionParser()` |
   | `ConfigurationException::unprintableNode($kind)` | `UnprintableNodeException::ofKind($kind)`, with `$kind` |

   `ConfigurationException` is now the interface the three implement, so
   `catch (ConfigurationException $e)` and `$e->errorCode` work as before;
   only code that builds the exception changes.
3. `ResourceLimits`' cancellation closure is `$cancellationProbe`, as
   property and named argument: `new ResourceLimits(cancellationProbe: $probe)`
   instead of `isCancelled: $probe` (§18, E-089).

Diagnostics, their codes and the trees are those of the 4.15 line with the
fixes the CHANGELOG lists for 5.0.0.

## From 4.14 to 4.15

The stable API keeps every type and member of 4.14, compared with an
installed 4.14.0 (`tools/quality/public-api.php`); `DiagnosticCode` adds
nine constants, 9821 to 9829.

### More code Zend rejects is reported

With `PhpTypeChecker` (as the README builds the parser), more of Zend's
compile-time checks run for each target version, with Zend's messages:
the placement of `declare(strict_types)` and `namespace`, enum members,
parameters, the order of arguments, member modifiers, duplicate members,
type declarations, `void` and `never` returns, `break`, `continue` and
`goto`, and the targets of built-in attributes (codes 9821 to 9829); the
class references Zend rejects in constant expressions; `new A(...)` and
`(...)` as an attribute argument; a set hook typed on one side only; and
`#[\Override]` on a property hook that overrides nothing.

The syntax pass itself now rejects, as Zend's grammar does, attributes
before an operand other than a closure or an arrow function
(`$y = #[A] $x;`), and a call, a subscript, `->`, `?->` or `::` after an
operand Zend does not dereference, such as a closure, a `match`,
`isset()` or a number. Code Zend compiles is not affected: the
conformance corpus checks it for every target.

### Messages

These errors now use Zend's words; code that matches messages has to
follow:

- property hooks: "Hooked properties cannot be readonly", "Non-abstract
  property hook must have a body", "Type of parameter $v of hook
  C::$x::set must be compatible with property type" and "Get hook of
  backed property C::x with set hook may not return by reference";
- "Void can only be used as a standalone type" and "never can only be
  used as a standalone type";
- defaults in inheritance messages print as Zend prints them, and an
  anonymous class is named as Zend names it (`ArrayObject@anonymous`).

Codes keep their meaning (ADR-019). The get by reference beside a set
(9810) is checked as the class is linked, where Zend checks it: a class
whose parent is declared elsewhere is no longer rejected while the file
compiles, and a `&get` inherited beside an own `set` is. A hook of a
static property, or a final hook of a private one, gets Zend's first
error rather than 9814.

### Trees

`++$x ** 2`, `--$x->y ** 2` and `$a = &$b ** 2` are accepted and parse as
`(++$x) ** 2` and `($a = &$b) ** 2`, as in Zend; they were rejected. In
`#[A] function () {} + 1;` the attribute groups belong to the closure, not
to the whole expression.

### Printer

`PrettyPrinter` in strict mode throws for an operator it has no symbol
for; it printed `/* ? */`.

## From 4.13 to 4.14

### The default target is PHP 8.6

`ParseConfig` and `SemanticContext` target `PhpVersion::Php86` (was
`Php85`): PHP 8.6 syntax is accepted, and PHP 8.6's compile errors and
deprecations are reported. To keep checking code for PHP 8.5:

```php
$config = new ParseConfig(targetVersion: PhpVersion::Php85);
```

### More code Zend rejects is reported

With `PhpTypeChecker` (as the README builds the parser), the parser links
classes as Zend links them while it compiles a file and checks magic
method signatures (ADR-018). Sources that Zend rejects, and the parser
accepted, now get error 9819 with Zend's message, for example
`Declaration of B::f(string $x) must be compatible with A::f(int $x)`.
An override of a method of PHP whose return type is tentative gets
deprecation 9630 unless `#[\ReturnTypeWillChange]` marks it. Code Zend
compiles is not affected: the conformance corpus checks it for every
target.

Other compile-time checks were added the same way: write contexts and
compile-time deprecations (ADR-016), and the PHP 8.5 deprecation of
`$http_response_header`. Deprecations are warnings: `hasErrors()` does not
change with them.

### Spans

A node built on a parenthesized expression spans its parentheses, as in
nikic/php-parser: `(new A)->m()` starts at `(`. Code that slices the
source by span, or compares spans with stored values, sees the wider
range.

A span the parser builds holds two byte offsets and builds `start` and
`end` the first time they are read (ADR-020). Reading them works as
before; three things change:

- Compare spans with `$a->equals($b)`. `==` compares a span's properties,
  so a parsed span is not `==` to `new Span($start, $end)` built from the
  same positions, and PHPUnit's `assertEquals()` tells them apart too.
- `startOffset` and `endOffset` give the offsets without building a
  position: prefer them to `start->offset` and `end->offset`.
- Two spans that start at the same byte no longer share one `Position`
  object: compare positions by value, not with `===`.

`Span` is `final` but no longer `readonly`; its properties are still
written only by the class itself. Serialized spans and trees are
unchanged.

### Comments

Statements, class members, parameters, enum cases, hooks and `switch`
cases keep the comments before them: `Node::comments()` and
`Node::docComment()` (ADR-015). Nothing to change; a custom printer that
did not expect them can ignore them.

### Cache

`KaririCodeCacheBridge` stores trees under the `ast-v6` namespace: trees
cached by an earlier release are not served and are parsed again.

### API tiers

Every type now says whether it is `@api`, `@experimental` or `@internal`
(ADR-019). `TokenCursor`, the return type of `Lexer::stream()`, is part of
the stable API. If you call a type or method tagged `@internal`, move to
the stable API: it may change in any release.

## From 4.0 to 4.1

- `LspDiagnosticBridge::toLsp()` takes the source text and a
  `PositionEncoding` (UTF-16 by default, LSP 3.17); it emitted byte offsets
  as LSP characters.
- The items of `StaticVarNode` are `StaticVariableNode`s (were
  `AssignNode` or `VariableNode`).
- Strings that interpolate are `InterpolatedStringNode`s, with decoded
  literal parts; backtick literals always are.
