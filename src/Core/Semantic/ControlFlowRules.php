<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl;
use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PropertyHookKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Semantic\Inheritance\TypeShape;

/**
 * Checks Zend local control-flow rules: a return against the declared
 * type (zend_emit_return_type_check()), a yield outside a function or a
 * `yield from` in a by-reference generator, `try` without `catch` or
 * `finally`, break/continue, switch/match duplicate defaults, and
 * goto/label scope constraints.
 *
 * Preconditions: a parsed AST node and current control-flow context.
 * Thread-safety: stateless for static calls; per-scope state is local to checkGotos().
 * Side effects: emits diagnostics to the bag without mutating the AST.
 * Example: ControlFlowRules::checkControl(node: $node, returnKind: 0, bag: $bag).
 * References: SPEC-001 (9825, 9827); Zend/zend_compile.c (PHP 8.4-8.6).
 *
 * @internal
 */
final class ControlFlowRules
{
    /** No declared type, or a generator: Zend checks none of its returns. */
    public const int RETURN_NORMAL = 0;
    public const int RETURN_VOID = 1;
    public const int RETURN_NEVER = 2;

    /** A declared type `return;` does not satisfy. */
    public const int RETURN_TYPED = 3;

    /** A declared type that allows null: Zend's message suggests `return null;`. */
    public const int RETURN_NULLABLE = 4;

    /** File code, in no function: a `yield` cannot be there (zend_mark_function_as_generator()). */
    public const int RETURN_OUTSIDE = 5;

    /** Zend compiles the function in a class (CG(active_class_entry)): its messages call it a method. */
    public const int IN_CLASS = 8;

    /** The function returns by reference: a `yield from` cannot be in it (zend_compile_yield_from()). */
    public const int BY_REF = 16;

    /** The bits of the kinds above. */
    private const int KIND = 7;

    /** @var array<string, array{list<int>, list<int>}> */
    private array $labels = [];

    /** @var list<array{Stmt\GotoNode, string, list<int>, list<int>}> */
    private array $gotos = [];

    private int $nextRegion = 0;

    private function __construct(
        private readonly DiagnosticBag $bag,
        private readonly ?ResourceBudget $budget,
    ) {}

    /**
     * The returns $node allows, with IN_CLASS and BY_REF: a callable's, by
     * its declared type (a get hook's is $hookType, its property's; a set
     * hook's is void), none for a generator, whose returns Zend leaves to
     * the generator (zend_compile_return()); $inherited for any other node.
     */
    public static function returnKind(Node $node, int $inherited, bool $inClass, ?Node $hookType = null): int
    {
        if (!self::isCallableBoundary($node)) {
            return $inherited;
        }
        $kind = self::isGenerator($node) ? self::RETURN_NORMAL : self::declaredKind(node: $node, hookType: $hookType);

        return $kind | ($inClass ? self::IN_CLASS : 0) | (self::returnsByRef($node) ? self::BY_REF : 0);
    }

    private static function declaredKind(Decl\FunctionNode|Decl\MethodNode|Expr\ClosureNode|Expr\ArrowFunctionNode|Decl\PropertyHookNode $node, ?Node $hookType): int
    {
        if (!$node instanceof Decl\PropertyHookNode) {
            return self::declaredReturnKind($node->returnType());
        }

        return $node->hookKind() === PropertyHookKind::Set ? self::RETURN_VOID : self::declaredReturnKind($hookType);
    }

    private static function returnsByRef(Decl\FunctionNode|Decl\MethodNode|Expr\ClosureNode|Expr\ArrowFunctionNode|Decl\PropertyHookNode $node): bool
    {
        return $node instanceof Decl\PropertyHookNode ? $node->hookKind() === PropertyHookKind::GetByRef : $node->returnsRef();
    }

    /**
     * Whether $node is a generator: the parser flags a function whose body
     * yields, not in a function or a class declared there, as Zend's parser
     * flags it (ZEND_ACC_GENERATOR) before the compiler reads the body.
     */
    public static function isGenerator(Node $node): bool
    {
        return $node->attribute('generator') === true;
    }

