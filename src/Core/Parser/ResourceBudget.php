<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Parser;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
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
 * ```php
 * use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
 * use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
 * use KaririCode\Parser\Core\Parser\ResourceBudget;
 * use KaririCode\Parser\Core\Parser\ResourceExhausted;
 * use KaririCode\Parser\ValueObject\ResourceLimits;
 *
 * $bag = new DiagnosticBag();
 * $budget = new ResourceBudget(new ResourceLimits(maxSourceBytes: 16), $bag);
 *
 * try {
 *     $budget->acceptSource('<?php echo "a very long template";');
 * } catch (ResourceExhausted $exception) {
 *     $refused = $exception;
 * }
 *
 * assert(isset($refused));
 * assert($bag->errors()[0]->code === DiagnosticCode::RESOURCE_LIMIT_EXCEEDED);
 * ```
 *
 * References: SPEC-003; ARFA 1.3 P3 and P5: bounded, observable work.
 *
 * @api
 */
final class ResourceBudget
{
    private int $tokenCount = 0;

    private int $nodeCount = 0;

    private int $recursionDepth = 0;

    private readonly ?float $deadlineMs;

    /** @var \WeakMap<Node, int> */
    private \WeakMap $depths;

    public function __construct(
        private readonly ResourceLimits $limits,
        private readonly DiagnosticBag $bag,
    ) {
        /** @var \WeakMap<Node, int> $depths PHP has no syntax for the type arguments of new WeakMap() (E-077). */
        $depths = new \WeakMap();
        $this->depths = $depths;
        $this->deadlineMs = $limits->maxDurationMs === null ? null : self::nowMs() + (float) $limits->maxDurationMs;
    }

    public function acceptSource(string $source): void
    {
        $this->checkpoint(Span::zero());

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
        $this->checkpoint($token->span);

        if ($token->kind !== TokenKind::Eof && ++$this->tokenCount > $this->limits->maxTokens) {
            $this->reject('lexer tokens', $token->span);
        }
    }

    public function checkpoint(Span $span): void
    {
        if ($this->deadlineMs !== null && self::nowMs() >= $this->deadlineMs) {
            $this->reject('execution time', $span);
        }

        $cancel = $this->limits->cancellationProbe;

        if ($cancel !== null && $cancel()) {
            $this->reject('cancelled', $span);
        }
    }

    public function enter(Span $span): void
    {
        $this->checkpoint($span);

        if ($this->recursionDepth >= $this->limits->maxRecursionDepth) {
            $this->reject('parser recursion', $span);
        }

        ++$this->recursionDepth;
    }

    public function leave(): void
    {
        --$this->recursionDepth;
    }

    private static function nowMs(): float
    {
        return hrtime(true) / 1000000;
    }

    public function observe(?Node $node): void
    {
        if ($node !== null) {
            $this->checkpoint($node->span());
            $this->depth($node);
        }
    }

    private function depth(Node $node, int $pathDepth = 1): int
    {
        if ($pathDepth > $this->limits->maxTreeDepth) {
            $this->reject('AST depth', $node->span());
        }

        $cached = $this->depths[$node] ?? null;

        if ($cached !== null) {
            return $cached;
        }

        $this->checkpoint($node->span());

        if (++$this->nodeCount > $this->limits->maxNodes) {
            $this->reject('AST nodes', $node->span());
        }

        $depth = 1;

        foreach ($node->children() as $child) {
            $depth = max($depth, 1 + $this->depth($child, $pathDepth + 1));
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
