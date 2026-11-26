<?php

declare(strict_types=1);

namespace KaririCode\Parser\Ast\Node\Expr;

use InvalidArgumentException;
use KaririCode\Parser\Ast\AbstractNode;
use KaririCode\Parser\Contract\Position;

/**
 * AST node representing a variable (e.g., $user, $this, $userName).
 *
 * Variable is one of the most fundamental expression nodes in PHP. It represents
 * any variable reference in the code:
 * - Simple variables: $user, $count
 * - Special variables: $this, $_GET, $_POST
 * - Dynamic variables: $$var (not yet supported)
 *
 * Type Safety:
 * - Name is always a string (validated)
 * - Name must start with '$'
 * - Immutable after creation
 *
 * Use Cases:
 * - Variable reference analysis
 * - Unused variable detection
 * - Type inference starting points
 * - Scope analysis
 *
 * @example Simple Variable
 * ```php
 * // Code: $user
 * $var = new Variable(
 *     name: '$user',
 *     position: new Position(10, 5, 10, 9, 'User.php')
 * );
 *
 * echo $var->name();        // '$user'
 * echo $var->nameWithoutDollar(); // 'user'
 * echo $var->getType();     // 'Expr_Variable'
 * ```
 *
 * @example Special Variable
 * ```php
 * // Code: $this
 * $this = new Variable('$this', $position);
 * var_dump($this->isThis()); // true
 * ```
 *
 * @package KaririCode\Parser\Ast\Node\Expr
 * @author  Walmir Silva <walmir.silva@kariricode.org>
 * @link    https://kariricode.org/parser
 * @since   1.0.0
 */
final class Variable extends AbstractNode
{
    /**
     * Variable name including '$' prefix.
     */
    private readonly string $name;

    /**
     * Creates a new variable node.
     *
     * @param string $name Variable name (must start with '$')
     * @param Position $position Variable position in source
     * @param array<string, mixed> $attributes Optional attributes
     *
     * @throws InvalidArgumentException If name doesn't start with '$'
     */
    public function __construct(
        string $name,
        Position $position,
        array $attributes = [],
    ) {
        if (!str_starts_with($name, '$')) {
            throw new InvalidArgumentException(
                "Variable name must start with '$', got: {$name}",
            );
        }

        $this->name = $name;
        parent::__construct($position, $attributes);
    }

    public function getType(): string
    {
        return 'Expr_Variable';
    }

    public function children(): array
    {
        // Variables are leaf nodes (no children)
        return [];
    }

    /**
     * Returns the variable name (including '$').
     *
     * @return string Variable name (e.g., '$user')
     *
     * @example
     * ```php
     * $var = new Variable('$user', $position);
     * echo $var->name(); // '$user'
     * ```
     */
    public function name(): string
    {
        return $this->name;
    }

    /**
     * Returns the variable name without '$' prefix.
     *
     * @return string Variable name without '$' (e.g., 'user')
     *
     * @example
     * ```php
     * $var = new Variable('$userName', $position);
     * echo $var->nameWithoutDollar(); // 'userName'
     * ```
     */
    public function nameWithoutDollar(): string
    {
        return substr($this->name, 1);
    }

    /**
     * Checks if this is the $this variable.
     *
     * @return bool True if variable is $this
     *
     * @example
     * ```php
     * if ($var->isThis()) {
     *     echo "Reference to current object";
     * }
     * ```
     */
    public function isThis(): bool
    {
        return $this->name === '$this';
    }

    /**
     * Checks if this is a superglobal variable.
     *
     * Superglobals: $_GET, $_POST, $_SERVER, $_COOKIE, $_SESSION,
     * $_REQUEST, $_FILES, $_ENV, $GLOBALS
     *
     * @return bool True if variable is a superglobal
     *
     * @example
     * ```php
     * $var = new Variable('$_GET', $position);
     * var_dump($var->isSuperglobal()); // true
     * ```
     */
    public function isSuperglobal(): bool
    {
        return in_array($this->name, [
            '$_GET',
            '$_POST',
            '$_SERVER',
            '$_COOKIE',
            '$_SESSION',
            '$_REQUEST',
            '$_FILES',
            '$_ENV',
            '$GLOBALS',
        ], true);
    }

    /**
     * Creates a new variable with a different name.
     *
     * @param string $name New variable name (must start with '$')
     *
     * @return static New variable instance
     *
     * @throws InvalidArgumentException If name is invalid
     *
     * @example
     * ```php
     * $user = new Variable('$user', $position);
     * $customer = $user->withName('$customer');
     * // $user is unchanged, $customer is new instance
     * ```
     */
    public function withName(string $name): static
    {
        return new self($name, $this->position(), $this->attributes());
    }

    /**
     * Returns array representation with variable-specific data.
     *
     * @return array{type: string, name: string, position: array, attributes?: array}
     */
    public function toArray(): array
    {
        $data = parent::toArray();
        $data['name'] = $this->name;

        return $data;
    }

    /**
     * Returns a human-readable string representation.
     *
     * Format: "Variable($name)@position"
     * Example: "Variable($user)@User.php:10:5"
     *
     * @return string Human-readable representation
     */
    public function toString(): string
    {
        return sprintf('Variable(%s)@%s', $this->name, $this->position()->toString());
    }
}
