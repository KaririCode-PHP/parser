<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\ArrayAccessNode;
use KaririCode\Parser\Core\AST\Expr\AssignNode;
use KaririCode\Parser\Core\AST\Expr\InterpolatedStringNode;
use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use PhpParser\Node as Oracle;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── Interpolation against nikic/php-parser, live ─────────────────────
//
// Each literal is parsed by both parsers; the decoded literal parts and
// the kind of each embedded expression must agree. Escapes, offsets,
// member chains, the three curly forms and heredoc indentation follow the
// Zend scanner (ST_DOUBLE_QUOTES, ST_HEREDOC, ST_BACKQUOTE, ST_VAR_OFFSET).

final class InterpolationOracleTest extends TestCase
{
    /** nikic node types and the NodeKind names of the same expressions. */
    private const array KINDS = [
        'Expr_Variable'               => 'Variable',
        'Expr_ArrayDimFetch'          => 'ArrayAccess',
        'Expr_PropertyFetch'          => 'PropertyAccess',
        'Expr_NullsafePropertyFetch'  => 'NullsafePropertyAccess',
        'Expr_MethodCall'             => 'MethodCall',
        'Expr_StaticPropertyFetch'    => 'StaticPropertyAccess',
        'Expr_FuncCall'               => 'FunctionCall',
    ];

    /** @return array<string, array{string}> */
    public static function literals(): array
    {
        return [
            'simple'                 => ['"a $b c"'],
            'decimal offset'         => ['"$a[0]!"'],
            'negative offset'        => ['"$a[-1]"'],
            'hex and binary offsets' => ['"$a[0x1A] $a[0b11]"'],
            'bare-word offset'       => ['"$a[key]"'],
            'variable offset'        => ['"$a[$k]"'],
            'one property level'     => ['"$o->p->q"'],
            'nullsafe property'      => ['"$o?->p"'],
            'curly chain'            => ['"{$o->p->q[0]}"'],
            'curly call'             => ['"{$o->m(1, \'x\')} done"'],
            'curly nested dims'      => ['"{$a[\'k\'][0]}"'],
            'double-quoted key'      => ['"a {$d["k"]} b \\"{$d["k"]}\\""'],
            'quote and brace in key' => ['"{$d["}\\""]}!"'],
            'interpolated key'       => ['"{$d["a{$x["y"]}"]} $z"'],
            'comment in braces'      => ['"{$a /* } " */ } end"'],
            'string in dollar brace' => ['"$a${"y$a"}y"'],
            'backtick in braces'     => ['"{$a(`ls`)}"'],
            'quote in shell braces'  => ['`echo {$a["k"]}`'],
            'dollar brace name'      => ['"${name}"'],
            'dollar brace offset'    => ['"${name[1]}"'],
            'dollar brace expr'      => ['"${\'dyn\'}"'],
            'escapes'                => ['"\\n\\t\\v\\e\\f\\r\\\\ \\$ \\" \\0 \\7 \\101 \\x41 \\u{41} \\u{1F600} $a"'],
            'unknown escape'         => ['"\\q \\x \\u $a"'],
            'escaped brace'          => ['"\\{$a}"'],
            'brace and space'        => ['"{ $a}"'],
            'lone dollars'           => ['"$ $1 $a"'],
            'heredoc'                => ["<<<EOT\n  a \$b\n    c {\$d}\n  EOT"],
            'quoted heredoc label'   => ["<<<\"EOT\"\nx \$y\\tz\nEOT"],
            'heredoc with tabs'      => ["<<<EOT\n\t\ta \$b\n\t\tEOT"],
            'heredoc escapes'        => ["<<<EOT\n\\\$a \\x41 \$b\nEOT"],
            'shell exec'             => ['`echo $a > /dev/null`'],
            'plain shell exec'       => ['`ls -la`'],
            'binary prefix'          => ['b"a $b {$c->d}"'],
            'upper binary prefix'    => ['B"$a[0] \\$ x"'],
            'binary heredoc'         => ["b<<<EOT\n  a \$b\n  EOT"],
        ];
    }

