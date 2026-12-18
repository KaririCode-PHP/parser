<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\AssignNode;
use KaririCode\Parser\Core\AST\Expr\InterpolatedStringNode;
use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Expr\PropertyAccessNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Parser\Pratt\ExpressionParser;
use KaririCode\Parser\Core\Parser\Pratt\StringInterpolation;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Interpolation inputs no other test reached: braces nested inside `{$…}`,
 * a heredoc's first line indented deeper than its closing marker, an escape
 * in a backtick literal, a name that starts with byte 0x80, and the scanner
 * run without a diagnostic bag. The full gate left their
 * StringInterpolation.php mutants escaped
 * (docs/quality/mutation-escaped-record-wave-1.md).
 */
final class MutationInterpolationEdgesTest extends TestCase
{
    #[Test]
    public function bracesNestedInABracedInterpolationDoNotCloseIt(): void
    {
        [$string, $diagnostics] = self::interpolation('<?php "{$x->{\'b\'}}";');

        self::assertSame([], $diagnostics);
        $parts = $string->parts();
        self::assertCount(1, $parts);
        self::assertInstanceOf(PropertyAccessNode::class, $parts[0]);
        $name = $parts[0]->nameExpression();
        self::assertInstanceOf(LiteralNode::class, $name);
        self::assertSame("'b'", $name->value());
    }

    #[Test]
    public function aHeredocKeepsTheIndentationOfItsFirstLineBeyondTheClosingMarker(): void
    {
        [$string, $diagnostics] = self::interpolation("<?php\n\$a = <<<EOT\n      x \$b\n    EOT;\n");

        self::assertSame([], $diagnostics);
        $parts = $string->parts();
        self::assertInstanceOf(LiteralNode::class, $parts[0]);
        self::assertSame('  x ', $parts[0]->value());
        self::assertInstanceOf(VariableNode::class, $parts[1]);
    }

    #[Test]
    public function aHeredocIndentedPastPcresQuantifierLimitKeepsItsText(): void
    {
        // 70,000 characters of indentation: past the 65,535 a PCRE `{0,n}` quantifier takes.
        $indent = \str_repeat(' ', 70_000);
        [$string, $diagnostics] = self::interpolation("<?php\n\$a = <<<EOT\n{$indent}x\n{$indent}  y \$b z\n{$indent}EOT;\n");

        self::assertSame([], $diagnostics);
        $parts = $string->parts();
        self::assertInstanceOf(LiteralNode::class, $parts[0]);
        self::assertSame("x\n  y ", $parts[0]->value());
        self::assertInstanceOf(VariableNode::class, $parts[1]);
        self::assertInstanceOf(LiteralNode::class, $parts[2]);
        self::assertSame(' z', $parts[2]->value());
        self::assertSame("a\n b", StringInterpolation::docValue("<<<'EOT'\n{$indent}a\n{$indent} b\n{$indent}EOT"));
    }

    #[Test]
    public function aBacktickLiteralUnescapesItsOwnDelimiter(): void
    {
        [$string, $diagnostics] = self::interpolation('<?php `a\\`b $c`;');

        self::assertSame(['The backtick (`) operator is deprecated, use shell_exec() instead'], $diagnostics);
        $parts = $string->parts();
        self::assertInstanceOf(LiteralNode::class, $parts[0]);
        self::assertSame('a`b ', $parts[0]->value());
    }

    #[Test]
    public function aNameMayStartWithByte0x80(): void
    {
        [$string, $diagnostics] = self::interpolation("<?php \"\$\x80\";");

        self::assertSame([], $diagnostics);
        $parts = $string->parts();
        self::assertCount(1, $parts);
        self::assertInstanceOf(VariableNode::class, $parts[0]);
        self::assertSame("\$\x80", $parts[0]->name());
    }

    /** @return iterable<string, array{string, string}> */
    public static function malformedInterpolations(): iterable
    {
        yield 'heredoc indentation' => [
            "<?php \$a = <<<EOT\n  a \$b\n c\n  EOT;\n",
            'Invalid body indentation level (expecting an indentation level of at least 2)',
        ];
        yield 'offset of a simple variable' => ['<?php "$a[-]";', 'Expected a name, a number or a variable as the offset of an interpolated variable'];
        yield 'tokens left in ${…}' => ['<?php "${a b}";', "Unexpected 'b' in interpolation"];
    }

    #[DataProvider('malformedInterpolations')]
    #[Test]
    public function theScannerReportsToABagWhenItHasOne(string $source, string $message): void
    {
        $token = self::stringToken($source);
        $bag   = new DiagnosticBag();

        self::assertInstanceOf(InterpolatedStringNode::class, (new StringInterpolation(new ExpressionParser()))->parse($token, $bag));
        self::assertSame([$message], array_map(static fn($d): string => $d->message, $bag->all()));
        self::assertInstanceOf(InterpolatedStringNode::class, (new StringInterpolation(new ExpressionParser()))->parse($token, null));
    }

    /** @return array{InterpolatedStringNode, list<string>} */
    private static function interpolation(string $source): array
    {
        $result = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false));
        $node   = $result->ast?->children()[0] ?? null;
        self::assertInstanceOf(ExpressionStmtNode::class, $node);
        $string = $node->expression();
        if ($string instanceof AssignNode) {
            $string = $string->value();
        }
        self::assertInstanceOf(InterpolatedStringNode::class, $string);

        return [$string, array_map(static fn($d): string => $d->message, $result->diagnostics->all())];
    }

    private static function stringToken(string $source): Token
    {
        foreach ((new PhpLexer())->tokens($source, new DiagnosticBag()) as $token) {
            if (str_starts_with($token->lexeme, '"') || str_starts_with($token->lexeme, '<<<')) {
                return $token;
            }
        }

        self::fail("no string literal in {$source}");
    }
}
