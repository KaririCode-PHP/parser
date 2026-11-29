<?php

declare(strict_types=1);

namespace KaririCode\Parser\Parser;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;

/**
 * Enforces source, shared lexer and observed AST-construction limits.
 * Weak keys retain metrics without retaining discarded temporary nodes.
 *
 * Preconditions: one budget per parse; checkpoints observe completed
 * subtrees as they are built, and finally the root before semantic passes.
 *
 * Thread-safety: mutable, local to one parse.
 *
 * Side effects: records a terminal diagnostic and aborts on exhaustion.
 *
 * Example:
 *
 *     $budget = new ResourceBudget($limits, $bag);
 *
 * References: SPEC-003; ARFA 1.3 P3 and P5: bounded, observable work.
 */
final class ResourceBudget
{
    private int $tokenCount = 0;

    private int $nodeCount = 0;

    /** @var \WeakMap<Node, int> */
    private readonly \WeakMap $depths;

    public function __construct(
        private readonly ResourceLimits $limits,
        private readonly DiagnosticBag $bag,
    ) {
        $this->depths = new \WeakMap();
    }

    public function acceptSource(string $source): void
    {
        if (\strlen($source) > $this->limits->maxSourceBytes) {
            $this->reject('source bytes', Span::zero());
        }
    }

    /**
     * @param \Generator<int, Token, mixed, void> $tokens
     * @return \Generator<int, Token, mixed, void>
     */
    public function tokens(\Generator $tokens): \Generator
    {
        foreach ($tokens as $token) {
            $this->chargeToken($token);

            yield $token;
        }
    }

    public function chargeToken(Token $token): void
    {
        if ($token->kind !== TokenKind::Eof && ++$this->tokenCount > $this->limits->maxTokens) {
            $this->reject('lexer tokens', $token->span);
        }
    }

    public function observe(?Node $node): void
    {
        if ($node !== null) {
            $this->depth($node);
        }
    }

    private function depth(Node $node): int
    {
        if (isset($this->depths[$node])) {
            return $this->depths[$node];
        }

        if (++$this->nodeCount > $this->limits->maxNodes) {
            $this->reject('AST nodes', $node->span());
        }

        $depth = 1;

        foreach ($node->children() as $child) {
            $depth = max($depth, 1 + $this->depth($child));
        }

        if ($depth > $this->limits->maxTreeDepth) {
            $this->reject('AST depth', $node->span());
        }

        $this->depths[$node] = $depth;

        return $depth;
    }

    private function reject(string $resource, Span $span): never
    {
        $this->bag->resourceLimit('Resource limit exceeded: ' . $resource, $span);

        throw ResourceExhausted::abort();
    }
}
