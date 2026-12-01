<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;

// Read-only structural sidecar. Not a replacement AST, not an ABI.
// Occurrences rather than unique object identities preserve traversal order
// even when an immutable node is shared by two parents.
final class StructuralArena
{
    private const WIDTH = 20;
    private string $records = '';
    private array $kindIndex = [];
    private array $kinds = [];
    private int $count = 0;

    public function __construct(Node $root)
    {
        $this->kinds = NodeKind::cases();
        $ids = [];
        foreach ($this->kinds as $id => $kind) {
            $ids[$kind->name] = $id;
        }
        $stack = [[$root, 0]];
        while ($stack !== []) {
            [$node, $depth] = array_pop($stack);
            if ($this->count >= 500_000 || $depth >= 4096) {
                throw new RuntimeException('Structural arena experiment limit');
            }
            $span = $node->span();
            $kind = $ids[$node->kind()->name];
            $children = $node->children();
            $this->records .= pack('V5', $kind, $span->start->offset, $span->end->offset, $depth, count($children));
            // PHP integer arrays are deliberately included in memory measurements.
            $this->kindIndex[$kind][] = $this->count++;
            for ($i = count($children) - 1; $i >= 0; --$i) {
                $stack[] = [$children[$i], $depth + 1];
            }
        }
    }

    public function bytes(): int
    {
        return strlen($this->records);
    }

    public function rows(): Generator
    {
        for ($offset = 0, $len = strlen($this->records); $offset < $len; $offset += self::WIDTH) {
            $row = unpack('Vkind/Vstart/Vend/Vdepth/Vchildren', $this->records, $offset);
            yield [$this->kinds[$row['kind']]->name, $row['start'], $row['end'], $row['depth'], $row['children']];
        }
    }

    /** Query occurrence offsets in source traversal order, not semantic identity. */
    public function query(NodeKind $kind): array
    {
        $id = array_search($kind, $this->kinds, true);
        $out = [];
        foreach ($this->kindIndex[$id] ?? [] as $index) {
            $row = unpack('Vstart/Vend', $this->records, $index * self::WIDTH + 4);
            $out[] = [$row['start'], $row['end']];
        }

        return $out;
    }
}

function objectRows(Node $root): Generator
{
    $stack = [[$root, 0]];
    while ($stack !== []) {
        [$node, $depth] = array_pop($stack);
        $children = $node->children();
        $span = $node->span();
        yield [$node->kind()->name, $span->start->offset, $span->end->offset, $depth, count($children)];
        for ($i = count($children) - 1; $i >= 0; --$i) {
            $stack[] = [$children[$i], $depth + 1];
        }
    }
}

function objectQuery(Node $root, NodeKind $kind): array
{
    $stack = [$root];
    $out = [];
    while ($stack !== []) {
        $node = array_pop($stack);
        if ($node->kind() === $kind) {
            $span = $node->span();
            $out[] = [$span->start->offset, $span->end->offset];
        }
        $children = $node->children();
        for ($i = count($children) - 1; $i >= 0; --$i) {
            $stack[] = $children[$i];
        }
    }

    return $out;
}

$mode = $argv[1] ?? 'verify';
$root = $argv[2] ?? 'src';
$samples = (int) ($argv[3] ?? 10);
if (!in_array($mode, ['verify', 'object', 'arena', 'arena-scan', 'object-repeated', 'arena-repeated'], true)
    || $samples < 1 || $samples > 50) {
    throw new InvalidArgumentException('Invalid experiment mode');
}
$parser = new PhpParser();
$config = new ParseConfig(bind: false, typeCheck: false);
$inputs = [];
$manifest = [];
foreach (corpus($root) as $file) {
    $source = file_get_contents($file);
    if ($source === false) {
        throw new RuntimeException('Unreadable corpus');
    }
    $inputs[$file] = $source;
    $manifest[] = [$file, hash('sha256', $source)];
}
if ($inputs === []) {
    throw new RuntimeException('Empty corpus');
}
$queries = [NodeKind::FunctionCall, NodeKind::MethodCall, NodeKind::Literal, NodeKind::Variable, NodeKind::Binary];
$meta = ['php' => PHP_VERSION, 'files' => count($inputs), 'bytes' => array_sum(array_map('strlen', $inputs)),
    'corpus_digest' => hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR)), 'diagnostic_only' => true];
