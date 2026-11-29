<?php

declare(strict_types=1);

namespace KaririCode\Parser\Parser;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;

/**
 * Enforces per-parse source and lexer limits and checks the constructed AST
 * iteratively before it can reach semantic passes or the caller.
 *
 * Preconditions: one budget per parse; the source generator ends in EOF.
 *
 * Thread-safety: mutable, local to one parse.
 *
 * Side effects: reports the first exhausted resource to the diagnostic bag.
 *
 * Example:
 *
 *     $budget = new ResourceBudget($limits, $bag);
 *
 * References: SPEC-003; ARFA 1.3 P3 and P5: bounded, observable work.
 */
final class ResourceBudget
{
    private bool $exceeded = false;

    public function __construct(
        private readonly ResourceLimits $limits,
        private readonly DiagnosticBag $bag,
    ) {}

    public function acceptSource(string $source): bool
    {
        if (\strlen($source) > $this->limits->maxSourceBytes) {
            $this->reject('source bytes', Span::zero());
        }

        return !$this->exceeded;
    }

    /**
     * @param \Generator<int, Token, mixed, void> $tokens
     * @return \Generator<int, Token, mixed, void>
     */
    public function tokens(\Generator $tokens): \Generator
    {
        $count = 0;

        foreach ($tokens as $token) {
            if ($token->kind !== TokenKind::Eof && ++$count > $this->limits->maxTokens) {
                $this->reject('lexer tokens', $token->span);
                yield new Token(kind: TokenKind::Eof, lexeme: '', span: new Span($token->span->start, $token->span->start));

                return;
            }

            yield $token;
        }
    }

    public function acceptTree(Node $root): bool
    {
        if ($this->exceeded) {
            return false;
        }

        $count = 0;
        $stack = [[$root, 1]];

        while ($stack !== []) {
            [$node, $depth] = array_pop($stack);

            if (++$count > $this->limits->maxNodes) {
                $this->reject('AST nodes', $node->span());

                return false;
            }

            if ($depth > $this->limits->maxTreeDepth) {
                $this->reject('AST depth', $node->span());

                return false;
            }

            foreach ($node->children() as $child) {
                $stack[] = [$child, $depth + 1];
            }
        }

        return true;
    }

    private function reject(string $resource, Span $span): void
    {
        $this->exceeded = true;
        $this->bag->clearCascade();
        $this->bag->error(code: DiagnosticCode::RESOURCE_LIMIT_EXCEEDED, pass: PassKind::Parse, message: 'Resource limit exceeded: ' . $resource, span: $span);
    }
}
