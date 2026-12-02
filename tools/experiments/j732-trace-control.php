<?php

declare(strict_types=1);

/** Independent PHP-only control for exception trace argument lifetime. */
final class TracePoint
{
    public static int $live = 0;

    public function __construct()
    {
        ++self::$live;
    }

    public function __destruct()
    {
        --self::$live;
    }
}

function failWithPoints(TracePoint $a, TracePoint $b): never
{
    throw new RuntimeException('trace sentinel');
}

$ignore = (bool) ini_get('zend.exception_ignore_args');
try {
    failWithPoints(new TracePoint(), new TracePoint());
} catch (RuntimeException $e) {
    if ($e->getMessage() !== 'trace sentinel') {
        throw $e;
    }
    $expected = $ignore ? 0 : 2;
    if (TracePoint::$live !== $expected || count($e->getTrace()[0]['args'] ?? []) !== $expected) {
        throw new LogicException('PHP exception trace ownership control mismatch');
    }
    unset($e);
}
gc_collect_cycles();
if (TracePoint::$live !== 0) {
    throw new LogicException('PHP exception trace objects survived release');
}
echo 'PHP trace ownership control passed, ignore_args=' . (int) $ignore . PHP_EOL;
