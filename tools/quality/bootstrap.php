<?php

declare(strict_types=1);

// ── Quality tooling bootstrap ────────────────────────────────────────
//
// Shared by the corpus scripts. The corpus is every *.php file under the
// given root (default: this package's vendor/), excluding test/fixture
// directories and files larger than 60 KB. Deterministic order.

require \dirname(__DIR__, 2) . '/vendor/autoload.php';

/** @return list<string> */
function corpus(?string $root = null): array
{
    $root ??= \dirname(__DIR__, 2) . '/vendor';
    $files = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
        $path = $f->getPathname();

        if ($f->getExtension() === 'php' && $f->getSize() < 61_440 && preg_match('#/(tests?|fixtures?)/#i', $path) !== 1 && !str_contains($path, '/kariricode/')) {
            $files[] = $path;
        }
    }

    sort($files);

    return $files;
}

function nikic(): PhpParser\Parser
{
    return (new PhpParser\ParserFactory())->createForNewestSupportedVersion();
}

/** Bridge only the documented ADR-024 benchmark entry-point moves, outside timing. */
function benchmarkApi(string ...$classes): void
{
    $moves = [
        KaririCode\Parser\Core\Parser\PhpParser::class => KaririCode\Parser\Parser\PhpParser::class,
        KaririCode\Parser\Core\Semantic\NameBinder::class => KaririCode\Parser\Semantic\NameBinder::class,
        KaririCode\Parser\Core\Semantic\PhpTypeChecker::class => KaririCode\Parser\Semantic\PhpTypeChecker::class,
    ];
    foreach ($classes as $current) {
        if (class_exists($current)) {
            continue;
        }
        if (!isset($moves[$current]) || !class_exists($moves[$current]) || !class_alias($moves[$current], $current)) {
            throw new RuntimeException('Missing benchmark API: ' . $current);
        }
    }
}
