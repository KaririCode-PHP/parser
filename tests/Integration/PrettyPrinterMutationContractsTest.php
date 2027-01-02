<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\ErrorNode;
use KaririCode\Parser\Core\AST\Expr\ArrayAccessNode;
use KaririCode\Parser\Core\AST\Expr\ArrayItemNode;
use KaririCode\Parser\Core\AST\Expr\ArrayLiteralNode;
use KaririCode\Parser\Core\AST\Expr\AssignNode;
use KaririCode\Parser\Core\AST\Expr\BinaryNode;
use KaririCode\Parser\Core\AST\Expr\CastNode;
use KaririCode\Parser\Core\AST\Expr\ClassConstAccessNode;
use KaririCode\Parser\Core\AST\Expr\CoalesceNode;
use KaririCode\Parser\Core\AST\Expr\FunctionCallNode;
use KaririCode\Parser\Core\AST\Expr\InterpolatedStringNode;
use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Expr\NewNode;
use KaririCode\Parser\Core\AST\Expr\PropertyAccessNode;
use KaririCode\Parser\Core\AST\Expr\TernaryNode;
use KaririCode\Parser\Core\AST\Expr\UnaryNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Expr\YieldNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\InterpolationKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Exception\ConfigurationException;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;
use PhpParser\NodeDumper;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PrettyPrinterMutationContractsTest extends TestCase
{
    /** @return iterable<string, array{Node, string, string}> */
    public static function compoundOperands(): iterable
    {
        $span = Span::zero();
        $x = new VariableNode('$x', $span);
        $y = new VariableNode('$y', $span);
        $one = new LiteralNode(TokenKind::LiteralInteger, '1', $span);
        yield 'binary' => [new BinaryNode(TokenKind::Plus, $x, $one, $span), '!(($x + 1))', '!($x + 1)'];
        yield 'assignment' => [new AssignNode(TokenKind::Assign, $x, $y, $span), '!($x = $y)', '!($x = $y)'];
        yield 'ternary' => [new TernaryNode($x, $one, $y, $span), '!(($x ? 1 : $y))', '!($x ? 1 : $y)'];
        yield 'coalesce' => [new CoalesceNode($x, $y, $span), '!(($x ?? $y))', '!($x ?? $y)'];
        yield 'unary' => [new UnaryNode(TokenKind::Minus, $x, true, $span), '!(-$x)', '!(-$x)'];
        yield 'cast' => [new CastNode(TokenKind::CastInt, $x, $span), '!((int)$x)', '!((int)$x)'];
        yield 'atomic' => [$x, '!$x', '!$x'];
    }

    #[DataProvider('compoundOperands')]
    #[Test]
    public function prefixOperandParenthesesPreserveTransformedExpression(Node $operand, string $expected, string $equivalent): void
    {
        $node = new UnaryNode(TokenKind::BoolNot, $operand, true, Span::zero());
        $actual = (new PrettyPrinter(strict: true))->print($node);
        self::assertSame($expected, $actual);
        self::assertSame(self::oracle('<?php ' . $equivalent . ';'), self::oracle('<?php ' . $actual . ';'));
    }

    /** @return iterable<string, array{Node, string}> */
    public static function callableExpressions(): iterable
    {
        $span = Span::zero();
        $object = new VariableNode('$o', $span);
        $class = new NameNode('C', $span);
        $property = new PropertyAccessNode($object, 'cb', false, $span);
        $static = new ClassConstAccessNode($class, '$cb', $span);
        $constant = new ClassConstAccessNode($class, 'CB', $span);
        $index = new LiteralNode(TokenKind::LiteralInteger, '0', $span);
        yield 'property callable' => [$property, '($o->cb)()'];
        yield 'already parenthesized property' => [$property->withAttribute('parenthesized', true), '($o->cb)()'];
        yield 'static property callable' => [$static, '(C::$cb)()'];
        yield 'already parenthesized static property' => [$static->withAttribute('parenthesized', true), '(C::$cb)()'];
        yield 'constant-shaped callee' => [$constant, 'C::CB()'];
        yield 'array offset' => [new ArrayAccessNode(new VariableNode('$callbacks', $span), $index, $span), '$callbacks[0]()'];
        yield 'string callable' => [new LiteralNode(TokenKind::LiteralString, "'strlen'", $span), "'strlen'()"];
        yield 'numeric callee' => [new LiteralNode(TokenKind::LiteralInteger, '1', $span), '(1)()'];
        yield 'array callable' => [new ArrayLiteralNode([new ArrayItemNode(null, $object, false, $span), new ArrayItemNode(null, new LiteralNode(TokenKind::LiteralString, "'run'", $span), false, $span)], $span), '[$o, \'run\']()'];
    }

    #[DataProvider('callableExpressions')]
    #[Test]
    public function callableExpressionGrouping(Node $callee, string $expected): void
    {
        $call = new FunctionCallNode($callee, [], Span::zero());
        self::assertSame($expected, (new PrettyPrinter(strict: true))->print($call));
    }

    /** @return iterable<string, array{Node, string}> */
    public static function newClasses(): iterable
    {
        $span     = Span::zero();
        $variable = new VariableNode('$a', $span);
        $name     = new NameNode('C', $span);
        $call     = new FunctionCallNode(new NameNode('f', $span), [], $span);
        yield 'class name' => [$name, 'new C()'];
        yield 'constant' => [$name->withAttribute('parenthesized', true), 'new (C)()'];
        yield 'variable' => [$variable, 'new $a()'];
        yield 'fetches on a variable' => [new ArrayAccessNode(new PropertyAccessNode($variable, 'b', false, $span), new LiteralNode(TokenKind::LiteralInteger, '0', $span), $span), 'new $a->b[0]()'];
        yield 'static property of a name' => [new ClassConstAccessNode($name, '$b', $span), 'new C::$b()'];
        yield 'static property of a variable' => [new ClassConstAccessNode($variable, '$b', $span), 'new $a::$b()'];
        yield 'class constant' => [new ClassConstAccessNode($name, 'B', $span), 'new (C::B)()'];
        yield 'static property of a call' => [new ClassConstAccessNode($call, '$b', $span), 'new (f()::$b)()'];
        yield 'call' => [$call, 'new (f())()'];
        yield 'property of a call' => [new PropertyAccessNode($call, 'b', false, $span), 'new (f()->b)()'];
        yield 'binary expression' => [new BinaryNode(TokenKind::Concat, $variable, new LiteralNode(TokenKind::LiteralString, "'b'", $span), $span), "new (\$a . 'b')()"];
        yield 'coalesce' => [new CoalesceNode($variable, new LiteralNode(TokenKind::LiteralString, "'B'", $span), $span), "new (\$a ?? 'B')()"];
        yield 'ternary' => [new TernaryNode($variable, $name, $name, $span), 'new ($a ? C : C)()'];
        yield 'yield' => [new YieldNode(null, $variable, false, $span), 'new (yield $a)()'];
    }

    /**
     * The class of a `new` printed as PHP's grammar takes it (Zend:
     * class_name_reference), whether or not the parser marked it: but for a
     * bare class name, nikic/php-parser reads the class of the print as it
     * reads the class printed alone.
     */
    #[DataProvider('newClasses')]
    #[Test]
    public function newClassReferenceGrouping(Node $class, string $expected): void
    {
        $printer = new PrettyPrinter(strict: true);
        $printed = $printer->print(new NewNode($class, [], Span::zero()));
        self::assertSame($expected, $printed);

        if (!$class instanceof NameNode || $class->attribute('parenthesized') === true) {
            $new = self::oracleExpression($printed);
            self::assertInstanceOf(\PhpParser\Node\Expr\New_::class, $new);
            self::assertSame(self::dump(self::oracleExpression($printer->print($class))), self::dump($new->class));
        }
    }

    private static function oracleExpression(string $expression): \PhpParser\Node
    {
        $statements = (new ParserFactory())->createForNewestSupportedVersion()->parse('<?php ' . $expression . ';') ?? [];
        self::assertInstanceOf(\PhpParser\Node\Stmt\Expression::class, $statements[0] ?? null);

        return $statements[0]->expr;
    }

    private static function dump(\PhpParser\Node $node): string
    {
        return (new NodeDumper(['dumpComments' => false, 'dumpPositions' => false]))->dump($node);
    }

    #[Test]
    public function modifiedInterpolationEscapesLiteralBytesAndDoesNotReuseRawSource(): void
    {
        $span = Span::zero();
        $literal = new LiteralNode(TokenKind::EncapsedStringPart, 'a\b$c"', $span);
        $variable = new VariableNode('$x', $span);
        $node = new InterpolatedStringNode(InterpolationKind::DoubleQuoted, [$literal, $variable], '"stale $x"', $span);
        $printer = new PrettyPrinter(strict: true);
        self::assertSame('"stale $x"', $printer->print($node));
        $modified = $node->withAttribute('interpolationModified', true);
        $expected = '"a\\\\b\\$c\\"{$x}"';
        self::assertSame($expected, $printer->print($modified));
        self::assertSame('"stale $x"', $printer->print($node));
        $reparsed = (new PhpParser())->parse('<?php ' . $expected . ';', new ParseConfig(bind: false, typeCheck: false));
        self::assertFalse($reparsed->hasErrors());
    }

    #[Test]
    public function modifiedShellInterpolationEscapesBackticksWithoutExecuting(): void
    {
        $span = Span::zero();
        $literal = new LiteralNode(TokenKind::EncapsedStringPart, 'a\b$c`', $span);
        $node = new InterpolatedStringNode(InterpolationKind::ShellExec, [$literal, new VariableNode('$x', $span)], '`stale`', $span);
        $expected = '`a\\\\b\\$c\\`{$x}`';
        self::assertSame($expected, (new PrettyPrinter(strict: true))->print($node->withAttribute('interpolationModified', true)));
    }

    #[Test]
    public function modifiedInterpolationRejectsNonVariableLedExpressionEvenInLenientMode(): void
    {
        $span = Span::zero();
        $node = new InterpolatedStringNode(InterpolationKind::DoubleQuoted, [new NameNode('CONSTANT', $span)], '"old"', $span);
        $this->expectException(ConfigurationException::class);
        (new PrettyPrinter())->print($node->withAttribute('interpolationModified', true));
    }

    #[Test]
    public function printerRecoversDepthAfterStrictFailure(): void
    {
        $span = Span::zero();
        $printer = new PrettyPrinter(strict: true);
        $error = new ErrorNode($span, 'invalid', 9601);
        $nested = new \KaririCode\Parser\Core\AST\Stmt\BlockNode([$error], $span);
        try {
            $printer->printFile(new \KaririCode\Parser\Core\AST\Stmt\BlockNode([$nested], $span));
            self::fail('Strict printing accepted an error node');
        } catch (ConfigurationException) {
            self::assertSame("<?php\n\n;\n", $printer->printFile(new \KaririCode\Parser\Core\AST\Stmt\NopNode($span)));
        }

        self::assertSame('/* error */', (new PrettyPrinter())->print($error));
    }

    /** @return iterable<string, array{string}> */
    public static function sources(): iterable
    {
        yield 'promoted asymmetric visibility' => ['class C { public function __construct(public private(set) int $id = 1) {} }'];
        yield 'promoted final' => ['class C { public function __construct(final protected int $id) {} }'];
        yield 'method and property calls' => ['$a = ($o->cb)(1,); $b = $o->cb(1); $c = (C::$cb)(); $d = C::$cb();'];
        yield 'mixed group imports' => ['use A\B\{C as D, function run as execute, const FLAG};'];
        yield 'plain function imports' => ['use function A\f, B\g as h;'];
        yield 'trait adaptations' => ['trait T { public function m() {} } class C { use T { T::m as protected alias; m as final; } }'];
        yield 'namespace marker' => ['namespace A; function f() {}'];
        yield 'empty braced namespace' => ['namespace A {} namespace {}'];
        yield 'catch without variable' => ['try { f(); } catch (A|B) { g(); } finally { h(); }'];
        yield 'implicit visibility' => ['class C { var $a; static $b; function m() {} const X = 1; }'];
        yield 'power after the class of an instanceof' => ['$a instanceof $c ** 2; $a instanceof $o->name ** 2;'];
        yield 'class of an instanceof in parentheses' => ['$a instanceof ($c ** 2); $a instanceof (f()); $a instanceof (FOO);'];
        yield 'destructuring and named args' => ['[, $x, $y] = $a; f(name: $x, other: $y,);'];
    }

    #[DataProvider('sources')]
    #[Test]
    public function sourceRoundTripMatchesIndependentParser(string $body): void
    {
        $source = '<?php ' . $body;
        $parsed = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false));
        self::assertFalse($parsed->hasErrors(), $source);
        self::assertNotNull($parsed->ast);
        $printed = (new PrettyPrinter(strict: true))->printFile($parsed->ast);
        self::assertSame(self::oracle($source), self::oracle($printed), $printed);
        $again = (new PhpParser())->parse($printed, new ParseConfig(bind: false, typeCheck: false));
        self::assertFalse($again->hasErrors(), $printed);
    }

    private static function oracle(string $source): string
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();

        return (new NodeDumper(['dumpComments' => false, 'dumpPositions' => false]))->dump($parser->parse($source) ?? []);
    }
}
