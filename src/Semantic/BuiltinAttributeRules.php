<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Decl;
use KaririCode\Parser\AST\Expr;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\AST\Stmt\ConstNode;
use KaririCode\Parser\AST\Stmt\UseGroupNode;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Parser\ResourceBudget;
use KaririCode\Parser\ValueObject\SemanticContext;

/**
 * Checks target constraints for built-in PHP attributes across PHP 8.4-8.6.
 *
 * Preconditions: a parsed AST with resolved lexical namespace sections.
 * Thread-safety: stateless for static entry point; instance state is scoped to one check() call.
 * Side effects: emits diagnostics to the bag without mutating the AST.
 * Example: BuiltinAttributeRules::check(ast: $ast, bag: $bag, context: new SemanticContext()).
 * References: SPEC-001 (9829); Zend/zend_attributes.c (PHP 8.4-8.6).
 *
 * @internal
 */
final class BuiltinAttributeRules
{
    private const int TARGET_CLASS = 1;
    private const int TARGET_FUNCTION = 2;
    private const int TARGET_METHOD = 4;
    private const int TARGET_PROPERTY = 8;
    private const int TARGET_CLASS_CONSTANT = 16;
    private const int TARGET_PARAMETER = 32;
    private const int TARGET_CONSTANT = 64;

    /** @var array<string, string> non-repeatable built-in attributes across PHP 8.4-8.6 */
    private const array NON_REPEATABLE_84 = [
        'attribute' => 'Attribute',
        'override' => 'Override',
        'deprecated' => 'Deprecated',
        'allowdynamicproperties' => 'AllowDynamicProperties',
        'sensitiveparameter' => 'SensitiveParameter',
        'returntypewillchange' => 'ReturnTypeWillChange',
    ];

    /** @var array<string, string> additional non-repeatable built-in attributes from PHP 8.5 */
    private const array NON_REPEATABLE_85 = [
        'nodiscard' => 'NoDiscard',
        'delayedtargetvalidation' => 'DelayedTargetValidation',
    ];

    private function __construct(
        private readonly PhpVersion $version,
        private readonly DiagnosticBag $bag,
        private readonly ?ResourceBudget $budget,
        private readonly bool $deferPhp84PropertyOverride,
    ) {}

    public static function check(
        Node $ast,
        DiagnosticBag $bag,
        SemanticContext $context,
        bool $deferPhp84PropertyOverride = false,
    ): void {
        (new self(
            version: $context->targetVersion,
            bag: $bag,
            budget: $context->budget,
            deferPhp84PropertyOverride: $deferPhp84PropertyOverride,
        ))->walkRoot($ast);
    }

    private function walkRoot(Node $ast): void
    {
        $scope = new NoDiscardScope('');
        foreach ($ast->children() as $child) {
            $this->budget?->checkpoint($child->span());
            if ($child instanceof Decl\NamespaceNode) {
                $scope = new NoDiscardScope($child->name() ?? '');
                if ($child->attribute('bracedNamespace') === true || $child->statements() !== []) {
                    $this->walkSection(nodes: $child->statements(), scope: $scope);
                    $scope = new NoDiscardScope('');
                }
                continue;
            }
            if ($child instanceof Decl\UseNode || $child instanceof UseGroupNode) {
                self::import(node: $child, scope: $scope);
                continue;
            }
            $this->visitNode(node: $child, scope: $scope);
        }
    }

    /** @param list<Node> $nodes */
    private function walkSection(array $nodes, NoDiscardScope $scope): void
    {
        foreach ($nodes as $node) {
            $this->budget?->checkpoint($node->span());
            if ($node instanceof Decl\UseNode || $node instanceof UseGroupNode) {
                self::import(node: $node, scope: $scope);
                continue;
            }
            $this->visitNode(node: $node, scope: $scope);
        }
    }

    private function visitNode(Node $node, NoDiscardScope $scope): void
    {
        $this->budget?->checkpoint($node->span());
        $groups = self::groupsOf($node);
        if ($groups !== []) {
            $this->checkTarget(node: $node, groups: $groups, scope: $scope);
        }
        foreach (CompiledChildren::of($node) as $child) {
            $this->visitNode(node: $child, scope: $scope);
        }
    }

