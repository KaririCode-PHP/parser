<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Parser;

use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Enum\Visibility;

/**
 * The modifier lists Zend refuses as it parses: a member's, a class's and
 * an anonymous class's, each modifier in turn, as zend_modifier_list_to_flags(),
 * zend_add_member_modifier(), zend_add_class_modifier() and
 * zend_add_anonymous_class_modifier() take them. Zend raises the first
 * error before any error of its compiler.
 *
 * A member's list has a key (sets()): the mask of its modifiers (CODES),
 * its target's code (TARGETS) and its length, shifted by LENGTH_SHIFT. A
 * list that repeats a modifier is longer than its mask's modifiers, so no
 * list Zend refuses has the key of a list it takes.
 *
 * Preconditions: $kinds are the modifier tokens of one list, in source
 * order; a member's target follows Zend's grammar: the list's next token
 * `function` makes it a method's, `const` a class constant's, anything
 * else a property's, and a parameter's list is a parameter's.
 * Thread-safety: stateless.
 * Side effects: none.
 * Example: ModifierRules::member([TokenKind::KwPublic, TokenKind::KwPrivate], ModifierRules::PROPERTY)
 * is `[1, 'Multiple access type modifiers are not allowed']`.
 * References: php-src 8.4.28, 8.5.13 and 8.6.0 Zend/zend_compile.c and
 * zend_language_parser.y. ARFA 1.3 P1: pure functions over immutable data.
 *
 * @phpstan-type Set array{visibility: ?Visibility, write: ?Visibility, static: bool, abstract: bool, final: bool, readonly: bool}
 *
 * @internal
 */
final class ModifierRules
{
    public const string PROPERTY = 'property';

    public const string METHOD = 'method';

    public const string CONSTANT = 'class constant';

    public const string PARAMETER = 'parameter';

    /** Each member modifier's bit in a list's mask, by token kind; PhpParser::MODIFIERS mirrors them. */
    public const array CODES = [
        'KwPublic' => 1, 'KwProtected' => 2, 'KwPrivate' => 4, 'KwPublicSet' => 8, 'KwProtectedSet' => 16,
        'KwPrivateSet' => 32, 'KwStatic' => 64, 'KwAbstract' => 128, 'KwFinal' => 256, 'KwReadonly' => 512,
        'KwVar' => 1024,
    ];

    /** Each target, by its code in a list's key; PhpParser mirrors the codes. */
    public const array TARGETS = [0 => self::PROPERTY, 2048 => self::METHOD, 4096 => self::CONSTANT, 6144 => self::PARAMETER];

    /** The shift of a list's length in its key: above the mask and the target's code. */
    public const int LENGTH_SHIFT = 13;

    /** The visibility of a mask's visibility bits, or of its set visibility bits shifted down. */
    private const array VISIBILITIES = [1 => Visibility::Public, 2 => Visibility::Protected, 4 => Visibility::Private];

    /** The bits of no visibility or of one, then of no set visibility or of one (CODES). */
    private const array ACCESS_BITS = [0, 1, 2, 4];

    private const array SET_ACCESS_BITS = [0, 8, 16, 32];

    /** The bits of the lists of static, abstract, final and readonly (CODES) without both abstract and final. */
    private const array FLAG_BITS = [0, 64, 128, 192, 256, 320, 512, 576, 640, 704, 768, 832];

    /** The member modifiers, as Zend's messages spell them (zend_modifier_token_to_string()). */
    private const array NAMES = [
        'KwPublic' => 'public', 'KwProtected' => 'protected', 'KwPrivate' => 'private', 'KwPublicSet' => 'public(set)',
        'KwProtectedSet' => 'protected(set)', 'KwPrivateSet' => 'private(set)', 'KwStatic' => 'static',
        'KwAbstract' => 'abstract', 'KwFinal' => 'final', 'KwReadonly' => 'readonly',
    ];

    /** The flag each modifier sets: the visibility and the set visibility each take one modifier. */
    private const array FLAGS = [
        'KwPublic' => 'access', 'KwProtected' => 'access', 'KwPrivate' => 'access', 'KwPublicSet' => 'set',
        'KwProtectedSet' => 'set', 'KwPrivateSet' => 'set', 'KwStatic' => 'static', 'KwAbstract' => 'abstract',
        'KwFinal' => 'final', 'KwReadonly' => 'readonly',
    ];

