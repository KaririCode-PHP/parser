<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ControlFlowBuilder;
use KaririCode\Parser\Core\Semantic\DataFlowSolver;
use KaririCode\Parser\Core\Semantic\PhpTypeTransfer;
use KaririCode\Parser\Core\Semantic\TypeEnvironment;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SemanticDifferentialCertificationTest extends TestCase
{
    #[Test]
    public function literalAndCopyTransferContainsNativeRuntimeCategory(): void
    {
        // Trusted, fixed source fixtures paired with native values; never eval source.
        $cases = [
            ['null', null],
            ['false', false],
            ['true', true],
            ['0', 0],
            ['999999999', 999999999],
            ['1000000000', 1000000000],
            ['0xFF', 0xFF],
            ['1.25', 1.25],
            ['1e3', 1e3],
            ["'text'", 'text'],
        ];
        $parser = new PhpParser();
        $config = new ParseConfig(bind: false, typeCheck: false);
        $domain = new PhpTypeTransfer();

        foreach ($cases as [$literal, $native]) {
            $kind = match (true) {
                $native === null => Kind::Null_,
                $native === false => Kind::False_,
                $native === true => Kind::True_,
                is_int($native) => Kind::Integer,
                is_float($native) => Kind::Float_,
                default => Kind::String_,
            };
            $parsed = $parser->parse('<?php $x = ' . $literal . '; $y = $x;', $config);
            self::assertFalse($parsed->hasErrors(), $literal);
            self::assertInstanceOf(BlockNode::class, $parsed->ast);
            $graph = ControlFlowBuilder::build($parsed->ast);
            self::assertNotNull($graph);
            $states = DataFlowSolver::solve($graph, $domain, TypeEnvironment::empty());
            self::assertNotNull($states);
            self::assertArrayHasKey($graph->exit, $states);
            $exit = $states[$graph->exit];
            $value = $exit->typeOf('$x');
            self::assertTrue($value->contains($kind), $literal);
            self::assertTrue($value->equivalent($exit->typeOf('$y')), $literal);
            self::assertFalse($value->isUnknown(), $literal);
            if ($literal !== '1000000000' && $literal !== '0xFF') {
                self::assertTrue($value->equivalent(AbstractType::of($kind)), $literal);
            }
        }
    }
}
