<?php

declare(strict_types=1);

require __DIR__ . '/../quality/bootstrap.php';

use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Lexer\PhpLexer;

$mode = $argv[1] ?? '';
$root = $argv[2] ?? '';
if ($mode === 'identity') {
    $hash = hash_init('sha256');
    $count = 0;
    foreach (corpus($root) as $path) {
        $source = file_get_contents($path);
        if ($source === false) {
            throw new RuntimeException('Unreadable corpus');
        }
        $bag = new DiagnosticBag();
        $tokens = iterator_to_array((new PhpLexer())->tokens($source, $bag), false);
        hash_update($hash, serialize([$path, hash('sha256', $source), $tokens, $bag->all(), $bag->isTruncated()]));
        ++$count;
    }
    if ($count === 0) {
        throw new RuntimeException('Empty identity corpus');
    }
    echo json_encode(['files' => $count, 'digest' => hash_final($hash)], JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}
if ($mode !== 'select') {
    throw new InvalidArgumentException('Expected select or identity');
}
$destination = $argv[3] ?? '';
$packages = ['console', 'var-dumper', 'yaml'];
$records = [];
$totals = ['all' => ['files' => 0, 'bytes' => 0, 'opaque_bytes' => 0], 'rich' => ['files' => 0, 'bytes' => 0, 'opaque_bytes' => 0]];
foreach ($packages as $package) {
    $directory = $root . '/symfony/' . $package;
    foreach (corpus($directory) as $path) {
        $source = file_get_contents($path);
        if ($source === false) {
            throw new RuntimeException('Unreadable source');
        }
        $bytes = strlen($source);
        $opaque = 0;
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                $opaque += strlen($token[1]);
            }
        }
        // Selection depends only on input, never on timing or parser acceptance.
        $rich = $bytes >= 512 && 100 * $opaque >= 30 * $bytes;
        $id = $package . '/' . substr($path, strlen($directory) + 1);
        $records[] = ['id' => $id, 'sha256' => hash('sha256', $source), 'bytes' => $bytes, 'opaque_bytes' => $opaque, 'rich' => $rich];
        foreach ($rich ? ['all', 'rich'] : ['all'] as $cohort) {
            $target = $destination . '/' . $cohort . '/' . $id;
            if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0777, true)) {
                throw new RuntimeException('Cannot create frozen cohort');
            }
            if (file_put_contents($target, $source) !== $bytes) {
                throw new RuntimeException('Cannot freeze source');
            }
            ++$totals[$cohort]['files'];
            $totals[$cohort]['bytes'] += $bytes;
            $totals[$cohort]['opaque_bytes'] += $opaque;
        }
    }
}
if ($totals['rich']['files'] < 12 || $totals['rich']['bytes'] < 32768) {
    throw new RuntimeException('Insufficient real segment-rich cohort; do not lower selection thresholds');
}
echo json_encode(['packages' => $packages, 'criterion' => '512+ bytes, >=30% opaque token bytes', 'cohorts' => $totals, 'manifest' => $records], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
