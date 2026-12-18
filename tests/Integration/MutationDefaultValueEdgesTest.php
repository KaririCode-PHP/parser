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
 * What the default values of an inheritance message cannot show as Zend
 * does. The rest is checked against Zend in tests/Fixture/inheritance-cases.php.
 */
final class MutationDefaultValueEdgesTest extends TestCase
{
    #[Test]
    public function theMagicConstantsOfThePathPrintAsExpressions(): void
    {
        // Zend folds __DIR__ and __FILE__ to the path of the file it compiles,
        // which a parse of source text does not know.
        $source = '<?php class A { function f($a = __DIR__, $b = __FILE__) {} } class B extends A { function f() {} }';
        $errors = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse($source, new ParseConfig(targetVersion: PhpVersion::Php84))->diagnostics->errors();

        self::assertSame('Declaration of B::f() must be compatible with A::f($a = <expression>, $b = <expression>)', $errors[0]->message);
    }
}
