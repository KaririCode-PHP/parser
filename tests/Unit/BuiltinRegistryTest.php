<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Enum\SymbolKind;
use KaririCode\Parser\Core\Semantic\Symbol\BuiltinRegistry;
use PHPUnit\Framework\TestCase;

// ADR-004: curated Tier-1 list (portable) + runtime reflection (internal
// symbols of the running PHP only).

final class BuiltinRegistryTest extends TestCase
{
    public function testLookupNeedsNoExplicitRegistration(): void
    {
        self::assertTrue((new BuiltinRegistry())->has('strlen'));
        self::assertTrue((new BuiltinRegistry())->has('\strlen'));
    }

    public function testCuratedListVersusRuntimeReflection(): void
    {
        self::assertFalse((new BuiltinRegistry())->has('assert', includeRuntime: false));
        self::assertTrue((new BuiltinRegistry())->has('assert'));
        self::assertTrue((new BuiltinRegistry())->has('T_STRING'));
        self::assertTrue((new BuiltinRegistry())->has('DOMDocument'));
    }

    public function testUserSymbolsNeverCount(): void
    {
        self::assertFalse((new BuiltinRegistry())->has(self::class));
        self::assertFalse((new BuiltinRegistry())->has('kariricode_parser_no_such_function'));
    }

    public function testLookupsNeverRunTheAutoloader(): void
    {
        $asked  = [];
        $loader = static function (string $class) use (&$asked): void {
            $asked[] = $class;
        };
        spl_autoload_register($loader);

        try {
            self::assertFalse((new BuiltinRegistry())->has('Vendor\\Never\\Loaded'));
        } finally {
            spl_autoload_unregister($loader);
        }

        self::assertSame([], $asked);
    }

    public function testConstantsTheApplicationDefinesNeverCount(): void
    {
        if (!\defined('KARIRICODE_PARSER_TEST_CONSTANT')) {
            \define('KARIRICODE_PARSER_TEST_CONSTANT', 1);
        }

        $registry = new BuiltinRegistry();

        self::assertFalse($registry->has('KARIRICODE_PARSER_TEST_CONSTANT'));
        self::assertTrue($registry->has('E_USER_DEPRECATED'));
        self::assertTrue($registry->has('PHP_EOL', includeRuntime: false));
        self::assertNull(BuiltinRegistry::kind('KARIRICODE_PARSER_TEST_CONSTANT'));
    }

    public function testKindNamesTheCuratedTier(): void
    {
        self::assertSame(SymbolKind::Function_, BuiltinRegistry::kind('\\STRLEN'));
        self::assertSame(SymbolKind::Class_, BuiltinRegistry::kind('ArrayObject'));
        self::assertSame(SymbolKind::Constant, BuiltinRegistry::kind('php_eol'));
        self::assertNull(BuiltinRegistry::kind('assert'));
    }
}
