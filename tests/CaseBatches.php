<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests;

/**
 * Splits a large fixture into data sets of a few cases each.
 *
 * PHPUnit builds a test object for every data set of a class before it runs
 * one, and Infection starts PHPUnit once for each mutant with every class
 * that covers the mutated line: a class of several hundred one-case data
 * sets costs each of those mutants tens of milliseconds before a test runs.
 * A batch keeps its cases in fixture order; the test checks all of them and
 * reports each one that fails by its fixture key.
 */
final class CaseBatches
{
    /**
     * @template TKey of array-key
     * @template TCase
     *
     * @param array<TKey, TCase> $cases
     * @param positive-int       $size
     *
     * @return array<string, array{array<TKey, TCase>}> keyed by the first and the last case of the batch
     */
    public static function of(array $cases, int $size): array
    {
        $batches = [];

        foreach (\array_chunk($cases, $size, true) as $batch) {
            $keys = \array_keys($batch);

            $batches[$keys[0] . ' .. ' . $keys[\count($keys) - 1]] = [$batch];
        }

        return $batches;
    }

    /**
     * The verdicts of one case that differ from the expected ones, under the case's key.
     *
     * @param array<string, array{mixed, mixed}> $verdicts what was checked => [expected, actual]
     *
     * @return array<array-key, array<string, mixed>> empty when every verdict is the expected one
     */
    public static function mismatches(int|string $id, string $source, array $verdicts): array
    {
        $wrong = [];

        foreach ($verdicts as $checked => [$expected, $actual]) {
            if ($actual !== $expected) {
                $wrong[$checked] = ['expected' => $expected, 'actual' => $actual];
            }
        }

        return $wrong === [] ? [] : [$id => ['source' => $source] + $wrong];
    }
}
