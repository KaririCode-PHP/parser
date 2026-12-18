<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic\Inheritance;

use KaririCode\Parser\Core\AST\Decl;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\UseGroupNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\Severity;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Semantic\CompiledChildren;
use KaririCode\Parser\ValueObject\Diagnostic;
use KaririCode\Parser\ValueObject\SemanticContext;
use KaririCode\Parser\ValueObject\Span;

/**
 * Links classes as Zend does while it compiles a file, and reports what
 * that linking rejects. Zend links a top-level class that implements no
 * interface and uses no trait when its parent is already in the class
 * table, an internal class of the target version or a class linked
 * earlier in the file ("early binding"); a class without a parent it
 * links wherever it is declared. Linking checks the parent's kind, each
 * overriding method against the overridden one (final, static, abstract,
 * visibility, then the signature), the abstract methods left, and
 * `#[\Override]`; a tentative return type of an internal method only
 * deprecates the override. A check that needs a class Zend does not know
 * yet makes Zend link the class at run time, and this pass skip it.
 * After an error of the lexer or the parser nothing is linked: Zend
 * compiles nothing that does not parse, and a recovered tree is not the
 * source. A class with an error already reported inside it is not linked
 * either: Zend stops at that error while it compiles the class. An error
 * Zend reports as it declares a member, before the first of those, is
 * reported where Zend reaches it, ahead of the type checker's errors that
 * come after (DiagnosticBag::insert()).
 *
 * Preconditions: a parsed tree; the internal classes are those of the
 * target version (only those of extensions every build has).
 * Thread-safety: one instance per tree.
 * Side effects: reports errors (INCOMPATIBLE_INHERITANCE) and deprecations
 * (DEPRECATED_SYNTAX) to the bag; observes the resource budget.
 * Example: (new CompileTimeLinker(internals: $internals, bag: $bag, context: $context))->link(ast: $ast, classLikes: $classLikes)
 * References: ADR-018; Zend/zend_compile.c, zend_compile_class_decl();
 * Zend/zend_inheritance.c, zend_try_early_bind(), zend_can_early_bind(),
 * zend_do_inheritance_ex(), do_inheritance_check_on_method(),
 * zend_verify_abstract_class(), zend_inheritance_check_override()
 * (php-src 8.4–8.6).
 *
 * @internal
 */
final class CompileTimeLinker
{
    private readonly ClassTable $classes;

    private readonly UserClasses $reader;

    private readonly Variance $variance;

    private readonly Inheritance $inheritance;

    /** @var list<Decl\ClassNode|Decl\InterfaceNode|Decl\TraitNode|Decl\EnumNode> every class-like, in source order */
    private array $classLikes = [];

    /** The first class-like the statements have not reached. */
    private int $next = 0;

    /** @var list<ClassShape> every user class read, released once the tree is linked */
    private array $read = [];

    private readonly ?ResourceBudget $budget;

    private readonly PhpVersion $version;

    /** @param InternalClasses $internals those of the target version */
    public function __construct(InternalClasses $internals, private readonly DiagnosticBag $bag, SemanticContext $context)
    {
        $this->budget      = $context->budget;
        $this->version     = $context->targetVersion;
        $this->classes     = new ClassTable($internals);
        $this->reader      = new UserClasses(classes: $this->classes, version: $this->version);
        $this->variance    = new Variance(classes: $this->classes, closures: $this->version !== PhpVersion::Php84);
        $this->inheritance = new Inheritance(bag: $bag, variance: $this->variance, version: $this->version);
    }

    /**
     * @param list<Decl\ClassNode|Decl\InterfaceNode|Decl\TraitNode|Decl\EnumNode> $classLikes every
     *        class-like of the tree Zend compiles, as the type checker's walk met them
     */
    public function link(Node $ast, array $classLikes): void
    {
        if (!self::parsed($this->bag)) {
            return;
        }

        usort($classLikes, static fn(Node $a, Node $b): int => $a->span()->startOffset <=> $b->span()->startOffset);
        $this->classLikes = $classLikes;

        try {
            $this->statements(nodes: $ast->children(), scope: new NameScope());
        } finally {
            foreach ($this->read as $class) {
                $class->release();
            }
        }
    }

    /** Whether the source parsed: neither the lexer nor the parser reported an error. */
    private static function parsed(DiagnosticBag $bag): bool
    {
        foreach ($bag->errors() as $error) {
            if ($error->pass === PassKind::Lex || $error->pass === PassKind::Parse) {
                return false;
            }
        }

        return true;
    }

