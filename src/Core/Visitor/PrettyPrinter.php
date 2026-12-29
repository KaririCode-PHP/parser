<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Visitor;

use KaririCode\Parser\Core\AST\Decl;
use KaririCode\Parser\Core\AST\ErrorNode;
use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt;
use KaririCode\Parser\Enum\InterpolationKind;
use KaririCode\Parser\Enum\PropertyHookKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\Exception\UnprintableNodeException;
use KaririCode\Parser\ValueObject\Comment;

/**
 * Prints a tree back to PHP source that re-parses to the same structure;
 * binary, ternary and coalesce expressions are fully parenthesised, so the
 * output never depends on precedence. The comments the parser attached to a
 * node (ADR-015) are printed on their own lines before it; the original
 * layout is not kept.
 *
 * Preconditions: the tree comes from PhpParser; ErrorNodes print as
 * comments.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Visitor\PrettyPrinter;
 *
 * $ast = (new PhpParser())->parse('<?php $total = $price + $tax * 2;')->ast;
 * assert($ast !== null);
 *
 * $php = (new PrettyPrinter())->printFile($ast);
 *
 * assert(str_contains($php, '$total = ($price + ($tax * 2));'));
 * ```
 *
 * References: tests/Integration/RoundTripTest. ARFA 1.3 P1: the tree is read,
 * never changed.
 *
 * @api
 */
final class PrettyPrinter
{
    private const string INDENT = '    ';

    private int $depth = 0;

    public function __construct(private readonly bool $strict = false) {}

    /**
     * Prints a whole file: `<?php` followed by the program statements. Text
     * before the first opening tag, such as a shebang line, comes first, as
     * PHP needs it there: the CLI skips a shebang only on the first line, and
     * `declare(strict_types=1)` must be the first statement. Each print
     * starts at depth zero, so a strict failure leaves no indentation behind.
     */
    public function printFile(Node $program): string
    {
        $statements  = $program instanceof Stmt\BlockNode ? $program->statements() : [$program];
        $first       = $statements[0] ?? null;
        $this->depth = 0;

        return $first instanceof Stmt\InlineHtmlNode
            ? $first->content() . "<?php\n" . $this->statements(\array_slice($statements, 1))
            : "<?php\n\n" . $this->statements($statements);
    }

    public function print(Node $node): string
    {
        $this->depth = 0;

        return self::isStatement($node) ? $this->statement($node) : $this->expr($node);
    }

    // ── Statements ───────────────────────────────────────────────────────

    /** @param list<Node> $statements */
    private function statements(array $statements): string
    {
        $out = '';

        foreach ($statements as $statement) {
            $out .= str_repeat(self::INDENT, $this->depth) . $this->statement($statement);
        }

        return $out;
    }

    /**
     * The node's comments, each on a line of its own: written where the
     * node's first line starts, each followed by a line break and the
     * indentation that line starts with again.
     */
    private function comments(Node $node): string
    {
        $pad = str_repeat(self::INDENT, $this->depth);
        $out = '';

        foreach ($node->comments() as $comment) {
            $out .= self::aligned(text: $comment->text, pad: $pad) . "\n" . $pad;
        }

        return $out;
    }

    /**
     * A block comment whose every line after the first starts with blanks
     * and `*` realigned under its first line at $pad, as nikic/php-parser's
     * printer aligns doc comments; any other comment as written.
     */
    private static function aligned(string $text, string $pad): string
    {
        if (preg_match('/\A\/\*[^\n]*(?:\n[ \t]+\*[^\n]*)+\z/', $text) !== 1) {
            return $text;
        }

        return (string) preg_replace(pattern: '/\n[ \t]+\*/', replacement: "\n{$pad} *", subject: $text);
    }

