<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\BinaryNode;
use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Expr\UnaryNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ParseResult;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;
use PhpParser\Node as OracleNode;
use PhpParser\NodeDumper as OracleDumper;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

final class GeneratedParserTest extends TestCase
{
    private const array OPERATORS = [
        '+' => ['Plus', TokenKind::Plus],
        '-' => ['Minus', TokenKind::Minus],
        '*' => ['Mul', TokenKind::Asterisk],
        '/' => ['Div', TokenKind::Slash],
        '%' => ['Mod', TokenKind::Percent],
        '**' => ['Pow', TokenKind::Power],
        '<<' => ['ShiftLeft', TokenKind::ShiftLeft],
        '>>' => ['ShiftRight', TokenKind::ShiftRight],
        '&' => ['BitwiseAnd', TokenKind::Ampersand],
        '|' => ['BitwiseOr', TokenKind::Pipe],
        '^' => ['BitwiseXor', TokenKind::Caret],
        '&&' => ['BooleanAnd', TokenKind::BoolAnd],
        '||' => ['BooleanOr', TokenKind::BoolOr],
        '.' => ['Concat', TokenKind::Concat],
        '|>' => ['Pipe', TokenKind::PipeForward],
    ];

    #[Test]
    public function generatedOperatorPairsMatchOracleStructure(): void
    {
        $parser = new PhpParser();
        $oracle = (new ParserFactory())->createForNewestSupportedVersion();
        $printer = new PrettyPrinter(strict: true);
        $dumper = new OracleDumper(['dumpComments' => false, 'dumpPositions' => false]);

        foreach (array_keys(self::OPERATORS) as $left) {
            foreach (array_keys(self::OPERATORS) as $right) {
                $source = '<?php $a ' . $left . ' $b ' . $right . ' $c;';
                $result = $parser->parse($source);
                $context = $source;
                self::assertFalse($result->hasErrors(), $context);
                self::assertNotNull($result->ast, $context);
                $statement = $result->ast->children()[0];
                self::assertInstanceOf(ExpressionStmtNode::class, $statement, $context);

                $expected = $oracle->parse($source);
                self::assertNotNull($expected, $context);
                self::assertInstanceOf(OracleNode\Stmt\Expression::class, $expected[0], $context);
                self::assertSame(self::oracleShape($expected[0]->expr), self::shape($statement->expression()), $context);

                $printed = $printer->printFile($result->ast);
                self::assertSame($dumper->dump($expected), $dumper->dump($oracle->parse($printed) ?? []), $context);
            }
        }
    }

    #[Test]
    public function seededExpressionsMatchOracleAndRoundTrip(): void
    {
        $parser = new PhpParser();
        $oracle = (new ParserFactory())->createForNewestSupportedVersion();
        $printer = new PrettyPrinter(strict: true);
        $dumper = new OracleDumper(['dumpComments' => false, 'dumpPositions' => false]);

        foreach ([2718, 20261129] as $seed) {
            $random = new Randomizer(new Mt19937($seed));

            for ($i = 0; $i < 64; ++$i) {
                $source = '<?php ' . self::expression($random, 4) . ';';
                $context = "seed={$seed}, case={$i}: {$source}";
                $result = $parser->parse($source);
                self::assertFalse($result->hasErrors(), $context);
                self::assertNotNull($result->ast, $context);
                $statement = $result->ast->children()[0];
                self::assertInstanceOf(ExpressionStmtNode::class, $statement, $context);

                $expected = $oracle->parse($source);
                self::assertNotNull($expected, $context);
                self::assertInstanceOf(OracleNode\Stmt\Expression::class, $expected[0], $context);
                self::assertSame(self::oracleShape($expected[0]->expr), self::shape($statement->expression()), $context);

                $printed = $printer->printFile($result->ast);
                self::assertSame($dumper->dump($expected), $dumper->dump($oracle->parse($printed) ?? []), $context);
                $again = $parser->parse($printed);
                self::assertFalse($again->hasErrors(), $context);
                self::assertNotNull($again->ast, $context);
                self::assertSame($printed, $printer->printFile($again->ast), $context);
            }
        }
    }

