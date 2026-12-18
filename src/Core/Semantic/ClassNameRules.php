<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl;
use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\CatchNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\AbstractTypeKind;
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
 * (ConstantExpressionRules). `\Foo\static` is a class Zend accepts.
 *
 * A relative `namespace\self`, `namespace\parent` or `namespace\static`
 * is the string after `namespace\` to Zend (zend_language_scanner.l), read
 * by its fetch type where Zend asks for one first: no class where Zend
 * resolves the name before anything else (a class constant, an attribute:
 * "'namespace\self' is an invalid class name"), a reserved word after
 * `extends`, `implements` and in a trait's use
 * (zend_resolve_const_class_name_reference()), a bad class name in a catch
 * (zend_is_const_default_class_ref()). After `new`, before `::` of a static
 * call or a static property, and after `instanceof`, it needs the class
 * scope it names, as `self` does.
 *
 * Preconditions: the tree comes from PhpParser.
 * Thread-safety: stateless.
 * Side effects: emits diagnostics to the bag.
 * Example: ClassNameRules::check(node: $new, bag: $bag, scope: 0) reports `new \static`.
 * References: SPEC-001 (9831); zend_compile.c, zend_resolve_class_name(),
 * zend_compile_class_ref(), zend_resolve_const_class_name_reference() and
 * zend_compile_attributes() (php-src 8.4–8.6).
 *
 * @internal
 */
final class ClassNameRules
{
    private const array RELATIVE = ['self' => true, 'parent' => true, 'static' => true];

    /** A reference Zend reads by its fetch type first: check the active callable scope. */
    private const string REFERENCE = '';

    /** A name Zend resolves before anything else (zend_resolve_class_name_ast()). */
    private const string RESOLVED = 'resolved';

    private const string CLASS_LITERAL = 'class literal';

    private const string CATCH = 'catch';

    private function __construct() {}

    /** Zend's error for the class name $raw, as written, or null for a name it resolves. */
    public static function message(string $raw): ?string
    {
        return \str_starts_with($raw, '\\') && isset(self::RELATIVE[\strtolower(\substr($raw, 1))]) ? "'{$raw}' is an invalid class name" : null;
    }

    /**
     * Zend's error for the class name $raw, as written, where Zend resolves
     * it before anything else (zend_resolve_class_name()): a relative
     * `namespace\self` names no class either.
     */
    public static function resolvedMessage(string $raw): ?string
    {
        $relative = self::relative($raw);

        return $relative === null ? self::message($raw) : "'namespace\\{$relative}' is an invalid class name";
    }

    /** The prefix Zend's scanner drops from a name: `\` (fully qualified) or `namespace\` (relative). */
    public static function prefixLength(string $raw): int
    {
        if (\str_starts_with($raw, '\\')) {
            return 1;
        }

        return \strncasecmp(string1: $raw, string2: 'namespace\\', length: 10) === 0 ? 10 : 0;
    }

    /** Reports the first class name $node makes Zend resolve that names no class, in Zend's order. */
    public static function check(Node $node, DiagnosticBag $bag, int $scope): void
    {
        foreach (self::names($node) as [$name, $kind]) {
            if (self::reported(name: $name, bag: $bag, scope: $scope, kind: $kind)) {
                return;
            }
        }

        if ($node instanceof Decl\AttributeNode && ($message = self::resolvedMessage($node->name())) !== null) {
            $bag->error(code: DiagnosticCode::INVALID_CLASS_NAME, pass: PassKind::TypeCheck, message: $message, span: $node->span());
        }
    }

    /** Reports $name when it is a class name Zend refuses where it stands ($kind); whether it did. */
    public static function reported(?Node $name, DiagnosticBag $bag, int $scope, string $kind = self::REFERENCE): bool
    {
        if (!$name instanceof Expr\NameNode || $name->attribute('parenthesized') === true) {
            return false;
        }

        $message = self::kindMessage(raw: $name->name(), kind: $kind, scope: $scope);

        if ($message === null) {
            return false;
        }

        $bag->error(code: DiagnosticCode::INVALID_CLASS_NAME, pass: PassKind::TypeCheck, message: $message, span: $name->span());

        return true;
    }

    /** The self, parent or static a relative name holds, as written, or null. */
    private static function relative(string $raw): ?string
    {
        $name = \substr($raw, 10);

        return self::prefixLength($raw) === 10 && isset(self::RELATIVE[\strtolower($name)]) ? $name : null;
    }

    /**
     * Zend's error for $raw where it stands ($kind). `X::class` reads the
     * fetch type of the string, whatever its prefix
     * (zend_try_compile_const_expr_resolve_class_name()). Elsewhere a fully
     * qualified name is a class Zend resolves; `self`, `parent` and `static`
     * need the class scope they name where Zend reads the fetch type first,
     * and a relative one has the error of where it stands.
     */
    private static function kindMessage(string $raw, string $kind, int $scope): ?string
    {
        $prefix = self::prefixLength($raw);
        $fetch = \strtolower(\substr($raw, $prefix));
        $relative = self::relative($raw);

        return match (true) {
            $kind === self::CLASS_LITERAL => TypeDeclarationRules::scopeViolation(name: $fetch, classScope: $scope),
            $prefix === 1 => self::message($raw),
            $kind === self::REFERENCE, $relative === null => TypeDeclarationRules::scopeViolation(name: $fetch, classScope: $scope),
            $kind === self::RESOLVED => "'namespace\\{$relative}' is an invalid class name",
            $kind === self::CATCH => 'Bad class name in the catch statement',
            default => "Cannot use \"{$relative}\" as {$kind}, as it is reserved",
        };
    }

    /**
     * The class names $node holds, in the order Zend resolves them, each
     * with how Zend reads it.
     *
     * @return list<array{?Node, string}>
     */
    private static function names(Node $node): array
    {
        return match (true) {
            $node instanceof Expr\NewNode, $node instanceof Expr\StaticCallNode => [[$node->class_(), self::REFERENCE]],
            $node instanceof Expr\ClassConstAccessNode => self::constantNames($node),
            $node instanceof Expr\PartialApplicationNode => $node->isStatic() ? [[$node->target(), self::REFERENCE]] : [],
            $node instanceof CatchNode => self::each(names: $node->types(), kind: self::CATCH),
            $node instanceof Decl\ClassNode => [[$node->extends_(), 'class name'], ...self::each(names: $node->implements_(), kind: 'interface name')],
            $node instanceof Decl\InterfaceNode => self::each(names: $node->extends_(), kind: 'interface name'),
            $node instanceof Decl\EnumNode => self::each(names: $node->implements_(), kind: 'interface name'),
            $node instanceof Decl\TraitUseNode => self::each(names: self::traitNames($node), kind: 'trait name'),
            default => [],
        };
    }

    /**
     * @param list<?Node> $names
     * @return list<array{?Node, string}>
     */
    private static function each(array $names, string $kind): array
    {
        return \array_map(static fn(?Node $name): array => [$name, $kind], $names);
    }

    /**
     * A class constant's class: Zend resolves it before anything else where
     * the constant's name is one it holds as written (zend_compile_class_const());
     * a static property's, or one by a dynamic name, it reads by its fetch
     * type. `X::class` checks scope without resolving a qualified name.
     *
     * @return list<array{?Node, string}>
     */
    private static function constantNames(Expr\ClassConstAccessNode $node): array
    {
        $member = $node->member();
        if (\strtolower($member) === 'class') {
            return [[$node->class_(), self::CLASS_LITERAL]];
        }
        $name = $node->nameExpression();
        $resolved = !\str_starts_with($member, '$') && ($name === null || ConstantExpressionRules::parsedType($name) === AbstractTypeKind::String_);

        return [[$node->class_(), $resolved ? self::RESOLVED : self::REFERENCE]];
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
                $names[] = $adaptation->trait();
                array_push($names, ...$adaptation->insteadof());
            } elseif ($adaptation instanceof Decl\TraitAliasNode) {
                $names[] = $adaptation->trait();
            }
        }

        return $names;
    }
}