    /** @param list<Decl\AttributeGroupNode> $groups */
    private function checkTarget(Node $node, array $groups, NoDiscardScope $scope): void
    {
        $mask = self::targetMask($node);
        if ($mask === 0) {
            return;
        }
        $delayed = $this->version !== PhpVersion::Php84 && self::hasDelayed($groups, $scope);
        $entries = [];

        foreach ($groups as $group) {
            foreach ($group->attributes() as $attribute) {
                $name = $scope->className($attribute->name());
                $key = strtolower($name);
                $entries[] = [$attribute, $name, $key];
            }
        }

        $counts = array_count_values(array_column($entries, 2));
        foreach ($entries as [$attribute, $name, $key]) {
            $message = $delayed ? null : $this->targetError($name, $mask);
            $message ??= $this->repeatError($name, $counts[$key]);
            $message ??= $delayed || $mask !== self::TARGET_CLASS ? null : $this->validator(name: $key, node: $node, scope: $scope);
            if ($message !== null) {
                $this->bag->error(
                    code: DiagnosticCode::INVALID_ATTRIBUTE_TARGET,
                    pass: PassKind::TypeCheck,
                    message: $message,
                    span: $attribute->span(),
                );

                return;
            }
        }
    }

    private function repeatError(string $name, int $count): ?string
    {
        $key = strtolower($name);
        $builtin = isset(self::NON_REPEATABLE_84[$key])
            || ($this->version !== PhpVersion::Php84 && isset(self::NON_REPEATABLE_85[$key]));

        return $count > 1 && $builtin ? "Attribute \"{$name}\" must not be repeated" : null;
    }

    private function targetError(string $name, int $mask): ?string
    {
        $allowed = match (strtolower($name)) {
            'attribute', 'allowdynamicproperties' => self::TARGET_CLASS,
            'deprecated' => $this->deprecatedAllowed(),
            'override' => $this->overrideMask($mask),
            'sensitiveparameter' => self::TARGET_PARAMETER,
            'returntypewillchange' => self::TARGET_METHOD,
            'nodiscard' => $this->version === PhpVersion::Php84 ? null : self::TARGET_FUNCTION | self::TARGET_METHOD,
            default => null,
        };

        return $allowed === null ? null : self::checkAllowed(name: $name, mask: $mask, allowed: $allowed);
    }

    private function validator(string $name, Node $node, NoDiscardScope $scope): ?string
    {
        if ($name === 'allowdynamicproperties') {
            return $this->checkAllowDynamic($node, $scope);
        }
        if ($this->version === PhpVersion::Php84) {
            return null;
        }
        if ($name === 'deprecated' && !$node instanceof Decl\TraitNode) {
            return 'Cannot apply #[\Deprecated] to ' . self::classLabel($node, $scope);
        }
        if ($name !== 'attribute' || ($node instanceof Decl\ClassNode && !$node->isAbstract())) {
            return null;
        }

        return 'Cannot apply #[\Attribute] to ' . ($node instanceof Decl\ClassNode ? 'abstract ' : '') . self::classLabel($node, $scope);
    }

    private function overrideMask(int $mask): ?int
    {
        // When invoked via PhpTypeChecker, CompileTimeLinker::overriddenProperty()
        // emits diagnostic 9819 for PHP 8.4 property/promoted-parameter #[\Override].
        if ($this->version === PhpVersion::Php84 && $this->deferPhp84PropertyOverride && ($mask & self::TARGET_PROPERTY) !== 0) {
            return null;
        }

        return self::overrideAllowed($this->version);
    }

    private static function overrideAllowed(PhpVersion $version): int
    {
        return match ($version) {
            PhpVersion::Php84 => self::TARGET_METHOD,
            PhpVersion::Php85 => self::TARGET_METHOD | self::TARGET_PROPERTY,
            PhpVersion::Php86 => self::TARGET_METHOD | self::TARGET_PROPERTY | self::TARGET_CLASS_CONSTANT,
        };
    }

    private function deprecatedAllowed(): int
    {
        $allowed = self::TARGET_FUNCTION | self::TARGET_METHOD | self::TARGET_CLASS_CONSTANT;

        return $this->version === PhpVersion::Php84 ? $allowed : $allowed | self::TARGET_CLASS | self::TARGET_CONSTANT;
    }

    private function checkAllowDynamic(Node $node, NoDiscardScope $scope): ?string
    {
        if ($node instanceof Decl\ClassNode && !$node->isReadonly()) {
            return null;
        }

        $prefix = $this->version === PhpVersion::Php84 ? 'Cannot apply #[AllowDynamicProperties] to ' : 'Cannot apply #[\AllowDynamicProperties] to ';

        return $prefix . ($node instanceof Decl\ClassNode ? 'readonly ' : '') . self::classLabel($node, $scope);
    }

