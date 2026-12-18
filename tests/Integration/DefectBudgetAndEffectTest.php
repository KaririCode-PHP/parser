<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\NopNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\Severity;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DefectBudgetAndEffectTest extends TestCase
{
    /** @return iterable<string, array{string, int, bool}> */
    public static function limits(): iterable
    {
        foreach (['source bytes', 'lexer tokens', 'AST nodes', 'AST depth', 'parser recursion'] as $kind) {
            foreach ([2, 3, 4] as $work) {
                yield $kind . ' ' . $work => [$kind, $work, $work <= 3];
            }
        }
    }

    #[DataProvider('limits')]
    #[Test]
    public function inclusiveLimitsRejectOnlyFirstOverflow(string $kind, int $work, bool $allowed): void
    {
        $bag = new DiagnosticBag();
        $limits = match ($kind) {
            'source bytes' => new ResourceLimits(maxSourceBytes: 3),
            'lexer tokens' => new ResourceLimits(maxTokens: 3),
            'AST nodes' => new ResourceLimits(maxNodes: 3),
            'AST depth' => new ResourceLimits(maxTreeDepth: 3),
            'parser recursion' => new ResourceLimits(maxRecursionDepth: 3),
            default => throw new \LogicException('Unknown limit'),
        };
        $budget = new ResourceBudget($limits, $bag);
        $aborted = false;
        try {
            self::perform($budget, $kind, $work);
        } catch (\RuntimeException $error) {
            self::assertSame('Parse resource budget exhausted', $error->getMessage());
            $aborted = true;
        }

        self::assertSame(!$allowed, $aborted);
        if ($allowed) {
            self::assertTrue($bag->isEmpty());

            return;
        }

        self::assertCount(1, $bag->errors());
        self::assertSame(DiagnosticCode::RESOURCE_LIMIT_EXCEEDED, $bag->errors()[0]->code);
        self::assertSame('Resource limit exceeded: ' . $kind, $bag->errors()[0]->message);
    }

    private static function perform(ResourceBudget $budget, string $kind, int $work): void
    {
        $span = Span::zero();
        switch ($kind) {
            case 'source bytes':
                $budget->acceptSource(str_repeat('x', $work));
                break;
            case 'lexer tokens':
                for ($i = 0; $i < $work; ++$i) {
                    $budget->chargeToken(new Token(TokenKind::Semicolon, ';', $span));
                }
                $budget->chargeToken(new Token(TokenKind::Eof, '', $span));
                break;
            case 'AST nodes':
                $children = [];
                for ($i = 1; $i < $work; ++$i) {
                    $children[] = new NopNode($span);
                }
                $budget->observe(new BlockNode($children, $span));
                break;
            case 'AST depth':
                $node = new NopNode($span);
                for ($i = 1; $i < $work; ++$i) {
                    $node = new BlockNode([$node], $span);
                }
                $budget->observe($node);
                break;
            case 'parser recursion':
                for ($i = 0; $i < $work; ++$i) {
                    $budget->enter($span);
                }
                for ($i = 0; $i < $work; ++$i) {
                    $budget->leave();
                }
                $budget->enter($span);
                $budget->leave();
                break;
        }
    }

    #[Test]
    public function observedNodeIdentityIsChargedOnce(): void
    {
        $bag = new DiagnosticBag();
        $budget = new ResourceBudget(new ResourceLimits(maxNodes: 2), $bag);
        $leaf = new NopNode(Span::zero());
        $root = new BlockNode([$leaf], Span::zero());
        $budget->observe($leaf);
        $budget->observe($root);
        $budget->observe($root);
        $budget->observe(null);
        self::assertTrue($bag->isEmpty());
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Parse resource budget exhausted');
        $budget->observe(new NopNode(Span::zero()));
    }

    #[Test]
    public function cascadeWindowAndResetPreserveExactDiagnosticLifecycle(): void
    {
        $bag = new DiagnosticBag();
        $span = Span::zero();
        $primary = DiagnosticCode::UNEXPECTED_TOKEN;
        $bag->error($primary, PassKind::Parse, 'primary', $span);
        $bag->suppressCascade(2, $primary);
        $bag->error($primary, PassKind::Parse, 'first', $span);
        $bag->tickCascade();
        $bag->error($primary, PassKind::Parse, 'second', $span);
        $bag->tickCascade();
        $bag->error($primary, PassKind::Parse, 'independent', $span);
        $bag->suppressCascade(10, $primary);
        $bag->clearCascade();
        $bag->error($primary, PassKind::Bind, 'next pass', $span);
        $all = $bag->all();
        self::assertCount(5, $all);
        self::assertSame([Severity::Error, Severity::Info, Severity::Info, Severity::Error, Severity::Error], array_column($all, 'severity'));
        self::assertSame([$primary, DiagnosticCode::CASCADE_SUPPRESSED, DiagnosticCode::CASCADE_SUPPRESSED, $primary, $primary], array_column($all, 'code'));
        self::assertSame('(cascade) first', $all[1]->message);
        self::assertSame($primary, $all[1]->cascadeOf);
        self::assertSame([$all[0], $all[3], $all[4]], $bag->errors());
        self::assertSame([$all[4]], $bag->forPass(PassKind::Bind));
        self::assertSame(3, $bag->errorCount());
    }
}
