<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Decl\TypeNode;
use KaririCode\Parser\AST\Expr\AssignNode;
use KaririCode\Parser\AST\Expr\MethodCallNode;
use KaririCode\Parser\AST\Stmt\BlockNode;
use KaririCode\Parser\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\AST\Stmt\NopNode;
use KaririCode\Parser\AST\Stmt\ReturnNode;

/**
 * Interprets bounded receiver-dependent methods in the caller's abstract heap.
 *
 * Preconditions: exact dispatch, certified loaded declarations and absence of
 * ambient/destructor effects. Only independent unique object regions qualify.
 * Thread-safety: immutable configuration.
 * Side effects: none; no source execution or partial state publication.
 * Example: a setter returning the original receiver.
 * References: context-sensitive abstract transfer and nominal visibility.
 */
final readonly class ReceiverMethodEffects
{
    public function __construct(private NominalTypeIndex $index) {}

    public function evaluate(MethodCallNode $call, ResolvedMethod $target, HeapFlowState $input): ?FunctionCallResult
    {
        $body = AutomaticFunctionEffects::supportedBody($target->declaration);
        $frame = $this->frame(call: $call, target: $target, input: $input);

        if ($body === null || $frame === null) {
            return null;
        }

        return $this->interpret(body: $body, frame: $frame, target: $target, input: $input);
    }

    private function frame(MethodCallNode $call, ResolvedMethod $target, HeapFlowState $input): ?ReceiverMethodFrame
    {
        $receiver = PhpExpressionTypes::localName($call->object());

        if ($receiver === null || $target->declaration->isStatic() || $target->calledClass === null) {
            return null;
        }

        $region = $input->points->uniqueObjectRegion($receiver);

        if ($region === null || $input->escapes->mayEscape($region) || $input->types->typeOf($receiver)->exactClass() !== $target->calledClass) {
            return null;
        }

        $parameters = ReceiverMethodArguments::capture(call: $call, method: $target->declaration, input: $input);

        if ($parameters === null) {
            return null;
        }

        return new ReceiverMethodFrame(
            receiver: $receiver,
            object: new HeapCell(AbstractType::exactObject($target->calledClass), PointsToSet::region($region)),
            properties: DeclaredPropertyResolver::fromIndex($this->index, $target->owner),
            parameters: $parameters,
        );
    }

    private function interpret(BlockNode $body, ReceiverMethodFrame $frame, ResolvedMethod $target, HeapFlowState $input): ?FunctionCallResult
    {
        foreach ($body->statements() as $statement) {
            if ($statement instanceof ReturnNode) {
                return $this->finish(frame: $frame, target: $target, input: $input, returned: $statement);
            }

            if ($statement instanceof NopNode) {
                continue;
            }

            $expression = $statement instanceof ExpressionStmtNode ? $statement->expression() : null;
            $input = $expression instanceof AssignNode ? $frame->write($expression, $input) : null;

            if ($input === null) {
                return null;
            }
        }

        return $this->finish(frame: $frame, target: $target, input: $input, returned: null);
    }

    private function finish(ReceiverMethodFrame $frame, ResolvedMethod $target, HeapFlowState $input, ?ReturnNode $returned): ?FunctionCallResult
    {
        $node = $returned?->value();
        $cell = $frame->value($node, $input);

        if ($cell === null || !$this->acceptsReturn(target: $target, cell: $cell, explicit: $node !== null)) {
            return null;
        }

        return new FunctionCallResult(state: $input, cell: $cell, keys: null, mayThrow: false);
    }

    private function acceptsReturn(ResolvedMethod $target, HeapCell $cell, bool $explicit): bool
    {
        $type = $target->declaration->returnType();

        if (!$explicit || !$type instanceof TypeNode) {
            return FunctionSignatureTypes::acceptsReturn(declared: $type, value: $cell->type, explicitValue: $explicit);
        }

        $owner = $this->index->declaration($target->owner);

        return $owner !== null && (new NominalTypeResolver(index: $this->index, owner: $owner, lateStatic: $target->calledClass))->accepts($type, $cell->type);
    }
}
