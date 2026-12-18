<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Enum\SymbolKind;
use KaririCode\Parser\Core\Semantic\Symbol\BuiltinRegistry;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ADR-004: curated Tier-1 list (portable) + runtime reflection (internal
// symbols of the running PHP only).

final class BuiltinRegistryTest extends TestCase
{
    #[Test]
    public function lookupNeedsNoExplicitRegistration(): void
    {
        self::assertTrue((new BuiltinRegistry())->has('strlen'));
        self::assertTrue((new BuiltinRegistry())->has('\strlen'));
    }

    #[Test]
    public function curatedListVersusRuntimeReflection(): void
    {
        self::assertFalse((new BuiltinRegistry())->has('assert', includeRuntime: false));
        self::assertTrue((new BuiltinRegistry())->has('assert'));
        self::assertTrue((new BuiltinRegistry())->has('T_STRING'));
        self::assertTrue((new BuiltinRegistry())->has('DOMDocument'));
    }

    #[Test]
    public function userSymbolsNeverCount(): void
    {
        self::assertFalse((new BuiltinRegistry())->has(self::class));
        self::assertFalse((new BuiltinRegistry())->has('kariricode_parser_no_such_function'));
    }

    #[Test]
    public function lookupsNeverRunTheAutoloader(): void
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

    #[Test]
    public function constantsTheApplicationDefinesNeverCount(): void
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

    #[Test]
    public function kindNamesTheCuratedTier(): void
    {
        self::assertSame(SymbolKind::Function_, BuiltinRegistry::kind('\\STRLEN'));
        self::assertSame(SymbolKind::Class_, BuiltinRegistry::kind('ArrayObject'));
        self::assertSame(SymbolKind::Constant, BuiltinRegistry::kind('php_eol'));
        self::assertNull(BuiltinRegistry::kind('assert'));
    }
}
