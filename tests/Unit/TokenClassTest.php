<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\Pratt\TokenClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** Token classes the grammar asks about: labels as Zend defines them, class names. */
final class TokenClassTest extends TestCase
{
    /** @return array<string, array{string, bool}> */
    public static function labels(): array
    {
        return [
            'lowercase' => ['abc', true],
            'the last lowercase letter' => ['z', true],
            'uppercase' => ['Abc', true],
            'the last uppercase letter' => ['Z9', true],
            'underscore' => ['_x', true],
            'the first high byte' => ["\x80x", true],
            'the last high byte' => ["\xff", true],
            'utf-8' => ['ação', true],
            'digits after the first byte' => ['a1_2', true],
            'a leading digit' => ['0a', false],
            'a dollar' => ['$a', false],
            'empty' => ['', false],
            'punctuation inside' => ['a-b', false],
            'the byte before a' => ['`a', false],
            'the byte after z' => ['{a', false],
            'the byte before A' => ['@a', false],
            'the byte after Z' => ['[a', false],
        ];
    }

    #[DataProvider('labels')]
    #[Test]
    public function labelsFollowZendsDefinition(string $lexeme, bool $label): void
    {
        self::assertSame($label, TokenClass::isLabel($lexeme));
    }

    #[Test]
    public function classNamesExcludeReservedWordsButEnum(): void
    {
        foreach ([TokenKind::Identifier, TokenKind::QualifiedName, TokenKind::FullyQualifiedName, TokenKind::RelativeName, TokenKind::KwEnum] as $kind) {
            self::assertTrue(TokenClass::isClassName($kind), $kind->name);
        }

        foreach ([TokenKind::KwArray, TokenKind::KwSelf, TokenKind::KwStatic, TokenKind::KwInt, TokenKind::Variable] as $kind) {
            self::assertFalse(TokenClass::isClassName($kind), $kind->name);
        }
    }
}
