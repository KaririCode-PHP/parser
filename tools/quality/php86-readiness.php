<?php

declare(strict_types=1);

// Fixed compile-time corpus. No fixture is executed.
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;

if (PHP_VERSION_ID < 80600 || PHP_VERSION_ID >= 80700) {
    throw new RuntimeException('Requires a PHP 8.6 Zend host');
}

$cases = [
    'pfa-single' => ['function f($a, $b) {} $p = f(1, ?);', true],
    'pfa-rest' => ['function f($a, $b = 2) {} $p = f(1, ...);', true],
    'pfa-two' => ['function f($a, $b = 2) {} $p = f(?, ?);', true],
    'readonly-default' => ['class C { public readonly int $x = 1; }', true],
    'readonly-class-default' => ['readonly class C { public int $x = 1; }', true],
    'enum-debug-info' => ['enum E { case A; public function __debugInfo(): array { return []; } }', true],
    'override-constant' => ['interface I { const X = 1; } class C implements I { #[\Override] const X = 2; }', true],
    'override-missing-constant' => ['class C { #[\Override] const X = 1; }', false],
    'constant-object-write' => ['const CONFIG = new stdClass(); CONFIG->debug = true;', true],
    'legacy-first-class-callable' => ['$f = strlen(...);', true],
    'legacy-ternary' => ['$x = $a ? $b : $c;', true],
];
$parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
$rows = [];
foreach ($cases as $id => [$body, $expected]) {
    $source = '<?php ' . $body;
    $path = tempnam(sys_get_temp_dir(), 'php86-lint-');
    if ($path === false) {
        throw new RuntimeException('Cannot create lint fixture');
    }
    try {
        if (file_put_contents($path, $source) !== strlen($source)) {
            throw new RuntimeException('Cannot write lint fixture');
        }
        $output = [];
        $exit = -1;
        exec(escapeshellarg(PHP_BINARY) . ' -n -l ' . escapeshellarg($path) . ' 2>&1', $output, $exit);
        if (!in_array($exit, [0, 255], true) || ($exit === 0) !== $expected) {
            throw new RuntimeException('Unexpected Zend oracle: ' . $id . ': ' . implode("\n", $output));
        }
        $result = $parser->parse($source, new ParseConfig(targetVersion: PhpVersion::Php85));
        $rows[] = ['id' => $id, 'source_sha256' => hash('sha256', $source), 'zend86_accepts' => $exit === 0,
            'target85_accepts' => !$result->hasErrors(), 'diagnostic_codes' => array_map(static fn($d): int => $d->code, $result->diagnostics->errors())];
    } finally {
        unlink($path);
    }
}
echo json_encode(['php' => PHP_VERSION, 'target' => 'Php85', 'diagnostic_only' => true, 'cases' => $rows], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