    #[Test]
    public function generatedStatementAndDeclarationRoundTrips(): void
    {
        $parser = new PhpParser();
        $oracle = (new ParserFactory())->createForNewestSupportedVersion();
        $printer = new PrettyPrinter(strict: true);
        $dumper = new OracleDumper(['dumpComments' => false, 'dumpPositions' => false]);

        foreach ([1, 7, 42] as $value) {
            foreach (self::statementFamilies($value) as $body) {
                $source = '<?php ' . $body;
                $expected = $oracle->parse($source);
                self::assertNotNull($expected, $source);
                $result = $parser->parse($source);
                self::assertFalse($result->hasErrors(), $source);
                self::assertNotNull($result->ast, $source);
                $printed = $printer->printFile($result->ast);
                self::assertSame($dumper->dump($expected), $dumper->dump($oracle->parse($printed) ?? []), $source);
            }
        }
    }

    /** @return list<string> */
    private static function statementFamilies(int $value): array
    {
        return [
            'if ($a) { echo ' . $value . '; } else { echo 0; }',
            'while ($a) { $a = $a - 1; }',
            'foreach ($xs as $x) { echo $x + ' . $value . '; }',
            'function f(int $x): int { return $x + ' . $value . '; }',
            'class C { public int $x = ' . $value . '; }',
            '$a = [' . $value . ', 2, 3];',
            '$a = f(' . $value . ', 2);',
            '$a = $b ?? ' . $value . ';',
            '$a = $b ? ' . $value . ' : 0;',
        ];
    }

    #[Test]
    public function seededMutationsPreserveSafetyAndDeterminism(): void
    {
        $parser = new PhpParser();
        $config = new ParseConfig(limits: new ResourceLimits(maxSourceBytes: 4096, maxTokens: 512, maxNodes: 512, maxTreeDepth: 64, maxRecursionDepth: 64));
        $seeds = [
            '$a = f(1, 2);',
            'if ($x) { echo 1; } else { echo 2; }',
            'function f(int $x): int { return $x + 1; }',
            'class C { public int $x = 1; }',
            'echo "hello {$a[0]}";',
            '$a = [1, 2, 3];',
        ];
        $inserts = ['(', ')', '{', '}', '[', ']', ';', ',', '$', '?', '"', "'", '/*', "\0", "\xff"];

        foreach ([2718, 20261129] as $seed) {
            $random = new Randomizer(new Mt19937($seed));

            for ($i = 0; $i < 96; ++$i) {
                $body = $seeds[$random->getInt(0, count($seeds) - 1)];
                $at = $random->getInt(0, strlen($body));
                $insert = $inserts[$random->getInt(0, count($inserts) - 1)];
                $body = substr_replace($body, $insert, $at, $random->getInt(0, 2));
                $source = '<?php ' . $body;
                $context = "seed={$seed}, case={$i}, hex=" . bin2hex($source);

                $first = $parser->parse($source, $config);
                $second = $parser->parse($source, $config);
                self::assertSame(self::diagnostics($first), self::diagnostics($second), $context);
                self::assertSame($first->ast === null, $second->ast === null, $context);
                self::assertLessThanOrEqual(1001, $first->diagnostics->count(), $context);

                if ($first->ast !== null) {
                    self::assertNotNull($second->ast, $context);
                    self::assertSame(self::treeShape($first->ast), self::treeShape($second->ast), $context);
                } else {
                    self::assertTrue($first->hasErrors(), $context);
                }

                foreach ($first->diagnostics->all() as $diagnostic) {
                    self::assertGreaterThanOrEqual(9500, $diagnostic->code, $context);
                    self::assertLessThanOrEqual(9999, $diagnostic->code, $context);
                }

                self::assertFalse($parser->parse('<?php echo 1;', $config)->hasErrors(), $context);
            }
        }
    }

