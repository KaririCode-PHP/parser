<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Parser;

use KaririCode\Parser\Core\AST\Decl\ParamNode;
use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Token\TokenCursor;
use KaririCode\Parser\ValueObject\Span;

/**
 * The writes of one parse, checked as PHP's compiler checks them (ADR-016):
 * assignment, `++`/`--`, unset, foreach and destructuring targets, `&`
 * operands, appends, closure uses, global and static variables. What every
 * version rejects is reported at once; what only PHP 8.6 accepts is noted
 * for Php85CompatibilityRules. A `&` operand, an append and a `list()`
 * wait for the construct that takes them; settle() checks those left at
 * the end of each statement.
 *
 * Preconditions: the parser hands each target over once it is complete,
 * and calls settle() after every statement.
 * Thread-safety: not thread-safe; one parser owns one context.
 * Side effects: reports diagnostics to the cursor's bag.
 * Example: $problem = $writes->assigned(TokenKind::Assign, $left).
 * References: zend_compile.c (php-src); WriteTargets.
 *
 * @internal
 */
final class WriteContext
{
    /** Variables PHP keeps out of a closure's `use` (zend_is_auto_global()). */
    private const array AUTO_GLOBALS = [
        '$GLOBALS' => true, '$_SERVER' => true, '$_GET' => true, '$_POST' => true, '$_COOKIE' => true,
        '$_FILES' => true, '$_ENV' => true, '$_REQUEST' => true, '$_SESSION' => true,
    ];

    private const string NOT_ASSIGNABLE = 'Cannot assign to this expression';

    private const string NOT_REFERENCEABLE = 'Cannot take a reference to this expression';

    private const string NULLSAFE_REFERENCE = 'Cannot take reference of a nullsafe chain';

    /** The write each assignment operator makes; a compound one modifies. */
    private const array WRITE_KINDS = ['Assign' => WriteKind::Assign, 'CoalesceAssign' => WriteKind::Coalesce];

    /**
     * What waits for the construct that takes it, by object id, in the
     * order built: `&` operands, appends (`$a[]`) not yet written through
     * and `list()` literals not yet assigned to. The parser tests it for
     * `[]` before it calls in.
     *
     * @var array<int, Expr\UnaryNode|Expr\ArrayAccessNode|Expr\ListNode>
     */
    public private(set) array $pending = [];

    /**
     * Whether the function whose body is being parsed returns by reference:
     * its `return` and `yield` fetch a variable for writing, so an append
     * there is a write, as after `&` (zend_compile_return()).
     */
    public bool $returnsRef = false;

    /**
     * The nullsafe chains the function being parsed returns, if it returns
     * by reference: the span of each, and whether it is a call, which only
     * PHP 8.6 takes for writing. They are errors when the function ends,
     * unless a yield made it a generator, whose returns are by value
     * (zend_compile_return()).
     *
     * @var list<array{Span, bool}>
     */
    private array $nullsafeReturns = [];

    /** Whether the function being parsed yields. */
    private bool $generator = false;

    /**
     * Errors only PHP 8.6 reports: the message and the span.
     *
     * @var list<array{string, Span}>
     */
    private array $php86Rejects = [];

    /**
     * The pending `&` operands an array literal holds as elements, by object id.
     *
     * @var array<int, Node>
     */
    private array $elements = [];

    /**
     * Writes only PHP 8.6 accepts: the feature and the target's span.
     *
     * @var list<array{string, Span}>
     */
    private array $php86Writes = [];

    /** Above zero inside an operand Zend does not compile: nothing there is reported. */
    private int $dead = 0;

    /** @var array<int, true> the pending appends to `$GLOBALS`, by object id: whatever takes one, but isset(), empty() and unset(), it is an error */
    private array $globalsAppends = [];

    /**
     * The errors of destructurings, held back in Zend's order until it is
     * known (zend_compile_assign()): Zend compiles a destructuring's value
     * before its list, checks the value of one with a `&` element before
     * anything, and never compiles an element of an enclosing destructuring
     * it refuses. The parser releases them when a destructuring outside any
     * array literal, or such a literal, ends.
     *
     * @var list<array{int, string, Span}>
     */
    public private(set) array $held = [];

    /** Above zero while a destructuring's list is checked: its errors are held. */
    private int $holding = 0;