    public static function checkControl(Node $node, int $returnKind, DiagnosticBag $bag): void
    {
        if ($node instanceof Expr\YieldNode) {
            self::checkYield(node: $node, returnKind: $returnKind, bag: $bag);
        } elseif ($node instanceof Stmt\TryCatchNode && $node->catchClauses() === [] && $node->finallyBlock() === null) {
            self::error(bag: $bag, node: $node, code: DiagnosticCode::INVALID_CONTROL_FLOW, message: 'Cannot use try without catch or finally');
        } elseif ($node instanceof Stmt\SwitchNode) {
            self::checkSwitchDefaults(node: $node, bag: $bag);
        } elseif ($node instanceof Expr\MatchNode) {
            self::checkMatchDefaults(node: $node, bag: $bag);
        }
    }

    /** A return, once Zend has compiled its value (zend_compile_return()). */
    public static function checkReturn(Stmt\ReturnNode $node, int $returnKind, DiagnosticBag $bag): void
    {
        $message = self::returnError(value: $node->value(), returnKind: $returnKind);

        if ($message !== null) {
            self::error(bag: $bag, node: $node, code: DiagnosticCode::INVALID_NEVER_RETURN, message: $message);
        }
    }

    public static function checkJump(Stmt\BreakNode|Stmt\ContinueNode $node, int $loopDepth, int $finallyLoopDepth, DiagnosticBag $bag): void
    {
        self::checkBreakOrContinue(node: $node, loopDepth: $loopDepth, finallyLoopDepth: $finallyLoopDepth, bag: $bag);
    }

    /** An arrow function returns its body, once Zend has compiled it; a never-returning one does not. */
    public static function checkArrowReturn(Expr\ArrowFunctionNode $node, int $returnKind, DiagnosticBag $bag): void
    {
        $message = ($returnKind & self::KIND) === self::RETURN_NEVER ? null : self::returnError(value: $node->body(), returnKind: $returnKind);

        if ($message !== null) {
            self::error(bag: $bag, node: $node, code: DiagnosticCode::INVALID_NEVER_RETURN, message: $message);
        }
    }

    public static function checkGotos(Node $ast, DiagnosticBag $bag, ?ResourceBudget $budget = null): void
    {
        (new self(bag: $bag, budget: $budget))->scanScope($ast);
    }

    private static function declaredReturnKind(?Node $type): int
    {
        // `?void` and `?never` are errors of their own (TypeDeclarationRules),
        // as Zend reports them first.
        if (!$type instanceof Decl\TypeNode || ($type->isNullable() && \in_array(needle: strtolower($type->name()), haystack: ['void', 'never'], strict: true))) {
            return self::RETURN_NORMAL;
        }

        // A union or an intersection is named after all its types, never `void` or `never` alone.
        return match ($type->isNullable() ? '' : strtolower($type->name())) {
            'void' => self::RETURN_VOID,
            'never' => self::RETURN_NEVER,
            default => TypeShape::fromNode($type, static fn(string $name): string => $name)->allows(TypeShape::NULL) ? self::RETURN_NULLABLE : self::RETURN_TYPED,
        };
    }

    /**
     * zend_emit_return_type_check() for a return of $value (null for
     * `return;`), naming the function a method in a class.
     */
    private static function returnError(?Node $value, int $returnKind): ?string
    {
        $kind = ($returnKind & self::IN_CLASS) !== 0 ? 'method' : 'function';

        return match ($returnKind & self::KIND) {
            self::RETURN_VOID => match (true) {
                $value === null => null,
                self::isNullConstant($value) => "A void {$kind} must not return a value (did you mean \"return;\" instead of \"return null;\"?)",
                default => "A void {$kind} must not return a value",
            },
            self::RETURN_NEVER => "A never-returning {$kind} must not return",
            self::RETURN_TYPED => $value === null ? "A {$kind} with return type must return a value" : null,
            self::RETURN_NULLABLE => $value === null ? "A {$kind} with return type must return a value (did you mean \"return null;\" instead of \"return;\"?)" : null,
            default => null,
        };
    }

    /** A value Zend compiles to the constant null: `null` in any case, qualified or not. */
    private static function isNullConstant(Node $value): bool
    {
        return ($value instanceof Expr\LiteralNode && $value->literalKind() === TokenKind::KwNull)
            || ($value instanceof Expr\NameNode && \in_array(needle: strtolower($value->name()), haystack: ['null', '\\null'], strict: true));
    }

