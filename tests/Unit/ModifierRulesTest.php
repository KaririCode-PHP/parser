<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\Core\Parser\ModifierRules;
use KaririCode\Parser\Core\Parser\PhpParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── Modifier lists as Zend parses them ───────────────────────────────
//
// Zend refuses a modifier list as its grammar reduces it
// (zend_modifier_list_to_flags(), zend_add_member_modifier(),
// zend_add_class_modifier(), zend_add_anonymous_class_modifier()). The
// parse finds a list Zend takes by its key among ModifierRules::sets()
// and checks any other with ModifierRules::member(): both must agree on
// every list, and PhpParser's copies of the codes must be the codes.

final class ModifierRulesTest extends TestCase
{
    private const array MODIFIERS = [
        TokenKind::KwPublic, TokenKind::KwProtected, TokenKind::KwPrivate, TokenKind::KwPublicSet,
        TokenKind::KwProtectedSet, TokenKind::KwPrivateSet, TokenKind::KwStatic, TokenKind::KwAbstract,
        TokenKind::KwFinal, TokenKind::KwReadonly, TokenKind::KwVar,
    ];

    /**
     * @return array<string, array{list<TokenKind>, string, array{int, ?string}|null}>
     *         the list; its target; the index Zend stops at and its message (null for a syntax error), or null
     */
    public static function members(): array
    {
        $public = TokenKind::KwPublic;

        return [
            'one visibility' => [[$public], ModifierRules::PROPERTY, null],
            'two visibilities' => [[$public, TokenKind::KwPrivate], ModifierRules::PROPERTY, [1, 'Multiple access type modifiers are not allowed']],
            'a visibility twice' => [[$public, TokenKind::KwStatic, $public], ModifierRules::METHOD, [2, 'Multiple access type modifiers are not allowed']],
            'two set visibilities' => [[TokenKind::KwPublicSet, TokenKind::KwPrivateSet], ModifierRules::PROPERTY, [1, 'Multiple access type modifiers are not allowed']],
            'a visibility and a set visibility' => [[TokenKind::KwPrivateSet, $public], ModifierRules::PARAMETER, null],
            'static twice' => [[TokenKind::KwStatic, TokenKind::KwStatic], ModifierRules::METHOD, [1, 'Multiple static modifiers are not allowed']],
            'final twice' => [[TokenKind::KwFinal, $public, TokenKind::KwFinal], ModifierRules::CONSTANT, [2, 'Multiple final modifiers are not allowed']],
            'readonly twice' => [[TokenKind::KwReadonly, TokenKind::KwReadonly], ModifierRules::PARAMETER, [1, 'Multiple readonly modifiers are not allowed']],
            'abstract twice' => [[TokenKind::KwAbstract, TokenKind::KwAbstract], ModifierRules::METHOD, [1, 'Multiple abstract modifiers are not allowed']],
            'final after abstract on a method' => [[TokenKind::KwAbstract, TokenKind::KwFinal], ModifierRules::METHOD, [1, 'Cannot use the final modifier on an abstract method']],
            'abstract after final on a property' => [[TokenKind::KwFinal, TokenKind::KwAbstract], ModifierRules::PROPERTY, [1, 'Cannot use the final modifier on an abstract property']],
            'readonly on a method' => [[$public, TokenKind::KwReadonly], ModifierRules::METHOD, [1, 'Cannot use the readonly modifier on a method']],
            'a set visibility on a method' => [[TokenKind::KwProtectedSet], ModifierRules::METHOD, [0, 'Cannot use the protected(set) modifier on a method']],
            'static on a class constant' => [[TokenKind::KwStatic], ModifierRules::CONSTANT, [0, 'Cannot use the static modifier on a class constant']],
            'abstract on a class constant, before final' => [[TokenKind::KwFinal, TokenKind::KwAbstract], ModifierRules::CONSTANT, [1, 'Cannot use the abstract modifier on a class constant']],
            'abstract on a parameter' => [[TokenKind::KwAbstract], ModifierRules::PARAMETER, [0, 'Cannot use the abstract modifier on a parameter']],
            'static on a parameter' => [[$public, TokenKind::KwStatic], ModifierRules::PARAMETER, [1, 'Cannot use the static modifier on a parameter']],
            'final on a parameter' => [[TokenKind::KwFinal, $public], ModifierRules::PARAMETER, null],
            'the refusal before the repetition' => [[TokenKind::KwStatic, TokenKind::KwStatic], ModifierRules::CONSTANT, [0, 'Cannot use the static modifier on a class constant']],
            'var alone before a property' => [[TokenKind::KwVar], ModifierRules::PROPERTY, null],
            'var before a method' => [[TokenKind::KwVar], ModifierRules::METHOD, [1, null]],
            'var before a class constant' => [[TokenKind::KwVar], ModifierRules::CONSTANT, [1, null]],
            'var before a parameter' => [[TokenKind::KwVar], ModifierRules::PARAMETER, [0, null]],
            'var, then a modifier' => [[TokenKind::KwVar, TokenKind::KwStatic], ModifierRules::PROPERTY, [1, null]],
            'var twice' => [[TokenKind::KwVar, TokenKind::KwVar], ModifierRules::PROPERTY, [1, null]],
            'a modifier, then var' => [[$public, TokenKind::KwVar], ModifierRules::PROPERTY, [1, null]],
            'a modifier around var' => [[$public, TokenKind::KwVar, $public], ModifierRules::PROPERTY, [1, null]],
            'a parameter modifier around var' => [[TokenKind::KwStatic, TokenKind::KwVar, TokenKind::KwStatic], ModifierRules::PARAMETER, [0, 'Cannot use the static modifier on a parameter']],
            'an error before var' => [[$public, $public, TokenKind::KwVar], ModifierRules::METHOD, [1, 'Multiple access type modifiers are not allowed']],
            'a parameter error before var' => [[TokenKind::KwStatic, TokenKind::KwVar], ModifierRules::PARAMETER, [0, 'Cannot use the static modifier on a parameter']],
            'a property error before var, then a method' => [[TokenKind::KwReadonly, TokenKind::KwVar], ModifierRules::METHOD, [1, null]],
        ];
    }