    /**
     * The object ids note() took inside operands Zend does not compile, in
     * order: leaveDeadCode() looks at those of the operand that ends, and
     * at nothing else that waits.
     *
     * @var list<int>
     */
    private array $deadNotes = [];

    /** A `&` operand, an append or a `list()` just built waits for the construct that takes it. */
    public function note(Expr\UnaryNode|Expr\ArrayAccessNode|Expr\ListNode $node): void
    {
        $id                 = \spl_object_id($node);
        $this->pending[$id] = $node;

        if ($this->dead > 0) {
            $this->deadNotes[] = $id;
        }
    }

    /**
     * An append just built: one to `$GLOBALS` is an error whatever takes it,
     * as Zend compiles the dimension (zend_delayed_compile_dim()); any other
     * waits for the construct that takes it (note()).
     */
    public function noteAppend(Expr\ArrayAccessNode $node): void
    {
        if (WriteTargets::isGlobalsAppend($node)) {
            $this->globalsAppends[\spl_object_id($node)] = true;
        }

        $this->note($node);
    }

    /**
     * $node, an operand of isset() or empty(): an append to `$GLOBALS`
     * itself is read as any other there, "Cannot use [] for reading"
     * (zend_compile_isset_or_empty()); one deeper in it is not.
     */
    public function readInIsset(Node $node): void
    {
        unset($this->globalsAppends[\spl_object_id($node)]);
    }

    /**
     * An argument, which PHP may pass by reference, writes its appends; one
     * to `$GLOBALS` is an error whatever takes it. A nullsafe operator in
     * its chain makes Zend compile it as any value (zend_compile_args()),
     * which reads its appends.
     */
    public function settleArgument(Node $argument, TokenCursor $cursor): void
    {
        if (WriteTargets::isShortCircuited($argument)) {
            return;
        }

        if (WriteTargets::hasGlobalsAppend($argument)) {
            $this->report(cursor: $cursor, code: DiagnosticCode::INVALID_ASSIGNMENT_TARGET, message: 'Cannot append to $GLOBALS', span: $argument->span());
        }

        $this->settleAppends($argument);
    }

    /** $value, if a pending `&` operand, is an element of an array literal. */
    public function markElement(Node $value): void
    {
        $id = \spl_object_id($value);

        if (isset($this->pending[$id])) {
            $this->elements[$id] = $value;
        }
    }

    /**
     * Why PHP rejects $target, an assignable variable (no destructuring
     * list), as what an assignment with operator $kind writes; null when it
     * accepts it, or only PHP 8.6 does, which is noted. A VariableNode is
     * one of WriteTargets::SPECIAL_VARIABLES: the parser lets any other
     * take the write unasked.
     */
    public function assigned(TokenKind $kind, Node $target): ?string
    {
        $write = self::WRITE_KINDS[$kind->name] ?? WriteKind::Modify;

        if ($target instanceof Expr\VariableNode) {
            return WriteTargets::special($target->name(), $write);
        }

        // write() inline: an assignment is the write a parse checks most.
        if ($this->pending !== []) {
            $this->settleAppends($target);
        }

        $verdict = WriteTargets::verdict($target, $write);

        if ($verdict !== null && $verdict[1] !== null) {
            $this->notePhp86Write($verdict[1], $target->span());

            return null;
        }

        return $verdict === null ? null : $verdict[0];
    }

    /**
     * A destructuring list assigned: `=` takes one, a compound assignment
     * none. Whether the list takes a `&` element, at any depth.
     */
    public function checkDestructuring(TokenKind $kind, Expr\ArrayLiteralNode|Expr\ListNode $list, TokenCursor $cursor): bool
    {
        // No finally block: the parse's end drops what an interrupted one holds (takeWrites()).
        ++$this->holding;
        $references = $kind === TokenKind::Assign && $this->checkList($list, $cursor);

        if ($kind !== TokenKind::Assign) {
            $this->report(cursor: $cursor, code: DiagnosticCode::INVALID_ASSIGNMENT_TARGET, message: self::NOT_ASSIGNABLE, span: $list->span());
        }

        --$this->holding;

        return $references;
    }

