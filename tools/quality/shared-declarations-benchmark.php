<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Semantic\NameBinder;
use KaririCode\Parser\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;

$root = $argv[1];
$mode = $argv[2] ?? 'corpus';
$samples = (int) ($argv[3] ?? 8);
if (!in_array($mode, ['corpus', 'repeated', 'unique', 'namespace-heavy'], true) || $samples < 1 || $samples > 50) {
    throw new InvalidArgumentException('Invalid experiment');
}
$inputs = [];
if ($mode === 'corpus') {
    foreach (corpus($root) as $file) {
        $inputs[$file] = file_get_contents($file);
    }
} elseif ($mode === 'namespace-heavy') {
    foreach ([16, 64, 128] as $width) {
        $source = '<?php ';
        for ($i = 0; $i < $width; ++$i) {
            $source .= ' namespace N' . $i . ' { use \NoDiscard as ND; use \Override as O; '
                . '#[ND] function f(int $x): int { return $x; } '
                . 'class P { #[ND] public static function g($x): int { return 1; } } '
                . 'class C extends P {} f(1); $a = f(?); C::g(1); $b = C::g(?); }';
        }
        $inputs['width-' . $width] = $source;
    }
} else {
    foreach ([8, 32, 128] as $depth) {
        $code = '<?php class C0 { #[\NoDiscard] public static function run(int $x): int { return $x; } }';
        for ($i = 1; $i <= $depth; ++$i) {
            $code .= ' class C' . $i . ' extends C' . ($i - 1) . ' {}';
        }
        for ($i = 0; $i < 500; ++$i) {
            $member = $mode === 'repeated' ? 'run' : 'missing' . $i;
            $code .= ' C' . $depth . '::' . $member . '(1); $p = C' . $depth . '::' . $member . '(?);';
        }
        $inputs['depth-' . $depth] = $code;
    }
}
$fixtures = [
    'override-alias' => '<?php namespace X; use Override as O; class P { const V = 1; } class C extends P { #[O] const V = 2; #[O] const M = 3; }',
    'override-trait' => '<?php trait T { #[\Override] const V = 1; } class C { use T; }',
    'override-conditional' => '<?php if (true) { class C { #[\Override] const V = 1; } }',
    'override-anonymous' => '<?php $x = new class { #[\Override] const V = 1; };',
    'override-enum' => '<?php enum E { #[\Override] case X; }',
    'nested-pfa' => '<?php function f($x,$y) {} function g() { return f(?); }',
    'unbraced' => '<?php namespace A; use \NoDiscard as D; #[D] function f($a): int { return 1; } f(1); $a=f(?); namespace B; use function A\f as x; x(1); $b=x(?);',
    'grouped-import' => '<?php namespace A; use \{NoDiscard as D, Override as O}; #[D] function f($a): int { return 1; } f(1); $a=f(?);',
    'duplicate-method' => '<?php class A { #[\NoDiscard] public static function f($x): int { return 1; } public static function F($x,$y) {} } A::f(1); A::f(?);',
    'late-import' => '<?php namespace A; #[D] function f($a): int { return 1; } use \NoDiscard as D; f(1); $a=f(?);',
    'mixed-namespace' => '<?php namespace A { function f($a) {} } namespace B; use function A\f; f(?,?);',
    'duplicate' => '<?php class C { #[\NoDiscard] public static function f($x): int { return 1; } } class C {} C::f(1); C::f(?);',
    'cycle' => '<?php class A extends B {} class B extends A {} A::f(1); A::f(?);',
    'trait' => '<?php trait T { public static function f($x) {} } class A { use T; } A::f(?);',
    'private' => '<?php class A { #[\NoDiscard] private static function f($x): int { return 1; } } A::f(1); A::f(?);',
    'alias' => '<?php namespace A { class C { #[\NoDiscard] public static function f($x): int { return 1; } } } namespace B { use A\C as X; X::f(1); X::f(?); }',
    'dynamic' => '<?php $c = "C"; $c::f(?);',
    'invalid-arity' => '<?php class A { public static function f($x, $y) {} } class B extends A {} $g = B::f(?);',
];
$manifest = [];
foreach ($inputs as $name => $source) {
    if (!is_string($source)) {
        throw new RuntimeException('Unreadable corpus');
    }
    $manifest[] = [$name, hash('sha256', $source)];
}
$parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
$config = new ParseConfig(targetVersion: PhpVersion::Php86);
$hash = hash_init('sha256');
$diagnostics = 0;
foreach ([PhpVersion::Php84, PhpVersion::Php85, PhpVersion::Php86] as $version) {
    foreach ([$inputs, $fixtures] as $group) {
        foreach ($group as $name => $source) {
            $result = $parser->parse($source, new ParseConfig(targetVersion: $version));
            hash_update($hash, serialize([$version->name, $name, $result->ast, $result->diagnostics->all()]));
            $diagnostics += count($result->diagnostics->all());
        }
    }
}
$identity = hash_final($hash);
$times = [];
$counts = [];
for ($sample = -2; $sample < $samples; ++$sample) {
    $count = 0;
    $start = hrtime(true);
    foreach ($inputs as $source) {
        $result = $parser->parse($source, $config);
        $count += count($result->diagnostics->all());
        unset($result);
    }
    if ($sample >= 0) {
        $times[] = (hrtime(true) - $start) / 1e6;
        $counts[] = $count;
    }
}
if (count(array_unique($counts)) !== 1) {
    throw new RuntimeException('Unstable diagnostics');
}
sort($times, SORT_NUMERIC);
echo json_encode(['php' => PHP_VERSION, 'mode' => $mode, 'files' => count($inputs),
    'bytes' => array_sum(array_map('strlen', $inputs)),
    'corpus_digest' => hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR)),
    'identity_digest' => $identity, 'diagnostics' => $diagnostics, 'samples' => $samples,
    'p50_ms' => $times[(int) ceil(.5 * $samples) - 1],
    'p95_ms' => $times[(int) ceil(.95 * $samples) - 1],
    'peak_rss_bytes' => (getrusage()['ru_maxrss'] ?? 0) * 1024,
    'diagnostic_only' => true], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
