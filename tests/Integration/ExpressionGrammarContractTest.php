<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\ClassNode;
use KaririCode\Parser\Core\AST\Expr\AssignNode;
use KaririCode\Parser\Core\AST\Expr\FunctionCallNode;
use KaririCode\Parser\Core\AST\Expr\MatchNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Expr\NewNode;
use KaririCode\Parser\Core\AST\Expr\PropertyAccessNode;
use KaririCode\Parser\Core\AST\Expr\UnaryNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Expr\VariadicPlaceholderNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Exception\ConfigurationException;
use KaririCode\Parser\Core\Parser\Pratt\ExpressionParser;
use KaririCode\Parser\Core\Parser\Php85CompatibilityRules;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Parser\Recovery\ErrorRecovery;
use KaririCode\Parser\Core\Token\TokenCursor;
use KaririCode\Parser\ValueObject\Diagnostic;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Expression grammar at its seams: operands after attribute groups,
 * the operators binding tighter than `clone`, what may stand left of `=`
 * under a prefix operator, `new` references, match conditions and the
 * first-class callable trailing comma. Shapes name each node and its
 * children, outermost first.
 */
final class ExpressionGrammarContractTest extends TestCase
{
    /** @return array<string, array{string, string}> operand after `#[A]`; its node */
    public static function attributedOperands(): array
    {
        // A single-quoted string takes no escape: `\u{zz}` in one is no error.
        $cases = ['variable' => ['$x', 'VariableNode'], 'string' => ["'x'", 'LiteralNode'], 'string with a backslash' => ["'\\u{zz}'", 'LiteralNode'], 'backticks' => ['`ls`', 'InterpolatedStringNode']];

        foreach (['Foo', 'A\B', '\A\B', 'namespace\B', 'self', 'parent', 'bool', 'int', 'float', 'string', 'void', 'never', 'mixed', 'iterable', 'object', 'enum', 'readonly'] as $name) {
            $cases['name ' . $name] = [$name, 'NameNode'];
        }

        foreach (['1', '1.5', 'true', 'false', 'null', '__CLASS__', '__DIR__', '__FILE__', '__FUNCTION__', '__LINE__', '__METHOD__', '__NAMESPACE__', '__TRAIT__', '__PROPERTY__'] as $literal) {
            $cases['literal ' . $literal] = [$literal, 'LiteralNode'];
        }

        return $cases;
    }

