<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\ClassNode;
use KaririCode\Parser\Core\AST\Decl\FunctionNode;
use KaririCode\Parser\Core\AST\Decl\NamespaceNode;
use KaririCode\Parser\Core\AST\Decl\TraitAliasNode;
use KaririCode\Parser\Core\AST\Decl\TraitUseNode;
use KaririCode\Parser\Core\AST\Decl\TypeNode;
use KaririCode\Parser\Core\AST\ErrorNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\ReturnNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Parser\Recovery\ErrorRecovery;
use KaririCode\Parser\ValueObject\Diagnostic;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ParseResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Statement grammar at its seams: lists ended by a missing comma, the
 * nesting limits of blocks and type declarations, the cascade window
 * around the compatibility passes, and the smaller declaration forms.
 * Shapes name each node and its children, outermost first.
 */
final class StatementGrammarContractTest extends TestCase
{
    /** @return array<string, array{string, string, list<string>}> source; statement shapes; error messages */
    public static function statements(): array
    {
        return [
            'attribute group with a trailing comma' => ['#[A, ] function f() {}', 'FunctionNode(AttributeGroupNode(AttributeNode), BlockNode)', []],
            'attribute group missing a comma' => ['#[A B] function f() {}', 'ExpressionStmtNode(NameNode) ; BlockNode', ["Expected 'RightBracket', got 'Identifier'"]],
            'use missing a name' => ['use A, , B;', 'UseNode', ["Expected 'Identifier', got 'Comma'"]],
            'group use, then a name' => ['use A\{B}, C;', 'UseGroupNode(UseNode)', ['Expected Semicolon, got \',\'']],
            'a name, then a group use' => ['use A, B\{C};', 'UseGroupNode(UseNode, UseNode)', ["Expected ',' or ';', got '{'"]],
            'group use with a trailing comma' => ['use A\{B, };', 'UseGroupNode(UseNode)', []],
            'group use missing a comma' => ['use A\{B C};', 'UseGroupNode(UseNode) ; NopNode', ["Expected 'RightBrace', got 'Identifier'"]],
            'declare missing a comma' => ['declare(a=1 b=2);', 'DeclareNode(LiteralNode)', ["Expected 'RightParen', got 'Identifier'"]],
            'echo missing a comma' => ['echo 1 2;', 'EchoNode(LiteralNode)', ['Expected Semicolon, got \'2\'']],
            'compound static initialiser' => ['static $a += 1;', 'StaticVarNode(AssignNode(VariableNode, LiteralNode))', ['Expected a variable']],
            'static initialiser' => ['static $a = 1;', 'StaticVarNode(StaticVariableNode(VariableNode, LiteralNode))', []],
            'function keyword, name, no parameters' => ['function foo {}', 'ExpressionStmtNode(ClosureNode(ErrorNode)) ; BlockNode', ["Expected 'LeftParen', got 'Identifier'"]],
            'return before a close tag' => ['return ?>', 'ReturnNode', []],
            'return at the end' => ['return', 'ReturnNode', []],
            'break before a close tag' => ['while (1) { break ?>', 'WhileNode(LiteralNode, BlockNode(BreakNode))', ["Expected 'RightBrace', got 'Eof'"]],
            'enum called as a function' => ['enum(1);', 'ExpressionStmtNode(FunctionCallNode(NameNode, LiteralNode))', []],
            'enum declaration' => ['enum Foo {}', 'EnumNode', []],
            'enum and a name before a parenthesis' => ['enum Foo($x);', 'ExpressionStmtNode(NameNode)', ["Unexpected 'enum' (KwEnum) in expression"]],
            'properties ending in a comma' => ['class A { public $a, $b, ; }', 'ClassNode(PropertyNode, PropertyNode)', ["Expected 'Variable', got 'Semicolon'"]],
            // Zend's grammar takes a hook list on a declaration of one property only (hooked_property).
            'properties, the last hooked' => ['class A { public $a, $b { get => 1; } }', 'ClassNode(PropertyNode, PropertyNode(PropertyHookNode(LiteralNode)))', ["Expected Comma|Semicolon, got '{'"]],
        ];
    }

    /** @param list<string> $errors */
    #[DataProvider('statements')]
    #[Test]
    public function aStatementParsesToItsShape(string $source, string $shape, array $errors): void
    {
        $result = self::parse('<?php ' . $source);

        self::assertSame($errors, self::messages($result));
        self::assertInstanceOf(BlockNode::class, $result->ast);
        self::assertSame($shape, \implode(' ; ', \array_map(self::shape(...), $result->ast->statements())));
    }

    #[Test]
    public function aShortOpenTagIsSkipped(): void
    {
        $result = self::parse("<?php echo 1; ?>\n<? echo 2;");

        self::assertSame([], self::messages($result));
        self::assertInstanceOf(BlockNode::class, $result->ast);
        self::assertSame('EchoNode(LiteralNode) ; EchoNode(LiteralNode)', \implode(' ; ', \array_map(self::shape(...), $result->ast->statements())));
    }

    #[Test]
    public function aFunctionBodyMissingItsBraceExpectsOne(): void
    {
        $function = self::first('<?php function f()');
        self::assertInstanceOf(FunctionNode::class, $function);

        $body = $function->body();
        self::assertInstanceOf(ErrorNode::class, $body);
        self::assertSame([TokenKind::LeftBrace], $body->expected());
    }

    #[Test]
    public function aNamespaceNameDropsALeadingSeparator(): void
    {
        $namespace = self::first('<?php namespace \A;');
        self::assertInstanceOf(NamespaceNode::class, $namespace);
        self::assertSame('A', $namespace->name());
    }

