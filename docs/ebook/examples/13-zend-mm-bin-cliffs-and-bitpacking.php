<?php

declare(strict_types=1);

// ADR-020 / PR #191 / KC-PERF-009 & KC-PERF-010:
// Demonstrates two compounding memory optimizations on the tested 64-bit PHP build:
//   1. Zend MM bin alignment: 6 properties = 40 + 6*16 = 136 B -> 160 B bin!
//      Removing 1 property (5 props = 120 B) drops into the 128 B bin (-32 B/obj).
//   2. 63-bit coordinate packing (`startLine, startCol, deltaLine, endCol` in one int)
//      eliminates eager allocation of two `Position` objects per `Span`.
//
// Also distinguishes live PHP heap (`memory_get_usage(false)`), Zend MM slab
// (`memory_get_usage(true)`), and OS RSS (`/proc/self/status` VmRSS).
require __DIR__ . '/bench.php';

final readonly class EagerPos
{
    public function __construct(public int $line, public int $col, public int $offset) {}
}

final class SpanSixProps
{
    public function __construct(
        public int $startOffset,
        public int $endOffset,
        public ?EagerPos $start,
        public ?EagerPos $end,
        public ?int $packed,
        public ?self $blank = null, // 6th property pushes 120 B -> 136 B -> 160 B Zend MM bin!
    ) {}
}

final class SpanFiveProps
{
    public function __construct(
        public int $startOffset,
        public int $endOffset,
        public ?EagerPos $start,
        public ?EagerPos $end,
        public ?int $packed, // 5 properties = 120 B -> 128 B Zend MM bin (-32 B/object!)
    ) {}
}

function rssKiB(): ?int
{
    $status = is_readable('/proc/self/status') ? file_get_contents('/proc/self/status') : false;
    return $status !== false && preg_match('/^VmRSS:\s+(\d+) kB/m', $status, $match) ? (int) $match[1] : null;
}

function measureMemory(string $label, callable $builder): void
{
    gc_collect_cycles();
    $before = memory_get_usage(false);
    $rssBefore = rssKiB();
    $bag    = $builder();
    $live   = memory_get_usage(false) - $before;
    $alloc  = memory_get_usage(true);
    printf("%-46s live=%6.2f MiB (%5.1f B/item) | slab=%6.2f MiB\n", $label, $live / 1048576, $live / count($bag), $alloc / 1048576);
    $rss = rssKiB();
    printf("  current RSS=%s, delta=%s\n", $rss === null ? 'unavailable' : sprintf('%.2f MiB', $rss / 1024), $rss === null || $rssBefore === null ? 'unavailable' : sprintf('%+.2f MiB', ($rss - $rssBefore) / 1024));
    unset($bag);
    gc_collect_cycles();
}

if (PHP_INT_SIZE < 8) { throw new RuntimeException('64-bit PHP required'); }
foreach ([0, 74, 75, 79, 80] as $i) {
    $delta = intdiv(($i % 80) + 5, 80);
    $bits = (1 << 42) | (($i % 80) << 28) | ($delta << 14) | (($i + 5) % 80);
    checkEqual([$bits >> 42, ($bits >> 28) & 0x3fff, ($bits >> 14) & 0x3fff, $bits & 0x3fff], [1, $i % 80, $delta, ($i + 5) % 80], 'packed coordinates');
}
$n = 100_000;
environment();
printf("Retaining N = %d Span objects on 64-bit PHP\n\n", $n);

measureMemory('1. Eager 6-prop Span + 2 Position objects', static function () use ($n): array {
    $out = [];
    for ($i = 0; $i < $n; ++$i) {
        $out[] = new SpanSixProps($i, $i + 5, new EagerPos(1, $i % 80, $i), new EagerPos(1 + intdiv(($i % 80) + 5, 80), ($i + 5) % 80, $i + 5), null);
    }

    return $out;
});

measureMemory('2. Packed 6-prop Span (160 B Zend MM bin)', static function () use ($n): array {
    $out = [];
    for ($i = 0; $i < $n; ++$i) {
        $packed = (1 << 42) | (($i % 80) << 28) | (intdiv(($i % 80) + 5, 80) << 14) | (($i + 5) % 80);
        $out[]  = new SpanSixProps($i, $i + 5, null, null, $packed);
    }

    return $out;
});

measureMemory('3. Packed 5-prop Span (128 B Zend MM bin!)', static function () use ($n): array {
    $out = [];
    for ($i = 0; $i < $n; ++$i) {
        $packed = (1 << 42) | (($i % 80) << 28) | (intdiv(($i % 80) + 5, 80) << 14) | (($i + 5) % 80);
        $out[]  = new SpanFiveProps($i, $i + 5, null, null, $packed);
    }

    return $out;
});
