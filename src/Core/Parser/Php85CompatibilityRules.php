<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Parser;

use KaririCode\Parser\Core\AST\Decl\ClassNode;
use KaririCode\Parser\Core\AST\Decl\PropertyNode;
use KaririCode\Parser\Core\AST\Expr\PartialApplicationNode;
use KaririCode\Parser\Core\AST\Expr\VariadicPlaceholderNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * Rejects recognized PHP 8.6-only syntax for earlier target versions.
 *
 * Preconditions: parsed AST; independent of host version and cache.
 * Thread-safety: stateless.
 * Side effects: reports diagnostics and checks the parse budget.
 * Example: Php85CompatibilityRules::check(node: $ast, bag: $bag, budget: null).
 * References: PHP 8.6 migration guide.
 *
 * @internal
 */
final class Php85CompatibilityRules
{
    /**
     * $defaults: whether to report the default value of a readonly
     * property. PhpTypeChecker reports it instead with Zend's own error
     * ("Readonly property C::$p cannot have default value"), where Zend
     * raises it, after the errors of the property's type and value.
     */
    public static function check(Node $node, DiagnosticBag $bag, ?ResourceBudget $budget, bool $defaults): void
    {
        $budget?->checkpoint($node->span());

        if ($node instanceof PartialApplicationNode) {
            self::report(node: $node, bag: $bag, feature: 'Partial function application');
        }

        if ($node instanceof VariadicPlaceholderNode && $node->attribute('trailingComma') === true) {
            self::report(node: $node, bag: $bag, feature: 'First-class callable trailing comma');
        }

        if ($defaults) {
            self::checkDefault($node, $bag);
        }

        foreach ($node->children() as $child) {
            self::check(node: $child, bag: $bag, budget: $budget, defaults: $defaults);
        }
    }

    /**
     * The writes only PHP 8.6 accepts, which the syntax pass notes on the
     * root of the tree (WriteContext): a property of an object a constant
     * holds, and a write through the result of an assignment.
     */
    public static function checkWrites(Node $root, DiagnosticBag $bag): void
    {
        /** @var list<array{string, Span}> $writes Node's attribute bag holds mixed; PhpParser writes 'php86Writes' as this list (E-077). */
        $writes = $root->attribute('php86Writes') ?? [];

        foreach ($writes as [$feature, $span]) {
            $bag->error(code: DiagnosticCode::UNSUPPORTED_LANGUAGE_FEATURE, pass: PassKind::Parse, message: $feature . ' requires PHP 8.6', span: $span);
        }
    }

    /** The default value of a readonly property, or of a property of a readonly class. */
    private static function checkDefault(Node $node, DiagnosticBag $bag): void
    {
        if ($node instanceof PropertyNode && $node->isReadonly() && $node->default_() !== null) {
            self::report(node: $node, bag: $bag, feature: 'Readonly property default');
        }

        if ($node instanceof ClassNode && $node->isReadonly()) {
            self::checkReadonlyClass($node, $bag);
        }
    }

    private static function checkReadonlyClass(ClassNode $node, DiagnosticBag $bag): void
    {
        foreach ($node->members() as $member) {
            if (self::isReadonlyClassDefault($member)) {
                self::report(node: $member, bag: $bag, feature: 'Readonly class property default');
            }
        }
    }

    /**
     * Whether members of a readonly class hold one checkReadonlyClass()
     * reports: the parser asks before it schedules this pass.
     *
     * @param list<Node> $members
     */
    public static function hasReadonlyClassDefault(array $members): bool
    {
        foreach ($members as $member) {
            if (self::isReadonlyClassDefault($member)) {
                return true;
            }
        }

        return false;
    }

    private static function isReadonlyClassDefault(Node $member): bool
    {
        return $member instanceof PropertyNode && !$member->isReadonly() && $member->default_() !== null;
    }

    private static function report(Node $node, DiagnosticBag $bag, string $feature): void
    {
        $bag->error(code: DiagnosticCode::UNSUPPORTED_LANGUAGE_FEATURE, pass: PassKind::Parse, message: $feature . ' requires PHP 8.6', span: $node->span());
    }
}
