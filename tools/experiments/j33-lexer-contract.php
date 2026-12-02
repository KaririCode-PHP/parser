<?php

declare(strict_types=1);

require __DIR__ . '/../quality/bootstrap.php';

use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Lexer\PhpLexer;
use KaririCode\Parser\Parser\ResourceBudget;
use KaririCode\Parser\Parser\ResourceExhausted;
use KaririCode\Parser\ValueObject\ResourceLimits;

$fixtures = [
    '',
    "html\r\n<?= 1 ?>\r\nhtml",
    "<?php // comment\rnot newline ?> html\n",
    "<?php # x?x??>html",
    "<?php /* a\r\nb\nc */\n\$x = 'a\\'b';",
    "<?php /* unclosed\r\n",
    "<?php \"a\\\nb\"; 'a\\\r\nb'; \x60a\\\nb\x60;",
    "<?php 'unterminated\\",
    "<?php \"\x00\xff\x80\n\";",
    "<?php /* \x00\xff */ // \x00\r\n",
    "<?php yield /* a\nb */ from \$x;",
    "<?php yield /* broken",
    "<?php <<<TXT\nhello\nTXT;\n",
    str_repeat("<p>template</p>\r\n", 3000) . '<?php 1;',
    '<?php /*' . str_repeat("doc line\n", 5000) . '*/ 1;',
    '<?php // ' . str_repeat('x', 60000) . "\n1;",
    "<?php '" . str_repeat("a\\'b\n", 10000) . "';",
];
mt_srand(33912);
$atoms = ['a', ' ', "'", '"', "\x60", '\\', "\r", "\n", "\x00", "\xff", '?', '>', '<', '/', '*', '#', '$', 'é'];
for ($i = 0; $i < 1024; ++$i) {
    $source = ['<?php ', "<?php '", '<?php /*', '<?php //', 'html '][$i % 5];
    for ($j = 0, $n = mt_rand(0, 256); $j < $n; ++$j) {
        $source .= $atoms[mt_rand(0, count($atoms) - 1)];
    }
    $fixtures[] = $source;
}
$hash = hash_init('sha256');
$cases = 0;
foreach ($fixtures as $source) {
    foreach ([false, true] as $fragment) {
        foreach ([0, 1, 3, 20] as $stop) {
            $bag = new DiagnosticBag();
            $checks = 0;
            $budget = $stop === 0 ? null : new ResourceBudget(new ResourceLimits(isCancelled: static function () use (&$checks, $stop): bool {
                return ++$checks >= $stop;
            }), $bag);
            $lexer = new PhpLexer();
            // Fragment without a budget is checked separately; budgeted source
            // uses the same original checkpoint contract.
            if ($fragment && $budget !== null) {
                continue;
            }
            $tokens = [];
            $aborted = false;
            try {
                $stream = $fragment ? $lexer->fragment($source, min(3, strlen($source)), $bag) : $lexer->tokens($source, $bag, $budget);
                foreach ($stream as $token) {
                    $tokens[] = $token;
                }
            } catch (ResourceExhausted) {
                $aborted = true;
            }
            hash_update($hash, serialize([$tokens, $bag->all(), $bag->isTruncated(), $checks, $aborted]));
            ++$cases;
        }
    }
}
echo json_encode(['cases' => $cases, 'digest' => hash_final($hash)], JSON_THROW_ON_ERROR), PHP_EOL;
