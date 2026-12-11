<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Decl;
use KaririCode\Parser\AST\Expr;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\AST\Stmt;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PropertyHookKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Parser\ResourceBudget;

/**
 * Checks Zend local control-flow rules: return/yield in void/never, break/continue,
 * switch/match duplicate defaults, and goto/label scope constraints.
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
    public const int RETURN_NORMAL = 0;
    public const int RETURN_VOID = 1;
    public const int RETURN_NEVER = 2;

    /** @var array<string, array{list<int>, list<int>}> */
    private array $labels = [];

    /** @var list<array{Stmt\GotoNode, string, list<int>, list<int>}> */
    private array $gotos = [];

    private int $nextRegion = 0;

    private function __construct(
        private readonly DiagnosticBag $bag,
        private readonly ?ResourceBudget $budget,
    ) {}

    public static function returnKind(Node $node, int $inherited): int
    {
        if ($node instanceof Decl\FunctionNode || $node instanceof Decl\MethodNode || $node instanceof Expr\ClosureNode || $node instanceof Expr\ArrowFunctionNode) {
            return self::declaredReturnKind($node->returnType());
        }
        if ($node instanceof Decl\PropertyHookNode) {
            return $node->hookKind() === PropertyHookKind::Set ? self::RETURN_VOID : self::RETURN_NORMAL;
        }

        return $inherited;
    }

    public static function checkControl(Node $node, int $returnKind, DiagnosticBag $bag): void
    {
        if ($node instanceof Stmt\ReturnNode) {
            self::checkReturn(node: $node, returnKind: $returnKind, bag: $bag);
        } elseif ($node instanceof Expr\YieldNode) {
            self::checkYield(node: $node, returnKind: $returnKind, bag: $bag);
        } elseif ($node instanceof Stmt\SwitchNode) {
            self::checkSwitchDefaults(node: $node, bag: $bag);
        } elseif ($node instanceof Expr\MatchNode) {
            self::checkMatchDefaults(node: $node, bag: $bag);
        }
    }

    public static function checkJump(Stmt\BreakNode|Stmt\ContinueNode $node, int $loopDepth, int $finallyLoopDepth, DiagnosticBag $bag): void
    {
        self::checkBreakOrContinue(node: $node, loopDepth: $loopDepth, finallyLoopDepth: $finallyLoopDepth, bag: $bag);
    }

    public static function checkArrowReturn(Expr\ArrowFunctionNode $node, DiagnosticBag $bag): void
    {
        if (self::declaredReturnKind($node->returnType()) === self::RETURN_VOID) {
            self::error(bag: $bag, node: $node, code: DiagnosticCode::INVALID_NEVER_RETURN, message: 'A void function must not return a value');
        }
    }

    public static function checkGotos(Node $ast, DiagnosticBag $bag, ?ResourceBudget $budget = null): void
    {
        (new self(bag: $bag, budget: $budget))->scanScope($ast);
    }

    private static function declaredReturnKind(?Node $type): int
    {
        // A union or an intersection is named after all its types, never
        // `void` or `never` alone. `?void` and `?never` are errors of their
        // own (TypeDeclarationRules), as Zend reports them first.
        if (!$type instanceof Decl\TypeNode || $type->isNullable()) {
            return self::RETURN_NORMAL;
        }

        return match (strtolower($type->name())) {
            'void' => self::RETURN_VOID,
            'never' => self::RETURN_NEVER,
            default => self::RETURN_NORMAL,
        };
    }

    private static function checkReturn(Stmt\ReturnNode $node, int $returnKind, DiagnosticBag $bag): void
    {
        if ($returnKind === self::RETURN_NEVER) {
            self::error(bag: $bag, node: $node, code: DiagnosticCode::INVALID_NEVER_RETURN, message: 'A never-returning function must not return');
        } elseif ($returnKind === self::RETURN_VOID && $node->value() !== null) {
            self::error(bag: $bag, node: $node, code: DiagnosticCode::INVALID_NEVER_RETURN, message: 'A void function must not return a value');
        }
    }

    private static function checkYield(Expr\YieldNode $node, int $returnKind, DiagnosticBag $bag): void
    {
        if ($returnKind === self::RETURN_NEVER) {
            self::error(
                bag: $bag,
                node: $node,
                code: DiagnosticCode::INVALID_NEVER_RETURN,
                message: 'Generator return type must be a supertype of Generator, never given',
            );
        } elseif ($returnKind === self::RETURN_VOID) {
            self::error(
                bag: $bag,
                node: $node,
                code: DiagnosticCode::INVALID_NEVER_RETURN,
                message: 'Generator return type must be a supertype of Generator, void given',
            );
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
