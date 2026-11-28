<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Semantic\Symbol\BuiltinRegistry;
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
}
