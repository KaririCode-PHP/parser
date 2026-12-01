<?php

declare(strict_types=1);

require_once __DIR__ . '/native-lexer-projection.php';

use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Lexer\PhpLexer;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;

// Diagnostic wire format, not a public ABI. Three unsigned 32-bit little
// endian words: normalized kind index, byte offset, byte length.
// Source is retained once; coordinates are reconstructed in forward order.
const RECORD_BYTES = 12;
const MAX_NATIVE_SOURCE_BYTES = 1_048_576;

/** @return array<string,int> */
function kindIds(): array
{
    static $ids = null;
    if ($ids === null) {
        $ids = [];
        foreach (TokenKind::cases() as $i => $kind) {
            $ids[$kind->name] = $i;
        }
    }

    return $ids;
}

/** @return array{string|null,string|null} */
function normalizedRecords(string $source): array
{
    $size = strlen($source);
    if ($size > MAX_NATIVE_SOURCE_BYTES) {
        return [null, 'source-limit'];
    }
    $raw = PhpToken::tokenize($source);
    $ids = kindIds();
    $buffer = '';
    $offset = 0;
    $count = count($raw);
    for ($i = 0; $i < $count; ++$i) {
        $item = $raw[$i];
        $text = $item->text;
        $length = strlen($text);
        if ($item->pos !== $offset || $length === 0) {
            return [null, 'noncontiguous-native-offset'];
        }
        $offset += $length;
        if (in_array($item->id, [T_COMMENT, T_DOC_COMMENT], true)) {
            if (str_starts_with($text, '/*') && !str_ends_with($text, '*/')) {
                return [null, 'unterminated-comment'];
            }
            continue;
        }
        if ($item->id === T_WHITESPACE) {
            continue;
        }
        $kind = projectedKind($item);
        if ($kind === null) {
            return [null, 'unsupported-' . token_name($item->id) . ':' . ($item->id < 256 ? bin2hex($text) : '')];
        }
        // Native PHP 8.4 splits the later-version pipe operator.
        if ($text === '|' && isset($raw[$i + 1]) && $raw[$i + 1]->text === '>' && $raw[$i + 1]->pos === $offset) {
            $kind = TokenKind::PipeForward;
            ++$length;
            ++$offset;
            ++$i;
        }
        if ($item->id === T_OPEN_TAG) {
            if (strtolower(substr($text, 0, 5)) !== '<?php') {
                return [null, 'short-open-tag'];
            }
            $length = 5;
        }
        if ($item->id === T_DNUMBER && preg_match('/^(?:[0-9][0-9_]*|0[xX][0-9a-fA-F_]+|0[bB][01_]+|0[oO][0-7_]+)$/D', $text) === 1) {
            // The public lexical taxonomy classifies by spelling, not host
            // integer overflow. Runtime integer-to-float conversion is later.
            $kind = TokenKind::LiteralInteger;
        }
        if ($kind === TokenKind::LiteralInteger || $kind === TokenKind::LiteralFloat) {
            // A native split after an incomplete radix/exponent may disagree
            // with the tolerant custom scanner; do not guess.
            $next = $source[$offset] ?? '';
            if ($next !== '' && preg_match('/[a-zA-Z0-9_]/D', $next) === 1) {
                return [null, 'ambiguous-numeric-boundary'];
            }
        }
        $buffer .= pack('V3', $ids[$kind->name], $item->pos, $length);
    }
    if ($offset !== $size) {
        return [null, 'incomplete-native-source'];
    }
    $buffer .= pack('V3', $ids[TokenKind::Eof->name], $size, 0);

    return [$buffer, null];
}

/** @return Generator<int,Token> */
function materializeRecords(string $source, string $buffer): Generator
{
    $kinds = TokenKind::cases();
    $line = 1;
    $column = 0;
    $offset = 0;
    $length = strlen($buffer);
    if ($length === 0 || $length % RECORD_BYTES !== 0) {
        throw new RuntimeException('Invalid record buffer');
    }
    for ($i = 0; $i < $length; $i += RECORD_BYTES) {
        $record = unpack('Vkind/Vstart/Vlength', $buffer, $i);
        if ($record === false || !isset($kinds[$record['kind']]) || $record['start'] < $offset
            || $record['start'] + $record['length'] > strlen($source)) {
            throw new RuntimeException('Invalid record');
        }
        $start = $record['start'];
        if ($start > $offset) {
            [$line, $column] = advanceCoordinates(substr($source, $offset, $start - $offset), $line, $column);
        }
        $text = substr($source, $start, $record['length']);
        [$endLine, $endColumn] = advanceCoordinates($text, $line, $column);
        $offset = $start + $record['length'];
        yield new Token($kinds[$record['kind']], $text, new Span(
            new Position($line, $column, $start),
            new Position($endLine, $endColumn, $offset),
        ));
        $line = $endLine;
        $column = $endColumn;
    }
}

/** @return Generator<int,Token> */
function directNativeTokens(string $source): Generator
{
    $native = PhpToken::tokenize($source);
    $offset = 0;
    $line = 1;
    $column = 0;
    foreach ($native as $raw) {
        if ($raw->pos !== $offset) {
            throw new RuntimeException('noncontiguous-native-offset');
        }
        $text = $raw->text;
        $length = strlen($text);
        [$nextLine, $nextColumn] = advanceCoordinates($text, $line, $column);
        if (!in_array($raw->id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            $kind = projectedKind($raw);
            if ($kind === null) {
                throw new RuntimeException(token_name($raw->id) . ':' . ($raw->id < 256 ? bin2hex($text) : ''));
            }
            if ($raw->id === T_OPEN_TAG && strtolower(substr($text, 0, 5)) !== '<?php') {
                throw new RuntimeException('short-open-tag');
            }
            $lexeme = $raw->id === T_OPEN_TAG ? substr($text, 0, 5) : $text;
            [$endLine, $endColumn] = $raw->id === T_OPEN_TAG
                ? advanceCoordinates($lexeme, $line, $column) : [$nextLine, $nextColumn];
            yield new Token($kind, $lexeme, new Span(
                new Position($line, $column, $offset),
                new Position($endLine, $endColumn, $offset + strlen($lexeme)),
            ));
        }
        $offset += $length;
        $line = $nextLine;
        $column = $nextColumn;
    }
    if ($offset !== strlen($source)) {
        throw new RuntimeException('incomplete-native-source');
    }
    yield new Token(TokenKind::Eof, '', new Span(
        new Position($line, $column, $offset), new Position($line, $column, $offset),
    ));

}

/**
 * Test-only adapter. Membership is established independently by the custom
 * lexer before timing. Never use this oracle-qualified set in production.
 * @return Generator<int,Token>
 */
function experimentalTokens(string $source, ?DiagnosticBag $bag = null): Generator
{
    $mode = $GLOBALS['nativeExperimentMode'] ?? 'baseline';
    $qualified = $GLOBALS['nativeExperimentQualified'] ?? [];
    if ($mode !== 'baseline' && isset($qualified[hash('sha256', $source)])) {
        if ($mode === 'direct') {
            // Oracle-qualified inputs only; never switch scanner after a yield.
            yield from directNativeTokens($source);
            return;
        }
        if ($mode === 'eager') {
            [$tokens, $reason] = projectNative($source);
            if ($tokens !== null) {
                yield from $tokens;
                return;
            }
        } else {
            [$buffer, $reason] = normalizedRecords($source);
            if ($buffer !== null) {
                yield from materializeRecords($source, $buffer);
                return;
            }
        }
    }

    yield from (new PhpLexer())->tokens($source, $bag);
}
