<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Expr\ClassConstAccessNode;
use KaririCode\Parser\AST\Expr\LiteralNode;
use KaririCode\Parser\AST\Expr\NameNode;
use KaririCode\Parser\AST\Expr\StaticCallNode;
use KaririCode\Parser\AST\Expr\VariableNode;
use KaririCode\Parser\AST\Expr\VariadicPlaceholderNode;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\TokenKind;

/**
 * A call of a parent property hook, `parent::$x::get()`, as
 * zend_compile_parent_property_hook_call() recognizes and checks it: an
 * unparenthesized static property of `parent`, read by the string Zend
 * takes its fetch type from (`\parent` and `namespace\parent` too), whose
 * name and method Zend holds as written (a literal in braces among them),
 * the method `get` or `set` in any case. Zend compiles no class reference
 * for its receiver, so `parent` needs no parent there.
 *
 * A name the parser cannot spell as Zend does (a double-quoted string with
 * an escape, an expression Zend folds) leaves the call an ordinary static
 * call: no error Zend may not raise. A float name is spelled as PHP casts
 * it to a string, with this process's `precision`, as Zend does with its own.
 *
 * Preconditions: the call comes from PhpParser.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: ParentHookCall::of($call)?->error(classEntry: true, activeHook: null)
 * is "Must not use parent::$x::get() outside a property hook".
 * References: SPEC-001 (9830); zend_compile.c, zend_compile_static_call()
 * and zend_compile_parent_property_hook_call() (php-src 8.4–8.6).
 *
 * @internal
 */
final class ParentHookCall
{
    private const array HOOKS = ['get' => true, 'set' => true];

    private function __construct(
        private readonly string $property,
        private readonly string $method,
        private readonly bool $closure,
    ) {}

    public static function of(StaticCallNode $node): ?self
    {
        $receiver = $node->class_();
        if (!$receiver instanceof ClassConstAccessNode || $receiver->attribute('parenthesized') === true || !self::isParent($receiver->class_())) {
            return null;
        }
        $expression = $node->nameExpression();
        $method = $expression === null ? $node->method() : self::string($expression);
        $property = self::property($receiver);
        if ($method === null || $property === null) {
            return null;
        }
        if (!isset(self::HOOKS[\strtolower($method)])) {
            return null;
        }
        $arguments = $node->arguments();

        return new self(property: $property, method: $method, closure: \count($arguments) === 1 && $arguments[0] instanceof VariadicPlaceholderNode);
    }

    /**
     * Zend's error for the call, in its order, or null.
     *
     * @param array{string, string}|null $activeHook the property, with its `$`, and the hook Zend compiles
     */
    public function error(bool $classEntry, ?array $activeHook): ?string
    {
        $call = "Must not use parent::{$this->property}::{$this->method}()";

        return match (true) {
            !$classEntry => 'Cannot use "parent" when no class scope is active',
            $this->closure => 'Cannot create Closure for parent property hook call',
            $activeHook === null => "{$call} outside a property hook",
            $this->property !== $activeHook[0] => "{$call} in a different property ({$activeHook[0]})",
            \strtolower($this->method) !== $activeHook[1] => "{$call} in a different property hook ({$activeHook[1]})",
            default => null,
        };
    }

    private static function isParent(Node $class): bool
    {
        if (!$class instanceof NameNode || $class->attribute('parenthesized') === true) {
            return false;
        }
        $name = $class->name();

        return \strtolower(\substr($name, ClassNameRules::prefixLength($name))) === 'parent';
    }

    /** The property's name, with its `$`, as Zend converts the name it holds to a string (zval_get_string()). */
    private static function property(ClassConstAccessNode $receiver): ?string
    {
        $variable = $receiver->nameExpression();
        if (!$variable instanceof VariableNode) {
            return null;
        }
        $name = $variable->nameExpression();
        if ($name === null) {
            $member = $receiver->member();

            // `$$y` names its property by a variable, which Zend holds as no name.
            return \str_starts_with($member, '$$') ? null : $member;
        }
        $value = $name instanceof LiteralNode ? self::number($name) ?? self::string($name) : null;

        return $value === null ? null : '$' . $value;
    }

    private static function number(LiteralNode $literal): ?string
    {
        $value = match ($literal->literalKind()) {
            // A literal too large for an integer is a float, as Zend's scanner makes it.
            TokenKind::LiteralInteger => IntegerLiteralValue::parse($literal->value()),
            TokenKind::LiteralFloat => (float) \str_replace(search: '_', replace: '', subject: $literal->value()),
            default => null,
        };

        return $value === null ? null : (string) $value;
    }

    /** A string literal's value, where the parser spells it as Zend does: single-quoted, or double-quoted without an escape. */
    private static function string(Node $node): ?string
    {
        if (!$node instanceof LiteralNode || $node->literalKind() !== TokenKind::LiteralString) {
            return null;
        }
        $quoted = \ltrim($node->value(), 'bB');
        $body = \substr(string: $quoted, offset: 1, length: -1);

        return match ($quoted[0]) {
            "'" => \strtr($body, ['\\\\' => '\\', "\\'" => "'"]),
            '"' => \str_contains($body, '\\') ? null : $body,
            default => null,
        };
    }
}
