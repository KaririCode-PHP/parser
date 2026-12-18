<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PhpLexerBoundaryContractsTest extends TestCase
{
    #[Test]
    public function longestOperatorsRetainExactLexemesAndSpans(): void
    {
        $operators = [
            '===' => TokenKind::Identical,
            '!==' => TokenKind::NotIdentical,
            '<=>' => TokenKind::Spaceship,
            '**=' => TokenKind::PowAssign,
            '<<=' => TokenKind::ShiftLeftAssign,
            '>>=' => TokenKind::ShiftRightAssign,
            '??=' => TokenKind::CoalesceAssign,
            '...' => TokenKind::Ellipsis,
            '?->' => TokenKind::NullsafeArrow,
            '<>' => TokenKind::NotEqual,
            '|>' => TokenKind::PipeForward,
            '??' => TokenKind::Coalesce,
            '?' => TokenKind::Question,
        ];
        $source = '<?php ' . implode(' ', array_keys($operators));
        $tokens = self::tokens($source);
        self::assertCount(count($operators) + 2, $tokens);
        $index = 1;
        foreach ($operators as $lexeme => $kind) {
            $token = $tokens[$index++];
            self::assertSame($kind, $token->kind);
            self::assertSame($lexeme, $token->lexeme);
            self::assertSame($lexeme, substr($source, $token->span->start->offset, $token->span->end->offset - $token->span->start->offset));
        }
        self::assertSame(TokenKind::Eof, $tokens[$index]->kind);
    }

    #[Test]
    public function yieldLookaheadRestoresPositionsWhenKeywordDoesNotMatch(): void
    {
        $source = "<?php yield /*\n comment */ fromValue; yield \n from \$items;";
        $tokens = self::tokens($source);
        self::assertSame(TokenKind::KwYield, $tokens[1]->kind);
        self::assertSame('yield', $tokens[1]->lexeme);
        self::assertSame(TokenKind::Identifier, $tokens[2]->kind);
        self::assertSame('fromValue', $tokens[2]->lexeme);
        self::assertSame(2, $tokens[2]->span->start->line);
        self::assertSame(12, $tokens[2]->span->start->column);
        self::assertSame(TokenKind::KwYieldFrom, $tokens[4]->kind);
        self::assertSame("yield \n from", $tokens[4]->lexeme);
        self::assertSame(3, $tokens[4]->span->end->line);
        self::assertSame(5, $tokens[4]->span->end->column);
    }

    #[Test]
    public function closeTagConsumesCrLfButNotFollowingHtml(): void
    {
        $source = "head\n<?PHP // comment ?>\r\nbody<?= 1 ?>tail";
        $tokens = self::tokens($source);
        self::assertSame([
            TokenKind::InlineHtml, TokenKind::OpenTag, TokenKind::CloseTag,
            TokenKind::InlineHtml, TokenKind::OpenTagWithEcho, TokenKind::LiteralInteger,
            TokenKind::CloseTag, TokenKind::InlineHtml, TokenKind::Eof,
        ], array_map(static fn(Token $token): TokenKind => $token->kind, $tokens));
        self::assertSame("?>\r\n", $tokens[2]->lexeme);
        self::assertSame('body', $tokens[3]->lexeme);
        self::assertSame(3, $tokens[3]->span->start->line);
        self::assertSame(0, $tokens[3]->span->start->column);
        self::assertSame('tail', $tokens[7]->lexeme);
    }

    #[Test]
    public function unterminatedCommentReportsOneDiagnosticAndExactEnd(): void
    {
        $bag = new DiagnosticBag();
        $source = "<?php yield /* unfinished\nabc";
        $tokens = iterator_to_array((new PhpLexer())->tokens($source, $bag), false);
        self::assertCount(3, $tokens);
        self::assertSame(TokenKind::KwYield, $tokens[1]->kind);
        self::assertSame(TokenKind::Eof, $tokens[2]->kind);
        self::assertSame(strlen($source), $tokens[2]->span->end->offset);
        self::assertSame(2, $tokens[2]->span->end->line);
        self::assertSame(3, $tokens[2]->span->end->column);
        self::assertCount(1, $bag->errors());
        $error = $bag->errors()[0];
        self::assertSame(DiagnosticCode::UNTERMINATED_BLOCK_COMMENT, $error->code);
        self::assertSame(PassKind::Lex, $error->pass);
        self::assertSame(strlen($source), $error->span->end->offset);
    }

    #[Test]
    public function fragmentUsesBytePositionsAndOriginalLineNumbers(): void
    {
        $source = "pré\n  \$ação";
        $offset = strlen("pré\n  ");
        $tokens = iterator_to_array((new PhpLexer())->fragment($source, $offset), false);
        self::assertCount(2, $tokens);
        self::assertSame(TokenKind::Variable, $tokens[0]->kind);
        self::assertSame('$ação', $tokens[0]->lexeme);
        self::assertSame($offset, $tokens[0]->span->start->offset);
        self::assertSame(2, $tokens[0]->span->start->line);
        self::assertSame(2, $tokens[0]->span->start->column);
        self::assertSame(2 + strlen('$ação'), $tokens[0]->span->end->column);
        self::assertSame(strlen($source), $tokens[1]->span->start->offset);
    }

    /** @return list<Token> */
    private static function tokens(string $source): array
    {
        $bag = new DiagnosticBag();
        $tokens = iterator_to_array((new PhpLexer())->tokens($source, $bag), false);
        self::assertTrue($bag->isEmpty());

        return $tokens;
    }
}
