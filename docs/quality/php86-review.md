# PHP 8.6 target — independent review by differential execution

Status (2026-12-04): review of the experimental `PhpVersion::Php86` target,
the last open item of P0-PHP86 before it can become the default. The
target is not judged by reading its code but by running the same inputs
through the reference implementation and the competing libraries and
comparing the results, and by checking the claims against the primary
literature. Revision under review: `b9ca750`.

## Method

| Oracle | Version | What it decides |
|---|---|---|
| Zend engine (`php -n -l`) | 8.4.28, 8.5.13, 8.6.0 | Whether a source compiles for the target, and its compile-time deprecations |
| php-src tests (`--EXPECT--`) and `Zend/zend_compile.c` | tags `php-8.4.28`, `php-8.5.13`, `php-8.6.0` | What PHP does where `php -l` cannot see it (linking), and why |
| nikic/php-parser | 5.10.0 (`createForVersion('8.6')`) | AST shape: call arguments, placeholders, pipes; round-trip equivalence |
| phpstan/php-8-stubs | 0.4.45 (in PHPStan 2.3.7) | Functions and class-likes per PHP version |
| JetBrains phpstorm-stubs | `813c210` (in PHPStan 2.3.7) | Functions, class-likes and constants per PHP version (`@since`, `PhpStormStubsElementAvailable`) |
| Psalm CallMap | 6.19.1 (no PHP 8.6 map) | Functions per PHP version |
| php.net migration guides | 8.5, 8.6 | The documented language changes, deprecations and new constants |

The inputs are the conformance corpus ([conformance.md](conformance.md)):
27,133 php-src sources and 15,808 sources of the 100 most popular
Packagist packages. Every differential runs both with the parser alone and
with `NameBinder` and `PhpTypeChecker` (`conformance.php run --semantic`),
the configuration of the README. Mago was considered and left out: it
ships as a native binary, which this review does not execute. Since the
review, `tools/quality/mago-differential.php` runs it on the
maintainer's machine ([mago.md](mago.md)).

## 1. Verdicts against Zend

`b9ca750`, php-src sources (the packages agree on 15,807 of 15,808 sources
for every target, in both modes):

| Target | Mode | Agree | Rejects valid code | Accepts invalid code | Crashes | Deprecations: same / missing / extra | nikic accepts invalid code |
|---|---|---:|---:|---:|---:|---|---:|
| Php84 | parser | 26,480 (97.59 %) | 1 | 652 | 0 | 72 / 2 / 0 | 1,014 |
| Php84 | semantic | 26,509 (97.70 %) | 1 | 623 | 0 | 72 / 2 / 0 | 1,014 |
| Php85 | parser | 26,484 (97.61 %) | 1 | 648 | 0 | 233 / 14 / 0 | 896 |
| Php85 | semantic | 26,526 (97.76 %) | 1 | 606 | 0 | 233 / 14 / 0 | 896 |
| Php86 | parser | 26,492 (97.64 %) | 1 | 640 | 0 | 339 / 16 / 0 | 721 |
| Php86 | semantic | 26,518 (97.73 %) | 6 | 609 | 0 | 339 / 16 / 0 | 721 |

The version-specific part is where Zend 8.5 and Zend 8.6 disagree: 184
sources. With the semantic passes the parser gives Zend's verdict on both
targets for 179 of them; nikic/php-parser for none, as it does not gate
syntax or checks by version. Of the other five:

- four declare `#[\Override]` on an enum case or on a constant a trait
  brings, with no parent constant (`attributes/override/constants/
  enum_failure*.phpt`, `trait_failure.phpt`, `trait_redeclared.phpt`).
  `php -l` does not link enums or classes that use traits, so it accepts
  them; the tests expect the fatal error the parser reports. The same
  holds for `delayed_target_validation/with_Override_error_enum_case.phpt`,
  the fifth of the six valid sources the semantic mode rejects on Php86;
  the sixth is the 7,676-level nesting of `stack_limit_013`, refused by
  design (ADR-012, ADR-013);
- one extends an internal class whose method PHP 8.6 added
  (`php_user_filter::seek()`, `filters/php_user_filter_04.phpt`): the
  analysis has no signatures for internal methods, so it cannot check an
  override against one. The same gap explains the four missing
  "Return type of … should either be compatible" deprecations
  (`DateTimeZone::listIdentifiers()` on every target,
  `DirectoryIterator::current()` and `key()` on 8.6).

  Since the review, `PhpTypeChecker` links classes as Zend links them while
  it compiles a file, with the signatures of the internal classes of each
  target (ADR-018): it rejects `php_user_filter_04.phpt` on 8.6 and raises
  the four deprecations.

The other missing deprecations, twelve on 8.5 and 8.6, were the
`$http_response_header` deprecation in the read contexts the parser did
not track; it follows Zend's since the review (ADR-016 amendment). The invalid sources the parser accepts are the
compile-time checks it does not make on any target — attribute targets,
class hierarchy, modifiers, magic-method signatures, type redundancy;
[conformance-report.md](conformance-report.md) lists them by message.

