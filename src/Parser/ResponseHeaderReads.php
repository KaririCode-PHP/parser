<?php

declare(strict_types=1);

namespace KaririCode\Parser\Parser;

use KaririCode\Parser\AST\Decl;
use KaririCode\Parser\AST\Decl\ParamNode;
use KaririCode\Parser\AST\Expr;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\AST\Stmt;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\SymbolKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Semantic\Symbol\BuiltinRegistry;
use KaririCode\Parser\ValueObject\Span;

/**
 * The reads of `$http_response_header` that PHP 8.5 deprecates, as Zend
 * compiles them: per function body, in the order Zend compiles the code,
 * a read of the variable before the body writes it raises "The predefined
 * locally scoped $http_response_header variable is deprecated". A
 * parameter of that name counts as a write; `isset()`, `empty()`, `??`,
 * `unset()`, compound assignments, `++` and `--` neither read nor write it
 * for this purpose; `global` and a `foreach` value read it; an argument
 * is a write when the function Zend knows at compile time takes it by
 * reference (internal functions, functions and methods declared earlier),
 * and a read otherwise. `${__FUNCTION__}` and the other magic names
 * deprecate every read and never count as a write (ADR-016 amendment).
 *
 * Preconditions: the tree comes from PhpParser and its source names the
 * variable; the parser asks only then.
 * Thread-safety: one walk per instance; of() makes its own.
 * Side effects: none.
 * Example: ResponseHeaderReads::of($root) — notes for Deprecations::report()
 * References: zend_compile.c, zend_try_compile_cv(),
 * zend_compile_simple_var_no_cv(), zend_compile_args() (php-src 8.5);
 * RFC deprecations_php_8_5, "The $http_response_header predefined variable".
 *
 * @internal
 */
final class ResponseHeaderReads
{
    private const string NAME = 'http_response_header';

    private const string VARIABLE = '$http_response_header';

    private const string MESSAGE = 'The predefined locally scoped $http_response_header variable is deprecated, call http_get_last_response_headers() instead';

    /** BP_VAR_R: a read, which the deprecation is about. */
    private const int READ = 0;

    /** BP_VAR_W: a write, after which the body reads the variable without the deprecation. */
    private const int WRITE = 1;

    /** BP_VAR_RW, BP_VAR_IS, BP_VAR_UNSET, BP_VAR_FUNC_ARG: neither. */
    private const int OTHER = 2;

    /** The magic constants Zend evaluates at compile time, by token kind name. */
    private const array MAGIC = ['MagicFunction' => 'function', 'MagicClass' => 'class', 'MagicMethod' => 'method', 'MagicNamespace' => 'namespace', 'MagicTrait' => 'trait'];

    /** @var list<array{PhpVersion, string, Span}> */
    private array $notes = [];

    /** Whether the body being compiled wrote the variable (has_assigned_to_http_response_header). */
    private bool $assigned = false;

    /** Whether the body being compiled returns by reference: a returned or yielded variable is a write. */
    private bool $byReference = false;

    /**
     * The magic names of the code being compiled, by MAGIC value, as far
     * as one of them can be the variable's name, and whether its scope is
     * known (zend_is_scope_known()): not in a closure, a trait or code
     * outside functions.
     *
     * @var array{function: string, class: string, method: string, namespace: string, trait: string, known: bool}
     */
    private array $scope = ['function' => '', 'class' => '', 'method' => '', 'namespace' => '', 'trait' => '', 'known' => false];

    /**
     * The methods of the class being compiled, declared so far: whether
     * each is private or final, and its parameters.
     *
     * @var array<string, array{bool, list<string>}>
     */
    private array $methods = [];

    /** @var array<string, list<string>> the top-level functions declared so far, by lowercase name */
    private array $functions = [];

    /** @var array<string, array<string, list<string>>> the public methods of the top-level classes Zend binds early, by lowercase names */
    private array $classes = [];

    private readonly BuiltinRegistry $builtins;

    private function __construct()
    {
        $this->builtins = new BuiltinRegistry(PhpVersion::Php85);
    }

    /** @return list<array{PhpVersion, string, Span}> the deprecations, each since PHP 8.5 */
    public static function of(Node $root): array
    {
        $walk = new self();
        $walk->top($root->children());

        return $walk->notes;
    }

    // ── Statements ───────────────────────────────────────────────────────