    private function statement(Node $n): string
    {
        return $this->comments($n) . match (true) {
            $n instanceof Stmt\BlockNode          => $this->block($n->statements()) . "\n",
            $n instanceof Stmt\ExpressionStmtNode => $this->expr($n->expression()) . ";\n",
            $n instanceof Stmt\EchoNode           => 'echo ' . $this->list($n->expressions()) . ";\n",
            $n instanceof Stmt\ReturnNode         => 'return' . ($n->value() !== null ? ' ' . $this->expr($n->value()) : '') . ";\n",
            $n instanceof Stmt\BreakNode          => 'break' . ($n->expression() !== null ? ' ' . $this->expr($n->expression()) : '') . ";\n",
            $n instanceof Stmt\ContinueNode       => 'continue' . ($n->expression() !== null ? ' ' . $this->expr($n->expression()) : '') . ";\n",
            $n instanceof Stmt\ThrowNode          => 'throw ' . $this->optional($n->expression()) . ";\n",
            $n instanceof Stmt\GotoNode           => 'goto ' . $this->optional($n->expression()) . ";\n",
            $n instanceof Stmt\LabelNode          => $n->name() . ":\n",
            $n instanceof Stmt\GlobalNode         => 'global ' . $this->list($n->variables()) . ";\n",
            $n instanceof Stmt\StaticVarNode      => 'static ' . $this->list($n->children()) . ";\n",
            $n instanceof Stmt\UnsetNode          => 'unset(' . $this->list($n->variables()) . ");\n",
            // PHP drops the newline right after a close tag: print one, keep the content
            $n instanceof Stmt\InlineHtmlNode     => "?>\n{$n->content()}<?php\n",
            // The data after it is not PHP: write it back byte for byte.
            $n instanceof Stmt\HaltCompilerNode   => '__halt_compiler();' . $n->remaining(),
            $n instanceof Stmt\NopNode            => ";\n",
            $n instanceof Stmt\IfNode             => $this->printIf($n),
            $n instanceof Stmt\WhileNode          => 'while (' . $this->expr($n->condition()) . ') ' . $this->body($n->body()),
            $n instanceof Stmt\DoWhileNode        => 'do ' . rtrim($this->body($n->body())) . ' while (' . $this->expr($n->condition()) . ");\n",
            $n instanceof Stmt\ForStmtNode        => 'for (' . $this->list($n->init()) . '; ' . $this->list($n->condition()) . '; ' . $this->list($n->step()) . ') ' . $this->body($n->body()),
            $n instanceof Stmt\ForEachNode        => 'foreach (' . $this->expr($n->iterable()) . ' as ' . ($n->keyVariable() !== null ? $this->expr($n->keyVariable()) . ' => ' : '') . $this->expr($n->valueVariable()) . ') ' . $this->body($n->body()),
            $n instanceof Stmt\SwitchNode         => $this->printSwitch($n),
            $n instanceof Stmt\TryCatchNode       => $this->printTry($n),
            $n instanceof Stmt\DeclareNode        => $this->printDeclare($n),
            $n instanceof Stmt\UseGroupNode       => $this->printUseGroup($n),
            $n instanceof Stmt\ConstNode          => $this->attrs($n->attributeGroups()) . 'const ' . $this->assignments($n->constants()) . ";\n",
            default => $this->declaration($n),
        };
    }

    private function declaration(Node $n): string
    {
        return match (true) {
            $n instanceof Decl\UseNode            => 'use ' . self::useKind($n->type()) . $n->name() . ($n->alias() !== null ? " as {$n->alias()}" : '') . ";\n",
            $n instanceof Decl\NamespaceNode      => $this->printNamespace($n),
            $n instanceof Decl\FunctionNode       => $this->attrs($n->attributeGroups()) . 'function ' . ($n->returnsRef() ? '&' : '') . $n->name() . $this->signature($n->params(), $n->returnType()) . ' ' . $this->bodyOf($n->body()),
            $n instanceof Decl\ClassNode          => $this->printClass($n),
            $n instanceof Decl\InterfaceNode      => $this->attrs($n->attributeGroups()) . "interface {$n->name()}" . ($n->extends_() !== [] ? ' extends ' . $this->list($n->extends_()) : '') . "\n" . $this->members($n->members()),
            $n instanceof Decl\TraitNode          => $this->attrs($n->attributeGroups()) . "trait {$n->name()}\n" . $this->members($n->members()),
            $n instanceof Decl\EnumNode           => implode('', [
                $this->attrs($n->attributeGroups()),
                "enum {$n->name()}",
                ($n->scalarType() !== null ? ': ' . $this->expr($n->scalarType()) : ''),
                ($n->implements_() !== [] ? ' implements ' . $this->list($n->implements_()) : ''),
                "\n",
                $this->members($n->members()),
            ]),
            default => $this->memberDeclaration($n),
        };
    }

    private function memberDeclaration(Node $n): string
    {
        return match (true) {
            $n instanceof Decl\EnumCaseNode       => $this->attrs($n->attributeGroups()) . "case {$n->name()}" . ($n->value() !== null ? ' = ' . $this->expr($n->value()) : '') . ";\n",
            $n instanceof Decl\MethodNode         => $this->printMethod($n),
            $n instanceof Decl\PropertyNode       => $this->printProperty($n),
            $n instanceof Decl\ClassConstantNode  => $this->attrs($n->attributeGroups()) . ($n->isFinal() ? 'final ' : '') . $this->visibilityOf($n, $n->visibility()) . 'const ' . ($n->type() !== null ? $this->expr($n->type()) . ' ' : '') . "{$n->name()} = " . $this->expr($n->value()) . ";\n",
            $n instanceof Decl\TraitUseNode       => 'use ' . $this->list($n->traits()) . ($n->adaptations() === [] ? ";\n" : ' ' . $this->block($n->adaptations()) . "\n"),
            $n instanceof Decl\TraitPrecedenceNode => $this->expr($n->trait()) . "::{$n->method()} insteadof " . $this->list($n->insteadof()) . ";\n",
            $n instanceof Decl\TraitAliasNode     => $this->printTraitAlias($n),
            default                               => $this->expr($n) . ";\n",
        };
    }

    /** @param list<Node> $statements */
    private function block(array $statements): string
    {
        ++$this->depth;
        $inner = $this->statements($statements);
        --$this->depth;

        return "{\n{$inner}" . str_repeat(self::INDENT, $this->depth) . '}';
    }

    /** Control-structure body, always braced (alternative syntax is normalised). */
    private function body(Node $body): string
    {
        return $this->block($body instanceof Stmt\BlockNode ? $body->statements() : [$body]) . "\n";
    }

