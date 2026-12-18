<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Parser\Pratt\ConstantTruth;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The truths Zend's compiler knows while it compiles, and only those:
 * where Zend folds nothing, ConstantTruth knows nothing either.
 */
final class ConstantTruthTest extends TestCase
{
    /** @return array<string, array{string, ?bool}> an expression; its truth, null when unknown */
    public static function expressions(): array
    {
        return [
            'zero'                     => ['0', false],
            'one'                      => ['1', true],
            'zeros'                    => ['00', false],
            'hexadecimal zero'         => ['0x0', false],
            'hexadecimal'              => ['0x1A', true],
            'binary zero'              => ['0B0', false],
            'binary'                   => ['0b10', true],
            'octal zero'               => ['0o0', false],
            'octal'                    => ['0O7', true],
            'legacy octal'             => ['007', true],
            'separated zero'           => ['0_0', false],
            'separated'                => ['1_000', true],
            'past PHP_INT_MAX'         => ['99999999999999999999', true],
            'hexadecimal past it'      => ['0xFFFFFFFFFFFFFFFFFF', true],
            'float zero'               => ['0.0', false],
            'float'                    => ['0.5', true],
            'exponent'                 => ['1e3', true],
            'zero exponent'            => ['0e5', false],
            'separated float'          => ['1_0.0', true],
            'separated fraction'       => ['0.0_1', true],
            'empty single quotes'      => ["''", false],
            'single-quoted zero'       => ["'0'", false],
            'single-quoted text'       => ["'a'", true],
            'empty double quotes'      => ['""', false],
            'double-quoted zero'       => ['"0"', false],
            'two zeros'                => ['"00"', true],
            'escape'                   => ['"a\n"', null],
            'single-quoted escape'     => ["'\\\\'", null],
            'binary string'            => ["b'0'", null],
            'interpolation'            => ['"$a"', null],
            'true'                     => ['true', true],
            'TRUE'                     => ['TRUE', true],
            'false'                    => ['false', false],
            'null'                     => ['null', false],
            'qualified true'           => ['\true', true],
            'qualified FALSE'          => ['\FALSE', false],
            'qualified null'           => ['\null', false],
            'relative true'            => ['namespace\true', null],
            'constant'                 => ['PHP_EOL', null],
            'line number'              => ['__LINE__', true],
            'other magic constant'     => ['__CLASS__', null],
            'empty array'              => ['[]', false],
            'empty long array'         => ['array()', false],
            'array of a constant'      => ['[0]', null],
            'not zero'                 => ['!0', true],
            'not one'                  => ['!1', false],
            'not not zero'             => ['!!0', false],
            'not a variable'           => ['!$a', null],
            'minus zero'               => ['-0', false],
            'minus one'                => ['-1', true],
            'plus zero float'          => ['+0.0', false],
            'minus a string'           => ['-"0"', null],
            'bitwise not'              => ['~0', null],
            'silenced'                 => ['@0', null],
            'and decided'              => ['0 && $a', false],
            'and of constants'         => ['1 && 0', false],
            'and true'                 => ['1 && 1', true],
            'and undecided'            => ['1 && $a', null],
            'and with a variable left' => ['$a && 0', null],
            'or decided'               => ['1 || $a', true],
            'or of constants'          => ['0 || 1', true],
            'or false'                 => ['0 || 0', false],
            'or undecided'             => ['0 || $a', null],
            'low and'                  => ['0 and $a', false],
            'low or'                   => ['1 or $a', true],
            'xor of equal'             => ['true xor true', false],
            'xor of different'         => ['true xor false', true],
            'xor with a variable left' => ['$a xor true', null],
            'xor with a variable'      => ['true xor $a', null],
            'arithmetic'               => ['1 + 1', null],
            'parentheses'              => ['(0)', false],
        ];
    }

    #[DataProvider('expressions')]
    #[Test]
    public function theTruthIsZendsWhereZendFoldsAndUnknownElsewhere(string $expression, ?bool $truth): void
    {
        $result = (new PhpParser())->parse('<?php ' . $expression . ';', new ParseConfig(bind: false, typeCheck: false));
        self::assertSame([], $result->diagnostics->errors());
        self::assertInstanceOf(BlockNode::class, $result->ast);
        $statement = $result->ast->statements()[0];
        self::assertInstanceOf(ExpressionStmtNode::class, $statement);

        self::assertSame($truth, ConstantTruth::of($statement->expression()));
    }

    /** The parser passes each operator the truth of the chain before it: 4,000 folds, not 8 million. */
    #[Test]
    public function aChainOfShortCircuitsParsesInLinearTime(): void
    {
        foreach (['<?php $a' . str_repeat(' && $a', 4000) . ';', '<?php 0' . str_repeat(' && $a', 4000) . ';'] as $source) {
            $start   = hrtime(true);
            $result  = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false));
            $seconds = (hrtime(true) - $start) / 1e9;

            self::assertSame([], $result->diagnostics->errors());
            self::assertLessThan(1.0, $seconds, substr($source, 0, 10));
        }
    }
}