    private static function classLabel(Node $node, NoDiscardScope $scope): string
    {
        return match (true) {
            $node instanceof Decl\InterfaceNode => 'interface ' . $scope->declaredName($node->name()),
            $node instanceof Decl\TraitNode => 'trait ' . $scope->declaredName($node->name()),
            $node instanceof Decl\EnumNode => 'enum ' . $scope->declaredName($node->name()),
            $node instanceof Decl\ClassNode => 'class ' . ($node->isAnonymous() ? 'class@anonymous' : $scope->declaredName($node->name())),
            default => '',
        };
    }

    private static function checkAllowed(string $name, int $mask, int $allowed): ?string
    {
        if (($mask & $allowed) !== 0) {
            return null;
        }

        $labels = [];
        foreach ([self::TARGET_CLASS, self::TARGET_FUNCTION, self::TARGET_METHOD, self::TARGET_PROPERTY, self::TARGET_CLASS_CONSTANT, self::TARGET_PARAMETER, self::TARGET_CONSTANT] as $target) {
            if (($allowed & $target) !== 0) {
                $labels[] = self::targetLabel($target);
            }
        }

        return "Attribute \"{$name}\" cannot target " . self::targetLabel($mask) . ' (allowed targets: ' . implode(', ', $labels) . ')';
    }

    private static function targetMask(Node $node): int
    {
        return match (true) {
            $node instanceof Decl\ClassNode,
            $node instanceof Decl\InterfaceNode,
            $node instanceof Decl\TraitNode,
            $node instanceof Decl\EnumNode => self::TARGET_CLASS,
            $node instanceof Decl\FunctionNode,
            $node instanceof Expr\ClosureNode,
            $node instanceof Expr\ArrowFunctionNode => self::TARGET_FUNCTION,
            $node instanceof Decl\MethodNode,
            $node instanceof Decl\PropertyHookNode => self::TARGET_METHOD,
            $node instanceof Decl\PropertyNode => self::TARGET_PROPERTY,
            $node instanceof Decl\ClassConstantNode,
            $node instanceof Decl\EnumCaseNode => self::TARGET_CLASS_CONSTANT,
            $node instanceof Decl\ParamNode => $node->isPromoted()
                ? self::TARGET_PARAMETER | self::TARGET_PROPERTY
                : self::TARGET_PARAMETER,
            $node instanceof ConstNode => self::TARGET_CONSTANT,
            default => 0,
        };
    }

    private static function targetLabel(int $mask): string
    {
        return match ($mask) {
            self::TARGET_CLASS => 'class',
            self::TARGET_FUNCTION => 'function',
            self::TARGET_METHOD => 'method',
            self::TARGET_PROPERTY => 'property',
            self::TARGET_CLASS_CONSTANT => 'class constant',
            self::TARGET_CONSTANT => 'constant',
            default => 'parameter',
        };
    }

    /** @return list<Decl\AttributeGroupNode> */
    private static function groupsOf(Node $node): array
    {
        return match (true) {
            $node instanceof Decl\ClassNode,
            $node instanceof Decl\InterfaceNode,
            $node instanceof Decl\TraitNode,
            $node instanceof Decl\EnumNode,
            $node instanceof Decl\EnumCaseNode,
            $node instanceof Decl\FunctionNode,
            $node instanceof Decl\MethodNode,
            $node instanceof Decl\ParamNode,
            $node instanceof Decl\PropertyNode,
            $node instanceof Decl\ClassConstantNode,
            $node instanceof ConstNode => $node->attributeGroups(),
            default => $node->syntaxAttributeGroups(),
        };
    }

    /** @param list<Decl\AttributeGroupNode> $groups */
    private static function hasDelayed(array $groups, NoDiscardScope $scope): bool
    {
        foreach ($groups as $group) {
            foreach ($group->attributes() as $attribute) {
                if ($scope->attributeName($attribute->name()) === 'delayedtargetvalidation') {
                    return true;
                }
            }
        }

        return false;
    }

    private static function import(Decl\UseNode|UseGroupNode $node, NoDiscardScope $scope): void
    {
        foreach ($node instanceof Decl\UseNode ? [$node] : $node->uses() as $use) {
            $scope->import($use);
        }
    }
}
