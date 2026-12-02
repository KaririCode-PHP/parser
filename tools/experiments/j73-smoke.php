<?php

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/j73-extension.php';

use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Lexer\PhpLexer;

foreach (['<?php', '<?php $a ??= 1;', "<?PHP\r\n/* abc */\n\$x='a';", '<?php ' . str_repeat(';', 16381), '<?php' . str_repeat(' ', 65530)] as $source) {
    $bag = new DiagnosticBag();
    $expected = iterator_to_array((new PhpLexer())->tokens($source, $bag), false);
    $actual = J73ExtensionLexer::collect($source);
    if (!$bag->isEmpty() || $actual === null || serialize($actual) !== serialize($expected)) {
        throw new RuntimeException('Extension smoke identity mismatch');
    }
}
foreach (['<?php /* incomplete', '<?php' . str_repeat(' ', 65531), '<?php ' . str_repeat(';', 16383)] as $source) {
    if (J73ExtensionLexer::collect($source) !== null) {
        throw new RuntimeException('Extension refusal mismatch');
    }
}
if (kc_research_collect('<?php $a;', 16384, []) !== null || J73ExtensionLexer::collect('<?php $a;', 1) !== null) {
    throw new RuntimeException('Invalid arguments admitted');
}
echo "Zend extension smoke passed\n";
