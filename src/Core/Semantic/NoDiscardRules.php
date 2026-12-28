<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl;
use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Core\AST\Stmt\UseGroupNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Core\Parser\ResourceBudget;

/**
 * Conservative PHP 8.5 NoDiscard declaration and direct-call checks.
 *
 * Preconditions: parsed AST; same-file unconditional declarations only;
 * unresolved dynamic dispatch and runtime global fallback are not inferred.
 * Thread-safety: stateless.
 * Side effects: emits errors and warnings, with cooperative checkpoints.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\NoDiscardRules;
 *
 * $source = '<?php #[\NoDiscard] function reserve(): bool { return true; } reserve();';
 * $ast = (new PhpParser())->parse($source)->ast;
 * assert($ast !== null);
 * $bag = new DiagnosticBag();
 *
 * NoDiscardRules::check($ast, $bag, budget: null);
 *
 * assert(count($bag->all()) === 1);
 * ```
 *
 * References: RFC marking_return_value_as_important.
 *
 * @phpstan-type Owner Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode|Decl\TraitNode|null
 *
 * @experimental
 */
final class NoDiscardRules
{
    public static function check(Node $ast, DiagnosticBag $bag, ?ResourceBudget $budget): void
    {
        $index = new NoDiscardIndex();

        foreach (self::sections(ast: $ast, budget: $budget) as [$namespace, $nodes]) {
            self::indexSection(nodes: $nodes, scope: new NoDiscardScope($namespace), index: $index, budget: $budget);
        }

        foreach (self::sections(ast: $ast, budget: $budget) as [$namespace, $nodes]) {
            $scope = new NoDiscardScope($namespace);
            $types = new LocalObjectTypes();

            foreach ($nodes as $node) {
                self::import(node: $node, scope: $scope, budget: $budget);
                self::visit(node: $node, bag: $bag, budget: $budget, context: [$scope, $index, self::initialClassContext($node, $scope), $types, null]);
                self::advanceTypes(node: $node, scope: $scope, lexical: null, types: $types);
            }
        }
    }

    /**
     * Optional second pass on a certified PHP 8.5 unit, after ordinary checks.
     * Does not duplicate an existing diagnostic at the same call span.
     */
    public static function checkFlow(BlockNode $unit, DiagnosticBag $bag): void
    {
        NoDiscardFlowRules::check($unit, $bag);
    }

    /** @return \Generator<int, array{string, list<Node>}, mixed, void> */
    private static function sections(Node $ast, ?ResourceBudget $budget): \Generator
    {
        $namespace = '';
        $nodes = [];

        foreach ($ast->children() as $child) {
            $budget?->checkpoint($child->span());

            if (!$child instanceof Decl\NamespaceNode) {
                $nodes[] = $child;

                continue;
            }

            yield [$namespace, $nodes];
            $nodes = [];
            $namespace = $child->name() ?? '';

            if ($child->attribute('bracedNamespace') === true || $child->statements() !== []) {
                yield [$namespace, $child->statements()];
                $namespace = '';
            }
        }

        yield [$namespace, $nodes];
    }

    /**
     * @param list<Node> $nodes
     */
    private static function indexSection(array $nodes, NoDiscardScope $scope, NoDiscardIndex $index, ?ResourceBudget $budget): void
    {
        foreach ($nodes as $node) {
            $budget?->checkpoint($node->span());
            self::import(node: $node, scope: $scope, budget: $budget);

            if ($node instanceof Decl\FunctionNode) {
                $index->registerFunction($node, $scope);
            } elseif ($node instanceof Decl\ClassNode) {
                $index->methods->register(node: $node, scope: $scope, budget: $budget);
            }
        }
    }

    private static function import(Node $node, NoDiscardScope $scope, ?ResourceBudget $budget): void
    {
        if ($node instanceof Decl\UseNode) {
            $scope->import($node);
        } elseif ($node instanceof UseGroupNode) {
            foreach ($node->uses() as $use) {
                $budget?->checkpoint($use->span());
                $scope->import($use);
            }
        }
    }

    /** @param array{NoDiscardScope, NoDiscardIndex, ?NoDiscardClassContext, ?LocalObjectTypes, Owner} $context */
    private static function visit(Node $node, DiagnosticBag $bag, ?ResourceBudget $budget, array $context): void
    {
        [$scope, $index, $class, $types, $owner] = $context;
        $class = self::nestedClassContext($node, $class);
        $context = [$scope, $index, $class, $types, $owner];
        $budget?->checkpoint($node->span());

        if (self::hasAttribute(node: $node, name: 'nodiscard', scope: $scope)) {
            $message = self::violation(node: $node, scope: $scope, owner: $owner);

            if ($message !== null) {
                $bag->error(code: DiagnosticCode::INVALID_NO_DISCARD, pass: PassKind::TypeCheck, message: $message, span: $node->span());
            }
        }

        if ($node instanceof ExpressionStmtNode) {
            self::checkDiscard(node: $node->expression(), bag: $bag, context: $context, budget: $budget);
        }

        if ($node instanceof BlockNode) {
            self::visitBlock(node: $node, bag: $bag, budget: $budget, context: $context);

            return;
        }

        $owner = self::activeClass(node: $node, owner: $owner);

        foreach (CompiledChildren::of($node) as $child) {
            self::visit(node: $child, bag: $bag, budget: $budget, context: [$scope, $index, $class, null, $owner]);
        }
    }

