<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Parser\Pratt\ExpressionParser;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Parser\ResourceExhausted;
use KaririCode\Parser\Core\Token\TokenCursor;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ParserProgressCertificationTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function cases(): iterable
    {
        yield 'parameters' => ['function f(int $a, string $b) {}', false];
        yield 'missing parameter separator' => ['function f(int $a int $b) {}', true];
        yield 'union and intersection' => ['function f((A&B)|C $a, D &$b): E|F {}', false];
        yield 'incomplete type' => ['function f(A| $a) {}', true];
        yield 'class members' => ['class A { public static int $a; private function f() {} }', false];
        yield 'broken class body' => ['class A { ) }', true];
        yield 'unclosed class' => ['class A { public int $a;', true];
        yield 'switch' => ['switch ($a) { case 1: echo 2; break; default: break; }', false];
        yield 'unclosed switch' => ['switch ($a) { case 1: echo 2;', true];
        yield 'statement list' => ['if ($a) { echo 1, 2; } else { return; }', false];
        yield 'catch types' => ['try {} catch (A|B $e) {}', false];
        yield 'class constants' => ['class A { const X = 1, Y = 2; }', false];
        yield 'declare' => ['declare(ticks=1);', false];
        yield 'invalid declare' => ['declare(1);', true];
        yield 'property hooks' => ['class A { public int $a { get => 1; } }', false];
        yield 'broken property hook' => ['class A { public int $a { ) } }', true];
        yield 'trait adaptation' => ['class C { use A, B { A::f insteadof B; A::f as private g; } }', false];
        yield 'broken adaptation' => ['class C { use A { ) } }', true];
        yield 'stalled adaptation boundary' => ['class C { use A { { } }', true];
        yield 'arguments' => ['f($x, 1);', false];
        yield 'broken arguments' => ['f($x;);', true];
        yield 'destructuring hole' => ['[, $x] = $values;', false];
        yield 'broken array' => ['$x = [1;];', true];
        yield 'throw expression' => ['$x = $y ?? throw new E();', false];
        yield 'dynamic class' => ['$x = new $obj->name[0];', false];
        yield 'expression statement' => ['$x;', false];
    }

    #[DataProvider('cases')]
    #[Test]
    public function smallProgramsCompleteWithinDeterministicBudget(string $body, bool $hasErrors): void
    {
        $checks = 0;
        $source = '<?php ' . $body;
        $limits = new ResourceLimits(
            maxTokens: 256,
            maxNodes: 512,
            maxTreeDepth: 64,
            maxRecursionDepth: 64,
            cancellationProbe: static function () use (&$checks): bool {
                return ++$checks > 1024;
            },
        );
        $result = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false, limits: $limits));
        // An aborted parse has no AST, and must not be mistaken for ordinary recovery.
        self::assertNotNull($result->ast, $source);
        self::assertSame($hasErrors, $result->hasErrors(), $source);
    }

    #[Test]
    public function classReferenceDepthLimitInterruptsPostfixScan(): void
    {
        $bag = new DiagnosticBag();
        $budget = new ResourceBudget(new ResourceLimits(maxTreeDepth: 8), $bag);
        $source = 'new $x' . str_repeat('->p', 64) . ';';
        $cursor = TokenCursor::fromTokens(iterator_to_array((new PhpLexer())->fragment($source, 0), false), $bag, $budget);
        $aborted = false;
        try {
            (new ExpressionParser())->parse($cursor);
        } catch (ResourceExhausted) {
            $aborted = true;
        }
        self::assertTrue($aborted);
        self::assertLessThan(32, $cursor->position());
    }

    #[Test]
    public function nonOperatorCannotBeConsumedAtNegativeBindingPower(): void
    {
        $bag = new DiagnosticBag();
        $checks = 0;
        $budget = new ResourceBudget(new ResourceLimits(maxNodes: 32, cancellationProbe: static function () use (&$checks): bool {
            return ++$checks > 128;
        }), $bag);
        $cursor = TokenCursor::fromTokens(iterator_to_array((new PhpLexer())->fragment('$x;', 0), false), $bag, $budget);
        $node = (new ExpressionParser())->parse($cursor, -1);
        self::assertInstanceOf(VariableNode::class, $node);
        self::assertSame('$x', $node->name());
        self::assertSame(TokenKind::Semicolon, $cursor->current()->kind);
        self::assertTrue($bag->isEmpty());
    }
}
