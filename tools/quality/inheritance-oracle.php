<?php

declare(strict_types=1);

// Compile-time linking against Zend (ADR-018).
//
//   record <cases.php> <php8.4> <php8.5> <php8.6>
//       Lints every source of <cases.php> (name => source, or the fixture
//       itself) with each Zend binary and prints the fixture
//       tests/Fixture/inheritance-cases.php: per source, the first fatal
//       error and the deprecations of Zend 8.4, 8.5 and 8.6.
//   check
//       Under Zend 8.6: lints every fixture source again and compares
//       Zend's verdict with the 8.6 column, then the parser's with it.
//       InheritanceTest does the same for the installed Zend 8.4 or 8.5.
//
// Only fixed snippets are linted (`php -n -l`), never executed.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;

const FIXTURE = __DIR__ . '/../../tests/Fixture/inheritance-cases.php';

$mode = $argv[1] ?? '';

if ($mode === 'record' && $argc === 6) {
    /** @var array<string, string|array{string}> $cases */
    $cases   = require $argv[2];
    $sources = array_map(static fn(string|array $case): string => is_array($case) ? $case[0] : $case, $cases);
    $columns = [];

    foreach (array_slice($argv, 3) as $binary) {
        $columns[] = lint(binary: $binary, sources: $sources);
    }

    echo fixture(sources: $sources, columns: $columns);

    exit(0);
}

if ($mode === 'check') {
    if (PHP_VERSION_ID < 80600 || PHP_VERSION_ID >= 80700) {
        throw new RuntimeException('Requires Zend PHP 8.6');
    }

    /** @var array<string, array{string, array{?string, list<string>}, array{?string, list<string>}, array{?string, list<string>}}> $cases */
    $cases    = require FIXTURE;
    $sources  = array_map(static fn(array $case): string => $case[0], $cases);
    $zend     = lint(binary: PHP_BINARY, sources: $sources);
    $parser   = new PhpParser(new NameBinder(), new PhpTypeChecker());
    $failures = 0;

    foreach ($cases as $name => $case) {
        foreach (['Zend' => $zend[$name], 'parser' => ours(parser: $parser, source: $case[0], version: PhpVersion::Php86)] as $who => $verdict) {
            if ($verdict !== $case[3]) {
                ++$failures;
                echo "{$name}: {$who} " . json_encode($verdict, JSON_UNESCAPED_SLASHES) . ', recorded ' . json_encode($case[3], JSON_UNESCAPED_SLASHES) . "\n";
            }
        }
    }

    echo count($cases) . " sources, {$failures} differences\n";

    exit($failures === 0 ? 0 : 1);
}

fwrite(STDERR, "Usage: php tools/quality/inheritance-oracle.php record <cases.php> <php8.4> <php8.5> <php8.6> | check\n");

exit(2);

/**
 * The first fatal error and the deprecations Zend raises linting each source.
 *
 * @param array<string, string> $sources
 *
 * @return array<string, array{?string, list<string>}>
 */
function lint(string $binary, array $sources): array
{
    $dir = sys_get_temp_dir() . '/parser-inheritance-' . bin2hex(random_bytes(6));

    if (!mkdir($dir)) {
        throw new RuntimeException("Unable to create {$dir}");
    }

    $paths = [];

    foreach ($sources as $name => $source) {
        $path = $dir . '/' . count($paths) . '.php';
        file_put_contents($path, '<?php ' . $source);
        $paths[$path] = $name;
    }

    $output = [];
    exec(escapeshellarg($binary) . ' -n -d error_reporting=-1 -d display_errors=1 -l ' . implode(' ', array_map(escapeshellarg(...), array_keys($paths))) . ' 2>&1', $output);
    $verdicts = array_fill_keys(array_values($paths), [null, []]);

    foreach ($output as $line) {
        if (preg_match('/\A(Fatal error|Deprecated): (.*) in (\S+) on line \d+\z/', $line, $m) !== 1 || !isset($paths[$m[3]])) {
            continue;
        }

        $name = $paths[$m[3]];
        // An anonymous class as conformance.php reads it: Zend prints the
        // name up to its NUL byte, or since 8.6.1 the whole of it, with the
        // file and the position the parser cannot know.
        $m[2] = (string) preg_replace('/class@anonymous\S*?\$\w+/', 'class@anonymous', $m[2]);

        if ($m[1] === 'Deprecated') {
            // Without the function prefix of a parameter message, as
            // conformance.php and DeprecationTest compare them.
            $verdicts[$name][1][] = (string) preg_replace('/\A(?:\S+::)?\S*\(\): /', '', $m[2]);
        } else {
            $verdicts[$name][0] ??= $m[2];
        }
    }

    foreach ($paths as $path => $name) {
        unlink($path);
        sort($verdicts[$name][1]);
    }

    rmdir($dir);

    return $verdicts;
}

/**
 * The parser's verdict, as lint() reports Zend's: its first error and its deprecations.
 *
 * @return array{?string, list<string>}
 */
function ours(PhpParser $parser, string $source, PhpVersion $version): array
{
    $result = $parser->parse('<?php ' . $source, new ParseConfig(targetVersion: $version));
    $errors = $result->diagnostics->errors();
    $deps   = [];

    foreach ($result->diagnostics->all() as $diagnostic) {
        if ($diagnostic->code === DiagnosticCode::DEPRECATED_SYNTAX) {
            $deps[] = $diagnostic->message;
        }
    }

    sort($deps);

    return [$errors === [] ? null : $errors[0]->message, $deps];
}

/**
 * @param array<string, string>                                 $sources
 * @param list<array<string, array{?string, list<string>}>>      $columns
 */
function fixture(array $sources, array $columns): string
{
    $lines = [];

    foreach ($sources as $name => $source) {
        $cells = [var_export($source, true)];

        foreach ($columns as $column) {
            [$error, $deprecations] = $column[$name];
            $cells[] = '[' . var_export($error, true) . ', [' . implode(', ', array_map(static fn(string $d): string => var_export($d, true), $deprecations)) . ']]';
        }

        $lines[] = '    ' . var_export($name, true) . ' => [' . implode(', ', $cells) . '],';
    }

    return <<<'PHP'
        <?php

        declare(strict_types=1);

        // Compile-time linking (ADR-018): each source, then what Zend 8.4, 8.5
        // and 8.6 report linting it (`php -n -l`, error_reporting -1): the first
        // fatal error, or null, and the deprecations, sorted. Recorded from Zend
        // 8.4.28, 8.5.13 and 8.6.0 by tools/quality/inheritance-oracle.php.
        // InheritanceTest checks the parser against every column and the
        // installed Zend 8.4 or 8.5 against its own; the oracle's `check` mode
        // checks Zend 8.6.

        return [

        PHP . implode("\n", $lines) . "\n];\n";
}
