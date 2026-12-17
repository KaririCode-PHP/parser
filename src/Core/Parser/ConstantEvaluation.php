<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Parser;

use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\Pratt\ConstantTruth;

/**
 * What Zend's constant evaluation reaches of the expressions it evaluates
 * before it compiles them (zend_eval_const_expr()): an array literal used
 * as a value, each element and key (zend_try_ct_eval_array()), and the
 * class and name of a class constant fetch (zend_compile_class_const()).
 * It goes as far as they fold: through operators, `??`, ternaries,
 * dimensions, properties, casts, nested array literals, class constants
 * and the arguments of `new`. An append met there is "Cannot use [] for
 * reading", `$GLOBALS[]` included, and the branch a constant condition
 * drops is never compiled. PHP 8.4 does not evaluate through a cast
 * (`[(int) $GLOBALS[]]` gets "Cannot append to $GLOBALS" there); the
 * parser follows 8.5 and 8.6.
 *
 * Preconditions: the expressions come from the expression parser.
 * Thread-safety: immutable once built.
 * Side effects: none.
 * Example: (new ConstantEvaluation($array))->appends lists `$a[]` of `[1 + $a[]]`.
 * References: zend_compile.c, zend_eval_const_expr() (php-src 8.4–8.6).
 *
 * @internal
 */
final class ConstantEvaluation
{
    /** The unary operators zend_eval_const_expr() evaluates through, by token kind name. */
    private const array UNARY = ['BoolNot' => true, 'Tilde' => true, 'Plus' => true, 'Minus' => true];

    /** @var list<Expr\ArrayAccessNode> the appends reached, in the order Zend meets them */
    public private(set) array $appends = [];

    /** @var list<Node> the branches a constant condition drops */
    public private(set) array $dropped = [];

    public function __construct(?Node ...$roots)
    {
        foreach ($roots as $root) {
            $this->visit($root);
        }
    }

    private function visit(?Node $node): void
    {
        if ($node instanceof Expr\ArrayAccessNode && $node->index() === null) {
            $this->appends[] = $node;
        } elseif ($node instanceof Expr\TernaryNode) {
            $this->visitTernary($node);
        } else {
            foreach (self::parts($node) as $part) {
                $this->visit($part);
            }
        }
    }

    /** A ternary: a constant condition keeps one branch, and Zend drops the other unseen. */
    private function visitTernary(Expr\TernaryNode $node): void
    {
        $condition = $node->condition();
        $truth     = ConstantTruth::of($condition);
        $this->visit($condition);

        if ($truth === null) {
            $this->visit($node->thenBranch());
            $this->visit($node->elseBranch());

            return;
        }

        // `a ?: b` with a true `a` keeps `a` itself.
        $kept    = $truth ? $node->thenBranch() : $node->elseBranch();
        $dropped = $truth ? $node->elseBranch() : $node->thenBranch();

        if ($dropped !== null) {
            $this->dropped[] = $dropped;
        }

        $this->visit($kept);
    }

    /** @return list<?Node> what zend_eval_const_expr() evaluates of $node, in order */
    private static function parts(?Node $node): array
    {
        return match (true) {
            $node instanceof Expr\ArrayLiteralNode => self::items($node),
            $node instanceof Expr\ArrayAccessNode => [$node->array(), $node->index()],
            $node instanceof Expr\BinaryNode => self::operands($node),
            $node instanceof Expr\UnaryNode => isset(self::UNARY[$node->operator()->name]) ? [$node->operand()] : [],
            $node instanceof Expr\CoalesceNode => [$node->left(), $node->right()],
            $node instanceof Expr\PropertyAccessNode => [$node->object(), $node->nameExpression()],
            $node instanceof Expr\CastNode => [$node->operand()],
            // A class constant fetch is evaluated where it is parsed (WriteContext::evaluateClassConstant()).
            $node instanceof Expr\NewNode => [$node->class_(), ...self::arguments($node->arguments())],
            default => [],
        };
    }

    /** @return list<?Node> the class and name of a constant fetch; `::class` and a static property Zend compiles as they are */
    public static function classConstant(Expr\ClassConstAccessNode $node): array
    {
        $member = $node->member();

        return \str_starts_with($member, '$') || \strtolower($member) === 'class' ? [] : [$node->class_(), $node->nameExpression()];
    }

    /** @return list<?Node> the keys and values of the items; a `&` item's variable */
    private static function items(Expr\ArrayLiteralNode $array): array
    {
        $parts = [];

        foreach ($array->items() as $item) {
            if ($item !== null) {
                $value   = $item->value();
                $parts[] = $item->key();
                $parts[] = $value instanceof Expr\UnaryNode && $value->operator() === TokenKind::Ampersand ? $value->operand() : $value;
            }
        }

        return $parts;
    }

    /** @return list<Node> both sides, but of a pipe or `instanceof`, which Zend compiles as they are */
    private static function operands(Expr\BinaryNode $node): array
    {
        $operator = $node->operator();

        return $operator === TokenKind::PipeForward || $operator === TokenKind::KwInstanceof ? [] : [$node->left(), $node->right()];
    }

    /**
     * @param list<Node> $arguments
     *
     * @return list<Node> each argument's value; an unpacked one (SpreadNode) has no part Zend evaluates
     */
    private static function arguments(array $arguments): array
    {
        $values = [];

        foreach ($arguments as $argument) {
            $values[] = $argument instanceof Expr\NamedArgumentNode ? $argument->value() : $argument;
        }

        return $values;
    }
}