    /**
     * The value of a destructuring list with a `&` element
     * (zend_compile_assign()): a variable or a call, which Zend fetches to
     * write by reference, an append included. Zend checks it before the
     * list: its error is held before the list's, which start at $from.
     */
    public function checkReferencedValue(Node $value, int $from, TokenCursor $cursor): void
    {
        // A stray `&` is a syntax error (settle()).
        if (isset($this->pending[\spl_object_id($value)]) && $value instanceof Expr\UnaryNode) {
            return;
        }

        $message = match (true) {
            !self::isVariableOrCall($value) => 'Cannot assign reference to non referenceable value',
            // A pipe compiles as the call it is.
            $value instanceof Expr\VariableNode, $value instanceof Expr\BinaryNode => null,
            default => WriteTargets::verdict($value, WriteKind::Reference)[0] ?? null,
        };

        if ($message !== null && $this->dead === 0) {
            \array_splice(array: $this->held, offset: $from, length: 0, replacement: [[DiagnosticCode::INVALID_ASSIGNMENT_TARGET, $message, $value->span()]]);
        }
        if ($this->pending !== []) {
            $this->settleAppends($value);
        }
    }

    /** Where the held errors of the destructuring or the array literal at $span start. */
    public function heldFrom(Span $span): int
    {
        foreach ($this->held as $index => [, , $at]) {
            if (self::within($at, $span)) {
                return $index;
            }
        }

        return \count($this->held);
    }

    /**
     * Zend compiles the array literal $array as a value: it first evaluates
     * what folds of it (ConstantEvaluation), then the errors the literal
     * held come out.
     */
    public function evaluateArray(Expr\ArrayLiteralNode $array, TokenCursor $cursor): void
    {
        $this->evaluate(new ConstantEvaluation($array), $cursor);

        if ($this->held !== []) {
            $this->release($cursor, $this->heldFrom($array->span()));
        }
    }

    /** Zend evaluates the class and name of the class constant fetch $node before it compiles them (zend_compile_class_const()). */
    public function evaluateClassConstant(Expr\ClassConstAccessNode $node, TokenCursor $cursor): void
    {
        $this->evaluate(new ConstantEvaluation(...ConstantEvaluation::classConstant($node)), $cursor);
    }

    /** What waits in a branch a constant condition drops is gone; the first append reached is read. */
    private function evaluate(ConstantEvaluation $evaluation, TokenCursor $cursor): void
    {
        foreach ($evaluation->dropped as $branch) {
            $this->dropWithin($branch->span());
        }

        // By place: parentheses rebuild a node (withAttribute()), the append noted is the one inside.
        $appends = [];

        foreach ($this->pending as $id => $node) {
            if ($node instanceof Expr\ArrayAccessNode) {
                $appends[$node->span()->startOffset . ':' . $node->span()->endOffset] = $id;
            }
        }

        $read = false;

        foreach ($evaluation->appends as $append) {
            $id = $appends[$append->span()->startOffset . ':' . $append->span()->endOffset] ?? null;

            if ($id !== null) {
                if (!$read) {
                    $this->report(cursor: $cursor, code: DiagnosticCode::INVALID_ASSIGNMENT_TARGET, message: 'Cannot use [] for reading', span: $append->span());
                    $read = true;
                }
                $this->drop($id);
            }
        }
    }

    /** Reports every held error, in order. */
    private function releaseAll(TokenCursor $cursor): void
    {
        $held       = $this->held;
        $this->held = [];

        foreach ($held as [$code, $message, $span]) {
            $this->reportParsed(cursor: $cursor, code: $code, message: $message, span: $span);
        }
    }

    /** Reports the held errors from $from on, in order. */
    public function release(TokenCursor $cursor, int $from): void
    {
        /** @var list<array{int, string, Span}> $released array_splice() returns an array to both analysers, though it keeps the list it takes from (E-077). */
        $released = \array_splice($this->held, $from);

        foreach ($released as [$code, $message, $span]) {
            $this->reportParsed(cursor: $cursor, code: $code, message: $message, span: $span);
        }
    }

    /** The value of an assignment while a `&` operand is pending: one, which only `=` to a variable takes. */
    public function checkAssignedValue(TokenKind $kind, Node $left, Node $value, TokenCursor $cursor): void
    {
        $ref = $kind === TokenKind::Assign && self::asList($left) === null ? $this->takeReference($value) : null;

        if ($ref !== null) {
            $this->checkVariable(target: $ref->operand(), kind: WriteKind::Reference, otherwise: self::NOT_REFERENCEABLE, cursor: $cursor);
        }
    }