    /** Zend takes attributes only before a closure or an arrow function: the others are reported, and the tree keeps the groups. */
    #[DataProvider('attributedOperands')]
    #[Test]
    public function anAttributedOperandKeepsItsGroups(string $operand, string $node): void
    {
        $source = '<?php $y = #[A] ' . $operand . ';';
        $result = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false));
        self::assertSame(["Expected 'function' or 'fn' after attributes, got '{$operand}'"], \array_map(static fn(Diagnostic $d): string => $d->message, $result->diagnostics->errors()));
        self::assertSame(\strlen('<?php $y = #[A] '), $result->diagnostics->errors()[0]->span->start->offset);
        self::assertInstanceOf(BlockNode::class, $result->ast);
        $statement = $result->ast->statements()[0];
        self::assertInstanceOf(ExpressionStmtNode::class, $statement);
        $assign = $statement->expression();
        self::assertInstanceOf(AssignNode::class, $assign);

        $value = $assign->value();
        self::assertSame($node, (new \ReflectionClass($value))->getShortName());
        self::assertNotNull($value->attribute('attributeGroups'));
    }

    #[Test]
    public function anAttributedRelativeNameIsAName(): void
    {
        // No lexer spells a RelativeName token today; a token list can.
        $cursor = TokenCursor::fromTokens([
            self::token(TokenKind::AttributeStart, '#['), self::token(TokenKind::Identifier, 'A'),
            self::token(TokenKind::RightBracket, ']'), self::token(TokenKind::RelativeName, 'namespace\B'),
            self::token(TokenKind::Eof, ''),
        ]);

        $node = (new ExpressionParser(new PhpParser()))->parse($cursor);

        self::assertInstanceOf(NameNode::class, $node);
        self::assertSame('namespace\B', $node->name());
        self::assertNotNull($node->attribute('attributeGroups'));
    }

    /** @return array<string, array{0: string, 1: string, 2?: bool}> source; shape; whether PHP rejects it */
    public static function cloneTails(): array
    {
        return [
            'member' => ['clone($a)->b', 'UnaryNode(PropertyAccessNode(VariableNode))'],
            'nullsafe member' => ['clone($a)?->b', 'UnaryNode(PropertyAccessNode?(VariableNode))'],
            'class member' => ['clone($a)::C', 'UnaryNode(ClassConstAccessNode(VariableNode))'],
            'subscript' => ['clone($a)[0]', 'UnaryNode(ArrayAccessNode(VariableNode, LiteralNode))'],
            'call' => ['clone($a)()', 'UnaryNode(FunctionCallNode(VariableNode))'],
            // PHP rejects incrementing the clone; the tree keeps the binding.
            'postfix increment' => ['clone($a)++', 'UnaryNode(UnaryNode(VariableNode))', true],
            'postfix decrement' => ['clone($a)--', 'UnaryNode(UnaryNode(VariableNode))', true],
            'assignment to a member' => ['clone($a)->b = 1', 'UnaryNode(AssignNode(PropertyAccessNode(VariableNode), LiteralNode))'],
            'compound assignment to a member' => ['clone($a)->b ??= 1', 'UnaryNode(AssignNode(PropertyAccessNode(VariableNode), LiteralNode))'],
            'coalesce' => ['clone($a)->b ?? 1', 'CoalesceNode(UnaryNode(PropertyAccessNode(VariableNode)), LiteralNode)'],
            'binary operator' => ['clone($a) + 1', 'BinaryNode(UnaryNode(VariableNode), LiteralNode)'],
        ];
    }

    #[DataProvider('cloneTails')]
    #[Test]
    public function onlyTighterOperatorsJoinACloneOperand(string $source, string $shape, bool $error = false): void
    {
        self::assertSame($shape, self::shape(self::expression($source, errors: $error)));
    }

    #[Test]
    public function aParenthesisedCloneOperandIsNoAssignmentTarget(): void
    {
        self::assertSame('AssignNode(UnaryNode(VariableNode), LiteralNode)', self::shape(self::expression('clone($a) = 1', errors: true)));
    }

    /** @return array<string, array{string, string, bool}> source; shape; whether it reports an error */
    public static function prefixedAssignments(): array
    {
        return [
            'function call' => ['!f() = 1', 'UnaryNode(AssignNode(FunctionCallNode(NameNode), LiteralNode))', true],
            'method call' => ['!$o->m() = 1', 'UnaryNode(AssignNode(MethodCallNode(VariableNode), LiteralNode))', true],
            'static call' => ['!A::m() = 1', 'UnaryNode(AssignNode(StaticCallNode(NameNode), LiteralNode))', true],
            'static property' => ['!A::$b = 1', 'UnaryNode(AssignNode(ClassConstAccessNode(NameNode, VariableNode), LiteralNode))', false],
            'short list' => ['![$a] = $b', 'UnaryNode(AssignNode(ArrayLiteralNode(ArrayItemNode(VariableNode)), VariableNode))', false],
            'class constant' => ['!A::B = 1', 'AssignNode(UnaryNode(ClassConstAccessNode(NameNode)), LiteralNode)', true],
            'long array' => ['!array($a) = $b', 'AssignNode(UnaryNode(ArrayLiteralNode(ArrayItemNode(VariableNode))), VariableNode)', true],
            'parenthesised variable' => ['!($a) = 1', 'AssignNode(UnaryNode(VariableNode), LiteralNode)', true],
        ];
    }

    #[DataProvider('prefixedAssignments')]
    #[Test]
    public function assignmentBindsUnderAPrefixOnlyToAssignableOperands(string $source, string $shape, bool $error): void
    {
        self::assertSame($shape, self::shape(self::expression($source, errors: $error)));
    }

    #[Test]
    public function newReferencesKeepTheirMemberOperator(): void
    {
        foreach (['new $a->b' => false, 'new $a?->b' => true] as $source => $nullSafe) {
            $new = self::expression($source);
            self::assertInstanceOf(NewNode::class, $new);

            $class = $new->class_();
            self::assertInstanceOf(PropertyAccessNode::class, $class);
            self::assertSame($nullSafe, $class->isNullSafe(), $source);
        }

        // `readonly` is reserved: Zend expects `class` after `new readonly`.
        self::assertSame('NewNode(ErrorNode)', self::shape(self::expression('new readonly', errors: true)));
    }

    #[Test]
    public function matchConditionsStopAtTheArrowOrAMissingComma(): void
    {
        $trailing = self::expression('match ($x) { 1, 2, => 3 }');
        self::assertInstanceOf(MatchNode::class, $trailing);
        self::assertCount(2, $trailing->arms()[0]->conditions());

        $missing = self::expression('match ($x) { 1 2 => 3 }', errors: true);
        self::assertInstanceOf(MatchNode::class, $missing);
        self::assertCount(1, $missing->arms()[0]->conditions());

        $empty = self::expression('match ($x) { => 3 }', errors: false);
        self::assertInstanceOf(MatchNode::class, $empty);
        self::assertSame([], $empty->arms()[0]->conditions());
    }

    #[Test]
    public function onlyALonePlaceholderCarriesTheTrailingComma(): void
    {
        $marked = self::expression('f(...,)', errors: true);
        self::assertInstanceOf(FunctionCallNode::class, $marked);
        self::assertCount(1, $marked->arguments());
        self::assertInstanceOf(VariadicPlaceholderNode::class, $marked->arguments()[0]);
        self::assertTrue($marked->arguments()[0]->attribute('trailingComma'));

        $plain = self::expression('f(...)');
        self::assertInstanceOf(FunctionCallNode::class, $plain);
        self::assertNull($plain->arguments()[0]->attribute('trailingComma'));

        $argument = self::expression('f($a)');
        self::assertInstanceOf(FunctionCallNode::class, $argument);
        self::assertSame('FunctionCallNode(NameNode, VariableNode)', self::shape($argument));
    }

    #[Test]
    public function theSyntaxFlagIsTakenOnce(): void
    {
        $parser = new ExpressionParser();
        $cursor = TokenCursor::fromTokens([
            self::token(TokenKind::Identifier, 'f'), self::token(TokenKind::LeftParen, '('),
            self::token(TokenKind::Ellipsis, '...'), self::token(TokenKind::Comma, ','),
            self::token(TokenKind::RightParen, ')'), self::token(TokenKind::Eof, ''),
        ]);

        $parser->parse($cursor);

        self::assertTrue($parser->takePhp86Syntax());
        self::assertFalse($parser->takePhp86Syntax());
    }

    #[Test]
    public function statementSyntaxNeedsAStatementContext(): void
    {
        $cursor = TokenCursor::fromTokens([
            self::token(TokenKind::KwFunction, 'function'), self::token(TokenKind::LeftParen, '('),
            self::token(TokenKind::RightParen, ')'), self::token(TokenKind::LeftBrace, '{'),
            self::token(TokenKind::RightBrace, '}'), self::token(TokenKind::Eof, ''),
        ]);

        $this->expectException(ConfigurationException::class);
        (new ExpressionParser())->parse($cursor);
    }

    #[Test]
    public function theNestingLimitIsExactForLiteralAndVariableOperands(): void
    {
        // A variable operand is one more level: parseVariable() counts its own.
        foreach (['1' => ErrorRecovery::MAX_DEPTH - 2, '$b' => ErrorRecovery::MAX_DEPTH - 3] as $operand => $levels) {
            $source = static fn(int $depth): string => '<?php $a = ' . \str_repeat('(', $depth) . $operand . \str_repeat(')', $depth) . ';';
            $parser = new PhpParser();

            self::assertSame([], $parser->parse($source($levels), new ParseConfig(bind: false, typeCheck: false))->diagnostics->errors(), (string) $operand);

            $errors = $parser->parse($source($levels + 1), new ParseConfig(bind: false, typeCheck: false))->diagnostics->errors();
            self::assertCount(1, $errors, (string) $operand);
            self::assertSame(DiagnosticCode::NESTING_TOO_DEEP, $errors[0]->code);
        }
    }

    /** @return array<string, array{string, string, bool}> source; shape; whether it reports an error */
    public static function lists(): array
    {
        return [
            'isset with a trailing comma' => ['isset($a, )', 'IssetNode(VariableNode)', false],
            'empty isset' => ['isset()', 'IssetNode', false],
            'isset missing a comma' => ['isset($a $b)', 'IssetNode(VariableNode)', true],
            'closure uses with a trailing comma' => ['function () use ($a, ) {}', 'ClosureNode(VariableNode, BlockNode)', false],
            'no closure uses' => ['function () use () {}', 'ClosureNode(BlockNode)', false],
            'closure uses missing a comma' => ['function () use ($a $b) {}', 'ClosureNode(VariableNode, ErrorNode)', true],
            'match arms missing a comma' => ['match ($x) { 1 => 2 3 => 4 }', 'MatchNode(VariableNode, MatchArmNode(LiteralNode, LiteralNode))', true],
            'match arm with a trailing comma' => ['match ($x) { default => 1, }', 'MatchNode(VariableNode, MatchArmNode(LiteralNode))', false],
        ];
    }

    #[DataProvider('lists')]
    #[Test]
    public function aListEndsAtItsCloserOrAMissingComma(string $source, string $shape, bool $error): void
    {
        self::assertSame($shape, self::shape(self::expression($source, errors: $error)));
    }

    #[Test]
    public function variableVariablesKeepTheirNameExpression(): void
    {
        self::assertSame('VariableNode(VariableNode(LiteralNode))', self::shape(self::expression('$${\'a\'}')));

        $plain = self::expression('$$$b');
        self::assertInstanceOf(VariableNode::class, $plain);
        self::assertSame('$$$b', $plain->name());
        self::assertNull($plain->nameExpression());
    }

    #[Test]
    public function aCloneTailPostfixOperatorIsNoPrefix(): void
    {
        foreach (['clone($a)++', 'clone($a)--'] as $source) {
            $clone = self::expression($source, errors: true); // PHP rejects incrementing the clone
            self::assertInstanceOf(UnaryNode::class, $clone);
            self::assertTrue($clone->isPrefix());

            $postfix = $clone->operand();
            self::assertInstanceOf(UnaryNode::class, $postfix);
            self::assertFalse($postfix->isPrefix(), $source);
        }
    }

    /** @return array<string, array{string, list<string>}> */
    public static function readonlyAnonymousClasses(): array
    {
        $default = 'Readonly class property default requires PHP 8.6';

        return [
            'readonly with a default' => ['$o = new readonly class { public int $x = 1; };', [$default]],
            'after another 8.6 construct' => ['$f = f(...,); $o = new readonly class { public int $x = 1; };', ['First-class callable trailing comma requires PHP 8.6', $default]],
            'readonly without a default' => ['$o = new readonly class { public int $x; };', []],
            'default without readonly' => ['$o = new class { public int $x = 1; };', []],
        ];
    }

    /** @param list<string> $messages */
    #[DataProvider('readonlyAnonymousClasses')]
    #[Test]
    public function aReadonlyAnonymousClassDefaultIsReportedBelowPhp86(string $source, array $messages): void
    {
        $result = (new PhpParser())->parse('<?php ' . $source, new ParseConfig(bind: false, typeCheck: false, targetVersion: PhpVersion::Php85));

        self::assertSame($messages, \array_map(static fn(Diagnostic $diagnostic): string => $diagnostic->message, $result->diagnostics->errors()));
    }

    /** @return array<string, array{string, string}> */
    public static function partialApplications(): array
    {
        return [
            'placeholder in an inner call' => ['f(g(?), 1)', 'FunctionCallNode(NameNode, PartialApplicationNode(NameNode, ArgumentPlaceholderNode), LiteralNode)'],
            'inner call after a placeholder' => ['f(?, g(1))', 'PartialApplicationNode(NameNode, ArgumentPlaceholderNode, FunctionCallNode(NameNode, LiteralNode))'],
            'placeholder in a method argument' => ['$o->m(g(?))', 'MethodCallNode(VariableNode, PartialApplicationNode(NameNode, ArgumentPlaceholderNode))'],
        ];
    }

    #[DataProvider('partialApplications')]
    #[Test]
    public function onlyTheCallHoldingAPlaceholderIsPartial(string $source, string $shape): void
    {
        self::assertSame($shape, self::shape(self::expression($source, errors: true)));
    }

    #[Test]
    public function onlyAReadonlyClassDefaultSchedulesTheCompatibilityPass(): void
    {
        $members = static fn(string $source): array => (static function (Node $new): array {
            self::assertInstanceOf(NewNode::class, $new);
            $class = $new->class_();
            self::assertInstanceOf(ClassNode::class, $class);

            return $class->members();
        })(self::expression($source));

        self::assertTrue(Php85CompatibilityRules::hasReadonlyClassDefault($members('new class { public int $x = 1; }')));
        self::assertFalse(Php85CompatibilityRules::hasReadonlyClassDefault($members('new class { public int $x; public function m() {} }')));
        self::assertFalse(Php85CompatibilityRules::hasReadonlyClassDefault($members('new class { public readonly int $x; }')));
        self::assertFalse(Php85CompatibilityRules::hasReadonlyClassDefault([]));
    }

    /** The expression of `<?php $source;` for Php85, which rejects the PHP 8.6 syntax some contracts need reported. */
    private static function expression(string $source, bool $errors = false): Node
    {
        $result = (new PhpParser())->parse('<?php ' . $source . ';', new ParseConfig(bind: false, typeCheck: false, targetVersion: PhpVersion::Php85));
        self::assertSame($errors, $result->diagnostics->errors() !== [], $source);
        self::assertInstanceOf(BlockNode::class, $result->ast);

        $statement = $result->ast->statements()[0];
        self::assertInstanceOf(ExpressionStmtNode::class, $statement);

        return $statement->expression();
    }

    private static function shape(Node $node): string
    {
        $name     = (new \ReflectionClass($node))->getShortName();
        $children = \array_map(self::shape(...), $node->children());

        if ($node instanceof PropertyAccessNode && $node->isNullSafe()) {
            $name .= '?';
        }

        return $children === [] ? $name : $name . '(' . \implode(', ', $children) . ')';
    }

    private static function token(TokenKind $kind, string $lexeme): Token
    {
        return new Token(kind: $kind, lexeme: $lexeme, span: Span::zero());
    }
}