    private function bodyOf(?Node $body): string
    {
        return $body === null ? ";\n" : $this->body($body);
    }

    private function printIf(Stmt\IfNode $n): string
    {
        $pad = str_repeat(self::INDENT, $this->depth);
        $out = 'if (' . $this->expr($n->condition()) . ') ' . rtrim($this->body($n->thenBranch()));

        foreach ($n->elseIfClauses() as $clause) {
            if ($clause instanceof Stmt\IfNode) {
                $out .= "\n{$pad}elseif (" . $this->expr($clause->condition()) . ') ' . rtrim($this->body($clause->thenBranch()));
            }
        }

        if ($n->elseBranch() !== null) {
            $out .= "\n{$pad}else " . rtrim($this->body($n->elseBranch()));
        }

        return $out . "\n";
    }

    private function printSwitch(Stmt\SwitchNode $n): string
    {
        $out = 'switch (' . $this->expr($n->discriminant()) . ") {\n";
        ++$this->depth;

        foreach ($n->cases() as $case) {
            $test = $case->test();
            $out .= str_repeat(self::INDENT, $this->depth) . $this->comments($case) . ($test === null ? 'default' : 'case ' . $this->expr($test)) . ":\n";
            ++$this->depth;
            $out .= $this->statements($case->body());
            --$this->depth;
        }

        --$this->depth;

        return $out . str_repeat(self::INDENT, $this->depth) . "}\n";
    }

    private function printTry(Stmt\TryCatchNode $n): string
    {
        $pad = str_repeat(self::INDENT, $this->depth);
        $out = 'try ' . rtrim($this->body($n->tryBlock()));

        foreach ($n->catchClauses() as $catch) {
            if ($catch instanceof Stmt\CatchNode) {
                $types = implode(' | ', array_map($this->expr(...), $catch->types()));
                $var   = $catch->variable() !== null ? ' ' . $catch->variable() : '';
                $out  .= "\n{$pad}catch ({$types}{$var}) " . rtrim($this->body($catch->body()));
            }
        }

        $finally = $n->finallyBlock();

        if ($finally !== null) {
            $out .= "\n{$pad}finally " . rtrim($this->body($finally instanceof Stmt\FinallyNode ? $finally->body() : $finally));
        }

        return $out . "\n";
    }

    private function printDeclare(Stmt\DeclareNode $n): string
    {
        $head = 'declare(' . $this->assignments($n->directives()) . ')';

        return $n->hasBody() ? "{$head} " . $this->block($n->statements()) . "\n" : "{$head};\n";
    }

    private function printNamespace(Decl\NamespaceNode $n): string
    {
        $name = $n->name() ?? '';

        if ($n->statements() === [] && $n->attribute('bracedNamespace') !== true) {
            return "namespace {$name};\n";
        }

        return 'namespace ' . ($name !== '' ? "{$name} " : '') . $this->block($n->statements()) . "\n";
    }

    /**
     * `use A\{function b, const C}` may type each item; a plain list,
     * `use function a, b;`, types the statement once (its items share it).
     */
    private function printUseGroup(Stmt\UseGroupNode $n): string
    {
        $grouped = $n->prefix() !== '';
        $items   = array_map(
            fn(Decl\UseNode $u): string => implode('', [
                ($grouped ? self::useKind($u->type()) : ''),
                ($grouped ? substr($u->name(), \strlen($n->prefix())) : $u->name()),
                ($u->alias() !== null ? " as {$u->alias()}" : ''),
            ]),
            $n->uses(),
        );

        return $grouped
            ? 'use ' . $n->prefix() . '{' . implode(', ', $items) . "};\n"
            : 'use ' . self::useKind(($n->uses()[0] ?? null)?->type() ?? 'class') . implode(', ', $items) . ";\n";
    }

    private function printClass(Decl\ClassNode $n): string
    {
        return implode('', [
            $this->attrs($n->attributeGroups()),
            ($n->isAbstract() ? 'abstract ' : ''),
            ($n->isFinal() ? 'final ' : ''),
            ($n->isReadonly() ? 'readonly ' : ''),
            "class {$n->name()}",
            $this->classTail($n),
        ]);
    }

    private function classTail(Decl\ClassNode $n): string
    {
        return implode('', [
            ($n->extends_() !== null ? ' extends ' . $this->expr($n->extends_()) : ''),
            ($n->implements_() !== [] ? ' implements ' . $this->list($n->implements_()) : ''),
            "\n",
            $this->members($n->members()),
        ]);
    }

    /** @param list<Node> $members */
    private function members(array $members): string
    {
        return str_repeat(self::INDENT, $this->depth) . $this->block($members) . "\n";
    }

    private function printTraitAlias(Decl\TraitAliasNode $n): string
    {
        $modifier = match (true) {
            $n->visibility() !== null => ' ' . strtolower($n->visibility()->name),
            $n->isFinal()             => ' final',
            $n->modifier() !== null   => ' ' . $n->modifier(),
            default                   => '',
        };

        return ($n->trait() !== null ? $this->expr($n->trait()) . '::' : '') . $n->method() . ' as' . $modifier . ($n->alias() !== null ? " {$n->alias()}" : '') . ";\n";
    }