    /**
     * zend_compile_yield() and zend_compile_yield_from(): a yield in file
     * code, then a `yield from` in a by-reference generator.
     */
    private static function checkYield(Expr\YieldNode $node, int $returnKind, DiagnosticBag $bag): void
    {
        $message = match (true) {
            ($returnKind & self::KIND) === self::RETURN_OUTSIDE => 'The "yield" expression can only be used inside a function',
            $node->isFrom() && ($returnKind & self::BY_REF) !== 0 => 'Cannot use "yield from" inside a by-reference generator',
            default => null,
        };

        if ($message !== null) {
            self::error(bag: $bag, node: $node, code: DiagnosticCode::INVALID_NEVER_RETURN, message: $message);
        }
    }

    private static function checkBreakOrContinue(
        Stmt\BreakNode|Stmt\ContinueNode $node,
        int $loopDepth,
        int $finallyLoopDepth,
        DiagnosticBag $bag,
    ): void {
        $op = $node instanceof Stmt\BreakNode ? 'break' : 'continue';
        $level = self::resolveJumpLevel(expr: $node->expression(), op: $op, node: $node, bag: $bag);
        if ($level === null) {
            return;
        }
        if ($finallyLoopDepth >= 0 && $level > $finallyLoopDepth) {
            self::error(bag: $bag, node: $node, code: DiagnosticCode::INVALID_CONTROL_FLOW, message: 'jump out of a finally block is disallowed');
        } elseif ($loopDepth === 0) {
            self::error(bag: $bag, node: $node, code: DiagnosticCode::INVALID_CONTROL_FLOW, message: "'{$op}' not in the 'loop' or 'switch' context");
        } elseif ($level > $loopDepth) {
            self::error(bag: $bag, node: $node, code: DiagnosticCode::INVALID_CONTROL_FLOW, message: "Cannot '{$op}' {$level} levels");
        }
    }

    private static function resolveJumpLevel(?Node $expr, string $op, Node $node, DiagnosticBag $bag): ?int
    {
        if ($expr === null) {
            return 1;
        }
        if (!$expr instanceof Expr\LiteralNode) {
            self::error(bag: $bag, node: $node, code: DiagnosticCode::INVALID_CONTROL_FLOW, message: "'{$op}' operator with non-integer operand is no longer supported");

            return null;
        }
        if ($expr->literalKind() === TokenKind::LiteralFloat) {
            self::error(bag: $bag, node: $node, code: DiagnosticCode::INVALID_CONTROL_FLOW, message: "'{$op}' operator accepts only positive integers");

            return null;
        }
        if ($expr->literalKind() !== TokenKind::LiteralInteger) {
            self::error(bag: $bag, node: $node, code: DiagnosticCode::INVALID_CONTROL_FLOW, message: "'{$op}' operator with non-integer operand is no longer supported");

            return null;
        }
        $level = ScriptStructureRules::parseInteger($expr->value());
        if ($level === null || $level <= 0) {
            self::error(bag: $bag, node: $node, code: DiagnosticCode::INVALID_CONTROL_FLOW, message: "'{$op}' operator accepts only positive integers");

            return null;
        }

        return $level;
    }

    private static function checkSwitchDefaults(Stmt\SwitchNode $node, DiagnosticBag $bag): void
    {
        $seen = false;
        foreach ($node->cases() as $case) {
            if (!$case->isDefault()) {
                continue;
            }
            if ($seen) {
                self::error(bag: $bag, node: $case, code: DiagnosticCode::INVALID_CONTROL_FLOW, message: 'Switch statements may only contain one default clause');

                return;
            }
            $seen = true;
        }
    }

    private static function checkMatchDefaults(Expr\MatchNode $node, DiagnosticBag $bag): void
    {
        $seen = false;
        foreach ($node->arms() as $arm) {
            if (!$arm->isDefault()) {
                continue;
            }
            if ($seen) {
                self::error(bag: $bag, node: $arm, code: DiagnosticCode::INVALID_CONTROL_FLOW, message: 'Match expressions may only contain one default arm');

                return;
            }
            $seen = true;
        }
    }

    private function scanScope(Node $root): void
    {
        foreach (CompiledChildren::of($root) as $child) {
            $this->collectNode(node: $child, loopPath: [], finallyPath: []);
        }
        $this->validateGotos();
    }

