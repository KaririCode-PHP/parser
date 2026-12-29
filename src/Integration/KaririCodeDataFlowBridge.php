<?php

declare(strict_types=1);

namespace KaririCode\Parser\Integration;

use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\ValueObject\Token;

/**
 * Exposes the lexer's token stream as a generator, one token at a time and
 * none kept, for streaming pipelines such as kariricode/dataflow; the
 * stream ends before Eof.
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
 * ```php
 * use KaririCode\Parser\Integration\KaririCodeDataFlowBridge;
 *
 * $counts = [];
 * foreach ((new KaririCodeDataFlowBridge())->streamTokens('<?php $a + $b;') as $token) {
 *     $counts[$token->kind->name] = ($counts[$token->kind->name] ?? 0) + 1;
 * }
 *
 * assert($counts['Variable'] === 2 && !isset($counts['Eof']));
 * ```
 *
 * References: SPEC-003 §P2. ARFA 1.3 P2: streamed, not materialised.
 *
 * @experimental
 */
final class KaririCodeDataFlowBridge
{
    /** @return \Generator<int, Token, mixed, void> */
    public function streamTokens(string $source): \Generator
    {
        foreach ((new PhpLexer())->tokens($source) as $token) {
            if ($token->kind === TokenKind::Eof) {
                return;
            }

            yield $token;
        }
    }
}