    /** The operand of `++` or `--`. */
    public function checkModified(Node $operand, TokenCursor $cursor): void
    {
        $this->checkVariable(target: $operand, kind: WriteKind::Modify, otherwise: 'Cannot increment or decrement this expression', cursor: $cursor);
    }

    public function checkUnset(Node $variable, TokenCursor $cursor): void
    {
        $this->checkVariable(target: $variable, kind: WriteKind::Unset, otherwise: 'Cannot unset this expression', cursor: $cursor);
    }

    /** The key and value of a foreach, which PHP assigns on each iteration. */
    public function checkForeach(?Node $key, Node $value, TokenCursor $cursor): void
    {
        if ($key !== null) {
            $this->checkForeachKey($key, $cursor);
        }

        $ref  = $this->takeReference($value);
        $list = self::asList($value);

        if ($ref !== null) {
            $this->checkVariable(target: $ref->operand(), kind: WriteKind::Assign, otherwise: self::NOT_REFERENCEABLE, cursor: $cursor);
        } elseif ($list !== null) {
            $this->checkList($list, $cursor);
        } else {
            $this->checkVariable(target: $value, kind: WriteKind::Assign, otherwise: self::NOT_ASSIGNABLE, cursor: $cursor);
        }
    }

    /** A variable of `global`: a variable, a variable variable included. */
    public function checkGlobal(Node $variable, TokenCursor $cursor): void
    {
        if (!$variable instanceof Expr\VariableNode || $variable->attribute('parenthesized') === true) {
            $this->report(cursor: $cursor, code: DiagnosticCode::UNEXPECTED_TOKEN, message: 'Expected a variable', span: $variable->span());
        } elseif ($variable->name() === '$this') {
            $this->report(cursor: $cursor, code: DiagnosticCode::INVALID_ASSIGNMENT_TARGET, message: 'Cannot use $this as global variable', span: $variable->span());
        }
    }

    /** An item of `static`: a named variable, with its initializer or not. */
    public function checkStatic(Node $item, TokenCursor $cursor): void
    {
        $variable = $item instanceof Expr\AssignNode && $item->operator() === TokenKind::Assign ? $item->target() : $item;

        if (!$variable instanceof Expr\VariableNode || $variable->nameExpression() !== null || \str_starts_with($variable->name(), '$$') || $variable->attribute('parenthesized') === true) {
            $this->report(cursor: $cursor, code: DiagnosticCode::UNEXPECTED_TOKEN, message: 'Expected a variable', span: $item->span());
        } elseif ($variable->name() === '$this') {
            $this->report(cursor: $cursor, code: DiagnosticCode::INVALID_ASSIGNMENT_TARGET, message: 'Cannot use $this as static variable', span: $variable->span());
        }
    }

    /**
     * The variables a closure imports.
     *
     * @param list<Node> $params
     * @param list<Node> $uses
     */
    public function checkUses(array $params, array $uses, TokenCursor $cursor): void
    {
        $names = [];

        foreach ($params as $param) {
            if ($param instanceof ParamNode) {
                $names['$' . $param->name()] = false;
            }
        }

        foreach ($uses as $use) {
            $variable = $use instanceof Expr\UnaryNode ? $use->operand() : $use;
            $name     = $variable instanceof Expr\VariableNode ? $variable->name() : '';
            $problem  = self::useProblem($name, $names);

            if ($problem !== null) {
                $this->report(cursor: $cursor, code: DiagnosticCode::INVALID_ASSIGNMENT_TARGET, message: $problem, span: $use->span());
            }

            $names[$name] = true;
        }
    }

    /** The appends under $node, a write's target or an argument, are written: none is read. */
    public function settleAppends(Node $node): void
    {
        // The only fetches that wait are appends.
        while ($this->pending !== [] && ($node instanceof Expr\ArrayAccessNode || $node instanceof Expr\PropertyAccessNode)) {
            $id   = \spl_object_id($node);
            $node = $node instanceof Expr\PropertyAccessNode ? $node->object() : $node->array();
            $this->drop($id);
        }
    }

