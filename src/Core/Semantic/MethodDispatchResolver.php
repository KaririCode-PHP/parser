<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr\MethodCallNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Expr\StaticCallNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\Visibility;

/**
 * Resolves method targets without claiming that executing them is safe.
 *
 * Preconditions: caller supplies certified receiver values and lexical scope;
 * declarations are compiler-valid. No open-world subclass enumeration.
 * Thread-safety: immutable.
 * Side effects: none; no reflection, autoload, magic calls or execution.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Expr\MethodCallNode;
 * use KaririCode\Parser\Core\AST\Stmt\BlockNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\LexicalContextIndex;
 * use KaririCode\Parser\Core\Semantic\MethodDispatchResolver;
 * use KaririCode\Parser\Core\Semantic\NominalTypeIndex;
 *
 * $source = '<?php class Card { function pay() {} } class Pix { function pay() {} } $method->pay();';
 * $ast = (new PhpParser())->parse($source)->ast;
 * assert($ast instanceof BlockNode);
 * $call = $ast->children()[2]->children()[0];
 * assert($call instanceof MethodCallNode);
 * $classes = LexicalContextIndex::fromBlock($ast);
 * assert($classes !== null);
 *
 * $receiver = AbstractType::exactObject('Card')->join(AbstractType::exactObject('Pix'));
 * $resolver = new MethodDispatchResolver(NominalTypeIndex::fromLexicalIndex($classes));
 * $result = $resolver->instance($call, $receiver);
 *
 * assert($result !== null && count($result->targets) === 2);
 * assert($result->targets[1]->key() === 'pix::pay');
 * ```
 *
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
        // A lineage starts at the class it is asked for, keyed by the name
        // exactObject() and NominalNameContext::normalize() both give.
        $lineage = $this->lookup->lineage($class);

        if ($lineage === null || $lineage[$class]->isAbstract()) {
            return null;
        }

        $target = $this->lookup->select(lineage: $lineage, method: $method, privateScope: $scope);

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

        $target = $this->lookup->select(lineage: $lineage, method: strtolower($method));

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
        // A static call takes the called class's method: no lexical private one.
        $target = $this->lookup->select(lineage: $lineage, method: strtolower($call->method()));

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
        // `static` selected the called class already (staticClass()).
        return match (strtolower($name)) {
            'self', 'parent' => $this->validCalledClass($context),
            default => $selected,
        };
    }

    private function validCalledClass(MethodDispatchContext $context): ?string
    {
        $scope = self::scope($context);
        $called = $context->calledClass;

        // A proven subtype is declared. Under a class scope it is a class; under
        // another, classLineage() refuses what is not one before any lookup.
        return $scope === null || $called === null || $this->index->isSubtype($called, $scope) !== true
            ? null : NominalNameContext::normalize($called);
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
