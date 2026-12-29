<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl\FunctionNode;
use KaririCode\Parser\Core\AST\Expr\FunctionCallNode;
use KaririCode\Parser\Core\AST\Stmt\ReturnNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;

/**
 * Proves a two-sided predicate postcondition for an ordinary wrapper.
 *
 * Preconditions: loaded compiler-valid declaration and enabled unmodified
 * native predicates. A single required mixed by-value parameter is necessary.
 * Thread-safety: stateless.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Decl\FunctionNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\FunctionPredicateContracts;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $source = '<?php function isId(mixed $x): bool { return \is_int($x); }';
 * $function = (new PhpParser())->parse($source)->ast?->children()[0];
 * assert($function instanceof FunctionNode);
 *
 * $proved = FunctionPredicateContracts::infer($function);
 *
 * assert($proved?->equivalent(AbstractType::of(AbstractTypeKind::Integer)) === true);
 * ```
 *
 * References: predicate summaries and interprocedural postconditions.
 *
 * @experimental
 */
final class FunctionPredicateContracts
{
    public static function infer(FunctionNode $function): ?AbstractType
    {
        $body = AutomaticFunctionEffects::supportedBody($function);
        $params = $function->params();

        if ($body === null || count($params) !== 1 || count($body->statements()) !== 1) {
            return null;
        }

        if (!self::eligibleParameter($function) || !self::acceptsBoolean($function)) {
            return null;
        }

        $statement = $body->statements()[0];
        $call = $statement instanceof ReturnNode ? $statement->value() : null;

        return $call instanceof FunctionCallNode ? self::constraint($call, '$' . $params[0]->name()) : null;
    }

    private static function eligibleParameter(FunctionNode $function): bool
    {
        $params = $function->params();
        $parameter = $params[0] ?? null;

        if ($parameter === null || $parameter->isByRef() || FunctionInferenceFrame::fromParameters($params) === null) {
            return false;
        }

        return FunctionSignatureTypes::resolve($parameter->type())?->isUnknown() === true;
    }

    private static function acceptsBoolean(FunctionNode $function): bool
    {
        return FunctionSignatureTypes::acceptsReturn(declared: $function->returnType(), value: AbstractType::of(Kind::True_, Kind::False_), explicitValue: true);
    }

    private static function constraint(FunctionCallNode $call, string $parameter): ?AbstractType
    {
        $args = $call->arguments();
        $name = TransitiveFunctionEffects::qualifiedName($call);

        if ($name === null || count($args) !== 1 || PhpExpressionTypes::localName($args[0]) !== $parameter) {
            return null;
        }

        return PredicateConstraints::native('\\' . $name);
    }
}
