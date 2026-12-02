<?php

declare(strict_types=1);

use KaririCode\Parser\AST\Decl\ClassNode;
use KaririCode\Parser\AST\Decl\EnumNode;
use KaririCode\Parser\AST\Decl\FunctionNode;
use KaririCode\Parser\AST\Decl\InterfaceNode;
use KaririCode\Parser\AST\Decl\MethodNode;
use KaririCode\Parser\AST\Decl\TraitNode;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;

$engine = $argv[1] ?? '';
$autoload = $argv[2] ?? '';
$manifest = $argv[3] ?? '';
$mode = $argv[4] ?? 'measure';
if (!in_array($engine, ['kariri', 'nikic'], true) || !in_array($mode, ['measure', 'verify'], true)) {
    throw new InvalidArgumentException('Invalid engine or mode');
}
require $autoload;

function commonDeclarations(array $roots, string $engine): array
{
    $records = [];
    $pending = $roots;
    while ($pending !== []) {
        $node = array_pop($pending);
        if ($engine === 'kariri' && $node instanceof Node) {
            $kind = match (true) {
                $node instanceof ClassNode && !$node->isAnonymous() => 'class',
                $node instanceof InterfaceNode => 'interface',
                $node instanceof TraitNode => 'trait',
                $node instanceof EnumNode => 'enum',
                $node instanceof FunctionNode => 'function',
                $node instanceof MethodNode => 'method',
                default => null,
            };
            if ($kind !== null) {
                $records[] = $kind . ':' . $node->name();
            }
            foreach ($node->children() as $child) {
                $pending[] = $child;
            }
        } elseif ($node instanceof \PhpParser\Node) {
            $kind = match (true) {
                $node instanceof \PhpParser\Node\Stmt\Class_ && $node->name !== null => 'class',
                $node instanceof \PhpParser\Node\Stmt\Interface_ => 'interface',
                $node instanceof \PhpParser\Node\Stmt\Trait_ => 'trait',
                $node instanceof \PhpParser\Node\Stmt\Enum_ => 'enum',
                $node instanceof \PhpParser\Node\Stmt\Function_ => 'function',
                $node instanceof \PhpParser\Node\Stmt\ClassMethod => 'method',
                default => null,
            };
            if ($kind !== null) {
                $records[] = $kind . ':' . $node->name->toString();
            }
            foreach ($node->getSubNodeNames() as $field) {
                $value = $node->$field;
                if ($value instanceof \PhpParser\Node) {
                    $pending[] = $value;
                } elseif (is_array($value)) {
                    foreach ($value as $child) {
                        if ($child instanceof \PhpParser\Node) {
                            $pending[] = $child;
                        }
                    }
                }
            }
        }
    }
    sort($records, SORT_STRING);

    return $records;
}

$entries = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
$inputs = [];
$bytes = 0;
foreach ($entries as $entry) {
    $source = file_get_contents($entry['path']);
    if ($source === false || hash('sha256', $source) !== $entry['sha256']) {
        throw new RuntimeException('Manifest source mismatch');
    }
    $inputs[$entry['id']] = $source;
    $bytes += strlen($source);
}
if ($inputs === []) {
    throw new RuntimeException('Empty corpus');
}
$parser = $engine === 'kariri' ? new PhpParser() : (new \PhpParser\ParserFactory())->createForVersion(\PhpParser\PhpVersion::fromString('8.4'));
$config = $engine === 'kariri' ? new ParseConfig(bind: false, typeCheck: false, targetVersion: PhpVersion::Php84) : null;
$times = [];
$acceptance = null;
$observations = [];
$rounds = $mode === 'verify' ? 1 : 8;
for ($sample = 0; $sample < $rounds; ++$sample) {
    $accepted = [];
    $started = hrtime(true);
    foreach ($inputs as $id => $source) {
        if ($engine === 'kariri') {
            $result = $parser->parse($source, $config);
            $ok = $result->ast !== null && !$result->hasErrors();
            $roots = $result->ast === null ? [] : [$result->ast];
        } else {
            try {
                $result = $parser->parse($source);
                $ok = $result !== null;
                $roots = $result ?? [];
            } catch (\PhpParser\Error) {
                $ok = false;
                $roots = [];
            }
        }
        $accepted[$id] = $ok;
        if ($mode === 'verify') {
            $observations[$id] = ['accepted' => $ok, 'declarations' => $ok ? commonDeclarations($roots, $engine) : []];
        }
        unset($result, $roots);
    }
    $elapsed = (hrtime(true) - $started) / 1e6;
    if ($acceptance !== null && $acceptance !== $accepted) {
        throw new RuntimeException('Unstable acceptance');
    }
    $acceptance = $accepted;
    if ($sample >= 2) {
        $times[] = $elapsed;
    }
}
sort($times, SORT_NUMERIC);
$report = [
    'engine' => $engine,
    'php' => PHP_VERSION,
    'version' => $engine === 'nikic' ? \Composer\InstalledVersions::getPrettyVersion('nikic/php-parser') : 'working-tree',
    'reference' => $engine === 'nikic' ? \Composer\InstalledVersions::getReference('nikic/php-parser') : null,
    'target' => '8.4',
    'opcache_cli' => ini_get('opcache.enable_cli'),
    'jit' => ini_get('opcache.jit'),
    'files' => count($inputs),
    'bytes' => $bytes,
    'manifest_sha256' => hash_file('sha256', $manifest),
    'acceptance' => $acceptance,
    'accepted' => count(array_filter($acceptance)),
];
if ($mode === 'verify') {
    $report['observations'] = $observations;
} else {
    $report['p50_ms'] = $times[2];
    $report['p95_ms'] = $times[5];
    $report['samples_ms'] = $times;
    $report['peak_rss_bytes'] = getrusage()['ru_maxrss'] * 1024;
}
echo json_encode($report, JSON_THROW_ON_ERROR), PHP_EOL;