    /**
     * @param list<TokenKind>         $kinds
     * @param array{int, ?string}|null $expected
     */
    #[DataProvider('members')]
    #[Test]
    public function aMemberListFailsWhereZendFailsIt(array $kinds, string $target, ?array $expected): void
    {
        self::assertSame($expected, ModifierRules::member(kinds: $kinds, target: $target));
    }

    #[Test]
    public function theSetsAreTheListsZendTakesUnderTheirKeys(): void
    {
        $sets  = ModifierRules::sets();
        $found = [];

        foreach (self::lists() as $kinds) {
            foreach (ModifierRules::TARGETS as $code => $target) {
                $mask = 0;

                foreach ($kinds as $kind) {
                    $mask |= ModifierRules::CODES[$kind->name] ?? 0;
                }

                $key     = $mask | $code | (\count($kinds) << ModifierRules::LENGTH_SHIFT);
                $takes   = ModifierRules::member(kinds: $kinds, target: $target) === null;
                $label   = $target . ': ' . \implode(' ', \array_map(static fn(TokenKind $kind): string => $kind->name, $kinds));

                self::assertSame($takes, isset($sets[$key]), $label);

                if ($takes) {
                    self::assertSame(ModifierRules::applied($kinds), $sets[$key], $label);
                    $found[$key] = true;
                }
            }
        }

        // Every set is a list Zend takes: no key is left over.
        self::assertSame([], \array_diff_key($sets, $found));
    }

    #[Test]
    public function theParserFindsTheListsByTheSameCodes(): void
    {
        $parser = new \ReflectionClass(PhpParser::class);

        $targets = \array_flip(ModifierRules::TARGETS);

        self::assertSame(ModifierRules::CODES, $parser->getConstant('MODIFIERS'));
        self::assertSame(['KwFunction' => $targets[ModifierRules::METHOD], 'KwConst' => $targets[ModifierRules::CONSTANT]], $parser->getConstant('MODIFIER_TARGETS'));
        self::assertSame($targets[ModifierRules::PARAMETER], $parser->getConstant('PARAMETER_TARGET'));
        self::assertSame(ModifierRules::LENGTH_SHIFT, $parser->getConstant('MODIFIER_LENGTH_SHIFT'));
        // The modifiers' bits, then the targets' codes, then the length: no two share a bit.
        self::assertSame(0, \array_sum(ModifierRules::CODES) & 6144);
        self::assertLessThan(1 << ModifierRules::LENGTH_SHIFT, \array_sum(ModifierRules::CODES) | 6144);
    }

