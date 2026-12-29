<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

// ── AST Node Kind ────────────────────────────────────────────────────
//
// Discriminator for AST nodes. Each Node subclass carries exactly
// one NodeKind value.

/**
 * The discriminator of the syntax tree: each node class reports exactly one kind, or one of a closed pair such as MethodCall and NullsafeMethodCall.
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
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Enum\NodeKind;
 *
 * $call = (new PhpParser())->parse('<?php total();')->ast?->children()[0]->children()[0];
 *
 * assert($call?->kind() === NodeKind::FunctionCall);
 * ```
 *
 * References: ADR-001; SPEC-003. ARFA 1.3 E-003: a pure enum, since tools compare cases, not values.
 *
 * @api
 */
enum NodeKind
{
    // ── Expressions ──────────────────────────────────────────────────────
    case Binary;
    case Unary;
    case Literal;
    case Variable;
    case Assign;
    case FunctionCall;
    case MethodCall;
    case StaticCall;
    case PropertyAccess;
    case StaticPropertyAccess;
    case NullsafePropertyAccess;
    case NullsafeMethodCall;
    case ArrayAccess;
    case ArrayLiteral;
    case ArrayItem;
    case Ternary;
    case Coalesce;
    case Instanceof;
    case Clone_;
    case New_;
    case Yield_;
    case YieldFrom;
    case Throw_;
    case Match_;
    case MatchArm;
    case ArrowFunction;
    case Closure;
    case ClosureUse;
    case Spread;
    case Cast;
    case Print_;
    case Exit_;
    case Empty_;
    case Isset_;
    case Eval_;
    case Include_;
    case List_;
    case Parenthesized;
    case ClassConstAccess;
    case NamedArgument;
    case VariadicPlaceholder;
    case ArgumentPlaceholder;
    case PartialApplication;
    case Interpolation;

    // ── Statements ───────────────────────────────────────────────────────
    case Block;
    case Expression;
    case If_;
    case ElseIf_;
    case Else_;
    case While_;
    case DoWhile;
    case For_;
    case Foreach_;
    case Switch_;
    case SwitchCase;
    case Break_;
    case Continue_;
    case Return_;
    case Echo_;
    case Unset_;
    case Global_;
    case Static_;
    case StaticVariable;
    case Try_;
    case Catch_;
    case Finally_;
    case Goto_;
    case Label_;
    case Declare_;
    case Nop;
    case InlineHtml;
    case HaltCompiler;

    // ── Declarations ─────────────────────────────────────────────────────
    case Namespace_;
    case Use_;
    case UseGroup;
    case Const_;
    case Class_;
    case Interface_;
    case Trait_;
    case Enum_;
    case EnumCase;
    case Function_;
    case Method;
    case Property;
    case PropertyHook;
    case ClassConstant;
    case Param;
    case TraitUse;
    case TraitPrecedence;
    case TraitAlias;
    case Attribute;
    case AttributeGroup;
    case TypeNode;
    case UnionType;
    case IntersectionType;
    case NullableType;

    // ── Special ──────────────────────────────────────────────────────────
    case Error;
    case Name;
}
