<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl;
use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;

/**
 * Checks explicit final promotion under PHP 8.5.
 *
 * Preconditions: a parsed declaration.
 * Thread-safety: stateless.
 * Side effects: emits diagnostics without mutating the tree.
 * Example: FinalPromotionRules::checkOwner(node: $node, inInterface: false, bag: $bag).
 * References: PHP RFC final_promotion; Zend parameter compilation.
 *
 * @internal
 */
final class FinalPromotionRules
{
    public static function checkOwner(Node $node, bool $inInterface, DiagnosticBag $bag): void
    {
        $params = self::parameters($node);

        foreach ($params as $param) {
            if (!$param->isFinal()) {
                continue;
            }

            $message = self::violation(owner: $node, param: $param, inInterface: $inInterface);

            if ($message !== null) {
                $bag->error(code: DiagnosticCode::INVALID_FINAL_PROMOTION, pass: PassKind::TypeCheck, message: $message, span: $param->span());
            }
        }
    }

    /** @return list<Decl\ParamNode> */
    private static function parameters(Node $node): array
    {
        return match (true) {
            $node instanceof Decl\MethodNode, $node instanceof Decl\FunctionNode,
            $node instanceof Expr\ClosureNode, $node instanceof Expr\ArrowFunctionNode => $node->params(),
            $node instanceof Decl\PropertyHookNode => $node->param() === null ? [] : [$node->param()],
            default => [],
        };
    }

    private static function violation(Node $owner, Decl\ParamNode $param, bool $inInterface): ?string
    {
        if (!$owner instanceof Decl\MethodNode || strtolower($owner->name()) !== '__construct') {
            return 'Cannot declare promoted property outside a constructor';
        }

        return match (true) {
            $inInterface, $owner->isAbstract(), $owner->body() === null => 'Cannot declare promoted property in an abstract constructor',
            $param->isVariadic() => 'Cannot declare variadic promoted property',
            default => null,
        };
    }
}