    /**
     * The end of a statement: a `&` element of an array literal is checked
     * as PHP takes it, any other `&` left is out of place, and an append no
     * write took is read.
     */
    public function settle(TokenCursor $cursor): void
    {
        $this->releaseAll($cursor);

        $elements       = $this->elements;
        $this->elements = [];

        // The `&` operands first: checking an element writes the appends under it.
        foreach ($this->pending as $id => $node) {
            if ($node instanceof Expr\UnaryNode) {
                unset($this->pending[$id]);
                $this->settleReference(node: $node, element: isset($elements[$id]), cursor: $cursor);
            }
        }

        foreach ($this->pending as $id => $node) {
            if ($node instanceof Expr\ArrayAccessNode) {
                $this->report(cursor: $cursor, code: DiagnosticCode::INVALID_ASSIGNMENT_TARGET, message: ($this->globalsAppends[$id] ?? false) ? 'Cannot append to $GLOBALS' : 'Cannot use [] for reading', span: $node->span());
            } else {
                $this->reportParsed(cursor: $cursor, code: DiagnosticCode::UNEXPECTED_TOKEN, message: 'Cannot use list() as standalone expression', span: $node->span());
            }
        }

        $this->pending        = [];
        $this->globalsAppends = [];
    }

    /**
     * An operand Zend does not compile starts (ExpressionParser): its
     * writes are not checked. Returns where its notes start, for
     * leaveDeadCode().
     *
     * @return int<0, max>
     */
    public function enterDeadCode(): int
    {
        ++$this->dead;

        return \count($this->deadNotes);
    }

    /**
     * The operand ends: the appends and the `&` elements it left waiting
     * are dropped, since nothing in it is compiled. A stray `&` and a
     * `list()` nothing assigns stay: they are syntax errors, which Zend
     * reports compiled or not (settle()). So do the appends of an operand
     * the constant evaluation of an array literal visits ($evaluated),
     * which reports them. The cost is the operand's own notes, whatever
     * waits around it.
     *
     * @param int<0, max> $from enterDeadCode()'s result
     */
    public function leaveDeadCode(int $from, bool $evaluated): void
    {
        --$this->dead;

        foreach (\array_splice($this->deadNotes, $from) as $id) {
            $node = $this->pending[$id] ?? null;

            if (($node instanceof Expr\ArrayAccessNode && !$evaluated) || ($node !== null && isset($this->elements[$id]))) {
                unset($this->elements[$id]);
                $this->drop($id);
            }
        }
    }

    /**
     * A function's body starts: it returns by reference or not. Returns the
     * state of the function around it, for leaveFunction().
     *
     * @return array{bool, list<array{Span, bool}>, bool, list<array{int, string, Span}>}
     */
    public function enterFunction(bool $returnsRef): array
    {
        $outer = [$this->returnsRef, $this->nullsafeReturns, $this->generator, $this->held];
        [$this->returnsRef, $this->nullsafeReturns, $this->generator, $this->held] = [$returnsRef, [], false, []];

        return $outer;
    }

    /**
     * The body ends: unless it yields, each nullsafe chain it returns by
     * reference is an error. Returns whether it yields: Zend's parser marks
     * such a function a generator (ZEND_ACC_GENERATOR) before the compiler
     * reads its body.
     *
     * @param array{bool, list<array{Span, bool}>, bool, list<array{int, string, Span}>} $outer enterFunction()'s result
     */
    public function leaveFunction(array $outer, TokenCursor $cursor): bool
    {
        $generator = $this->generator;

        // Zend compiles a function's body where it compiles the function.
        $this->releaseAll($cursor);

        if (!$generator) {
            foreach ($this->nullsafeReturns as [$span, $call]) {
                $this->reportNullsafe(call: $call, span: $span, cursor: $cursor);
            }
        }

        [$this->returnsRef, $this->nullsafeReturns, $this->generator, $this->held] = $outer;

        return $generator;
    }

    /**
     * $function, flagged `generator` when its body yields (leaveFunction()'s result).
     *
     * @template T of Node
     *
     * @param T $function
     *
     * @return T
     */
    public static function generator(Node $function, bool $yields): Node
    {
        return $yields ? $function->withAttribute('generator', true) : $function;
    }

