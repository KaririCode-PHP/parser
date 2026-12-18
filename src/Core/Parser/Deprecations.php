<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Parser;

use KaririCode\Parser\Core\AST\Decl;
use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PropertyHookKind;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Token\TokenCursor;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;

/**
 * The deprecations PHP's compiler raises while it compiles a source
 * (E_DEPRECATED at compile time), noted by the syntax pass with the
 * version that deprecates each and reported, as warnings, for the
 * target versions that have them (ADR-016): parameters made required
 * or implicitly nullable, `${}` interpolation, reserved class, function,
 * constant, alias and type names, class constants and enum cases called
 * `namespace`, the backtick operator, non-canonical casts, `case X;`,
 * returns from finally, values returned from or yielded in constructors
 * and destructors, nullable __debugInfo() return types and by-reference
 * returns from void functions.
 *
 * The parser enters the body of each class-like declaration and of each
 * constructor and destructor, and of a function nested in one, so that the
 * members, returns and yields in them are noted as they are parsed.
 *
 * Preconditions: the parser notes each construct once, when complete, and
 * leaves each body it enters.
 * Thread-safety: not thread-safe; one parser owns one instance.
 * Side effects: report() adds warnings to a bag.
 * Example: Deprecations::report(tree: $ast, target: PhpVersion::Php86, bag: $bag).
 * References: PHP 8.4, 8.5 and 8.6 migration guides; zend_compile.c.
 *
 * @internal
 */
final class Deprecations
{
    private const array RANK = ['Php84' => 84, 'Php85' => 85, 'Php86' => 86];

    /** Class-like names PHP reserves, lowercase: `_` since 8.4, `let` and `is` since 8.6. */
    public const array CLASS_NAMES = ['_' => PhpVersion::Php84, 'let' => PhpVersion::Php86, 'is' => PhpVersion::Php86];

    /**
     * The last segment of a type name PHP deprecates (zend_assert_valid_class_name()),
     * by the version that does for a name with no namespace: `_` since 8.4,
     * `let` and `is`, matched case-insensitively there, since 8.6. PHP 8.6
     * deprecates them in a namespace too, `let` and `is` in lower case.
     */
    private const array TYPE_NAMES = ['_' => PhpVersion::Php84, 'let' => PhpVersion::Php86, 'is' => PhpVersion::Php86];

    /** Function names PHP 8.6 reserves, lowercase. */
    public const array FUNCTION_NAMES = ['readonly' => true, 'let' => true, 'is' => true];

    /** Names an import may not bind (PHP 8.6), lowercase, by import type. */
    public const array ALIASES = [
        'class'    => ['let' => true, 'is' => true, '_' => true],
        'function' => ['let' => true, 'is' => true],
        'const'    => ['let' => true, 'is' => true, '_' => true],
    ];

    /** Non-canonical casts (PHP 8.5) and their canonical names. */
    private const array CASTS = ['integer' => 'int', 'boolean' => 'bool', 'double' => 'float', 'binary' => 'string'];

    /** What PHP calls a constructor and a destructor, by the method's lowercase name. */
    public const array STRUCTORS = ['__construct' => 'constructor', '__destruct' => 'destructor'];

    private const array ARTICLES = ['class' => 'a', 'interface' => 'an', 'trait' => 'a', 'enum' => 'an'];

    /**
     * The notes of the parse: each deprecation with the version that
     * deprecates it, and each hook error Zend's compiler reports with null
     * in its place (noteHookError()).
     *
     * @var list<array{?PhpVersion, string, Span}>
     */
    private array $notes = [];

    /** What PHP calls the class-like declaration whose body is being parsed (enterClass()). */
    private string $kind = 'class';

    /** The name of that declaration, with its namespace. */
    private string $class = '';

    /**
     * What PHP calls the constructor or destructor whose own body is being
     * parsed; null outside one, and inside the functions and classes nested
     * in one (enterFunction(), enterClass()).
     */
    public private(set) ?string $structor = null;

    /** Whether the constructor or destructor being parsed yields already. */
    private bool $generator = false;

    /**
     * The class imports of the namespace being parsed: the imported name,
     * without a leading backslash (UseNode), by lowercase alias.
     *
     * @var array<string, string>
     */
    private array $imports = [];

    /** The namespace being parsed, '' for the global one (enterNamespace()). */
    private string $namespace = '';

    /**
     * The imports of $imports whose last segment TYPE_NAMES lists, in any
     * case. While there is none, an unqualified type name resolves to a
     * deprecated one only when it is one, which no name longer than three
     * bytes is: noteTypeName() reads nothing else then.
     *
     * @var list<string>
     */
    private array $deprecatedImports = [];

