<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl\UseNode;

/**
 * Immutable lexical class-name context for one namespace section.
 *
 * Preconditions: compiler-valid unconditional declarations and imports.
 * Thread-safety: immutable.
 * Side effects: none; never invokes autoload.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Decl\UseNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\NominalNameContext;
 *
 * $use = (new PhpParser())->parse('<?php use App\Domain\Entity as Base;')->ast?->children()[0];
 * assert($use instanceof UseNode);
 *
 * $context = (new NominalNameContext('App\Billing'))->withImport($use);
 *
 * assert($context?->resolve('Base') === 'app\domain\entity');
 * assert($context->resolve('Invoice') === 'app\billing\invoice');
 * assert(NominalNameContext::normalize('\App\Order') === 'app\order');
 * ```
 *
 * References: PHP namespace name resolution rules.
 *
 * @experimental
 */
final readonly class NominalNameContext
{
    private const int MAX_IMPORTS = 256;

    /** @param array<string, string> $imports */
    public function __construct(private string $namespace = '', private array $imports = []) {}

    public function withImport(UseNode $node): ?self
    {
        if ($node->type() !== 'class') {
            return $this;
        }

        $name = self::normalize($node->name());
        $parts = explode('\\', $name);
        $alias = strtolower($node->alias() ?? $parts[count($parts) - 1]);

        if ($name === '' || $alias === '' || isset($this->imports[$alias]) || count($this->imports) >= self::MAX_IMPORTS) {
            return null;
        }

        return new self($this->namespace, $this->imports + [$alias => $name]);
    }

    public function declaredName(string $name): string
    {
        return self::normalize($this->namespace === '' ? $name : $this->namespace . '\\' . $name);
    }

    public function resolve(string $name): ?string
    {
        if ($name === '') {
            return null;
        }

        if (str_starts_with($name, '\\')) {
            return self::normalize($name);
        }

        if (str_starts_with(strtolower($name), 'namespace\\')) {
            return $this->declaredName(substr($name, 10));
        }

        $parts = explode(separator: '\\', string: $name, limit: 2);
        $alias = $this->imports[strtolower($parts[0])] ?? null;

        if ($alias === null) {
            return $this->declaredName($name);
        }

        $suffix = isset($parts[1]) ? '\\' . strtolower($parts[1]) : '';

        return $alias . $suffix;
    }

    public static function normalize(string $name): string
    {
        return strtolower(ltrim($name, '\\'));
    }
}
