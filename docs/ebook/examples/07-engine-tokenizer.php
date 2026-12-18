<?php

declare(strict_types=1);

// Strategy 1 (fixed for Edition 1.0): let the engine tokenize. Compares
// KaririCode Parser's custom PHP lexer (PhpLexer) with PhpToken::tokenize()
// and with columnar projection (NativeTokenStream::columns()) on a real file
// strictly within the 64 KiB indexed threshold.
// Usage: php 07-engine-tokenizer.php /path/to/parser [file.php]
require __DIR__ . '/bench.php';

$root = (array_values(array_filter(array_slice($argv, 1), static fn(string $a): bool => !str_starts_with($a, '--')))[0] ?? dirname(__DIR__, 3));
if (!is_file($root . '/vendor/autoload.php')) {
    fwrite(STDERR, "Pass the KaririCode Parser repository directory as argument 1.\n");
    exit(1);
}
require $root . '/vendor/autoload.php';

use KaririCode\Parser\Core\Lexer\NativeTokenStream;
use KaririCode\Parser\Core\Lexer\PhpLexer;

// TokenCursor.php (~30 KiB) stays cleanly inside the 64 KiB indexed limit.
// (Edition 0.3 defaulted to ExpressionParser.php, which later grew past 64 KiB!)
$args = array_values(array_filter(array_slice($argv, 1), static fn(string $a): bool => !str_starts_with($a, '--')));
$file   = $args[1] ?? $root . '/src/Core/Token/TokenCursor.php';
$source = file_get_contents($file);
if ($source === false || strlen($source) > 65_536) {
    throw new RuntimeException('Unreadable or oversized source');
}
$lexer  = new PhpLexer();
$stream = new NativeTokenStream();
$cols   = $stream->columns($source);

if ($cols === null) {
    fwrite(STDERR, sprintf("Error: %s (%d bytes) was declined by NativeTokenStream::columns().\n", $file, strlen($source)));
    exit(1);
}

if (count($cols[0]) > 16_384) {
    throw new RuntimeException('Projection exceeds parser indexed token limit');
}
$rows = [];
foreach ($lexer->tokens($source) as $token) {
    $rows[] = [$token->kind, $token->lexeme, $token->span->startOffset];
}
$projected = [];
foreach ($cols[0] as $i => $kind) {
    $projected[] = [$kind, $cols[1][$i], $cols[2][$i]];
}
checkEqual($projected, $rows, 'projected token kinds, lexemes and offsets');
$count = count(PhpToken::tokenize($source));

// Raw native tokens and normalized parser tokens are different workloads; not AST parsing.
environment();
printf("%s: %d bytes, %d engine tokens, %d projected parser tokens\n\n", basename($file), strlen($source), $count, count($cols[0]));
compare([
    'PhpLexer (PHP, Token objects)' => static function () use ($lexer, $source): void {
        foreach ($lexer->tokens($source) as $t) {
        }
    },
    'PhpToken::tokenize (C)' => static function () use ($source): void {
        PhpToken::tokenize($source);
    },
    'NativeTokenStream::columns' => static function () use ($stream, $source): void {
        $stream->columns($source);
    },
], operationsPerCall: 1);
