<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic\Inheritance;

/**
 * The class table while Zend compiles one file: the internal class-likes
 * of the target version and the user ones Zend has linked so far, each
 * under its lower-case name. A class being linked also answers a lookup
 * of its own name before it is registered, as lookup_class() does.
 *
 * Preconditions: names may carry a leading backslash.
 * Thread-safety: not thread-safe; one table per checked file.
 * Side effects: none.
 * Example: $table->lookup(name: 'Traversable', scope: $class)
 * References: Zend/zend_inheritance.c, lookup_class_ex(); Zend/zend_compile.c,
 * zend_compile_class_decl() (php-src 8.4–8.6).
 *
 * @internal
 */
final class ClassTable
{
    /** @var array<string, ClassShape> */
    private array $user = [];

    public function __construct(private readonly InternalClasses $internal) {}

    public function find(string $name): ?ClassShape
    {
        $key = strtolower(ltrim($name, '\\'));

        return $this->user[$key] ?? $this->internal->find($key);
    }

    /** $name as lookup_class() finds it while $scope links. */
    public function lookup(string $name, ClassShape $scope): ?ClassShape
    {
        return $this->find($name) ?? (strcasecmp($scope->name, ltrim($name, '\\')) === 0 ? $scope : null);
    }

    /** Adds a class Zend links at compile time; false when the name is taken. */
    public function register(ClassShape $class): bool
    {
        if ($this->find($class->name) !== null) {
            return false;
        }

        $this->user[$class->key()] = $class;

        return true;
    }
}
