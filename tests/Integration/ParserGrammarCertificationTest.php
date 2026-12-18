<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\ClassNode;
use KaririCode\Parser\Core\AST\Decl\PropertyNode;
use KaririCode\Parser\Core\AST\Decl\UseNode;
use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Core\AST\Stmt\SwitchNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PropertyHookKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ParserGrammarCertificationTest extends TestCase
{
    #[Test]
    public function foreachTargetModeDoesNotLeakIntoArrayExpressions(): void
    {
        $parser = new PhpParser();
        $config = new ParseConfig(bind: false, typeCheck: false);
        self::assertFalse($parser->parse('<?php foreach ($rows as [, $value]) {}', $config)->hasErrors());
        $result = $parser->parse('<?php echo [, $value];', $config);
        self::assertTrue($result->hasErrors());
        self::assertSame(DiagnosticCode::EMPTY_ARRAY_ELEMENT, $result->diagnostics->errors()[0]->code);
        self::assertFalse($parser->parse('<?php echo [1, 2];', $config)->hasErrors());
    }

    #[Test]
    public function cloneGroupingAndNamedArgumentsHaveDistinctStructure(): void
    {
        $grouped = self::expression('clone ($object)');
        self::assertInstanceOf(Expr\UnaryNode::class, $grouped);
        self::assertSame(TokenKind::KwClone, $grouped->operator());
        self::assertTrue($grouped->operand()->attribute('parenthesized'));
        $named = self::expression('clone(object: $object)');
        self::assertInstanceOf(Expr\FunctionCallNode::class, $named);
        self::assertTrue($named->callee()->attribute('intrinsicGlobal'));
        self::assertInstanceOf(Expr\NamedArgumentNode::class, $named->arguments()[0]);
        $spread = self::expression('clone(...$args)');
        self::assertInstanceOf(Expr\FunctionCallNode::class, $spread);
        self::assertInstanceOf(Expr\SpreadNode::class, $spread->arguments()[0]);
    }

    #[Test]
    public function anonymousClassFlagsAndStaticPropertyClassReference(): void
    {
        $anonymous = self::expression('new readonly class {}');
        self::assertInstanceOf(Expr\NewNode::class, $anonymous);
        $class = $anonymous->class_();
        self::assertInstanceOf(ClassNode::class, $class);
        self::assertTrue($class->isAnonymous());
        self::assertTrue($class->isReadonly());
        self::assertFalse($class->isAbstract());
        self::assertFalse($class->isFinal());
        $dynamic = self::expression('new C::$class()');
        self::assertInstanceOf(Expr\NewNode::class, $dynamic);
        $reference = $dynamic->class_();
        self::assertInstanceOf(Expr\ClassConstAccessNode::class, $reference);
        self::assertSame('$class', $reference->member());
    }

    #[Test]
    public function legacySwitchSeparatorsPreserveCases(): void
    {
        $switch = self::block('<?php switch ($x) {; case 1; break; default: break; }')->statements()[0];
        self::assertInstanceOf(SwitchNode::class, $switch);
        self::assertCount(2, $switch->cases());
        self::assertFalse($switch->cases()[0]->isDefault());
        self::assertTrue($switch->cases()[1]->isDefault());
        self::assertCount(1, $switch->cases()[0]->body());
        self::assertCount(1, $switch->cases()[1]->body());
    }

    #[Test]
    public function qualifiedImportAndAttributedClosure(): void
    {
        $block = self::block('<?php use \\Vendor\\Lib; #[A] function () {};');
        self::assertCount(2, $block->statements());
        [$import, $statement] = $block->statements();
        self::assertInstanceOf(UseNode::class, $import);
        self::assertSame('Vendor\\Lib', $import->name());
        self::assertInstanceOf(ExpressionStmtNode::class, $statement);
        $closure = $statement->expression();
        self::assertInstanceOf(Expr\ClosureNode::class, $closure);
        self::assertCount(1, $closure->syntaxAttributeGroups());
    }

    #[Test]
    public function explicitPublicWriteVisibilityAndCaseInsensitiveHook(): void
    {
        $class = self::block('<?php class C { public public(set) int $value; public int $computed { GET => 1; } }')->statements()[0];
        self::assertInstanceOf(ClassNode::class, $class);
        self::assertCount(2, $class->members());
        [$value, $computed] = $class->members();
        self::assertInstanceOf(PropertyNode::class, $value);
        self::assertSame(Visibility::Public, $value->writeVisibility());
        self::assertInstanceOf(PropertyNode::class, $computed);
        self::assertCount(1, $computed->hooks());
        self::assertSame(PropertyHookKind::Get, $computed->hooks()[0]->hookKind());
    }

    private static function expression(string $expression): Node
    {
        $statement = self::block('<?php ' . $expression . ';')->statements()[0];
        self::assertInstanceOf(ExpressionStmtNode::class, $statement);

        return $statement->expression();
    }

    private static function block(string $source): BlockNode
    {
        $result = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false));
        self::assertFalse($result->hasErrors(), $source);
        self::assertInstanceOf(BlockNode::class, $result->ast);

        return $result->ast;
    }
}