    /**
     * The statements of a file or a namespace (zend_compile_top_stmt()):
     * Zend declares a function or a class there before it compiles what
     * follows.
     *
     * @param list<Node> $statements
     */
    private function top(array $statements): void
    {
        foreach ($statements as $statement) {
            if ($statement instanceof Decl\NamespaceNode) {
                $this->scope['namespace'] = (string) $statement->name();
                $this->top($statement->statements());

                continue;
            }

            if ($statement instanceof Decl\FunctionNode) {
                $this->functions[\strtolower($this->qualify($statement->name()))] = self::parameters($statement->params());
            } elseif ($statement instanceof Decl\ClassNode && $this->bindsEarly($statement)) {
                $this->classes[\strtolower($this->qualify($statement->name()))] = self::publicMethods($statement->members()) ?? [];
            }

            $this->visit($statement, self::READ);
        }
    }

    /** Whether Zend binds a top-level class at compile time: no interface, no trait, and its parent, if any, bound. */
    private function bindsEarly(Decl\ClassNode $class): bool
    {
        $parent = $class->extends_();

        return $class->implements_() === [] && self::publicMethods($class->members()) !== null
            && (!$parent instanceof Expr\NameNode || isset($this->classes[\strtolower($this->resolve($parent->name()))]));
    }

    /**
     * The public methods of a class, by lowercase name; null when it uses
     * a trait, which keeps Zend from binding it early.
     *
     * @param list<Node> $members
     *
     * @return ?array<string, list<string>>
     */
    private static function publicMethods(array $members): ?array
    {
        $methods = [];

        foreach ($members as $member) {
            if ($member instanceof Decl\TraitUseNode) {
                return null;
            }

            if ($member instanceof Decl\MethodNode && $member->visibility()->name === 'Public') {
                $methods[\strtolower($member->name())] = self::parameters($member->params());
            }
        }

        return $methods;
    }

    /**
     * $node, fetched for $mode: only a variable, a dimension or a property
     * takes the mode; any other node compiles its operands as Zend does,
     * so a write or an isset() fetch of an expression reads what is in it.
     */
    private function visit(Node $node, int $mode): void
    {
        match (true) {
            $node instanceof Expr\VariableNode => $this->variable($node, $mode),
            $node instanceof Expr\ArrayAccessNode, $node instanceof Expr\PropertyAccessNode => $this->fetch($node, $mode),
            $node instanceof Expr\ClassConstAccessNode => $this->classFetch($node),
            $node instanceof Expr\AssignNode => $this->assign($node),
            self::isCall($node) => $this->call($node),
            self::isFunction($node) => $this->function($node),
            self::isClass($node) => $this->class($node),
            default => $this->statement($node),
        };
    }

    private function statement(Node $node): void
    {
        match (true) {
            $node instanceof Stmt\WhileNode => $this->each([$node->body(), $node->condition()]),
            $node instanceof Stmt\ForStmtNode => $this->each([...$node->init(), $node->body(), ...$node->step(), ...$node->condition()]),
            $node instanceof Stmt\ForEachNode => $this->foreach($node),
            $node instanceof Stmt\SwitchNode => $this->switch($node),
            $node instanceof Expr\MatchNode => $this->match($node),
            $node instanceof Stmt\ReturnNode, $node instanceof Expr\YieldNode => $this->returned($node),
            // `static $x` binds the variable without writing it for this purpose.
            $node instanceof Stmt\StaticVarNode => null,
            default => $this->expression($node),
        };
    }

    private function expression(Node $node): void
    {
        match (true) {
            $node instanceof Expr\UnaryNode => $this->unary($node),
            $node instanceof Expr\CoalesceNode => $this->coalesce($node),
            $node instanceof Expr\IssetNode, $node instanceof Stmt\UnsetNode => $this->each($node->variables(), self::OTHER),
            $node instanceof Expr\EmptyNode => $this->visit($node->expression(), self::OTHER),
            $node instanceof Expr\BinaryNode && $node->attribute('uncompiledRight') === true => $this->visit($node->left(), self::READ),
            default => $this->each($node->children()),
        };
    }

    /** @param list<?Node> $nodes */
    private function each(array $nodes, int $mode = self::READ): void
    {
        foreach ($nodes as $node) {
            if ($node !== null) {
                $this->visit($node, $mode);
            }
        }
    }

