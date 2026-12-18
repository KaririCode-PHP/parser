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
    'single placeholder trailing comma' => 'function f($a) {} $g = f(?,);',
    'rest placeholder trailing comma' => 'function f($a, $b) {} $g = f(1, ...,);',
    'first class callable trailing comma' => 'function f($a) {} $g = f(...,);',
    'multiple rest placeholders' => 'function f($a) {} $g = f(..., ...);',
    'named rest placeholder' => 'function f($a) {} $g = f(a: ...);',
    'named placeholder trailing comma' => 'function f($a) {} $g = f(a: ?,);',
    'named followed by rest' => 'function f($a, $b) {} $g = f(a: 1, ...);',
    'named then positional placeholder' => 'function f($a, $b) {} $g = f(a: 1, ?);',
    'duplicate named placeholder' => 'function f($a) {} $g = f(a: ?, a: 1);',
    'parenthesized receiver' => 'class C { function f($a) {} } $c = new C; $g = ($c?->f)(?);',
    'nullsafe chain subscript' => '$c = null; $g = $c?->items[0]->f(?);',
    'grouped nullsafe receiver' => 'class C { function f($a) {} } $c = null; $g = ($c?->child)->f(?);',
    'static method' => 'class C { static function f($a) {} } $g = C::f(?);',
    'dynamic callable' => '$f = function ($a) {}; $g = $f(?);',
    'by-reference parameter' => 'function f(&$a) {} $g = f(?);',
    'variadic parameter' => 'function f(...$a) {} $g = f(?, ...);',
    'unknown parameter name' => 'function f($a) {} $g = f(unknown: ?);',
    'too many placeholders' => 'function f($a) {} $g = f(?, ?);',
    'missing required parameters' => 'function f($a, $b) {} $g = f(?);',
    'optional parameter' => 'function f($a, $b = 2) {} $g = f(?);',
    'constructor partial' => 'class C { function __construct($a) {} } $g = new C(?);',
    'language construct' => '$g = isset(?);',
    'constant static partial' => 'class C { static function f($a) {} const F = self::f(?); } C::F;',
    'constant dynamic method' => 'class C { const F = $c->f(?); }',
];
$parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
$rows = [];
foreach ($cases as $id => $body) {
    $source = '<?php ' . $body;
    $path = tempnam(sys_get_temp_dir(), 'zend86-pfa-');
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