    #[Test]
    public function aTraitAliasTakesAVisibilityOrAName(): void
    {
        foreach (['public' => [Visibility::Public, null], 'protected' => [Visibility::Protected, null], 'private' => [Visibility::Private, null], 'foo' => [null, 'foo']] as $word => [$visibility, $alias]) {
            $class = self::first('<?php class A { use T { m as ' . $word . '; } }');
            self::assertInstanceOf(ClassNode::class, $class);

            $use = $class->members()[0];
            self::assertInstanceOf(TraitUseNode::class, $use);

            $adaptation = $use->adaptations()[0];
            self::assertInstanceOf(TraitAliasNode::class, $adaptation);
            self::assertSame($visibility, $adaptation->visibility(), $word);
            self::assertSame($alias, $adaptation->alias(), $word);
        }
    }

    #[Test]
    public function anIntersectionTypeSpansItsLastPart(): void
    {
        $source   = '<?php function f(): A&B {}';
        $function = self::first($source);
        self::assertInstanceOf(FunctionNode::class, $function);

        $type = $function->returnType();
        self::assertInstanceOf(TypeNode::class, $type);
        self::assertSame('A&B', \substr($source, $type->span()->start->offset, $type->span()->end->offset - $type->span()->start->offset));
    }

    #[Test]
    public function anInvalidHookNameIsReported(): void
    {
        $result = self::parse('<?php class A { public $a { foo => 1; } }');

        self::assertSame(['Unknown hook "foo" for property A::$a, expected "get" or "set"'], self::messages($result));
        // Zend's grammar takes any name for a hook (its compiler rejects it): the tree keeps it.
        self::assertSame('ClassNode(PropertyNode(PropertyHookNode(LiteralNode)))', self::shape(self::first('<?php class A { public $a { foo => 1; } }')));
    }

    /** @return array<string, array{string, int}> source; nesting levels that still parse */
    public static function nestingLimits(): array
    {
        return [
            'blocks' => ['', ErrorRecovery::MAX_DEPTH],
            'a typed parameter' => ['function f(int $a) {}', ErrorRecovery::MAX_DEPTH - 2],
            'a union parameter' => ['function f(A|B $a) {}', ErrorRecovery::MAX_DEPTH - 2],
            'an untyped parameter' => ['function f($a) {}', ErrorRecovery::MAX_DEPTH - 1],
        ];
    }

    #[DataProvider('nestingLimits')]
    #[Test]
    public function theNestingLimitIsExact(string $statement, int $levels): void
    {
        $source = static fn(int $depth): string => '<?php ' . \str_repeat('{', $depth) . $statement . \str_repeat('}', $depth);

        self::assertSame([], self::messages(self::parse($source($levels))));

        $errors = self::parse($source($levels + 1))->diagnostics->errors();
        self::assertCount(1, $errors);
        self::assertSame(DiagnosticCode::NESTING_TOO_DEEP, $errors[0]->code);
    }

    /** @return array<string, array{string, PhpVersion, string}> */
    public static function compatibilityAfterAnError(): array
    {
        return [
            'PHP 8.5 target' => ['<?php $a = ; $f = f(...,);', PhpVersion::Php85, 'First-class callable trailing comma requires PHP 8.6'],
            'PHP 8.4 target' => ['<?php $a = ; $r = $x |> f(...);', PhpVersion::Php84, 'Pipe operator requires PHP 8.5'],
        ];
    }

    #[DataProvider('compatibilityAfterAnError')]
    #[Test]
    public function compatibilityPassesReportPastAnOpenCascade(string $source, PhpVersion $target, string $message): void
    {
        // The syntax error opens a ten-token cascade that is still open at Eof.
        $result = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false, targetVersion: $target));

        self::assertSame(["Expected expression, got ';' (Semicolon)", $message], self::messages($result));
    }

    #[Test]
    public function anUnexpectedDelimiterSuppressesTenTokens(): void
    {
        // `)` opens the window; the missing operand comes one token before
        // it closes, then on the token that closes it.
        $inside = self::parse('<?php ) $x; $y; $z; $a = ;');
        self::assertSame(["Unexpected ')'"], self::messages($inside));

        $after = self::parse('<?php ) $x; $y; $z; -1; $a = ;');
        self::assertSame(["Unexpected ')'", "Expected expression, got ';' (Semicolon)"], self::messages($after));
    }

    #[Test]
    public function passTimingsAreMilliseconds(): void
    {
        $result = self::parse('<?php $a = 1;');

        foreach ($result->passTimings as $pass => $milliseconds) {
            self::assertGreaterThanOrEqual(0.0, $milliseconds, $pass);
            self::assertLessThan(60_000.0, $milliseconds, $pass);
        }
    }

    private static function parse(string $source): ParseResult
    {
        return (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false));
    }

    private static function first(string $source): Node
    {
        $result = self::parse($source);
        self::assertInstanceOf(BlockNode::class, $result->ast);

        return $result->ast->statements()[0];
    }

    /** @return list<string> */
    private static function messages(ParseResult $result): array
    {
        return \array_map(static fn(Diagnostic $diagnostic): string => $diagnostic->message, $result->diagnostics->errors());
    }

    private static function shape(Node $node): string
    {
        $name     = (new \ReflectionClass($node))->getShortName();
        $children = \array_map(self::shape(...), $node->children());

        return $children === [] ? $name : $name . '(' . \implode(', ', $children) . ')';
    }
}
