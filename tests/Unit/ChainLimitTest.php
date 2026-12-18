<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Parser\Recovery\ErrorRecovery;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ParseResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An expression stacks at most ErrorRecovery::MAX_CHAIN operator nodes on
 * one path, the assignment that holds them included, counted through
 * operands of every kind (ADR-012 amendment); ChainWithinLimitTest holds
 * the sources at the limit. Each case parses about 8,000 operators: the
 * two classes keep only the cases that tell the count apart, and each
 * stays far under Infection's five seconds per mutant (ADR-017).
 */
final class ChainLimitTest extends TestCase
{
    private const string MESSAGE = 'More than 8192 operators chained in one expression; the rest of the source is skipped';

    /**
     * Past the limit, one error and the rest of the source skipped.
     *
     * @return array<string, array{string}>
     */
    public static function longChains(): array
    {
        $limit = ErrorRecovery::MAX_CHAIN;

        return [
            'additions' => ['<?php $t = ' . self::chain($limit + 1) . ';'],
            // A tall operand: what it stacks counts toward the chain over it.
            'a tall operand in parentheses' => ['<?php $t = 1 + (' . self::chain(4200) . ') + ' . self::chain(4000) . ';'],
            'a tall interpolation'          => ['<?php $t = "{$x[' . self::chain(4200) . ']}" . ' . self::chain(4000, '.') . ';'],
            'a tall closure'                => ['<?php $t = (function () { return ' . self::chain(4200) . '; }) . ' . self::chain(4000, '.') . ';'],
            'a tall variable variable'      => ['<?php $t = ${' . self::chain(4200) . '} . ' . self::chain(4000, '.') . ';'],
            'a tall attributed operand'     => ['<?php $t = (#[A] fn() => ' . self::chain(4200) . ') . ' . self::chain(4000, '.') . ';'],
            'a tall assignment as the element' => ['<?php $t = [$x = ' . self::chain(4200) . '] + ' . self::chain(4000) . ';'],
            // A tall first element; the operand after it, of each kind, must not hide it.
            'a leaf after a tall element'                      => ['<?php $t = [' . self::chain(4200) . ', 1] + ' . self::chain(4000) . ';'],
            'an operation after a tall element'                => ['<?php $t = [' . self::chain(4200) . ', $x + 1] + ' . self::chain(4000) . ';'],
            'parentheses after a tall element'                 => ['<?php $t = [' . self::chain(4200) . ', (1)] + ' . self::chain(4000) . ';'],
            'an operation on parentheses after a tall element' => ['<?php $t = [' . self::chain(4200) . ', (1) + 1] + ' . self::chain(4000) . ';'],
            'an interpolation after a tall element'            => ['<?php $t = [' . self::chain(4200) . ', "{$x}"] + ' . self::chain(4000) . ';'],
            'an attributed operand after a tall element'       => ['<?php $t = [' . self::chain(4200) . ', #[A] fn() => 1] + ' . self::chain(4000) . ';'],
            'a variable variable after a tall element'         => ['<?php $t = [' . self::chain(4200) . ', $$x] + ' . self::chain(4000) . ';'],
            'a reference to a call chain' => ['<?php $t = &$o' . str_repeat('->m()', $limit) . ';'],
            'a reference, then additions' => ['<?php $u = ($t = &$a) + ' . self::chain($limit - 1) . ';'],
            // The reference's own chain passes the limit at the call that holds a tall argument.
            'a tall argument in a reference' => ['<?php $t = &$o->m(' . self::chain($limit + 1) . ');'],
            // The loops outside parse() that stack operators.
            'the tail of a clone'      => ['<?php clone ($o)' . str_repeat('->m()', $limit + 1) . ';'],
            'the tail of a tall clone' => ['<?php clone ($o[' . self::chain(4200) . '])' . str_repeat('->m()', 4000) . ';'],
            'the class of a new'       => ['<?php new $a' . str_repeat('->b', $limit + 1) . ';'],
            'the class of a tall new'  => ['<?php new $a[' . self::chain(4200) . ']' . str_repeat('->b', 4000) . ';'],
        ];
    }

    #[DataProvider('longChains')]
    #[Test]
    public function aChainLongerThanTheLimitIsOneErrorNotACrash(string $source): void
    {
        $result = self::parse($source);
        $errors = $result->diagnostics->errors();

        self::assertCount(1, $result->diagnostics->all());
        self::assertSame(DiagnosticCode::NESTING_TOO_DEEP, $errors[0]->code);
        self::assertSame(self::MESSAGE, $errors[0]->message);
        self::assertInstanceOf(BlockNode::class, $result->ast);
    }

    #[Test]
    public function theErrorKeepsTheStatementAndSkipsTheRest(): void
    {
        $statement = '<?php $t = ' . self::chain(ErrorRecovery::MAX_CHAIN + 1);
        $result    = self::parse($statement . '; $u = 1;');

        self::assertSame(\strlen($statement), $result->diagnostics->errors()[0]->span->start->offset);
        self::assertInstanceOf(BlockNode::class, $result->ast);
        self::assertCount(1, $result->ast->statements());
    }

    private static function parse(string $source): ParseResult
    {
        return (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false));
    }

    /** `1 + 1 + …`: $operands operands joined by $operator. */
    private static function chain(int $operands, string $operator = '+'): string
    {
        return '1' . str_repeat(" {$operator} 1", $operands - 1);
    }
}