    /** A value the function being parsed, which returns by reference, returns: written, and no nullsafe chain. */
    public function returnedByReference(Node $value): void
    {
        $call = WriteTargets::nullsafeReference($value);

        if ($call !== null && $this->dead === 0) {
            $this->nullsafeReturns[] = [$value->span(), $call];
        }

        if ($this->pending !== []) {
            $this->settleAppends($value);
        }
    }

    /** A value the function being parsed, which returns by reference, yields: written, and no nullsafe chain. */
    public function yieldedByReference(Node $value, TokenCursor $cursor): void
    {
        $call = WriteTargets::nullsafeReference($value);

        if ($call !== null) {
            $this->reportNullsafe(call: $call, span: $value->span(), cursor: $cursor);
        }

        if ($this->pending !== []) {
            $this->settleAppends($value);
        }
    }

    /** A yield or a yield from: the function being parsed is a generator. */
    public function yielded(): void
    {
        $this->generator = true;
    }

    /**
     * The errors only PHP 8.6 reports, noted since the last take.
     *
     * @return list<array{string, Span}>
     */
    public function takeRejects(): array
    {
        $rejects            = $this->php86Rejects;
        $this->php86Rejects = [];

        return $rejects;
    }

    /**
     * The writes only PHP 8.6 accepts noted since the last take; drops what
     * an interrupted parse left pending.
     *
     * @return list<array{string, Span}>
     */
    public function takeWrites(): array
    {
        $writes                = $this->php86Writes;
        $this->php86Writes     = $this->pending = $this->elements = $this->nullsafeReturns = $this->globalsAppends = $this->held = [];
        $this->returnsRef      = $this->generator = false;
        $this->holding         = 0;

        return $writes;
    }

    // ── Checks ───────────────────────────────────────────────────────────

    /** $target where PHP's grammar wants a variable: WriteTargets' verdict, or $otherwise. */
    private function checkVariable(Node $target, WriteKind $kind, string $otherwise, TokenCursor $cursor): void
    {
        $message = WriteTargets::isVariable($target) ? $this->write($target, $kind) : $otherwise;

        if ($message !== null) {
            $this->report(cursor: $cursor, code: DiagnosticCode::INVALID_ASSIGNMENT_TARGET, message: $message, span: $target->span());
        }
    }

    /**
     * Why PHP rejects writing $target as $kind writes it, once the appends
     * under it are written; null when every version accepts the write, or
     * when only PHP 8.6 does, which is noted for Php85CompatibilityRules.
     */
    private function write(Node $target, WriteKind $kind): ?string
    {
        if ($target instanceof Expr\VariableNode) {
            return isset(WriteTargets::SPECIAL_VARIABLES[$target->name()]) ? WriteTargets::special($target->name(), $kind) : null;
        }

        if ($this->pending !== []) {
            $this->settleAppends($target);
        }

        $verdict = WriteTargets::verdict($target, $kind);

        if ($verdict !== null && $verdict[1] !== null) {
            $this->notePhp86Write($verdict[1], $target->span());

            return null;
        }

        return $verdict === null ? null : $verdict[0];
    }

    private function checkForeachKey(Node $key, TokenCursor $cursor): void
    {
        if ($this->takeReference($key) !== null) {
            $this->report(cursor: $cursor, code: DiagnosticCode::INVALID_ASSIGNMENT_TARGET, message: 'Key element cannot be a reference', span: $key->span());
        } elseif (self::asList($key) !== null) {
            $this->report(cursor: $cursor, code: DiagnosticCode::INVALID_ASSIGNMENT_TARGET, message: 'Cannot use list as key element', span: $key->span());
        } else {
            $this->checkVariable(target: $key, kind: WriteKind::Assign, otherwise: self::NOT_ASSIGNABLE, cursor: $cursor);
        }
    }

    /** A destructuring list, as zend_compile_list_assign() compiles one; whether it takes a `&` element, at any depth. */
    private function checkList(Expr\ArrayLiteralNode|Expr\ListNode $list, TokenCursor $cursor): bool
    {
        $references = false;
        $this->takeList($list);
        $items   = $list instanceof Expr\ListNode ? $list->variables() : $list->items();
        $present = \array_filter($items);
        // list_is_keyed(): the first item present decides.
        $first = \reset($present);
        $keyed = $first instanceof Expr\ArrayItemNode && $first->key() !== null;

        if ($present === []) {
            $this->report(cursor: $cursor, code: DiagnosticCode::INVALID_ASSIGNMENT_TARGET, message: 'Cannot use empty list', span: $list->span());
        }

        foreach ($items as $item) {
            $problem = self::itemProblem($item, $keyed);

            if ($problem !== null) {
                $this->refuse(cursor: $cursor, message: $problem, element: $item ?? $list);
            } elseif ($item instanceof Expr\ArrayItemNode) {
                $references = $this->checkElement(value: $item->value(), short: $list instanceof Expr\ArrayLiteralNode, cursor: $cursor) || $references;
            }
        }

        return $references;
    }

