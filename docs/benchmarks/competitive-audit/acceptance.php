<?php

declare(strict_types=1);

require getcwd() . '/tools/quality/bootstrap.php';

use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;

[$script, $engine, $root] = $argv;
$target = $argv[3] ?? '8.6';
if ($engine === 'tolerant') {
    require getenv('TOLERANT_AUTOLOAD');
}
$parser = match ($engine) {
    'kariricode' => new PhpParser(),
    'nikic' => nikic(),
    'tolerant' => new Microsoft\PhpParser\Parser(),
};
$config = new ParseConfig(bind: false, typeCheck: false, targetVersion: match ($target) {
    '8.4' => PhpVersion::Php84,
    '8.5' => PhpVersion::Php85,
    '8.6' => PhpVersion::Php86,
});
$files = [];
foreach (corpus($root) as $file) {
    $source = file_get_contents($file);
    if ($source === false) {
        throw new RuntimeException("Cannot read {$file}");
    }
    if ($parser instanceof PhpParser) {
        $result = $parser->parse($source, $config);
        $row = ['ast' => $result->ast !== null, 'accepted' => !$result->hasErrors() && $result->ast !== null,
            'diagnostics' => array_map(static fn($d) => $d->code, $result->diagnostics->all())];
    } elseif ($parser instanceof Microsoft\PhpParser\Parser) {
        $tree = $parser->parseSourceFile($source);
        $diagnostics = Microsoft\PhpParser\DiagnosticsProvider::getDiagnostics($tree);
        $row = ['ast' => true, 'accepted' => $diagnostics === [],
            'diagnostics' => array_map(static fn($d) => $d->message, $diagnostics)];
    } else {
        try {
            $tree = $parser->parse($source);
            $row = ['ast' => $tree !== null, 'accepted' => $tree !== null, 'diagnostics' => []];
        } catch (\PhpParser\Error $error) {
            $row = ['ast' => false, 'accepted' => false, 'diagnostics' => [$error->getMessage()]];
        }
    }
    $files[substr($file, strlen(rtrim($root, '/')) + 1)] = $row + ['sha256' => hash('sha256', $source)];
}
echo json_encode([
    'engine' => $engine, 'build' => PHP_VERSION, 'target' => $engine === 'kariricode' ? $target : null,
    'files' => $files,
    'acceptance_digest' => hash('sha256', json_encode(array_column($files, 'accepted'), JSON_THROW_ON_ERROR)),
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
