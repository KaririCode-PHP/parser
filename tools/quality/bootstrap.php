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