    private function printMethod(Decl\MethodNode $n): string
    {
        return implode('', [
            $this->attrs($n->attributeGroups()),
            ($n->isFinal() ? 'final ' : ''),
            ($n->isAbstract() ? 'abstract ' : ''),
            $this->visibilityOf($n, $n->visibility()),
            ($n->isStatic() ? 'static ' : ''),
            'function ',
            ($n->returnsRef() ? '&' : ''),
            $n->name(),
            $this->signature($n->params(), $n->returnType()),
            ($n->body() !== null ? ' ' : ''),
            $this->bodyOf($n->body()),
        ]);
    }

    private function printProperty(Decl\PropertyNode $n): string
    {
        $head = implode('', [
            $this->attrs($n->attributeGroups()),
            ($n->isFinal() ? 'final ' : ''),
            ($n->isAbstract() ? 'abstract ' : ''),
            $this->visibilityOf(n: $n, v: $n->visibility(), bareNeedsVar: !$n->isStatic() && !$n->isReadonly() && !$n->isAbstract() && !$n->isFinal() && $n->writeVisibility() === null),
            ($n->writeVisibility() !== null ? self::visibility($n->writeVisibility()) . '(set) ' : ''),
            ($n->isStatic() ? 'static ' : ''),
            ($n->isReadonly() ? 'readonly ' : ''),
            ($n->type() !== null ? $this->expr($n->type()) . ' ' : ''),
            '$',
            $n->name(),
            ($n->default_() !== null ? ' = ' . $this->expr($n->default_()) : ''),
        ]);

        return self::isHooked($n) ? $head . ' ' . $this->hooks($n->hooks()) . "\n" : "{$head};\n";
    }

    /** Whether $n has a hook list, which an empty one (`{}`, an error) counts as. */
    private static function isHooked(Decl\PropertyNode|Decl\ParamNode $n): bool
    {
        return $n->hooks() !== [] || $n->attribute('emptyHookList') === true;
    }

    /** @param list<Decl\PropertyHookNode> $hooks */
    private function hooks(array $hooks): string
    {
        if ($hooks === []) {
            return '{}';
        }

        $out = "{\n";
        ++$this->depth;

        foreach ($hooks as $hook) {
            $pad   = str_repeat(self::INDENT, $this->depth);
            $body  = $hook->body();
            $tail  = match (true) {
                $body === null     => ';',
                $hook->isShort()   => ' => ' . $this->expr($body) . ';',
                default            => ' ' . rtrim($this->body($body)),
            };
            $out .= $pad . $this->comments($hook) . $this->attrs($hook->syntaxAttributeGroups(), inline: true) . ($hook->isFinal() ? 'final ' : '') . $this->hookHead($hook) . $tail . "\n";
        }

        --$this->depth;

        return $out . str_repeat(self::INDENT, $this->depth) . '}';
    }

    /**
     * A hook's name and parameter list as the source wrote them: a name
     * other than get and set, or an empty list, is an error the tree keeps
     * (PropertyDeclarationRules).
     */
    private function hookHead(Decl\PropertyHookNode $hook): string
    {
        /** @var ?string $written the name as written, when not exactly get or set (PhpParser); Node's attribute bag holds mixed (E-077). */
        $written = $hook->attribute('name');
        $name    = match ($hook->hookKind()) {
            PropertyHookKind::Get      => $written ?? 'get',
            PropertyHookKind::GetByRef => '&' . ($written ?? 'get'),
            PropertyHookKind::Set      => $written ?? 'set',
        };
        $param = $hook->param();

        return $name . match (true) {
            $param !== null                            => '(' . $this->param($param) . ')',
            $hook->attribute('parameterCount') === 0   => '()',
            default                                    => '',
        };
    }

    // ── Expressions ──────────────────────────────────────────────────────

    private function expr(Node $n): string
    {
        $text = $this->attrs($n->syntaxAttributeGroups(), inline: true) . $this->exprRaw($n);

        // Source parentheses are semantic (`($a = f()) !== null`,
        // `($this->cb)()`); nodes that already self-wrap are skipped.
        $selfWrapped = $n instanceof Expr\BinaryNode || $n instanceof Expr\CoalesceNode || $n instanceof Expr\TernaryNode || $n instanceof Expr\YieldNode;

        return $n->attribute('parenthesized') === true && !$selfWrapped ? "({$text})" : $text;
    }

    private function exprRaw(Node $n): string
    {
        return match (true) {
            $n instanceof Expr\LiteralNode          => $n->value(),
            $n instanceof Expr\InterpolatedStringNode => $this->interpolation($n),
            $n instanceof Stmt\StaticVariableNode  => $n->variable()->name() . ($n->default_() !== null ? ' = ' . $this->expr($n->default_()) : ''),
            $n instanceof Expr\VariableNode         => $n->nameExpression() === null ? $n->name() : '${' . $this->expr($n->nameExpression()) . '}',
            $n instanceof Expr\NameNode             => $n->name(),
            $n instanceof Expr\BinaryNode           => '(' . $this->expr($n->left()) . ' ' . $this->operator($n) . ' ' . $this->expr($n->right()) . ')',
            $n instanceof Expr\CoalesceNode         => '(' . $this->expr($n->left()) . ' ?? ' . $this->expr($n->right()) . ')',
            $n instanceof Expr\AssignNode           => $this->expr($n->target()) . ' ' . $this->operator($n) . ' ' . $this->expr($n->value()),
            $n instanceof Expr\UnaryNode            => $this->unary($n),
            $n instanceof Expr\CastNode             => '(' . self::castName($n->castKind()) . ')' . $this->operand($n->operand()),
            $n instanceof Expr\TernaryNode          => '(' . $this->expr($n->condition()) . ($n->thenBranch() !== null ? ' ? ' . $this->expr($n->thenBranch()) . ' : ' : ' ?: ') . $this->expr($n->elseBranch()) . ')',
            $n instanceof Expr\FunctionCallNode     => $this->printFunctionCall($n),
            default => $this->accessExpression($n),
        };
    }