    #[Test]
    public function aListZendRefusesIsKeptAsItIsRead(): void
    {
        $kept = ModifierRules::applied([TokenKind::KwPublic, TokenKind::KwPrivateSet, TokenKind::KwProtected, TokenKind::KwVar, TokenKind::KwStatic, TokenKind::KwStatic, TokenKind::KwFinal, TokenKind::KwAbstract]);

        self::assertSame(
            ['visibility' => Visibility::Protected, 'write' => Visibility::Private, 'static' => true, 'abstract' => true, 'final' => true, 'readonly' => false],
            $kept,
        );
        self::assertSame(
            ['visibility' => null, 'write' => null, 'static' => false, 'abstract' => false, 'final' => false, 'readonly' => false],
            ModifierRules::applied([TokenKind::KwVar]),
        );
    }

    /**
     * @return array<string, array{list<TokenKind>, array{int, string}|null, array{int, string}|null}>
     *         the list; Zend's verdict before a class; before an anonymous class
     */
    public static function classLists(): array
    {
        return [
            'final' => [[TokenKind::KwFinal], null, [0, 'Cannot use the final modifier on an anonymous class']],
            'abstract' => [[TokenKind::KwAbstract], null, [0, 'Cannot use the abstract modifier on an anonymous class']],
            'readonly' => [[TokenKind::KwReadonly], null, null],
            'readonly final' => [[TokenKind::KwReadonly, TokenKind::KwFinal], null, [1, 'Cannot use the final modifier on an anonymous class']],
            'final final' => [[TokenKind::KwFinal, TokenKind::KwFinal], [1, 'Multiple final modifiers are not allowed'], [0, 'Cannot use the final modifier on an anonymous class']],
            'abstract abstract' => [[TokenKind::KwAbstract, TokenKind::KwAbstract], [1, 'Multiple abstract modifiers are not allowed'], [0, 'Cannot use the abstract modifier on an anonymous class']],
            'readonly readonly' => [[TokenKind::KwReadonly, TokenKind::KwReadonly], [1, 'Multiple readonly modifiers are not allowed'], [1, 'Multiple readonly modifiers are not allowed']],
            'abstract final' => [[TokenKind::KwAbstract, TokenKind::KwFinal], [1, 'Cannot use the final modifier on an abstract class'], [0, 'Cannot use the abstract modifier on an anonymous class']],
            'final readonly abstract' => [[TokenKind::KwFinal, TokenKind::KwReadonly, TokenKind::KwAbstract], [2, 'Cannot use the final modifier on an abstract class'], [0, 'Cannot use the final modifier on an anonymous class']],
            'final abstract final' => [[TokenKind::KwFinal, TokenKind::KwAbstract, TokenKind::KwFinal], [1, 'Cannot use the final modifier on an abstract class'], [0, 'Cannot use the final modifier on an anonymous class']],
            'readonly final readonly' => [[TokenKind::KwReadonly, TokenKind::KwFinal, TokenKind::KwReadonly], [2, 'Multiple readonly modifiers are not allowed'], [1, 'Cannot use the final modifier on an anonymous class']],
        ];
    }

    /**
     * @param list<TokenKind>         $kinds
     * @param array{int, string}|null $class
     * @param array{int, string}|null $anonymous
     */
    #[DataProvider('classLists')]
    #[Test]
    public function aClassListFailsWhereZendFailsIt(array $kinds, ?array $class, ?array $anonymous): void
    {
        self::assertSame($class, ModifierRules::classes($kinds));
        self::assertSame($anonymous, ModifierRules::anonymous($kinds));
    }

    /**
     * Every list of distinct modifiers in the order of MODIFIERS, then
     * every list of up to three modifiers with a repetition.
     *
     * @return list<list<TokenKind>>
     */
    private static function lists(): array
    {
        $lists = [];

        for ($subset = 1; $subset < 1 << \count(self::MODIFIERS); ++$subset) {
            $lists[] = \array_values(\array_filter(self::MODIFIERS, static fn(int $index): bool => ($subset >> $index & 1) === 1, \ARRAY_FILTER_USE_KEY));
        }

        foreach (self::MODIFIERS as $first) {
            foreach (self::MODIFIERS as $second) {
                $lists[] = [$first, $first];
                $lists[] = [$first, $second, $first];
                $lists[] = [$second, $first, $first];
            }
        }

        return $lists;
    }
}
