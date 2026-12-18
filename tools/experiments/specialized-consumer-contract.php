<?php

declare(strict_types=1);

require __DIR__ . '/../quality/bootstrap.php';
require __DIR__ . '/specialized-consumers.php';

use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;

$parser = new PhpParser();
$config = new ParseConfig(bind: false, typeCheck: false, targetVersion: PhpVersion::Php86);
$source = '<?php namespace A { class C { public int $x; const K=1; public function f(public int $bad=1) {} } enum E { case X; } function g() {} } namespace B { function g() {} }';
// Use a valid promoted constructor in the primary fixture.
$source = str_replace('function f(public int $bad=1)', 'function __construct(public int $bad=1)', $source);
$result = $parser->parse($source, $config);
$ref = specializedConsumers($result, $source, false);
$fused = specializedConsumers($result, $source, true);
if ($ref !== $fused || $result->hasErrors()) {
    throw new RuntimeException('Directed outline fixture failed');
}
$expected = ['namespace:A', 'class:C', 'property:x', 'class-constant:K', 'method:__construct', 'promoted-parameter:bad', 'enum:E', 'enum-case:X', 'function:g', 'namespace:B', 'function:g'];
$actual = array_map(static fn(array $s): string => $s['kind'] . ':' . ltrim((string) $s['name'], '$'), $fused['symbols']);
if ($actual !== $expected || $fused['symbols'][8]['parents'][0][1] !== 'A'
    || $fused['symbols'][10]['parents'][0][1] !== 'B'
    || $fused['symbols'][4]['parents'][1][1] !== 'C') {
    throw new RuntimeException('Outline occurrences or lexical ancestry mismatch: ' . json_encode($actual));
}
foreach ($fused['symbols'] as $symbol) {
    if ($symbol['span'][0][0] > $symbol['span'][1][0] || $symbol['span'][1][0] > strlen($source)) {
        throw new RuntimeException('Invalid outline span');
    }
}
foreach (['<?php function f( { return ;', "<?php\n\$x='é😀'; function f( {", '<?php $x = new class { public function f() {} };'] as $fixture) {
    $result = $parser->parse($fixture, $config);
    if (specializedConsumers($result, $fixture, false) !== specializedConsumers($result, $fixture, true)) {
        throw new RuntimeException('Directed error/anonymous fixture mismatch');
    }
}
echo "Directed consumer contracts passed\n";
