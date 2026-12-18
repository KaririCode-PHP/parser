<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Parser\ResourceExhausted;
use KaririCode\Parser\ValueObject\ResourceLimits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LexerBoundaryTest extends TestCase
{
    /** @return array<string, array{string, TokenKind}> */
    public static function terminalLexemes(): array
    {
        return [
            'variable ASCII boundaries' => ['$aAzZ09_', TokenKind::Variable],
            'variable high byte' => ["\$a\x80", TokenKind::Variable],
            'identifier ASCII boundaries' => ['aAzZ09_', TokenKind::Identifier],
            'identifier high byte' => ["a\x80", TokenKind::Identifier],
            'qualified identifier' => ['A\\Z09', TokenKind::QualifiedName],
            'integer' => ['109_90', TokenKind::LiteralInteger],
            'fraction' => ['1.909_09', TokenKind::LiteralFloat],
            'exponent' => ['1e+90', TokenKind::LiteralFloat],
            'hexadecimal' => ['0x09aAfF', TokenKind::LiteralInteger],
            'octal' => ['0o07_70', TokenKind::LiteralInteger],
            'binary' => ['0b01_10', TokenKind::LiteralInteger],
        ];
    }

    #[DataProvider('terminalLexemes')]
    #[Test]
    public function terminalTokenPreservesEveryBoundaryByte(string $lexeme, TokenKind $kind): void
    {
        $source = '<?php ' . $lexeme;
        $tokens = iterator_to_array((new PhpLexer())->tokens($source), false);

        self::assertCount(3, $tokens);
        self::assertSame(TokenKind::OpenTag, $tokens[0]->kind);
        self::assertSame($kind, $tokens[1]->kind);
        self::assertSame($lexeme, $tokens[1]->lexeme);
        self::assertSame(6, $tokens[1]->span->start->offset);
        self::assertSame(strlen($source), $tokens[1]->span->end->offset);
        self::assertSame(TokenKind::Eof, $tokens[2]->kind);
        self::assertSame(strlen($source), $tokens[2]->span->start->offset);
    }

    /** @return array<string, array{string}> */
    public static function longScans(): array
    {
        $run = str_repeat('1', 16384);

        return [
            'inline HTML' => [str_repeat('x', 16384)],
            'variable' => ['<?php $a' . $run],
            'identifier' => ['<?php a' . $run],
            'integer' => ['<?php ' . $run],
            'fraction' => ['<?php 1.' . $run],
            'exponent' => ['<?php 1e+' . $run],
            'hexadecimal' => ['<?php 0x' . $run],
            'octal' => ['<?php 0o' . $run],
            'binary' => ['<?php 0b' . $run],
            'single quoted string' => ["<?php '" . $run . "'"],
            'double quoted string' => ['<?php "' . $run . '"'],
            'block comment' => ['<?php /*' . $run . '*/'],
            'line comment' => ['<?php //' . $run],
        ];
    }

    #[DataProvider('longScans')]
    #[Test]
    public function cancellationInterruptsIndividualLongScan(string $source): void
    {
        $checks = 0;
        $bag = new DiagnosticBag();
        $budget = new ResourceBudget(new ResourceLimits(cancellationProbe: static function () use (&$checks): bool {
            return ++$checks === 4;
        }), $bag);
        $lexer = new PhpLexer();

        try {
            iterator_to_array($lexer->tokens(source: $source, bag: $bag, budget: $budget), false);
            self::fail('Expected cancellation inside the scanner');
        } catch (ResourceExhausted) {
            self::assertSame(4, $checks);
            self::assertCount(1, $bag->errors());
            $error = $bag->errors()[0];
            self::assertSame(DiagnosticCode::RESOURCE_LIMIT_EXCEEDED, $error->code);
            self::assertSame('Resource limit exceeded: cancelled', $error->message);
            self::assertLessThan(8192, $error->span->start->offset);
        }

        $tokens = iterator_to_array($lexer->tokens('<?php 1'), false);
        self::assertSame(TokenKind::LiteralInteger, $tokens[1]->kind);
    }
}
