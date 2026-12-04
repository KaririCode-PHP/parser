<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic\Inheritance;

use KaririCode\Parser\AST\Decl\UseNode;

/**
 * Resolves names as Zend's compiler does in one namespace section, keeping
 * the case they are written in: a class name through the class imports,
 * whose aliases match in any case; a constant name through the constant
 * imports, whose aliases match exactly, its namespace part through the
 * class imports; an unqualified name without an import gets the namespace
 * prefixed. Zend prints the names it resolves this way.
 *
 * Preconditions: imports are added in source order, before their uses.
 * Thread-safety: not thread-safe; one per namespace section.
 * Side effects: none.
 * Example: (new NameScope('App'))->className('Foo') — 'App\Foo'
 * References: Zend/zend_compile.c, zend_resolve_class_name(),
 * zend_resolve_non_class_name(), zend_resolve_const_name() (php-src 8.4–8.6).
 *
 * @internal
 */
final class NameScope
{
    /** @var array<string, string> lower-case alias → imported name */
    private array $classes = [];

    /** @var array<string, string> alias → imported name */
    private array $constants = [];

    public function __construct(public readonly string $namespace = '') {}

    public function import(UseNode $use): void
    {
        $name  = ltrim($use->name(), '\\');
        $alias = $use->alias() ?? substr((string) strrchr('\\' . $name, '\\'), 1);

        match ($use->type()) {
            'class' => $this->classes[strtolower($alias)] = $name,
            'const' => $this->constants[$alias] = $name,
            default => null,
        };
    }

    /** The name $name declares in this namespace. */
    public function declared(string $name): string
    {
        return $this->namespace === '' ? $name : $this->namespace . '\\' . $name;
    }

    /** zend_resolve_class_name(), for a name that is not self, parent or static. */
    public function className(string $name): string
    {
        if (str_starts_with($name, '\\')) {
            return substr($name, 1);
        }

        if (strncasecmp(string1: $name, string2: 'namespace\\', length: 10) === 0) {
            return $this->declared(substr($name, 10));
        }

        return $this->imported($name) ?? $this->declared($name);
    }

    /** zend_resolve_const_name(): the name Zend keeps for a constant it cannot evaluate. */
    public function constantName(string $name): string
    {
        if (str_starts_with($name, '\\')) {
            return substr($name, 1);
        }

        if (strncasecmp(string1: $name, string2: 'namespace\\', length: 10) === 0) {
            return $this->declared(substr($name, 10));
        }

        if (!str_contains($name, '\\')) {
            return $this->constants[$name] ?? $this->declared($name);
        }

        return $this->imported($name) ?? $this->declared($name);
    }

    /** A qualified or unqualified name through the class imports, or null. */
    private function imported(string $name): ?string
    {
        $parts  = explode(separator: '\\', string: $name, limit: 2);
        $import = $this->classes[strtolower($parts[0])] ?? null;

        if ($import === null) {
            return null;
        }

        return isset($parts[1]) ? $import . '\\' . $parts[1] : $import;
    }
}