    /**
     * An element of a destructuring list: a `&` variable, a nested list in
     * the same syntax, or a writable variable; whether it takes a `&`
     * element (zend_propagate_list_refs()).
     */
    private function checkElement(Node $value, bool $short, TokenCursor $cursor): bool
    {
        $ref  = $this->takeReference($value);
        $list = self::asList($value);

        if ($ref !== null) {
            $this->checkVariable(target: $ref->operand(), kind: WriteKind::ListElement, otherwise: self::NOT_REFERENCEABLE, cursor: $cursor);

            return true;
        }
        if ($value instanceof Expr\ArrayLiteralNode && $value->isLongSyntax()) {
            // zend_verify_list_assign_target()
            $this->refuse(cursor: $cursor, message: 'Cannot assign to array(), use [] instead', element: $value);
        } elseif ($list === null) {
            $this->checkListElement($value, $cursor);
        } elseif (($list instanceof Expr\ArrayLiteralNode) === $short) {
            return $this->checkList($list, $cursor);
        } else {
            $this->takeList($list);
            $this->refuse(cursor: $cursor, message: 'Cannot mix [] and list()', element: $list);
        }

        return false;
    }

    /** An element of a destructuring list that is no `&` operand and no nested list. */
    private function checkListElement(Node $value, TokenCursor $cursor): void
    {
        $message = $this->write($value, WriteKind::ListElement);

        if ($message !== null) {
            $this->refuse(cursor: $cursor, message: $message, element: $value);
        }
    }

    /**
     * Zend refuses an element of a destructuring before it compiles it
     * (zend_compile_list_assign()): the errors held inside give way.
     */
    private function refuse(TokenCursor $cursor, string $message, Node $element): void
    {
        $span = $element->span();
        $this->forgetHeld($span);
        $this->report(cursor: $cursor, code: DiagnosticCode::INVALID_ASSIGNMENT_TARGET, message: $message, span: $span);
    }

    /** Code Zend never compiles at $span: what waits or is held there is gone. */
    private function dropWithin(Span $span): void
    {
        foreach ($this->pending as $id => $node) {
            if (self::within($node->span(), $span)) {
                unset($this->elements[$id]);
                $this->drop($id);
            }
        }

        $this->forgetHeld($span);
    }

    /** The held errors at $span give way: Zend never compiles that code. */
    private function forgetHeld(Span $span): void
    {
        $kept = [];

        foreach ($this->held as $error) {
            if (!self::within($error[2], $span)) {
                $kept[] = $error;
            }
        }

        $this->held = $kept;
    }

    private static function within(Span $inner, Span $outer): bool
    {
        return $inner->startOffset >= $outer->startOffset && $inner->endOffset <= $outer->endOffset;
    }

    /** A `&` operand a statement left: an array literal's element is checked as PHP takes it, any other is out of place. */
    private function settleReference(Expr\UnaryNode $node, bool $element, TokenCursor $cursor): void
    {
        if ($element) {
            $this->checkVariable(target: $node->operand(), kind: WriteKind::Element, otherwise: self::NOT_REFERENCEABLE, cursor: $cursor);
        } else {
            $this->reportParsed(cursor: $cursor, code: DiagnosticCode::UNEXPECTED_TOKEN, message: "Unexpected '&' (Ampersand) in expression", span: $node->span());
        }
    }

    /** A `list()` literal, if $list is one, is assigned to. */
    private function takeList(Expr\ArrayLiteralNode|Expr\ListNode $list): void
    {
        $this->drop(\spl_object_id($list));
    }