    /** Where the first error already reported inside $node starts, where Zend stops compiling the class; null for none. */
    private function firstError(Node $node): ?int
    {
        $span  = $node->span();
        $first = null;

        foreach ($this->bag->errors() as $error) {
            $offset = $error->span->startOffset;

            if ($offset >= $span->startOffset && $offset < $span->endOffset) {
                $first = \min($first ?? $offset, $offset);
            }
        }

        return $first;
    }

    // ── Compile order ────────────────────────────────────────────────────

    /**
     * Top-level statements, in the order Zend compiles them.
     *
     * @param list<Node> $nodes
     */
    private function statements(array $nodes, NameScope $scope): void
    {
        foreach ($nodes as $node) {
            $this->budget?->checkpoint($node->span());

            if ($node instanceof Decl\NamespaceNode) {
                $scope = $this->namespace($node);
            } elseif ($node instanceof Decl\UseNode || $node instanceof UseGroupNode) {
                foreach ($node instanceof Decl\UseNode ? [$node] : $node->uses() as $use) {
                    $scope->import($use);
                }
            } else {
                $this->statement(node: $node, scope: $scope);
            }
        }
    }

    /**
     * A top-level statement: the class-likes nested in it first (in
     * function bodies, blocks, method bodies and expressions, where Zend
     * links only those without a parent), then itself when it declares one.
     */
    private function statement(Node $node, NameScope $scope): void
    {
        $end = $node->span()->endOffset;

        while (isset($this->classLikes[$this->next]) && $this->classLikes[$this->next]->span()->startOffset < $end) {
            $nested = $this->classLikes[$this->next++];

            if ($nested !== $node) {
                $this->declare(node: $nested, scope: $scope, toplevel: false);
            }
        }

        if (self::isClassLike($node)) {
            $this->declare(node: $node, scope: $scope, toplevel: true);
        }
    }

    /**
     * A namespace declaration: a braced one compiles its statements and
     * leaves the global namespace after it; the scope of what follows.
     */
    private function namespace(Decl\NamespaceNode $node): NameScope
    {
        $scope = new NameScope((string) $node->name());

        if ($node->attribute('bracedNamespace') !== true && $node->statements() === []) {
            return $scope;
        }

        $this->statements(nodes: $node->statements(), scope: $scope);

        return new NameScope();
    }

    /**
     * zend_compile_class_decl(), from the point the class entry is
     * complete: the first error of a member's declaration (UserClasses),
     * unless one reported inside the class comes before it, then, without
     * an error, the class linked.
     */
    private function declare(Decl\ClassNode|Decl\InterfaceNode|Decl\TraitNode|Decl\EnumNode $node, NameScope $scope, bool $toplevel): void
    {
        $first                    = $this->bag->isEmpty() ? null : $this->firstError($node);
        [$class, $simple, $error] = $this->reader->read(node: $node, scope: $scope);
        $this->read[]             = $class;

        if ($error !== null) {
            if ($first === null || $error[3] < $first) {
                $this->bag->insert(diagnostic: new Diagnostic(code: $error[2], severity: Severity::Error, pass: PassKind::TypeCheck, message: $error[0], span: $error[1]), offset: $error[3]);
            }

            return;
        }

        if ($first === null && $this->compiled($class) && $simple) {
            $this->linkSimple(class: $class, toplevel: $toplevel);
        }
    }

    /**
     * The checks Zend makes on every class it compiles, before it links
     * any: on 8.4 `#[\Override]` on a property, then the abstract methods
     * of a class that may not have any. True when they pass.
     */
    private function compiled(ClassShape $class): bool
    {
        if ($this->version === PhpVersion::Php84 && $this->overriddenProperty($class)) {
            return false;
        }

        return !$class->abstract || $class->is(ClassShape::ABSTRACT | ClassShape::INTERFACE | ClassShape::TRAIT) || $this->inheritance->verifyOwnAbstract($class->complete());
    }

    /**
     * A class Zend links while it compiles the file: below a parent the
     * class table holds (early binding, top level only), or without a
     * parent, registered at the top level.
     */
    private function linkSimple(ClassShape $class, bool $toplevel): void
    {
        if ($class->parentName !== null) {
            $parent = $toplevel ? $this->classes->find($class->parentName) : null;

            if ($parent !== null) {
                $this->earlyBind(class: $class, parent: $parent);
            }

            return;
        }

        if ($toplevel) {
            $this->classes->register($class);
        }

        $this->inheritance->checkOwnOverrides($class);
    }

    /**
     * PHP 8.4: `#[\Override]` targets methods only, which Zend checks as it
     * compiles the property; reported, true.
     */
    private function overriddenProperty(ClassShape $class): bool
    {
        $property = $class->overrides[1];

        if ($property === null) {
            return false;
        }

        $target = $property[2] ? 'parameter' : 'property';
        $this->bag->error(code: DiagnosticCode::INCOMPATIBLE_INHERITANCE, pass: PassKind::TypeCheck, message: "Attribute \"Override\" cannot target {$target} (allowed targets: method)", span: $property[1] ?? Span::zero());

        return true;
    }

