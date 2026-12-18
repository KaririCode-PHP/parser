<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\AssignNode;
use KaririCode\Parser\Core\AST\Expr\InterpolatedStringNode;
use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

// ── Interpolation Conformance ────────────────────────────────────────
//
// Expected parts were produced by nikic/php-parser 5.x and stored as data:
// "L:" + decoded literal text, "E" for an embedded expression, null for a
// literal that does not interpolate.

final class InterpolationConformanceTest extends TestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    #[Test]
    public function interpolationSpansUseAbsoluteBytePositions(bool $budgeted): void
    {
        $between = "\r\n\r\n" . str_repeat('x', 2100);
        $source = '<?php $x = "é \$escaped $a[$key]' . $between
            . '{$obj->method("$nested")} ${name}";';
        $config = new ParseConfig(bind: false, typeCheck: false, limits: $budgeted ? new ResourceLimits() : null);
        $result = (new PhpParser())->parse($source, $config);
        self::assertSame([], $result->diagnostics->errors());

        $statement = $result->ast?->children()[0];
        self::assertInstanceOf(ExpressionStmtNode::class, $statement);
        $assign = $statement->expression();
        self::assertInstanceOf(AssignNode::class, $assign);
        $value = $assign->value();
        self::assertInstanceOf(InterpolatedStringNode::class, $value);

        $parts = $value->parts();
        self::assertSame(['é \$escaped ', '$a[$key]', $between, '$obj->method("$nested")', ' ', '${name}'], array_map(
            static fn(Node $part): string => substr($source, $part->span()->startOffset, $part->span()->endOffset - $part->span()->startOffset),
            $parts,
        ));

        $pending = $parts;
        while ($pending !== []) {
            $node = array_pop($pending);
            $pending = [...$pending, ...$node->children()];
            foreach ([$node->span()->start, $node->span()->end] as $position) {
                $prefix = substr($source, 0, $position->offset);
                $newline = strrpos($prefix, "\n");
                self::assertSame(1 + substr_count($prefix, "\n"), $position->line);
                self::assertSame($newline === false ? $position->offset : $position->offset - $newline - 1, $position->column);
            }
        }
    }

    #[TestWith(["    text", false])]
    #[TestWith(["text", true])]
    #[Test]
    public function heredocIndentationResumesAfterEachBracedExpression(string $text, bool $invalid): void
    {
        $literal = <<<'PHP'
<<<DOC
    {$first(
$parameter
)}
    {$second(
$parameter
)}
%s
    DOC
PHP;
        $source = '<?php $x = ' . sprintf($literal, $text) . ';';
        $result = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false));
        self::assertSame(
            $invalid ? [DiagnosticCode::INVALID_HEREDOC_INDENTATION] : [],
            array_map(static fn($diagnostic): int => $diagnostic->code, $result->diagnostics->errors()),
        );
    }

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
    #[Test]
    public function partsMatchZendScanner(string $literal, ?array $expected): void
    {
        $result = (new PhpParser())->parse("<?php \$x = {$literal};", new ParseConfig(bind: false, typeCheck: false));
        self::assertSame([], $result->diagnostics->errors());

        $statement = $result->ast?->children()[0];
        self::assertInstanceOf(ExpressionStmtNode::class, $statement);
        $assign = $statement->expression();
        self::assertInstanceOf(AssignNode::class, $assign);
        $value = $assign->value();

        if ($expected === null) {
            self::assertInstanceOf(LiteralNode::class, $value);

            return;
        }

        self::assertInstanceOf(InterpolatedStringNode::class, $value);
        self::assertSame($expected, array_map(
            static fn(Node $p): string => $p instanceof LiteralNode && $p->literalKind() === TokenKind::EncapsedStringPart ? 'L:' . $p->value() : 'E',
            $value->parts(),
        ));
    }
}