    /** Whether $node is a `&` operand not yet taken; it is taken now. */
    private function takeReference(Node $node): ?Expr\UnaryNode
    {
        $id = \spl_object_id($node);

        if ($node instanceof Expr\UnaryNode && isset($this->pending[$id])) {
            unset($this->elements[$id]);
            $this->drop($id);

            return $node;
        }

        return null;
    }

    /**
     * The item with object id $id, if any, no longer waits. An emptied map
     * becomes the shared empty array again, which keeps each `pending !== []`
     * test of the parser a pointer comparison: an array unset() empties is
     * compared element by element.
     */
    private function drop(int $id): void
    {
        unset($this->pending[$id], $this->globalsAppends[$id]);

        if ($this->pending === []) {
            $this->pending = [];
        }
    }

    /** A write only PHP 8.6 accepts, for Php85CompatibilityRules; none in an operand Zend does not compile. */
    private function notePhp86Write(string $feature, Span $span): void
    {
        if ($this->dead === 0) {
            $this->php86Writes[] = [$feature, $span];
        }
    }

    /** A reference to a nullsafe chain: an error on every version, or, for a call, on PHP 8.6. */
    private function reportNullsafe(bool $call, Span $span, TokenCursor $cursor): void
    {
        if (!$call) {
            $this->report(cursor: $cursor, code: DiagnosticCode::INVALID_ASSIGNMENT_TARGET, message: self::NULLSAFE_REFERENCE, span: $span);
        } elseif ($this->dead === 0) {
            $this->php86Rejects[] = [self::NULLSAFE_REFERENCE, $span];
        }
    }

    /** An error Zend's compiler reports: none in an operand it does not compile. */
    private function report(TokenCursor $cursor, int $code, string $message, Span $span): void
    {
        if ($this->dead !== 0) {
            return;
        }

        if ($this->holding > 0) {
            $this->held[] = [$code, $message, $span];
        } else {
            $this->reportParsed(cursor: $cursor, code: $code, message: $message, span: $span);
        }
    }

    /** An error Zend's parser reports, compiled or not. */
    private function reportParsed(TokenCursor $cursor, int $code, string $message, Span $span): void
    {
        $cursor->bag()?->error(code: $code, pass: PassKind::Parse, message: $message, span: $span);
    }

    // ── Rules ────────────────────────────────────────────────────────────

    private static function itemProblem(?Node $item, bool $keyed): ?string
    {
        return match (true) {
            !$item instanceof Expr\ArrayItemNode => $keyed ? 'Cannot use empty array entries in keyed array assignment' : null,
            $item->isUnpack()                    => 'Spread operator is not supported in assignments',
            ($item->key() !== null) !== $keyed   => 'Cannot mix keyed and unkeyed array entries in assignments',
            default                              => null,
        };
    }

    /** @param array<string, bool> $names the parameters (false) and earlier uses (true), by name */
    private static function useProblem(string $name, array $names): ?string
    {
        return match (true) {
            $name === '$this'                 => 'Cannot use $this as lexical variable',
            isset(self::AUTO_GLOBALS[$name])  => 'Cannot use auto-global as lexical variable',
            ($names[$name] ?? null) === true  => "Cannot use variable {$name} twice",
            ($names[$name] ?? null) === false => "Cannot use lexical variable {$name} as a parameter name",
            default                           => null,
        };
    }

    /** A destructuring list: `[...]` or `list(...)`, not `array(...)`. */
    /**
     * zend_is_variable_or_call(): a variable, a dimension, a property, a
     * static property, a call or a pipe (PHP 8.5), parenthesized or not.
     */
    private static function isVariableOrCall(Node $node): bool
    {
        return match (true) {
            $node instanceof Expr\VariableNode, $node instanceof Expr\ArrayAccessNode, $node instanceof Expr\PropertyAccessNode,
            $node instanceof Expr\FunctionCallNode, $node instanceof Expr\MethodCallNode, $node instanceof Expr\StaticCallNode => true,
            $node instanceof Expr\ClassConstAccessNode => \str_starts_with($node->member(), '$'),
            default => $node instanceof Expr\BinaryNode && $node->operator() === TokenKind::PipeForward,
        };
    }

    private static function asList(Node $node): Expr\ArrayLiteralNode|Expr\ListNode|null
    {
        return $node instanceof Expr\ListNode || ($node instanceof Expr\ArrayLiteralNode && !$node->isLongSyntax()) ? $node : null;
    }
}
