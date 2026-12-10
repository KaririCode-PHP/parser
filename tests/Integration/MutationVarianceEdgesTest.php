<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Semantic\NameBinder;
use KaririCode\Parser\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\TestCase;

/**
 * Where the variance rules of a version decide whether a class links while
 * it compiles. The verdicts of Zend are in tests/Fixtures/inheritance-cases.php.
 */
final class MutationVarianceEdgesTest extends TestCase
{
    public function testASetHookOfCallableWaitsForRunTimeFromPhp85(): void
    {
        // From PHP 8.5 a Closure satisfies callable, so an unknown class
        // against it needs the class: A waits for run time, and B with it.
        // PHP 8.4 has no such rule: A links (Zend 8.4 then reports the
        // set hook itself, a check this pass does not make yet).
        $source = '<?php class A { public Foo $p { set(callable $v) {} } final function f() {} } class B extends A { function f() {} }';
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());

        $messages = static fn(PhpVersion $version): array => array_map(
            static fn($diagnostic): string => $diagnostic->message,
            $parser->parse($source, new ParseConfig(targetVersion: $version))->diagnostics->errors(),
        );

        self::assertContains('Cannot override final method A::f()', $messages(PhpVersion::Php84));
        self::assertSame([], $messages(PhpVersion::Php85));
        self::assertSame([], $messages(PhpVersion::Php86));
    }
}
