<?php

declare(strict_types=1);

namespace KaririCode\Parser\Lexer;

use KaririCode\Parser\Enum\TokenKind;

/**
 * Maps PHP's keywords, case-insensitively, to their token kinds in O(1);
 * identifiers stay case-sensitive.
 *
 * Preconditions: none.
 *
 * Thread-safety: constants only.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     KeywordMap::lookup('FUNCTION'); // TokenKind::KwFunction
 *     KeywordMap::lookup('order');    // null, an identifier
 *
 * References: ADR-005. ARFA 1.3 P1: immutable data.
 */
final class KeywordMap
{
    /** @var array<string, TokenKind> */
    private static array $map = [];

    private static bool $built = false;

    public static function lookup(string $identifier): ?TokenKind
    {
        if (!self::$built) {
            self::build();
        }

        return self::$map[strtolower($identifier)] ?? null;
    }

    private static function build(): void
    {
        self::$built = true;

        self::$map = [
            'abstract'     => TokenKind::KwAbstract,
            'and'          => TokenKind::KwAnd,
            'array'        => TokenKind::KwArray,
            'as'           => TokenKind::KwAs,
            'break'        => TokenKind::KwBreak,
            'callable'     => TokenKind::KwCallable,
            'case'         => TokenKind::KwCase,
            'catch'        => TokenKind::KwCatch,
            'class'        => TokenKind::KwClass,
            'clone'        => TokenKind::KwClone,
            'const'        => TokenKind::KwConst,
            'continue'     => TokenKind::KwContinue,
            'declare'      => TokenKind::KwDeclare,
            'default'      => TokenKind::KwDefault,
            'do'           => TokenKind::KwDo,
            'echo'         => TokenKind::KwEcho,
            'else'         => TokenKind::KwElse,
            'elseif'       => TokenKind::KwElseif,
            'empty'        => TokenKind::KwEmpty,
            'enddeclare'   => TokenKind::KwEndDeclare,
            'endfor'       => TokenKind::KwEndFor,
            'endforeach'   => TokenKind::KwEndForeach,
            'endif'        => TokenKind::KwEndIf,
            'endswitch'    => TokenKind::KwEndSwitch,
            'endwhile'     => TokenKind::KwEndWhile,
            'enum'         => TokenKind::KwEnum,
            'eval'         => TokenKind::KwEval,
            'die'          => TokenKind::KwExit,
            'exit'         => TokenKind::KwExit,
            'extends'      => TokenKind::KwExtends,
            'final'        => TokenKind::KwFinal,
            'finally'      => TokenKind::KwFinally,
            'fn'           => TokenKind::KwFn,
            'for'          => TokenKind::KwFor,
            'foreach'      => TokenKind::KwForeach,
            'function'     => TokenKind::KwFunction,
            'global'       => TokenKind::KwGlobal,
            'goto'         => TokenKind::KwGoto,
            'if'           => TokenKind::KwIf,
            'implements'   => TokenKind::KwImplements,
            'include'      => TokenKind::KwInclude,
            'include_once' => TokenKind::KwIncludeOnce,
            'instanceof'   => TokenKind::KwInstanceof,
            'insteadof'    => TokenKind::KwInsteadof,
            'interface'    => TokenKind::KwInterface,
            'isset'        => TokenKind::KwIsset,
            'list'         => TokenKind::KwList,
            'match'        => TokenKind::KwMatch,
            'namespace'    => TokenKind::KwNamespace,
            'new'          => TokenKind::KwNew,
            'or'           => TokenKind::KwOr,
            'print'        => TokenKind::KwPrint,
            'private'      => TokenKind::KwPrivate,
            'protected'    => TokenKind::KwProtected,
            'public'       => TokenKind::KwPublic,
            'readonly'     => TokenKind::KwReadonly,
            'require'      => TokenKind::KwRequire,
            'require_once' => TokenKind::KwRequireOnce,
            'return'       => TokenKind::KwReturn,
            'static'       => TokenKind::KwStatic,
            'switch'       => TokenKind::KwSwitch,
            'throw'        => TokenKind::KwThrow,
            'trait'        => TokenKind::KwTrait,
            'try'          => TokenKind::KwTry,
            'unset'        => TokenKind::KwUnset,
            'use'          => TokenKind::KwUse,
            'var'          => TokenKind::KwVar,
            'while'        => TokenKind::KwWhile,
            'xor'          => TokenKind::KwXor,
            'yield'        => TokenKind::KwYield,
            // Type keywords
            'bool'         => TokenKind::KwBool,
            'int'          => TokenKind::KwInt,
            'float'        => TokenKind::KwFloat,
            'string'       => TokenKind::KwString,
            'void'         => TokenKind::KwVoid,
            'never'        => TokenKind::KwNever,
            'null'         => TokenKind::KwNull,
            'true'         => TokenKind::KwTrue,
            'false'        => TokenKind::KwFalse,
            'mixed'        => TokenKind::KwMixed,
            'iterable'     => TokenKind::KwIterable,
            'object'       => TokenKind::KwObject,
            'self'         => TokenKind::KwSelf,
            'parent'       => TokenKind::KwParent,
            // Magic constants
            '__class__'    => TokenKind::MagicClass,
            '__dir__'      => TokenKind::MagicDir,
            '__file__'     => TokenKind::MagicFile,
            '__function__' => TokenKind::MagicFunction,
            '__line__'     => TokenKind::MagicLine,
            '__method__'   => TokenKind::MagicMethod,
            '__namespace__' => TokenKind::MagicNamespace,
            '__trait__'    => TokenKind::MagicTrait,
            '__property__' => TokenKind::MagicProperty,
        ];
    }
}
