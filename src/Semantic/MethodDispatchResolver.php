<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Decl\ClassNode;
use KaririCode\Parser\AST\Expr\MethodCallNode;
use KaririCode\Parser\AST\Expr\NameNode;
use KaririCode\Parser\AST\Expr\StaticCallNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\Visibility;

/**
 * Resolves method targets without claiming that executing them is safe.
 *
 * Preconditions: caller supplies certified receiver values and lexical scope;
 * declarations are compiler-valid. No open-world subclass enumeration.
 * Thread-safety: immutable.
 * Side effects: none; no reflection, autoload, magic calls or execution.
 * Example: resolve a bounded union of concrete receiver classes.
 * References: PHP inheritance, method visibility and late static binding.
 *
 * @experimental
 */
final readonly class MethodDispatchResolver
{
    private const int MAX_TARGETS = 16;

    private MethodLookup $lookup;

    public function __construct(private NominalTypeIndex $index)
    {
        $this->lookup = new MethodLookup($index);
    }

    public function instance(MethodCallNode $call, AbstractType $receiver, ?MethodDispatchContext $context = null): ?MethodDispatchResult
    {
        if ($call->isNullSafe() || $call->nameExpression() !== null || !$receiver->isSubtypeOf(AbstractType::of(Kind::Object_))) {
            return null;
        }

        $classes = $receiver->exactClasses();

        if ($classes === null || $classes === [] || count($classes) > self::MAX_TARGETS) {
            return null;
        }

        $scope = self::scope($context);
        $targets = [];

        foreach ($classes as $class) {
            $target = $this->instanceTarget(class: $class, method: strtolower($call->method()), scope: $scope);

            if ($target === null) {
                return null;
            }

            $targets[] = $target;
        }

        return new MethodDispatchResult($targets);
    }

    private function instanceTarget(string $class, string $method, ?string $scope): ?ResolvedMethod
    {
        $lineage = $this->lookup->lineage($class);
        $concrete = $lineage[$class] ?? null;

        if ($lineage === null || $concrete === null || $concrete->isAbstract()) {
            return null;
        }

        $target = $this->lookup->select(lineage: $lineage, method: $method, scope: $scope, instance: true);

        return $this->usable(target: $target, scope: $scope, static: false) ? $target : null;
    }

    /**
     * A caller-certified nominal upper bound can prove a final public method
     * without enumerating unknown subclasses. The called class stays unknown.
     */
    public function finalInstance(string $bound, string $method): ?ResolvedMethod
    {
        $class = NominalNameContext::normalize($bound);
        $lineage = $this->lookup->lineage($class);

        if ($lineage === null) {
            return null;
        }

        $target = $this->lookup->select(lineage: $lineage, method: strtolower($method), scope: null, instance: true);

        if ($target === null || !$this->usable(target: $target, scope: null, static: false)) {
            return null;
        }

        if ($target->declaration->visibility() !== Visibility::Public) {
            return null;
        }

        if ($lineage[$class]->isFinal()) {
            return $target;
        }

        return $target->declaration->isFinal()
            ? new ResolvedMethod(owner: $target->owner, declaration: $target->declaration, calledClass: null) : null;
    }

    public function staticCall(StaticCallNode $call, MethodDispatchContext $context): ?ResolvedMethod
    {
        $name = $call->class_();

        if (!$name instanceof NameNode || $name->attribute('parenthesized') === true || $call->nameExpression() !== null) {
            return null;
        }

        $class = $this->staticClass($name->name(), $context);

        if ($class === null) {
            return null;
        }

        $lineage = $this->lookup->lineage($class);

        if ($lineage === null) {
            return null;
        }

        $scope = self::scope($context);
        $target = $this->lookup->select(lineage: $lineage, method: strtolower($call->method()), scope: $scope, instance: false);

        if ($target === null || !$this->usable(target: $target, scope: $scope, static: true)) {
            return null;
        }

        return new ResolvedMethod(
            owner: $target->owner,
            declaration: $target->declaration,
            calledClass: $this->forwardedClass(name: $name->name(), selected: $class, context: $context),
        );
    }

    private function staticClass(string $name, MethodDispatchContext $context): ?string
    {
        $scope = self::scope($context);
        $owner = $scope === null ? null : $this->index->declaration($scope);

        return match (strtolower($name)) {
            'self' => $owner?->name,
            'parent' => $owner?->parentClass(),
            'static' => $this->validCalledClass($context),
            default => $context->names->resolve($name),
        };
    }

    private function forwardedClass(string $name, string $selected, MethodDispatchContext $context): ?string
    {
        return match (strtolower($name)) {
            'self', 'parent', 'static' => $this->validCalledClass($context),
            default => $selected,
        };
    }

    private function validCalledClass(MethodDispatchContext $context): ?string
    {
        $scope = self::scope($context);
        $called = $context->calledClass;

        if ($scope === null || $called === null || $this->index->isSubtype($called, $scope) !== true) {
            return null;
        }

        $name = NominalNameContext::normalize($called);
        $declaration = $this->index->declaration($name);

        return $declaration !== null && $declaration->node instanceof ClassNode ? $name : null;
    }

    private static function scope(?MethodDispatchContext $context): ?string
    {
        $scope = $context?->scope;

        return $scope === null ? null : NominalNameContext::normalize($scope);
    }

    private function usable(?ResolvedMethod $target, ?string $scope, bool $static): bool
    {
        return $target !== null && !$target->declaration->isAbstract()
            && $target->declaration->body() !== null && $target->declaration->isStatic() === $static
            && $this->lookup->accessible($target, $scope);
    }
}