    /**
     * Above zero inside an operand Zend does not compile (ExpressionParser):
     * the deprecations its compiler raises stay out; the one its scanner
     * raises (noteCast()) does not.
     */
    public int $dead = 0;

    /** A deprecation Zend's compiler raises. */
    private function note(PhpVersion $since, string $message, Span $span): void
    {
        if ($this->dead === 0) {
            $this->notes[] = [$since, $message, $span];
        }
    }

    /** A deprecation Zend's scanner raises, compiled or not. */
    private function noteParsed(PhpVersion $since, string $message, Span $span): void
    {
        $this->notes[] = [$since, $message, $span];
    }

    /**
     * A hook error Zend's compiler reports and its grammar does not: a name
     * other than get and set, an empty hook list. A tree carries it with
     * the deprecations, for a parse without PhpTypeChecker to report
     * (reportHookErrors()); like them, none from an operand Zend does not
     * compile.
     */
    public function noteHookError(string $message, Span $span): void
    {
        if ($this->dead === 0) {
            $this->notes[] = [null, $message, $span];
        }
    }

    /**
     * The notes taken since the last take.
     *
     * @return list<array{?PhpVersion, string, Span}>
     */
    public function take(): array
    {
        $notes          = $this->notes;
        $this->notes     = $this->imports = $this->deprecatedImports = [];
        $this->namespace = '';
        $this->structor  = null;

        return $notes;
    }

    /** The deprecations noted on the root of $tree that $target has, as warnings. */
    public static function report(Node $tree, PhpVersion $target, DiagnosticBag $bag): void
    {
        /** @var list<array{?PhpVersion, string, Span}> $notes Node's attribute bag holds mixed; PhpParser writes 'deprecations' as this list (E-077). */
        $notes = $tree->attribute('deprecations') ?? [];

        foreach ($notes as [$since, $message, $span]) {
            if ($since !== null && self::RANK[$since->name] <= self::RANK[$target->name]) {
                $bag->warning(code: DiagnosticCode::DEPRECATED_SYNTAX, pass: PassKind::Parse, message: $message, span: $span);
            }
        }
    }

    /**
     * The hook errors noted on $tree (noteHookError()), as errors of the
     * parse, when $bag holds no error yet: Zend compiles nothing that does
     * not parse, and the errors of the parse come first.
     */
    public static function reportHookErrors(Node $tree, DiagnosticBag $bag): void
    {
        if ($bag->errorCount() > 0) {
            return;
        }

        /** @var list<array{?PhpVersion, string, Span}> $notes Node's attribute bag holds mixed; PhpParser writes 'deprecations' as this list (E-077). */
        $notes = $tree->attribute('deprecations') ?? [];

        foreach (\array_filter($notes, static fn(array $note): bool => $note[0] === null) as [, $message, $span]) {
            $bag->error(code: DiagnosticCode::INVALID_PROPERTY_HOOK, pass: PassKind::Parse, message: $message, span: $span);
        }
    }

    // ── Declarations ─────────────────────────────────────────────────────

    /**
     * The body of a class-like declaration starts: what PHP calls it
     * ('class', 'interface', 'trait', 'enum') and its name, with its
     * namespace. Returns the state around it, which leave() restores.
     *
     * @return array{string, string, ?string, bool}
     */
    public function enterClass(string $kind, string $class): array
    {
        $outer          = [$this->kind, $this->class, $this->structor, $this->generator];
        $this->kind     = $kind;
        $this->class    = $class;
        $this->structor = null;

        return $outer;
    }

    /** The class-like the parse is in, as enterClass() named it; '' outside one. */
    public function className(): string
    {
        return $this->class;
    }

    /**
     * The body of a constructor or destructor starts, by what PHP calls it,
     * or that of a function nested in one (null). Returns the state around
     * it, which leave() restores.
     *
     * @return array{string, string, ?string, bool}
     */
    public function enterFunction(?string $structor): array
    {
        $outer           = [$this->kind, $this->class, $this->structor, $this->generator];
        $this->structor  = $structor;
        $this->generator = false;

        return $outer;
    }

    /**
     * A body entered ends: the state around it, as enterClass() or
     * enterFunction() returned it, holds again.
     *
     * @param array{string, string, ?string, bool} $outer
     */
    public function leave(array $outer): void
    {
        [$this->kind, $this->class, $this->structor, $this->generator] = $outer;
    }

