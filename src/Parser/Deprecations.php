<?php

declare(strict_types=1);

namespace KaririCode\Parser\Parser;

use KaririCode\Parser\AST\Decl;
use KaririCode\Parser\AST\Expr;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\AST\Stmt;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Token\TokenCursor;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;

/**
 * The deprecations PHP's compiler raises while it compiles a source
 * (E_DEPRECATED at compile time), noted by the syntax pass with the
 * version that deprecates each and reported, as warnings, for the
 * target versions that have them (ADR-016): parameters made required
 * or implicitly nullable, `${}` interpolation, reserved class, function,
 * constant and alias names, class constants called `namespace`, the
 * backtick operator, non-canonical casts, `case X;`, returns from
 * finally, values returned from or yielded in constructors and
 * destructors, and nullable __debugInfo() return types.
 *
 * Preconditions: the parser notes each construct once, when complete.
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

    /** Class-like names PHP reserves: `_` since 8.4, `let` and `is` since 8.6. */
    private const array CLASS_NAMES = ['_' => PhpVersion::Php84, 'let' => PhpVersion::Php86, 'is' => PhpVersion::Php86];

    private const array FUNCTION_NAMES = ['readonly' => true, 'let' => true, 'is' => true];

    /** Names an import may not alias to (PHP 8.6), by import type. */
    private const array ALIASES = [
        'class'    => ['let' => true, 'is' => true, '_' => true],
        'function' => ['let' => true, 'is' => true],
        'const'    => ['let' => true, 'is' => true, '_' => true],
    ];

    /** Non-canonical casts (PHP 8.5) and their canonical names. */
    private const array CASTS = ['integer' => 'int', 'boolean' => 'bool', 'double' => 'float', 'binary' => 'string'];

    private const array ARTICLES = ['class' => 'a', 'interface' => 'an', 'trait' => 'a', 'enum' => 'an'];

    /** @var list<array{PhpVersion, string, Span}> */
    private array $notes = [];

    public function note(PhpVersion $since, string $message, Span $span): void
    {
        $this->notes[] = [$since, $message, $span];
    }

    /**
     * The notes taken since the last take.
     *
     * @return list<array{PhpVersion, string, Span}>
     */
    public function take(): array
    {
        $notes       = $this->notes;
        $this->notes = [];

        return $notes;
    }

    /** The deprecations noted on the root of $tree that $target has, as warnings. */
    public static function report(Node $tree, PhpVersion $target, DiagnosticBag $bag): void
    {
        /** @var list<array{PhpVersion, string, Span}> $notes */
        $notes = $tree->attribute('deprecations') ?? [];

        foreach ($notes as [$since, $message, $span]) {
            if (self::RANK[$since->name] <= self::RANK[$target->name]) {
                $bag->warning(code: DiagnosticCode::DEPRECATED_SYNTAX, pass: PassKind::Parse, message: $message, span: $span);
            }
        }
    }

    // ── Declarations ─────────────────────────────────────────────────────

    /** The name of a class, interface, trait or enum, the token just consumed. */
    public function noteClassName(string $kind, string $name, TokenCursor $cursor): void
    {
        $lower = \strtolower($name);
        $since = self::CLASS_NAMES[$lower] ?? null;

        if ($since !== null) {
            $version = $since === PhpVersion::Php84 ? '8.4' : '8.6';
            $this->note(since: $since, message: 'Using "' . $lower . '" as ' . self::ARTICLES[$kind] . ' ' . $kind . ' name is deprecated since ' . $version, span: $cursor->previousSpan());
        }
    }

    /** The name of a function declaration, the token just consumed. */
    public function noteFunctionName(string $name, TokenCursor $cursor): void
    {
        if (isset(self::FUNCTION_NAMES[\strtolower($name)])) {
            $this->note(since: PhpVersion::Php86, message: 'Calling a function "' . $name . '" is deprecated since 8.6', span: $cursor->previousSpan());
        }
    }

    /** An import: the name it binds, its alias or the last segment of its name. */
    public function noteUse(Decl\UseNode $use): void
    {
        $segments = \explode('\\', $use->name());
        $alias    = $use->alias() ?? $segments[\count($segments) - 1];

        if (isset(self::ALIASES[$use->type()][\strtolower($alias)])) {
            $this->note(since: PhpVersion::Php86, message: 'Using "' . $alias . '" as a ' . ($use->type() === 'const' ? 'constant' : $use->type()) . ' name is deprecated' . ($use->type() === 'class' ? '' : ' since 8.6'), span: $use->span());
        }
    }

    /**
     * The members of a class-like declaration: constants called
     * `namespace`, constructors and destructors that return a value or
     * yield, and nullable __debugInfo() return types.
     *
     * @param list<Node> $members
     */
    public function noteMembers(string $kind, string $class, array $members): void
    {
        foreach ($members as $member) {
            if ($member instanceof Decl\ClassConstantNode && \strtolower($member->name()) === 'namespace') {
                $this->note(since: PhpVersion::Php86, message: "Declaring {$kind} constant called 'namespace' is deprecated", span: $member->span());
            } elseif ($member instanceof Decl\MethodNode) {
                $this->noteMethod($class, $member);
            }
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
        $optional = [];
        $required = [];
        $last     = '';

        // An optional parameter seen before a required one stays required.
        foreach ($params as $param) {
            if ($param->default_() !== null) {
                $optional[] = $param;
            } elseif (!$param->isVariadic()) {
                $required = [...$required, ...$optional];
                $optional = [];
                $last     = $param->name();
            }
        }

        foreach ($params as $param) {
            if (self::isImplicitlyNullable($param)) {
                $this->note(since: PhpVersion::Php84, message: 'Implicitly marking parameter $' . $param->name() . ' as nullable is deprecated, the explicit nullable type must be used instead', span: $param->span());
            } elseif (\in_array(needle: $param, haystack: $required, strict: true)) {
                $this->note(since: PhpVersion::Php84, message: 'Optional parameter $' . $param->name() . ' declared before required parameter $' . $last . ' is implicitly treated as a required parameter', span: $param->span());
            }
        }
    }

    // ── Statements and expressions ───────────────────────────────────────

    /** A finally block: each return in it, outside nested functions and nested finally blocks. */
    public function noteFinally(Node $block): void
    {
        foreach (self::reach($block, finally: false) as $node) {
            if ($node instanceof Stmt\ReturnNode) {
                $this->note(since: PhpVersion::Php86, message: 'Returning from a finally block is deprecated', span: $node->span());
            }
        }
    }

    /** A cast operator, its token: `(integer)`, `(boolean)`, `(double)` and `(binary)` are not canonical. */
    public function noteCast(Token $token): void
    {
        $name      = \strtolower((string) \preg_replace(pattern: '/[\s()]+/', replacement: '', subject: $token->lexeme));
        $canonical = self::CASTS[$name] ?? null;

        if ($canonical !== null) {
            $this->note(since: PhpVersion::Php85, message: "Non-canonical cast ({$name}) is deprecated, use the ({$canonical}) cast instead", span: $token->span);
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

    private function noteMethod(string $class, Decl\MethodNode $method): void
    {
        $name = \strtolower($method->name());
        $body = $method->body();

        if ($name === '__debuginfo' && self::isNullableArray($method->returnType())) {
            $this->note(since: PhpVersion::Php86, message: "Returning null from {$class}::__debugInfo() is deprecated, make the return type non-nullable and return an empty array instead", span: $method->span());
        } elseif (($name === '__construct' || $name === '__destruct') && $body !== null) {
            $this->noteStructor(role: $name === '__construct' ? 'constructor' : 'destructor', body: $body);
        }
    }

    /** A constructor or destructor body: a returned value, a yield. */
    private function noteStructor(string $role, Node $body): void
    {
        $generator = false;

        foreach (self::reach($body, finally: true) as $node) {
            if ($node instanceof Stmt\ReturnNode && $node->value() !== null) {
                $this->note(since: PhpVersion::Php86, message: "Returning a value from a {$role} is deprecated", span: $node->span());
            } elseif ($node instanceof Expr\YieldNode && !$generator) {
                $generator = true;
                $this->note(since: PhpVersion::Php86, message: 'Making a ' . $role . ' a Generator is deprecated', span: $node->span());
            }
        }
    }

    /**
     * The nodes under $node in source order, short of nested functions
     * and classes, whose bodies run on their own, and, unless $finally,
     * of the finally blocks nested in $node, which note their own returns.
     *
     * @return \Generator<int, Node>
     */
    private static function reach(Node $node, bool $finally): \Generator
    {
        foreach ($node->children() as $child) {
            if (self::isScope($child) || (!$finally && $child instanceof Stmt\FinallyNode)) {
                continue;
            }

            yield $child;
            yield from self::reach($child, $finally);
        }
    }

    private static function isScope(Node $node): bool
    {
        return $node instanceof Decl\FunctionNode || $node instanceof Decl\MethodNode || $node instanceof Expr\ClosureNode
            || $node instanceof Expr\ArrowFunctionNode || $node instanceof Decl\ClassNode;
    }

    /** `T $x = null` where T excludes null; a promoted property's default is an error instead. */
    private static function isImplicitlyNullable(Decl\ParamNode $param): bool
    {
        $default = $param->default_();

        return $param->type() !== null && $param->visibility() === null && !$param->isReadonly() && self::isNull($default) && !self::allowsNull($param->type());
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