    /**
     * The class Zend compiles the children of $node in
     * (CG(active_class_entry)): a class-like's own, none in a function
     * declared by name (zend_compile_func_decl_ex()), else $owner.
     *
     * @param Owner $owner
     * @return Owner
     */
    private static function activeClass(Node $node, ?Node $owner): ?Node
    {
        return match (true) {
            $node instanceof Decl\ClassNode, $node instanceof Decl\InterfaceNode, $node instanceof Decl\EnumNode, $node instanceof Decl\TraitNode => $node,
            $node instanceof Decl\FunctionNode => null,
            default => $owner,
        };
    }

    /** @param array{NoDiscardScope, NoDiscardIndex, ?NoDiscardClassContext, ?LocalObjectTypes, Owner} $context */
    private static function visitBlock(BlockNode $node, DiagnosticBag $bag, ?ResourceBudget $budget, array $context): void
    {
        [$scope, $index, $class, , $owner] = $context;
        $types = new LocalObjectTypes();

        foreach ($node->statements() as $statement) {
            self::visit(node: $statement, bag: $bag, budget: $budget, context: [$scope, $index, $class, $types, $owner]);
            self::advanceTypes(node: $statement, scope: $scope, lexical: $class, types: $types);
        }
    }

    private static function advanceTypes(Node $node, NoDiscardScope $scope, ?NoDiscardClassContext $lexical, LocalObjectTypes $types): void
    {
        $types->advance($node, static fn(Node $name): ?string => self::resolveClass(node: $name, scope: $scope, lexical: $lexical));
    }

