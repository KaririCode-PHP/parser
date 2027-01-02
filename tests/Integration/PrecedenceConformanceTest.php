<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── Precedence Conformance — ADR-001 §3.3, §3.4 ──────────────────────
//
// Every expected shape below was produced by nikic/php-parser 5.x (a
// parser generated from zend_language_parser.y) and is reproduced here
// as data, so the suite has no runtime dependency on the oracle.

final class PrecedenceConformanceTest extends TestCase
{
    /** @return list<array{string, string}> */
    public static function oracleShapes(): array
    {
        return [
            ['1 + 2 * 3', '(1 + (2 * 3))'],
            ['1 * 2 + 3', '((1 * 2) + 3)'],
            ['2 ** 3 ** 2', '(2 ** (3 ** 2))'],
            ['-2 ** 2', '(-(2 ** 2))'],
            ['\'a\' . 1 + 2', '(\'a\' . (1 + 2))'],
            ['\'a\' . 1 << 2', '(\'a\' . (1 << 2))'],
            ['1 + 2 . 3', '((1 + 2) . 3)'],
            ['$a . $b . $c', '(($a . $b) . $c)'],
            ['!$a = 1', '(!($a = 1))'],
            ['$a && $b = 1', '($a && ($b = 1))'],
            ['$a + $b = 5', '($a + ($b = 5))'],
            ['$a = $b = $c', '($a = ($b = $c))'],
            ['$a ?? $b ?? $c', '($a ?? ($b ?? $c))'],
            ['$a ?? $b ? $c : $d', '(($a ?? $b) ? $c : $d)'],
            ['$a ?: $b ?: $c', '(($a ?  : $b) ?  : $c)'],
            ['$a ? $b : ($c ? $d : $e)', '($a ? $b : ($c ? $d : $e))'],
            ['~$a instanceof Foo', '((~$a) instanceof Foo)'],
            ['!$a instanceof Foo', '(!($a instanceof Foo))'],
            ['!$a * $b', '((!$a) * $b)'],
            ['-$a * $b', '((-$a) * $b)'],
            ['$a instanceof B instanceof C', '(($a instanceof B) instanceof C)'],
            ['$a instanceof $b ** 2', '(($a instanceof $b) ** 2)'],
            ['-$a ** 2 instanceof B ** 2', '(((-($a ** 2)) instanceof B) ** 2)'],
            ['$a && $b || $c', '(($a && $b) || $c)'],
            ['$a || $b && $c', '($a || ($b && $c))'],
            ['$a and $b or $c', '(($a and $b) or $c)'],
            ['$a or $b and $c', '($a or ($b and $c))'],
            ['$a = $b and $c', '(($a = $b) and $c)'],
            ['$a | $b ^ $c & $d', '($a | ($b ^ ($c & $d)))'],
            ['$a == $b < $c', '($a == ($b < $c))'],
            ['$a < $b == $c', '(($a < $b) == $c)'],
            ['$a & $b == $c', '($a & ($b == $c))'],
            ['@$a . $b', '((@$a) . $b)'],
            ['(int) $a + $b', '(((int)$a) + $b)'],
            ['(int) $a instanceof Foo', '(((int)$a) instanceof Foo)'],
            ['$a++ + ++$b', '(($a++) + (++$b))'],
            ['-$a++', '(-($a++))'],
            ['++$a ** 2', '((++$a) ** 2)'],
            ['--$a ** 2', '((--$a) ** 2)'],
            ['++$a->b ** 2', '((++<PropertyAccess>) ** 2)'],
            ['-++$a ** 2', '(-((++$a) ** 2))'],
            ['$a ** ++$b ** 2', '($a ** ((++$b) ** 2))'],
            ['$a = &$b ** 2', '(($a = (&$b)) ** 2)'],
            ['$a = &$b ** 2 ** 3', '(($a = (&$b)) ** (2 ** 3))'],
            ['$a = &$b->c ** 2', '(($a = (&<PropertyAccess>)) ** 2)'],
            ['$a->b + $c', '(<PropertyAccess> + $c)'],
            ['$a->b()->c ?? $d', '(<PropertyAccess> ?? $d)'],
            ['!$a->b()', '(!<MethodCall>)'],
            ['$a ? $b : $c = 1', '($a ? $b : ($c = 1))'],
            ['$a . $b ?? $c', '(($a . $b) ?? $c)'],
            ['$a << $b + $c', '($a << ($b + $c))'],
            ['$a - $b - $c', '(($a - $b) - $c)'],
            ['$a / $b * $c', '(($a / $b) * $c)'],
            ['$a % $b ** $c', '($a % ($b ** $c))'],
            ['$a ?? $b = $c', '($a ?? ($b = $c))'],
            ['$a ? $b ?: $c : $d', '($a ? ($b ?  : $c) : $d)'],
            ['!$a && $b', '((!$a) && $b)'],
            ['!$a || !$b', '((!$a) || (!$b))'],
            ['~$a + $b', '((~$a) + $b)'],
        ];
    }

