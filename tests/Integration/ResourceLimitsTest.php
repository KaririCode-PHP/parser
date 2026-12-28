<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Parser\ResourceExhausted;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\Core\Semantic\SymbolTable;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ResourceLimitsTest extends TestCase
{
    /** @return array<string, array{string, ResourceLimits, string}> */
    public static function rejectedSources(): array
    {
        return [
            'bytes' => ['<?php echo 1;', new ResourceLimits(maxSourceBytes: 5), 'source bytes'],
            'tokens' => ['<?php echo 1;', new ResourceLimits(maxTokens: 2), 'lexer tokens'],
            'nodes' => ['<?php echo 1;', new ResourceLimits(maxNodes: 2), 'AST nodes'],
            'depth' => ['<?php echo 1 + 2;', new ResourceLimits(maxTreeDepth: 2), 'AST depth'],
            'simple interpolation tokens' => ['<?php echo "$x $y $z";', new ResourceLimits(maxTokens: 4), 'lexer tokens'],
            'braced interpolation tokens' => ['<?php echo "{$a[1 + 2 + 3]}";', new ResourceLimits(maxTokens: 5), 'lexer tokens'],
            'wide statements' => ['<?php ' . str_repeat('echo 1;', 100), new ResourceLimits(maxNodes: 10), 'AST nodes'],
            'recursive grouping' => ['<?php echo ' . str_repeat('(', 100) . '1' . str_repeat(')', 100) . ';', new ResourceLimits(maxRecursionDepth: 16), 'parser recursion'],
            'combined statement and expression recursion' => ['<?php ' . str_repeat('if (true) {', 8) . 'echo (((((((1)))))));' . str_repeat('}', 8), new ResourceLimits(maxRecursionDepth: 12), 'parser recursion'],
            'zero duration' => ['<?php echo 1;', new ResourceLimits(maxDurationMs: 0), 'execution time'],
            'cancelled at entry' => ['<?php echo 1;', new ResourceLimits(cancellationProbe: static fn(): bool => true), 'cancelled'],
            'left-deep tree' => ['<?php echo 1' . str_repeat(' + 1', 100) . ';', new ResourceLimits(maxTreeDepth: 16), 'AST depth'],
        ];
    }

    #[DataProvider('rejectedSources')]
    #[Group('fail-closed')]
    #[Test]
    public function resourceExhaustionReturnsNoTree(string $source, ResourceLimits $limits, string $resource): void
    {
        $parser = new PhpParser();
        $result = $parser->parse($source, new ParseConfig(limits: $limits));

        self::assertNull($result->ast);
        self::assertTrue($result->hasErrors());
        self::assertSame(DiagnosticCode::RESOURCE_LIMIT_EXCEEDED, $result->diagnostics->errors()[0]->code);
        self::assertSame('Resource limit exceeded: ' . $resource, $result->diagnostics->errors()[0]->message);
        self::assertFalse($parser->parse('<?php echo 1;')->hasErrors());
    }

    #[Group('fail-closed')]
    #[Test]
    public function resourceFailureStopsBeforeEndOfLongExpression(): void
    {
        $source = '<?php echo 1' . str_repeat(' + 1', 10000) . ';';
        $result = (new PhpParser())->parse($source, new ParseConfig(limits: new ResourceLimits(maxTreeDepth: 16)));
        self::assertNull($result->ast);
        self::assertLessThan(1000, $result->diagnostics->errors()[0]->span->end->offset);
    }

    /**
     * The Pratt frame leaves early for an operand that cannot start: each
     * of six hundred gives back its level, or the depth would pass
     * ErrorRecovery::MAX_DEPTH (1024) and skip the rest of the source, and
     * its budget entry, or a recursion budget of 64 would run out.
     */
    #[Test]
    public function aMissingOperandGivesBackItsDepth(): void
    {
        $source = '<?php ' . str_repeat('$a = ;', 600);
        $plain  = (new PhpParser())->parse($source, new ParseConfig(errorBudget: 1000));

        self::assertCount(600, $plain->diagnostics->all());
        self::assertNotNull((new PhpParser())->parse($source, new ParseConfig(errorBudget: 1000, limits: new ResourceLimits(maxRecursionDepth: 64)))->ast);
    }

    /** The same for the frame of a `&` operand, which takes no operator. */
    #[Test]
    public function aReferenceGivesBackItsDepth(): void
    {
        $source = '<?php ' . str_repeat('$a = &$b;', 600);

        self::assertFalse((new PhpParser())->parse($source)->hasErrors());
        self::assertNotNull((new PhpParser())->parse($source, new ParseConfig(limits: new ResourceLimits(maxRecursionDepth: 64)))->ast);
    }

    #[Group('fail-closed')]
    #[Test]
    public function statementDepthOfAnAbortedParseDoesNotCarryOver(): void
    {
        $parser = new PhpParser();
        // The recursion budget stops the first parse a thousand statements deep.
        $aborted = $parser->parse('<?php ' . str_repeat('{', 1010) . str_repeat('}', 1010), new ParseConfig(limits: new ResourceLimits(maxRecursionDepth: 1000)));

        self::assertNull($aborted->ast);

        // Carried over, that depth and these hundred blocks would pass the
        // 1024 levels of ErrorRecovery::MAX_DEPTH, and the parse would abandon.
        $result = $parser->parse('<?php ' . str_repeat('{', 100) . str_repeat('}', 100));

        self::assertFalse($result->hasErrors());
        self::assertNotNull($result->ast);
    }

    #[Group('fail-closed')]
    #[Test]
    public function cancellationDuringParsingAndReuse(): void
    {
        $checks = 0;
        $cancel = static function () use (&$checks): bool {
            return ++$checks >= 30;
        };
        $parser = new PhpParser();
        $source = '<?php echo 1' . str_repeat(' + 1', 1000) . ';';
        $result = $parser->parse($source, new ParseConfig(limits: new ResourceLimits(cancellationProbe: $cancel)));

        self::assertNull($result->ast);
        self::assertSame('Resource limit exceeded: cancelled', $result->diagnostics->errors()[0]->message);
        self::assertSame(30, $checks);
        self::assertLessThan(\strlen($source), $result->diagnostics->errors()[0]->span->end->offset);
        self::assertFalse($parser->parse('<?php echo 1;')->hasErrors());
    }

    #[Group('fail-closed')]
    #[Test]
    public function cancellationDuringLongWhitespace(): void
    {
        $checks = 0;
        $cancel = static function () use (&$checks): bool {
            return ++$checks >= 8;
        };
        $source = '<?php ' . str_repeat(' ', 65536) . 'echo 1;';
        $parser = new PhpParser();
        $result = $parser->parse($source, new ParseConfig(limits: new ResourceLimits(cancellationProbe: $cancel)));

        self::assertNull($result->ast);
        self::assertSame('Resource limit exceeded: cancelled', $result->diagnostics->errors()[0]->message);
        self::assertGreaterThan(0, $result->diagnostics->errors()[0]->span->start->offset);
        self::assertLessThan(32768, $result->diagnostics->errors()[0]->span->start->offset);
        self::assertFalse($parser->parse('<?php echo 1;')->hasErrors());
    }

    #[Group('fail-closed')]
    #[Test]
    public function reentrantCancellationProbeCannotReplaceActiveDiagnostics(): void
    {
        $parser = new PhpParser();
        $cancel = static function () use ($parser): bool {
            try {
                $parser->parse('<?php echo 1;');
            } catch (\LogicException) {
                return true;
            }

            return false;
        };
        $result = $parser->parse('<?php echo 2;', new ParseConfig(limits: new ResourceLimits(cancellationProbe: $cancel)));

        self::assertNull($result->ast);
        self::assertSame(DiagnosticCode::RESOURCE_LIMIT_EXCEEDED, $result->diagnostics->errors()[0]->code);
        self::assertFalse($parser->parse('<?php echo 3;')->hasErrors());
    }

    #[Group('fail-closed')]
    #[Test]
    public function unobservedDeepTreeStopsBeforeExhaustingNodeBudget(): void
    {
        $node = new VariableNode('$x', Span::zero());
        for ($i = 0; $i < 128; ++$i) {
            $node = new VariableNode('$x', Span::zero(), $node);
        }

        $bag = new DiagnosticBag();
        $budget = new ResourceBudget(new ResourceLimits(maxNodes: 8, maxTreeDepth: 4), $bag);

        try {
            $budget->observe($node);
            self::fail('Expected AST depth rejection');
        } catch (ResourceExhausted) {
            self::assertSame('Resource limit exceeded: AST depth', $bag->errors()[0]->message);
        }
    }

    #[Group('fail-closed')]
    #[Test]
    public function binderCancellationDuringTraversal(): void
    {
        $ast = (new PhpParser())->parse('<?php ' . str_repeat('echo 1;', 64))->ast;
        self::assertNotNull($ast);
        $binder = new NameBinder();
        $bag = new DiagnosticBag();
        $checks = 0;
        $budget = new ResourceBudget(new ResourceLimits(cancellationProbe: static function () use (&$checks): bool {
            return ++$checks === 12;
        }), $bag);

        try {
            $binder->bind($ast, $bag, $budget);
            self::fail('Expected cancellation during binding');
        } catch (ResourceExhausted) {
            self::assertSame(12, $checks);
            self::assertSame(DiagnosticCode::RESOURCE_LIMIT_EXCEEDED, $bag->errors()[0]->code);
        }

        self::assertFalse((new PhpParser($binder))->parse('<?php echo 1;')->hasErrors());
    }

    #[Group('fail-closed')]
    #[Test]
    public function typeCheckerCancellationDuringTraversal(): void
    {
        $ast = (new PhpParser())->parse('<?php ' . str_repeat('echo 1;', 64))->ast;
        self::assertNotNull($ast);
        $checker = new PhpTypeChecker();
        $bag = new DiagnosticBag();
        $checks = 0;
        $budget = new ResourceBudget(new ResourceLimits(cancellationProbe: static function () use (&$checks): bool {
            return ++$checks === 12;
        }), $bag);

        try {
            $checker->check($ast, new SymbolTable(), $bag, $budget);
            self::fail('Expected cancellation during type checking');
        } catch (ResourceExhausted) {
            self::assertSame(12, $checks);
            self::assertSame(DiagnosticCode::RESOURCE_LIMIT_EXCEEDED, $bag->errors()[0]->code);
        }

        self::assertFalse((new PhpParser(new NameBinder(), $checker))->parse('<?php echo 1;')->hasErrors());
    }

    #[Group('fail-closed')]
    #[Test]
    public function parserPropagatesCancellationIntoSemanticPipeline(): void
    {
        $source = '<?php ' . str_repeat('echo 1;', 64);
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
        $checks = 0;
        $probe = static function () use (&$checks): bool {
            ++$checks;

            return false;
        };
        $syntax = $parser->parse($source, new ParseConfig(bind: false, limits: new ResourceLimits(cancellationProbe: $probe)));
        self::assertFalse($syntax->hasErrors());
        $threshold = $checks + 8;
        $checks = 0;
        $cancel = static function () use (&$checks, $threshold): bool {
            return ++$checks >= $threshold;
        };
        $result = $parser->parse($source, new ParseConfig(limits: new ResourceLimits(cancellationProbe: $cancel)));

        self::assertNull($result->ast);
        self::assertSame($threshold, $checks);
        self::assertSame(DiagnosticCode::RESOURCE_LIMIT_EXCEEDED, $result->diagnostics->errors()[0]->code);
        self::assertFalse($parser->parse('<?php echo 1;')->hasErrors());
    }

    #[Group('fail-closed')]
    #[Test]
    public function exactLimitsAndCachedInputCannotBypassBudgets(): void
    {
        $source = '<?php echo 1;';
        $parser = new PhpParser();
        $cached = $parser->parse($source, new ParseConfig(optimize: true));
        self::assertNotNull($cached->ast);

        $result = $parser->parse($source, new ParseConfig(limits: new ResourceLimits(maxSourceBytes: \strlen($source), maxTokens: 4, maxNodes: 3, maxTreeDepth: 3)));
        self::assertFalse($result->hasErrors());
        self::assertNotNull($result->ast);

        $rejected = $parser->parse($source, new ParseConfig(optimize: true, limits: new ResourceLimits(maxTokens: 1)));
        self::assertNull($rejected->ast);
        self::assertTrue($rejected->hasErrors());
    }
}
