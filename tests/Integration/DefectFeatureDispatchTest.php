<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\AttributeNode;
use KaririCode\Parser\Core\AST\Decl\ClassConstantNode;
use KaririCode\Parser\Core\AST\Decl\EnumCaseNode;
use KaririCode\Parser\Core\AST\Decl\ParamNode;
use KaririCode\Parser\Core\AST\Decl\PropertyNode;
use KaririCode\Parser\Core\AST\Expr\CastNode;
use KaririCode\Parser\Core\AST\Expr\FunctionCallNode;
use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Expr\MethodCallNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Expr\StaticCallNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Expr\VariadicPlaceholderNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\ConstNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\Core\Parser\Php84CompatibilityRules;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DefectFeatureDispatchTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function initializers(): iterable
    {
        foreach (['constant', 'class constant', 'enum case', 'attribute', 'property', 'parameter'] as $kind) {
            yield $kind => [$kind];
        }
    }

    #[DataProvider('initializers')]
    #[Test]
    public function everyInitializerCarrierIsChecked(string $carrier): void
    {
        $span = Span::zero();
        $cast = new CastNode(TokenKind::CastInt, self::literal(), $span);
        $bag = new DiagnosticBag();
        Php84CompatibilityRules::check(self::carrier($carrier, $cast), $bag, null);
        self::assertCount(1, $bag->errors());
        $diagnostic = $bag->errors()[0];
        self::assertSame(DiagnosticCode::UNSUPPORTED_LANGUAGE_FEATURE, $diagnostic->code);
        self::assertSame(PassKind::Parse, $diagnostic->pass);
        self::assertSame('Cast in constant expression requires PHP 8.5', $diagnostic->message);
        self::assertSame($span, $diagnostic->span);

        $ordinary = new DiagnosticBag();
        Php84CompatibilityRules::check(self::carrier($carrier, self::literal()), $ordinary, null);
        self::assertTrue($ordinary->isEmpty());
    }

    private static function carrier(string $kind, Node $value): Node
    {
        $span = Span::zero();

        return match ($kind) {
            'constant' => new ConstNode(['VALUE' => $value], $span),
            'class constant' => new ClassConstantNode(Visibility::Public, 'VALUE', $value, null, false, $span),
            'enum case' => new EnumCaseNode('CaseA', $value, [], $span),
            'attribute' => new AttributeNode('A', [$value], $span),
            'property' => new PropertyNode(Visibility::Public, null, false, false, null, 'value', $value, [], [], $span),
            'parameter' => new ParamNode(null, 'value', $value, false, false, null, false, [], $span),
            default => throw new \LogicException('Unknown initializer'),
        };
    }

    /** @return iterable<string, array{string, bool}> */
    public static function callableCases(): iterable
    {
        foreach (['function', 'static', 'method'] as $kind) {
            yield $kind . ' placeholder' => [$kind, true];
            yield $kind . ' ordinary argument' => [$kind, false];
        }
    }

    #[DataProvider('callableCases')]
    #[Test]
    public function callableRequiresExactlyOnePlaceholder(string $kind, bool $placeholder): void
    {
        $span = Span::zero();
        $arguments = [$placeholder ? new VariadicPlaceholderNode($span) : self::literal()];
        $call = match ($kind) {
            'function' => new FunctionCallNode(new NameNode('f', $span), $arguments, $span),
            'static' => new StaticCallNode(new NameNode('C', $span), 'f', $arguments, $span),
            'method' => new MethodCallNode(new VariableNode('$obj', $span), 'f', $arguments, false, $span),
            default => throw new \LogicException('Unknown call'),
        };
        $bag = new DiagnosticBag();
        Php84CompatibilityRules::check(new ConstNode(['VALUE' => $call], $span), $bag, null);
        self::assertCount($placeholder ? 1 : 0, $bag->errors());
        if ($placeholder) {
            self::assertSame('First-class callable in constant expression requires PHP 8.5', $bag->errors()[0]->message);
        }
    }

    #[Test]
    public function emptyAndMultipleArgumentCallsAreNotFirstClassCallables(): void
    {
        $span = Span::zero();
        foreach ([[], [self::literal(), self::literal()]] as $args) {
            $bag = new DiagnosticBag();
            $call = new FunctionCallNode(new NameNode('f', $span), $args, $span);
            Php84CompatibilityRules::check(new ConstNode(['VALUE' => $call], $span), $bag, null);
            self::assertTrue($bag->isEmpty());
        }
    }

    /** @return iterable<string, array{int}> */
    public static function checkpoints(): iterable
    {
        yield 'root' => [1];
        yield 'initializer' => [2];
    }

    #[DataProvider('checkpoints')]
    #[Test]
    public function compatibilityCancellationPrecedesDiagnostics(int $cancelAt): void
    {
        $calls = 0;
        $bag = new DiagnosticBag();
        $budget = new ResourceBudget(new ResourceLimits(cancellationProbe: static function () use (&$calls, $cancelAt): bool {
            return ++$calls >= $cancelAt;
        }), $bag);
        $node = new ConstNode(['VALUE' => new CastNode(TokenKind::CastInt, self::literal(), Span::zero())], Span::zero());
        try {
            Php84CompatibilityRules::check($node, $bag, $budget);
            self::fail('Cancellation was ignored');
        } catch (\RuntimeException $error) {
            self::assertSame('Parse resource budget exhausted', $error->getMessage());
        }

        self::assertSame($cancelAt, $calls);
        self::assertCount(1, $bag->errors());
        self::assertSame(DiagnosticCode::RESOURCE_LIMIT_EXCEEDED, $bag->errors()[0]->code);
    }

    private static function literal(): LiteralNode
    {
        return new LiteralNode(TokenKind::LiteralInteger, '1', Span::zero());
    }
}
