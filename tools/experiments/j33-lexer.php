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
    $compatibility = [
        '<?php $x = 1 |> f(...); (void) f(); clone($x, []);',
        '<?php f(?, ...); f(...,); class C { public readonly int $x = 1; }',
        '<?php readonly class R { public int $x = 1; }',
        '<?php const X = fn() => 1; const Y = (int) 1; const Z = f(...);',
        '<?php #[A(fn() => 1)] class C { const X = f(...); public $x = (int) 1; }',
        '<?php class C { function __construct(final public int $x = 1) {} }',
        '<?php function f( { $x = 1 |> f(...); f(?, ...);',
        '<?php ' . str_repeat('f(?, ...); $x = 1 |> f(...); ', 230),
        '<?php ' . str_repeat('$x = 1 |> f(...); ', 230),
        '<?php ' . str_repeat('f(?, ...); ', 230),
        '<?php $f = function() { return f(...,); }; $o = new class { public readonly int $x = 1; };',
        '<?php namespace N; if (true) { readonly class C { public int $x = 1; } }',
        '<?php function f() { return 1; }',
    ];
    foreach ($compatibility as $source) {
        // Reuse the same parser and revisit cached ASTs across target changes.
        foreach ([false, true] as $cache) {
            foreach ([PhpVersion::Php86, PhpVersion::Php84, PhpVersion::Php85, PhpVersion::Php84] as $version) {
                $result = $parser->parse($source, new ParseConfig(optimize: $cache, targetVersion: $version));
                hash_update($hash, serialize([$source, $cache, $version->name, $result->ast, $result->diagnostics->all(), $result->diagnostics->isTruncated()]));
                ++$count;
            }
        }
        foreach ([1, 50, 200, 1000, 5000] as $stopAt) {
            $checks = 0;
            $limits = new ResourceLimits(isCancelled: static function () use (&$checks, $stopAt): bool {
                return ++$checks >= $stopAt;
            });
            $result = $parser->parse($source, new ParseConfig(limits: $limits, targetVersion: PhpVersion::Php84));
            hash_update($hash, serialize([$checks, $result->ast, $result->diagnostics->all(), $result->diagnostics->isTruncated()]));
            ++$count;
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
if (!in_array($mode, ['syntax84', 'syntax85', 'syntax86', 'semantic84', 'segment84'], true) || $samples < 1 || $samples > 50) {
    throw new InvalidArgumentException('Invalid mode');
}
$version = match ($mode) {
    'syntax85' => PhpVersion::Php85,
    'syntax86' => PhpVersion::Php86,
    default => PhpVersion::Php84,
};
$config = new ParseConfig(bind: $mode === 'semantic84', typeCheck: $mode === 'semantic84', targetVersion: $version);
if ($mode === 'segment84') {
    $inputs = [];
    for ($i = 0; $i < 48; ++$i) {
        $inputs[] = "<?php\n/**\n" . str_repeat(" * Description of the method and its parameters.\r\n", 20 + $i)
            . " */\nfunction f(): string {\n// " . str_repeat('ordinary comment ', 20 + $i)
            . "\nreturn '" . str_repeat('long text with escaped quote \\' and UTF-8 é ', 10 + $i)
            . "';\n}\n?>\n" . str_repeat("<div>template content</div>\r\n", 20 + $i);
    }
    $meta['files'] = count($inputs);
    $meta['bytes'] = array_sum(array_map('strlen', $inputs));
    $meta['corpus_digest'] = hash('sha256', serialize($inputs));
}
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
