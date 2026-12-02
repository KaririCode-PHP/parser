<?php

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/j72-native.php';

use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Lexer\PhpLexer;

$buffer = FFI::new('uint32_t[2]');
$buffer[0] = 0x01020304;
$buffer[1] = 0x05060708;
$bytes = FFI::string(FFI::cast('char *', FFI::addr($buffer[0])), 8);
if (unpack('V2', $bytes) !== [1 => 0x01020304, 2 => 0x05060708]) {
    throw new RuntimeException('FFI buffer address regression');
}
foreach (['<?php', '<?php $x = 42;', '<?php $a ??= 1;', "<?PHP\n/* abc */\n\$a = 'test';"] as $source) {
    $bag = new DiagnosticBag();
    $expected = iterator_to_array((new PhpLexer())->tokens($source, $bag), false);
    $actual = J72NativeLexer::collect($source);
    if (!$bag->isEmpty() || $actual === null || serialize($actual) !== serialize($expected)) {
        throw new RuntimeException('FFI smoke token identity mismatch');
    }
}
if (J72NativeLexer::collect('<?php /* unclosed') !== null || J72NativeLexer::collect('<?php $x=1;', 1) !== null) {
    throw new RuntimeException('FFI transactional decline regression');
}
echo "FFI address, native token identity and decline smoke passed\n";
