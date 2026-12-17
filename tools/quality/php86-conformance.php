<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;

if (PHP_VERSION_ID < 80600 || PHP_VERSION_ID >= 80700) {
    throw new RuntimeException('Requires Zend PHP 8.6.');
}
$cases = require dirname(__DIR__, 2) . '/tests/Fixture/php86-lint-cases.php';
// Write contexts (ADR-016) on their Zend 8.6 column; a source holding
// `$this` outside a function compiles inside a method, as recorded.
foreach (require dirname(__DIR__, 2) . '/tests/Fixture/write-context-cases.php' as $id => [$body, , , $php86]) {
    $cases['write context: ' . $id] = [str_contains($body, '$this') && !str_contains($body, 'function') ? "class Z { function g() { {$body} } }" : $body, $php86];
}
// Dereferences (DereferenceConformanceTest) on their Zend 8.6 column.
foreach (require dirname(__DIR__, 2) . '/tests/Fixture/dereference-cases.php' as $id => [$body, , , $php86]) {
    $cases['dereference: ' . $id] = [$body, $php86];
}
$parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
$rows = [];
// Enum linking may be deferred beyond lint. Only execute these fixed,
// self-contained repository fixtures, never arbitrary corpus files.
$runtimeCases = [
    'missing enum override (runtime)' => ['enum E { #[\Override] case A; } E::A;', false],
    'matching enum override (runtime)' => ['interface I { const A = 1; } enum E implements I { #[\Override] case A; } E::A;', true],
];
$runtimeCases = [...$runtimeCases, ...require dirname(__DIR__, 2) . '/tests/Fixture/php86-composition-cases.php'];
foreach ([...$cases, ...$runtimeCases] as $id => [$body, $expected]) {
    $runtime = isset($runtimeCases[$id]);
    $source = '<?php ' . $body;
    $path = tempnam(sys_get_temp_dir(), 'parser-zend86-');
    if ($path === false) {
        throw new RuntimeException('Cannot create lint fixture');
    }
    try {
        if (file_put_contents($path, $source) !== strlen($source)) {
            throw new RuntimeException('Cannot write lint fixture');
        }
        $output = [];
        $status = -1;
        exec(escapeshellarg(PHP_BINARY) . ($runtime ? ' -n ' : ' -n -l ') . escapeshellarg($path) . ' 2>&1', $output, $status);
        if (!in_array($status, [0, 255], true)) {
            throw new RuntimeException('Unexpected Zend status: ' . $status);
        }
        $result = $parser->parse($source, new ParseConfig(targetVersion: PhpVersion::Php86));
        $rows[] = [
            'id' => $id, 'source_sha256' => hash('sha256', $source),
            'oracle' => $runtime ? 'runtime' : 'lint', 'expected' => $expected, 'zend' => $status === 0, 'parser' => !$result->hasErrors(),
            'zend_output' => implode("\n", $output),
            'diagnostics' => array_map(static fn($d): int => $d->code, $result->diagnostics->errors()),
        ];
    } finally {
        unlink($path);
    }
}
$failures = array_filter($rows, static fn(array $row): bool => $row['expected'] !== $row['zend'] || $row['parser'] !== $row['zend']);
echo json_encode(['php' => PHP_VERSION, 'cases' => $rows, 'mismatches' => count($failures)], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
exit($failures === [] ? 0 : 1);