    private function accessExpression(Node $n): string
    {
        return match (true) {
            $n instanceof Expr\MethodCallNode       => $this->callee($n->object()) . ($n->isNullSafe() ? '?->' : '->') . $this->memberName($n->method(), $n->nameExpression()) . '(' . $this->list($n->arguments()) . ')',
            $n instanceof Expr\StaticCallNode       => $this->callee($n->class_()) . '::' . $this->memberName($n->method(), $n->nameExpression()) . '(' . $this->list($n->arguments()) . ')',
            $n instanceof Expr\PropertyAccessNode   => $this->callee($n->object()) . ($n->isNullSafe() ? '?->' : '->') . $this->memberName($n->property(), $n->nameExpression()),
            $n instanceof Expr\ClassConstAccessNode => $this->callee($n->class_()) . '::' . $this->memberName($n->member(), $n->nameExpression()),
            $n instanceof Expr\ArrayAccessNode      => $this->callee($n->array()) . '[' . ($n->index() !== null ? $this->expr($n->index()) : '') . ']',
            $n instanceof Expr\ArrayLiteralNode     => implode('', [
                ($n->isLongSyntax() ? 'array(' : '['),
                $this->items($n->items()),
                ($n->isLongSyntax() ? ')' : ']'),
            ]),
            $n instanceof Expr\ListNode             => 'list(' . $this->items($n->variables()) . ')',
            $n instanceof Expr\ArrayItemNode        => implode('', [
                ($n->isUnpack() ? '...' : ''),
                ($n->key() !== null ? $this->expr($n->key()) . ' => ' : ''),
                $this->expr($n->value()),
            ]),
            default => $this->remainingExpression($n),
        };
    }

    private function remainingExpression(Node $n): string
    {
        return match (true) {
            $n instanceof Expr\IssetNode            => 'isset(' . $this->list($n->variables()) . ')',
            $n instanceof Expr\EmptyNode            => 'empty(' . $this->expr($n->expression()) . ')',
            $n instanceof Expr\EvalNode             => 'eval(' . $this->expr($n->operand()) . ')',
            $n instanceof Expr\ExitNode             => 'exit(' . $this->optional($n->operand()) . ')',
            $n instanceof Expr\PrintNode            => 'print ' . $this->expr($n->operand()),
            $n instanceof Expr\IncludeNode          => self::includeKeyword($n->includeKind()) . ' ' . $this->expr($n->expression()),
            $n instanceof Expr\NewNode              => $this->printNew($n),
            $n instanceof Expr\ClosureNode          => $this->printClosure($n),
            $n instanceof Expr\ArrowFunctionNode    => implode('', [
                ($n->isStatic() ? 'static ' : ''),
                'fn',
                ($n->returnsRef() ? '&' : ''),
                $this->signature($n->params(), $n->returnType()),
                ' => ',
                $this->expr($n->body()),
            ]),
            $n instanceof Expr\MatchNode            => $this->printMatch($n),
            $n instanceof Expr\YieldNode            => implode('', [
                '(',
                self::yieldKeyword($n),
                ($n->key() !== null ? $this->expr($n->key()) . ' => ' : ''),
                $this->optional($n->value()),
                ')',
            ]),
            $n instanceof Expr\SpreadNode           => '...' . $this->expr($n->operand()),
            $n instanceof Expr\NamedArgumentNode    => $n->name() . ': ' . $this->expr($n->value()),
            $n instanceof Expr\VariadicPlaceholderNode => '...',
            $n instanceof Expr\ArgumentPlaceholderNode => '?',
            $n instanceof Expr\PartialApplicationNode => $this->printPartialApplication($n),
            $n instanceof Decl\TypeNode             => $this->type($n),
            $n instanceof Decl\ParamNode            => $this->param($n),
            $n instanceof ErrorNode                 => $this->unprintable($n, '/* error */'),
            default                                 => $this->unprintable($n, "/* unprintable {$n->kind()->name} */"),
        };
    }

    private function unprintable(Node $node, string $fallback): string
    {
        if ($this->strict) {
            throw UnprintableNodeException::ofKind($node->kind()->name);
        }

        return $fallback;
    }

    private function interpolation(Expr\InterpolatedStringNode $node): string
    {
        if ($node->attribute('interpolationModified') !== true) {
            return $node->raw();
        }

        $quote = $node->interpolationKind() === InterpolationKind::ShellExec ? '`' : '"';
        $body  = '';

        foreach ($node->parts() as $part) {
            $body .= $this->interpolationPart($part, $quote);
        }

        return $quote . $body . $quote;
    }

