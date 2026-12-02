<?php

declare(strict_types=1);
require __DIR__ . '/../quality/bootstrap.php';

use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Semantic\NameBinder;
use KaririCode\Parser\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\Token;

final class KcTokenDemand
{
    private static bool $active = false;
    private static ?WeakMap $seen = null;
    public static array $counts = [];
    public static array $sites = [];
    public static array $reads = [0, 0];
    public static array $untrackedReads = [0, 0];

    public static function begin(): void
    {
        self::$seen = new WeakMap();
        self::$active = true;
    }

    public static function end(): void
    {
        self::$active = false;
    }

    public static function created(Token $token, string $kind): void
    {
        if (!self::$active) {
            return;
        }
        self::$seen[$token] = 0;
        self::$counts[$kind] ??= [0, 0, 0, 0];
        ++self::$counts[$kind][0];
    }

    public static function read(Token $token, int $field): void
    {
        if (!self::$active) {
            return;
        }
        $index = $field === 1 ? 0 : 1;
        ++self::$reads[$index];
        if (!isset(self::$seen[$token])) {
            ++self::$untrackedReads[$index];
            return;
        }
        $old = self::$seen[$token];
        if (($old & $field) !== 0) {
            return;
        }
        $new = $old | $field;
        $kind = $token->kind->name;
        --self::$counts[$kind][$old];
        ++self::$counts[$kind][$new];
        self::$seen[$token] = $new;
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);
        $frame = $trace[1] ?? [];
        $caller = $trace[2] ?? [];
        $file = $frame['file'] ?? 'unknown';
        $root = dirname(__DIR__, 2) . '/';
        $file = str_starts_with($file, $root) ? substr($file, strlen($root)) : basename($file);
        $site = ($field === 1 ? 'lexeme' : 'span') . '|' . $file . ':' . ($frame['line'] ?? 0)
            . '|' . ($caller['class'] ?? '') . ($caller['type'] ?? '') . ($caller['function'] ?? '');
        self::$sites[$site] = (self::$sites[$site] ?? 0) + 1;
    }
}

$root = $argv[1];
$mode = $argv[2];
$instrumented = $argv[3] === 'instrumented';
if (!in_array($mode, ['syntax', 'semantic86'], true)) {
    throw new InvalidArgumentException('Invalid mode');
}
$parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
$config = new ParseConfig(bind: $mode !== 'syntax', typeCheck: $mode !== 'syntax', targetVersion: $mode === 'syntax' ? PhpVersion::Php85 : PhpVersion::Php86);
$hash = hash_init('sha256');
$manifest = hash_init('sha256');
$files = $bytes = $accepted = 0;
foreach (corpus($root) as $path) {
    $source = file_get_contents($path);
    if ($source === false) {
        throw new RuntimeException('Unreadable source');
    }
    if ($instrumented) {
        KcTokenDemand::begin();
    }
    try {
        $result = $parser->parse($source, $config);
    } finally {
        KcTokenDemand::end();
    }
    hash_update($hash, serialize([$result->ast, $result->diagnostics->all(), $result->diagnostics->isTruncated()]));
    hash_update($manifest, serialize([$path, hash('sha256', $source)]));
    ++$files;
    $bytes += strlen($source);
    $accepted += (int) (!$result->hasErrors() && $result->ast !== null);
    unset($result);
}
if ($files === 0) {
    throw new RuntimeException('Empty corpus');
}
ksort(KcTokenDemand::$counts);
arsort(KcTokenDemand::$sites);
echo json_encode([
    'php' => PHP_VERSION, 'files' => $files, 'bytes' => $bytes, 'accepted' => $accepted,
    'manifest' => hash_final($manifest), 'digest' => hash_final($hash),
    'patterns_by_kind' => KcTokenDemand::$counts, 'first_read_sites' => KcTokenDemand::$sites,
    'reads' => KcTokenDemand::$reads, 'untracked_reads' => KcTokenDemand::$untrackedReads,
], JSON_THROW_ON_ERROR), PHP_EOL;
