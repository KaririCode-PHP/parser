<?php

declare(strict_types=1);

require __DIR__ . '/../quality/bootstrap.php';

use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Lexer\PhpLexer;
use KaririCode\Parser\Token\TokenCursor;

$fixtures = [
    '', '<?php 1;', '<?php f(?, ...);', "<?php \x01\xff; 'broken", '<?php /* unclosed',
    "<?php // x?>\r\nhtml<?= 'é😀' ?>", "<?php\n\$x=\"hello \$name\";",
    "<?php \$a = <<<TXT\nhello\nTXT;\n", '<?php ' . str_repeat(';', 17000),
    '<?php /*' . str_repeat('x', 65536) . '*/ 1;',
];
mt_srand(42297);
$atoms = ['x', '$a', '1', "'", '"', '\\', "\n", "\r", '?', '>', '#', '[', ']', '/*', '*/', 'é', "\x00", ';', '(', ')'];
for ($i = 0; $i < 512; ++$i) {
    $source = '<?php ';
    for ($j = 0, $n = mt_rand(1, 80); $j < $n; ++$j) {
        $source .= $atoms[mt_rand(0, count($atoms) - 1)];
    }
    $fixtures[] = $source;
}
$ops = 0;
foreach ($fixtures as $source) {
    $lexer = new PhpLexer();
    $a = new DiagnosticBag();
    $b = new DiagnosticBag();
    $tokens = iterator_to_array($lexer->tokens($source, $a), false);
    $records = method_exists($lexer, 'compactTokens')
        ? iterator_to_array($lexer->compactTokens($source, $b), false)
        : iterator_to_array($lexer->tokens($source, $b), false);
    if (serialize([$a->all(), $a->isTruncated()]) !== serialize([$b->all(), $b->isTruncated()]) || count($tokens) !== count($records)) {
        throw new RuntimeException('Lexical diagnostics/length mismatch');
    }
    // Same lexer after compact completion must still expose the public Token stream.
    if (serialize($tokens) !== serialize(iterator_to_array($lexer->tokens($source), false))) {
        throw new RuntimeException('Public lexer stream changed');
    }
    foreach ([false, true] as $retain) {
        $x = TokenCursor::fromTokens($tokens, retainHistory: $retain);
        $y = TokenCursor::fromTokens($records, retainHistory: $retain);
        for ($i = 0, $n = count($tokens); $i < $n; ++$i) {
            $mx = $x->mark();
            $my = $y->mark();
            if ($x->peek(2)->kind !== $y->peekKind(2) || $x->current()->kind !== $y->peekKind()) {
                throw new RuntimeException('Kind lookahead mismatch');
            }
            $expected = $x->consume();
            $y->skip();
            if (serialize($expected) !== serialize($y->previous()) || $x->previous()->kind !== $y->previousKind()) {
                throw new RuntimeException('Skipped token materialization mismatch');
            }
            $x->restore($mx);
            $y->restore($my);
            $actual = $y->current();
            if (serialize($x->current()) !== serialize($actual) || $actual !== $y->peek()) {
                throw new RuntimeException('Restored token or identity mismatch');
            }
            $kind = $expected->kind;
            if (($x->match($kind) !== null) !== $y->matchKind($kind) || $x->bufferedCount() !== $y->bufferedCount() || $x->position() !== $y->position()) {
                throw new RuntimeException('Cursor advancement mismatch');
            }
            ++$ops;
        }
        if ($x->current()->kind !== TokenKind::Eof || $y->peekKind() !== TokenKind::Eof) {
            throw new RuntimeException('EOF mismatch');
        }
    }
}
echo json_encode(['fixtures' => count($fixtures), 'operations' => $ops], JSON_THROW_ON_ERROR), PHP_EOL;