    private function interpolationPart(Node $part, string $quote): string
    {
        if ($part instanceof Expr\LiteralNode && $part->literalKind() === TokenKind::EncapsedStringPart) {
            return strtr($part->value(), ['\\' => '\\\\', '$' => '\\$', $quote => '\\' . $quote]);
        }

        $expression = $this->expr($part);

        // PHP's complex interpolation requires a variable-led expression.
        // Refuse unsupported rewrites rather than emit stale or invalid PHP.
        if (!str_starts_with($expression, '$') || $part instanceof ErrorNode) {
            throw UnprintableNodeException::ofKind($part->kind()->name);
        }

        return '{' . $expression . '}';
    }

    private function unary(Expr\UnaryNode $n): string
    {
        $op = $this->operator($n);

        if (!$n->isPrefix()) {
            return $this->expr($n->operand()) . $op;
        }

        return match ($n->operator()) {
            TokenKind::KwClone, TokenKind::KwThrow => $op . ' ' . $this->expr($n->operand()),
            TokenKind::Ampersand, TokenKind::Increment, TokenKind::Decrement => $op . $this->expr($n->operand()),
            default => $op . $this->operand($n->operand()),
        };
    }

    /** Wraps compound operands so prefix operators keep their meaning. */
    private function operand(Node $n): string
    {
        $compound = $n instanceof Expr\BinaryNode || $n instanceof Expr\AssignNode || $n instanceof Expr\TernaryNode
            || $n instanceof Expr\CoalesceNode || $n instanceof Expr\UnaryNode || $n instanceof Expr\CastNode;

        return $compound ? '(' . $this->expr($n) . ')' : $this->expr($n);
    }

    /** Dereferenced expressions (call, ->, ::, []) need parens unless atomic. */
    private function printFunctionCall(Expr\FunctionCallNode $n): string
    {
        $comma = $n->attribute('trailingComma') === true ? ',' : '';

        return $this->functionCallee($n->callee()) . '(' . $this->list($n->arguments()) . $comma . ')';
    }

    private function printPartialApplication(Expr\PartialApplicationNode $n): string
    {
        $target = $n->member() === null
            ? $this->functionCallee($n->target())
            : $this->callee($n->target()) . ($n->isStatic() ? '::' : '->') . $this->memberName($n->member(), $n->nameExpression());

        return $target . '(' . $this->list($n->arguments()) . ')';
    }

    private function functionCallee(Node $n): string
    {
        $isMember = $n instanceof Expr\PropertyAccessNode
            || ($n instanceof Expr\ClassConstAccessNode && str_starts_with($n->member(), '$'));

        return $isMember && $n->attribute('parenthesized') !== true ? '(' . $this->expr($n) . ')' : $this->callee($n);
    }

    /** `yield from `, `yield ` before a value, or a bare `yield`. */
    private static function yieldKeyword(Expr\YieldNode $n): string
    {
        return match (true) {
            $n->isFrom()            => 'yield from ',
            $n->value() === null    => 'yield',
            default                 => 'yield ',
        };
    }

    private function memberName(string $name, ?Node $expression): string
    {
        if ($expression === null) {
            return $name;
        }

        return $expression instanceof Expr\VariableNode && $expression->name() === $name
            ? $this->expr($expression)
            : '{' . $this->expr($expression) . '}';
    }

    private function callee(Node $n): string
    {
        $atomic = $n instanceof Expr\VariableNode || $n instanceof Expr\NameNode || $n instanceof Expr\FunctionCallNode
            || $n instanceof Expr\MethodCallNode || $n instanceof Expr\StaticCallNode || $n instanceof Expr\PropertyAccessNode
            || $n instanceof Expr\ClassConstAccessNode || $n instanceof Expr\ArrayAccessNode || $n instanceof Expr\ArrayLiteralNode
            || ($n instanceof Expr\LiteralNode && !\in_array(needle: $n->literalKind(), haystack: [TokenKind::LiteralInteger, TokenKind::LiteralFloat], strict: true));

        return $atomic ? $this->expr($n) : '(' . $this->expr($n) . ')';
    }

    private function printNew(Expr\NewNode $n): string
    {
        $class = $n->class_();

        if ($class instanceof Decl\ClassNode) {
            return 'new ' . $this->attrs($class->attributeGroups(), inline: true) . ($class->isReadonly() ? 'readonly ' : '')
                . 'class(' . $this->list($n->arguments()) . ')' . rtrim($this->classTail($class));
        }

        return 'new ' . $this->newClass($class) . '(' . $this->list($n->arguments()) . ')';
    }

    /**
     * The class of a `new`: a name or a variable with fetches as written
     * (Zend: class_name_reference), any other expression in parentheses.
     * `new (f())` is not `new f()()`, and `new (FOO)` is not `new FOO`.
     */
    private function newClass(Node $class): string
    {
        $text    = $this->expr($class);
        $wrapped = $class->attribute('parenthesized') === true || $class instanceof Expr\BinaryNode
            || $class instanceof Expr\CoalesceNode || $class instanceof Expr\TernaryNode || $class instanceof Expr\YieldNode;

        return $wrapped || $class instanceof Expr\NameNode || self::isNewVariable($class) ? $text : "({$text})";
    }

