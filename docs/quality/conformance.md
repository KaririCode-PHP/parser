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
- The parser: `PhpParser::parse()` with the default configuration (name
  binding and type checks on) and the target version. Any error is a
  rejection.
- nikic/php-parser 5.9: the parser for the target, or the newest version it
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
php -d memory_limit=8G tools/quality/conformance.php run --out results-8.4.json \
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

The full report of this revision is
[conformance-report.md](conformance-report.md). Sources Zend compiles that
the parser rejected: on main before the corpus (`0983804`), after the
fixes of the pull request that added it (`efa3616`), and after the
follow-ups (`86fe54c`: numbers, `__halt_compiler()`, top statements and
heredocs inside interpolations):

| Target | Origin | Cases | Rejected valid code: `0983804` → `efa3616` → `86fe54c` | Agreement |
|---|---|---:|---:|---:|
| Php84 | php-src | 27,133 | 70 → 9 → 3 | 97.13 % → 97.35 % → 97.42 % |
| Php84 | packages | 15,808 | 3 → 0 → 0 | 99.97 % → 99.99 % → 99.99 % |
| Php85 | php-src | 27,133 | 105 → 9 → 3 | 97.03 % → 97.36 % → 97.44 % |
| Php85 | packages | 15,808 | 4 → 0 → 0 | 99.97 % → 99.99 % → 99.99 % |
| Php86 | php-src | 27,133 | 106 → 9 → 3 | 97.05 % → 97.39 % → 97.46 % |
| Php86 | packages | 15,808 | 4 → 0 → 0 | 99.97 % → 99.99 % → 99.99 % |

The parser crashed on no case. The invalid php-src sources it accepts went
from 708, 702 and 694 to 709, 706 and 699 with the first fixes (sources
main rejected for a syntax it did not know, which now parse up to a
compile-time check the parser does not make), then to 696, 692 and 685
with the follow-ups, which reject a misplaced `_` in a number (10
sources) and `__halt_compiler()` and namespaces where Zend forbids them.
On the same cases nikic/php-parser rejects no valid source and accepts
1,019, 901 and 726 invalid php-src sources and 17, 2 and 1 invalid
package sources.

The cases each fix came from are kept as regression tests in
`tests/Integration/ConformanceCorpusRegressionTest.php`.

## Known divergences

Valid sources the parser still rejects, three per target:

- `assert(0 && ($a = function (…, $c) use ($c) {…}))`: Zend folds
  `0 && …` before it compiles the right operand and never checks the
  closure; the parser reports the parameter the closure also captures
  (`expect_015`, 2 sources).
- A nesting deeper than the parser's recursion limit (`stack_limit_013`):
  the limit is a resource limit, by design (ADR-013).

Invalid sources the parser accepts: about 690 php-src cases per target
and one package source, a `declare(strict_types=1)` after inline HTML in
a test fixture of phpunit/php-code-coverage. Most are compile-time checks
Zend makes and the parser does not: the largest groups are attribute
targets and `#[\Override]` (which need the class hierarchy), `self` and
`parent` outside a class, repeated modifiers, the place of
`declare(strict_types=1)`, magic method signatures and property
redeclarations. A few are syntax Zend's scanner reads more strictly:
heredoc body indentation (16 sources), `\u{}` escapes without a valid
code point (6) and `exit` or `die` as a constant name (4). The report
lists them by message.

## Limits

- `php -l` compiles and does not run: a runtime error is not a rejection.
- The parser sees one file. Checks that need other files or the classes of
  the program are out of its reach, and so are the php-src cases that
  depend on them.
- php-src's tests seek the compiler's edge cases on purpose; the packages
  show code as it is written. The two are reported apart.
- The nikic/php-parser columns are a reference, not a target: nikic does
  not make most compile-time checks either.
