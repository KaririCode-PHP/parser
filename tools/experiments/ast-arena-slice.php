<?php

declare(strict_types=1);

require __DIR__ . '/../quality/bootstrap.php';

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\AST\Expr\BinaryNode;
use KaririCode\Parser\AST\Expr\LiteralNode;
use KaririCode\Parser\AST\Expr\VariableNode;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Lexer\PhpLexer;
use KaririCode\Parser\Parser\Pratt\BindingPower;
use KaririCode\Parser\Parser\Pratt\ExpressionParser;
use KaririCode\Parser\Token\TokenCursor;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;

/**
 * Isolated representation experiment: one restricted grammar, two builders.
 * No production dispatch, no general PHP grammar claim. The arena builds IDs
 * directly from tokens, not from an already materialized object tree.
 */
final class Slice
{
    private int $position = 0;
    private array $rows = [];

    public function __construct(private array $tokens, private bool $arena) {}

    public function build(): Node|array
    {
        $root = $this->expression(0, 0);
        if ($this->position !== count($this->tokens)) {
            throw new InvalidArgumentException('Unsupported trailing token');
        }
        return $this->arena ? [$this->rows, $root] : $root;
    }

    private function expression(int $minimum, int $depth): Node|int
    {
        if ($depth >= 64) {
            throw new InvalidArgumentException('Slice depth limit');
        }
        $token = $this->tokens[$this->position++] ?? null;
        if (!$token instanceof Token || !in_array($token->kind, [TokenKind::LiteralInteger, TokenKind::Variable], true)
            || ($token->kind === TokenKind::Variable && $token->lexeme === '$')) {
            throw new InvalidArgumentException('Unsupported operand');
        }
        $left = $this->arena ? $this->append([$token, null, null]) : self::leaf($token);
        while (isset($this->tokens[$this->position])) {
            $op = $this->tokens[$this->position];
            if (!in_array($op->kind, [TokenKind::Plus, TokenKind::Minus, TokenKind::Asterisk, TokenKind::Slash, TokenKind::Percent, TokenKind::Power], true)) {
                throw new InvalidArgumentException('Unsupported operator');
            }
            if (BindingPower::left($op->kind) <= $minimum) {
                break;
            }
            ++$this->position;
            $right = $this->expression(BindingPower::right($op->kind), $depth + 1);
            $left = $this->arena ? $this->append([$op, $left, $right]) : self::binary($op, $left, $right);
        }
        return $left;
    }

    private function append(array $row): int
    {
        $id = count($this->rows);
        $this->rows[] = $row;
        return $id;
    }

    private static function leaf(Token $token): Node
    {
        return $token->kind === TokenKind::Variable
            ? new VariableNode($token->lexeme, $token->span)
            : new LiteralNode($token->kind, $token->lexeme, $token->span);
    }

    private static function binary(Token $op, Node $left, Node $right): Node
    {
        return new BinaryNode($op->kind, $left, $right, Span::merge($left->span(), $right->span()));
    }

    public static function materialize(array $tree): Node
    {
        [$rows, $root] = $tree;
        $nodes = [];
        foreach ($rows as $id => [$token, $left, $right]) {
            $nodes[$id] = $left === null ? self::leaf($token) : self::binary($token, $nodes[$left], $nodes[$right]);
        }
        return $nodes[$root];
    }
}

function tokens(string $expression): array
{
    $bag = new DiagnosticBag();
    $all = iterator_to_array((new PhpLexer())->tokens('<?php ' . $expression . ';', $bag), false);
    if (!$bag->isEmpty() || count($all) < 3 || $all[count($all) - 2]->kind !== TokenKind::Semicolon
        || $all[count($all) - 1]->kind !== TokenKind::Eof) {
        throw new RuntimeException('Invalid fixture tokenization');
    }
    return [array_slice($all, 1, -2), $all];
}

function oracle(array $all): Node
{
    $bag = new DiagnosticBag();
    $cursor = TokenCursor::fromTokens($all, $bag, retainHistory: false);
    $cursor->consume();
    $node = (new ExpressionParser())->parse($cursor);
    if (!$bag->isEmpty() || $cursor->current()->kind !== TokenKind::Semicolon) {
        throw new RuntimeException('Oracle did not accept complete expression');
    }
    return $node;
}

mt_srand(2718);
$cases = ['$a', '42', '$a + 2 * $b', '2 ** 3 ** 4', '$a - $b - 3'];
$ops = ['+', '-', '*', '/', '%', '**'];
for ($i = 0; $i < 512; ++$i) {
    $expr = '$v' . $i;
    for ($j = 0, $n = mt_rand(1, 24); $j < $n; ++$j) {
        $expr .= ' ' . $ops[mt_rand(0, 5)] . ' ' . (mt_rand(0, 1) ? '$x' . $j : (string) mt_rand(1, 1000));
    }
    $cases[] = $expr;
}
$inputs = [];
$identity = hash_init('sha256');
foreach ($cases as $case) {
    [$input, $all] = tokens($case);
    $reference = serialize(oracle($all));
    $objects = (new Slice($input, false))->build();
    $arena = Slice::materialize((new Slice($input, true))->build());
    if (serialize($objects) !== $reference || serialize($arena) !== $reference) {
        throw new RuntimeException('AST mismatch: ' . $case);
    }
    hash_update($identity, $reference);
    $inputs[] = $input;
}
foreach (['$a +', 'foo()', '$a = 1', '$a + (2)', '$a < 1'] as $bad) {
    [$input] = tokens($bad);
    foreach ([false, true] as $arena) {
        try {
            (new Slice($input, $arena))->build();
        } catch (InvalidArgumentException) {
            continue;
        }
        throw new RuntimeException('Unsupported fixture was accepted: ' . $bad);
    }
}
$mode = $argv[1] ?? 'identity';
if ($mode === 'identity') {
    echo json_encode(['cases' => count($inputs), 'rejected' => 5, 'identity_digest' => hash_final($identity)], JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}
if (!in_array($mode, ['objects', 'arena', 'compact-only'], true)) {
    throw new InvalidArgumentException('Invalid mode');
}
$samples = [];
for ($i = -2; $i < 10; ++$i) {
    $start = hrtime(true);
    foreach ($inputs as $input) {
        $tree = (new Slice($input, $mode !== 'objects'))->build();
        if ($mode === 'arena') {
            $tree = Slice::materialize($tree);
        }
        unset($tree);
    }
    if ($i >= 0) {
        $samples[] = (hrtime(true) - $start) / 1e6;
    }
}
sort($samples, SORT_NUMERIC);
echo json_encode(['mode' => $mode, 'cases' => count($inputs), 'p50_ms' => $samples[4], 'p95_ms' => $samples[9],
    'samples_ms' => $samples, 'peak_rss_bytes' => (getrusage()['ru_maxrss'] ?? 0) * 1024], JSON_THROW_ON_ERROR), PHP_EOL;
