<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\Severity;
use KaririCode\Parser\ValueObject\Diagnostic;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DiagnosticBagTest extends TestCase
{
    private function span(): Span
    {
        $pos = new Position(1, 0, 0);
        return new Span($pos, $pos);
    }

    #[Test]
    public function addAndRetrieveErrors(): void
    {
        $bag = new DiagnosticBag();
        $bag->add(new Diagnostic(9601, Severity::Error, PassKind::Parse, 'test', $this->span()));

        self::assertCount(1, $bag->errors());
        self::assertSame(1, $bag->errorCount());
    }

    #[Test]
    public function forPassReturnsO1(): void
    {
        $bag = new DiagnosticBag();
        $bag->add(new Diagnostic(9501, Severity::Error, PassKind::Lex, 'lex error', $this->span()));
        $bag->add(new Diagnostic(9601, Severity::Error, PassKind::Parse, 'parse error', $this->span()));

        $lexDiags = $bag->forPass(PassKind::Lex);
        self::assertCount(1, $lexDiags);
        self::assertSame(9501, $lexDiags[0]->code);
    }

    #[Test]
    public function cascadeSuppression(): void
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

    #[Test]
    public function cascadeWindowClosesAfterTokenTicks(): void
    {
        $bag = new DiagnosticBag();
        $bag->suppressCascade(2, 9601);
        $bag->tickCascade();
        $bag->tickCascade();
        $bag->add(new Diagnostic(9610, Severity::Error, PassKind::Parse, 'independent', $this->span()));

        self::assertSame(1, $bag->errorCount());
    }

    #[Test]
    public function nonErrorsCannotExhaustThePrimaryErrorBudget(): void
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

    #[Test]
    public function errorsDoNotConsumeNonErrorCapacity(): void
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

    #[Test]
    public function terminalResourceDiagnosticSurvivesExhaustedCapacityAndCascade(): void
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

    #[Test]
    public function insertPlacesADiagnosticWhereASourceOrderPassWouldHave(): void
    {
        // The linker's errors (CompileTimeLinker): before the first
        // diagnostic that starts after the offset Zend reports them at.
        $bag = new DiagnosticBag();
        $bag->add(new Diagnostic(9811, Severity::Error, PassKind::TypeCheck, 'at 10', $this->at(10)));
        $bag->add(new Diagnostic(9630, Severity::Warning, PassKind::TypeCheck, 'at 30', $this->at(30)));
        $bag->add(new Diagnostic(9601, Severity::Error, PassKind::Parse, 'at 50', $this->at(50)));

        $bag->insert(new Diagnostic(9812, Severity::Error, PassKind::TypeCheck, 'linked', $this->at(5)), offset: 30);

        self::assertSame(['at 10', 'at 30', 'linked', 'at 50'], array_map(static fn(Diagnostic $d): string => $d->message, $bag->all()));
        self::assertSame(['at 10', 'linked', 'at 50'], array_map(static fn(Diagnostic $d): string => $d->message, $bag->errors()));
        self::assertSame(['at 10', 'at 30', 'linked'], array_map(static fn(Diagnostic $d): string => $d->message, $bag->forPass(PassKind::TypeCheck)));
        self::assertSame(3, $bag->errorCount());

        $bag->insert(new Diagnostic(9812, Severity::Error, PassKind::TypeCheck, 'first', $this->at(0)), offset: 9);
        $bag->insert(new Diagnostic(9812, Severity::Error, PassKind::TypeCheck, 'last', $this->at(0)), offset: 50);

        self::assertSame(['first', 'at 10', 'at 30', 'linked', 'at 50', 'last'], array_map(static fn(Diagnostic $d): string => $d->message, $bag->all()));
        self::assertSame('first', $bag->errors()[0]->message);
        self::assertSame(['first', 'at 10', 'linked', 'at 50', 'last'], array_map(static fn(Diagnostic $d): string => $d->message, $bag->errors()));
    }

    #[Test]
    public function insertKeepsTheLimitsAndTheCascadeOfAdd(): void
    {
        $bag = new DiagnosticBag(max: 1);
        $bag->add(new Diagnostic(9811, Severity::Error, PassKind::TypeCheck, 'kept', $this->at(10)));
        $bag->insert(new Diagnostic(9812, Severity::Error, PassKind::TypeCheck, 'over the limit', $this->at(0)), offset: 0);

        self::assertSame(['kept'], array_map(static fn(Diagnostic $d): string => $d->message, $bag->all()));
        self::assertSame(['kept'], array_map(static fn(Diagnostic $d): string => $d->message, $bag->errors()));
        self::assertTrue($bag->isTruncated());

        $bag = new DiagnosticBag();
        $bag->add(new Diagnostic(9601, Severity::Error, PassKind::Parse, 'primary', $this->at(10)));
        $bag->suppressCascade(2, 9601);
        $bag->insert(new Diagnostic(9812, Severity::Error, PassKind::TypeCheck, 'inside the window', $this->at(0)), offset: 0);

        self::assertSame([9603, 9601], array_map(static fn(Diagnostic $d): int => $d->code, $bag->all()));
        self::assertSame(['primary'], array_map(static fn(Diagnostic $d): string => $d->message, $bag->errors()));
        self::assertSame(1, $bag->errorCount());
    }

    private function at(int $offset): Span
    {
        $pos = new Position(1, $offset, $offset);

        return new Span($pos, $pos);
    }

    #[Test]
    public function maxErrorBudget(): void
    {
        $bag = new DiagnosticBag(max: 2);

        for ($i = 0; $i < 5; $i++) {
            $bag->add(new Diagnostic(9601, Severity::Error, PassKind::Parse, "error {$i}", $this->span()));
        }

        self::assertSame(2, $bag->errorCount());
    }
}
