<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;

$root = $argv[1] ?? 'src';
$hash = hash_init('sha256');
$files = corpus($root);
$parser = new PhpParser();
foreach ($files as $file) {
    $source = file_get_contents($file);
    if ($source === false) {
        throw new RuntimeException('Unreadable corpus file');
    }
    $bag = new DiagnosticBag();
    hash_update($hash, serialize([$file, hash('sha256', $source)]));
    foreach ((new PhpLexer())->tokens($source, $bag) as $token) {
        hash_update($hash, serialize($token));
    }
    hash_update($hash, serialize($bag->all()));
    $result = $parser->parse($source, new ParseConfig(bind: false, typeCheck: false));
    hash_update($hash, serialize([$result->ast, $result->diagnostics->all()]));
}
echo json_encode(['files' => count($files), 'digest' => hash_final($hash)], JSON_THROW_ON_ERROR), PHP_EOL;
