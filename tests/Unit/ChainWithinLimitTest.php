<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Parser\Recovery\ErrorRecovery;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Sources at ErrorRecovery::MAX_CHAIN, and operands beside one another
 * that would pass it only if they added up, parse without a diagnostic
 * (ADR-012 amendment; ChainLimitTest holds the sources past it).
 */
final class ChainWithinLimitTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function chainsAtTheLimit(): array
    {
        $limit = ErrorRecovery::MAX_CHAIN;

        return [
            'additions'                   => ['<?php $t = ' . self::chain($limit) . ';'],
            'parentheses, then additions' => ['<?php $t = (1) + ' . self::chain($limit - 1) . ';'],
            'method calls'                => ['<?php $t = $o' . str_repeat('->m()', $limit - 1) . ';'],
            'a reference to a call chain' => ['<?php $t = &$o' . str_repeat('->m()', $limit - 1) . ';'],
            'a reference, then additions' => ['<?php $u = ($t = &$a) + ' . self::chain($limit - 2) . ';'],
            'the tail of a clone'         => ['<?php clone ($o)' . str_repeat('->m()', $limit) . ';'],
            'the class of a new'          => ['<?php new $a' . str_repeat('->b', $limit) . ';'],
            'a tall operand that fits'    => ['<?php $t = 1 + (' . self::chain(4200) . ') + ' . self::chain(3900) . ';'],
            'array elements'              => ['<?php $t = [' . self::chain(4200) . ', ' . self::chain(4200) . '];'],
            'arguments'                   => ['<?php f(' . self::chain(4200) . ', ' . self::chain(4200) . ');'],
            'statements of a closure'     => ['<?php $t = function () { $a = ' . self::chain(4200) . '; $b = ' . self::chain(4200) . '; };'],
            'statements'                  => ['<?php $a = ' . self::chain(4200) . '; $b = ' . self::chain(4200) . ';'],
        ];
    }

    #[DataProvider('chainsAtTheLimit')]
    #[Test]
    public function aChainAtTheLimitParses(string $source): void
    {
        $result = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false));

        self::assertSame([], $result->diagnostics->all());
    }

    /** `1 + 1 + …`: $operands operands joined by $operator. */
    private static function chain(int $operands, string $operator = '+'): string
    {
        return '1' . str_repeat(" {$operator} 1", $operands - 1);
    }
}
