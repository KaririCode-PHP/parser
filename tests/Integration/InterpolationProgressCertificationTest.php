<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\Pratt\ExpressionParser;
use KaririCode\Parser\Core\Parser\Pratt\StringInterpolation;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Parser\ResourceExhausted;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class InterpolationProgressCertificationTest extends TestCase
{
    #[Test]
    public function everyInterpolationPartAdvancesWithinTheToken(): void
    {
        foreach ([
            '"text\\n $x tail"',
            '"long prefix $obj->property tail"',
            '"long prefix $obj?->property tail"',
            '"prefix $arr[-1] tail"',
            '"prefix {$x} suffix"',
            '`prefix $x tail`',
        ] as $source) {
            $bag = new DiagnosticBag();
            $checks = 0;
            $budget = new ResourceBudget(new ResourceLimits(maxNodes: 64, maxTokens: 64, cancellationProbe: static function () use (&$checks): bool {
                return ++$checks > 128;
            }), $bag);
            $node = (new StringInterpolation(new ExpressionParser()))->parse(self::token($source), $bag, $budget);
            self::assertNotNull($node, $source);
            self::assertTrue($bag->isEmpty());
            self::assertSame($source, $node->raw());
            self::assertCount(3, $node->parts());
            $end = 1;
            foreach ($node->parts() as $part) {
                $span = $part->span();
                self::assertGreaterThanOrEqual($end, $span->start->offset);
                self::assertGreaterThan($span->start->offset, $span->end->offset);
                self::assertLessThanOrEqual(strlen($source) - 1, $span->end->offset);
                $end = $span->end->offset;
            }
            self::assertSame(strlen($source) - 1, $end);
        }
    }

    #[Test]
    public function literalPartsConsumeNodeBudgetBeforeReturningInterpolation(): void
    {
        $bag = new DiagnosticBag();
        $budget = new ResourceBudget(new ResourceLimits(maxNodes: 2), $bag);
        $aborted = false;
        try {
            (new StringInterpolation(new ExpressionParser()))->parse(self::token('"a $x b"'), $bag, $budget);
        } catch (ResourceExhausted) {
            $aborted = true;
        }
        self::assertTrue($aborted);
        self::assertSame(DiagnosticCode::RESOURCE_LIMIT_EXCEEDED, $bag->errors()[0]->code);
        self::assertSame('Resource limit exceeded: AST nodes', $bag->errors()[0]->message);
    }

    private static function token(string $source): Token
    {
        return new Token(TokenKind::LiteralString, $source, new Span(new Position(1, 0, 0), new Position(1, strlen($source), strlen($source))));
    }
}
