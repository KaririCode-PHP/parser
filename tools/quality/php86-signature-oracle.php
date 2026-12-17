<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;

if (PHP_VERSION_ID < 80600 || PHP_VERSION_ID >= 80700) {
    throw new RuntimeException('Requires Zend PHP 8.6');
}
$cases = require dirname(__DIR__, 2) . '/tests/Fixture/php86-signature-cases.php';
$parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
$rows = [];
foreach ($cases as $id => [$body, $expected]) {
    $source = '<?php ' . $body;
    $path = tempnam(sys_get_temp_dir(), 'pfa-signature-');
    if ($path === false) {
        throw new RuntimeException('Unable to create fixed fixture');
    }
    try {
        if (file_put_contents($path, $source) !== strlen($source)) {
            throw new RuntimeException('Unable to write fixture');
        }
        $output = [];
        $status = -1;
        exec(escapeshellarg(PHP_BINARY) . ' -n ' . escapeshellarg($path) . ' 2>&1', $output, $status);
        if (!in_array($status, [0, 255], true)) {
            throw new RuntimeException('Unexpected Zend status ' . $status);
        }
        $result = $parser->parse($source, new ParseConfig(targetVersion: PhpVersion::Php86));
        $warnings = array_filter($result->diagnostics->all(), static fn($d): bool => $d->code === DiagnosticCode::TYPE_MISMATCH && str_starts_with($d->message, 'Partial application of '));
        $rows[] = ['id' => $id, 'expected_runtime_error' => $expected, 'zend_runtime_error' => $status === 255, 'parser_warning' => $warnings !== [], 'parser_errors' => $result->hasErrors(), 'output' => implode("\n", $output)];
    } finally {
        unlink($path);
    }
}
$failures = array_filter($rows, static fn(array $r): bool => $r['expected_runtime_error'] !== $r['zend_runtime_error'] || $r['expected_runtime_error'] !== $r['parser_warning'] || $r['parser_errors']);
echo json_encode(['php' => PHP_VERSION, 'cases' => $rows, 'mismatches' => count($failures)], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
exit($failures === [] ? 0 : 1);
