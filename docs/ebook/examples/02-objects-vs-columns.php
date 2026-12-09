<?php

declare(strict_types=1);

// Strategy 2: columns instead of objects. A token as an object carries a
// Span and two Positions (four allocations); as columns it is four values
// appended to packed arrays.
require __DIR__ . '/bench.php';

final readonly class Position { public function __construct(public int $line, public int $column, public int $offset) {} }
final readonly class Span { public function __construct(public Position $start, public Position $end) {} }
final readonly class Token { public function __construct(public int $kind, public string $lexeme, public Span $span) {} }

// Harness switches are not positional source paths; preserve a supplied file
// when the same script is invoked by an isolated worker.
$args = array_values(array_filter(array_slice($argv, 1), static fn(string $arg): bool => !str_starts_with($arg, '--')));
$path = $args[0] ?? __FILE__;
$source = file_get_contents($path);
if ($source === false) {
    throw new RuntimeException("Cannot read source file: $path");
}
$native = PhpToken::tokenize($source);

environment();
printf("%d engine tokens\n\n", count($native));
compare([
    'objects (Token + Span + 2 Position)' => static function () use ($native): void {
        $tokens = [];
        foreach ($native as $t) {
            if ($t->id === T_WHITESPACE) { continue; }
            $len = strlen($t->text);
            $tokens[] = new Token($t->id, $t->text, new Span(new Position($t->line, 0, $t->pos), new Position($t->line, $len, $t->pos + $len)));
        }
    },
    'columns (kinds, lexemes, offsets, lines)' => static function () use ($native): void {
        $kinds = $lexemes = $offsets = $lines = [];
        foreach ($native as $t) {
            if ($t->id === T_WHITESPACE) { continue; }
            $kinds[]   = $t->id;
            $lexemes[] = $t->text;
            $offsets[] = $t->pos;
            $lines[]   = $t->line;
        }
    },
], operationsPerCall: count($native));
