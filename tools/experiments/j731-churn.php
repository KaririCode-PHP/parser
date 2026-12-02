<?php

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/j73-extension.php';

use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Lexer\PhpLexer;

if (!extension_loaded('kc_lexer_research')) {
    throw new RuntimeException('Extension required');
}

$lexer = new PhpLexer();
$fixtures = [
    '<?php $a = 1; $b ??= 2; function test(int $x): int { return $x + 1; }',
    "<?PHP\r\n/* comment */\n\$x = 'hello';\n\$y = 0xCAFE;",
    '<?php' . str_repeat(' ', 65530),
    '<?php ' . str_repeat(';', 16381),
];
$expected = [];
foreach ($fixtures as $source) {
    $bag = new DiagnosticBag();
    $tokens = iterator_to_array($lexer->tokens($source, $bag), false);
    if (!$bag->isEmpty()) {
        throw new RuntimeException('Invalid fixture');
    }
    $expected[] = hash('sha256', serialize($tokens));
}
unset($tokens);
$invalid = ['<?php /* incomplete', '<?php' . str_repeat(' ', 65531), '<?php ' . str_repeat(';', 16383), '<?php $x = <<<END' . "\n"];
$kinds = TokenKind::cases();
$wrong = $kinds;
$wrong[0] = new stdClass();
$reversed = array_reverse($kinds);
for ($i = 0; $i < 200; ++$i) {
    foreach ($fixtures as $j => $source) {
        if ($j >= 2 && $i >= 24) {
            continue;
        }
        $tokens = J73ExtensionLexer::collect($source);
        if ($tokens === null || hash('sha256', serialize($tokens)) !== $expected[$j]) {
            throw new RuntimeException('Churn identity mismatch');
        }
        unset($tokens);
    }
    foreach ($invalid as $source) {
        if (J73ExtensionLexer::collect($source) !== null) {
            throw new RuntimeException('Refusal mismatch');
        }
    }
    if (kc_research_collect('<?php', 16384, []) !== null || kc_research_collect('<?php', 16384, $reversed) !== null) {
        throw new RuntimeException('Enum table mismatch admitted');
    }
    if (kc_research_collect('<?php 1;', 16384, $wrong) !== null) {
        throw new RuntimeException('Wrong used enum object admitted');
    }
    gc_collect_cycles();
}
echo "Ownership churn: 448 admitted streams, 800 refusals, 600 invalid kind tables passed\n";