    #[DataProvider('oracleShapes')]
    #[Test]
    public function shapeMatchesZendGrammar(string $expression, string $expected): void
    {
        $result = (new PhpParser())->parse("<?php {$expression};", new ParseConfig(bind: false, typeCheck: false));

        self::assertSame([], $result->diagnostics->errors());
        self::assertNotNull($result->ast);
        $stmt = $result->ast->children()[0];
        self::assertInstanceOf(ExpressionStmtNode::class, $stmt);
        self::assertSame($expected, self::shape($stmt->expression()));
    }

    private static function shape(Node $n): string
    {
        return match (true) {
            $n instanceof Expr\BinaryNode   => '(' . self::shape($n->left()) . ' ' . self::symbol($n->operator()) . ' ' . self::shape($n->right()) . ')',
            $n instanceof Expr\CoalesceNode => '(' . self::shape($n->left()) . ' ?? ' . self::shape($n->right()) . ')',
            $n instanceof Expr\AssignNode   => '(' . self::shape($n->target()) . ' = ' . self::shape($n->value()) . ')',
            $n instanceof Expr\UnaryNode    => $n->isPrefix()
                ? '(' . self::symbol($n->operator()) . self::shape($n->operand()) . ')'
                : '(' . self::shape($n->operand()) . self::symbol($n->operator()) . ')',
            $n instanceof Expr\CastNode     => '((int)' . self::shape($n->operand()) . ')',
            $n instanceof Expr\TernaryNode  => '(' . self::shape($n->condition()) . ' ? ' . ($n->thenBranch() !== null ? self::shape($n->thenBranch()) : '') . ' : ' . self::shape($n->elseBranch()) . ')',
            $n instanceof Expr\VariableNode => $n->name(),
            $n instanceof Expr\LiteralNode  => $n->value(),
            $n instanceof Expr\NameNode     => $n->name(),
            default                          => '<' . $n->kind()->name . '>',
        };
    }

    private static function symbol(TokenKind $k): string
    {
        return match ($k) {
            TokenKind::Plus => '+', TokenKind::Minus => '-', TokenKind::Asterisk => '*', TokenKind::Slash => '/',
            TokenKind::Percent => '%', TokenKind::Power => '**', TokenKind::Concat => '.', TokenKind::Ampersand => '&',
            TokenKind::Pipe => '|', TokenKind::Caret => '^', TokenKind::ShiftLeft => '<<', TokenKind::ShiftRight => '>>',
            TokenKind::BoolAnd => '&&', TokenKind::BoolOr => '||', TokenKind::Equal => '==', TokenKind::Identical => '===',
            TokenKind::NotEqual => '!=', TokenKind::NotIdentical => '!==', TokenKind::Less => '<', TokenKind::LessEqual => '<=',
            TokenKind::Greater => '>', TokenKind::GreaterEqual => '>=', TokenKind::Spaceship => '<=>', TokenKind::KwAnd => 'and',
            TokenKind::KwOr => 'or', TokenKind::KwXor => 'xor', TokenKind::KwInstanceof => 'instanceof', TokenKind::BoolNot => '!',
            TokenKind::Tilde => '~', TokenKind::At => '@', TokenKind::Increment => '++', TokenKind::Decrement => '--',
            default => $k->name,
        };
    }
}
