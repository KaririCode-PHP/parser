<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;

// Fixed self-contained programs. Never execute arbitrary parser input.
// This is an exploratory oracle, not a passing conformance gate.
if (PHP_VERSION_ID < 80600 || PHP_VERSION_ID >= 80700) {
    throw new RuntimeException('Requires Zend PHP 8.6.');
}
$cases = [
    'unused trait' => 'trait T { #[\Override] const X = 1; }',
    'trait without inherited constant' => 'trait T { #[\Override] const X = 1; } class C { use T; } C::X;',
    'trait matching parent' => 'class P { const X = 1; } trait T { #[\Override] const X = 2; } class C extends P { use T; } C::X;',
    'trait matching interface' => 'interface I { const X = 1; } trait T { #[\Override] const X = 2; } class C implements I { use T; } C::X;',
    'trait nested in trait' => 'trait T { #[\Override] const X = 1; } trait U { use T; } class C { use U; } C::X;',
    'trait nested matching parent' => 'class P { const X = 1; } trait T { #[\Override] const X = 2; } trait U { use T; } class C extends P { use U; } C::X;',
    'same class direct trait constant' => 'trait T { const X = 1; } class C { use T; #[\Override] const X = 1; } C::X;',
    'inherited trait constant' => 'trait T { const X = 1; } class P { use T; } class C extends P { #[\Override] const X = 2; } C::X;',
    'private inherited trait constant' => 'trait T { private const X = 1; } class P { use T; } class C extends P { #[\Override] const X = 2; } C::X;',
    'conditional class missing' => 'if (true) { class C { #[\Override] const X = 1; } } C::X;',
    'conditional class not executed' => 'if (false) { class C { #[\Override] const X = 1; } }',
    'conditional parent matched' => 'if (true) { class P { const X = 1; } class C extends P { #[\Override] const X = 2; } } C::X;',
    'anonymous class missing' => '$c = new class { #[\Override] const X = 1; };',
    'anonymous class matching parent' => 'class P { const X = 1; } $c = new class extends P { #[\Override] const X = 2; };',
];
$parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
$rows = [];
foreach ($cases as $id => $body) {
    $source = '<?php ' . $body;
    $path = tempnam(sys_get_temp_dir(), 'zend86-trait-');
    if ($path === false) {
        throw new RuntimeException('Unable to create oracle fixture');
    }
    try {
        if (file_put_contents($path, $source) !== strlen($source)) {
            throw new RuntimeException('Unable to write oracle fixture');
        }
        $oracles = [];
        foreach (['lint' => ' -n -l ', 'runtime' => ' -n '] as $name => $args) {
            $output = [];
            $status = -1;
            exec(escapeshellarg(PHP_BINARY) . $args . escapeshellarg($path) . ' 2>&1', $output, $status);
            if (!in_array($status, [0, 255], true)) {
                throw new RuntimeException('Unexpected Zend status: ' . $status);
            }
            $oracles[$name] = ['accepted' => $status === 0, 'output' => implode("\n", $output)];
        }
        $result = $parser->parse($source, new ParseConfig(targetVersion: PhpVersion::Php86));
        $rows[] = ['id' => $id, 'source_sha256' => hash('sha256', $source), 'zend' => $oracles,
            'parser_accepted' => !$result->hasErrors(),
            'diagnostics' => array_map(static fn($d): array => [$d->code, $d->message], $result->diagnostics->errors())];
    } finally {
        unlink($path);
    }
}
echo json_encode(
    ['php' => PHP_VERSION, 'diagnostic_only' => true, 'cases' => $rows,
        'runtime_differences' => count(array_filter($rows, static fn(array $r): bool => $r['zend']['runtime']['accepted'] !== $r['parser_accepted']))],
    JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT,
), PHP_EOL;