    #[DataProvider('literals')]
    #[Test]
    public function partsAreThoseOfTheZendScanner(string $literal): void
    {
        $source = "<?php \$x = {$literal};";

        self::assertSame(self::oracle($source), self::ours($source), $literal);
    }

    /** @return list<string> */
    private static function oracle(string $source): array
    {
        $statement = ((new ParserFactory())->createForNewestSupportedVersion()->parse($source) ?? [])[0] ?? null;
        self::assertInstanceOf(Oracle\Stmt\Expression::class, $statement);
        self::assertInstanceOf(Oracle\Expr\Assign::class, $statement->expr);
        $value = $statement->expr->expr;
        self::assertTrue($value instanceof Oracle\Scalar\InterpolatedString || $value instanceof Oracle\Expr\ShellExec, $value->getType());

        return array_values(array_map(
            static fn(Oracle $part): string => $part instanceof Oracle\InterpolatedStringPart ? 'L:' . $part->value : (self::KINDS[$part->getType()] ?? $part->getType()),
            $value->parts,
        ));
    }

    /**
     * `${label}` names a variable only where Zend's scanner reads a
     * T_STRING_VARNAME: the label right after `${` and right before `[` or
     * `}`; otherwise the braces hold an expression (a constant, here).
     *
     * @return array<string, array{string, bool}>
     */
    public static function dollarBraceForms(): array
    {
        return [
            'label'                  => ['"${name}"', true],
            'space before the label' => ['"${ name}"', false],
            'space after the label'  => ['"${name }"', false],
            'label on its own line'  => ["\"\${\n    FOO\n}\"", false],
            'label and offset'       => ['"${name[1]}"', true],
            'space before the offset' => ['"${name [1]}"', false],
        ];
    }

    #[DataProvider('dollarBraceForms')]
    #[Test]
    public function dollarBraceNamesAVariableWhereZendReadsALabel(string $literal, bool $named): void
    {
        $source = "<?php \$x = {$literal};";
        $oracle = ((new ParserFactory())->createForNewestSupportedVersion()->parse($source) ?? [])[0] ?? null;
        self::assertInstanceOf(Oracle\Stmt\Expression::class, $oracle);
        self::assertInstanceOf(Oracle\Expr\Assign::class, $oracle->expr);
        self::assertInstanceOf(Oracle\Scalar\InterpolatedString::class, $oracle->expr->expr);
        $part     = $oracle->expr->expr->parts[0];
        $variable = $part instanceof Oracle\Expr\ArrayDimFetch ? $part->var : $part;
        self::assertInstanceOf(Oracle\Expr\Variable::class, $variable);
        self::assertSame($named, \is_string($variable->name));

        $value = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false))->ast?->children()[0];
        self::assertInstanceOf(ExpressionStmtNode::class, $value);
        $assign = $value->expression();
        self::assertInstanceOf(AssignNode::class, $assign);
        $string = $assign->value();
        self::assertInstanceOf(InterpolatedStringNode::class, $string);
        $ours = $string->parts()[0];
        $ours = $ours instanceof ArrayAccessNode ? $ours->array() : $ours;
        self::assertInstanceOf(VariableNode::class, $ours);
        self::assertSame($named, $ours->nameExpression() === null);
    }

    /** @return list<string> */
    private static function ours(string $source): array
    {
        $result = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false));
        self::assertSame([], $result->diagnostics->errors());

        $statement = $result->ast?->children()[0];
        self::assertInstanceOf(ExpressionStmtNode::class, $statement);
        $assign = $statement->expression();
        self::assertInstanceOf(AssignNode::class, $assign);
        $value = $assign->value();
        self::assertInstanceOf(InterpolatedStringNode::class, $value);

        return array_map(
            static fn(Node $part): string => $part instanceof LiteralNode && $part->literalKind() === TokenKind::EncapsedStringPart ? 'L:' . $part->value() : $part->kind()->name,
            $value->parts(),
        );
    }
}
