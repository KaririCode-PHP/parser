<?php

declare(strict_types=1);
require __DIR__ . '/../quality/bootstrap.php';

use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Lexer\PhpLexer;
use KaririCode\Parser\ValueObject\Token;

$root = $argv[1];
$mode = $argv[2];
$variant = $argv[3];
$lexer = new PhpLexer();
require_once __DIR__ . '/j72-native.php';
require_once __DIR__ . '/j73-extension.php';
require_once __DIR__ . '/j81-scalar.php';
$inputs = [];
$manifest = hash_init('sha256');
foreach (corpus($root) as $file) {
    $source = file_get_contents($file);
    if ($source === false) {
        throw new RuntimeException('Unreadable corpus');
    }
    $inputs[] = $source;
    hash_update($manifest, substr($file, strlen($root) + 1) . ':' . hash('sha256', $source) . "\n");
}
if ($inputs === []) {
    throw new RuntimeException('Empty corpus');
}
// Compare token values rather than serialization of the deliberately
// incompatible diagnostic Token class. Repeated span reads must be identical.
function normalizeTokens(?array $tokens): ?array
{
    if ($tokens === null) {
        return null;
    }
    $out = [];
    foreach ($tokens as $token) {
        $span = $token instanceof Token ? $token->span : $token->span();
        if ($span !== ($token instanceof Token ? $token->span : $token->span())) {
            throw new RuntimeException('Unstable span identity');
        }
        $out[] = [$token->kind, $token->lexeme, $span];
    }
    return $out;
}

