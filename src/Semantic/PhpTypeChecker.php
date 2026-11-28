<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Decl\InterfaceNode;
use KaririCode\Parser\AST\Decl\ParamNode;
use KaririCode\Parser\AST\Decl\PropertyHookNode;
use KaririCode\Parser\AST\Decl\PropertyNode;
use KaririCode\Parser\AST\Decl\TypeNode;
use KaririCode\Parser\AST\Expr\LiteralNode;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Contract\TypeChecker;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PropertyHookKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\ValueObject\Span;

// ── PHP Type Checker — property hook rules ───────────────────────────
//
// SPEC-002 §4. Every rule mirrors a compile-time check of PHP 8.4 and was
// verified against the php 8.4.12 binary (messages quoted per rule):
//   9311 "Hooked properties cannot be readonly"
//   9310 "Get hook of backed property … with set hook may not return by
//        reference" — virtual properties may combine &get and set
//   9314 "Non-abstract property hook must have a body" — decided by the
//        PROPERTY's abstract modifier or an interface, not by the class
//   9312 "Type of parameter … must be compatible with property type" —
//        reported only when provable without class hierarchy data
//   9313 __PROPERTY__ outside a hook evaluates to "" — a Warning, since
//        PHP accepts it

final class PhpTypeChecker implements TypeChecker
{
    /** Built-in types whose subtype relation needs no symbol table. */
    private const array BUILTIN = [
        'int', 'float', 'string', 'bool', 'array', 'iterable', 'object', 'mixed',
        'null', 'true', 'false', 'callable', 'void', 'never',
    ];

    public function check(Node $ast, SymbolTable $symbols, DiagnosticBag $bag): void
    {
        $this->visit($ast, $bag, false, false);
    }

    private function visit(Node $node, DiagnosticBag $bag, bool $inInterface, bool $inHook): void
    {
        if ($node instanceof PropertyNode && $node->hooks() !== []) {
            $this->checkHooks(
                $node->name(), $node->isReadonly(), $node->isAbstract() || $inInterface,
                PropertyNode::hooksAreVirtual($node->hooks(), $node->name()),
                $node->type(), $node->hooks(), $node->span(), $bag,
            );
        } elseif ($node instanceof ParamNode && $node->hooks() !== []) {
            $this->checkHooks(
                $node->name(), $node->isReadonly(), false,
                PropertyNode::hooksAreVirtual($node->hooks(), $node->name()),
                $node->type(), $node->hooks(), $node->span(), $bag,
            );
        } elseif (!$inHook && $node instanceof LiteralNode && $node->literalKind() === TokenKind::MagicProperty) {
            $bag->warning(
                DiagnosticCode::MAGIC_PROPERTY_OUTSIDE,
                PassKind::TypeCheck,
                '__PROPERTY__ outside a property hook evaluates to an empty string' . self::at($node->span()),
                $node->span(),
            );
        }

        $childInInterface = $node instanceof InterfaceNode || ($inInterface && !$node instanceof PropertyHookNode);
        $childInHook      = $inHook || $node instanceof PropertyHookNode;

        foreach ($node->children() as $child) {
            $this->visit($child, $bag, $childInInterface, $childInHook);
        }
    }

    /** @param list<PropertyHookNode> $hooks */
    private function checkHooks(
        string        $name,
        bool          $isReadonly,
        bool          $abstractAllowed,
        bool          $isVirtual,
        ?Node         $propertyType,
        array         $hooks,
        Span          $span,
        DiagnosticBag $bag,
    ): void {
        if ($isReadonly) {
            $bag->error(DiagnosticCode::READONLY_WITH_HOOK, PassKind::TypeCheck, "Hooked property '\${$name}' cannot be readonly" . self::at($span), $span);
        }

        $hasGetByRef = false;
        $hasSet      = false;

        foreach ($hooks as $hook) {
            $hasGetByRef = $hasGetByRef || $hook->hookKind() === PropertyHookKind::GetByRef;
            $hasSet      = $hasSet || $hook->hookKind() === PropertyHookKind::Set;

            if ($hook->isAbstract() && !$abstractAllowed) {
                $bag->error(
                    DiagnosticCode::ABSTRACT_HOOK_IN_CONCRETE,
                    PassKind::TypeCheck,
                    "Non-abstract property hook of '\${$name}' must have a body" . self::at($hook->span()),
                    $hook->span(),
                );
            }

            $param = $hook->param();

            if ($hook->hookKind() === PropertyHookKind::Set && $param !== null && !self::acceptsAll($param->type(), $propertyType)) {
                $bag->error(
                    DiagnosticCode::SET_PARAM_NOT_CONTRAVARIANT,
                    PassKind::TypeCheck,
                    "Type of parameter \${$param->name()} of set hook for '\${$name}' must be compatible with the property type" . self::at($param->span()),
                    $param->span(),
                );
            }
        }

        if ($hasGetByRef && $hasSet && !$isVirtual) {
            $bag->error(
                DiagnosticCode::GET_BY_REF_WITH_SET,
                PassKind::TypeCheck,
                "Get hook of backed property '\${$name}' with set hook may not return by reference" . self::at($span),
                $span,
            );
        }
    }

    /**
     * Conservative contravariance: false only when BOTH types are built-in
     * and some member of the property type is provably not accepted.
     */
    private static function acceptsAll(?Node $paramType, ?Node $propertyType): bool
    {
        if (!$paramType instanceof TypeNode || !$propertyType instanceof TypeNode) {
            return true;
        }

        $accepted = self::members($paramType);
        $required = self::members($propertyType);

        if ($accepted === null || $required === null || \in_array('mixed', $accepted, true)) {
            return true;
        }

        foreach ($required as $type) {
            $ok = \in_array($type, $accepted, true)
                || ($type === 'array' && \in_array('iterable', $accepted, true))
                || (($type === 'true' || $type === 'false') && \in_array('bool', $accepted, true));

            if (!$ok) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string>|null built-in member names, null if any is a class */
    private static function members(TypeNode $type): ?array
    {
        $parts = $type->parts() === [] ? [$type] : $type->parts();
        $names = $type->isNullable() ? ['null'] : [];

        foreach ($parts as $part) {
            if (!$part instanceof TypeNode || $part->parts() !== []) {
                return null;
            }

            $name = strtolower(ltrim($part->name(), '\\'));

            if (!\in_array($name, self::BUILTIN, true)) {
                return null;
            }

            $names[] = $name;
        }

        return $names;
    }

    private static function at(Span $span): string
    {
        return " at {$span->start->line}:{$span->start->column}";
    }
}
