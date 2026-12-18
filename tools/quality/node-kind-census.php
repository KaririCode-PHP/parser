<?php

declare(strict_types=1);

// Observed coverage, not a declaration that every enum case is reachable.
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/node-kind-representations.php';

use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;

$parser = new PhpParser();
$config = new ParseConfig(bind: false, typeCheck: false);
$counts = array_fill_keys(array_map(static fn(NodeKind $kind): string => $kind->name, NodeKind::cases()), 0);
$inputs = corpus($argv[1] ?? null);
$parsed = 0;
$rejected = 0;
$fixtures = [
    'control' => '<?php for ($i = 0; $i < 2; $i++) { if ($i) { break; } else { continue; } } do { echo 1; } while (false);',
    'exceptions' => '<?php try { throw new Exception(); } catch (Exception $e) { echo 1; } finally { echo 2; }',
    'declarations' => '<?php namespace A { interface I {} trait T {} enum E { case X; } class C implements I { use T; public const X = 1; public int $x { get => 1; } } }',
    'expressions' => '<?php $a = [1, 2]; $b = match ($a[0]) { 1 => 2, default => 0 }; $f = fn(int $n): int => $n + 1; $x = $obj?->f(); $y = $obj?->x;',
    'types' => '<?php function f((A&B)|null $x, ?C $y): void {}',
    'statements' => '<?php global $a; static $b = 1; unset($a); goto end; end: declare(ticks=1);',
    'strings' => '<?php echo "hello {$a[0]}";',
    'array-and-call' => '<?php $a = [1 => 2, ...$b]; [$x, $y] = $a; f(value: $x); $f = f(...); C::f(); $v = C::$p; $c = C::X;',
    'operators' => '<?php $a = $x ?? $y; $b = $x ? 1 : 2; $c = (int) $b; isset($a); empty($a); print $a; clone $x;',
    'generator' => '<?php function f() { yield 1; yield from [2]; return; }',
    'closure' => '<?php $f = function () use (&$a) { return $a; };',
    'imports-and-attributes' => '<?php namespace N; use A\B; use C\{D, E}; #[Attr(1)] function f(int $x): int { return $x; }',
    'trait-adaptations' => '<?php trait A { function f() {} } trait B { function f() {} } class C { use A, B { A::f insteadof B; B::f as g; } }',
    'loops-and-switch' => '<?php while ($x) { break; } foreach ($a as $k => $v) { continue; } switch ($x) { case 1: break; default: ; }',
    'special-expressions' => '<?php include "file.php"; eval("1;"); exit(0);',
    'inline-html' => 'before<?php echo 1; ?>after',
    'halt-compiler' => '<?php echo 1; __halt_compiler(); data <?php not code',
    'global-constant-and-spread' => '<?php const X = 1; f(...$args); ;',
    'ordinary-members-and-list' => '<?php $obj->method(); $obj->property; list($x, $y) = $values;',
    'php85-pipe' => '<?php $a |> trim(...) |> strtolower(...);',
    'php85-void' => '<?php (void) f();',
    'php85-clone-with' => '<?php clone($a, ["name" => "new"]);',
    'php85-constant-callable' => '<?php const F = [strlen(...)];',
    'php85-final-promotion' => '<?php class C { function __construct(final int $value) {} }',
    'php86-partial-application' => '<?php $f = trim(?, " ");',
];
$fixtureCounts = [];
foreach ($fixtures as $name => $source) {
    $fixtureConfig = $name === 'php86-partial-application' ? new ParseConfig(bind: false, typeCheck: false, targetVersion: PhpVersion::Php86) : $config;
    $result = $parser->parse($source, $fixtureConfig);
    if ($result->hasErrors() || $result->ast === null) {
        throw new RuntimeException('NodeKind fixture rejected: ' . $name);
    }
    $stack = [$result->ast];
    $seen = [];
    while ($stack !== []) {
        $node = array_pop($stack);
        $kind = $node->kind()->name;
        ++$counts[$kind];
        $seen[$kind] = true;
        foreach ($node->children() as $child) {
            $stack[] = $child;
        }
    }
    $fixtureCounts[$name] = array_keys($seen);
}

