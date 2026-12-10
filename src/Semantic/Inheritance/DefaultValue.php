<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic\Inheritance;

use KaririCode\Parser\AST\Expr;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Parser\Pratt\StringInterpolation;

/**
 * Prints the default value of a user parameter as Zend's inheritance
 * messages show it: Zend folds a constant expression while it compiles
 * (literals, magic constants but __DIR__ and __FILE__, `X::class`,
 * arithmetic, concatenation, bitwise and boolean operators, arrays of
 * folded values) and prints the value: false, true, null, a string
 * quoted to its first 10 bytes and `...`, `[]` or `[...]`, a number with
 * 14 significant digits. A lone constant keeps its resolved name, a lone
 * class constant `Class::NAME`; anything else prints `<expression>`.
 *
 * Preconditions: the names and the scope are those of the method's class.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: (new DefaultValue($scope, 'A', null, false))->print($node, 'f') — '3' for `1 + 2`
 * References: Zend/zend_inheritance.c, zend_get_function_declaration();
 * Zend/zend_compile.c, zend_eval_const_expr(), zend_try_ct_eval_binary_op()
 * (php-src 8.4–8.6).
 *
 * @internal
 */
final readonly class DefaultValue
{
    // A folded value is wrapped in a one-element list: array{Value}, where
    // Value is int|float|string|bool|null or, for an array, a list of nulls
    // as long as the array (only whether it is empty is printed).

    /** The binary operators Zend folds here, by operand kind: numbers, integers, scalars. */
    private const array NUMERIC = ['Plus', 'Minus', 'Asterisk', 'Slash', 'Percent', 'Power'];

    private const array INTEGER = ['Ampersand', 'Pipe', 'Caret', 'ShiftLeft', 'ShiftRight'];

    private const array SCALAR = ['Concat', 'BoolAnd', 'BoolOr', 'KwAnd', 'KwOr', 'KwXor', 'Equal', 'NotEqual', 'Identical', 'NotIdentical', 'Less', 'LessEqual', 'Greater', 'GreaterEqual', 'Spaceship'];

    public function __construct(
        private NameScope $scope,
        private ?string $class,
        private ?string $parent,
        private bool $trait,
    ) {}

    /** The default $node of a parameter of the function or method $function. */
    public function print(Node $node, string $function): string
    {
        $folded = $this->fold(node: $node, function: $function);

        if ($folded !== null) {
            return self::format($folded[0]);
        }

        if ($node instanceof Expr\NameNode) {
            return $this->scope->constantName($node->name());
        }

        if ($node instanceof Expr\ClassConstAccessNode && $node->nameExpression() === null) {
            $class = $node->class_();
            $class = $class instanceof Expr\NameNode ? $this->className($class->name()) : $this->classString(class: $class, function: $function);

            if ($class !== null) {
                return $class . '::' . $node->member();
            }
        }

        return '<expression>';
    }

    /**
     * A class named by an expression: the string Zend folds it into, fully
     * qualified, without its leading backslash (zend_resolve_class_name()).
     */
    private function classString(Node $class, string $function): ?string
    {
        $folded = $this->fold(node: $class, function: $function);
        $name = $folded === null ? null : $folded[0];

        return \is_string($name) ? ltrim($name, '\\') : null;
    }

    /**
     * The value Zend folds $node into, wrapped in a list; null when Zend
     * keeps it as an expression.
     *
     * @return array{int|float|string|bool|list<null>|null}|null
     */
    private function fold(Node $node, string $function): ?array
    {
        return match (true) {
            $node instanceof Expr\LiteralNode          => $this->literal(node: $node, function: $function),
            $node instanceof Expr\NameNode             => self::special($node->name()),
            $node instanceof Expr\UnaryNode            => $this->unary(node: $node, function: $function),
            $node instanceof Expr\BinaryNode           => $this->binary(node: $node, function: $function),
            $node instanceof Expr\ArrayLiteralNode     => $this->array(node: $node, function: $function),
            $node instanceof Expr\ClassConstAccessNode => $this->classConstant(node: $node, function: $function),
            $node instanceof Expr\TernaryNode          => $this->ternary(node: $node, function: $function),
            $node instanceof Expr\CoalesceNode         => $this->coalesce(node: $node, function: $function),
            default                                    => null,
        };
    }

    /** @return array{int|float|string|bool|list<null>|null}|null a folded condition picks its branch */
    private function ternary(Expr\TernaryNode $node, string $function): ?array
    {
        $condition = $this->fold(node: $node->condition(), function: $function);

        if ($condition === null) {
            return null;
        }

        if (self::truthy($condition[0])) {
            $then = $node->thenBranch();

            return $then === null ? $condition : $this->fold(node: $then, function: $function);
        }

        return $this->fold(node: $node->elseBranch(), function: $function);
    }

    /** @return array{int|float|string|bool|list<null>|null}|null a folded left side decides */
    private function coalesce(Expr\CoalesceNode $node, string $function): ?array
    {
        $left = $this->fold(node: $node->left(), function: $function);

        if ($left === null) {
            return null;
        }

        return $left[0] === null ? $this->fold(node: $node->right(), function: $function) : $left;
    }

    /** @param int|float|string|bool|list<null>|null $value */
    private static function truthy(int|float|string|bool|array|null $value): bool
    {
        return \is_array($value) ? $value !== [] : (bool) $value;
    }

    /** @return array{int|float|string|bool|list<null>|null}|null */
    private function literal(Expr\LiteralNode $node, string $function): ?array
    {
        $value = $node->value();

        return match ($node->literalKind()) {
            TokenKind::KwNull         => [null],
            TokenKind::KwTrue         => [true],
            TokenKind::KwFalse        => [false],
            TokenKind::LiteralInteger => [self::integer($value)],
            TokenKind::LiteralFloat   => [(float) str_replace(search: '_', replace: '', subject: $value)],
            TokenKind::LiteralString, TokenKind::LiteralEncapsedString => [self::string($value)],
            TokenKind::MagicLine      => [$node->span()->start->line],
            default                   => $this->magic(kind: $node->literalKind(), function: $function),
        };
    }

    /**
     * zend_try_ct_eval_magic_const(): __CLASS__ waits for run time in a
     * trait; __DIR__ and __FILE__ fold to a path this pass does not know.
     *
     * @return array{int|float|string|bool|list<null>|null}|null
     */
    private function magic(TokenKind $kind, string $function): ?array
    {
        return match ($kind) {
            TokenKind::MagicClass     => $this->trait ? null : [$this->class ?? ''],
            TokenKind::MagicFunction  => [$function],
            TokenKind::MagicMethod    => [$this->class === null ? $function : $this->class . '::' . $function],
            TokenKind::MagicNamespace => [$this->scope->namespace],
            TokenKind::MagicTrait     => [$this->trait ? $this->class : ''],
            default                   => null,
        };
    }

    /** @return array{int|float|string|bool|list<null>|null}|null */
    private static function special(string $name): ?array
    {
        return match (strtolower(ltrim($name, '\\'))) {
            'null'  => [null],
            'true'  => [true],
            'false' => [false],
            default => null,
        };
    }

    /** @return array{int|float|string|bool|list<null>|null}|null */
    private function unary(Expr\UnaryNode $node, string $function): ?array
    {
        $operand = $this->fold(node: $node->operand(), function: $function);

        if ($operand === null) {
            return null;
        }

        [$value] = $operand;
        $number  = self::numeric($value);

        return match (true) {
            $node->operator() === TokenKind::BoolNot                  => [!self::truthy($value)],
            $number === null                                          => null,
            $node->operator() === TokenKind::Minus                    => [-$number],
            $node->operator() === TokenKind::Plus                     => [$number],
            $node->operator() === TokenKind::Tilde && \is_int($value) => [~$value],
            default                                                   => null,
        };
    }

    /** @return array{int|float|string|bool|list<null>|null}|null */
    private function binary(Expr\BinaryNode $node, string $function): ?array
    {
        $left  = $this->fold(node: $node->left(), function: $function);
        $right = $this->fold(node: $node->right(), function: $function);

        if ($left === null || $right === null) {
            return null;
        }

        $operator = $node->operator()->name;
        [$a]      = $left;
        [$b]      = $right;

        return match (true) {
            \in_array(needle: $operator, haystack: self::NUMERIC, strict: true) => self::arithmetic(operator: $operator, a: $a, b: $b),
            \in_array(needle: $operator, haystack: self::INTEGER, strict: true) => self::bitwise(operator: $operator, a: $a, b: $b),
            \in_array(needle: $operator, haystack: self::SCALAR, strict: true)  => self::scalar(operator: $operator, a: $a, b: $b),
            default                                    => null,
        };
    }

    /**
     * Integer arithmetic stays integer unless it overflows; with a float
     * operand it is float arithmetic, as in Zend. A division by zero, and
     * `%` of floats, are left to run time.
     *
     * @param int|float|string|bool|list<null>|null $a
     * @param int|float|string|bool|list<null>|null $b
     *
     * @return array{int|float|string|bool|list<null>|null}|null
     */
    private static function arithmetic(string $operator, int|float|string|bool|array|null $a, int|float|string|bool|array|null $b): ?array
    {
        $x = self::numeric($a);
        $y = self::numeric($b);

        if ($operator === 'Percent') {
            return self::modulo(a: self::long($x), b: self::long($y));
        }

        if ($x === null || $y === null || ($operator === 'Slash' && (float) $y === 0.0)) {
            return null;
        }

        return \is_int($x) && \is_int($y) ? self::integers(operator: $operator, a: $x, b: $y) : self::floats(operator: $operator, a: (float) $x, b: (float) $y);
    }

    /**
     * `%` of the integers its operands hold exactly; a zero divisor is left
     * to run time.
     *
     * @return array{int}|null
     */
    private static function modulo(?int $a, ?int $b): ?array
    {
        return $a === null || $b === null || $b === 0 ? null : [$a % $b];
    }

    /**
     * The integer a number holds exactly (zend_is_op_long_compatible()):
     * null for a float with a fraction or out of the long range, -2^63
     * included and 2^63 not (ZEND_DOUBLE_FITS_LONG()), and for no number.
     */
    private static function long(int|float|null $value): ?int
    {
        if (!\is_float($value)) {
            return $value;
        }

        return $value >= -9.2233720368547758E18 && $value < 9.2233720368547758E18 && $value === floor($value) ? (int) $value : null;
    }

    /**
     * The number an operand stands for in arithmetic, as Zend folds it:
     * a bool or null as an integer, a numeric string as its number (PHP
     * converts it as Zend's is_numeric_string() does, leading zeros and
     * whitespace included); null for an operand Zend refuses (an array, a
     * string that is not numeric).
     *
     * @param int|float|string|bool|list<null>|null $value
     */
    private static function numeric(int|float|string|bool|array|null $value): int|float|null
    {
        return match (true) {
            \is_int($value), \is_float($value)          => $value,
            \is_bool($value), $value === null           => (int) $value,
            \is_string($value) && is_numeric($value)    => +$value,
            default                                     => null,
        };
    }

    /** @return array{int|float} */
    private static function integers(string $operator, int $a, int $b): array
    {
        return match ($operator) {
            'Plus'     => [$a + $b],
            'Minus'    => [$a - $b],
            'Asterisk' => [$a * $b],
            'Slash'    => [$a / $b],
            default    => [$a ** $b],
        };
    }

    /** @return array{float} */
    private static function floats(string $operator, float $a, float $b): array
    {
        return match ($operator) {
            'Plus'     => [$a + $b],
            'Minus'    => [$a - $b],
            'Asterisk' => [$a * $b],
            'Slash'    => [$a / $b],
            default    => [$a ** $b],
        };
    }

    /**
     * @param int|float|string|bool|list<null>|null $a
     * @param int|float|string|bool|list<null>|null $b
     *
     * @return array{int|float|string|bool|list<null>|null}|null
     */
    private static function bitwise(string $operator, int|float|string|bool|array|null $a, int|float|string|bool|array|null $b): ?array
    {
        $shift = str_starts_with($operator, 'Shift');

        if (\is_string($a) && \is_string($b) && !$shift) {
            // Two strings combine byte by byte.
            return [match ($operator) {
                'Ampersand' => $a & $b,
                'Pipe'      => $a | $b,
                default     => $a ^ $b,
            }];
        }

        $x = self::long(self::numeric($a));
        $y = self::long(self::numeric($b));

        return $x === null || $y === null || ($shift && $y < 0) ? null : self::bits(operator: $operator, a: $x, b: $y);
    }

    /** @return array{int} past 63 bits PHP shifts as Zend does: to 0, or to -1 for a negative number shifted right */
    private static function bits(string $operator, int $a, int $b): array
    {
        return match ($operator) {
            'Ampersand' => [$a & $b],
            'Pipe'      => [$a | $b],
            'Caret'     => [$a ^ $b],
            'ShiftLeft' => [$a << $b],
            default     => [$a >> $b],
        };
    }

    /**
     * @param int|float|string|bool|list<null>|null $a
     * @param int|float|string|bool|list<null>|null $b
     *
     * @return array{int|float|string|bool|list<null>|null}|null
     */
    private static function scalar(string $operator, int|float|string|bool|array|null $a, int|float|string|bool|array|null $b): ?array
    {
        $logical = match ($operator) {
            'BoolAnd', 'KwAnd' => [self::truthy($a) && self::truthy($b)],
            'BoolOr', 'KwOr'   => [self::truthy($a) || self::truthy($b)],
            'KwXor'            => [self::truthy($a) xor self::truthy($b)],
            default            => null,
        };

        // An array keeps only its size here: it takes part by its truth alone.
        if ($logical !== null || \is_array($a) || \is_array($b)) {
            return $logical;
        }

        return match ($operator) {
            'Concat'               => [self::text($a) . self::text($b)],
            'Equal'                => [($a <=> $b) === 0],
            'NotEqual'             => [($a <=> $b) !== 0],
            'Identical'            => [$a === $b],
            'NotIdentical'         => [$a !== $b],
            'Less'                 => [$a < $b],
            'LessEqual'            => [$a <= $b],
            'Greater'              => [$a > $b],
            'GreaterEqual'         => [$a >= $b],
            default                => [$a <=> $b],
        };
    }

    /** @return array{int|float|string|bool|list<null>|null}|null */
    private function array(Expr\ArrayLiteralNode $node, string $function): ?array
    {
        // Only whether it is empty shows in the printed form: an element is a null.
        $elements = [];

        foreach ($node->items() as $item) {
            $value = $item === null ? null : $this->fold(node: $item->value(), function: $function);

            if ($item === null || $value === null || ($item->key() !== null && $this->fold(node: $item->key(), function: $function) === null)) {
                return null;
            }

            if ($item->isUnpack()) {
                // A spread of a folded array adds its elements.
                if (!\is_array($value[0])) {
                    return null;
                }

                array_push($elements, ...$value[0]);

                continue;
            }

            $elements[] = null;
        }

        return [$elements];
    }

    /**
     * `X::class`, which Zend resolves while it compiles: static::class is
     * a compile error there (ConstantExpressionRules), so a class that
     * holds it is never linked; a string, or literals joined with `.`,
     * names the class it reads.
     *
     * @return array{int|float|string|bool|list<null>|null}|null
     */
    private function classConstant(Expr\ClassConstAccessNode $node, string $function): ?array
    {
        $class = $node->class_();

        if (strtolower($node->member()) !== 'class' || $node->nameExpression() !== null) {
            return null;
        }

        $name = $class instanceof Expr\NameNode ? match (strtolower($class->name())) {
            'self'   => $this->trait ? null : $this->class,
            'parent' => $this->trait ? null : $this->parent,
            default  => $this->scope->className($class->name()),
        } : $this->classString(class: $class, function: $function);

        return $name === null ? null : [$name];
    }

    /** The class part of `X::NAME` as Zend keeps it: self and parent as written (static:: is a compile error). */
    private function className(string $name): string
    {
        return \in_array(needle: strtolower($name), haystack: ['self', 'parent'], strict: true) ? $name : $this->scope->className($name);
    }

    private static function integer(string $lexeme): int|float
    {
        $value = \KaririCode\Parser\Semantic\IntegerLiteralValue::parse($lexeme);

        // Null stands for a literal the lexer rejects: a class holding one is never linked.
        \assert($value !== null);

        return $value;
    }

    /** A quoted string, a heredoc (a constant expression embeds nothing) or a nowdoc. */
    private static function string(string $lexeme): string
    {
        $literal = ltrim($lexeme, 'bB');
        $body    = substr(string: $literal, offset: 1, length: -1);

        return StringInterpolation::docValue($lexeme) ?? ($literal[0] === '"'
            ? StringInterpolation::decodeDoubleQuoted($body)
            : strtr($body, ['\\\\' => '\\', "\\'" => "'"]));
    }

    /** A scalar converted to a string as Zend converts it. */
    private static function text(int|float|string|bool|null $value): string
    {
        return match (true) {
            \is_float($value)  => self::number($value),
            \is_int($value)    => (string) $value,
            \is_string($value) => $value,
            default            => $value === true ? '1' : '',
        };
    }

    /** A float with the 14 significant digits of the `precision` setting's default. */
    private static function number(float $value): string
    {
        return is_nan($value) ? 'NAN' : \sprintf('%.14G', $value);
    }

    /**
     * The folded value as zend_get_function_declaration() prints it.
     *
     * @param int|float|string|bool|list<null>|null $value
     */
    private static function format(int|float|string|bool|array|null $value): string
    {
        return match (true) {
            $value === null    => 'null',
            $value === true    => 'true',
            $value === false   => 'false',
            \is_string($value) => "'" . substr(string: $value, offset: 0, length: 10) . (\strlen($value) > 10 ? '...' : '') . "'",
            \is_array($value)  => $value === [] ? '[]' : '[...]',
            default            => self::text($value),
        };
    }
}
