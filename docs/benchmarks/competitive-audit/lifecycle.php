<?php

declare(strict_types=1);

require getcwd() . '/tools/quality/bootstrap.php';

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;

[$script, $engine, $path, $access] = $argv;
if (!in_array($engine, ['kariricode', 'nikic'], true)
    || !in_array($access, ['offset', 'start', 'end', 'both', 'retain'], true)) {
    throw new InvalidArgumentException('Usage: lifecycle.php kariricode|nikic path offset|start|end|both|retain');
}

$inputs = [];
foreach (is_file($path) ? [$path] : corpus($path) as $file) {
    $inputs[$file] = file_get_contents($file);
}
if ($inputs === [] || in_array(false, $inputs, true)) {
    throw new RuntimeException('Empty or unreadable input');
}
$stages = [];
function stage(string $name, Closure $operation): mixed
{
    global $stages;
    memory_reset_peak_usage();
    $start = hrtime(true);
    $value = $operation();
    $stages[$name] = [
        'ms' => (hrtime(true) - $start) / 1e6,
        'live' => memory_get_usage(false),
        'allocated' => memory_get_usage(true),
        'peak_live' => memory_get_peak_usage(false),
        'peak_allocated' => memory_get_peak_usage(true),
        'rss_peak' => getrusage()['ru_maxrss'] * 1024,
    ];

    return $value;
}

function walk(Node|\PhpParser\Node|array $value, Closure $visit): void
{
    if (is_array($value)) {
        foreach ($value as $element) {
            if ($element instanceof \PhpParser\Node || $element instanceof Node || is_array($element)) {
                walk($element, $visit);
            }
        }
        return;
    }
    $visit($value);
    if ($value instanceof Node) {
        walk($value->children(), $visit);
    } else {
        foreach ($value->getSubNodeNames() as $name) {
            $child = $value->{$name};
            if ($child instanceof \PhpParser\Node || is_array($child)) {
                walk($child, $visit);
            }
        }
    }
}

$parser = $engine === 'kariricode' ? new PhpParser() : nikic();
$config = new ParseConfig(bind: false, typeCheck: false);
$sourceBytes = array_sum(array_map('strlen', $inputs));
$inputDigest = hash('sha256', json_encode(array_map('sha256Source', $inputs), JSON_THROW_ON_ERROR));
stage('ready', static fn() => null);
$asts = stage('parse', static function () use ($parser, $inputs, $config): array {
    $trees = [];
    foreach ($inputs as $path => $source) {
        if ($parser instanceof PhpParser) {
            $result = $parser->parse($source, $config);
            if ($result->hasErrors() || $result->ast === null) {
                throw new RuntimeException("Rejected {$path}");
            }
            $trees[] = $result->ast;
        } else {
            $trees[] = $parser->parse($source) ?? throw new RuntimeException("Rejected {$path}");
        }
    }

    return $trees;
});
unset($inputs, $parser);
stage('retained', static fn() => null);
$nodes = 0;
stage('traverse', static function () use ($asts, &$nodes): void {
    walk($asts, static function () use (&$nodes): void { ++$nodes; });
});
if ($access === 'retain') {
    stage('release', static function () use (&$asts): void { $asts = []; });
    $cycles = stage('gc', static fn() => gc_collect_cycles());
    echo json_encode([
        'build' => PHP_VERSION, 'engine' => $engine, 'access' => $access, 'nodes' => $nodes,
        'bytes' => $sourceBytes, 'input_digest' => $inputDigest, 'collected_cycles' => $cycles,
        'stages' => $stages,
    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
    exit;
}
$checksum = 0;
stage('access_' . $access, static function () use ($asts, $access, &$checksum): void {
    walk($asts, static function (Node|\PhpParser\Node $node) use ($access, &$checksum): void {
        if ($node instanceof Node) {
            $span = $node->span();
            $checksum += match ($access) {
                'offset' => $span->startOffset + $span->endOffset,
                'start' => $span->start->line + $span->start->column,
                'end' => $span->end->line + $span->end->column,
                'both' => $span->start->line + $span->start->column + $span->end->line + $span->end->column,
            };
        } else {
            $checksum += match ($access) {
                'offset' => $node->getStartFilePos() + $node->getEndFilePos(),
                'start' => $node->getStartLine(),
                'end' => $node->getEndLine(),
                'both' => $node->getStartLine() + $node->getEndLine(),
            };
        }
    });
});
$wire = stage('serialize', static fn() => serialize($asts));
$wireBytes = strlen($wire);
$copy = stage('deserialize', static fn() => unserialize($wire));
if (!is_array($copy) || count($copy) !== count($asts)) {
    throw new RuntimeException('Deserialized root count differs');
}
stage('release_copy_and_wire', static function () use (&$wire, &$copy): void { $wire = $copy = null; });
$prettyBytes = stage('pretty', static function () use ($asts, $engine): int {
    $printer = $engine === 'kariricode' ? new PrettyPrinter() : new \PhpParser\PrettyPrinter\Standard();
    $bytes = 0;
    foreach ($asts as $ast) {
        $bytes += strlen($printer instanceof PrettyPrinter ? $printer->printFile($ast) : $printer->prettyPrintFile($ast));
    }

    return $bytes;
});
stage('release', static function () use (&$asts): void { $asts = []; });
$cycles = stage('gc', static fn() => gc_collect_cycles());
echo json_encode([
    'build' => PHP_VERSION, 'engine' => $engine, 'access' => $access, 'nodes' => $nodes,
    'bytes' => $sourceBytes, 'input_digest' => $inputDigest, 'checksum' => $checksum,
    'serialized_bytes' => $wireBytes, 'pretty_bytes' => $prettyBytes,
    'collected_cycles' => $cycles, 'stages' => $stages,
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;

function sha256Source(string $source): string
{
    return hash('sha256', $source);
}