    /** The flags of the visibilities: one more is a second access type. */
    private const array ACCESS_FLAGS = ['access' => true, 'set' => true];

    /** The targets Zend names in refusing `final` with `abstract`: the others refuse `abstract` first. */
    private const array ABSTRACT_TARGETS = [self::METHOD => true, self::PROPERTY => true];

    /**
     * The modifiers each target refuses (zend_modifier_token_to_flag()).
     * A parameter takes `final` from PHP 8.5; Php84CompatibilityRules
     * reports it for PHP 8.4.
     */
    private const array REFUSED = [
        self::PROPERTY  => [],
        self::METHOD    => ['KwReadonly' => true, 'KwPublicSet' => true, 'KwProtectedSet' => true, 'KwPrivateSet' => true],
        self::CONSTANT  => [
            'KwReadonly' => true, 'KwAbstract' => true, 'KwStatic' => true, 'KwPublicSet' => true,
            'KwProtectedSet' => true, 'KwPrivateSet' => true,
        ],
        self::PARAMETER => ['KwAbstract' => true, 'KwStatic' => true],
    ];

    /**
     * The first modifier of a member's list Zend refuses, with its message;
     * null when Zend takes the list. A null message is a syntax error at
     * that index, which may be the list's length (the token after it):
     * `var` stands alone before a property (Zend's grammar, T_VAR), so a
     * modifier after it, `var` after one, and `var` before anything but a
     * property are syntax errors. Before `var`, Zend reduces the modifiers
     * it has read as a property's, a parameter's for a parameter.
     *
     * @param list<TokenKind> $kinds
     *
     * @return array{int, ?string}|null
     */
    public static function member(array $kinds, string $target): ?array
    {
        $var = array_search(needle: TokenKind::KwVar, haystack: $kinds, strict: true);

        if ($var === false) {
            return self::flags(kinds: $kinds, target: $target);
        }

        $before = $target === self::PARAMETER ? self::PARAMETER : self::PROPERTY;
        $error  = self::flags(kinds: \array_slice(array: $kinds, offset: 0, length: $var), target: $before);

        return $error ?? match (true) {
            $var > 0 || $target === self::PARAMETER              => [$var, null],
            \count($kinds) > 1 || $target !== self::PROPERTY => [1, null],
            default                                              => null,
        };
    }

    /**
     * The member lists Zend takes, by key, each as the parse keeps it: every
     * list of distinct modifiers with one visibility at most, one set
     * visibility at most and not both `abstract` and `final`, for each
     * target that refuses none of them, and `var` alone for a property.
     * member() reports any other list.
     *
     * @return array<int, Set>
     */
    public static function sets(): array
    {
        $refused = [];

        foreach (self::TARGETS as $code => $target) {
            $refused[$code] = self::refusedMask($target);
        }

        $sets = [self::CODES['KwVar'] | (1 << self::LENGTH_SHIFT) => self::set(0)];

        // Each of the 4 x 4 x 12 masks without `var` but the empty one, once.
        for ($index = 1; $index < 192; ++$index) {
            $mask   = self::ACCESS_BITS[$index & 3] | self::SET_ACCESS_BITS[($index >> 2) & 3] | self::FLAG_BITS[$index >> 4];
            $set    = self::set($mask);
            $length = \substr_count(haystack: \decbin($mask), needle: '1') << self::LENGTH_SHIFT;

            foreach ($refused as $code => $refusedMask) {
                if (($mask & $refusedMask) === 0) {
                    $sets[$mask | $code | $length] = $set;
                }
            }
        }

        return $sets;
    }

    /**
     * $kinds applied in turn, as the parse keeps a list Zend may refuse:
     * a visibility given again replaces the one before, `var` sets none.
     *
     * @param list<TokenKind> $kinds
     *
     * @return Set
     */
    public static function applied(array $kinds): array
    {
        $m = self::set(0);

        foreach ($kinds as $kind) {
            match ($kind->name) {
                'KwPublic'       => $m['visibility'] = Visibility::Public,
                'KwProtected'    => $m['visibility'] = Visibility::Protected,
                'KwPrivate'      => $m['visibility'] = Visibility::Private,
                'KwPublicSet'    => $m['write'] = Visibility::Public,
                'KwProtectedSet' => $m['write'] = Visibility::Protected,
                'KwPrivateSet'   => $m['write'] = Visibility::Private,
                'KwStatic'       => $m['static'] = true,
                'KwAbstract'     => $m['abstract'] = true,
                'KwFinal'        => $m['final'] = true,
                'KwReadonly'     => $m['readonly'] = true,
                default          => null,
            };
        }

        return $m;
    }

