<?php

declare(strict_types=1);

require __DIR__ . '/../quality/bootstrap.php';

use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Lexer\NativeRunMap;
use KaririCode\Parser\Lexer\PhpLexer;

$fixtures = [
    '<?php 1; 1.2; .5; 1e+; 1e-123; 0x; 0b; 0o; 12_3; 1e_2;',
    "<?php \t\r\n\$x = 1;\r\n",
    '<?php ' . str_repeat('9', 256) . ';',
    '<?php ' . str_repeat('_', 511) . ';',
    '<?php ' . str_repeat(" \t\r\n", 1000) . '1;',
    "<?php \x00\x01\xff 12; ?>\r\nhtml",
    "<?php \$x = '123 456'; // 123\n 12;",
    "<?php\n\$x = <<<TXT\n123\nTXT;\n",
];
mt_srand(83119);
for ($i = 0; $i < 512; ++$i) {
    $source = '<?php ';
    for ($j = 0, $n = mt_rand(1, 80); $j < $n; ++$j) {
        $source .= chr(mt_rand(0, 255));
    }
    $fixtures[] = $source;
}
$hash = hash_init('sha256');
$maps = 0;
foreach ($fixtures as $source) {
    if (getenv('KC_RUNS_VERIFY_MAP') === '1') {
        $map = NativeRunMap::build($source);
        if ($map === null || strlen($map) !== strlen($source)) {
            throw new RuntimeException('Native map missing');
        }
        for ($i = 0, $n = strlen($source); $i < $n; ++$i) {
            $c = $source[$i];
            $mask = str_contains(" \t\r\n", $c) ? " \t\r\n" : (str_contains('0123456789_', $c) ? '0123456789_' : '');
            $expected = $mask === '' ? 0 : min(255, strspn($source, $mask, $i));
            if (ord($map[$i]) !== $expected) {
                throw new RuntimeException('Native run mismatch');
            }
            ++$maps;
        }
    }
    $bag = new DiagnosticBag();
    $tokens = iterator_to_array((new PhpLexer())->tokens($source, $bag), false);
    hash_update($hash, serialize([$tokens, $bag->all(), $bag->isTruncated()]));
}
if ($maps > 0) {
    fwrite(STDERR, 'Verified map bytes: ' . $maps . PHP_EOL);
}
echo hash_final($hash), PHP_EOL;