    /**
     * The name of a class, interface, trait or enum, the token just
     * consumed: one of CLASS_NAMES, in its lowercase form $lower.
     */
    public function noteClassName(string $kind, string $lower, TokenCursor $cursor): void
    {
        $since   = self::CLASS_NAMES[$lower];
        $version = $since === PhpVersion::Php84 ? '8.4' : '8.6';
        $this->note(since: $since, message: 'Using "' . $lower . '" as ' . self::ARTICLES[$kind] . ' ' . $kind . ' name is deprecated since ' . $version, span: $cursor->previousSpan());
    }

    /** The name of a function declaration, one of FUNCTION_NAMES, the token just consumed. */
    public function noteFunctionName(string $name, TokenCursor $cursor): void
    {
        $this->note(since: PhpVersion::Php86, message: 'Calling a function "' . $name . '" is deprecated since 8.6', span: $cursor->previousSpan());
    }

    /** A namespace starts or a braced one ends: no import holds (zend_reset_import_tables()). */
    public function enterNamespace(string $namespace = ''): void
    {
        $this->imports   = $this->deprecatedImports = [];
        $this->namespace = $namespace;
    }

    /**
     * A class name as written, as Zend resolves it where the parse is
     * (zend_resolve_class_name()): fully qualified, relative to the
     * namespace, through the class imports by its first segment, or in the
     * namespace.
     */
    public function resolveClassName(string $written): string
    {
        if (\str_starts_with($written, '\\')) {
            return \substr($written, 1);
        }

        if (\strncasecmp(string1: $written, string2: 'namespace\\', length: 10) === 0) {
            $written = \substr($written, 10);
        } else {
            $cut    = \strpos($written, '\\');
            $import = $this->imports[\strtolower($cut === false ? $written : \substr(string: $written, offset: 0, length: $cut))] ?? null;

            if ($import !== null) {
                return $cut === false ? $import : $import . \substr($written, $cut);
            }
        }

        return $this->namespace === '' ? $written : $this->namespace . '\\' . $written;
    }

    /** An import that binds $bound, its alias or the last segment of its name. */
    public function import(Decl\UseNode $use, string $bound): void
    {
        if ($use->type() === 'class') {
            $name                                = $use->name();
            $this->imports[\strtolower($bound)] = $name;
            $cut                                 = \strrpos($name, '\\');

            if (isset(self::TYPE_NAMES[\strtolower($cut === false ? $name : \substr($name, $cut + 1))])) {
                $this->deprecatedImports[] = $name;
            }
        }
    }

    /**
     * A class type of a declaration, in $namespace (zend_compile_single_typename()):
     * the name it resolves to is deprecated if its last segment is one
     * TYPE_NAMES lists, case-insensitively for a name with no namespace.
     */
    public function noteTypeName(Decl\TypeNode $type, string $namespace): void
    {
        $written = $type->name();

        // A qualified name, an import that may resolve to a name TYPE_NAMES
        // lists, or an unqualified name it lists (max 3 bytes): no other name is one.
        if ($this->deprecatedImports !== [] || (\strlen($written) <= 3 && isset(self::TYPE_NAMES[\strtolower($written)])) || \str_contains($written, '\\')) {
            $this->noteResolvedTypeName(type: $type, written: $written, namespace: $namespace);
        }
    }

    /** noteTypeName() for a name that may resolve to one TYPE_NAMES lists. */
    private function noteResolvedTypeName(Decl\TypeNode $type, string $written, string $namespace): void
    {
        [$name, $prefixed] = $this->resolve($written, $namespace);
        $cut               = \strrpos($name, '\\');
        $qualified         = $prefixed || $cut !== false;
        $last              = $cut === false ? $name : \substr($name, $cut + 1);
        $word              = $qualified ? $last : \strtolower($last);
        $since             = self::TYPE_NAMES[$word] ?? null;

        if ($since !== null) {
            $this->note(since: $qualified ? PhpVersion::Php86 : $since, message: 'Using "' . $word . '" as a type name is deprecated since ' . ($word === '_' ? '8.4' : '8.6'), span: $type->span());
        }
    }

    /**
     * What PHP resolves a type name to (zend_resolve_class_name()), as far as
     * the check needs: the name, without the current namespace, and whether
     * that namespace prefixes it. An alias, which has no backslash, gives
     * its import; a leading backslash names a global class; `namespace\`
     * is the current namespace.
     *
     * @return array{string, bool}
     */
    private function resolve(string $written, string $namespace): array
    {
        $import = $this->imports[\strtolower($written)] ?? null;

        if ($import !== null) {
            return [$import, false];
        }

        if (\str_starts_with($written, '\\')) {
            return [\substr($written, 1), false];
        }

        $relative = \strncasecmp(string1: $written, string2: 'namespace\\', length: 10) === 0;

        return [$relative ? \substr($written, 10) : $written, $namespace !== ''];
    }

