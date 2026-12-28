<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Enum\TokenKind;

/**
 * Intrablock exact-object facts for simple assignments and copies.
 *
 * Preconditions: advance only after visiting a direct statement in order.
 * Thread-safety: mutable, owned by one statement list.
 * Side effects: forgets facts at every unknown statement or assignment.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Expr\NameNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\LocalObjectTypes;
 *
 * $ast = (new PhpParser())->parse('<?php $order = new Order(); $order;')->ast;
 * assert($ast !== null);
 * [$assignment, $read] = $ast->children();
 *
 * $types = new LocalObjectTypes();
 * $types->advance($assignment, static fn (NameNode $class): string => strtolower($class->name()));
 *
 * assert($types->resolve($read->children()[0]) === 'order');
 * ```
 *
 * References: conservative forward data-flow transfer functions.
 *
 * @experimental
 */
final class LocalObjectTypes
{
    private ?string $variable = null;

    private ?string $class = null;

    public function resolve(Node $node): ?string
    {
        $name = self::variableName($node);

        return $name !== null && $name === $this->variable ? $this->class : null;
    }

    /** @param callable(Node): ?string $resolveClass */
    public function advance(Node $statement, callable $resolveClass): void
    {
        $assignment = self::assignment($statement);

        if ($assignment === null) {
            $this->forget();

            return;
        }

        $target = self::variableName($assignment->target());
        $value = $assignment->value();
        $type = $value instanceof Expr\NewNode
            ? $resolveClass($value->class_()) : $this->resolve($value);

        $this->forget();

        if ($target !== null && $type !== null) {
            $this->variable = $target;
            $this->class = $type;
        }
    }

    private function forget(): void
    {
        $this->variable = null;
        $this->class = null;
    }

    private static function assignment(Node $statement): ?Expr\AssignNode
    {
        if (!$statement instanceof ExpressionStmtNode) {
            return null;
        }

        $expression = $statement->expression();

        return $expression instanceof Expr\AssignNode && $expression->operator() === TokenKind::Assign
            ? $expression : null;
    }

    private static function variableName(Node $node): ?string
    {
        if (!$node instanceof Expr\VariableNode || $node->nameExpression() !== null) {
            return null;
        }

        $name = $node->name();

        return in_array(needle: $name, haystack: ['$this', '$GLOBALS', '$_SERVER', '$_GET', '$_POST', '$_FILES', '$_COOKIE', '$_SESSION', '$_REQUEST', '$_ENV'], strict: true)
            ? null : $name;
    }
}