    /**
     * A `foreach`: the subject, written when the value is a reference;
     * the value, which Zend reads when it is a variable it compiles as one
     * (zend_compile_foreach()), and writes otherwise; the key; the body.
     */
    private function foreach(Stmt\ForEachNode $node): void
    {
        $value = $node->valueVariable();
        $byRef = $value instanceof Expr\UnaryNode;
        $value = $value instanceof Expr\UnaryNode ? $value->operand() : $value;

        $this->visit($node->iterable(), $byRef ? self::WRITE : self::READ);
        $this->target(target: $value, compiled: $value instanceof Expr\VariableNode && $this->isCompiledVariable($value));
        $this->each([$node->keyVariable()], self::WRITE);
        $this->visit($node->body(), self::READ);
    }

    /** A `foreach` value: read when Zend compiles it as a variable, else assigned, a list item by item. */
    private function target(Node $target, bool $compiled): void
    {
        match (true) {
            $compiled => $this->visit($target, self::READ),
            $target instanceof Expr\ListNode, $target instanceof Expr\ArrayLiteralNode => $this->destructure($target),
            default => $this->visit($target, self::WRITE),
        };
    }

    /** Zend compiles a `switch` subject, then every case, then every body. */
    private function switch(Stmt\SwitchNode $node): void
    {
        $this->visit($node->discriminant(), self::READ);
        $cases = $node->cases();

        foreach ($cases as $case) {
            $this->each([$case->test()]);
        }

        foreach ($cases as $case) {
            $this->each($case->body());
        }
    }

    /** As a `switch`: the subject, every condition, then every body. */
    private function match(Expr\MatchNode $node): void
    {
        $this->visit($node->subject(), self::READ);
        $arms = $node->arms();

        foreach ($arms as $arm) {
            $this->each($arm->conditions());
        }

        foreach ($arms as $arm) {
            $this->visit($arm->body(), self::READ);
        }
    }

    /**
     * A returned or yielded variable, written by a function that returns by
     * reference; Zend refuses `yield from` there.
     */
    private function returned(Stmt\ReturnNode|Expr\YieldNode $node): void
    {
        $value = $node->value();

        if ($node instanceof Expr\YieldNode) {
            $this->each([$node->key()]);
        }

        if ($value !== null) {
            $this->visit($value, $this->byReference ? self::WRITE : self::READ);
        }
    }

    // ── Expressions ──────────────────────────────────────────────────────

    /**
     * $http_response_header, `${'http_response_header'}` (a literal name,
     * which Zend folds), `$$x` (a read of $x) and `${__FUNCTION__}` (a
     * name Zend evaluates: every read is deprecated, no write counts).
     */
    private function variable(Expr\VariableNode $node, int $mode): void
    {
        $expression = $node->nameExpression();

        if ($expression === null) {
            $this->named(name: $node->name(), span: $node->span(), mode: $mode);

            return;
        }

        $value = $this->evaluate($expression);

        if ($value === null || $value[0] !== self::NAME) {
            $this->visit($expression, self::READ);
        } elseif (!$value[1]) {
            $this->apply(span: $node->span(), mode: $mode);
        } elseif ($mode === self::READ) {
            $this->notes[] = [PhpVersion::Php85, self::MESSAGE, $node->span()];
        }
    }

    /** A variable by its name: `$$x` reads $x; `$$$x` reads $$x. */
    private function named(string $name, Span $span, int $mode): void
    {
        if (\str_starts_with($name, '$$')) {
            $this->named(name: \substr($name, 1), span: $span, mode: self::READ);
        } elseif ($name === self::VARIABLE) {
            $this->apply(span: $span, mode: $mode);
        }
    }

    private function apply(Span $span, int $mode): void
    {
        if ($mode === self::WRITE) {
            $this->assigned = true;
        } elseif ($mode === self::READ && !$this->assigned) {
            $this->notes[] = [PhpVersion::Php85, self::MESSAGE, $span];
        }
    }

    /** A dimension or a property: the container in the same mode, then the index or the name, read. */
    private function fetch(Expr\ArrayAccessNode|Expr\PropertyAccessNode $node, int $mode): void
    {
        if ($node instanceof Expr\ArrayAccessNode) {
            $this->visit($node->array(), $mode);
            $this->each([$node->index()]);

            return;
        }

        $this->visit($node->object(), $mode);
        $this->each([$node->nameExpression()]);
    }

