<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Parser\Pratt;

use KaririCode\Parser\Enum\TokenKind;

/**
 * Classifies token kinds and lexemes for the grammar rules: what may name a
 * class, a function or a type, and what spells a Zend LABEL. The parser
 * asks by kind so that a columnar cursor need not build a Token to answer.
 *
 * Preconditions: none.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     if (TokenClass::isType($cursor->kind())) { … }
 *
 * References: ExpressionParser::isClassNameToken(), isTypeToken(),
 * isIdentifierLike() — the public Token forms of these checks.
 *
 * @internal
 */
final class TokenClass
{
    private const string NAME_BYTES = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_\x80\x81\x82\x83\x84\x85\x86\x87\x88\x89\x8a\x8b\x8c\x8d\x8e\x8f\x90\x91\x92\x93\x94\x95\x96\x97\x98\x99\x9a\x9b\x9c\x9d\x9e\x9f\xa0\xa1\xa2\xa3\xa4\xa5\xa6\xa7\xa8\xa9\xaa\xab\xac\xad\xae\xaf\xb0\xb1\xb2\xb3\xb4\xb5\xb6\xb7\xb8\xb9\xba\xbb\xbc\xbd\xbe\xbf\xc0\xc1\xc2\xc3\xc4\xc5\xc6\xc7\xc8\xc9\xca\xcb\xcc\xcd\xce\xcf\xd0\xd1\xd2\xd3\xd4\xd5\xd6\xd7\xd8\xd9\xda\xdb\xdc\xdd\xde\xdf\xe0\xe1\xe2\xe3\xe4\xe5\xe6\xe7\xe8\xe9\xea\xeb\xec\xed\xee\xef\xf0\xf1\xf2\xf3\xf4\xf5\xf6\xf7\xf8\xf9\xfa\xfb\xfc\xfd\xfe\xff";

    /** Kinds a function name may take, by name. */
    private const array FUNCTION_NAMES = [
        'Identifier' => true, 'KwEnum' => true, 'KwReadonly' => true, 'KwBool' => true, 'KwInt' => true,
        'KwFloat' => true, 'KwString' => true, 'KwVoid' => true, 'KwNever' => true, 'KwMixed' => true,
        'KwIterable' => true, 'KwObject' => true,
        // Plain names in Zend's lexer, reserved for classes only.
        'KwNull' => true, 'KwTrue' => true, 'KwFalse' => true, 'KwSelf' => true, 'KwParent' => true,
    ];

    /** Kinds a global constant may take, by name: Zend's T_STRING, none of its reserved words. */
    private const array CONSTANT_NAMES = [
        'Identifier' => true, 'KwEnum' => true, 'KwBool' => true, 'KwInt' => true, 'KwFloat' => true,
        'KwString' => true, 'KwVoid' => true, 'KwNever' => true, 'KwMixed' => true, 'KwIterable' => true,
        'KwObject' => true, 'KwNull' => true, 'KwTrue' => true, 'KwFalse' => true, 'KwSelf' => true,
        'KwParent' => true,
    ];

    /** Kinds that begin a type: isClassName() and the type keywords, by name. */
    private const array TYPES = [
        'Identifier' => true, 'QualifiedName' => true, 'FullyQualifiedName' => true, 'RelativeName' => true,
        'KwEnum' => true, 'KwArray' => true, 'KwCallable' => true, 'KwStatic' => true, 'KwSelf' => true,
        'KwParent' => true, 'KwBool' => true, 'KwInt' => true, 'KwFloat' => true, 'KwString' => true,
        'KwVoid' => true, 'KwNever' => true, 'KwNull' => true, 'KwTrue' => true, 'KwFalse' => true,
        'KwMixed' => true, 'KwIterable' => true, 'KwObject' => true,
    ];

