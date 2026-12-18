<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic\Inheritance;

use KaririCode\Parser\Core\AST\Decl\UseNode;

/**
 * Resolves names as Zend's compiler does in one namespace section, keeping
 * the case they are written in: a class name through the class imports,
 * whose aliases match in any case; a constant name through the constant
 * imports, whose aliases match exactly, its namespace part through the
 * class imports; an unqualified name without an import gets the namespace
 * prefixed. Zend prints the names it resolves this way. It also keeps the
 * symbols the section declares (FC(seen_symbols)), against which Zend
 * checks each import and which each import keeps from a declaration
 * (zend_compile_use(), zend_compile_class_decl(), zend_begin_func_decl(),
 * zend_compile_const_decl()).
 *
 * Preconditions: imports and declarations are added in source order,
 * before their uses.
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

    /** @var array<string, string> lower-case alias → imported name */
    private array $functions = [];

    /** @var array<string, int> each symbol declared so far, as Zend keys it, → its kinds (SEEN) */
    private array $seen = [];

    /** Zend's kinds of symbol (ZEND_SYMBOL_CLASS, _FUNCTION, _CONST), by UseNode::type(). */
    private const array SEEN = ['class' => 1, 'function' => 2, 'const' => 4];

    public function __construct(public readonly string $namespace = '') {}

    public function import(UseNode $use): void
    {
        [$name, $alias] = self::named($use);

        match ($use->type()) {
            'class' => $this->classes[strtolower($alias)] = $name,
            'function' => $this->functions[strtolower($alias)] = $name,
            default => $this->constants[$alias] = $name,
        };
    }

    /**
     * zend_compile_use(): Zend's error for $use, before import() keeps it;
     * null for none. Its name is taken when the section declared a symbol
     * of its kind by that name, but the one it imports, or imported one.
     */
    public function importError(UseNode $use): ?string
    {
        [$name, $alias] = self::named($use);
        $type   = $use->type();
        $lookup = $type === 'const' ? $alias : strtolower($alias);
        $key    = $this->namespace === '' ? $lookup : strtolower($this->namespace) . '\\' . $lookup;
        $seen   = (($this->seen[$key] ?? 0) & self::SEEN[$type]) !== 0 && strcasecmp($name, $key) !== 0;
        $table  = match ($type) {
            'class' => $this->classes,
            'function' => $this->functions,
            default => $this->constants,
        };

        if (!$seen && !isset($table[$lookup])) {
            return null;
        }

        return 'Cannot use' . ($type === 'class' ? '' : ' ' . $type) . " {$name} as {$alias} because the name is already in use";
    }

    /**
     * zend_compile_class_decl() and zend_begin_func_decl(): the section
     * declares the class or the function ($type) $name; Zend's error when an
     * import took the name for another symbol, else null.
     */
    public function declare(string $type, string $name): ?string
    {
        $declared = $this->declared($name);
        $key      = strtolower($declared);
        $import   = ($type === 'class' ? $this->classes : $this->functions)[strtolower($name)] ?? null;
        $this->seen[$key] = ($this->seen[$key] ?? 0) | self::SEEN[$type];

        if ($import === null || strcasecmp($import, $key) === 0) {
            return null;
        }

        return $type === 'class'
            ? "Cannot redeclare class {$declared} (previously declared as local import)"
            : "Cannot redeclare function {$declared}() (previously declared as local import)";
    }

    /**
     * zend_compile_const_decl(): the section declares the constant $name;
     * Zend's error when an import took the name for another constant, else
     * null. Zend keys a constant as declared, its namespace in the case it
     * is written in, but looks an import up in lower case: a namespace
     * written in other than lower case hides its constants from importError().
     */
    public function declareConstant(string $name): ?string
    {
        $declared = $this->declared($name);
        $import   = $this->constants[$name] ?? null;
        $this->seen[$declared] = ($this->seen[$declared] ?? 0) | self::SEEN['const'];

        return $import === null || $import === $declared ? null : "Cannot declare const {$declared} because the name is already in use";
    }

    /**
     * The name $use imports, which the parser gives without a leading
     * backslash, and its alias: its last part without one (zend_compile_use()).
     *
     * @return array{string, string}
     */
    public static function named(UseNode $use): array
    {
        $name = $use->name();

        return [$name, $use->alias() ?? substr((string) strrchr('\\' . $name, '\\'), 1)];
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

    /**
     * zend_resolve_function_name(): the function a call names as Zend
     * compiles it; null when Zend resolves it at run time (an unqualified
     * name in a namespace without a function import).
     */
    public function functionName(string $name): ?string
    {
        if (str_starts_with($name, '\\')) {
            return substr($name, 1);
        }

        if (strncasecmp(string1: $name, string2: 'namespace\\', length: 10) === 0) {
            return $this->declared(substr($name, 10));
        }

        if (!str_contains($name, '\\')) {
            return $this->functions[strtolower($name)] ?? ($this->namespace === '' ? $name : null);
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
