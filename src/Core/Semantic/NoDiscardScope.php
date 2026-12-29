<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl;
use KaririCode\Parser\Core\AST\Decl\UseNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\Semantic\Inheritance\Declaration;
use KaririCode\Parser\Core\Semantic\Inheritance\NameScope;

/**
 * Tracks imports in one lexical namespace section, in source order.
 *
 * Preconditions: imports are visited before their uses.
 * Thread-safety: local to one semantic pass.
 * Side effects: records imports in separate maps.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Decl\UseNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\NoDiscardScope;
 *
 * $use = (new PhpParser())->parse('<?php use Billing\Money;')->ast?->children()[0];
 * assert($use instanceof UseNode);
 *
 * $scope = new NoDiscardScope('App');
 * $scope->import($use);
 *
 * assert($scope->className('Money') === 'Billing\Money');
 * assert($scope->attributeName('Money') === 'billing\money');
 * assert($scope->declaredFunction('Total') === 'app\total');
 * ```
 *
 * References: PHP manual, namespace name resolution rules.
 *
 * @experimental
 */
final class NoDiscardScope
{
    /** @var array<string, string> */
    private array $classes = [];

    /** @var array<string, string> */
    private array $functions = [];

    /** The same imports, in the case they are written in. */
    private readonly NameScope $names;

    public function __construct(private readonly string $namespace)
    {
        $this->names = new NameScope($namespace);
    }

    public function import(UseNode $node): void
    {
        $this->names->import($node);
        $name = strtolower(ltrim($node->name(), '\\'));
        $parts = explode('\\', $name);
        $alias = strtolower($node->alias() ?? $parts[count($parts) - 1]);

        if ($node->type() === 'class') {
            $this->classes[$alias] = $name;
        } elseif ($node->type() === 'function') {
            $this->functions[$alias] = $name;
        }
    }

    public function declaredFunction(string $name): string
    {
        return ltrim(strtolower($this->namespace) . '\\' . strtolower($name), '\\');
    }

    /** $name declared in this namespace, as written: the name Zend reports. */
    public function declaredName(string $name): string
    {
        return ltrim($this->namespace . '\\' . $name, '\\');
    }

    /** A class name as Zend resolves and prints it (zend_resolve_class_name()). */
    public function className(string $name): string
    {
        return $this->names->className($name);
    }

    /**
     * The name Zend prints for $owner, declared in this namespace: an
     * anonymous class's is its parent's, else its first interface's, else
     * `class`, then `@anonymous` (zend_generate_anon_class_name()).
     */
    public function ownerName(Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode|Decl\TraitNode $owner): string
    {
        if (!$owner instanceof Decl\ClassNode || !$owner->isAnonymous()) {
            return $this->declaredName($owner->name());
        }
        $parent = $owner->extends_();
        $interface = $owner->implements_()[0] ?? null;

        return Declaration::anonymous(parent: $parent instanceof NameNode ? $this->className($parent->name()) : null, interface: $interface instanceof NameNode ? $this->className($interface->name()) : null);
    }

    public function attributeName(string $name): string
    {
        return $this->resolve(name: $name, function: false);
    }

    /**
     * Only the namespace-local candidate is returned for unqualified
     * functions without an import. Runtime fallback is not assumed.
     */
    public function functionName(string $name): string
    {
        return $this->resolve(name: $name, function: true);
    }

    private function resolve(string $name, bool $function): string
    {
        $name = strtolower($name);

        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }

        if (str_starts_with($name, 'namespace\\')) {
            return $this->declaredFunction(substr($name, 10));
        }

        $parts = explode(separator: '\\', string: $name, limit: 2);

        if (isset($parts[1])) {
            return isset($this->classes[$parts[0]])
                ? $this->classes[$parts[0]] . '\\' . $parts[1]
                : $this->declaredFunction($name);
        }

        $imports = $function ? $this->functions : $this->classes;

        return $imports[$name] ?? $this->declaredFunction($name);
    }
}