    /** An import that binds $bound, its alias or the last segment of its name: one of ALIASES for its type. */
    public function noteUse(Decl\UseNode $use, string $bound): void
    {
        $type = $use->type();
        $this->note(since: PhpVersion::Php86, message: 'Using "' . $bound . '" as a ' . ($type === 'const' ? 'constant' : $type) . ' name is deprecated' . ($type === 'class' ? '' : ' since 8.6'), span: $use->span());
    }

    /** A class constant or an enum case called `namespace` (case-insensitively), in the declaration entered. */
    public function noteNamespaceConstant(Decl\ClassConstantNode|Decl\EnumCaseNode $constant): void
    {
        $this->note(since: PhpVersion::Php86, message: "Declaring {$this->kind} constant called 'namespace' is deprecated", span: $constant->span());
    }

    /**
     * The return type of a function, method or closure, and whether it
     * returns by reference: void is deprecated there since PHP 8.1
     * (zend_compile_params()). Like the parameter messages, the message
     * leaves out the function PHP names before it.
     */
    public function noteReference(bool $byRef, ?Node $returnType): void
    {
        if ($byRef && $returnType instanceof Decl\TypeNode && \strtolower($returnType->name()) === 'void') {
            $this->note(since: PhpVersion::Php84, message: 'Returning by reference from a void function is deprecated', span: $returnType->span());
        }
    }

    /**
     * A hook, by reference or not: Zend gives a set hook the return type
     * void (zend_compile_property_hooks()), and deprecates returning one by
     * reference (`&set`) as it compiles it (zend_compile_params()), PHP 8.4
     * on.
     */
    public function noteHookReference(PropertyHookKind $kind, bool $byRef, Span $span): void
    {
        if ($byRef && $kind === PropertyHookKind::Set) {
            $this->note(since: PhpVersion::Php84, message: 'Returning by reference from a void function is deprecated', span: $span);
        }
    }

    /** A __debugInfo() method (case-insensitively), in the declaration entered: one that may return null. */
    public function noteDebugInfo(Decl\MethodNode $method): void
    {
        if (self::isNullableArray($method->returnType())) {
            $this->note(since: PhpVersion::Php86, message: "Returning null from {$this->class}::__debugInfo() is deprecated, make the return type non-nullable and return an empty array instead", span: $method->span());
        }
    }

    /**
     * A parameter list: a parameter with a default before the last
     * required one is required; `T $x = null` makes T nullable.
     *
     * @param list<Decl\ParamNode> $params
     */
    public function noteParameters(array $params): void
    {
        $optional = []; // parameters with a default since the last required one, by position
        $required = []; // parameters with a default a required one follows, by position
        $last     = null;

        foreach ($params as $at => $param) {
            if ($param->default_() !== null) {
                $optional[$at] = $param;
            } elseif (!$param->isVariadic()) {
                $required += $optional;
                $optional = [];
                $last     = $param;
            }
        }

        // Every parameter with a default, in source order: those a required one follows come first.
        foreach ($required + $optional as $at => $param) {
            if (self::isImplicitlyNullable($param)) {
                $this->note(since: PhpVersion::Php84, message: 'Implicitly marking parameter $' . $param->name() . ' as nullable is deprecated, the explicit nullable type must be used instead', span: $param->span());
            } elseif (isset($required[$at]) && $last !== null) {
                $this->note(since: PhpVersion::Php84, message: 'Optional parameter $' . $param->name() . ' declared before required parameter $' . $last->name() . ' is implicitly treated as a required parameter', span: $param->span());
            }
        }
    }

    // ── Statements and expressions ───────────────────────────────────────

    /** A return statement with a value, in the constructor or destructor entered. */
    public function noteReturn(Stmt\ReturnNode $node): void
    {
        $this->note(since: PhpVersion::Php86, message: 'Returning a value from a ' . ($this->structor ?? '') . ' is deprecated', span: $node->span());
    }

    /** A yield or a yield from: the first makes a constructor or destructor a generator. */
    public function noteYield(Expr\YieldNode $node): void
    {
        if ($this->structor !== null && !$this->generator) {
            $this->generator = true;
            $this->note(since: PhpVersion::Php86, message: 'Making a ' . $this->structor . ' a Generator is deprecated', span: $node->span());
        }
    }