    /**
     * `C::X`, `C::$p`, `C::{$x}`: the class, then a dynamic name. A static
     * property's name is not a variable: `C::$http_response_header` names
     * a property, `C::$$x` and `C::${$x}` read $x.
     */
    private function classFetch(Expr\ClassConstAccessNode $node): void
    {
        $class = $node->class_();
        $name  = $node->nameExpression();

        if (!$class instanceof Expr\NameNode) {
            $this->visit($class, self::READ);
        }

        $property = $name instanceof Expr\VariableNode && \str_starts_with($node->member(), '$') ? $name : null;

        if ($property === null) {
            $this->each([$name]);

            return;
        }

        $expression = $property->nameExpression();

        if ($expression === null) {
            $this->named(name: \substr($property->name(), 1), span: $property->span(), mode: self::READ);
        } else {
            $this->visit($expression, self::READ);
        }
    }

    /**
     * An assignment, as zend_compile_assign() and its siblings compile it:
     * the target first, then the value (`&$x` writes); a list after the
     * value, item by item; `??=` reads the target as isset() does, then
     * the value, then writes it.
     */
    private function assign(Expr\AssignNode $node): void
    {
        $target   = $node->target();
        $operator = $node->operator();

        if ($operator === TokenKind::Assign && ($target instanceof Expr\ListNode || $target instanceof Expr\ArrayLiteralNode)) {
            $this->visit($node->value(), self::READ);
            $this->destructure($target);

            return;
        }

        $this->visit($target, $operator === TokenKind::Assign ? self::WRITE : self::OTHER);
        $this->visit($node->value(), self::READ);

        if ($operator === TokenKind::CoalesceAssign) {
            $this->written($target);
        }
    }

    /** The write `??=` makes last: the variable its target stands on, which it does not read again. */
    private function written(Node $target): void
    {
        while (($container = self::container($target)) !== null) {
            $target = $container;
        }

        if ($target instanceof Expr\VariableNode && $target->name() === self::VARIABLE) {
            $this->apply(span: $target->span(), mode: self::WRITE);
        }
    }

    /** A list target: each key, then each item written, a reference too, a nested list in turn. */
    private function destructure(Expr\ListNode|Expr\ArrayLiteralNode $list): void
    {
        foreach ($list instanceof Expr\ListNode ? $list->variables() : $list->items() as $item) {
            if (!$item instanceof Expr\ArrayItemNode) {
                continue;
            }

            $this->each([$item->key()]);
            $value = $item->value();
            $this->target(target: $value instanceof Expr\UnaryNode ? $value->operand() : $value, compiled: false);
        }
    }

    /** `&$x` writes; `++` and `--` neither read nor write for this purpose; the others read. */
    private function unary(Expr\UnaryNode $node): void
    {
        $this->visit($node->operand(), match ($node->operator()) {
            TokenKind::Ampersand => self::WRITE,
            TokenKind::Increment, TokenKind::Decrement => self::OTHER,
            default => self::READ,
        });
    }

    /** `a ?? b`: a variable on the left is fetched as isset() fetches it. */
    private function coalesce(Expr\CoalesceNode $node): void
    {
        $this->visit($node->left(), self::OTHER);
        $this->visit($node->right(), self::READ);
    }

    // ── Calls ────────────────────────────────────────────────────────────

    /** A call: the callee first, then the arguments, by what Zend knows of it at compile time. */
    private function call(Expr\FunctionCallNode|Expr\MethodCallNode|Expr\StaticCallNode|Expr\NewNode|Expr\PartialApplicationNode $node): void
    {
        $parameters = match (true) {
            $node instanceof Expr\FunctionCallNode => $this->callee($node->callee()),
            $node instanceof Expr\MethodCallNode => $this->method($node),
            $node instanceof Expr\StaticCallNode => $this->staticMethod($node),
            $node instanceof Expr\NewNode => $this->instantiated($node),
            default => $this->applied($node),
        };

        $this->arguments(arguments: $node->arguments(), parameters: $parameters);
    }

    /**
     * The parameters of a function Zend knows at compile time: one named
     * fully qualified, or unqualified outside a namespace, that is internal
     * or declared earlier at the top level; null for any other callee,
     * which is read.
     *
     * @return ?list<string>
     */
    private function callee(Node $callee): ?array
    {
        if ($callee instanceof Expr\NameNode) {
            return $this->knownFunction($callee->name());
        }

        $this->visit($callee, self::READ);

        return null;
    }

