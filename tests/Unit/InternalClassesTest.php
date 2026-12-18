<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Semantic\Inheritance\ClassShape;
use KaririCode\Parser\Core\Semantic\Inheritance\InternalClasses;
use KaririCode\Parser\Core\Semantic\Inheritance\MethodShape;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── Internal classes (ADR-018) ───────────────────────────────────────
//
// The class-likes of the extensions every PHP build has, from the stubs
// and arginfo of php-src 8.4.28, 8.5.13 and 8.6.0, linked as Zend
// registers them. The installed PHP must report the same by reflection
// (tools/quality/internal-classes-check.php).

final class InternalClassesTest extends TestCase
{
    #[Test]
    public function theInstalledZendReportsTheSameClasses(): void
    {
        $output = [];
        \exec(\escapeshellarg(PHP_BINARY) . ' -n -d memory_limit=512M ' . \escapeshellarg(__DIR__ . '/../../tools/quality/internal-classes-check.php') . ' 2>&1', $output, $status);

        self::assertSame(0, $status, \implode("\n", $output));
        self::assertStringContainsString(' 0 differences', (string) \end($output));
    }

    #[Test]
    public function anInheritingClassTakesTheParentTableAfterItsOwnMethods(): void
    {
        $class = (new InternalClasses(PhpVersion::Php86))->find('runtimeexception');

        self::assertNotNull($class);
        self::assertSame('RuntimeException', $class->name);
        self::assertSame('Exception', $class->parent?->name);
        self::assertSame(['__clone', '__construct', '__wakeup', 'getmessage', 'getcode', 'getfile', 'getline', 'gettrace', 'getprevious', 'gettraceasstring', '__tostring'], \array_keys($class->methods));
        self::assertSame('Exception', $class->methods['getmessage']->scope->name);
        self::assertTrue($class->methods['getmessage']->is(MethodShape::FINAL));
        self::assertTrue($class->methods['__clone']->is(MethodShape::PRIVATE));
        self::assertSame(['throwable', 'stringable'], \array_keys($class->interfaces));
    }

    #[Test]
    public function anImplementationLearnsTheInterfaceMethodAsItsPrototype(): void
    {
        $class = (new InternalClasses(PhpVersion::Php86))->find('arrayiterator');

        self::assertNotNull($class);
        self::assertSame('Iterator', $class->methods['current']->prototype?->scope->name);
        self::assertNull($class->methods['__construct']->prototype);
        self::assertTrue($class->methods['current']->tentative);
        self::assertSame('mixed', $class->methods['current']->returnType?->toString());
        self::assertSame(['seekableiterator', 'iterator', 'traversable', 'arrayaccess', 'serializable', 'countable'], \array_keys($class->interfaces));
    }

    #[Test]
    public function anAbstractClassKeepsTheInterfaceMethodsItLacks(): void
    {
        $class = (new InternalClasses(PhpVersion::Php86))->find('filteriterator');

        self::assertNotNull($class);
        self::assertTrue($class->is(ClassShape::ABSTRACT));
        self::assertTrue($class->methods['accept']->is(MethodShape::ABSTRACT));
        self::assertSame('IteratorIterator', $class->methods['current']->scope->name);
    }

    #[Test]
    public function eachVersionHasItsOwnSignatures(): void
    {
        self::assertArrayNotHasKey('seek', (new InternalClasses(PhpVersion::Php84))->find('php_user_filter')->methods ?? []);
        self::assertArrayNotHasKey('seek', (new InternalClasses(PhpVersion::Php85))->find('php_user_filter')->methods ?? []);
        self::assertArrayHasKey('seek', (new InternalClasses(PhpVersion::Php86))->find('php_user_filter')->methods ?? []);
        self::assertSame('PHP_INT_MAX', (new InternalClasses(PhpVersion::Php84))->find('datetimezone')?->methods['gettransitions']->params[1]->printedDefault());
        self::assertSame('2147483647', (new InternalClasses(PhpVersion::Php85))->find('datetimezone')?->methods['gettransitions']->params[1]->printedDefault());
        self::assertNull((new InternalClasses(PhpVersion::Php84))->find('uri\\rfc3986\\uri'));
        self::assertNotNull((new InternalClasses(PhpVersion::Php85))->find('uri\\rfc3986\\uri'));
    }

    #[Test]
    public function onlyTheExtensionsEveryBuildHasAreKnown(): void
    {
        $classes = new InternalClasses(PhpVersion::Php86);

        self::assertNull($classes->find('pdo'));
        self::assertNull($classes->find('sessionhandler'));
        self::assertNull($classes->find('domdocument'));
        self::assertNotNull($classes->find('reflectionclass'));
        self::assertSame($classes->find('exception'), $classes->find('exception'));
    }

    #[Test]
    public function anEnumImplementsTheEnumInterfaces(): void
    {
        $enum = (new InternalClasses(PhpVersion::Php84))->find('roundingmode');

        self::assertNotNull($enum);
        self::assertTrue($enum->is(ClassShape::ENUM));
        self::assertFalse($enum->is(ClassShape::FINAL));
        self::assertSame(['unitenum'], \array_keys($enum->interfaces));
        self::assertSame(['cases'], \array_keys($enum->methods));
    }

    #[Test]
    public function anOptionalParameterWithoutDefaultPrintsAsZendPrintsIt(): void
    {
        $method = (new InternalClasses(PhpVersion::Php86))->find('reflectionproperty')?->methods['setvalue'];

        self::assertNotNull($method);
        self::assertSame(1, $method->required);
        self::assertSame('<default>', $method->params[1]->printedDefault());
    }
}