    #[Test]
    public function adversarialFamiliesAbortWithinConfiguredLimits(): void
    {
        $parser = new PhpParser();
        $config = new ParseConfig(limits: new ResourceLimits(maxSourceBytes: 65536, maxTokens: 256, maxNodes: 256, maxTreeDepth: 32, maxRecursionDepth: 32));

        $inputs = [
            '<?php echo ' . str_repeat('(', 512) . '1' . str_repeat(')', 512) . ';',
            '<?php echo 1' . str_repeat(' + 1', 512) . ';',
            '<?php ' . str_repeat('if (true) {', 128) . 'echo 1;' . str_repeat('}', 128),
            '<?php echo ' . str_repeat('$', 512) . 'a;',
            '<?php echo "' . str_repeat('$a ', 512) . '";',
            '<?php ' . str_repeat('echo 1;', 512),
        ];

        foreach ($inputs as $source) {
            $result = $parser->parse($source, $config);
            self::assertNull($result->ast);
            self::assertContains(DiagnosticCode::RESOURCE_LIMIT_EXCEEDED, array_map(static fn($d): int => $d->code, $result->diagnostics->errors()));
            self::assertFalse($parser->parse('<?php echo 1;', $config)->hasErrors());
        }
    }

    private static function expression(Randomizer $random, int $depth): string
    {
        if ($depth === 0 || $random->getInt(0, 3) === 0) {
            return ['$a', '$b', '$c', '1', '2', '3'][$random->getInt(0, 5)];
        }

        if ($random->getInt(0, 4) === 0) {
            return '!(' . self::expression($random, $depth - 1) . ')';
        }

        $ops = array_keys(self::OPERATORS);
        $op = $ops[$random->getInt(0, count($ops) - 1)];

        return '(' . self::expression($random, $depth - 1) . ' ' . $op . ' ' . self::expression($random, $depth - 1) . ')';
    }

    /** @return list<string|array<mixed>> */
    private static function shape(Node $node): array
    {
        if ($node instanceof BinaryNode) {
            foreach (self::OPERATORS as [$name, $kind]) {
                if ($kind === $node->operator()) {
                    return [$name, self::shape($node->left()), self::shape($node->right())];
                }
            }
        }

        return match (true) {
            $node instanceof UnaryNode && $node->operator() === TokenKind::BoolNot => ['Not', self::shape($node->operand())],
            $node instanceof VariableNode => ['Variable', $node->name()],
            $node instanceof LiteralNode => ['Integer', $node->value()],
            default => self::fail('Unexpected parser node: ' . $node->kind()->name),
        };
    }

    /** @return list<string|array<mixed>> */
    private static function oracleShape(OracleNode $node): array
    {
        return match (true) {
            $node instanceof OracleNode\Expr\BinaryOp => [substr($node->getType(), strlen('Expr_BinaryOp_')), self::oracleShape($node->left), self::oracleShape($node->right)],
            $node instanceof OracleNode\Expr\BooleanNot => ['Not', self::oracleShape($node->expr)],
            $node instanceof OracleNode\Expr\Variable && is_string($node->name) => ['Variable', '$' . $node->name],
            $node instanceof OracleNode\Scalar\Int_ => ['Integer', (string) $node->value],
            default => self::fail('Unexpected oracle node: ' . $node->getType()),
        };
    }

    /** @return list<array{int, string, string, string, int, int}> */
    private static function diagnostics(ParseResult $result): array
    {
        return array_map(static fn($d): array => [$d->code, $d->severity->name, $d->pass->name, $d->message, $d->span->start->offset, $d->span->end->offset], $result->diagnostics->all());
    }

    /** @return array{string, int, int, list<array<mixed>>} */
    private static function treeShape(Node $node): array
    {
        return [$node->kind()->name, $node->span()->start->offset, $node->span()->end->offset, array_map(self::treeShape(...), $node->children())];
    }
}
