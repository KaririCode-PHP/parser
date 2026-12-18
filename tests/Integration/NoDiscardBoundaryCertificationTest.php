<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl;
use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\Core\Semantic\NoDiscardRules;
use KaririCode\Parser\Core\Semantic\NoDiscardScope;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class NoDiscardBoundaryCertificationTest extends TestCase
{
    #[Test]
    public function voidAndNeverDeclarationsAreCaseInsensitiveAcrossCallables(): void
    {
        $span = Span::zero();
        $scope = new NoDiscardScope('');
        $body = new BlockNode([], $span);
        foreach (['VOID', 'NeVeR'] as $name) {
            $type = new Decl\TypeNode($name, false, false, false, [], $span);
            $callables = [
                new Decl\FunctionNode('f', [], $type, $body, false, [], $span),
                new Decl\MethodNode('f', Visibility::Public, false, false, false, false, [], $type, $body, [], $span),
                new Expr\ClosureNode(false, false, [], [], $type, $body, $span),
                new Expr\ArrowFunctionNode(false, false, [], $type, new Expr\NameNode('VALUE', $span), $span),
            ];
            foreach ($callables as $callable) {
                $kind = $callable instanceof Decl\MethodNode ? 'method' : 'function';
                $typeLabel = $name === 'VOID' ? 'void' : 'never returning';
                self::assertSame("A {$typeLabel} {$kind} does not return a value, but #[\\NoDiscard] requires a return value", NoDiscardRules::violation($callable, $scope));
            }
        }
    }

    #[Test]
    public function discardWarningContainsCanonicalMethodNameAndExactSpan(): void
    {
        $span = Span::zero();
        $group = new Decl\AttributeGroupNode([new Decl\AttributeNode('NoDiscard', [], $span)], $span);
        $method = new Decl\MethodNode('Compute', Visibility::Public, true, false, false, false, [], null, new BlockNode([], $span), [$group], $span);
        $class = new Decl\ClassNode('Service', false, false, false, null, [], [$method], [], $span);
        $call = new Expr\StaticCallNode(new Expr\NameNode('SERVICE', $span), 'CoMpUtE', [], $span);
        $dynamic = new Expr\StaticCallNode(new Expr\VariableNode('$class', $span), 'Compute', [], $span);
        $parenthesized = new Expr\StaticCallNode((new Expr\NameNode('Service', $span))->withAttribute('parenthesized', true), 'Compute', [], $span);
        $bag = new DiagnosticBag();
        NoDiscardRules::check(new BlockNode([$class, new ExpressionStmtNode($call, $span), new ExpressionStmtNode($dynamic, $span), new ExpressionStmtNode($parenthesized, $span)], $span), $bag, null);
        self::assertCount(1, $bag->all());
        $diagnostic = $bag->all()[0];
        self::assertSame(DiagnosticCode::DISCARDED_RETURN_VALUE, $diagnostic->code);
        self::assertSame('The return value of service::compute() is expected to be consumed', $diagnostic->message);
        self::assertSame($call->span(), $diagnostic->span);
    }
}
