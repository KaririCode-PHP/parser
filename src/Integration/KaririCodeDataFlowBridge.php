<?php

declare(strict_types=1);

namespace KaririCode\Parser\Integration;

use KaririCode\Parser\Lexer\PhpLexer;
use KaririCode\Parser\ValueObject\Token;

/**
 * Exposes the lexer's token stream as a generator, one token at a time,
 * for streaming pipelines such as kariricode/dataflow.
 *
 * Preconditions: none on the source; lexical errors are dropped, since the
 * stream carries tokens only.
 *
 * Thread-safety: each call lexes with a lexer of its own.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     foreach ((new KaririCodeDataFlowBridge())->streamTokens($source) as $token) {
 *         $counts[$token->kind->name] = ($counts[$token->kind->name] ?? 0) + 1;
 *     }
 *
 * References: SPEC-003 §P2. ARFA 1.3 P2: streamed, not materialised.
 */
final class KaririCodeDataFlowBridge
{
    /** @return \Generator<Token> */
    public function streamTokens(string $source): \Generator
    {
        $lexer  = new PhpLexer();
        $cursor = $lexer->stream($source);

        while (!$cursor->isAtEnd()) {
            yield $cursor->consume();
        }
    }
}
