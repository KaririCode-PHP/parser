<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Conformance;

use KaririCode\Parser\AST\Expr\AssignNode;
use KaririCode\Parser\AST\Expr\InterpolatedStringNode;
use KaririCode\Parser\AST\Expr\LiteralNode;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// ── Interpolation Conformance ────────────────────────────────────────
//
// Expected parts were produced by nikic/php-parser 5.x and stored as data:
// "L:" + decoded literal text, "E" for an embedded expression, null for a
// literal that does not interpolate.

final class InterpolationConformanceTest extends TestCase
{
    /** @return array<string, array{string, list<string>|null}> */
    public static function oracleParts(): array
    {
        return [
            'simple variable' => ['"a $b c"', ['L:a ', 'E', 'L: c']],
            'offsets' => ['"$a[0] $a[-1] $a[key] $a[$k]"', ['E', 'L: ', 'E', 'L: ', 'E', 'L: ', 'E']],
            'one-level property' => ['"$o->p->q $o?->p"', ['E', 'L:->q ', 'E']],
            'curly syntax' => ['"{$o->m()[\'k\']} {$a}"', ['E', 'L: ', 'E']],
            'dollar brace' => ['"${name} ${name[1]} ${\'dyn\'}"', ['E', 'L: ', 'E', 'L: ', 'E']],
            'escapes' => ['"\\$a {\\$b} \\\\$c \\x41\\101\\u{1F600}\\t|"', ['L:$a {$b} \\', 'E', 'L: AA😀	|']],
            'flexible heredoc' => ['<<<EOT
    a {$b}
      c $d
    EOT', ['L:a ', 'E', 'L:
  c ', 'E']],
            'shell exec' => ['`ls $dir`', ['L:ls ', 'E']],
            'no interpolation' => ['"plain \\n text $ 1"', null],        ];
    }

    /** @param list<string>|null $expected */
    #[DataProvider('oracleParts')]
    public function testPartsMatchZendScanner(string $literal, ?array $expected): void
    {
        $result = (new PhpParser())->parse("<?php \$x = {$literal};", new ParseConfig(bind: false, typeCheck: false));
        $this->assertSame([], $result->diagnostics->errors());

        $statement = $result->ast?->children()[0];
        $this->assertInstanceOf(ExpressionStmtNode::class, $statement);
        $assign = $statement->expression();
        $this->assertInstanceOf(AssignNode::class, $assign);
        $value = $assign->value();

        if ($expected === null) {
            $this->assertInstanceOf(LiteralNode::class, $value);

            return;
        }

        $this->assertInstanceOf(InterpolatedStringNode::class, $value);
        $this->assertSame($expected, array_map(
            static fn (Node $p): string => $p instanceof LiteralNode && $p->literalKind() === TokenKind::EncapsedStringPart ? 'L:' . $p->value() : 'E',
            $value->parts(),
        ));
    }
}