    /**
     * The parameters of the function $name names, when Zend resolves it at
     * compile time: not an unqualified name in a namespace, which it
     * resolves at run time.
     *
     * @return ?list<string>
     */
    private function knownFunction(string $name): ?array
    {
        if ($this->scope['namespace'] !== '' && !\str_contains($name, '\\')) {
            return null;
        }

        $name = \strtolower($this->resolve($name));

        return $this->functions[$name] ?? BuiltinReferenceParameters::FUNCTIONS[$name] ?? ($this->builtins->hasOfKind($name, SymbolKind::Function_) ? [] : null);
    }

    /**
     * `$this->m()`: Zend knows a private or final method of the class it
     * compiles, declared earlier, where the scope is known.
     *
     * @return ?list<string>
     */
    private function method(Expr\MethodCallNode $node): ?array
    {
        $object = $node->object();
        $this->visit($object, self::READ);
        $this->each([$node->nameExpression()]);
        $method = $this->methods[\strtolower($node->method())] ?? null;
        $known  = $method !== null && $method[0] && $this->scope['known'] && $object instanceof Expr\VariableNode && $object->name() === '$this';

        return $known ? $method[1] : null;
    }

    /**
     * `self::m()` and `C::m()` for the class Zend compiles, where the scope
     * is known, and the public methods of a class it bound early.
     *
     * @return ?list<string>
     */
    private function staticMethod(Expr\StaticCallNode $node): ?array
    {
        $class = $node->class_();
        $this->each([$node->nameExpression()]);

        if ($class instanceof Expr\NameNode) {
            return $this->knownMethod(class: $class->name(), method: \strtolower($node->method()));
        }

        $this->visit($class, self::READ);

        return null;
    }

    /**
     * The parameters of $method of the class $class names: the class Zend
     * compiles, as `self` where the scope is known or by its name, or a
     * class it bound early.
     *
     * @return ?list<string>
     */
    private function knownMethod(string $class, string $method): ?array
    {
        $name = \strtolower($this->resolve($class));
        $own  = \strtolower($class) === 'self' ? $this->scope['known'] : $this->scope['class'] !== '' && $name === \strtolower($this->scope['class']);

        return $own ? ($this->methods[$method][1] ?? null) : $this->classes[$name][$method] ?? null;
    }

    /**
     * `new C(...)`: an anonymous class is compiled first; Zend 8.5 knows no
     * constructor at compile time (8.6 knows those of classes it bound
     * early, a divergence listed in php86-readiness.md).
     */
    private function instantiated(Expr\NewNode $node): null
    {
        $class = $node->class_();

        if (!$class instanceof Expr\NameNode) {
            $this->visit($class, self::READ);
        }

        return null;
    }

    /** @return ?list<string> */
    private function applied(Expr\PartialApplicationNode $node): ?array
    {
        $target = $node->target();

        if ($node->member() === null) {
            return $this->callee($target);
        }

        $this->each([$target instanceof Expr\NameNode ? null : $target, $node->nameExpression()]);

        return null;
    }

    /**
     * The arguments, as zend_compile_args() sends them: a variable to a
     * by-reference parameter is written, to another parameter read; to a
     * function unknown at compile time a variable is read, and a
     * dimension or a property is fetched for the call to decide. After a
     * spread, Zend no longer knows the callee.
     *
     * @param list<Node>    $arguments
     * @param ?list<string> $parameters
     */
    private function arguments(array $arguments, ?array $parameters): void
    {
        $position = 0;

        foreach ($arguments as $argument) {
            if ($argument instanceof Expr\SpreadNode) {
                $this->visit($argument->operand(), self::READ);
                $parameters = null;

                continue;
            }

            $byRef = $argument instanceof Expr\NamedArgumentNode
                ? self::byName(parameters: $parameters, name: $argument->name())
                : self::byPosition(parameters: $parameters, position: $position++);
            $this->argument(value: $argument instanceof Expr\NamedArgumentNode ? $argument->value() : $argument, byRef: $byRef);
        }
    }

    private function argument(Node $value, ?bool $byRef): void
    {
        if (self::isCall($value) || self::isShortCircuited($value) || $byRef === false) {
            $this->visit($value, self::READ);

            return;
        }

        $compiled = $value instanceof Expr\VariableNode && $this->isCompiledVariable($value);
        $this->visit($value, $byRef === true ? self::WRITE : ($compiled ? self::READ : self::OTHER));
    }

