<?php

declare(strict_types=1);

use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Core\AST\Stmt\IfNode;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;

/**
 * Prove the parser's alternative representations of reserved NodeKind cases.
 * These checks are not counts of dedicated nodes or a general unreachability proof.
 *
 * @return array<string, array{source: string, representation: string}>
 */
function nodeKindRepresentations(PhpParser $parser, ParseConfig $config): array
{
    $fixtures = [
        'StaticPropertyAccess' => ['<?php C::$value;', 'ClassConstAccess', static fn(Node $node): bool => $node instanceof Expr\ClassConstAccessNode && $node->member() === '$value'],
        'Instanceof' => ['<?php $value instanceof C;', 'Binary', static fn(Node $node): bool => $node instanceof Expr\BinaryNode && $node->operator() === TokenKind::KwInstanceof],
        'Clone_' => ['<?php clone $value;', 'Unary', static fn(Node $node): bool => $node instanceof Expr\UnaryNode && $node->operator() === TokenKind::KwClone && $node->isPrefix()],
        'ClosureUse' => ['<?php function () use ($x, &$y) {};', 'Closure', static function (Node $node): bool {
            if (!$node instanceof Expr\ClosureNode || count($node->uses()) !== 2) {
                return false;
            }
            [$value, $reference] = $node->uses();

            return $value instanceof Expr\VariableNode && $value->name() === '$x'
                && $reference instanceof Expr\UnaryNode && $reference->operator() === TokenKind::Ampersand
                && $reference->operand() instanceof Expr\VariableNode && $reference->operand()->name() === '$y';
        }],
        'Parenthesized' => ['<?php ($value);', 'Variable', static fn(Node $node): bool => $node instanceof Expr\VariableNode && $node->attribute('parenthesized') === true],
        'ElseIf_' => ['<?php if ($a) {} elseif ($b) {}', 'If_', static fn(Node $node): bool => $node instanceof IfNode && count($node->elseIfClauses()) === 1 && $node->elseIfClauses()[0] instanceof IfNode && $node->elseIfClauses()[0]->kind() === NodeKind::If_],
        'Else_' => ['<?php if ($a) {} else { echo 1; }', 'If_', static fn(Node $node): bool => $node instanceof IfNode && $node->elseBranch()?->kind() === NodeKind::Block && $node->elseBranch()->children()[0]->kind() === NodeKind::Echo_],
    ];
    $verified = [];
    foreach ($fixtures as $kind => [$source, $representation, $check]) {
        $result = $parser->parse($source, $config);
        $statements = $result->ast?->children() ?? [];
        if ($result->hasErrors() || count($statements) !== 1) {
            throw new RuntimeException('NodeKind representation fixture rejected: ' . $kind);
        }
        $node = $statements[0];
        if ($node instanceof ExpressionStmtNode) {
            $node = $node->expression();
        }
        if ($node->kind()->name !== $representation || !$check($node)) {
            throw new RuntimeException('NodeKind representation contract failed: ' . $kind);
        }
        $verified[$kind] = ['source' => $source, 'representation' => $representation];
    }
    return $verified;
}