    // ── Early binding ────────────────────────────────────────────────────

    /** zend_try_early_bind(). */
    private function earlyBind(ClassShape $class, ClassShape $parent): void
    {
        // The parent answers lookups through the child while it links,
        // as unlinked_instanceof() finds it by its name.
        $class->complete()->parent = $parent->complete();
        $status        = $this->earlyBindStatus(class: $class, parent: $parent);

        if ($status === InheritanceStatus::Unresolved || !$this->classes->register($class)) {
            $class->parent = null;

            return;
        }

        $this->inheritance->inherit(class: $class, parent: $parent, checked: $status === InheritanceStatus::Success);
    }

    /** zend_can_early_bind(): the checks, silent; Unresolved keeps the class for run time. */
    private function earlyBindStatus(ClassShape $class, ClassShape $parent): InheritanceStatus
    {
        $overall = $this->earlyBindMethodsStatus(class: $class, parent: $parent);

        if ($overall === InheritanceStatus::Error || $overall === InheritanceStatus::Unresolved) {
            return $overall;
        }

        if ($class->properties !== []) {
            $status = self::members(inherited: $parent->properties, own: $class->properties, compatible: $this->variance->propertyTypes(...));

            if ($status !== InheritanceStatus::Success) {
                return $status;
            }
        }

        if ($class->constants !== []) {
            $status = self::members(inherited: $parent->constants, own: $class->constants, compatible: $this->variance->constantTypes(...));

            if ($status !== InheritanceStatus::Success) {
                return $status;
            }
        }

        return $overall;
    }

    /** Checks own overriding methods for earlyBindStatus(); O(1) when the child declares at most one method. */
    private function earlyBindMethodsStatus(ClassShape $class, ClassShape $parent): InheritanceStatus
    {
        if ($class->methods === [] || $parent->methods === []) {
            return InheritanceStatus::Success;
        }

        if (\count($class->methods) === 1) {
            $key = \array_key_first($class->methods);

            return isset($parent->methods[$key])
                ? $this->inheritance->compare(child: $class->methods[$key], parent: $parent->methods[$key], check: true)[0]
                : InheritanceStatus::Success;
        }

        $overall = InheritanceStatus::Success;

        foreach ($parent->methods as $key => $method) {
            if (!isset($class->methods[$key])) {
                continue;
            }

            [$status] = $this->inheritance->compare(child: $class->methods[$key], parent: $method, check: true);

            if ($status === InheritanceStatus::Warning) {
                $overall = $status;
            } elseif ($status !== InheritanceStatus::Success) {
                return $status;
            }
        }

        return $overall;
    }

    /**
     * The typed, non-private members of the parent against the typed ones
     * of the child of the same names.
     *
     * @param array<string, MemberShape>                            $inherited
     * @param array<string, MemberShape>                            $own
     * @param \Closure(MemberShape, MemberShape): InheritanceStatus $compatible
     */
    private static function members(array $inherited, array $own, \Closure $compatible): InheritanceStatus
    {
        if ($inherited === [] || $own === []) {
            return InheritanceStatus::Success;
        }

        if (\count($own) === 1) {
            $name = \array_key_first($own);

            return isset($inherited[$name])
                ? self::checkMember(child: $own[$name], member: $inherited[$name], compatible: $compatible)
                : InheritanceStatus::Success;
        }

        foreach ($inherited as $name => $member) {
            $status = isset($own[$name])
                ? self::checkMember(child: $own[$name], member: $member, compatible: $compatible)
                : InheritanceStatus::Success;

            if ($status !== InheritanceStatus::Success) {
                return $status;
            }
        }

        return InheritanceStatus::Success;
    }

    /** @param \Closure(MemberShape, MemberShape): InheritanceStatus $compatible */
    private static function checkMember(MemberShape $child, MemberShape $member, \Closure $compatible): InheritanceStatus
    {
        if ($child->type === null || $member->type === null || $member->is(MethodShape::PRIVATE)) {
            return InheritanceStatus::Success;
        }

        return $compatible($child, $member);
    }

    /** @phpstan-assert-if-true Decl\ClassNode|Decl\InterfaceNode|Decl\TraitNode|Decl\EnumNode $node */
    private static function isClassLike(Node $node): bool
    {
        return $node instanceof Decl\ClassNode || $node instanceof Decl\InterfaceNode || $node instanceof Decl\TraitNode || $node instanceof Decl\EnumNode;
    }
}
