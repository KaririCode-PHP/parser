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
 * The text goes to one buffer, from left to right, so a print costs its
 * length, however deep the tree is.
 *
 * Preconditions: the tree comes from PhpParser; ErrorNodes print as
 * comments.
 *
 * Thread-safety: one print at a time; nothing is kept between two.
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

    private string $out = '';

    public function __construct(private readonly bool $strict = false) {}

    /**
     * Prints a whole file: `<?php` followed by the program statements. Text
     * before the first opening tag, such as a shebang line, comes first, as
     * PHP needs it there: the CLI skips a shebang only on the first line, and
     * `declare(strict_types=1)` must be the first statement.
     */
    public function printFile(Node $program): string
    {
        $statements = $program instanceof Stmt\BlockNode ? $program->statements() : [$program];
        $first      = $statements[0] ?? null;

        if ($first instanceof Stmt\InlineHtmlNode) {
            $this->start($first->content() . "<?php\n");
            $this->statements(\array_slice($statements, 1));
        } else {
            $this->start("<?php\n\n");
            $this->statements($statements);
        }

        return $this->finish();
    }

    public function print(Node $node): string
    {
        $this->start('');

        if (self::isStatement($node)) {
            $this->statement($node);
        } else {
            $this->expr($node);
        }

        return $this->finish();
    }

    // ── The buffer ───────────────────────────────────────────────────────

    /** Each print starts at depth zero without a text, so a strict failure leaves nothing behind. */
    private function start(string $text): void
    {
        $this->depth = 0;
        $this->out   = $text;
    }

    private function finish(): string
    {
        $text      = $this->out;
        $this->out = '';

        return $text;
    }

    /**
     * Writes $parts in order: text as it is, a node printed, a list of nodes
     * with commas between them, null as nothing.
     *
     * @param list<string|Node|array<Node|null>|null> $parts
     */
    private function put(array $parts): void
    {
        foreach ($parts as $part) {
            if (\is_string($part)) {
                $this->out .= $part;
            } elseif ($part instanceof Node) {
                $this->expr($part);
            } elseif ($part !== null) {
                $this->list($part);
            }
        }
    }

    /** @param array<Node|null> $nodes a null is an item left out, as in `[, $b]` */
    private function list(array $nodes, string $separator = ', '): void
    {
        $between = '';

        foreach ($nodes as $node) {
            $this->out .= $between;
            $between    = $separator;

            if ($node !== null) {
                $this->expr($node);
            }
        }
    }

    private function pad(): string
    {
        return str_repeat(self::INDENT, $this->depth);
    }

    // ── Statements ───────────────────────────────────────────────────────

    /** @param list<Node> $statements */
    private function statements(array $statements): void
    {
        $pad = $this->pad();

        foreach ($statements as $statement) {
            $this->out .= $pad;
            $this->statement($statement);
        }
    }

    /**
     * The node's comments, each on a line of its own: written where the
     * node's first line starts, each followed by a line break and the
     * indentation that line starts with again.
     */
    private function comments(Node $node): void
    {
        $pad = $this->pad();

        foreach ($node->comments() as $comment) {
            $this->out .= self::aligned(text: $comment->text, pad: $pad) . "\n" . $pad;
        }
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

    private function statement(Node $n): void
    {
        $this->comments($n);

        match (true) {
            $n instanceof Stmt\BlockNode          => $this->block($n->statements(), "\n"),
            $n instanceof Stmt\ExpressionStmtNode => $this->put([$n->expression(), ";\n"]),
            $n instanceof Stmt\EchoNode           => $this->put(['echo ', $n->expressions(), ";\n"]),
            $n instanceof Stmt\ReturnNode         => $this->keyword('return', $n->value()),
            $n instanceof Stmt\BreakNode          => $this->keyword('break', $n->expression()),
            $n instanceof Stmt\ContinueNode       => $this->keyword('continue', $n->expression()),
            $n instanceof Stmt\ThrowNode          => $this->put(['throw ', $n->expression(), ";\n"]),
            $n instanceof Stmt\GotoNode           => $this->put(['goto ', $n->expression(), ";\n"]),
            $n instanceof Stmt\LabelNode          => $this->put([$n->name(), ":\n"]),
            $n instanceof Stmt\GlobalNode         => $this->put(['global ', $n->variables(), ";\n"]),
            $n instanceof Stmt\StaticVarNode      => $this->put(['static ', $n->children(), ";\n"]),
            $n instanceof Stmt\UnsetNode          => $this->put(['unset(', $n->variables(), ");\n"]),
            // PHP drops the newline right after a close tag: print one, keep the content
            $n instanceof Stmt\InlineHtmlNode     => $this->put(["?>\n{$n->content()}<?php\n"]),
            // The data after it is not PHP: write it back byte for byte.
            $n instanceof Stmt\HaltCompilerNode   => $this->put(['__halt_compiler();' . $n->remaining()]),
            $n instanceof Stmt\NopNode            => $this->put([";\n"]),
            $n instanceof Stmt\IfNode             => $this->printIf($n),
            $n instanceof Stmt\SwitchNode         => $this->printSwitch($n),
            $n instanceof Stmt\TryCatchNode       => $this->printTry($n),
            $n instanceof Stmt\DeclareNode        => $this->printDeclare($n),
            $n instanceof Stmt\UseGroupNode       => $this->printUseGroup($n),
            $n instanceof Stmt\ConstNode          => $this->printConst($n),
            default => $this->loop($n),
        };
    }

    private function loop(Node $n): void
    {
        match (true) {
            $n instanceof Stmt\WhileNode   => $this->printWhile($n),
            $n instanceof Stmt\DoWhileNode => $this->printDoWhile($n),
            $n instanceof Stmt\ForStmtNode => $this->printFor($n),
            $n instanceof Stmt\ForEachNode => $this->printForEach($n),
            default => $this->declaration($n),
        };
    }

    private function declaration(Node $n): void
    {
        match (true) {
            $n instanceof Decl\UseNode            => $this->put(['use ' . self::useKind($n->type()) . $n->name() . ($n->alias() !== null ? " as {$n->alias()}" : '') . ";\n"]),
            $n instanceof Decl\NamespaceNode      => $this->printNamespace($n),
            $n instanceof Decl\FunctionNode       => $this->printFunction($n),
            $n instanceof Decl\ClassNode          => $this->printClass($n),
            $n instanceof Decl\InterfaceNode      => $this->printInterface($n),
            $n instanceof Decl\TraitNode          => $this->printTrait($n),
            $n instanceof Decl\EnumNode           => $this->printEnum($n),
            default => $this->memberDeclaration($n),
        };
    }

    private function memberDeclaration(Node $n): void
    {
        match (true) {
            $n instanceof Decl\EnumCaseNode        => $this->printEnumCase($n),
            $n instanceof Decl\MethodNode          => $this->printMethod($n),
            $n instanceof Decl\PropertyNode        => $this->printProperty($n),
            $n instanceof Decl\ClassConstantNode   => $this->printClassConstant($n),
            $n instanceof Decl\TraitUseNode        => $this->printTraitUse($n),
            $n instanceof Decl\TraitPrecedenceNode => $this->put([$n->trait(), "::{$n->method()} insteadof ", $n->insteadof(), ";\n"]),
            $n instanceof Decl\TraitAliasNode      => $this->printTraitAlias($n),
            default                                => $this->put([$n, ";\n"]),
        };
    }

    /** @param list<Node> $statements */
    private function block(array $statements, string $after = ''): void
    {
        $this->out .= "{\n";
        ++$this->depth;
        $this->statements($statements);
        --$this->depth;
        $this->out .= $this->pad() . '}' . $after;
    }

    /** Control-structure body, always braced (alternative syntax is normalised). */
    private function body(Node $body, string $after = ''): void
    {
        $this->block($body instanceof Stmt\BlockNode ? $body->statements() : [$body], $after);
    }

    private function bodyOf(?Node $body): void
    {
        if ($body === null) {
            $this->out .= ";\n";
        } else {
            $this->body($body, "\n");
        }
    }

    private function keyword(string $word, ?Node $value): void
    {
        $this->put([$value === null ? $word : $word . ' ', $value, ";\n"]);
    }

    private function printIf(Stmt\IfNode $n): void
    {
        $pad = "\n" . $this->pad();
        $this->put(['if (', $n->condition(), ') ']);
        $this->body($n->thenBranch());

        foreach ($n->elseIfClauses() as $clause) {
            if ($clause instanceof Stmt\IfNode) {
                $this->put(["{$pad}elseif (", $clause->condition(), ') ']);
                $this->body($clause->thenBranch());
            }
        }

        if ($n->elseBranch() !== null) {
            $this->out .= "{$pad}else ";
            $this->body($n->elseBranch());
        }

        $this->out .= "\n";
    }

    private function printWhile(Stmt\WhileNode $n): void
    {
        $this->put(['while (', $n->condition(), ') ']);
        $this->body($n->body(), "\n");
    }

    private function printDoWhile(Stmt\DoWhileNode $n): void
    {
        $this->out .= 'do ';
        $this->body($n->body());
        $this->put([' while (', $n->condition(), ");\n"]);
    }

    private function printFor(Stmt\ForStmtNode $n): void
    {
        $this->put(['for (', $n->init(), '; ', $n->condition(), '; ', $n->step(), ') ']);
        $this->body($n->body(), "\n");
    }

    private function printForEach(Stmt\ForEachNode $n): void
    {
        $this->put(['foreach (', $n->iterable(), ' as ', $n->keyVariable(), $n->keyVariable() !== null ? ' => ' : '', $n->valueVariable(), ') ']);
        $this->body($n->body(), "\n");
    }

    private function printSwitch(Stmt\SwitchNode $n): void
    {
        $this->put(['switch (', $n->discriminant(), ") {\n"]);
        ++$this->depth;

        foreach ($n->cases() as $case) {
            $test       = $case->test();
            $this->out .= $this->pad();
            $this->comments($case);
            $this->put([$test === null ? 'default' : 'case ', $test, ":\n"]);
            ++$this->depth;
            $this->statements($case->body());
            --$this->depth;
        }

        --$this->depth;
        $this->out .= $this->pad() . "}\n";
    }

    private function printTry(Stmt\TryCatchNode $n): void
    {
        $pad        = "\n" . $this->pad();
        $this->out .= 'try ';
        $this->body($n->tryBlock());

        foreach ($n->catchClauses() as $catch) {
            if ($catch instanceof Stmt\CatchNode) {
                $this->out .= "{$pad}catch (";
                $this->list($catch->types(), ' | ');
                $this->out .= ($catch->variable() !== null ? ' ' . $catch->variable() : '') . ') ';
                $this->body($catch->body());
            }
        }

        $finally = $n->finallyBlock();

        if ($finally !== null) {
            $this->out .= "{$pad}finally ";
            $this->body($finally instanceof Stmt\FinallyNode ? $finally->body() : $finally);
        }

        $this->out .= "\n";
    }

    private function printDeclare(Stmt\DeclareNode $n): void
    {
        $this->assignments('declare(', $n->directives());

        if ($n->hasBody()) {
            $this->out .= ') ';
            $this->block($n->statements(), "\n");
        } else {
            $this->out .= ");\n";
        }
    }

    private function printConst(Stmt\ConstNode $n): void
    {
        $this->attrs($n->attributeGroups());
        $this->assignments('const ', $n->constants());
        $this->out .= ";\n";
    }

    /** @param array<string, Node> $pairs */
    private function assignments(string $before, array $pairs): void
    {
        foreach ($pairs as $name => $value) {
            $this->put(["{$before}{$name} = ", $value]);
            $before = ', ';
        }

        if ($pairs === []) {
            $this->out .= $before;
        }
    }

    private function printNamespace(Decl\NamespaceNode $n): void
    {
        $name = $n->name() ?? '';

        if ($n->statements() === [] && $n->attribute('bracedNamespace') !== true) {
            $this->out .= "namespace {$name};\n";
        } else {
            $this->out .= 'namespace ' . ($name !== '' ? "{$name} " : '');
            $this->block($n->statements(), "\n");
        }
    }

    /**
     * `use A\{function b, const C}` may type each item; a plain list,
     * `use function a, b;`, types the statement once (its items share it).
     */
    private function printUseGroup(Stmt\UseGroupNode $n): void
    {
        $grouped = $n->prefix() !== '';
        $items   = implode(', ', array_map(
            static fn(Decl\UseNode $u): string => ($grouped ? self::useKind($u->type()) . substr($u->name(), \strlen($n->prefix())) : $u->name())
                . ($u->alias() !== null ? " as {$u->alias()}" : ''),
            $n->uses(),
        ));

        $this->out .= $grouped
            ? 'use ' . $n->prefix() . '{' . $items . "};\n"
            : 'use ' . self::useKind(($n->uses()[0] ?? null)?->type() ?? 'class') . $items . ";\n";
    }

    private function printFunction(Decl\FunctionNode $n): void
    {
        $this->attrs($n->attributeGroups());
        $this->out .= 'function ' . ($n->returnsRef() ? '&' : '') . $n->name();
        $this->signature($n->params(), $n->returnType());
        $this->out .= ' ';
        $this->bodyOf($n->body());
    }

    private function printClass(Decl\ClassNode $n): void
    {
        $this->attrs($n->attributeGroups());
        $this->out .= ($n->isAbstract() ? 'abstract ' : '') . ($n->isFinal() ? 'final ' : '') . ($n->isReadonly() ? 'readonly ' : '') . "class {$n->name()}";
        $this->classTail($n, "\n");
    }

    private function classTail(Decl\ClassNode $n, string $after = ''): void
    {
        $this->put([$n->extends_() !== null ? ' extends ' : '', $n->extends_()]);
        $this->interfaces(' implements ', $n->implements_());
        $this->members($n->members(), $after);
    }

    /** @param list<Node> $names */
    private function interfaces(string $keyword, array $names): void
    {
        if ($names !== []) {
            $this->put([$keyword, $names]);
        }
    }

    private function printInterface(Decl\InterfaceNode $n): void
    {
        $this->attrs($n->attributeGroups());
        $this->out .= "interface {$n->name()}";
        $this->interfaces(' extends ', $n->extends_());
        $this->members($n->members(), "\n");
    }

    private function printTrait(Decl\TraitNode $n): void
    {
        $this->attrs($n->attributeGroups());
        $this->out .= "trait {$n->name()}";
        $this->members($n->members(), "\n");
    }

    private function printEnum(Decl\EnumNode $n): void
    {
        $this->attrs($n->attributeGroups());
        $this->put(["enum {$n->name()}", $n->scalarType() !== null ? ': ' : '', $n->scalarType()]);
        $this->interfaces(' implements ', $n->implements_());
        $this->members($n->members(), "\n");
    }

    private function printEnumCase(Decl\EnumCaseNode $n): void
    {
        $this->attrs($n->attributeGroups());
        $this->put(["case {$n->name()}", $n->value() !== null ? ' = ' : '', $n->value(), ";\n"]);
    }

    /** @param list<Node> $members */
    private function members(array $members, string $after): void
    {
        $this->out .= "\n" . $this->pad();
        $this->block($members, $after);
    }

    private function printTraitUse(Decl\TraitUseNode $n): void
    {
        $this->put(['use ', $n->traits()]);

        if ($n->adaptations() === []) {
            $this->out .= ";\n";
        } else {
            $this->out .= ' ';
            $this->block($n->adaptations(), "\n");
        }
    }

    private function printTraitAlias(Decl\TraitAliasNode $n): void
    {
        $modifier = match (true) {
            $n->visibility() !== null => ' ' . strtolower($n->visibility()->name),
            $n->isFinal()             => ' final',
            $n->modifier() !== null   => ' ' . $n->modifier(),
            default                   => '',
        };

        $this->put([$n->trait(), ($n->trait() !== null ? '::' : '') . $n->method() . ' as' . $modifier . ($n->alias() !== null ? " {$n->alias()}" : '') . ";\n"]);
    }

    private function printClassConstant(Decl\ClassConstantNode $n): void
    {
        $this->attrs($n->attributeGroups());
        $this->put([($n->isFinal() ? 'final ' : '') . self::visibilityOf($n, $n->visibility()) . 'const ', $n->type(), $n->type() !== null ? ' ' : '', "{$n->name()} = ", $n->value(), ";\n"]);
    }

    private function printMethod(Decl\MethodNode $n): void
    {
        $this->attrs($n->attributeGroups());
        $this->out .= implode('', [
            ($n->isFinal() ? 'final ' : ''),
            ($n->isAbstract() ? 'abstract ' : ''),
            self::visibilityOf($n, $n->visibility()),
            ($n->isStatic() ? 'static ' : ''),
            'function ',
            ($n->returnsRef() ? '&' : ''),
            $n->name(),
        ]);
        $this->signature($n->params(), $n->returnType());
        $this->out .= $n->body() !== null ? ' ' : '';
        $this->bodyOf($n->body());
    }

    private function printProperty(Decl\PropertyNode $n): void
    {
        $this->attrs($n->attributeGroups());
        $this->out .= implode('', [
            ($n->isFinal() ? 'final ' : ''),
            ($n->isAbstract() ? 'abstract ' : ''),
            self::visibilityOf(n: $n, v: $n->visibility(), bareNeedsVar: !$n->isStatic() && !$n->isReadonly() && !$n->isAbstract() && !$n->isFinal() && $n->writeVisibility() === null),
            ($n->writeVisibility() !== null ? self::visibility($n->writeVisibility()) . '(set) ' : ''),
            ($n->isStatic() ? 'static ' : ''),
            ($n->isReadonly() ? 'readonly ' : ''),
        ]);
        $this->variable($n);

        if (self::isHooked($n)) {
            $this->out .= ' ';
            $this->hooks($n->hooks());
            $this->out .= "\n";
        } else {
            $this->out .= ";\n";
        }
    }

    /** `type $name = default` of a property. */
    private function variable(Decl\PropertyNode $n): void
    {
        $this->put([$n->type(), ($n->type() !== null ? ' ' : '') . '$' . $n->name(), $n->default_() !== null ? ' = ' : '', $n->default_()]);
    }

    /** Whether $n has a hook list, which an empty one (`{}`, an error) counts as. */
    private static function isHooked(Decl\PropertyNode|Decl\ParamNode $n): bool
    {
        return $n->hooks() !== [] || $n->attribute('emptyHookList') === true;
    }

    /** @param list<Decl\PropertyHookNode> $hooks */
    private function hooks(array $hooks): void
    {
        if ($hooks === []) {
            $this->out .= '{}';

            return;
        }

        $this->out .= "{\n";
        ++$this->depth;

        foreach ($hooks as $hook) {
            $this->out .= $this->pad();
            $this->comments($hook);
            $this->attrs($hook->syntaxAttributeGroups(), inline: true);
            $this->out .= $hook->isFinal() ? 'final ' : '';
            $this->hookHead($hook);
            $this->hookBody($hook);
            $this->out .= "\n";
        }

        --$this->depth;
        $this->out .= $this->pad() . '}';
    }

    private function hookBody(Decl\PropertyHookNode $hook): void
    {
        $body = $hook->body();

        if ($body === null || $hook->isShort()) {
            $this->put([$body !== null ? ' => ' : '', $body, ';']);
        } else {
            $this->out .= ' ';
            $this->body($body);
        }
    }

    /**
     * A hook's name and parameter list as the source wrote them: a name
     * other than get and set, or an empty list, is an error the tree keeps
     * (PropertyDeclarationRules).
     */
    private function hookHead(Decl\PropertyHookNode $hook): void
    {
        /** @var ?string $written the name as written, when not exactly get or set (PhpParser); Node's attribute bag holds mixed (E-077). */
        $written    = $hook->attribute('name');
        $this->out .= match ($hook->hookKind()) {
            PropertyHookKind::Get      => $written ?? 'get',
            PropertyHookKind::GetByRef => '&' . ($written ?? 'get'),
            PropertyHookKind::Set      => $written ?? 'set',
        };

        if ($hook->param() !== null) {
            $this->out .= '(';
            $this->param($hook->param());
            $this->out .= ')';
        } elseif ($hook->attribute('parameterCount') === 0) {
            $this->out .= '()';
        }
    }

    // ── Expressions ──────────────────────────────────────────────────────

    private function expr(Node $n): void
    {
        // Source parentheses are semantic (`($a = f()) !== null`,
        // `($this->cb)()`); nodes that already self-wrap are skipped.
        $wrapped = $n->attribute('parenthesized') === true
            && !($n instanceof Expr\BinaryNode || $n instanceof Expr\CoalesceNode || $n instanceof Expr\TernaryNode || $n instanceof Expr\YieldNode);

        if ($wrapped) {
            $this->out .= '(';
        }

        $this->attrs($n->syntaxAttributeGroups(), inline: true);
        $this->exprRaw($n);

        if ($wrapped) {
            $this->out .= ')';
        }
    }

    private function exprRaw(Node $n): void
    {
        match (true) {
            $n instanceof Expr\LiteralNode          => $this->put([$n->value()]),
            $n instanceof Expr\InterpolatedStringNode => $this->interpolation($n),
            $n instanceof Stmt\StaticVariableNode  => $this->put([$n->variable()->name(), $n->default_() !== null ? ' = ' : '', $n->default_()]),
            $n instanceof Expr\VariableNode         => $n->nameExpression() === null ? $this->put([$n->name()]) : $this->put(['${', $n->nameExpression(), '}']),
            $n instanceof Expr\NameNode             => $this->put([$n->name()]),
            $n instanceof Expr\BinaryNode           => $this->put(['(', $n->left(), ' ' . $this->operator($n) . ' ', $n->right(), ')']),
            $n instanceof Expr\CoalesceNode         => $this->put(['(', $n->left(), ' ?? ', $n->right(), ')']),
            $n instanceof Expr\AssignNode           => $this->put([$n->target(), ' ' . $this->operator($n) . ' ', $n->value()]),
            $n instanceof Expr\UnaryNode            => $this->unary($n),
            $n instanceof Expr\CastNode             => $this->operand('(' . self::castName($n->castKind()) . ')', $n->operand()),
            $n instanceof Expr\TernaryNode          => $this->put(['(', $n->condition(), $n->thenBranch() !== null ? ' ? ' : ' ?', $n->thenBranch(), $n->thenBranch() !== null ? ' : ' : ': ', $n->elseBranch(), ')']),
            $n instanceof Expr\FunctionCallNode     => $this->printFunctionCall($n),
            default => $this->accessExpression($n),
        };
    }

    private function accessExpression(Node $n): void
    {
        match (true) {
            $n instanceof Expr\MethodCallNode       => $this->printMethodCall($n),
            $n instanceof Expr\StaticCallNode       => $this->printStaticCall($n),
            $n instanceof Expr\PropertyAccessNode   => $this->member(target: $n->object(), operator: $n->isNullSafe() ? '?->' : '->', name: $n->property(), expression: $n->nameExpression()),
            $n instanceof Expr\ClassConstAccessNode => $this->member(target: $n->class_(), operator: '::', name: $n->member(), expression: $n->nameExpression()),
            $n instanceof Expr\ArrayAccessNode      => $this->printArrayAccess($n),
            $n instanceof Expr\ArrayLiteralNode     => $this->put([$n->isLongSyntax() ? 'array(' : '[', $n->items(), $n->isLongSyntax() ? ')' : ']']),
            $n instanceof Expr\ListNode             => $this->put(['list(', $n->variables(), ')']),
            $n instanceof Expr\ArrayItemNode        => $this->put([$n->isUnpack() ? '...' : '', $n->key(), $n->key() !== null ? ' => ' : '', $n->value()]),
            default => $this->remainingExpression($n),
        };
    }

    private function remainingExpression(Node $n): void
    {
        match (true) {
            $n instanceof Expr\IssetNode            => $this->put(['isset(', $n->variables(), ')']),
            $n instanceof Expr\EmptyNode            => $this->put(['empty(', $n->expression(), ')']),
            $n instanceof Expr\EvalNode             => $this->put(['eval(', $n->operand(), ')']),
            $n instanceof Expr\ExitNode             => $this->put(['exit(', $n->operand(), ')']),
            $n instanceof Expr\PrintNode            => $this->put(['print ', $n->operand()]),
            $n instanceof Expr\IncludeNode          => $this->put([self::includeKeyword($n->includeKind()) . ' ', $n->expression()]),
            $n instanceof Expr\NewNode              => $this->printNew($n),
            $n instanceof Expr\ClosureNode          => $this->printClosure($n),
            $n instanceof Expr\ArrowFunctionNode    => $this->printArrowFunction($n),
            $n instanceof Expr\MatchNode            => $this->printMatch($n),
            $n instanceof Expr\YieldNode            => $this->put(['(' . self::yieldKeyword($n), $n->key(), $n->key() !== null ? ' => ' : '', $n->value(), ')']),
            $n instanceof Expr\SpreadNode           => $this->put(['...', $n->operand()]),
            $n instanceof Expr\NamedArgumentNode    => $this->put([$n->name() . ': ', $n->value()]),
            $n instanceof Expr\VariadicPlaceholderNode => $this->put(['...']),
            $n instanceof Expr\ArgumentPlaceholderNode => $this->put(['?']),
            $n instanceof Expr\PartialApplicationNode => $this->printPartialApplication($n),
            $n instanceof Decl\TypeNode             => $this->type($n),
            $n instanceof Decl\ParamNode            => $this->param($n),
            $n instanceof ErrorNode                 => $this->put([$this->unprintable($n, '/* error */')]),
            default                                 => $this->put([$this->unprintable($n, "/* unprintable {$n->kind()->name} */")]),
        };
    }

    private function unprintable(Node $node, string $fallback): string
    {
        if ($this->strict) {
            throw UnprintableNodeException::ofKind($node->kind()->name);
        }

        return $fallback;
    }

    private function interpolation(Expr\InterpolatedStringNode $node): void
    {
        if ($node->attribute('interpolationModified') !== true) {
            $this->out .= $node->raw();

            return;
        }

        $quote      = $node->interpolationKind() === InterpolationKind::ShellExec ? '`' : '"';
        $this->out .= $quote;

        foreach ($node->parts() as $part) {
            $this->interpolationPart($part, $quote);
        }

        $this->out .= $quote;
    }

    private function interpolationPart(Node $part, string $quote): void
    {
        if ($part instanceof Expr\LiteralNode && $part->literalKind() === TokenKind::EncapsedStringPart) {
            $this->out .= strtr($part->value(), ['\\' => '\\\\', '$' => '\\$', $quote => '\\' . $quote]);

            return;
        }

        $this->out .= '{';
        $start      = \strlen($this->out);
        $this->expr($part);

        // PHP's complex interpolation requires a variable-led expression.
        // Refuse unsupported rewrites rather than emit stale or invalid PHP.
        if (($this->out[$start] ?? '') !== '$' || $part instanceof ErrorNode) {
            throw UnprintableNodeException::ofKind($part->kind()->name);
        }

        $this->out .= '}';
    }

    private function unary(Expr\UnaryNode $n): void
    {
        $op = $this->operator($n);

        if (!$n->isPrefix()) {
            $this->put([$n->operand(), $op]);

            return;
        }

        match ($n->operator()) {
            TokenKind::KwClone, TokenKind::KwThrow => $this->put([$op . ' ', $n->operand()]),
            TokenKind::Ampersand, TokenKind::Increment, TokenKind::Decrement => $this->put([$op, $n->operand()]),
            default => $this->operand($op, $n->operand()),
        };
    }

    /** Wraps compound operands so prefix operators keep their meaning. */
    private function operand(string $prefix, Node $n): void
    {
        $compound = $n instanceof Expr\BinaryNode || $n instanceof Expr\AssignNode || $n instanceof Expr\TernaryNode
            || $n instanceof Expr\CoalesceNode || $n instanceof Expr\UnaryNode || $n instanceof Expr\CastNode;

        $this->put([$compound ? $prefix . '(' : $prefix, $n, $compound ? ')' : null]);
    }

    private function printFunctionCall(Expr\FunctionCallNode $n): void
    {
        $this->functionCallee($n->callee());
        $this->put(['(', $n->arguments(), $n->attribute('trailingComma') === true ? ',)' : ')']);
    }

    private function printMethodCall(Expr\MethodCallNode $n): void
    {
        $this->member(target: $n->object(), operator: $n->isNullSafe() ? '?->' : '->', name: $n->method(), expression: $n->nameExpression());
        $this->put(['(', $n->arguments(), ')']);
    }

    private function printStaticCall(Expr\StaticCallNode $n): void
    {
        $this->member(target: $n->class_(), operator: '::', name: $n->method(), expression: $n->nameExpression());
        $this->put(['(', $n->arguments(), ')']);
    }

    private function printArrayAccess(Expr\ArrayAccessNode $n): void
    {
        $this->callee($n->array());
        $this->put(['[', $n->index(), ']']);
    }

    private function printPartialApplication(Expr\PartialApplicationNode $n): void
    {
        if ($n->member() === null) {
            $this->functionCallee($n->target());
        } else {
            $this->member(target: $n->target(), operator: $n->isStatic() ? '::' : '->', name: $n->member(), expression: $n->nameExpression());
        }

        $this->put(['(', $n->arguments(), ')']);
    }

    private function functionCallee(Node $n): void
    {
        $isMember = $n instanceof Expr\PropertyAccessNode
            || ($n instanceof Expr\ClassConstAccessNode && str_starts_with($n->member(), '$'));

        if ($isMember && $n->attribute('parenthesized') !== true) {
            $this->put(['(', $n, ')']);
        } else {
            $this->callee($n);
        }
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

    /** `target->name`, `target::name`, or a name in an expression: `target->$name`, `target->{…}`. */
    private function member(Node $target, string $operator, string $name, ?Node $expression): void
    {
        $this->callee($target);

        match (true) {
            $expression === null => $this->put([$operator . $name]),
            $expression instanceof Expr\VariableNode && $expression->name() === $name => $this->put([$operator, $expression]),
            default => $this->put([$operator . '{', $expression, '}']),
        };
    }

    /** Dereferenced expressions (call, ->, ::, []) need parens unless atomic. */
    private function callee(Node $n): void
    {
        $atomic = $n instanceof Expr\VariableNode || $n instanceof Expr\NameNode || $n instanceof Expr\FunctionCallNode
            || $n instanceof Expr\MethodCallNode || $n instanceof Expr\StaticCallNode || $n instanceof Expr\PropertyAccessNode
            || $n instanceof Expr\ClassConstAccessNode || $n instanceof Expr\ArrayAccessNode || $n instanceof Expr\ArrayLiteralNode
            || ($n instanceof Expr\LiteralNode && !\in_array(needle: $n->literalKind(), haystack: [TokenKind::LiteralInteger, TokenKind::LiteralFloat], strict: true));

        if ($atomic) {
            $this->expr($n);
        } else {
            $this->put(['(', $n, ')']);
        }
    }

    private function printNew(Expr\NewNode $n): void
    {
        $class      = $n->class_();
        $this->out .= 'new ';

        if ($class instanceof Decl\ClassNode) {
            $this->attrs($class->attributeGroups(), inline: true);
            $this->put([($class->isReadonly() ? 'readonly ' : '') . 'class(', $n->arguments(), ')']);
            $this->classTail($class);
        } else {
            $this->newClass($class);
            $this->put(['(', $n->arguments(), ')']);
        }
    }

    /**
     * The class of a `new`: a name or a variable with fetches as written
     * (Zend: class_name_reference), any other expression in parentheses.
     * `new (f())` is not `new f()()`, and `new (FOO)` is not `new FOO`.
     */
    private function newClass(Node $class): void
    {
        $wrapped = $class->attribute('parenthesized') === true || $class instanceof Expr\BinaryNode
            || $class instanceof Expr\CoalesceNode || $class instanceof Expr\TernaryNode || $class instanceof Expr\YieldNode;

        if ($wrapped || $class instanceof Expr\NameNode || self::isNewVariable($class)) {
            $this->expr($class);
        } else {
            $this->put(['(', $class, ')']);
        }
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

    private function printClosure(Expr\ClosureNode $n): void
    {
        $this->put([($n->isStatic() ? 'static ' : '') . 'function ' . ($n->returnsRef() ? '&' : '') . '(', $n->params(), ')']);

        if ($n->uses() !== []) {
            $this->put([' use (', $n->uses(), ')']);
        }

        $this->put([$n->returnType() !== null ? ': ' : '', $n->returnType(), ' ']);

        if ($n->body() === null) {
            $this->out .= '{}';
        } else {
            $this->body($n->body());
        }
    }

    private function printArrowFunction(Expr\ArrowFunctionNode $n): void
    {
        $this->out .= ($n->isStatic() ? 'static ' : '') . 'fn' . ($n->returnsRef() ? '&' : '');
        $this->signature($n->params(), $n->returnType());
        $this->put([' => ', $n->body()]);
    }

    private function printMatch(Expr\MatchNode $n): void
    {
        $this->put(['match (', $n->subject(), ") {\n"]);
        ++$this->depth;
        $pad = $this->pad();

        foreach ($n->arms() as $arm) {
            $this->put([$pad, $arm->isDefault() ? 'default' : $arm->conditions(), ' => ', $arm->body(), ",\n"]);
        }

        --$this->depth;
        $this->out .= $this->pad() . '}';
    }

    // ── Signatures, types, attributes ────────────────────────────────────

    /** @param list<Node> $params */
    private function signature(array $params, ?Node $returnType): void
    {
        $this->put(['(', $params, $returnType !== null ? '): ' : ')', $returnType]);
    }

    private function param(Decl\ParamNode $p): void
    {
        [$leading, $trailing] = self::parameterComments($p);

        $this->inlineComments($leading);
        $this->attrs($p->attributeGroups(), inline: true);
        $this->out .= implode('', [
            ($p->isFinal() ? 'final ' : ''),
            ($p->visibility() !== null ? self::visibility($p->visibility()) . ' ' : ''),
            ($p->writeVisibility() !== null ? self::visibility($p->writeVisibility()) . '(set) ' : ''),
            ($p->isReadonly() ? 'readonly ' : ''),
        ]);
        $this->put([$p->type(), ($p->type() !== null ? ' ' : '') . ($p->isByRef() ? '&' : '') . ($p->isVariadic() ? '...' : '') . '$' . $p->name(), $p->default_() !== null ? ' = ' : '', $p->default_()]);
        $this->trailingComments($trailing);

        if (self::isHooked($p)) {
            $this->out .= ' ';
            $this->hooks($p->hooks());
        }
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
    private function inlineComments(array $comments): void
    {
        foreach ($comments as $comment) {
            $this->out .= $comment->text . (str_starts_with($comment->text, '/*') ? ' ' : "\n" . self::INDENT . $this->pad());
        }
    }

    /**
     * Comments after a parameter, before its separator: a space and a block
     * comment, a space, a line comment and the line break that ends it.
     *
     * @param list<Comment> $comments
     */
    private function trailingComments(array $comments): void
    {
        foreach ($comments as $comment) {
            $this->out .= ' ' . $comment->text . (str_starts_with($comment->text, '/*') ? '' : "\n" . self::INDENT . $this->pad());
        }
    }

    /** expr() owns source parentheses for all type nodes as well. */
    private function type(Decl\TypeNode $t): void
    {
        $this->out .= $t->isNullable() ? '?' : '';

        match (true) {
            $t->isUnion()        => $this->list($t->parts(), '|'),
            $t->isIntersection() => $this->list($t->parts(), '&'),
            default              => $this->put([$t->name()]),
        };
    }

    /** @param list<Decl\AttributeGroupNode> $groups */
    private function attrs(array $groups, bool $inline = false): void
    {
        foreach ($groups as $group) {
            $between = '#[';

            foreach ($group->attributes() as $attribute) {
                $this->out .= $between . $attribute->name();
                $between    = ', ';

                if ($attribute->arguments() !== []) {
                    $this->put(['(', $attribute->arguments(), ')']);
                }
            }

            $this->out .= ($between === '#[' ? '#[]' : ']') . ($inline ? ' ' : "\n" . $this->pad());
        }
    }

    // ── Small helpers ────────────────────────────────────────────────────

    private static function isStatement(Node $n): bool
    {
        return str_starts_with($n::class, 'KaririCode\\Parser\\Core\\AST\\Stmt\\')
            || ($n instanceof Decl\ParamNode === false && $n instanceof Decl\TypeNode === false && str_starts_with($n::class, 'KaririCode\\Parser\\Core\\AST\\Decl\\'));
    }

    private static function visibilityOf(Node $n, Visibility $v, bool $bareNeedsVar = false): string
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
