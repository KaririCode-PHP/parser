# Mago differential

[Mago](https://github.com/carthage-software/mago) is a PHP toolchain in
Rust: parser, linter, formatter and analyzer. It is the fastest PHP
parser outside PHP userland and a reference the parser's reviews compare
against. It ships as a native binary, which CI and the assistant do not
execute; the review of the PHP 8.6 target left it out for that reason
([php86-review.md](php86-review.md)). `tools/quality/mago-differential.php`
lets the maintainer run it on the conformance corpus and set its verdicts
against Zend's and the parser's.

## What it measures

Each source of the conformance corpus ([conformance.md](conformance.md))
goes through Mago once, in its own process. Mago rejects a source when it
exits with a status other than 0, as `mago lint` does when it reports an
error (step 1 below checks it on the installed release); a source it takes
longer than `--timeout` seconds on is a timeout, one it dies on a crash. The report gives, per target and origin
(php-src, packages):

- Mago's agreement with Zend (`php -n -l` of the same minor), the valid
  sources it rejects and the invalid ones it accepts, grouped by message;
- the same for the parser, from the conformance run the harness reads;
- Mago's time per source. It includes the start of a process for each
  source, so it is not comparable with the parser's in-process passes; the
  performance comparison is `parser-competition.yml`.

`mago lint --semantics` (the default arguments) skips the linter's rules
and checks syntax and Mago's semantic structure, which is the closest to
`php -l` and to the parser with `NameBinder` and `PhpTypeChecker`.

## Running it

1. Install Mago on the machine that runs the harness, pinned to a
   release, outside this repository (the project keeps no QA tool in
   `require-dev`), as Mago's installation guide describes. Check that it
   reports a syntax error with a status other than 0:

   ```bash
   printf '<?php echo ;\n' > /tmp/x.php && mago lint --semantics /tmp/x.php; echo "status $?"
   ```

2. Fetch the corpus as `conformance.yml` does (php-src's `.phpt` files at
   the pinned tags, `tools/quality/conformance-packages.py fetch`), then
   write its sources once:

   ```bash
   php tools/quality/conformance.php extract --dir build/mago/sources \
     --phpt corpus/php-8.6.0 --phpt corpus/php-8.5.13 --phpt corpus/php-8.4.28 --tree packages=corpus/packages
   ```

3. Run the conformance corpus with the Zend of each target and the same
   options, with the semantic passes:

   ```bash
   php8.6 -d memory_limit=8G tools/quality/conformance.php run --semantic --out build/mago/results-8.6.json \
     --phpt corpus/php-8.6.0 --phpt corpus/php-8.5.13 --phpt corpus/php-8.4.28 --tree packages=corpus/packages
   ```

4. Run Mago, with its option for the target PHP version if the installed
   release has one (`mago --help` lists it; pass it in `--args`):

   ```bash
   php tools/quality/mago-differential.php run --mago "$(command -v mago)" --args "lint --semantics" \
     --sources build/mago/sources --results build/mago/results-8.6.json --out build/mago/mago-8.6.json --jobs 4
   ```

5. Write the report:

   ```bash
   php tools/quality/mago-differential.php report build/mago/mago-*.json > build/mago/report.md
   ```

`--mago` is a shell command prefix (`"vendor/bin/mago"` works too);
`--timeout` (default 10 s) bounds each source and `--jobs` (default 4)
the processes at a time.

## In CI

Only `php tools/quality/mago-differential.php self-test` runs, in the
Gates job: it drives the harness with a stub that stands for Mago (a
version, a rejection, an acceptance, a timeout) and checks the verdicts,
the messages and the report. Mago itself never runs there.
