<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Conformance;

use KaririCode\Exception\ErrorCodeTable;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Exception\PsCode;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PsCode and the diagnostic codes against the ecosystem registry of record,
 * CODE-BLOCKS.md of kariricode/exception, read from the installed package
 * (ADR-011).
 */
#[CoversNothing]
final class CodeBlockRegistryTest extends TestCase
{
    private const string REGISTRY = __DIR__ . '/../../vendor/kariricode/exception/CODE-BLOCKS.md';

    #[Test]
    public function psCodeIsAValidCodeTable(): void
    {
        $table = new ErrorCodeTable(PsCode::class);

        self::assertSame('PS', $table->prefix);
        self::assertSame([9500, 9999], [$table->block->first, $table->block->last]);
    }

    #[Test]
    public function theRegistryGivesThisPackageItsBlockAndPrefix(): void
    {
        $registry = file(self::REGISTRY, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($registry);
        $rows = array_values(array_filter(
            $registry,
            static fn(string $line): bool => str_contains($line, '| kariricode/parser |'),
        ));

        // The registry lists the block as proposed until kariricode/exception
        // records the claim (QD-V433 open items).
        self::assertCount(1, $rows, 'one block for kariricode/parser');
        self::assertMatchesRegularExpression('/\A\| 9500–9999 \| PS \| kariricode\/parser \| (released|claimed|proposed) \|/u', $rows[0]);
    }

    /** SPEC-001 §4: a hundred codes per pass, pipeline exceptions last. */
    #[Test]
    public function codesFollowTheDocumentedLayout(): void
    {
        $ranges = [
            'lexer' => [9500, 9599],
            'syntax' => [9600, 9699],
            'binder' => [9700, 9799],
            'type checker' => [9800, 9899],
            'grammar and plugins' => [9900, 9989],
            'pipeline exceptions' => [9990, 9999],
        ];
        $codes = [...DiagnosticCode::all(), ...array_map(static fn(PsCode $case): int => $case->value, PsCode::cases())];

        foreach ($codes as $code) {
            $inRange = array_filter($ranges, static fn(array $range): bool => $code >= $range[0] && $code <= $range[1]);
            self::assertCount(1, $inRange, $code . ' sits in a documented range');
        }

        self::assertSame(9990, PsCode::MissingStatementContext->value);
        self::assertSame(DiagnosticCode::GRAMMAR_DUPLICATE_ID, PsCode::GrammarDuplicateId->value, 'the exception and the diagnostic of a duplicate grammar share a code');
    }
}