    /**
     * zend_add_class_modifier(): a class takes `abstract`, `final` and
     * `readonly` once each, and not `final` with `abstract`. Zend checks
     * each modifier after the first against those before it.
     *
     * @param list<TokenKind> $kinds abstract, final or readonly each
     *
     * @return array{int, string}|null
     */
    public static function classes(array $kinds): ?array
    {
        $seen = [];

        foreach ($kinds as $index => $kind) {
            $name = self::NAMES[$kind->name] ?? $kind->name;

            if ($seen[$name] ?? false) {
                return [$index, "Multiple {$name} modifiers are not allowed"];
            }

            $seen[$name] = true;

            if (isset($seen['abstract'], $seen['final'])) {
                return [$index, 'Cannot use the final modifier on an abstract class'];
            }
        }

        return null;
    }

    /**
     * zend_add_anonymous_class_modifier(): an anonymous class takes
     * `readonly`, once.
     *
     * @param list<TokenKind> $kinds abstract, final or readonly each
     *
     * @return array{int, string}|null
     */
    public static function anonymous(array $kinds): ?array
    {
        $readonly = false;

        foreach ($kinds as $index => $kind) {
            if ($kind !== TokenKind::KwReadonly) {
                return [$index, 'Cannot use the ' . (self::NAMES[$kind->name] ?? $kind->name) . ' modifier on an anonymous class'];
            }

            if ($readonly) {
                return [$index, 'Multiple readonly modifiers are not allowed'];
            }

            $readonly = true;
        }

        return null;
    }

    /**
     * The modifiers of $mask, a mask Zend takes, as the parse keeps them.
     *
     * @return Set
     */
    private static function set(int $mask): array
    {
        return [
            'visibility' => self::VISIBILITIES[$mask & 7] ?? null,
            'write'      => self::VISIBILITIES[($mask >> 3) & 7] ?? null,
            'static'     => ($mask & self::CODES['KwStatic']) !== 0,
            'abstract'   => ($mask & self::CODES['KwAbstract']) !== 0,
            'final'      => ($mask & self::CODES['KwFinal']) !== 0,
            'readonly'   => ($mask & self::CODES['KwReadonly']) !== 0,
        ];
    }

    /** The mask of the modifiers $target refuses (REFUSED). */
    private static function refusedMask(string $target): int
    {
        $mask = 0;

        foreach (\array_keys(self::REFUSED[$target] ?? []) as $name) {
            $mask |= self::CODES[$name];
        }

        return $mask;
    }

    /** The message of zend_modifier_token_to_flag() for $kind on a method, a trait alias's; null where a method takes it. */
    public static function onMethod(TokenKind $kind): ?string
    {
        return self::flags(kinds: [$kind], target: self::METHOD)[1] ?? null;
    }

    /**
     * zend_modifier_list_to_flags() for $target: each modifier in turn, the
     * target refusing it, then the flags before it refusing it
     * (zend_add_member_modifier(), and from PHP 8.5 the repeated flag after
     * it). Zend's versions differ in the order of these checks, never in
     * the message of a list: two of them never fail on one modifier.
     *
     * @param list<TokenKind> $kinds without `var`
     *
     * @return array{int, string}|null
     */
    private static function flags(array $kinds, string $target): ?array
    {
        $seen = [];

        foreach ($kinds as $index => $kind) {
            $name    = $kind->name;
            $spelled = self::NAMES[$name] ?? $name;

            if (isset(self::REFUSED[$target][$name])) {
                return [$index, "Cannot use the {$spelled} modifier on a {$target}"];
            }

            $flag = self::FLAGS[$name] ?? $name;

            if ($seen[$flag] ?? false) {
                return [$index, isset(self::ACCESS_FLAGS[$flag]) ? 'Multiple access type modifiers are not allowed' : "Multiple {$spelled} modifiers are not allowed"];
            }

            $seen[$flag] = true;

            if (isset($seen['abstract'], $seen['final'], self::ABSTRACT_TARGETS[$target])) {
                return [$index, "Cannot use the final modifier on an abstract {$target}"];
            }
        }

        return null;
    }
}
