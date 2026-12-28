<?php

declare(strict_types=1);

// Diagnostic workloads only. Run once per process, outside the competition.
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;

require __DIR__ . '/bootstrap.php';

$mode = $argv[1] ?? '';
$source = match ($mode) {
    'editor' => '<?php function edit(string $name) { return $name->',
    'recovery' => '<?php $x = ; echo 42;',
    'syntax', 'semantic', 'cache-hit', 'cache-miss' => '<?php function increment(int $x): int { return $x + 1; }',
    default => throw new InvalidArgumentException('Unknown workload'),
};
benchmarkApi(PhpParser::class);
if ($mode === 'semantic') {
    benchmarkApi(NameBinder::class, PhpTypeChecker::class);
}
$parser = $mode === 'semantic' ? new PhpParser(new NameBinder(), new PhpTypeChecker()) : new PhpParser();
$config = new ParseConfig(optimize: str_starts_with($mode, 'cache-'));
$invalid = in_array($mode, ['editor', 'recovery'], true);
$elapsed = [];
$memory = [];
for ($i = 0; $i <= 1000; ++$i) {
    $input = $mode === 'cache-miss' ? $source . ' //' . $i : $source;
    $start = hrtime(true);
    $result = $parser->parse($input, $config);
    $elapsed[] = hrtime(true) - $start;
    if ($result->hasErrors() !== $invalid || $result->ast === null) {
        throw new RuntimeException('Unexpected lifecycle result');
    }
    unset($result);
    if (in_array($i, [0, 100, 1000], true)) {
        gc_collect_cycles();
        $memory[$i] = memory_get_usage();
    }
}
echo json_encode([
    'mode' => $mode, 'php' => PHP_VERSION, 'revision' => trim((string) shell_exec('git rev-parse HEAD')),
    'first_parse_ns' => array_shift($elapsed), 'warm_ns' => $elapsed, 'retained_bytes' => $memory,
], JSON_THROW_ON_ERROR), PHP_EOL;
