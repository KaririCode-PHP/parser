<?php

declare(strict_types=1);

require __DIR__ . '/../quality/bootstrap.php';

use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Semantic\NameBinder;
use KaririCode\Parser\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;

$root = $argv[1] ?? 'src';
$mode = $argv[2] ?? 'identity';
$samples = (int) ($argv[3] ?? 10);
$inputs = [];
$manifest = [];
foreach (corpus($root) as $file) {
    $source = file_get_contents($file);
    if ($source === false) {
        throw new RuntimeException('Unreadable source');
    }
    $inputs[$file] = $source;
    $manifest[] = [$file, hash('sha256', $source)];
}
if ($inputs === []) {
    throw new RuntimeException('Empty corpus');
}
$meta = ['php' => PHP_VERSION, 'files' => count($inputs), 'bytes' => array_sum(array_map('strlen', $inputs)),
    'corpus_digest' => hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR))];
$parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
if ($mode === 'identity') {
    $fixtures = [
        'pratt-precedence' => '<?php $a = !$b = 1; $c = 2 ** 3 ** 4; $d = $x ?? $y ?? $z; $e = $x + 1 * 2 . "z";',
        'pratt-recovery' => '<?php $a = 1 < 2 > 3; $b = $x ? $y : $z ? 1 : 2; $c = [,$x];',
        'pratt-clone' => '<?php $x = clone($a)->b; $y = clone ($a); $z = clone $a;',
        'pratt-depth' => '<?php $x = ' . str_repeat('(', 300) . '1' . str_repeat(')', 300) . ';',
        'pratt-contexts' => '<?php $x = #[A] fn($x) => $x + 1; foreach ($xs as [,$b]) { $b++; }',
        'both-version-rules' => '<?php $x = 1 |> f(...); $y = f(?); $z = (void) 1;',
        'initializer-rules' => '<?php const X = (int) 1; const Y = fn() => 1; const Z = f(...);',
        'readonly-rules' => '<?php readonly class C { public int $x = 1; public readonly int $y = 2; }',
        'ordered-cap' => '<?php ' . str_repeat('$x = f(?); $y = (void) 1;', 250),
        'cap-84' => '<?php ' . str_repeat('$x = (void) 1;', 250),
        'cap-85' => '<?php ' . str_repeat('$x = f(?);', 250),
        'mixed' => "html\r\n<?= 1 ?>\r\n",
        'unclosed-comment' => '<?php /* missing',
        'cascade' => "<?php \$a = ; \x01 \$b = 'missing",
        'recovery' => '<?php function f( { return [1, ; }',
        'pfa' => '<?php f(?, ...);',
        'override-alias' => '<?php namespace N; use \Override as O; class C { #[O] const X = 1; }',
        'override-trait' => '<?php trait T { #[\Override] const X = 1; } class C { use T; }',
        'override-conditional' => '<?php if (true) { class C { #[\Override] const X = 1; } }',
        'override-anonymous' => '<?php $c = new class { #[\Override] const X = 1; };',
        'override-enum' => '<?php enum E { #[\Override] case X; }',
        'pfa-nested' => '<?php function f($a,$b) {} function g() { return f(?); }',
        'both-features' => '<?php class C { #[\Override] const X = 1; } function f($a,$b) {} $x = f(?);',
        'cap-tokens' => '<?php ' . str_repeat(';', 17000),
        'cap-bytes' => '<?php /*' . str_repeat('x', 65536) . '*/ 1;',
        'interpolation' => '<?php echo "hello $name";',
        'nodiscard-alias' => '<?php namespace N; use \NoDiscard as ND; #[ND] function f(): int { return 1; } f();',
        'nodiscard-method' => '<?php class C { #[\NoDiscard] public static function f(): int { return 1; } } C::f();',
        'nodiscard-invalid' => '<?php #[\NoDiscard] function f(): void {} f();',
        'nodiscard-closure' => '<?php $f = #[\NoDiscard] function (): void {};',
        'nodiscard-hook' => '<?php class C { public int $x { #[\NoDiscard] get => 1; } }',
        'nodiscard-shadow' => '<?php namespace N; use \Other as NoDiscard; #[NoDiscard] function f(): int { return 1; } f();',
    ];
    mt_srand(2718);
    $atoms = ['foo', '$x', '1', '0x', ';', '(', ')', '[', ']', '{', '}', '=>', '??=', '...', '?->', '#[', "'", '"', '/*', '*/', '//', ' ', "\n", "\x01"];
    for ($n = 0; $n < 512; ++$n) {
        $source = '<?php ';
        for ($i = 0, $count = mt_rand(1, 18); $i < $count; ++$i) {
            $source .= $atoms[mt_rand(0, count($atoms) - 1)];
        }
        $fixtures['fuzz-' . $n] = $source;
    }
    $hash = hash_init('sha256');
    $count = 0;
    foreach ([PhpVersion::Php84, PhpVersion::Php85, PhpVersion::Php86] as $version) {
        foreach ([$inputs, $fixtures] as $sources) {
            foreach ($sources as $name => $source) {
                $result = $parser->parse($source, new ParseConfig(targetVersion: $version));
                hash_update($hash, serialize([$version->name, $name, $result->ast, $result->diagnostics->all(), $result->diagnostics->isTruncated()]));
                ++$count;
            }
        }
    }
    foreach ([new ResourceLimits(maxTokens: 2), new ResourceLimits(maxSourceBytes: 8), new ResourceLimits(isCancelled: static fn(): bool => true)] as $limits) {
        $result = $parser->parse('<?php $x = 1;', new ParseConfig(limits: $limits));
        hash_update($hash, serialize([$result->ast, $result->diagnostics->all()]));
        ++$count;
    }
    echo json_encode($meta + ['cases' => $count, 'identity_digest' => hash_final($hash)], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
    exit;
}
if (!in_array($mode, ['syntax84', 'syntax', 'semantic84', 'semantic', 'semantic86'], true) || $samples < 1 || $samples > 50) {
    throw new InvalidArgumentException('Invalid mode');
}
$config = new ParseConfig(bind: !str_starts_with($mode, 'syntax'), typeCheck: !str_starts_with($mode, 'syntax'), targetVersion: match ($mode) {
    'syntax84', 'semantic84' => PhpVersion::Php84,
    'semantic86' => PhpVersion::Php86,
    default => PhpVersion::Php85,
});
$times = [];
$counts = [];
for ($sample = -2; $sample < $samples; ++$sample) {
    $start = hrtime(true);
    $count = 0;
    foreach ($inputs as $source) {
        $result = $parser->parse($source, $config);
        $count += (int) (!$result->hasErrors() && $result->ast !== null);
        unset($result);
    }
    if ($sample >= 0) {
        $times[] = (hrtime(true) - $start) / 1e6;
        $counts[] = $count;
    }
}
if (count(array_unique($counts)) !== 1) {
    throw new RuntimeException('Unstable acceptance');
}
sort($times, SORT_NUMERIC);
echo json_encode($meta + ['mode' => $mode, 'samples' => $samples, 'accepted' => $counts[0],
    'p50_ms' => $times[(int) ceil(.5 * $samples) - 1], 'p95_ms' => $times[(int) ceil(.95 * $samples) - 1],
    'peak_rss_bytes' => (getrusage()['ru_maxrss'] ?? 0) * 1024,
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
