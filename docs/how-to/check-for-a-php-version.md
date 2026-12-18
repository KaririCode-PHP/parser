# How to check code against a PHP version

Parse for the PHP version your code has to run on, 8.4, 8.5 or 8.6, so that
syntax added by a later version is an error, the deprecations of that version
come as warnings and, with the semantic passes on, the compile-time checks of
PHP's compiler are made too. At the end, a script that checks every file of a
directory, to run in CI.

## Choose the target version

`ParseConfig::$targetVersion` is the version the source is checked against,
whatever version of PHP runs the parser. The default is the newest,
`PhpVersion::Php86`. Syntax the target does not have is reported with
diagnostic 9631, which names the version that added it:

```php
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\ValueObject\ParseConfig;

$source = '<?php $slug = $title |> trim(...);';   // the pipe operator, PHP 8.5
$parser = new PhpParser();

$for84 = $parser->parse($source, new ParseConfig(targetVersion: PhpVersion::Php84));

assert($for84->diagnostics->errors()[0]->code === 9631);
assert($for84->diagnostics->errors()[0]->message === 'Pipe operator requires PHP 8.5');

assert($parser->parse($source, new ParseConfig(targetVersion: PhpVersion::Php85))->hasErrors() === false);
assert($parser->parse($source)->hasErrors() === false);   // the default target, 8.6
```

The check is made on the tree, not by a lexer of the older version, so it
covers what the [PHP 8.5](../usage.md#php-85) and
[PHP 8.6](../usage.md#php-86) sections of the usage guide list, not every
difference in how an older PHP read a source.

## See the deprecations of the target

What a version deprecates at compile time is reported as a warning, code
9630, for the targets that deprecate it. A warning is not an error, so
`hasErrors()` stays false:

```php
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\Severity;
use KaririCode\Parser\ValueObject\ParseConfig;

$source = '<?php $count = (integer) $value;';
$parser = new PhpParser();

$for84 = $parser->parse($source, new ParseConfig(targetVersion: PhpVersion::Php84));
$for85 = $parser->parse($source, new ParseConfig(targetVersion: PhpVersion::Php85));

assert($for84->diagnostics->isEmpty());   // (integer) is deprecated from 8.5 on

$warning = $for85->diagnostics->all()[0];

assert($warning->code === 9630);
assert($warning->severity === Severity::Warning);
assert($warning->message === 'Non-canonical cast (integer) is deprecated, use the (int) cast instead');
assert($for85->hasErrors() === false);
```

## Add the checks of PHP's compiler

Some errors are not in the syntax: a property hook without a body in a class
that is not abstract, a method incompatible with the one it overrides. PHP's
compiler reports them when it compiles the file, so `php -l` rejects the file.
The parser makes the same checks when it is built with its binder and type
checker:

```php
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;

$parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
$source = '<?php class A { function f(int $x) {} } class B extends A { function f(string $x) {} }';

$error = $parser->parse($source)->diagnostics->errors()[0];

assert($error->code === 9819);
assert($error->message === 'Declaration of B::f(string $x) must be compatible with A::f(int $x)');

// Without them, the same source is valid syntax.
assert((new PhpParser())->parse($source)->hasErrors() === false);
```

`ParseConfig::$bind` and `ParseConfig::$typeCheck` turn the two passes off
for one parse of such a parser. The checks follow Zend's for each target
version, with Zend's messages, but they are a selection:
[conformance](../quality/conformance.md) lists those the parser does not make
yet, measured against php-src's tests and popular packages.

## Check a whole directory in CI

This script parses every `.php` file under a directory for one target and
exits with status 1 if any of them has an error or a warning, printing each:

```php
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\Severity;
use KaririCode\Parser\ValueObject\ParseConfig;

$directory = $argv[1] ?? 'src';
$config = new ParseConfig(targetVersion: PhpVersion::Php84);
$parser = new PhpParser();
$problems = [];

$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

foreach ($files as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }

    $result = $parser->parse((string) file_get_contents($file->getPathname()), $config);

    foreach ($result->diagnostics->all() as $diagnostic) {
        if ($diagnostic->severity === Severity::Error || $diagnostic->severity === Severity::Warning) {
            $problems[] = sprintf('%s:%d: %s', $file->getPathname(), $diagnostic->span->start->line, $diagnostic->message);
        }
    }
}

echo implode(PHP_EOL, $problems), $problems === [] ? '' : PHP_EOL;
exit($problems === [] ? 0 : 1);
```

One parser serves every file: `parse()` starts each source afresh. Hints are
left out because they describe the repairs of errors already reported.

## Related

- [`PhpVersion`](../../src/Enum/PhpVersion.php) and
  [`ParseConfig`](../../src/ValueObject/ParseConfig.php) in the API
  reference.
- [ADR-016](../ADR/ADR-016-write-contexts-and-deprecations.md): write
  contexts and compile-time deprecations, by target version.
- [ADR-018](../ADR/ADR-018-compile-time-class-linking.md): which classes are
  checked as Zend links them.
- [PHP 8.6 readiness](../quality/php86-readiness.md): each change of PHP 8.6
  and what the parser does with it.
