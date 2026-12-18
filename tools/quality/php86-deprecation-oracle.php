<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;

// Compile-time deprecations against Zend 8.6 (ADR-016): every fixed
// fixture is linted with all errors reported; its deprecations, without
// the function prefix of a parameter message, must equal the recorded
// 8.6 column, and so must the parser's warnings for the Php86 target.

if (PHP_VERSION_ID < 80600 || PHP_VERSION_ID >= 80700) {
    throw new RuntimeException('Requires Zend PHP 8.6');
}

$cases  = require dirname(__DIR__, 2) . '/tests/Fixture/deprecation-cases.php';
$parser = new PhpParser();
$rows   = [];

foreach ($cases as $id => [$body, , , $expected]) {
    $source = '<?php ' . $body;
    $path   = tempnam(sys_get_temp_dir(), 'parser-deprecation-');

    if ($path === false) {
        throw new RuntimeException('Unable to create fixed fixture');
    }

    try {
        if (file_put_contents($path, $source) !== strlen($source)) {
            throw new RuntimeException('Unable to write fixture');
        }

        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' -n -d error_reporting=-1 -d display_errors=1 -l ' . escapeshellarg($path) . ' 2>&1', $output);
        $zend = [];

        foreach ($output as $line) {
            if (preg_match('/\ADeprecated: (.*) in \S+ on line \d+\z/', $line, $m) === 1) {
                $zend[] = (string) preg_replace(['/\A(?:\S+::)?\S*\(\): /', '/class@anonymous\S*?\$\w+/'], ['', 'class@anonymous'], $m[1]);
            }
        }

        sort($zend);
        $result = $parser->parse($source, new ParseConfig(targetVersion: PhpVersion::Php86, bind: false, typeCheck: false));
        $ours   = array_values(array_map(static fn($d): string => $d->message, array_filter($result->diagnostics->all(), static fn($d): bool => $d->code === DiagnosticCode::DEPRECATED_SYNTAX)));
        sort($ours);
        $rows[] = ['id' => $id, 'expected' => $expected, 'zend' => $zend, 'parser' => $ours, 'parser_errors' => $result->hasErrors()];
    } finally {
        unlink($path);
    }
}

$failures = array_filter($rows, static fn(array $row): bool => $row['zend'] !== $row['expected'] || $row['parser'] !== $row['expected'] || $row['parser_errors']);
echo json_encode(['php' => PHP_VERSION, 'cases' => $rows, 'mismatches' => count($failures)], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
exit($failures === [] ? 0 : 1);
