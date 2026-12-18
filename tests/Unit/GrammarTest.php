<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Contract\Grammar;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Exception\ConfigurationException;
use KaririCode\Parser\Core\Grammar\GrammarRegistry;
use KaririCode\Parser\Core\Grammar\PhpGrammar;
use KaririCode\Parser\Core\Parser\Recovery\SynchronizationSet;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class GrammarTest extends TestCase
{
    #[Test]
    public function phpGrammarNamesTheTokensThatBeginStatementsAndExpressions(): void
    {
        $php = new PhpGrammar();

        self::assertSame('php', $php->id());
        self::assertSame('8.4-8.6', $php->phpVersionRange());
        self::assertTrue($php->isStatementLeader(TokenKind::KwIf));
        self::assertTrue($php->isStatementLeader(TokenKind::Semicolon));
        self::assertFalse($php->isStatementLeader(TokenKind::Plus));
        self::assertTrue($php->isExpressionLeader(TokenKind::Variable));
        self::assertTrue($php->isExpressionLeader(TokenKind::MagicProperty));
        self::assertFalse($php->isExpressionLeader(TokenKind::Semicolon));
        self::assertTrue($php->isStatementLeader(TokenKind::KwFunction) && $php->isExpressionLeader(TokenKind::KwFunction), 'a declaration or a closure');
    }

    #[Test]
    public function theRegistryKeepsOneGrammarPerIdentifier(): void
    {
        $registry = new GrammarRegistry();
        $php      = new PhpGrammar();
        $other    = new class implements Grammar {
            #[\Override]
            public function id(): string
            {
                return 'blade';
            }

            #[\Override]
            public function phpVersionRange(): string
            {
                return '8.4';
            }
        };

        self::assertFalse($registry->has('php'));
        self::assertNull($registry->get('php'));

        $registry->register($php);
        $registry->register($other);

        self::assertTrue($registry->has('php'));
        self::assertSame($php, $registry->get('php'));
        self::assertSame([$php, $other], $registry->all());

        $this->expectException(ConfigurationException::class);
        $registry->register(new PhpGrammar());
    }

    #[Test]
    public function recoveryStopsAtTheTokensThatBeginAProduction(): void
    {
        self::assertSame(['OpenTag', 'KwClass', 'KwInterface', 'KwTrait', 'KwEnum', 'KwFunction', 'KwNamespace', 'KwUse', 'Eof'], array_keys(SynchronizationSet::topLevel()));
        self::assertSame(['Semicolon', 'LeftBrace', 'RightBrace', 'KwElse', 'KwElseif', 'KwEndIf',
            'KwEndWhile', 'KwEndFor', 'KwEndForeach', 'KwCase', 'KwDefault', 'KwEndSwitch',
            'KwCatch', 'KwFinally', 'KwEndDeclare', 'CloseTag', 'KwIf', 'KwWhile', 'KwFor',
            'KwForeach', 'KwReturn', 'KwThrow', 'KwTry', 'Eof'], array_keys(SynchronizationSet::statement()));
        self::assertSame(['Semicolon', 'RightParen', 'RightBracket', 'RightBrace', 'Comma', 'Eof'], array_keys(SynchronizationSet::expression()));
    }
}