## 2. AST against nikic/php-parser

`tools/quality/php86-review.php ast` parses each of the 42,029 sources both
compile for PHP 8.6 and compares, node by node, the shape of every call
(function, method, nullsafe method, static, `new` and partial application:
the kind of each argument — positional, named, spread, `?`, `name: ?`,
`...`) and the operands of every pipe:

| Measured | Count |
|---|---:|
| Calls compared | 834,112 |
| Partial applications | 320 |
| Placeholders | 342 |
| Pipes | 115 |
| Differences of structure | 0 |
| Differences of position | 29 at the review, 0 since S1 was fixed |
| Spans compared, since S1 was fixed | 1,487,911 |
| Differences of span | 0 |

The 29 position differences were one convention, not structure: the span of
a parenthesized expression excluded the parentheses, so a node built on one
started or ended inside them — `(new A)->m()` started at `new`, `$x |> (fn…)`
ended before `)`, `new (f())` ended after `f()` — while nikic includes them
(10 pipes, 9 `new (expr)`; the comparison keys calls by their end, which
the convention left alone, so the start of each call on a parenthesized
receiver was not counted). Slicing the source by such a span gave
unbalanced text: finding S1. A node built on a parenthesized expression now
covers the parentheses, as nikic's does (ADR-001 amendment), and the
comparison covers the spans of calls, `new`, partial applications,
fetches, binary and coalesce operations, assignments, ternaries and `${…}`
variables: none differs.

## 3. Printer round trip under Zend 8.6

`tools/quality/php86-review.php printer` prints each source with
`PrettyPrinter` and checks the output with Zend 8.6, the parser and nikic:

| Check on 42,029 printed sources | Result |
|---|---:|
| The parser parses the print without errors | 42,029 |
| nikic gives the print the same AST as the original | 42,018 |
| Zend 8.6 compiles the print | 42,014 |
| … and raises the original's compile-time deprecations | 41,989 |

The differences were three defects, D1 to D3, fixed by the change after
the default switch, and two consequences of the printer's contract (same
structure, not same spelling). With the fixes, nikic gives 42,025 prints
the original's AST, Zend 8.6 compiles all 42,029, and 42,004 raise the
original's deprecations.

- D1 `new (FOO)`: the tree dropped the parentheses, so `new (FOO)` (the
  class named by the constant `FOO`) and `new FOO` were the same tree, and
  a consumer took `FOO` for a class (2 php-src sources). The class
  expression is now marked parenthesized.
- D2 `new (f())`, `new ($this->m())`: printed `new f()()`, which PHP 8.4+
  reads as a call of `new f()` (5 sources, among them
  `laravel/framework` and `phpunit/phpunit`). The class of a `new` now
  prints as Zend's `class_name_reference` takes it.
- D3 a leading inline HTML block, such as a shebang line: printed after
  `<?php ?>`, so it was no longer the first line, PHP output it, and a
  `declare(strict_types=1)` after it was a fatal error (15 package
  scripts). It now prints first.
- Non-canonical casts and `case X;` print in their canonical form, so the
  print loses their deprecations (25 sources); the tree keeps the cast,
  not its spelling.
- Trailing empty entries of a destructuring list (`[$a, ] = $b`) are not
  kept; Zend drops them too (4 sources).

## 4. Built-in symbols

`tools/quality/php86-review.php builtins` compares what `BuiltinVersions`
says PHP 8.5 and 8.6 added or removed with three independent sources, and
the constants with the php.net migration guides:

| Symbols | BuiltinVersions | phpstan/php-8-stubs | phpstorm-stubs | Psalm | php.net |
|---|---:|---:|---:|---:|---:|
| Functions added in 8.5 | 14 | 15 | 15 | 13 | — |
| Functions added in 8.6 | 57 | 57 | 57 | no map | — |
| Class-likes added in 8.5 | 15 | 15 | 15 | — | — |
| Class-likes added in 8.6 | 43 | 43 | 39 | — | — |
| Global constants added in 8.5 | 43 | — | untagged | — | 39 (+2 class constants) |
| Global constants added in 8.6 | 66 | — | 67 | — | 66 |

Every difference resolves to the other side once checked against php-src:

- `clone`, which the stubs list as an 8.5 function, is a language
  construct Zend registers as a function; `BuiltinVersions` leaves the
  constructs out on purpose.
- Psalm 6.19.1 lacks `enchant_dict_remove()` and
  `enchant_dict_remove_from_session()` (php-src 8.5 stubs have them).
- phpstorm-stubs lacks the four `SodiumCryptoXof*State` classes of 8.6,
  and tags `PGSQL_CONNECTION_SSL_STARTUP` `@since 8.6`, though the
  `pgsql.stub.php` of php-src 8.4.28 declares it.
- php.net's 8.5 list omits `CURLOPT_SSL_SIGNATURE_ALGORITHMS` and the four
  `ETH_P_*` constants (php-src 8.5 stubs and UPGRADING have them) and
  `ZEND_VM_KIND` (undefined in Zend 8.4.28, defined in 8.5.13), and lists
  `NumberFormatter::DECIMAL_COMPACT_SHORT` and `_LONG`, which are class
  constants.
