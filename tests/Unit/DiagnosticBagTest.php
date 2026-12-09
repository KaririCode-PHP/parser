<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\Severity;
use KaririCode\Parser\ValueObject\Diagnostic;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\TestCase;

final class DiagnosticBagTest extends TestCase
{
    private function span(): Span
    {
        $pos = new Position(1, 0, 0);
        return new Span($pos, $pos);
    }

    public function testAddAndRetrieveErrors(): void
    {
        $bag = new DiagnosticBag();
        $bag->add(new Diagnostic(9601, Severity::Error, PassKind::Parse, 'test', $this->span()));

        self::assertCount(1, $bag->errors());
        self::assertSame(1, $bag->errorCount());
    }

    public function testForPassReturnsO1(): void
    {
        $bag = new DiagnosticBag();
        $bag->add(new Diagnostic(9501, Severity::Error, PassKind::Lex, 'lex error', $this->span()));
        $bag->add(new Diagnostic(9601, Severity::Error, PassKind::Parse, 'parse error', $this->span()));

        $lexDiags = $bag->forPass(PassKind::Lex);
        self::assertCount(1, $lexDiags);
        self::assertSame(9501, $lexDiags[0]->code);
    }

    public function testCascadeSuppression(): void
    {
        // Contract (ADR-002 §5): the primary error is reported first, then
        // the window is opened; errors inside the window are demoted.
        $bag = new DiagnosticBag();
        $bag->add(new Diagnostic(9601, Severity::Error, PassKind::Parse, 'primary', $this->span()));
        $bag->suppressCascade(2, 9601);
        $bag->add(new Diagnostic(9610, Severity::Error, PassKind::Parse, 'secondary', $this->span()));

        $errors = $bag->errors();
        self::assertCount(1, $errors);
        self::assertSame(9601, $errors[0]->code);
        self::assertSame(9603, $bag->all()[1]->code);
        self::assertSame(Severity::Info, $bag->all()[1]->severity);
    }

    public function testCascadeWindowClosesAfterTokenTicks(): void
    {
        $bag = new DiagnosticBag();
        $bag->suppressCascade(2, 9601);
        $bag->tickCascade();
        $bag->tickCascade();
        $bag->add(new Diagnostic(9610, Severity::Error, PassKind::Parse, 'independent', $this->span()));

        self::assertSame(1, $bag->errorCount());
    }

    public function testNonErrorsCannotExhaustThePrimaryErrorBudget(): void
    {
        $bag = new DiagnosticBag(max: 2, maxNonErrors: 1);
        $bag->info(9603, PassKind::Parse, 'first', $this->span());
        $bag->info(9603, PassKind::Parse, 'dropped', $this->span());
        $bag->error(9601, PassKind::Parse, 'primary', $this->span());
        $bag->suppressCascade(10, 9601);
        $bag->clearCascade();
        $bag->error(9814, PassKind::TypeCheck, 'independent', $this->span());

        self::assertTrue($bag->isTruncated());
        self::assertSame(2, $bag->errorCount());
        self::assertSame(3, $bag->count());
    }

    public function testErrorsDoNotConsumeNonErrorCapacity(): void
    {
        $bag = new DiagnosticBag(max: 2, maxNonErrors: 2);
        $bag->error(9601, PassKind::Parse, 'primary', $this->span());
        $bag->warning(9818, PassKind::TypeCheck, 'warning', $this->span());
        $bag->error(9601, PassKind::Parse, 'second primary', $this->span());
        $bag->hint(9603, PassKind::Parse, 'hint', $this->span());

        self::assertFalse($bag->isTruncated());
        self::assertSame(2, $bag->errorCount());
        self::assertSame(4, $bag->count());
        self::assertSame([Severity::Error, Severity::Warning, Severity::Error, Severity::Hint], array_map(static fn(Diagnostic $d): Severity => $d->severity, $bag->all()));

        $bag->info(9603, PassKind::Parse, 'over capacity', $this->span());
        self::assertTrue($bag->isTruncated());
        self::assertSame(4, $bag->count());
    }

    public function testTerminalResourceDiagnosticSurvivesExhaustedCapacityAndCascade(): void
    {
        $bag = new DiagnosticBag(max: 1, maxNonErrors: 0);
        $bag->error(9601, PassKind::Parse, 'primary', $this->span());
        $bag->suppressCascade(3, 9601);
        $bag->resourceLimit('terminal', $this->span());

        self::assertSame(2, $bag->errorCount());
        self::assertSame(2, $bag->count());
        self::assertSame('terminal', $bag->errors()[1]->message);
        self::assertSame($bag->errors(), $bag->forPass(PassKind::Parse));
        self::assertSame(Severity::Error, $bag->errors()[1]->severity);
    }

    public function testMaxErrorBudget(): void
    {
        $bag = new DiagnosticBag(max: 2);

        for ($i = 0; $i < 5; $i++) {
            $bag->add(new Diagnostic(9601, Severity::Error, PassKind::Parse, "error {$i}", $this->span()));
        }

        self::assertSame(2, $bag->errorCount());
    }

    public function testCleanFlagReflectsRecordedTruncatedAndResourceLimitDiagnostics(): void
    {
        $bag = new DiagnosticBag();
        self::assertTrue($bag->clean);
        $bag->add(new Diagnostic(9601, Severity::Error, PassKind::Parse, 'recorded', $this->span()));
        self::assertFalse($bag->clean);

        $zeroBudget = new DiagnosticBag(max: 0, maxNonErrors: 0);
        self::assertTrue($zeroBudget->clean);
        $zeroBudget->error(9601, PassKind::Parse, 'truncated', $this->span());
        self::assertFalse($zeroBudget->clean);
        self::assertSame(0, $zeroBudget->count());
        self::assertTrue($zeroBudget->isTruncated());

        $resourceBag = new DiagnosticBag();
        self::assertTrue($resourceBag->clean);
        $resourceBag->resourceLimit('limit', $this->span());
        self::assertFalse($resourceBag->clean);
    }
}
