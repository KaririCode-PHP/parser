<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests;

use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;

/**
 * A tree's values as one string, whatever objects it shares.
 *
 * serialize() writes a back-reference for an object it has written
 * before, so two equal trees serialize alike only if they share the same
 * objects. A span a parse builds (ADR-020) creates its positions when they
 * are read and shares none, while a span built from positions shares them
 * with its token: the indexed and the streaming parse of one source build
 * equal trees that serialize apart. This expands every object, writes each
 * span and position as its numbers, and serializes the result.
 */
final class CanonicalTree
{
    public static function of(mixed $value): string
    {
        return \serialize(self::expand($value));
    }

    private static function expand(mixed $value): mixed
    {
        if (\is_array($value)) {
            return \array_map(self::expand(...), $value);
        }

        if ($value instanceof Span) {
            return ['span', self::numbers($value->start), self::numbers($value->end)];
        }

        if ($value instanceof Position) {
            return ['position', self::numbers($value)];
        }

        if ($value instanceof \UnitEnum || !\is_object($value)) {
            return $value;
        }

        return [$value::class, \array_map(self::expand(...), (array) $value)];
    }

    /** @return array{int, int, int} */
    private static function numbers(Position $position): array
    {
        return [$position->line, $position->column, $position->offset];
    }
}