function collect(PhpLexer $lexer, string $source, string $variant, int $limit = 16384): ?array
{
    $bag = new DiagnosticBag();
    if (strlen($source) > 65536) {
        return null;
    }
    $tokens = [];
    if ($variant === 'scalar' && ($native = J81ScalarLexer::collect($source, $limit)) !== null) {
        return $native;
    }
    if ($variant === 'extension' && ($native = J73ExtensionLexer::collect($source, $limit)) !== null) {
        return $native;
    }
    if ($variant === 'native' && ($native = J72NativeLexer::collect($source, $limit)) !== null) {
        return $native;
    }
    $stream = $lexer->tokens(source: $source, bag: $bag);
    foreach ($stream as $token) {
        if (count($tokens) === $limit) {
            return null;
        }
        $tokens[] = $token;
    }
    return $bag->isEmpty() ? $tokens : null;
}
$meta = ['php' => PHP_VERSION, 'files' => count($inputs), 'manifest' => hash_final($manifest)];
if ($mode === 'census') {
    $hits = $bytes = $total = 0;
    foreach ($inputs as $source) {
        $total += strlen($source);
        $native = match ($variant) {
            'scalar' => J81ScalarLexer::collect($source),
            'extension' => J73ExtensionLexer::collect($source),
            default => throw new LogicException('No native census backend'),
        };
        if ($native !== null) {
            if ($variant === 'scalar') {
                foreach ($native as $token) {
                    if (!$token instanceof \KaririCode\Parser\ValueObject\InternalScalarToken) {
                        throw new RuntimeException('Scalar candidate was not actually selected');
                    }
                }
            }
            $original = collect($lexer, $source, 'baseline');
            if ($original === null || serialize(normalizeTokens($native)) !== serialize(normalizeTokens($original))) {
                throw new RuntimeException('Native stream mismatch');
            }
            ++$hits;
            $bytes += strlen($source);
        }
    }
    if ($hits === 0) {
        throw new RuntimeException('No native admission; check FFI and ABI');
    }
    echo json_encode($meta + ['native_files' => $hits,'native_bytes' => $bytes,'total_bytes' => $total], JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}
if ($mode === 'identity') {
    $fixtures = [
        '', '<?php', "html\r\n<?= 1 ?>\r\n<?php echo 'x';",
        "<?php \$a = ; \x01 \$b = 'missing", '<?php /* missing',
        '<?php echo "hello $name";', "<?php\n\$x = <<<END\nabc\nEND;\n",
        '<?php ' . str_repeat(';', 16381), '<?php ' . str_repeat(';', 16382),
        '<?php ' . str_repeat(';', 16383), '<?php ' . str_repeat(';', 16384),
        '<?php /*' . str_repeat('x', 65526) . '*/',
        '<?php /*' . str_repeat('x', 65527) . '*/',
    ];
    // Each triple is independent, including invalid, comment and EOF cases.
    $chars = str_split('+-*/%.&|^~=!<>@?()[]{};,:');
    foreach ($chars as $x) {
        $fixtures[] = '<?php ' . $x;
        foreach ($chars as $y) {
            $fixtures[] = '<?php ' . $x . $y;
            foreach ($chars as $z) {
                $fixtures[] = '<?php ' . $x . $y . $z;
            }
        }
    }
    mt_srand(61201);
    for ($i = 0; $i < 256; ++$i) {
        $source = '<?php ';
        for ($j = 0; $j < 32; ++$j) {
            $source .= chr(mt_rand(0, 255));
        }
        $fixtures[] = $source;
    }
    $fixtures[] = "<?php\r\n\$abc=0X_F + .5e-2; //comment\r\n\$x = 'a\\'b';";
    $fixtures[] = "<?PHP private(set) public(set) protected(set) ( int ) \$x;";
    $fixtures[] = "<?php yield /*a*/ from \$x; yield from \$y;";
    $fixtures[] = "<?php \$x = <<<X\nabc\nX;\n";
    $fixtures[] = "<?php \x80name\\x; \$x = \"one\n two\"; #end";
    $hash = hash_init('sha256');
    $cases = 0;
    foreach ([...$inputs, ...$fixtures] as $source) {
        $streamBag = new DiagnosticBag();
        $raw = iterator_to_array($lexer->tokens(source: $source, bag: $streamBag));
        foreach ($raw as $publicToken) {
            if (!$publicToken instanceof Token) {
                throw new RuntimeException('Internal token escaped into public stream');
            }
        }
        hash_update($hash, serialize([normalizeTokens($raw), $streamBag->all(), $streamBag->isTruncated()]));
        unset($raw);
        foreach ([16384, 16] as $limit) {
            $tokens = collect($lexer, $source, $variant, $limit);
            hash_update($hash, serialize(normalizeTokens($tokens)));
            // Reuse after rejected probes and verify streaming remains unchanged.
            $bag = new DiagnosticBag();
            $stream = iterator_to_array($lexer->tokens(source: '<?php $x = 1;', bag: $bag));
            foreach ($stream as $publicToken) {
                if (!$publicToken instanceof Token) {
                    throw new RuntimeException('Internal token escaped after probe');
                }
            }
            hash_update($hash, serialize([normalizeTokens($stream), $bag->all()]));
            ++$cases;
        }
    }
    echo json_encode($meta + ['cases' => $cases, 'digest' => hash_final($hash)], JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}
if ($mode !== 'lex') {
    throw new InvalidArgumentException('Invalid benchmark mode');
}
$times = [];
$counts = [];
for ($sample = -2; $sample < 10; ++$sample) {
    $start = hrtime(true);
    $accepted = $count = 0;
    foreach ($inputs as $source) {
        $tokens = collect($lexer, $source, $variant);
        if ($tokens !== null) {
            ++$accepted;
            $count += count($tokens);
        }
        unset($tokens);
    }
    if ($sample >= 0) {
        $times[] = (hrtime(true) - $start) / 1e6;
        $counts[] = [$accepted, $count];
    }
}
if (count(array_unique(array_map('serialize', $counts))) !== 1) {
    throw new RuntimeException('Unstable count');
}
sort($times, SORT_NUMERIC);
echo json_encode($meta + ['accepted' => $counts[0][0], 'tokens' => $counts[0][1], 'p50_ms' => $times[4], 'p95_ms' => $times[9], 'observations_ms' => $times, 'peak_rss_bytes' => getrusage()['ru_maxrss'] * 1024], JSON_THROW_ON_ERROR), PHP_EOL;