- `OPENSSL_ALGO_DSS1`, which 8.5 removed, was declared in 8.4 only for
  OpenSSL older than 1.1.0 (`#if PHP_OPENSSL_API_VERSION < 0x10100`): the
  data follows the stubs, which make no difference for conditional
  declarations.

## 5. Literature

- The PHP Core section of
  [migration86.new-features](https://www.php.net/manual/en/migration86.new-features.php)
  lists seven language changes; [php86-readiness.md](php86-readiness.md)
  classifies all seven.
- [migration86.deprecated](https://www.php.net/manual/en/migration86.deprecated.php)
  lists six compile-time deprecations; all six are noted. Two more that
  Zend 8.6 raises and the guide does not name came out of the
  differentials: an enum case called `namespace`, and `let`, `is` and a
  namespaced `_` as type names.
- `zend_compile_return()` and `zend_compile_yield()` of php-src 8.6.0 take
  a by-reference return or yield of a call for writing
  (`zend_is_variable_or_call()`, then `zend_assert_not_short_circuited()`),
  where 8.5.13 took variables only (`zend_is_variable()`): on 8.6 a
  nullsafe call there is "Cannot take reference of a nullsafe chain".
- `zend_assert_valid_class_name()`, which every class type of a
  declaration passes through, deprecates `_` since 8.4 and, in 8.6, a
  name ending in `\_`, and `let` and `is`.

## Fixes made by this review

Each fix is pinned by sources recorded from the three Zend binaries
(`write-context-cases.php`: 927 sources, +32; `deprecation-cases.php`: 185,
+39) or by integration tests:

| ID | Divergence | Fix |
|---|---|---|
| F1 | A by-reference return or yield of a nullsafe chain was accepted | A fetch is an error on every target, a call on Php86; the returns of a generator are by value |
| F2 | An enum case called `namespace` | Deprecated on Php86, as a class constant |
| F3 | Returning by reference from a void function | Deprecated (PHP 8.1) |
| F4 | `#[\DelayedTargetValidation]` with `#[\Override]` on a constant, on Php85 | No error: PHP 8.5 checks the target at run time |
| F5 | The semantic passes checked the right side of `false && …` | They skip what Zend does not compile (`CompiledChildren`) |
| F6 | `_`, `let`, `is` as type names | Deprecated per target, with imports and namespaces resolved as Zend resolves them |

Mutation testing of the changed lines kills every mutant (127 and 66
mutants; with Infection's pinned five-second limit, four of the first set
time out on lines every parse covers, and all are killed with 120 s).

## Open findings

Not specific to PHP 8.6, and not fixed here:

- The compile-time checks listed in [conformance.md](conformance.md).

Fixed after the review: S1, the spans of nodes built on parenthesized
expressions (section 2, ADR-001 amendment), and the internal method
signatures, for overrides of internal classes and their tentative return
types (section 1, ADR-018).

## Conclusion

On every axis the PHP 8.6 target agrees with Zend 8.6 where Zend 8.6
differs from 8.5, except one case that needs the signatures of internal
methods, a gap the older targets share. Its deprecations match Zend's
apart from the same internal-signature gap as 8.5 (and, until the
ADR-016 amendment, the `$http_response_header` reads of 8.5); its built-in data matches php-8-stubs but for the `clone`
construct, and the other sources up to their own errors; its AST matches nikic's on every call,
placeholder and pipe, and, since S1 was fixed, on every span compared; no
source crashes it. The target meets the bar for
the default, and is the default since the change that follows this review.

## Reproducing

From a checkout with `composer install` done, the corpus fetched and
extracted as in [conformance.md](conformance.md), and Zend 8.4, 8.5 and 8.6
installed:

```bash
for v in 8.4 8.5 8.6; do
  php$v -d memory_limit=6G tools/quality/conformance.php run --out results-$v.json \
    --phpt corpus/php-8.6.0 --phpt corpus/php-8.5.13 --phpt corpus/php-8.4.28 --tree packages=corpus/packages
  php$v -d memory_limit=6G tools/quality/conformance.php run --out semantic-$v.json --semantic \
    --phpt corpus/php-8.6.0 --phpt corpus/php-8.5.13 --phpt corpus/php-8.4.28 --tree packages=corpus/packages
done
php tools/quality/conformance.php extract --dir corpus/sources --phpt corpus/php-8.6.0 --phpt corpus/php-8.5.13 --phpt corpus/php-8.4.28
php8.6 tools/quality/php86-review.php ast --results results-8.6.json --sources corpus/sources --tree packages=corpus/packages
php8.6 tools/quality/php86-review.php printer --results results-8.6.json --sources corpus/sources --tree packages=corpus/packages
php tools/quality/php86-review.php builtins --phpstan .kcode/vendor/phpstan/phpstan/phpstan.phar --psalm .kcode/vendor/vimeo/psalm/dictionaries
```
