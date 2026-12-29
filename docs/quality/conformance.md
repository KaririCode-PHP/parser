# Conformance corpus: the parser against Zend

The corpus measures, for each target version, whether the parser accepts
exactly the sources the Zend engine of that version compiles. It covers the
P0-PHP85, P0-PHP86 and P0-AST items of the evolution checklist. The same
cases are parsed by nikic/php-parser for comparison.

## What it compares

Two kinds of sources:

- php-src: the `--FILE--` or `--FILEEOF--` section of every `.phpt` file
  under `Zend/`, `tests/`, `ext/` and `sapi/` at the tags `php-8.6.0`,
  `php-8.5.13` and `php-8.4.28`. A source that several tests or tags share
  is compared once.
- Packages: every `.php` file of the 100 most popular Packagist packages
  ([popular packages](https://packagist.org/explore/popular)), at their
  latest stable release, pinned by commit in
  `tools/quality/conformance-packages.json` (refreshed 2026-12-03).

For each target (`Php84`, `Php85`, `Php86`), `tools/quality/conformance.php`
compares three verdicts on every case:

- Zend: `php -n -l` of the same minor version (8.4.28, 8.5.13, 8.6.0). A
  source compiles when the linter reports no syntax error; parse errors and
  compile-time fatal errors are both rejections.
- The parser: `PhpParser::parse()` for the target version, alone, or with
  `NameBinder` and `PhpTypeChecker` after it (`run --semantic`), as the
  README configures it. Any error is a rejection.
- nikic/php-parser 5.10: the parser for the target, or the newest version it
  supports when the target is newer.

For the sources Zend and the parser both accept, the compile-time
deprecations are compared too, normalised as in ADR-016.

Out of the comparison:

- tests that set an INI option that changes how a source is lexed
  (`short_open_tag`, `zend.multibyte`, `zend.script_encoding`,
  `zend.detect_unicode`): `php -n` and the parser assume the defaults;
- tests whose source is in another file (`--FILE_EXTERNAL--`) or that have
  no source section;
- sources over 1 MiB.

## Running it

Locally, from a checkout with `composer install` done and the Zend binary of
the target on the path:

```bash
python3 tools/quality/conformance-packages.py fetch --manifest tools/quality/conformance-packages.json --dest corpus/packages
php -d memory_limit=8G tools/quality/conformance.php run --out results-8.4.json [--semantic] \
  --phpt corpus/php-8.6.0 --phpt corpus/php-8.5.13 --phpt corpus/php-8.4.28 \
  --tree packages=corpus/packages
php tools/quality/conformance.php report results-8.4.json results-8.5.json results-8.6.json > report.md
php tools/quality/conformance.php self-test
```

The PHP binary that runs `run` is the Zend engine compared, and its minor
version is the parser's target. The php-src trees are sparse checkouts of the `.phpt` files at the tags above;
`.github/workflows/conformance.yml` shows the commands. That workflow runs
the corpus under Zend 8.4, 8.5 and 8.6 when a release is published, and on
manual dispatch, and attaches `conformance-report.md` to the release.

`python3 tools/quality/conformance-packages.py refresh --top 100 --out tools/quality/conformance-packages.json`
pins the packages anew.

## Results

The full report of this revision, the parser alone, is
[conformance-report.md](conformance-report.md). At `b9ca750`, php-src
sources (the packages agree on 15,807 of 15,808 sources for every target):

| Target | Parser alone: agree / rejects valid / accepts invalid | With the semantic passes | Deprecations: same / missing / extra |
|---|---|---|---|
| Php84 | 26,480 (97.59 %) / 1 / 652 | 26,509 (97.70 %) / 1 / 623 | 72 / 2 / 0 |
| Php85 | 26,484 (97.61 %) / 1 / 648 | 26,526 (97.76 %) / 1 / 606 | 233 / 14 / 0 |
| Php86 | 26,492 (97.64 %) / 1 / 640 | 26,518 (97.73 %) / 6 / 609 | 339 / 16 / 0 |

The PHP 8.6 review ([php86-review.md](php86-review.md)) explains the five
sources the semantic passes reject on Php86 beyond the parser's one: `php -l`
does not link enums and classes that use traits, and the php-src tests
expect the `#[\Override]` error the passes report.

Sources Zend compiles that the parser rejected, the parser alone: on main
before the corpus (`0983804`), after the fixes of the pull request that
added it (`efa3616`), after the follow-ups (`86fe54c`: numbers,
`__halt_compiler()`, top statements and heredocs inside interpolations),
and after the third round (`99d36c9`: operands Zend does not compile, and
its remaining parse errors):

| Target | Origin | Cases | Rejected valid code: `0983804` → `efa3616` → `86fe54c` → `99d36c9` | Agreement |
|---|---|---:|---:|---:|
| Php84 | php-src | 27,133 | 70 → 9 → 3 → 1 | 97.13 % → 97.35 % → 97.42 % → 97.59 % |
| Php84 | packages | 15,808 | 3 → 0 → 0 → 0 | 99.97 % → 99.99 % → 99.99 % → 99.99 % |
| Php85 | php-src | 27,133 | 105 → 9 → 3 → 1 | 97.03 % → 97.36 % → 97.44 % → 97.60 % |
| Php85 | packages | 15,808 | 4 → 0 → 0 → 0 | 99.97 % → 99.99 % → 99.99 % → 99.99 % |
| Php86 | php-src | 27,133 | 106 → 9 → 3 → 1 | 97.05 % → 97.39 % → 97.46 % → 97.63 % |
| Php86 | packages | 15,808 | 4 → 0 → 0 → 0 | 99.97 % → 99.99 % → 99.99 % → 99.99 % |

The parser crashed on no case. The invalid php-src sources it accepts went
from 708, 702 and 694 to 709, 706 and 699 with the first fixes (sources
main rejected for a syntax it did not know, which now parse up to a
compile-time check the parser does not make), then to 696, 692 and 685
with the follow-ups, which reject a misplaced `_` in a number (10
sources) and `__halt_compiler()` and namespaces where Zend forbids them,
then to 654, 650 and 643 with the third round, and to 652, 648 and 640
with the PHP 8.6 review (by-reference returns of nullsafe chains). Since
the third round the parser rejects every php-src source Zend rejects with
a parse error: heredoc and
nowdoc indentation, `\u{}` escapes, octal literals with 8 or 9, reserved
words as constant names, the names Zend's grammar refuses after
`namespace`, `use` and `new`, a fetch after `new` without arguments,
`static` in a property type and a quoted offset in an interpolation. The
compile-time deprecations it raised and Zend did not, all inside an
operand Zend does not compile, went from 3, 5 and 5 to none; the review
added those it missed for type names, enum cases called `namespace` and
by-reference returns from void functions.
On the same cases nikic/php-parser rejects no valid source and accepts
1,014, 896 and 721 invalid php-src sources and 17, 2 and 1 invalid
package sources.

The cases each fix came from are kept as regression tests in
`tests/Integration/ConformanceCorpusRegressionTest.php`.

## Known divergences

Valid sources the parser still rejects, one per target:

- A nesting deeper than 1,024 levels (`stack_limit_013`: 7,676 nested
  `~`). The test expects Zend's compiler to run out of a 64 KiB stack;
  with the default stack Zend compiles it, and Zend's parser takes up to
  about 10,000 nested prefix operators (bison's stack: `memory exhausted`
  past that). The parser stops at 1,024 levels by design (ADR-012,
  ADR-013): PHP frees a tree recursively, and a much deeper tree can
  exhaust the C stack when it is freed.

By the same design the parser rejects a chain of more than 8,192
operators on one path of an expression, which Zend compiles up to about
50,000 operands with an 8 MiB stack; no source of the corpus has one,
and the tallest tree in it is 885 levels (ADR-012 amendment).

The parser also rejects a `declare` whose body is one statement without
braces, such as `declare(ticks=1) tick();` (9610), which Zend compiles. No
source of the corpus has one.

Invalid sources the parser accepts: 640 to 652 php-src cases per target
(341 to 351 with the semantic passes, which link classes as Zend does while
it compiles them and check the signatures of magic methods, ADR-018) and one package source, a `declare(strict_types=1)` after inline HTML in
a test fixture of phpunit/php-code-coverage. All are compile-time checks
Zend makes and the parser does not: the largest groups are attribute
targets, the checks of class linking and magic method signatures for the
parser alone (incompatible declarations, abstract methods,
`#[\Override]`), `self` and `parent` outside a class, repeated modifiers,
redundant types, enum rules and the place of `declare(strict_types=1)`. The report
lists them by message.

Where Zend stops at one of those checks before it links a class, the
semantic passes reject the source with the linking error instead: 5 php-src
sources per target, all with repeated or conflicting method modifiers
(`abstract final`, `abstract abstract`).

## Limits

- `php -l` compiles and does not run: a runtime error is not a rejection.
- The parser sees one file. Checks that need other files or the classes of
  the program are out of its reach, and so are the php-src cases that
  depend on them.
- php-src's tests seek the compiler's edge cases on purpose; the packages
  show code as it is written. The two are reported apart.
- The nikic/php-parser columns are a reference, not a target: nikic does
  not make most compile-time checks either.