$recoveryCounts = [];
foreach (['<?php )', '<?php echo ;', '<?php $x = ;'] as $source) {
    $result = $parser->parse($source, $config);
    if (!$result->hasErrors()) {
        throw new RuntimeException('Malformed recovery fixture was accepted');
    }
    $stack = $result->ast === null ? [] : [$result->ast];
    while ($stack !== []) {
        $node = array_pop($stack);
        $kind = $node->kind()->name;
        ++$counts[$kind];
        $recoveryCounts[$kind] = ($recoveryCounts[$kind] ?? 0) + 1;
        foreach ($node->children() as $child) {
            $stack[] = $child;
        }
    }
}
ksort($recoveryCounts);

foreach ($inputs as $file) {
    $result = $parser->parse((string) file_get_contents($file), $config);
    if ($result->hasErrors() || $result->ast === null) {
        ++$rejected;
        continue;
    }

    ++$parsed;
    $stack = [$result->ast];
    while ($stack !== []) {
        $node = array_pop($stack);
        ++$counts[$node->kind()->name];
        foreach ($node->children() as $child) {
            $stack[] = $child;
        }
    }
}

if ($parsed === 0) {
    throw new RuntimeException('Empty observed NodeKind corpus');
}

// Record lexical references in AST implementations, excluding comments.
// No reference is evidence of a missing direct producer, not a proof of
// unreachability: dynamically selected or externally provided nodes may exist.
$references = array_fill_keys(array_keys($counts), []);
$astRoot = dirname(__DIR__, 2) . '/src/Core/AST';
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($astRoot, FilesystemIterator::SKIP_DOTS)) as $file) {
    if (!$file->isFile() || $file->getExtension() !== 'php') {
        continue;
    }
    $tokens = token_get_all((string) file_get_contents($file->getPathname()));
    $code = '';
    foreach ($tokens as $token) {
        if (!is_array($token)) {
            $code .= $token;
        } elseif (!in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
            $code .= $token[1];
        }
    }
    preg_match_all('/\bNodeKind\s*::\s*([A-Za-z_][A-Za-z0-9_]*)/', $code, $matches);
    foreach (array_unique($matches[1]) as $kind) {
        if (array_key_exists($kind, $references)) {
            $references[$kind][] = 'src/Core/AST/' . substr($file->getPathname(), strlen($astRoot) + 1);
        }
    }
}
ksort($references);
foreach ($references as &$paths) {
    sort($paths);
}
unset($paths);

ksort($counts);
$unobserved = array_keys(array_filter($counts, static fn(int $count): bool => $count === 0));
$representations = nodeKindRepresentations($parser, $config);
foreach ($representations as $kind => $evidence) {
    if (!in_array($kind, $unobserved, true) || $references[$kind] !== [] || ($counts[$evidence['representation']] ?? 0) === 0) {
        throw new RuntimeException('NodeKind representation policy no longer matches direct producers: ' . $kind);
    }
}
$unresolved = array_values(array_diff($unobserved, array_keys($representations)));
echo json_encode([
    'enum_cases' => count($counts),
    'observed_cases' => count($counts) - count($unobserved),
    'parsed_files' => $parsed,
    'rejected_files' => $rejected,
    'counts' => $counts,
    'fixture_kinds' => $fixtureCounts,
    'recovery_counts' => $recoveryCounts,
    'unobserved' => $unobserved,
    'verified_alternative_representations' => $representations,
    'unresolved' => $unresolved,
    'ast_kind_references' => $references,
    'unobserved_with_ast_reference' => array_values(array_filter($unobserved, static fn(string $kind): bool => $references[$kind] !== [])),
    'unobserved_without_ast_reference' => array_values(array_filter($unobserved, static fn(string $kind): bool => $references[$kind] === [])),
    'interpretation' => 'Direct observations are kept separate from verified alternative representations. Unresolved cases require further evidence.',
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
