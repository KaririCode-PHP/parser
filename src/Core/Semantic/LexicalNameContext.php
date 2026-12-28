<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl\UseNode;

/**
 * Separate PHP class, function and constant import tables for one section.
 *
 * Preconditions: compiler-valid namespace and source-ordered imports.
 * Thread-safety: immutable.
 * Side effects: none; no autoload or runtime lookup.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Decl\UseNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\LexicalNameContext;
 *
 * $use = (new PhpParser())->parse('<?php use Billing\Money as Amount;')->ast?->children()[0];
 * assert($use instanceof UseNode);
 *
 * $context = (new LexicalNameContext('App'))->withImport($use);
 *
 * assert($context !== null);
 * assert($context->nominal()->resolve('Amount') === 'billing\money');
 * assert($context->functionCandidates('round') === ['app\round', 'round']);
 * ```
 *
 * References: PHP namespace resolution and fallback rules.
 *
 * @experimental
 */
final readonly class LexicalNameContext
{
    private const int MAX_IMPORTS = 256;

    /**
     * @param array<string, string> $classes
     * @param array<string, string> $functions
     * @param array<string, string> $constants
     */
    public function __construct(
        public string $namespace = '',
        private array $classes = [],
        private array $functions = [],
        private array $constants = [],
    ) {}

    public function withImport(UseNode $node): ?self
    {
        $name = ltrim($node->name(), '\\');
        $parts = explode('\\', $name);
        $alias = $node->alias() ?? $parts[count($parts) - 1];

        if ($name === '' || $alias === '' || $this->importCount() >= self::MAX_IMPORTS) {
            return null;
        }

        return $this->insert($node->type(), new LexicalImport($alias, $name));
    }

    private function importCount(): int
    {
        return count($this->classes) + count($this->functions) + count($this->constants);
    }

    private function insert(string $kind, LexicalImport $import): ?self
    {
        $alias = strtolower($import->alias);

        return match ($kind) {
            'class' => isset($this->classes[$alias]) ? null : new self(namespace: $this->namespace, classes: $this->classes + [$alias => $import->name], functions: $this->functions, constants: $this->constants),
            'function' => isset($this->functions[$alias]) ? null : new self(namespace: $this->namespace, classes: $this->classes, functions: $this->functions + [$alias => $import->name], constants: $this->constants),
            'const' => isset($this->constants[$import->alias]) ? null : new self(namespace: $this->namespace, classes: $this->classes, functions: $this->functions, constants: $this->constants + [$import->alias => $import->name]),
            default => null,
        };
    }

    public function nominal(): NominalNameContext
    {
        return new NominalNameContext($this->namespace, array_map(strtolower(...), $this->classes));
    }

    /** @return list<string> Ordered candidates, not proof of runtime existence. */
    public function functionCandidates(string $name): array
    {
        return array_map(strtolower(...), $this->candidates(name: $name, imports: $this->functions, fold: true));
    }

    /** @return list<string> Constant identity is case-sensitive. */
    public function constantCandidates(string $name): array
    {
        return $this->candidates(name: $name, imports: $this->constants, fold: false);
    }

    /**
     * @param array<string, string> $imports
     * @return list<string>
     */
    private function candidates(string $name, array $imports, bool $fold): array
    {
        if ($name === '') {
            return [];
        }

        if (str_contains($name, '\\')) {
            $qualified = $this->qualified($name);

            return $qualified === '' ? [] : [$qualified];
        }

        $alias = $fold ? strtolower($name) : $name;

        if (isset($imports[$alias])) {
            return [$imports[$alias]];
        }

        return $this->namespace === '' ? [$name] : [$this->declared($name), $name];
    }

    private function qualified(string $name): string
    {
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }

        if (str_starts_with(strtolower($name), 'namespace\\')) {
            return $this->declared(substr($name, 10));
        }

        $parts = explode(separator: '\\', string: $name, limit: 2);
        $alias = $this->classes[strtolower($parts[0])] ?? null;

        return $alias === null ? $this->declared($name) : $alias . '\\' . ($parts[1] ?? '');
    }

    private function declared(string $name): string
    {
        return $this->namespace === '' ? $name : $this->namespace . '\\' . $name;
    }
}
