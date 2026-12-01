<?php

declare(strict_types=1);

require __DIR__ . '/../quality/bootstrap.php';

use KaririCode\Parser\Lexer\PhpLexer;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;

/** Experimental offset-only representation; not used by the parser. */
final class LineIndex
{
    private array $starts = [0];

    public function __construct(string $source)
    {
        $offset = 0;
        while (($newline = strpos($source, "\n", $offset)) !== false) {
            $offset = $newline + 1;
            $this->starts[] = $offset;
        }
    }

    public function position(int $offset): Position
    {
        $low = 0;
        $high = count($this->starts);
        while ($low + 1 < $high) {
            $middle = intdiv($low + $high, 2);
            if ($this->starts[$middle] <= $offset) {
                $low = $middle;
            } else {
                $high = $middle;
            }
        }

        return new Position($low + 1, $offset - $this->starts[$low], $offset);
    }
}

function eager(array $row): Span
{
    return new Span(new Position($row[0], $row[1], $row[2]), new Position($row[3], $row[4], $row[5]));
}

function resolve(LineIndex $index, array $row): Span
{
    return new Span($index->position($row[2]), $index->position($row[5]));
}

function build(string $source, array $rows, string $mode): array
{
    $result = [];
    if ($mode === 'eager') {
        foreach ($rows as $row) {
            $result[] = eager($row);
        }

        return $result;
    }

    $index = new LineIndex($source);
    foreach ($rows as $key => $row) {
        if ($mode === 'lazy-full' || $key % 10 === 0) {
            $result[$key] = resolve($index, $row);
        }
    }

    return $result;
}

$root = $argv[1] ?? 'src';
$mode = $argv[2] ?? 'identity';
if (!in_array($mode, ['identity', 'eager', 'lazy-full', 'lazy-sparse'], true)) {
    throw new InvalidArgumentException('Invalid mode');
}
$sources = [];
$manifest = [];
foreach (corpus($root) as $file) {
    $source = file_get_contents($file);
    if ($source === false) {
        throw new RuntimeException('Unreadable file');
    }
    $sources[$file] = $source;
    $manifest[] = [$file, hash('sha256', $source)];
}
if ($sources === []) {
    throw new RuntimeException('Empty corpus');
}
$sources += [
    'fixture-crlf' => "html\r\n<?php \r\n\$x = 'é😀';\r\n?>\r\n",
    'fixture-comments' => "<?php /* a\nb */ \$a = 1; // x\n",
    'fixture-mixed' => "<?php echo 1; ?>\ntext\n<?= 2 ?>",
    'fixture-invalid' => "<?php \$x = ; \x01 /* unterminated\n",
    'fixture-eof' => "<?php\n\n",
    'fixture-empty' => '',
    'fixture-bare-cr' => "<?php \$x = 1;\r\$y = 2;",
];
$inputs = [];
$hash = hash_init('sha256');
$spans = 0;
foreach ($sources as $name => $source) {
    $index = new LineIndex($source);
    $rows = [];
    foreach ((new PhpLexer())->tokens($source) as $token) {
        $a = $token->span->start;
        $b = $token->span->end;
        $row = [$a->line, $a->column, $a->offset, $b->line, $b->column, $b->offset];
        $actual = resolve($index, $row);
        if (serialize($actual) !== serialize($token->span) || $actual->start === $actual->end) {
            throw new RuntimeException('Position mismatch: ' . $name . ':' . $a->offset);
        }
        hash_update($hash, serialize($actual));
        $rows[] = $row;
        ++$spans;
    }
    $inputs[] = [$source, $rows];
}
$meta = ['php' => PHP_VERSION, 'files' => count($sources), 'spans' => $spans,
    'corpus_digest' => hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR)),
    'identity_digest' => hash_final($hash)];
if ($mode === 'identity') {
    echo json_encode($meta, JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}

$samples = [];
$observed = 0;
for ($sample = -2; $sample < 10; ++$sample) {
    $start = hrtime(true);
    $count = 0;
    foreach ($inputs as [$source, $rows]) {
        $result = build($source, $rows, $mode);
        $count += count($result);
        unset($result);
    }
    if ($sample >= 0) {
        $samples[] = (hrtime(true) - $start) / 1e6;
    }
    $observed = $count;
}
sort($samples, SORT_NUMERIC);
echo json_encode($meta + ['mode' => $mode, 'materialized' => $observed, 'p50_ms' => $samples[4], 'p95_ms' => $samples[9],
    'samples_ms' => $samples, 'peak_rss_bytes' => (getrusage()['ru_maxrss'] ?? 0) * 1024], JSON_THROW_ON_ERROR), PHP_EOL;