    public static function hasAttribute(Node $node, string $name, NoDiscardScope $scope): bool
    {
        foreach (self::groups($node) as $group) {
            foreach ($group->attributes() as $attribute) {
                if ($scope->attributeName($attribute->name()) === $name) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<Decl\AttributeGroupNode> */
    private static function groups(Node $node): array
    {
        if ($node instanceof Decl\FunctionNode || $node instanceof Decl\MethodNode) {
            return $node->attributeGroups();
        }

        return $node->syntaxAttributeGroups();
    }

    /**
     * What Zend refuses in #[\NoDiscard] on $node, compiled in the class
     * $owner (CG(active_class_entry)), which names the method and the kind
     * of function in the message.
     *
     * @param Owner $owner
     */
    public static function violation(Node $node, NoDiscardScope $scope, ?Node $owner = null): ?string
    {
        if ($node instanceof Decl\PropertyHookNode) {
            return self::hasAttribute(node: $node, name: 'delayedtargetvalidation', scope: $scope)
                ? null : '#[\NoDiscard] is not supported for property hooks';
        }

        if ($node instanceof Decl\MethodNode && self::magic($node)) {
            $where = $owner === null ? '' : $scope->ownerName($owner) . '::';

            return "Method {$where}{$node->name()} cannot be #[\\NoDiscard]";
        }
        if (!$node instanceof Decl\FunctionNode && !$node instanceof Decl\MethodNode && !$node instanceof Expr\ClosureNode && !$node instanceof Expr\ArrowFunctionNode) {
            return null;
        }

        return self::returnError(node: $node, inClass: $owner !== null);
    }

    /** A function declared by name leaves the class before Zend checks it (zend_compile_func_decl_ex()). */
    private static function returnError(Decl\FunctionNode|Decl\MethodNode|Expr\ClosureNode|Expr\ArrowFunctionNode $node, bool $inClass): ?string
    {
        $type = $node->returnType();
        $kind = $node instanceof Decl\MethodNode || ($inClass && !$node instanceof Decl\FunctionNode) ? 'method' : 'function';

        return $type instanceof Decl\TypeNode ? match (strtolower($type->name())) {
            'void' => "A void {$kind} does not return a value, but #[\\NoDiscard] requires a return value",
            'never' => "A never returning {$kind} does not return a value, but #[\\NoDiscard] requires a return value",
            default => null,
        } : null;
    }

    private static function magic(Decl\MethodNode $node): bool
    {
        return in_array(needle: strtolower($node->name()), haystack: ['__construct', '__destruct', '__clone'], strict: true);
    }

    /** @param array{NoDiscardScope, NoDiscardIndex, ?NoDiscardClassContext, ?LocalObjectTypes, Owner} $context */
    private static function checkDiscard(Node $node, DiagnosticBag $bag, array $context, ?ResourceBudget $budget): void
    {
        [$scope, $index] = $context;
        if ($node instanceof Expr\StaticCallNode || $node instanceof Expr\MethodCallNode) {
            $name = self::methodTarget(node: $node, context: $context, budget: $budget);

            if ($name !== null) {
                self::warnDiscard(node: $node, bag: $bag, name: $name);
            }

            return;
        }

        if (!$node instanceof Expr\FunctionCallNode || !$node->callee() instanceof Expr\NameNode) {
            return;
        }

        $callee = $node->callee();
        $args = $node->arguments();

        if ($callee->attribute('parenthesized') === true || (count($args) === 1 && $args[0] instanceof Expr\VariadicPlaceholderNode)) {
            return;
        }

        $name = $scope->functionName($callee->name());

        if ($index->requiresFunctionResult($name)) {
            self::warnDiscard(node: $node, bag: $bag, name: $name);
        }
    }

    private static function initialClassContext(Node $node, NoDiscardScope $scope): ?NoDiscardClassContext
    {
        return $node instanceof Decl\ClassNode && !$node->isAnonymous()
            ? NoDiscardClassContext::forClass($node, $scope) : null;
    }

    private static function nestedClassContext(Node $node, ?NoDiscardClassContext $class): ?NoDiscardClassContext
    {
        if ($class === null) {
            return null;
        }

        if ($node instanceof Decl\ClassNode) {
            return $node === $class->declaration ? $class : null;
        }

        if ($node instanceof Decl\MethodNode) {
            return $class->inMethod($node->isStatic());
        }

        return self::isContextBoundary($node) ? null : $class;
    }

    private static function isContextBoundary(Node $node): bool
    {
        return $node instanceof Decl\FunctionNode || $node instanceof Expr\ClosureNode
            || $node instanceof Expr\ArrowFunctionNode || $node instanceof Decl\TraitNode
            || $node instanceof Decl\InterfaceNode || $node instanceof Decl\EnumNode
            || $node instanceof Decl\PropertyHookNode;
    }

    /** @param array{NoDiscardScope, NoDiscardIndex, ?NoDiscardClassContext, ?LocalObjectTypes, Owner} $context */
    private static function methodTarget(Expr\StaticCallNode|Expr\MethodCallNode $node, array $context, ?ResourceBudget $budget): ?string
    {
        [$scope, $index, $lexical, $types] = $context;
        $args = $node->arguments();

        if ($node->nameExpression() !== null || (count($args) === 1 && $args[0] instanceof Expr\VariadicPlaceholderNode)) {
            return null;
        }

        $static = $node instanceof Expr\StaticCallNode;
        $name = self::receiverClass(node: $node, scope: $scope, lexical: $lexical, types: $types);

        if ($name === null) {
            return null;
        }

        return $index->methods->requiresResult(class: $name, method: $node->method(), static: $static, budget: $budget)
            ? $name . '::' . strtolower($node->method()) : null;
    }

    private static function receiverClass(Expr\StaticCallNode|Expr\MethodCallNode $node, NoDiscardScope $scope, ?NoDiscardClassContext $lexical, ?LocalObjectTypes $types): ?string
    {
        if ($node instanceof Expr\StaticCallNode) {
            return self::resolveClass(node: $node->class_(), scope: $scope, lexical: $lexical);
        }

        $receiver = $node->object();

        if ($receiver instanceof Expr\NewNode) {
            return self::resolveClass(node: $receiver->class_(), scope: $scope, lexical: $lexical);
        }

        if ($receiver instanceof Expr\VariableNode && $receiver->name() === '$this' && $receiver->nameExpression() === null) {
            return $lexical?->exactReceiver();
        }

        return $types?->resolve($receiver);
    }

    private static function resolveClass(Node $node, NoDiscardScope $scope, ?NoDiscardClassContext $lexical): ?string
    {
        if (!$node instanceof Expr\NameNode || $node->attribute('parenthesized') === true) {
            return null;
        }

        $name = strtolower($node->name());

        return in_array(needle: $name, haystack: ['self', 'parent', 'static'], strict: true)
            ? $lexical?->resolveSpecial($name) : $scope->attributeName($name);
    }

    private static function warnDiscard(Node $node, DiagnosticBag $bag, string $name): void
    {
        $bag->warning(code: DiagnosticCode::DISCARDED_RETURN_VALUE, pass: PassKind::TypeCheck, message: 'The return value of ' . $name . '() is expected to be consumed', span: $node->span());
    }
}
