<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Where the variance rules of a version decide whether a class links while
 * it compiles. The verdicts of Zend are in tests/Fixture/inheritance-cases.php.
 */
final class MutationVarianceEdgesTest extends TestCase
{
    #[Test]
    public function aSetHookOfCallableWaitsForRunTimeFromPhp85(): void
    {
        // From PHP 8.5 a Closure satisfies callable, so an unknown class
        // against it needs the class: A waits for run time, and B with it.
        // PHP 8.4 has no such rule: the set hook of A is an error as A
        // compiles, which Zend 8.4 reports before it reaches B.
        $source = '<?php class A { public Foo $p { set(callable $v) {} } final function f() {} } class B extends A { function f() {} }';
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());

        $messages = static fn(PhpVersion $version): array => array_map(
            static fn($diagnostic): string => $diagnostic->message,
            $parser->parse($source, new ParseConfig(targetVersion: $version))->diagnostics->errors(),
        );

        self::assertSame(['Type of parameter $v of hook A::$p::set must be compatible with property type'], $messages(PhpVersion::Php84));
        self::assertSame([], $messages(PhpVersion::Php85));
        self::assertSame([], $messages(PhpVersion::Php86));
    }
}
