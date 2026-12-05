<?php

declare(strict_types=1);

// Strategy 1: let the engine tokenize. Compares KaririCode Parser's PHP
// lexer (PhpLexer) with PhpToken::tokenize() and with the column projection
// (NativeTokenStream) on the same file.
// Usage: php 07-engine-tokenizer.php /path/to/parser [file.php]
require __DIR__ . '/bench.php';

$root = $argv[1] ?? die("pass the KaririCode Parser directory\n");
require $root . '/vendor/autoload.php';

use KaririCode\Parser\Lexer\NativeTokenStream;
use KaririCode\Parser\Lexer\PhpLexer;

$file   = $argv[2] ?? $root . '/src/Parser/Pratt/ExpressionParser.php';
$source = file_get_contents($file);
if (strlen($source) > 65536) { fwrite(STDERR, "the indexed path covers up to 64 KiB\n"); }
$lexer  = new PhpLexer();
$stream = new NativeTokenStream();
$count  = count(PhpToken::tokenize($source));

environment();
printf("%s: %d bytes, %d engine tokens\n\n", basename($file), strlen($source), $count);
compare([
    'PhpLexer (PHP, Token objects)' => static function () use ($lexer, $source): void { foreach ($lexer->tokens($source) as $t) {} },
    'PhpToken::tokenize (C)' => static function () use ($source): void { PhpToken::tokenize($source); },
    'NativeTokenStream::columns' => static function () use ($stream, $source): void { $stream->columns($source); },
], operationsPerCall: $count);
