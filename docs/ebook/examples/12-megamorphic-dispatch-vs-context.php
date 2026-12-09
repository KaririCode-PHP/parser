<?php

declare(strict_types=1);

// SPEC-004 §5.30 (Path B3) / KC-PERF-027 / ANTI-14:
// Polymorphic dispatch may affect JIT specialization; actual exits require profiling.
//
// Compares four real strategies tested in Path B:
//   1. Abstract `$node->span()` across 5 subclasses (megamorphic)
//   2. `public readonly` on abstract base initialized via `parent::__construct()` (ANTI-14: slower!)
//   3. Writing typed `?DemoSpan $this->lastSpan` on every leaf (ANTI-14: slower!)
//   4. Monomorphic context derivation (`$cursor->spanAfter($start, $pos)`) (B3: rejected; offset-only toy)
//
// Run under Tracing JIT with --isolated:
//   taskset -c 0 php -d opcache.enable_cli=1 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M 12-megamorphic-dispatch-vs-context.php --isolated
require __DIR__ . '/bench.php';

final class DemoSpan
{
    public function __construct(public readonly int $start, public readonly int $end) {}

    public static function merge(self $a, self $b): self
    {
        return new self($a->start, $b->end);
    }
}

abstract class BaseExpr
{
    abstract public function span(): DemoSpan;
}
final class ExprA extends BaseExpr { public function __construct(private readonly DemoSpan $s) {} public function span(): DemoSpan { return $this->s; } }
final class ExprB extends BaseExpr { public function __construct(private readonly DemoSpan $s) {} public function span(): DemoSpan { return $this->s; } }
final class ExprC extends BaseExpr { public function __construct(private readonly DemoSpan $s) {} public function span(): DemoSpan { return $this->s; } }
final class ExprD extends BaseExpr { public function __construct(private readonly DemoSpan $s) {} public function span(): DemoSpan { return $this->s; } }
final class ExprE extends BaseExpr { public function __construct(private readonly DemoSpan $s) {} public function span(): DemoSpan { return $this->s; } }

abstract class BaseExprParentCtor
{
    public readonly DemoSpan $nodeSpan;
    protected function __construct(DemoSpan $s) { $this->nodeSpan = $s; }
}
final class PExprA extends BaseExprParentCtor { public function __construct(DemoSpan $s) { parent::__construct($s); } }
final class PExprB extends BaseExprParentCtor { public function __construct(DemoSpan $s) { parent::__construct($s); } }
final class PExprC extends BaseExprParentCtor { public function __construct(DemoSpan $s) { parent::__construct($s); } }
final class PExprD extends BaseExprParentCtor { public function __construct(DemoSpan $s) { parent::__construct($s); } }
final class PExprE extends BaseExprParentCtor { public function __construct(DemoSpan $s) { parent::__construct($s); } }

final class DemoCursor
{
    public int $position = 0;
    public bool $clean   = true;
    /** @var list<int> */
    public array $ends;

    public function __construct(int $n)
    {
        $this->ends = range(1, $n + 2);
    }

    public function spanAfter(DemoSpan $start, int $from): ?DemoSpan
    {
        $b = $this->position - 1;
        if (!$this->clean || $b < $from || !isset($this->ends[$b])) {
            return null;
        }

        return new DemoSpan($start->start, $this->ends[$b]);
    }
}

final class Runner
{
    public ?DemoSpan $lastSpan = null;

    public function build(int $i, DemoSpan $s): BaseExpr
    {
        return match ($i % 5) {
            0 => new ExprA($s), 1 => new ExprB($s), 2 => new ExprC($s), 3 => new ExprD($s), default => new ExprE($s),
        };
    }

    public function buildParent(int $i, DemoSpan $s): BaseExprParentCtor
    {
        return match ($i % 5) {
            0 => new PExprA($s), 1 => new PExprB($s), 2 => new PExprC($s), 3 => new PExprD($s), default => new PExprE($s),
        };
    }

    public function buildLastSpan(int $i, DemoSpan $s): BaseExpr
    {
        $this->lastSpan = $s;

        return $this->build($i, $s);
    }
}

$n      = 2000;
$runner = new Runner();
$cursor = new DemoCursor($n);
$start  = new DemoSpan(0, 1);

// Model the materialized endpoint topology that B3 failed to preserve.
final readonly class DemoPosition { public function __construct(public int $offset) {} }
final readonly class MaterializedSpan { public function __construct(public DemoPosition $start, public DemoPosition $end) {} }
$child = new MaterializedSpan(new DemoPosition(1), new DemoPosition(9));
$baseline = new MaterializedSpan($child->start, $child->end);
$candidate = new MaterializedSpan(new DemoPosition(1), new DemoPosition(9));
checkEqual($baseline == $candidate, true, 'coordinate values');
checkEqual($baseline->start === $child->start && $baseline->end === $child->end, true, 'baseline identity');
checkEqual($candidate->start === $child->start || $candidate->end === $child->end, false, 'candidate loses identity');
$baseGraph = serialize([$child, $baseline]);
$candidateGraph = serialize([$child, $candidate]);
checkEqual($baseGraph === $candidateGraph, false, 'serialization topology differs');
[$a, $b] = unserialize($baseGraph, ['allowed_classes' => [DemoPosition::class, MaterializedSpan::class]]);
checkEqual($a->start === $b->start && $a->end === $b->end, true, 'round-trip identity');
for ($i = 0; $i < 10; ++$i) {
    $cursor->position = $i + 1;
    $expected = DemoSpan::merge($start, $runner->build($i, new DemoSpan($i, $i + 1))->span());
    checkEqual($cursor->spanAfter($start, $i) == $expected, true, 'offset-only toy');
}
echo "B3 counterexample: equal coordinates, different endpoint identity and serialized graph.\n";
environment();
compare([
    '1. megamorphic $right->span() (5 classes)' => static function () use ($runner, $start, $n): void {
        for ($i = 0; $i < $n; ++$i) {
            $r = $runner->build($i, new DemoSpan($i, $i + 1));
            DemoSpan::merge($start, $r->span());
        }
    },
    '2. parent::__construct($s) + $r->nodeSpan' => static function () use ($runner, $start, $n): void {
        for ($i = 0; $i < $n; ++$i) {
            $r = $runner->buildParent($i, new DemoSpan($i, $i + 1));
            DemoSpan::merge($start, $r->nodeSpan);
        }
    },
    '3. typed $this->lastSpan write per leaf' => static function () use ($runner, $start, $n): void {
        for ($i = 0; $i < $n; ++$i) {
            $runner->buildLastSpan($i, new DemoSpan($i, $i + 1));
            DemoSpan::merge($start, $runner->lastSpan);
        }
    },
    '4. monomorphic $cursor->spanAfter() (B3)' => static function () use ($runner, $cursor, $start, $n): void {
        $cursor->position = 0;
        for ($i = 0; $i < $n; ++$i) {
            $pos = $cursor->position;
            $runner->build($i, new DemoSpan($i, $i + 1));
            ++$cursor->position;
            $cursor->spanAfter($start, $pos);
        }
    },
], operationsPerCall: $n);
