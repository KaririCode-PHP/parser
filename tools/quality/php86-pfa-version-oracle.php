<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;

$version = match (intdiv(PHP_VERSION_ID, 100)) {
    804 => PhpVersion::Php84,
    805 => PhpVersion::Php85,
    806 => PhpVersion::Php86,
    default => throw new RuntimeException('Unexpected oracle host'),
};
$cases = ['f(...);', 'f(...,);', 'f(1, ...,);', 'f(?,);', '($o?->child)->f(?);', '($o?->f)(?);'];
$parser = new PhpParser();
$rows = [];
foreach ($cases as $body) {
    $source = '<?php ' . $body;
    $path = tempnam(sys_get_temp_dir(), 'pfa-version-');
    if ($path === false) {
        throw new RuntimeException('Cannot create fixture');
    }
    try {
        if (file_put_contents($path, $source) !== strlen($source)) {
            throw new RuntimeException('Cannot write fixture');
        }
        $output = [];
        $status = -1;
        exec(escapeshellarg(PHP_BINARY) . ' -n -l ' . escapeshellarg($path) . ' 2>&1', $output, $status);
        if (!in_array($status, [0, 255], true)) {
            throw new RuntimeException('Unexpected Zend status: ' . $status);
        }
        $accepted = !$parser->parse($source, new ParseConfig(targetVersion: $version))->hasErrors();
        $rows[] = ['case' => $body, 'zend' => $status === 0, 'parser' => $accepted, 'output' => implode("\n", $output)];
    } finally {
        unlink($path);
    }
}
$errors = count(array_filter($rows, static fn(array $row): bool => $row['zend'] !== $row['parser']));
echo json_encode(['php' => PHP_VERSION, 'cases' => $rows, 'mismatches' => $errors], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
exit($errors === 0 ? 0 : 1);
