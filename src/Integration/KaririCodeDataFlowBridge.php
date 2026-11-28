<?php

declare(strict_types=1);

namespace KaririCode\Parser\Integration;

use KaririCode\Parser\Lexer\PhpLexer;
use KaririCode\Parser\ValueObject\Token;

// ── DataFlow Bridge ──────────────────────────────────────────────────
//
// SPEC-003 §P2. Exposes generator-backed token stream to
// kariricode/data-flow ETL pipelines.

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