if ($mode === 'verify') {
    $nodes = 0;
    $bytes = 0;
    $hash = hash_init('sha256');
    $fixtures = [
        'recovery' => '<?php function f( { return [1, ; }',
        'attrs' => '<?php #[A] function f($x) { return $x + 1; }',
        'mixed' => "text\r\n<?= 1 ?>",
        'namespaces' => '<?php namespace A { class C {} } namespace B { function f() {} }',
        'interpolation' => '<?php echo "hello $name";',
        'pfa' => '<?php f(?, ...);',
        'long-flat' => '<?php ' . str_repeat('$x = f(1);', 2000),
    ];
    foreach ([$inputs, $fixtures] as $group) {
        foreach ($group as $name => $source) {
            $ast = $parser->parse($source, $config)->ast;
            if ($ast === null) {
                throw new RuntimeException('Missing AST: ' . $name);
            }
            $arena = new StructuralArena($ast);
            $a = iterator_to_array(objectRows($ast), false);
            $b = iterator_to_array($arena->rows(), false);
            if ($a !== $b) {
                throw new RuntimeException('Structural row mismatch: ' . $name);
            }
            foreach ($queries as $kind) {
                if (objectQuery($ast, $kind) !== $arena->query($kind)) {
                    throw new RuntimeException('Query mismatch: ' . $name);
                }
            }
            $nodes += count($a);
            $bytes += $arena->bytes();
            hash_update($hash, serialize([$name, $a]));
            unset($a, $b, $arena, $ast);
        }
    }
    echo json_encode($meta + ['occurrences' => $nodes, 'record_bytes' => $bytes, 'fixtures' => count($fixtures),
        'structural_digest' => hash_final($hash), 'contract' => 'kind/offset/depth/arity and selected kind queries only'],
        JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
    exit;
}
$times = [];
$digests = [];
$repetitions = str_ends_with($mode, '-repeated') ? 5 : 1;
$scan = $mode === 'arena-scan';
$useArena = str_starts_with($mode, 'arena');
for ($sample = -2; $sample < $samples; ++$sample) {
    $hash = hash_init('sha256');
    $start = hrtime(true);
    foreach ($inputs as $name => $source) {
        $ast = $parser->parse($source, $config)->ast;
        if ($ast === null) {
            throw new RuntimeException('Missing AST');
        }
        if ($useArena) {
            $arena = new StructuralArena($ast);
        }
        for ($round = 0; $round < $repetitions; ++$round) {
            foreach ($queries as $kind) {
                if ($scan) {
                    $rows = [];
                    foreach ($arena->rows() as $row) {
                        if ($row[0] === $kind->name) {
                            $rows[] = [$row[1], $row[2]];
                        }
                    }
                } else {
                    $rows = $useArena ? $arena->query($kind) : objectQuery($ast, $kind);
                }
                hash_update($hash, serialize([$name, $kind->name, $rows]));
            }
        }
        unset($ast, $arena, $rows);
    }
    $elapsed = (hrtime(true) - $start) / 1e6;
    if ($sample >= 0) {
        $times[] = $elapsed;
        $digests[] = hash_final($hash);
    }
}
if (count(array_unique($digests)) !== 1) {
    throw new RuntimeException('Unstable query output');
}
sort($times, SORT_NUMERIC);
echo json_encode($meta + ['mode' => $mode, 'repetitions' => $repetitions, 'samples' => $samples,
    'query_digest' => $digests[0], 'p50_ms' => $times[(int) ceil(.5 * $samples) - 1],
    'p95_ms' => $times[(int) ceil(.95 * $samples) - 1],
    'peak_rss_bytes' => (getrusage()['ru_maxrss'] ?? 0) * 1024,
    'peak_php_bytes' => memory_get_peak_usage(true),
    'warning' => 'Includes full original parsing and sidecar construction, not a compact AST replacement.',
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
