<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\TokenKind;

/**
 * Evaluates a small, explicit subset of PHP expressions into value sets.
 *
 * Preconditions: exact class names come from the caller's lexical resolver.
 * Thread-safety: immutable configuration; resolver must be deterministic.
 * Side effects: never executes source code or invokes autoload.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Node;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\PhpExpressionTypes;
 * use KaririCode\Parser\Core\Semantic\TypeEnvironment;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $ast = (new PhpParser())->parse('<?php 990; $price;')->ast;
 * assert($ast !== null);
 * [$literal, $variable] = array_map(static fn (Node $s): Node => $s->children()[0], $ast->children());
 * $text = AbstractType::of(AbstractTypeKind::String_);
 * $known = TypeEnvironment::empty()->assign('$price', $text);
 *
 * $types = new PhpExpressionTypes();
 *
 * assert($types->evaluate($literal, $known)->equivalent(AbstractType::of(AbstractTypeKind::Integer)));
 * assert($types->evaluate($variable, $known)->equivalent($text));
 * assert(PhpExpressionTypes::localName($variable) === '$price');
 * ```
 *
 * References: PHP runtime value categories and abstract interpretation.
 *
 * @experimental
 */
final readonly class PhpExpressionTypes
{
    /** @param (\Closure(Expr\NameNode): ?string)|null $resolveClass */
    public function __construct(private ?\Closure $resolveClass = null) {}

    public function evaluate(Node $node, TypeEnvironment $input): AbstractType
    {
        return match (true) {
            $node instanceof Expr\LiteralNode => self::literal($node),
            $node instanceof Expr\VariableNode => self::variable($node, $input),
            $node instanceof Expr\NewNode => $this->construction($node),
            default => AbstractType::unknown(),
        };
    }

    public static function localName(Node $node): ?string
    {
        if (!$node instanceof Expr\VariableNode || $node->nameExpression() !== null) {
            return null;
        }

        $name = $node->name();

        if (preg_match('/\A\$[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*\z/', $name) !== 1) {
            return null;
        }

        return in_array(needle: $name, haystack: ['$this', '$GLOBALS', '$_SERVER', '$_GET', '$_POST', '$_FILES', '$_COOKIE', '$_SESSION', '$_REQUEST', '$_ENV'], strict: true)
            ? null : $name;
    }

    private static function variable(Expr\VariableNode $node, TypeEnvironment $input): AbstractType
    {
        $name = self::localName($node);

        return $name === null ? AbstractType::unknown() : $input->typeOf($name);
    }

    private static function literal(Expr\LiteralNode $node): AbstractType
    {
        return match ($node->literalKind()) {
            TokenKind::KwNull => AbstractType::of(Kind::Null_),
            TokenKind::KwFalse => AbstractType::of(Kind::False_),
            TokenKind::KwTrue => AbstractType::of(Kind::True_),
            TokenKind::LiteralInteger => self::integer($node),
            TokenKind::LiteralFloat => AbstractType::of(Kind::Float_),
            TokenKind::LiteralString => AbstractType::of(Kind::String_),
            default => AbstractType::unknown(),
        };
    }

    private static function integer(Expr\LiteralNode $node): AbstractType
    {
        // Large integer lexemes may become floats in PHP. Only small decimal
        // literals are classified as definitely integer on every platform.
        return preg_match('/\A(?:0|[1-9][0-9]{0,8})\z/', $node->value()) === 1
            ? AbstractType::of(Kind::Integer) : AbstractType::of(Kind::Integer, Kind::Float_);
    }

    private function construction(Expr\NewNode $node): AbstractType
    {
        $class = $node->class_();

        if (!$class instanceof Expr\NameNode || $class->attribute('parenthesized') === true) {
            return AbstractType::of(Kind::Object_);
        }

        $resolve = $this->resolveClass;
        $name = $resolve === null ? null : $resolve($class);

        return $name === null || ltrim($name, '\\') === ''
            ? AbstractType::of(Kind::Object_) : AbstractType::exactObject($name);
    }
}