    /** Kinds that start an operand, by name: the leaves and prefixes of ExpressionParser. */
    private const array OPERAND_START = [
        'Variable' => true, 'Identifier' => true, 'QualifiedName' => true, 'FullyQualifiedName' => true, 'RelativeName' => true,
        'KwSelf' => true, 'KwParent' => true, 'KwBool' => true, 'KwInt' => true, 'KwFloat' => true, 'KwString' => true,
        'KwVoid' => true, 'KwNever' => true, 'KwMixed' => true, 'KwIterable' => true, 'KwObject' => true, 'KwEnum' => true,
        'KwReadonly' => true, 'KwTrue' => true, 'KwFalse' => true, 'KwNull' => true,
        'LiteralInteger' => true, 'LiteralFloat' => true, 'LiteralString' => true, 'LiteralEncapsedString' => true,
        'MagicClass' => true, 'MagicDir' => true, 'MagicFile' => true, 'MagicFunction' => true, 'MagicLine' => true,
        'MagicMethod' => true, 'MagicNamespace' => true, 'MagicTrait' => true, 'MagicProperty' => true,
        'LeftParen' => true, 'LeftBracket' => true, 'BoolNot' => true, 'Minus' => true, 'Plus' => true, 'Tilde' => true,
        'At' => true, 'Increment' => true, 'Decrement' => true, 'CastInt' => true, 'CastFloat' => true, 'CastString' => true,
        'CastBool' => true, 'CastArray' => true, 'CastObject' => true, 'CastUnset' => true,
        'KwNew' => true, 'KwIsset' => true, 'KwStatic' => true, 'KwArray' => true, 'KwList' => true, 'KwEmpty' => true,
        'KwEval' => true, 'KwExit' => true, 'KwPrint' => true, 'KwInclude' => true, 'KwIncludeOnce' => true,
        'KwRequire' => true, 'KwRequireOnce' => true, 'KwClone' => true, 'KwThrow' => true, 'KwYield' => true,
        'KwYieldFrom' => true, 'KwFunction' => true, 'KwFn' => true, 'KwMatch' => true,
    ];

    /** LABEL as Zend defines it: a name byte that is not a digit, then name bytes. */
    public static function isLabel(string $lexeme): bool
    {
        $first = $lexeme[0] ?? '';

        // Most non-labels are rejected by their first byte: `$`, quotes, digits, punctuation.
        if (!(($first >= 'a' && $first <= 'z') || ($first >= 'A' && $first <= 'Z') || $first === '_' || $first >= "\x80")) {
            return false;
        }

        return \strspn($lexeme, self::NAME_BYTES) === \strlen($lexeme);
    }

    /** A qualified name, or a label (semi-reserved words included). */
    public static function isName(TokenKind $kind, string $lexeme): bool
    {
        return $kind === TokenKind::QualifiedName || $kind === TokenKind::FullyQualifiedName || $kind === TokenKind::RelativeName
            || self::isLabel($lexeme);
    }

    /** PHP reserves the scalar type names for classes only, not functions. */
    public static function isFunctionName(TokenKind $kind): bool
    {
        return isset(self::FUNCTION_NAMES[$kind->name]);
    }

    /** Whether an operand may start with $kind; an attribute starts one only before a closure or a class. */
    public static function startsOperand(TokenKind $kind): bool
    {
        return isset(self::OPERAND_START[$kind->name]);
    }

    /** A plain name in Zend's lexer: the name of a global constant, not a reserved word. */
    public static function isConstantName(TokenKind $kind): bool
    {
        return isset(self::CONSTANT_NAMES[$kind->name]);
    }

    /** What `new` takes as a class name: a plain or qualified name, or `static` (Zend: class_name). */
    public static function isNewClassName(TokenKind $kind): bool
    {
        return isset(self::CONSTANT_NAMES[$kind->name]) || $kind === TokenKind::QualifiedName
            || $kind === TokenKind::FullyQualifiedName || $kind === TokenKind::RelativeName || $kind === TokenKind::KwStatic;
    }

    /** A name that starts with `namespace\`: relative to the current namespace (Zend: T_NAME_RELATIVE). */
    public static function isRelativeName(string $lexeme): bool
    {
        return \strncasecmp(string1: $lexeme, string2: 'namespace\\', length: 10) === 0;
    }

    /** Reserved words are not class names (`enum` is contextual). */
    public static function isClassName(TokenKind $kind): bool
    {
        return $kind === TokenKind::Identifier || $kind === TokenKind::QualifiedName || $kind === TokenKind::FullyQualifiedName
            || $kind === TokenKind::RelativeName || $kind === TokenKind::KwEnum;
    }

    /** Class names and the reserved type keywords. */
    public static function isType(TokenKind $kind): bool
    {
        return isset(self::TYPES[$kind->name]);
    }
}