    /**
     * @param list<int> $loopPath
     * @param list<int> $finallyPath
     */
    private function collectNode(Node $node, array $loopPath, array $finallyPath): void
    {
        $this->budget?->checkpoint($node->span());
        if (self::isCallableBoundary($node)) {
            (new self(bag: $this->bag, budget: $this->budget))->scanScope($node);

            return;
        }
        if ($node instanceof Stmt\LabelNode) {
            $this->recordLabel(node: $node, loopPath: $loopPath, finallyPath: $finallyPath);

            return;
        }
        if ($node instanceof Stmt\GotoNode) {
            $expr = $node->expression();
            if ($expr instanceof Expr\NameNode) {
                $this->gotos[] = [$node, $expr->name(), $loopPath, $finallyPath];
            }

            return;
        }

        $childLoop = self::isLoopOrSwitch($node) ? [...$loopPath, ++$this->nextRegion] : $loopPath;
        $childFinally = $node instanceof Stmt\FinallyNode ? [...$finallyPath, ++$this->nextRegion] : $finallyPath;

        foreach (CompiledChildren::of($node) as $child) {
            $this->collectNode(node: $child, loopPath: $childLoop, finallyPath: $childFinally);
        }
    }

    /**
     * @param list<int> $loopPath
     * @param list<int> $finallyPath
     */
    private function recordLabel(Stmt\LabelNode $node, array $loopPath, array $finallyPath): void
    {
        $name = $node->name();
        if (isset($this->labels[$name])) {
            self::error(bag: $this->bag, node: $node, code: DiagnosticCode::INVALID_CONTROL_FLOW, message: "Label '{$name}' already defined");

            return;
        }
        $this->labels[$name] = [$loopPath, $finallyPath];
    }

    private function validateGotos(): void
    {
        foreach ($this->gotos as [$node, $name, $gotoLoop, $gotoFinally]) {
            $this->budget?->checkpoint($node->span());
            if (!isset($this->labels[$name])) {
                self::error(bag: $this->bag, node: $node, code: DiagnosticCode::INVALID_CONTROL_FLOW, message: "'goto' to undefined label '{$name}'");
                continue;
            }
            [$labelLoop, $labelFinally] = $this->labels[$name];
            if ($gotoFinally !== $labelFinally) {
                $message = self::isPrefix(prefix: $gotoFinally, path: $labelFinally)
                    ? 'jump into a finally block is disallowed'
                    : 'jump out of a finally block is disallowed';
                self::error(bag: $this->bag, node: $node, code: DiagnosticCode::INVALID_CONTROL_FLOW, message: $message);
            } elseif (!self::isPrefix(prefix: $labelLoop, path: $gotoLoop)) {
                self::error(bag: $this->bag, node: $node, code: DiagnosticCode::INVALID_CONTROL_FLOW, message: "'goto' into loop or switch statement is disallowed");
            }
        }
    }

    /**
     * @param list<int> $prefix
     * @param list<int> $path
     */
    private static function isPrefix(array $prefix, array $path): bool
    {
        if (\count($prefix) > \count($path)) {
            return false;
        }
        foreach ($prefix as $i => $id) {
            if ($path[$i] !== $id) {
                return false;
            }
        }

        return true;
    }

    /**
     * @phpstan-assert-if-true Decl\FunctionNode|Decl\MethodNode|Expr\ClosureNode|Expr\ArrowFunctionNode|Decl\PropertyHookNode $node
     * @psalm-assert-if-true Decl\FunctionNode|Decl\MethodNode|Expr\ClosureNode|Expr\ArrowFunctionNode|Decl\PropertyHookNode $node
     */
    private static function isCallableBoundary(Node $node): bool
    {
        return $node instanceof Decl\FunctionNode
            || $node instanceof Decl\MethodNode
            || $node instanceof Expr\ClosureNode
            || $node instanceof Expr\ArrowFunctionNode
            || $node instanceof Decl\PropertyHookNode;
    }

    public static function isLoopOrSwitch(Node $node): bool
    {
        return $node instanceof Stmt\WhileNode
            || $node instanceof Stmt\DoWhileNode
            || $node instanceof Stmt\ForStmtNode
            || $node instanceof Stmt\ForEachNode
            || $node instanceof Stmt\SwitchNode;
    }

    private static function error(DiagnosticBag $bag, Node $node, int $code, string $message): void
    {
        $bag->error(code: $code, pass: PassKind::TypeCheck, message: $message, span: $node->span());
    }
}