    /** A finally block: each return in it, outside nested functions and nested finally blocks. */
    public function noteFinally(Node $block): void
    {
        foreach (self::returns($block) as $node) {
            $this->note(since: PhpVersion::Php86, message: 'Returning from a finally block is deprecated', span: $node->span());
        }
    }

    /** A cast operator, its token: `(integer)`, `(boolean)`, `(double)` and `(binary)` are not canonical. */
    public function noteCast(Token $token): void
    {
        $name      = \strtolower(\trim($token->lexeme, "( \t)"));
        $canonical = self::CASTS[$name] ?? null;

        if ($canonical !== null) {
            $this->noteParsed(since: PhpVersion::Php85, message: "Non-canonical cast ({$name}) is deprecated, use the ({$canonical}) cast instead", span: $token->span);
        }
    }

    /** `case X;` or `default;`, the semicolon just consumed. */
    public function noteCaseSemicolon(Span $semicolon): void
    {
        $this->note(since: PhpVersion::Php85, message: 'Case statements followed by a semicolon (;) are deprecated, use a colon (:) instead', span: $semicolon);
    }

    /** A backtick literal. */
    public function noteBacktick(Span $span): void
    {
        $this->note(since: PhpVersion::Php85, message: 'The backtick (`) operator is deprecated, use shell_exec() instead', span: $span);
    }

    /** `${name}` or `${name[...]}`, or `${expr}`, a variable variable, inside a string. */
    public function noteDollarBrace(Node $expression, Span $span): void
    {
        $message = $expression instanceof Expr\VariableNode && $expression->nameExpression() !== null
            ? 'Using ${expr} (variable variables) in strings is deprecated, use {${expr}} instead'
            : 'Using ${var} in strings is deprecated, use {$var} instead';

        $this->note(since: PhpVersion::Php84, message: $message, span: $span);
    }

    // ── Rules ────────────────────────────────────────────────────────────

    /**
     * The returns under $node in source order, short of nested functions
     * and classes, whose bodies run on their own, and of nested finally
     * blocks, which note their own.
     *
     * @return list<Stmt\ReturnNode>
     */
    private static function returns(Node $node): array
    {
        $returns = [];

        foreach ($node->children() as $child) {
            if (self::isScope($child) || $child instanceof Stmt\FinallyNode) {
                continue;
            }

            if ($child instanceof Stmt\ReturnNode) {
                $returns[] = $child;
            }

            array_push($returns, ...self::returns($child));
        }

        return $returns;
    }

    /** A body that runs on its own, whose returns are its own; an arrow function holds no statement. */
    private static function isScope(Node $node): bool
    {
        return $node instanceof Decl\FunctionNode || $node instanceof Decl\MethodNode || $node instanceof Expr\ClosureNode
            || $node instanceof Decl\ClassNode;
    }

    /** `T $x = null` where T excludes null; a promoted property's default is an error instead. */
    private static function isImplicitlyNullable(Decl\ParamNode $param): bool
    {
        return self::isNull($param->default_()) && $param->type() !== null && $param->visibility() === null && !$param->isReadonly() && !self::allowsNull($param->type());
    }

    private static function isNull(?Node $node): bool
    {
        return ($node instanceof Expr\LiteralNode && $node->literalKind()->name === 'KwNull')
            || ($node instanceof Expr\NameNode && \strtolower($node->name()) === '\\null');
    }

    /** `?array`, `array|null` or `null`: what __debugInfo() may declare and PHP 8.6 deprecates. */
    private static function isNullableArray(?Node $type): bool
    {
        if (!$type instanceof Decl\TypeNode) {
            return false;
        }

        $names = \array_map(static fn(Node $part): string => $part instanceof Decl\TypeNode ? \strtolower($part->name()) : '', $type->isUnion() ? $type->parts() : [$type]);
        \sort($names);

        return ($type->isNullable() && $names === ['array']) || $names === ['array', 'null'] || $names === ['null'];
    }

    /** Whether a declared type admits null: `?T`, a union with null, `null` or `mixed`; no type does not. */
    private static function allowsNull(?Node $type): bool
    {
        if (!$type instanceof Decl\TypeNode) {
            return false;
        }

        if ($type->isNullable() || \in_array(needle: \strtolower($type->name()), haystack: ['null', 'mixed'], strict: true)) {
            return true;
        }

        foreach ($type->isUnion() ? $type->parts() : [] as $part) {
            if (self::allowsNull($part)) {
                return true;
            }
        }

        return false;
    }
}
