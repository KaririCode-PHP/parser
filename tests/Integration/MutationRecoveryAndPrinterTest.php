<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\ErrorNode;
use KaririCode\Parser\Core\AST\Expr\TernaryNode;
use KaririCode\Parser\Core\AST\Expr\UnaryNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\NopNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PositionEncoding;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Exception\ConfigurationException;
use KaririCode\Parser\Integration\LspDiagnosticBridge;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Parser\Recovery\ErrorRecovery;
use KaririCode\Parser\Core\Token\TokenCursor;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MutationRecoveryAndPrinterTest extends TestCase
{
    #[Test]
    public function diagnosticDefaultLimitsPreservePrimaryErrors(): void
    {
        $bag = new DiagnosticBag();
        $span = Span::zero();

        for ($i = 0; $i < 800; ++$i) {
            $bag->hint(code: DiagnosticCode::CPCT_REPAIR, pass: PassKind::Parse, message: 'hint', span: $span);
        }

        self::assertSame(800, $bag->count());
        self::assertFalse($bag->isTruncated());
        $bag->hint(code: DiagnosticCode::CPCT_REPAIR, pass: PassKind::Parse, message: 'overflow', span: $span);
        self::assertTrue($bag->isTruncated());

        for ($i = 0; $i < 201; ++$i) {
            $bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: 'error', span: $span);
        }

        self::assertSame(200, $bag->errorCount());
        self::assertCount(200, $bag->errors());
        self::assertSame(1000, $bag->count());
    }

    #[Test]
    public function recoveryBudgetAndDeletionDiagnosticContract(): void
    {
        $bag = new DiagnosticBag();
        $cursor = new TokenCursor((new PhpLexer())->fragment('x ; a b c', 0), $bag);
        $recovery = new ErrorRecovery(1);
        $error = $recovery->recover(cursor: $cursor, bag: $bag, code: DiagnosticCode::UNEXPECTED_TOKEN, expected: [TokenKind::Semicolon]);
        self::assertSame(DiagnosticCode::CPCT_REPAIR, $error->code());
        self::assertSame('Repaired (delete)', $error->message());
        self::assertSame([TokenKind::Semicolon], $error->expected());
        self::assertSame(TokenKind::Semicolon, $cursor->current()->kind);
        self::assertSame(0, $recovery->remainingBudget());
        self::assertSame(1, $bag->errorCount());
        self::assertCount(2, $bag->all());
        self::assertSame("Repair: delete 'x'", $bag->all()[1]->message);
    }

    #[Test]
    public function exhaustedRecoveryDoesNotProbeRepairs(): void
    {
        $bag = new DiagnosticBag();
        $cursor = new TokenCursor((new PhpLexer())->fragment('x ; a b c', 0), $bag);
        $recovery = new ErrorRecovery(0);
        $error = $recovery->recover(cursor: $cursor, bag: $bag, code: DiagnosticCode::UNEXPECTED_TOKEN, expected: [TokenKind::Semicolon]);
        self::assertSame(DiagnosticCode::UNEXPECTED_TOKEN, $error->code());
        self::assertSame('Unrecoverable', $error->message());
        self::assertSame(0, $recovery->remainingBudget());
        self::assertCount(1, $bag->all());
    }

    /** @return iterable<string, array{string, bool}> */
    public static function ternaryCases(): iterable
    {
        yield 'both full' => ['$a ? $b : $c ? $d : $e', true];
        yield 'first full' => ['$a ? $b : $c ?: $d', true];
        yield 'second full' => ['$a ?: $b ? $c : $d', true];
        yield 'both short' => ['$a ?: $b ?: $c', false];
        yield 'grouped' => ['($a ? $b : $c) ? $d : $e', false];
    }

    #[DataProvider('ternaryCases')]
    #[Test]
    public function prattTernaryAssociativityDiagnostics(string $expression, bool $error): void
    {
        $result = (new PhpParser())->parse('<?php ' . $expression . ';');
        self::assertSame($error, $result->hasErrors());
        self::assertInstanceOf(BlockNode::class, $result->ast);
        self::assertInstanceOf(TernaryNode::class, $result->ast->statements()[0]->children()[0]);

        if ($error) {
            self::assertContains(DiagnosticCode::TERNARY_CHAIN, array_column($result->diagnostics->errors(), 'code'));
        }
    }

    /** @return iterable<string, array{PositionEncoding, int}> */
    public static function encodings(): iterable
    {
        yield 'UTF-8' => [PositionEncoding::Utf8, 7];
        yield 'UTF-16' => [PositionEncoding::Utf16, 4];
        yield 'UTF-32' => [PositionEncoding::Utf32, 3];
    }

    #[DataProvider('encodings')]
    #[Test]
    public function lspCoordinatesOnFirstLineAndConsecutiveBlankLines(PositionEncoding $encoding, int $width): void
    {
        $source = "aé🙂\n\nb";
        $bag = new DiagnosticBag();
        $bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: 'first', span: new Span(new Position(line: 1, column: 0, offset: 0), new Position(line: 1, column: 7, offset: 7)));
        $bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: 'last', span: new Span(new Position(line: 3, column: 0, offset: 9), new Position(line: 3, column: 1, offset: 10)));
        $items = (new LspDiagnosticBridge())->toLsp(bag: $bag, source: $source, encoding: $encoding);
        self::assertSame(['start' => ['line' => 0, 'character' => 0], 'end' => ['line' => 0, 'character' => $width]], $items[0]['range']);
        self::assertSame(['start' => ['line' => 2, 'character' => 0], 'end' => ['line' => 2, 'character' => 1]], $items[1]['range']);
    }

    #[Test]
    public function anOperandOfNoExpressionKindPrintsAsACommentUnlessStrict(): void
    {
        $node = new UnaryNode(operator: TokenKind::Minus, operand: new NopNode(Span::zero()), prefix: true, nodeSpan: Span::zero());

        self::assertSame('-/* unprintable Nop */', (new PrettyPrinter())->print($node));
        $this->expectExceptionMessage('PrettyPrinter cannot safely print node "Nop"');
        (new PrettyPrinter(strict: true))->print($node);
    }

    #[Test]
    public function strictPrinterReportsUnprintableKindAndRecoversForNextCall(): void
    {
        $node = new ErrorNode(nodeSpan: Span::zero(), message: 'error', code: DiagnosticCode::UNEXPECTED_TOKEN);
        $printer = new PrettyPrinter(strict: true);

        try {
            $printer->print($node);
            self::fail('Strict printer accepted an error node');
        } catch (ConfigurationException $exception) {
            self::assertStringContainsString('PrettyPrinter cannot safely print node', $exception->getMessage());
            self::assertStringContainsString('Error', $exception->getMessage());
        }

        $result = (new PhpParser())->parse('<?php $x = 1;');
        self::assertInstanceOf(BlockNode::class, $result->ast);
        $output = $printer->printFile($result->ast);
        self::assertStringContainsString('$x = 1;', $output);
        self::assertFalse((new PhpParser())->parse($output)->hasErrors());
    }
}
