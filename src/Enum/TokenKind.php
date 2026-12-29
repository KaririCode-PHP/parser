<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

// ── Token Kind ───────────────────────────────────────────────────────
//
// Taxonomy of PHP 5.0–8.4 lexemes. Pure enum: an int backing
// (SPEC-004 GAP-11) would change ~35 match/switch sites and no
// reader outside the package needs the value (E-003).
//
// Naming: PascalCase matching the php.net token name stripped of
// the T_ prefix; contextual keywords use Kw prefix.

/**
 * Every lexeme of PHP, up to 8.6, that the lexer emits, named after the php.net token without its T_ prefix; contextual keywords carry a Kw prefix.
 *
 * Preconditions: none.
 *
 * Thread-safety: an enum; immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Lexer\PhpLexer;
 * use KaririCode\Parser\Enum\TokenKind;
 *
 * $kinds = [];
 * foreach ((new PhpLexer())->tokens('<?php (int) $qty;') as $token) {
 *     $kinds[] = $token->kind;
 * }
 *
 * assert(in_array(TokenKind::CastInt, $kinds, true));
 * assert(in_array(TokenKind::Variable, $kinds, true));
 * ```
 *
 * References: ADR-005; SPEC-004 GAP-11 (int backing deferred). ARFA 1.3 E-003: a pure enum.
 *
 * @api
 */
enum TokenKind
{
    // ── Literals ─────────────────────────────────────────────────────────
    case LiteralInteger;
    case LiteralFloat;
    case LiteralString;
    case LiteralEncapsedString;
    case EncapsedStringPart;
    case HeredocStart;
    case HeredocEnd;
    case NowdocStart;
    case NowdocEnd;

    // ── Identifiers ──────────────────────────────────────────────────────
    case Identifier;
    case Variable;
    case QualifiedName;
    case FullyQualifiedName;
    case RelativeName;

    // ── Keywords ─────────────────────────────────────────────────────────
    case KwAbstract;
    case KwAnd;
    case KwArray;
    case KwAs;
    case KwBreak;
    case KwCallable;
    case KwCase;
    case KwCatch;
    case KwClass;
    case KwClone;
    case KwConst;
    case KwContinue;
    case KwDeclare;
    case KwDefault;
    case KwDo;
    case KwEcho;
    case KwElse;
    case KwElseif;
    case KwEmpty;
    case KwEndDeclare;
    case KwEndFor;
    case KwEndForeach;
    case KwEndIf;
    case KwEndSwitch;
    case KwEndWhile;
    case KwEnum;
    case KwEval;
    case KwExit;
    case KwExtends;
    case KwFinal;
    case KwFinally;
    case KwFn;
    case KwFor;
    case KwForeach;
    case KwFunction;
    case KwGlobal;
    case KwGoto;
    case KwIf;
    case KwImplements;
    case KwInclude;
    case KwIncludeOnce;
    case KwInstanceof;
    case KwInsteadof;
    case KwInterface;
    case KwIsset;
    case KwList;
    case KwMatch;
    case KwNamespace;
    case KwNew;
    case KwOr;
    case KwPrint;
    case KwPrivate;
    case KwProtected;
    case KwPublic;
    case KwReadonly;
    case KwRequire;
    case KwRequireOnce;
    case KwReturn;
    case KwStatic;
    case KwSwitch;
    case KwThrow;
    case KwTrait;
    case KwTry;
    case KwUnset;
    case KwUse;
    case KwVar;
    case KwWhile;
    case KwXor;
    case KwYield;
    case KwYieldFrom;

    // ── PHP 8.4 contextual keywords ──────────────────────────────────────
    case KwGet;
    case KwSet;
    case KwPrivateSet;
    case KwProtectedSet;
    case KwPublicSet;

    // ── Type keywords ────────────────────────────────────────────────────
    case KwBool;
    case KwInt;
    case KwFloat;
    case KwString;
    case KwVoid;
    case KwNever;
    case KwNull;
    case KwTrue;
    case KwFalse;
    case KwMixed;
    case KwIterable;
    case KwObject;
    case KwSelf;
    case KwParent;

    // ── Magic constants ──────────────────────────────────────────────────
    case MagicClass;
    case MagicDir;
    case MagicFile;
    case MagicFunction;
    case MagicLine;
    case MagicMethod;
    case MagicNamespace;
    case MagicTrait;
    case MagicProperty;

    // ── Operators ────────────────────────────────────────────────────────
    case Plus;
    case Minus;
    case Asterisk;
    case Slash;
    case Percent;
    case Power;
    case Concat;
    case Ampersand;
    case Pipe;
    case PipeForward;
    case Caret;
    case Tilde;
    case ShiftLeft;
    case ShiftRight;
    case BoolNot;
    case BoolAnd;
    case BoolOr;
    case Coalesce;
    case Spaceship;
    case Equal;
    case Identical;
    case NotEqual;
    case NotIdentical;
    case Less;
    case LessEqual;
    case Greater;
    case GreaterEqual;
    case Assign;
    case PlusAssign;
    case MinusAssign;
    case MulAssign;
    case DivAssign;
    case ModAssign;
    case PowAssign;
    case ConcatAssign;
    case AndAssign;
    case OrAssign;
    case XorAssign;
    case ShiftLeftAssign;
    case ShiftRightAssign;
    case CoalesceAssign;
    case Increment;
    case Decrement;
    case Arrow;
    case NullsafeArrow;
    case DoubleArrow;
    case Ellipsis;
    case At;
    case AttributeStart;
    case DoubleColon;

    // ── Cast operators ───────────────────────────────────────────────────
    case CastInt;
    case CastFloat;
    case CastString;
    case CastBool;
    case CastArray;
    case CastObject;
    case CastUnset;
    case CastVoid;

    // ── Delimiters ───────────────────────────────────────────────────────
    case LeftParen;
    case RightParen;
    case LeftBracket;
    case RightBracket;
    case LeftBrace;
    case RightBrace;
    case Semicolon;
    case Comma;
    case Colon;
    case Question;
    case Backslash;

    // ── PHP open/close tags ──────────────────────────────────────────────
    case OpenTag;
    case OpenTagShort;
    case OpenTagWithEcho;
    case CloseTag;
    case InlineHtml;

    // ── Special ──────────────────────────────────────────────────────────
    case Eof;
    case Error;
}
