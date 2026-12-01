<?php

declare(strict_types=1);

require __DIR__ . '/../quality/bootstrap.php';

use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Lexer\PhpLexer;
use KaririCode\Parser\ValueObject\Token;

/** @return array{list<Token>, DiagnosticBag} */
function fullLex(string $source): array
{
    $bag = new DiagnosticBag();

    return [iterator_to_array((new PhpLexer())->tokens($source, $bag), false), $bag];
}

/**
 * Research-only lexical restart at a real semicolon token in PHP mode.
 * No claim of parser-level statement boundary or suffix convergence.
 * Relex the entire remaining suffix; never reuse diagnostics.
 */
final class LexicalRestartSlice
{
    private string $source;
    private array $tokens;
    private DiagnosticBag $bag;
    public int $restarts = 0;
    public int $fallbacks = 0;
    public int $reused = 0;

    public function __construct(string $source)
    {
        $this->source = $source;
        [$this->tokens, $this->bag] = fullLex($source);
    }

    public function edit(int $start, int $end, string $text): array
    {
        if ($start < 0 || $end < $start || $end > strlen($this->source)) {
            throw new InvalidArgumentException('Invalid byte edit');
        }
        $next = substr($this->source, 0, $start) . $text . substr($this->source, $end);
        $checkpoint = $this->bag->isEmpty() ? $this->checkpoint($start) : null;
        $this->source = $next;
        if ($checkpoint !== null) {
            [$index, $offset] = $checkpoint;
            $bag = new DiagnosticBag();
            $suffix = iterator_to_array((new PhpLexer())->fragment($next, $offset, $bag), false);
            if ($bag->isEmpty()) {
                $this->tokens = [...array_slice($this->tokens, 0, $index + 1), ...$suffix];
                $this->bag = $bag;
                ++$this->restarts;
                $this->reused += $index + 1;

                return [$this->tokens, $this->bag];
            }
        }

        ++$this->fallbacks;
        [$this->tokens, $this->bag] = fullLex($next);

        return [$this->tokens, $this->bag];
    }

    /** @return array{int, int}|null */
    private function checkpoint(int $start): ?array
    {
        $checkpoint = null;
        foreach ($this->tokens as $i => $token) {
            if ($token->span->end->offset >= $start) {
                break;
            }
            if ($token->kind === TokenKind::Semicolon && $token->lexeme === ';') {
                $checkpoint = [$i, $token->span->end->offset];
            }
        }

        return $checkpoint;
    }
}

function identity(array $result): string
{
    [$tokens, $bag] = $result;

    return serialize([$tokens, $bag->all(), $bag->isTruncated()]);
}

$fixtures = [
    ['<?php $a = 1; $b = 2; echo $b;', '2', '123456'],
    ['<?php $a = 1; $b = "hello; world"; echo $b;', 'world', 'new; text'],
    ['<?php $a = 1; $b = "hello; world"; echo $b;', '"hello', '"unterminated'],
    ['<?php $a = 1; /* comment; inside */ echo 2;', 'inside', "line\nanother"],
    ['<?php $a = 1; /* comment; inside */ echo 2;', '*/', ''],
    ['<?php $a = 1; // comment; inside' . "\n" . 'echo 2;', 'inside', '?>html<?php'],
    ["<?php \$a = 1;\n\$s = <<<TXT\nhello; world\nTXT;\necho \$s;", 'world', 'other'],
    ["<?php \$a = 1;\n\$s = <<<'TXT'\nhello; world\nTXT;\necho \$s;", 'world', "one\ntwo"],
    ["<?php \$a = 1;\n\$s = <<<TXT\nhello; world\nTXT;\necho \$s;", "TXT;\n", "END;\n"],
    ['<?php $a = 1; ?>hello; world<?php echo 2;', 'world', 'new'],
    ['<?php $a = 1; ?>hello; world<?php echo 2;', '<?php echo', '<?='],
    ['<?php $a = 1; namespace N; class C { function f(){ return 2; } }', 'return 2', 'return 123'],
    ["<?php \$a = 1;\r\n\$é = '😀'; echo \$é;", '😀', 'ç'],
    ['<?php $a = 1; $b = 2;', '2', "\x01"],
    ['<?php $a = "unterminated; text', 'text', 'changed'],
    ['<?php $a = 1;', '1', '2345'],
    ['<?php $a = 1; $b = 2; echo $b;', '$b = 2', '$b = 3; $c = 4'],
];
$restarts = 0;
$fallbacks = 0;
foreach ($fixtures as [$source, $needle, $replacement]) {
    $start = strpos($source, $needle);
    if ($start === false) {
        throw new RuntimeException('Fixture missing edit');
    }
    $session = new LexicalRestartSlice($source);
    $end = $start + strlen($needle);
    $next = substr($source, 0, $start) . $replacement . substr($source, $end);
    if (identity($session->edit($start, $end, $replacement)) !== identity(fullLex($next))) {
        throw new RuntimeException('Lexical identity mismatch: ' . $source);
    }
    $restarts += $session->restarts;
    $fallbacks += $session->fallbacks;
}
mt_srand(5142);
$seed = '<?php $a = 1; $b = "hello; world"; /* comment; */ echo $a; ?>text; <?php $c = 3;';
$atoms = ['', ';', '"', "'", '/*', '*/', '?>', '<?php', "\n", '$x', '123', 'é'];
for ($i = 0; $i < 512; ++$i) {
    $start = mt_rand(0, strlen($seed));
    $end = min(strlen($seed), $start + mt_rand(0, 5));
    $text = $atoms[mt_rand(0, count($atoms) - 1)];
    $session = new LexicalRestartSlice($seed);
    $next = substr($seed, 0, $start) . $text . substr($seed, $end);
    if (identity($session->edit($start, $end, $text)) !== identity(fullLex($next))) {
        throw new RuntimeException('Fuzz mismatch at ' . $i);
    }
    $restarts += $session->restarts;
    $fallbacks += $session->fallbacks;
}
$report = [];
foreach ([256, 1024, 4096] as $size) {
    $source = '<?php' . "\n" . str_repeat('$x = 12345;' . "\n", $size);
    $offset = strrpos($source, '12345');
    if ($offset === false) {
        throw new RuntimeException('Missing benchmark edit');
    }
    $times = ['full' => [], 'restart' => []];
    for ($round = 0; $round < 6; ++$round) {
        foreach ($round % 2 === 0 ? ['full', 'restart'] : ['restart', 'full'] as $variant) {
            $session = new LexicalRestartSlice($source);
            $start = hrtime(true);
            for ($i = 0; $i < 24; ++$i) {
                $value = (string) (23456 + $i);
                if ($variant === 'restart') {
                    $session->edit($offset, $offset + 5, $value);
                } else {
                    fullLex(substr_replace($source, $value, $offset, 5));
                }
            }
            $times[$variant][] = (hrtime(true) - $start) / 1e6;
        }
    }
    $report[$size] = $times;
}
echo json_encode(['php' => PHP_VERSION, 'identity_cases' => count($fixtures) + 512, 'restarts' => $restarts, 'fallbacks' => $fallbacks, 'workloads' => $report], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
