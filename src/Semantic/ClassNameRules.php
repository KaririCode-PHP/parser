<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Decl;
use KaririCode\Parser\AST\Expr;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\AST\Stmt\CatchNode;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;

/**
 * The class names Zend resolves as it compiles a reference to a class: a
 * fully qualified `\self`, `\parent` or `\static` names no class
 * (zend_resolve_class_name(), "'\self' is an invalid class name"), where
 * Zend resolves the name as written: after `new`, before `::` of a static
 * call, a class constant or a static property (not `::class`), after
 * `instanceof`, in a catch, after `extends` and `implements`, in a trait's
 * use and its adaptations, and as an attribute's name. A type reports it
 * as a type (TypeDeclarationRules), a constant expression as one
 * (ConstantExpressionRules). `namespace\static` and `\Foo\static` are
 * classes Zend accepts.
 *
 * Preconditions: the tree comes from PhpParser.
 * Thread-safety: stateless.
 * Side effects: emits diagnostics to the bag.
 * Example: ClassNameRules::check(node: $new, bag: $bag) reports `new \static`.
 * References: SPEC-001 (9831); zend_compile.c, zend_resolve_class_name(),
 * zend_compile_class_ref(), zend_resolve_const_class_name_reference() and
 * zend_compile_attributes() (php-src 8.4–8.6).
 *
 * @internal
 */
final class ClassNameRules
{
    private const array RELATIVE = ['self' => true, 'parent' => true, 'static' => true];

    private function __construct() {}

    /** Zend's error for the class name $raw, as written, or null for a name it resolves. */
    public static function message(string $raw): ?string
    {
        return \str_starts_with($raw, '\\') && isset(self::RELATIVE[\strtolower(\substr($raw, 1))]) ? "'{$raw}' is an invalid class name" : null;
    }

    /** Reports the first class name $node makes Zend resolve that names no class, in Zend's order. */
    public static function check(Node $node, DiagnosticBag $bag): void
    {
        foreach (self::names($node) as $name) {
            if (self::reported(name: $name, bag: $bag)) {
                return;
            }
        }

        if ($node instanceof Decl\AttributeNode && ($message = self::message($node->name())) !== null) {
            $bag->error(code: DiagnosticCode::INVALID_CLASS_NAME, pass: PassKind::TypeCheck, message: $message, span: $node->span());
        }
    }

    /** Reports $name when it is a class name Zend refuses; whether it did. */
    public static function reported(?Node $name, DiagnosticBag $bag): bool
    {
        if (!$name instanceof Expr\NameNode || $name->attribute('parenthesized') === true) {
            return false;
        }

        $message = self::message($name->name());

        if ($message === null) {
            return false;
        }

        $bag->error(code: DiagnosticCode::INVALID_CLASS_NAME, pass: PassKind::TypeCheck, message: $message, span: $name->span());

        return true;
    }

    /**
     * The class names $node holds, in the order Zend resolves them.
     *
     * @return list<?Node>
     */
    private static function names(Node $node): array
    {
        return match (true) {
            $node instanceof Expr\NewNode, $node instanceof Expr\StaticCallNode => [$node->class_()],
            $node instanceof Expr\ClassConstAccessNode => \strtolower($node->member()) === 'class' ? [] : [$node->class_()],
            $node instanceof Expr\PartialApplicationNode => $node->isStatic() && $node->member() !== null ? [$node->target()] : [],
            $node instanceof CatchNode => $node->types(),
            $node instanceof Decl\ClassNode => [$node->extends_(), ...$node->implements_()],
            $node instanceof Decl\InterfaceNode => $node->extends_(),
            $node instanceof Decl\EnumNode => $node->implements_(),
            $node instanceof Decl\TraitUseNode => self::traitNames($node),
            default => [],
        };
    }

    /**
     * The traits a use names, then the trait of each adaptation and the
     * traits after its `insteadof` (zend_compile_use_trait()).
     *
     * @return list<?Node>
     */
    private static function traitNames(Decl\TraitUseNode $node): array
    {
        $names = $node->traits();

        foreach ($node->adaptations() as $adaptation) {
            if ($adaptation instanceof Decl\TraitPrecedenceNode) {
                $names = [...$names, $adaptation->trait(), ...$adaptation->insteadof()];
            } elseif ($adaptation instanceof Decl\TraitAliasNode) {
                $names[] = $adaptation->trait();
            }
        }

        return $names;
    }
}
