<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Canonical identity of a named local slot or a resolved heap cell.
 *
 * Preconditions: heap locations denote individual logical storage slots,
 * not summary allocations. Array slots use a stable logical storage identity.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\HeapRegion;
 * use KaririCode\Parser\Core\Semantic\MemoryLocation;
 * use KaririCode\Parser\Core\Semantic\ReferenceSlot;
 * use KaririCode\Parser\Enum\HeapRegionKind;
 *
 * $total = ReferenceSlot::local('$total');
 *
 * assert($total->equivalent(ReferenceSlot::local('$total')));
 *
 * $region = new HeapRegion(HeapRegionKind::Object_, 'checkout.php:12');
 * $field = ReferenceSlot::heap(MemoryLocation::property($region, 'total'));
 *
 * assert(!$field->equivalent($total) && $field->aliasKey() !== $total->aliasKey());
 * ```
 *
 * References: PHP reference-cell semantics.
 *
 * @experimental
 */
final readonly class ReferenceSlot
{
    private function __construct(private string $identity) {}

    public static function local(string $name): self
    {
        if (preg_match('/\A\$[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*\z/', $name) !== 1) {
            throw new \InvalidArgumentException('Reference slots require a named local variable');
        }

        return new self('local:' . $name);
    }

    public static function heap(MemoryLocation $location): self
    {
        return new self('heap:' . $location->key());
    }

    /** Collision-free lexical identifier for the existing alias relation domain. */
    public function aliasKey(): string
    {
        return '$r' . bin2hex($this->identity);
    }

    /** Internal key cannot collide with a PHP lexical local variable. */
    public static function heapStorageName(MemoryLocation $location): string
    {
        return '$:heap:' . bin2hex($location->key());
    }

    /** Logical array element, not physical copy-on-write storage. */
    public static function arrayStorageName(string $owner, int|string $key): string
    {
        $normalized = array_key_first([$key => true]);

        return '$:array:' . bin2hex(serialize([$owner, $normalized]));
    }

    /** @param non-empty-list<int|string> $path */
    public static function arrayPathStorageName(string $owner, array $path): string
    {
        if (count($path) === 1) {
            return self::arrayStorageName($owner, $path[0]);
        }

        $normalized = array_map(static fn(int|string $key): int|string => array_key_first([$key => true]), $path);

        return '$:array:' . bin2hex(serialize([$owner, $normalized]));
    }

    /** Identity of an array backing, distinct from any element reference.
     * @param list<int|string> $parent
     */
    public static function arrayBackingName(string $owner, array $parent): string
    {
        $normalized = array_map(static fn(int|string $key): int|string => array_key_first([$key => true]), $parent);

        return '$:array:' . bin2hex(serialize(['backing', $owner, $normalized]));
    }

    public function equivalent(self $other): bool
    {
        return $this->identity === $other->identity;
    }
}
