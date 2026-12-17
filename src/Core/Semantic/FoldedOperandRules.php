<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Core\Parser\Pratt\FoldedScalar;

/**
 * The operands of runtime code that Zend folds into a scalar as it
 * compiles them, where it wants a name (FoldedScalar): a method name that
 * is no string (zend_compile_method_call(), zend_compile_static_call()),
 * and a class in parentheses that Zend folds from a constant or an
 * operation: `::class` of it (zend_compile_class_name()), or any other
 * member when it is no string (zend_compile_class_ref()). A literal class
 * in parentheses is the parser's (ExpressionParser), and constant
 * expressions are ConstantExpressionRules', whose errors differ.
 *
 * Preconditions: the node is in code Zend compiles, outside a constant
 * expression.
 * Thread-safety: stateless.
 * Side effects: reports to the bag.
 * Example: FoldedOperandRules::check($node, $bag) reports `(1 + 1)::class`.
 * References: zend_compile.c (php-src 8.4–8.6).
 *
 * @internal
 */
final class FoldedOperandRules
{
    private function __construct() {}

    public static function check(Node $node, DiagnosticBag $bag): void
    {
        // Zend compiles a static call's class before its name (zend_compile_static_call()).
        $error = match (true) {
            $node instanceof Expr\StaticCallNode => self::classError(class: $node->class_(), member: '') ?? self::methodError($node->nameExpression()),
            $node instanceof Expr\MethodCallNode => self::methodError($node->nameExpression()),
            $node instanceof Expr\ClassConstAccessNode => self::classError(class: $node->class_(), member: $node->member()),
            default => null,
        };

        if ($error !== null) {
            $bag->error(code: DiagnosticCode::INVALID_CLASS_NAME, pass: PassKind::TypeCheck, message: $error[1], span: $error[0]->span());
        }
    }

    /** @return array{Node, string}|null */
    private static function methodError(?Node $name): ?array
    {
        return $name !== null && !\in_array(needle: FoldedScalar::name($name), haystack: [null, 'string'], strict: true) ? [$name, 'Method name must be a string'] : null;
    }

    /** @return array{Node, string}|null */
    private static function classError(Node $class, string $member): ?array
    {
        $value = $class->attribute('parenthesized') === true && !FoldedScalar::isLiteral($class) ? FoldedScalar::name($class) : null;

        $message = match (true) {
            $value === null => null,
            strtolower($member) === 'class' => "Cannot use \"::class\" on {$value}",
            // The parser reports a literal one: `(true)::C`.
            $value === 'string', $class instanceof Expr\LiteralNode => null,
            default => 'Illegal class name',
        };

        return $message === null ? null : [$class, $message];
    }
}
