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
        $this->assertTrue(BuiltinRegistry::has('strlen'));
        $this->assertTrue(BuiltinRegistry::has('\strlen'));
    }

    public function testCuratedListVersusRuntimeReflection(): void
    {
        $this->assertFalse(BuiltinRegistry::has('assert', includeRuntime: false));
        $this->assertTrue(BuiltinRegistry::has('assert'));
        $this->assertTrue(BuiltinRegistry::has('T_STRING'));
        $this->assertTrue(BuiltinRegistry::has('DOMDocument'));
    }

    public function testUserSymbolsNeverCount(): void
    {
        $this->assertFalse(BuiltinRegistry::has(self::class));
        $this->assertFalse(BuiltinRegistry::has('kariricode_parser_no_such_function'));
    }
}