    /**
     * Whether a parameter takes the argument at $position by reference, a
     * variadic one every argument from its own; null when the callee is
     * unknown.
     *
     * @param ?list<string> $parameters
     */
    private static function byPosition(?array $parameters, int $position): ?bool
    {
        if ($parameters === null) {
            return null;
        }

        $last      = $parameters === [] ? '' : $parameters[\count($parameters) - 1];
        $parameter = $parameters[$position] ?? (\str_contains($last, '...') ? $last : '');

        return \str_starts_with($parameter, '&');
    }

    /**
     * Whether the parameter called $name takes it by reference; null when
     * the callee is unknown or has no such parameter, which Zend resolves
     * at run time.
     *
     * @param ?list<string> $parameters
     */
    private static function byName(?array $parameters, string $name): ?bool
    {
        foreach ($parameters ?? [] as $parameter) {
            if (\ltrim($parameter, '&') === $name) {
                return \str_starts_with($parameter, '&');
            }
        }

        return null;
    }

    // ── Functions and classes ────────────────────────────────────────────

    /** A function, a method, a closure, an arrow function or a hook: a body of its own, which no write outside counts for. */
    private function function(Decl\FunctionNode|Decl\MethodNode|Expr\ClosureNode|Expr\ArrowFunctionNode|Decl\PropertyHookNode $node): void
    {
        $saved  = [$this->assigned, $this->byReference, $this->scope];
        $params = $node instanceof Decl\PropertyHookNode ? \array_filter([$node->param()]) : $node->params();
        $body   = $node->body();

        $this->assigned    = self::declares($params);
        $this->byReference = !$node instanceof Decl\PropertyHookNode && $node->returnsRef();
        $this->scope       = $this->enter($node);

        foreach ($params as $param) {
            $this->each($param->hooks());
        }

        if ($body !== null) {
            $this->visit($body, $node instanceof Expr\ArrowFunctionNode && $this->byReference ? self::WRITE : self::READ);
        }

        [$this->assigned, $this->byReference, $this->scope] = $saved;
    }

    /**
     * The magic names inside a function-like node, as far as one can be the
     * variable's name: a function's own, unless a namespace qualifies it;
     * a method's own, its `__METHOD__` holding `::`; a closure's
     * `{closure}`, in the class it is in, where the scope is not known.
     *
     * @return array{function: string, class: string, method: string, namespace: string, trait: string, known: bool}
     */
    private function enter(Decl\FunctionNode|Decl\MethodNode|Expr\ClosureNode|Expr\ArrowFunctionNode|Decl\PropertyHookNode $node): array
    {
        $scope = $this->scope;

        if ($node instanceof Expr\ClosureNode || $node instanceof Expr\ArrowFunctionNode) {
            return ['function' => '{closure}', 'method' => '{closure}', 'known' => false] + $scope;
        }

        $name     = $node instanceof Decl\PropertyHookNode ? '' : $node->name();
        $function = $node instanceof Decl\FunctionNode && $scope['namespace'] !== '' ? '' : $name;

        return ['function' => $function, 'method' => $node instanceof Decl\FunctionNode ? $function : '', 'known' => $scope['trait'] === ''] + $scope;
    }