    /** A variable and the property, dimension and static property fetches on it (Zend: new_variable). */
    private static function isNewVariable(Node $node): bool
    {
        return match (true) {
            $node instanceof Expr\VariableNode         => true,
            $node instanceof Expr\PropertyAccessNode   => self::isNewVariable($node->object()),
            $node instanceof Expr\ArrayAccessNode      => self::isNewVariable($node->array()),
            $node instanceof Expr\ClassConstAccessNode => \str_starts_with($node->member(), '$')
                && ($node->class_() instanceof Expr\NameNode || self::isNewVariable($node->class_())),
            default                                    => false,
        };
    }

    private function printClosure(Expr\ClosureNode $n): string
    {
        $uses = $n->uses() !== [] ? ' use (' . $this->list($n->uses()) . ')' : '';
        $body = $n->body();

        return implode('', [
            ($n->isStatic() ? 'static ' : ''),
            'function ',
            ($n->returnsRef() ? '&' : ''),
            '(',
            $this->list($n->params()),
            ')',
            $uses,
            ($n->returnType() !== null ? ': ' . $this->expr($n->returnType()) : ''),
            ' ',
            ($body !== null ? rtrim($this->body($body)) : '{}'),
        ]);
    }

    private function printMatch(Expr\MatchNode $n): string
    {
        $out = 'match (' . $this->expr($n->subject()) . ") {\n";
        ++$this->depth;

        foreach ($n->arms() as $arm) {
            $conditions = $arm->isDefault() ? 'default' : $this->list($arm->conditions());
            $out .= str_repeat(self::INDENT, $this->depth) . $conditions . ' => ' . $this->expr($arm->body()) . ",\n";
        }

        --$this->depth;

        return $out . str_repeat(self::INDENT, $this->depth) . '}';
    }

    // ── Signatures, types, attributes ────────────────────────────────────

    /** @param list<Node> $params */
    private function signature(array $params, ?Node $returnType): string
    {
        return '(' . $this->list($params) . ')' . ($returnType !== null ? ': ' . $this->expr($returnType) : '');
    }

    private function param(Decl\ParamNode $p): string
    {
        [$leading, $trailing] = self::parameterComments($p);

        return implode('', [
            $this->inlineComments($leading),
            $this->attrs($p->attributeGroups(), inline: true),
            ($p->isFinal() ? 'final ' : ''),
            ($p->visibility() !== null ? self::visibility($p->visibility()) . ' ' : ''),
            ($p->writeVisibility() !== null ? self::visibility($p->writeVisibility()) . '(set) ' : ''),
            ($p->isReadonly() ? 'readonly ' : ''),
            ($p->type() !== null ? $this->expr($p->type()) . ' ' : ''),
            ($p->isByRef() ? '&' : ''),
            ($p->isVariadic() ? '...' : ''),
            '$',
            $p->name(),
            ($p->default_() !== null ? ' = ' . $this->expr($p->default_()) : ''),
            $this->trailingComments($trailing),
            (self::isHooked($p) ? ' ' . $this->hooks($p->hooks()) : ''),
        ]);
    }

    /**
     * The comments of a parameter before its first part past the attribute
     * groups, written before it, then the rest, between its parts or after
     * it, written past its default value.
     *
     * @return array{list<Comment>, list<Comment>}
     */
    private static function parameterComments(Decl\ParamNode $p): array
    {
        $leading  = [];
        $trailing = [];

        foreach ($p->comments() as $comment) {
            if ($comment->offset + \strlen($comment->text) <= $p->span()->startOffset) {
                $leading[] = $comment;
            } else {
                $trailing[] = $comment;
            }
        }

        return [$leading, $trailing];
    }

    /**
     * Comments before a parameter, inside its signature: a block comment and
     * a space, a line comment and a line break, which ends it.
     *
     * @param list<Comment> $comments
     */
    private function inlineComments(array $comments): string
    {
        $out = '';

        foreach ($comments as $comment) {
            $out .= $comment->text . (str_starts_with($comment->text, '/*') ? ' ' : "\n" . str_repeat(self::INDENT, $this->depth + 1));
        }

        return $out;
    }

    /**
     * Comments after a parameter, before its separator: a space and a block
     * comment, a space, a line comment and the line break that ends it.
     *
     * @param list<Comment> $comments
     */
    private function trailingComments(array $comments): string
    {
        $out = '';

        foreach ($comments as $comment) {
            $out .= ' ' . $comment->text . (str_starts_with($comment->text, '/*') ? '' : "\n" . str_repeat(self::INDENT, $this->depth + 1));
        }

        return $out;
    }

    private function type(Decl\TypeNode $t): string
    {
        $text = match (true) {
            $t->isUnion()        => implode('|', array_map($this->expr(...), $t->parts())),
            $t->isIntersection() => implode('&', array_map($this->expr(...), $t->parts())),
            default              => $t->name(),
        };

        // expr() owns source parentheses for all type nodes as well.
        return ($t->isNullable() ? '?' : '') . $text;
    }

