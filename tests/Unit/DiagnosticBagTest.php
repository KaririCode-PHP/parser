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
        $bag->add(new Diagnostic(9101, Severity::Error, PassKind::Parse, 'test', $this->span()));

        $this->assertCount(1, $bag->errors());
        $this->assertSame(1, $bag->errorCount());
    }

    public function testForPassReturnsO1(): void
    {
        $bag = new DiagnosticBag();
        $bag->add(new Diagnostic(9001, Severity::Error, PassKind::Lex, 'lex error', $this->span()));
        $bag->add(new Diagnostic(9101, Severity::Error, PassKind::Parse, 'parse error', $this->span()));

        $lexDiags = $bag->forPass(PassKind::Lex);
        $this->assertCount(1, $lexDiags);
        $this->assertSame(9001, $lexDiags[0]->code);
    }

    public function testCascadeSuppression(): void
    {
        // Contract (ADR-002 §5): the primary error is reported first, then
        // the window is opened; errors inside the window are demoted.
        $bag = new DiagnosticBag();
        $bag->add(new Diagnostic(9101, Severity::Error, PassKind::Parse, 'primary', $this->span()));
        $bag->suppressCascade(2, 9101);
        $bag->add(new Diagnostic(9110, Severity::Error, PassKind::Parse, 'secondary', $this->span()));

        $errors = $bag->errors();
        $this->assertCount(1, $errors);
        $this->assertSame(9101, $errors[0]->code);
        $this->assertSame(9103, $bag->all()[1]->code);
        $this->assertSame(Severity::Info, $bag->all()[1]->severity);
    }

    public function testCascadeWindowClosesAfterTokenTicks(): void
    {
        $bag = new DiagnosticBag();
        $bag->suppressCascade(2, 9101);
        $bag->tickCascade();
        $bag->tickCascade();
        $bag->add(new Diagnostic(9110, Severity::Error, PassKind::Parse, 'independent', $this->span()));

        $this->assertSame(1, $bag->errorCount());
    }

    public function testMaxErrorBudget(): void
    {
        $bag = new DiagnosticBag(max: 2);

        for ($i = 0; $i < 5; $i++) {
            $bag->add(new Diagnostic(9101, Severity::Error, PassKind::Parse, "error {$i}", $this->span()));
        }

        $this->assertSame(2, $bag->errorCount());
    }
}