    /** A class-like: its methods, each declared before its body is compiled, and its property hooks. */
    private function class(Decl\ClassNode|Decl\EnumNode|Decl\TraitNode $node): void
    {
        $saved = [$this->methods, $this->scope];
        $name  = $node instanceof Decl\ClassNode && $node->isAnonymous() ? 'class@anonymous' : $this->qualify($node->name());
        $trait = $node instanceof Decl\TraitNode;

        $this->methods = [];
        $this->scope   = ['class' => $trait ? '' : $name, 'trait' => $trait ? $name : ''] + $this->scope;

        foreach ($node->members() as $member) {
            if ($member instanceof Decl\MethodNode) {
                $this->methods[\strtolower($member->name())] = [$member->visibility()->name === 'Private' || $member->isFinal(), self::parameters($member->params())];
            }

            $this->each($member instanceof Decl\PropertyNode ? $member->hooks() : [$member instanceof Decl\MethodNode ? $member : null]);
        }

        [$this->methods, $this->scope] = $saved;
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /**
     * The value of a variable name Zend evaluates at compile time: a string
     * literal or a concatenation of them, which it folds into the name, and
     * whether a magic constant takes part.
     *
     * @return ?array{string, bool}
     */
    private function evaluate(Node $node): ?array
    {
        if (!$node instanceof Expr\BinaryNode || $node->operator() !== TokenKind::Concat) {
            return $node instanceof Expr\LiteralNode ? $this->literal($node) : null;
        }

        $left  = $this->evaluate($node->left());
        $right = $this->evaluate($node->right());

        if ($left === null || $right === null) {
            return null;
        }

        return [$left[0] . $right[0], $left[1] || $right[1]];
    }

    /**
     * A plain string literal, or a magic constant with its value where
     * the code is.
     *
     * @return ?array{string, bool}
     */
    private function literal(Expr\LiteralNode $node): ?array
    {
        $magic = self::MAGIC[$node->literalKind()->name] ?? null;

        if ($magic !== null) {
            return [$this->scope[$magic], true];
        }

        return $node->literalKind() === TokenKind::LiteralString && \preg_match(pattern: '/\A([\'"])(\w*)\1\z/', subject: $node->value(), matches: $m) === 1 ? [$m[2], false] : null;
    }

    /** Whether Zend compiles $node as a variable (zend_try_compile_cv()): a literal name, after folding. */
    private function isCompiledVariable(Expr\VariableNode $node): bool
    {
        $expression = $node->nameExpression();

        if ($expression === null) {
            return !\str_starts_with($node->name(), '$$');
        }

        $value = $this->evaluate($expression);

        return $value !== null && !$value[1];
    }

    /** @param array<ParamNode> $params */
    private static function declares(array $params): bool
    {
        foreach ($params as $param) {
            if ($param->name() === self::NAME) {
                return true;
            }
        }

        return false;
    }

    /**
     * Parameters as the stubs list them: `&` for a reference, `...` for a
     * variadic one.
     *
     * @param list<ParamNode> $params
     *
     * @return list<string>
     */
    private static function parameters(array $params): array
    {
        return \array_map(static fn(ParamNode $param): string => ($param->isByRef() ? '&' : '') . ($param->isVariadic() ? '...' : '') . $param->name(), $params);
    }

    private function qualify(string $name): string
    {
        return $this->scope['namespace'] === '' ? $name : $this->scope['namespace'] . '\\' . $name;
    }

    /** A name as Zend resolves it at compile time, without the leading backslash; imports are not followed. */
    private function resolve(string $name): string
    {
        return \str_starts_with($name, '\\') ? \substr($name, 1) : $this->qualify($name);
    }

    /** zend_ast_is_short_circuited(): a nullsafe operator below, which no reference may pass. */
    private static function isShortCircuited(Node $node): bool
    {
        for ($current = $node; $current !== null; $current = self::container($current)) {
            if ($current instanceof Expr\PropertyAccessNode && $current->isNullSafe()) {
                return true;
            }
        }

        return false;
    }

    /** The array of a dimension or the object of a property; null for anything else. */
    private static function container(Node $node): ?Node
    {
        return match (true) {
            $node instanceof Expr\ArrayAccessNode => $node->array(),
            $node instanceof Expr\PropertyAccessNode => $node->object(),
            default => null,
        };
    }

    /** @phpstan-assert-if-true Expr\FunctionCallNode|Expr\MethodCallNode|Expr\StaticCallNode|Expr\NewNode|Expr\PartialApplicationNode $node */
    private static function isCall(Node $node): bool
    {
        return $node instanceof Expr\FunctionCallNode || $node instanceof Expr\MethodCallNode || $node instanceof Expr\StaticCallNode
            || $node instanceof Expr\NewNode || $node instanceof Expr\PartialApplicationNode;
    }

    /** @phpstan-assert-if-true Decl\FunctionNode|Decl\MethodNode|Expr\ClosureNode|Expr\ArrowFunctionNode|Decl\PropertyHookNode $node */
    private static function isFunction(Node $node): bool
    {
        return $node instanceof Decl\FunctionNode || $node instanceof Decl\MethodNode || $node instanceof Expr\ClosureNode
            || $node instanceof Expr\ArrowFunctionNode || $node instanceof Decl\PropertyHookNode;
    }

    /**
     * Class-likes with method bodies; an interface has none to compile.
     *
     * @phpstan-assert-if-true Decl\ClassNode|Decl\EnumNode|Decl\TraitNode $node
     */
    private static function isClass(Node $node): bool
    {
        return $node instanceof Decl\ClassNode || $node instanceof Decl\EnumNode || $node instanceof Decl\TraitNode;
    }
}