    /** @param list<Decl\AttributeGroupNode> $groups */
    private function attrs(array $groups, bool $inline = false): string
    {
        $out = '';

        foreach ($groups as $group) {
            $attrs = array_map(
                fn(Decl\AttributeNode $a): string => $a->name() . ($a->arguments() !== [] ? '(' . $this->list($a->arguments()) . ')' : ''),
                $group->attributes(),
            );
            $out .= '#[' . implode(', ', $attrs) . ']' . ($inline ? ' ' : "\n" . str_repeat(self::INDENT, $this->depth));
        }

        return $out;
    }

    // ── Small helpers ────────────────────────────────────────────────────

    /** @param array<Node> $nodes */
    private function list(array $nodes): string
    {
        return implode(', ', array_map($this->expr(...), $nodes));
    }

    /** @param list<Node|null> $items */
    private function items(array $items): string
    {
        return implode(', ', array_map(fn(?Node $i): string => $i === null ? '' : $this->expr($i), $items));
    }

    /** @param array<string, Node> $pairs */
    private function assignments(array $pairs): string
    {
        $out = [];

        foreach ($pairs as $name => $value) {
            $out[] = "{$name} = " . $this->expr($value);
        }

        return implode(', ', $out);
    }

    private function optional(?Node $n): string
    {
        return $n !== null ? $this->expr($n) : '';
    }

    private static function isStatement(Node $n): bool
    {
        return str_starts_with($n::class, 'KaririCode\\Parser\\Core\\AST\\Stmt\\')
            || ($n instanceof Decl\ParamNode === false && $n instanceof Decl\TypeNode === false && str_starts_with($n::class, 'KaririCode\\Parser\\Core\\AST\\Decl\\'));
    }

    private function visibilityOf(Node $n, Visibility $v, bool $bareNeedsVar = false): string
    {
        if ($n->attribute('implicitVisibility') !== true) {
            return self::visibility($v) . ' ';
        }

        // A property needs at least one modifier; `var` is the implicit form.
        return $bareNeedsVar ? 'var ' : '';
    }

    private static function visibility(Visibility $v): string
    {
        return match ($v) {
            Visibility::Public    => 'public',
            Visibility::Protected => 'protected',
            Visibility::Private   => 'private',
        };
    }

    private static function useKind(string $type): string
    {
        return $type === 'class' ? '' : "{$type} ";
    }

    private static function includeKeyword(TokenKind $kind): string
    {
        return match ($kind) {
            TokenKind::KwIncludeOnce => 'include_once',
            TokenKind::KwRequire     => 'require',
            TokenKind::KwRequireOnce => 'require_once',
            default                  => 'include',
        };
    }

    /** The operator's symbol; one the printer does not know is unprintable. */
    private function operator(Expr\AssignNode|Expr\BinaryNode|Expr\UnaryNode $n): string
    {
        return match ($n->operator()) {
            TokenKind::Plus => '+', TokenKind::Minus => '-', TokenKind::Asterisk => '*', TokenKind::Slash => '/',
            TokenKind::Percent => '%', TokenKind::Power => '**', TokenKind::Concat => '.', TokenKind::Ampersand => '&',
            TokenKind::Pipe => '|', TokenKind::PipeForward => '|>', TokenKind::Caret => '^', TokenKind::ShiftLeft => '<<', TokenKind::ShiftRight => '>>',
            TokenKind::BoolAnd => '&&', TokenKind::BoolOr => '||', TokenKind::BoolNot => '!', TokenKind::Tilde => '~',
            TokenKind::At => '@', TokenKind::Equal => '==', TokenKind::Identical => '===', TokenKind::NotEqual => '!=',
            TokenKind::NotIdentical => '!==', TokenKind::Less => '<', TokenKind::LessEqual => '<=', TokenKind::Greater => '>',
            TokenKind::GreaterEqual => '>=', TokenKind::Spaceship => '<=>', TokenKind::Coalesce => '??',
            TokenKind::Assign => '=', TokenKind::PlusAssign => '+=', TokenKind::MinusAssign => '-=',
            TokenKind::MulAssign => '*=', TokenKind::DivAssign => '/=', TokenKind::ModAssign => '%=',
            TokenKind::PowAssign => '**=', TokenKind::ConcatAssign => '.=', TokenKind::AndAssign => '&=',
            TokenKind::OrAssign => '|=', TokenKind::XorAssign => '^=', TokenKind::ShiftLeftAssign => '<<=',
            TokenKind::ShiftRightAssign => '>>=', TokenKind::CoalesceAssign => '??=', TokenKind::Increment => '++',
            TokenKind::Decrement => '--', TokenKind::KwInstanceof => 'instanceof', TokenKind::KwAnd => 'and',
            TokenKind::KwOr => 'or', TokenKind::KwXor => 'xor', TokenKind::KwClone => 'clone', TokenKind::KwThrow => 'throw',
            default => $this->unprintable($n, '/* ? */'),
        };
    }

    private static function castName(TokenKind $kind): string
    {
        return match ($kind) {
            TokenKind::CastInt => 'int', TokenKind::CastFloat => 'float', TokenKind::CastString => 'string',
            TokenKind::CastBool => 'bool', TokenKind::CastArray => 'array', TokenKind::CastObject => 'object',
            TokenKind::CastVoid => 'void',
            default => 'unset',
        };
    }
}
