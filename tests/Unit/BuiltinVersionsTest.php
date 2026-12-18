<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\SymbolKind;
use KaririCode\Parser\Core\Semantic\Symbol\BuiltinRegistry;
use KaririCode\Parser\Core\Semantic\Symbol\BuiltinVersions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ADR-004 amendment: the built-ins php-src added or removed after PHP 8.4
// follow the target, whatever PHP runs the analysis.

final class BuiltinVersionsTest extends TestCase
{
    /**
     * A built-in that changed after PHP 8.4, and whether PHP 8.4, 8.5 and
     * 8.6 have it.
     *
     * @return array<string, array{string, bool, bool, bool}>
     */
    public static function changedBuiltins(): array
    {
        return [
            'a function added in 8.5'                 => ['array_first', false, true, true],
            'a function added in 8.6'                 => ['\CLAMP', false, false, true],
            'a function of an extension seldom built' => ['snmp_init_mib', false, false, true],
            'a function in a namespace'               => ['Uri\WhatWg\url_percent_encode', false, false, true],
            'a class added in 8.5'                    => ['\Uri\Rfc3986\Uri', false, true, true],
            'an attribute added in 8.5'               => ['NoDiscard', false, true, true],
            'a class added in 8.6'                    => ['time\duration', false, false, true],
            'an enum added in 8.6'                    => ['SortDirection', false, false, true],
            'a constant added in 8.5'                 => ['PHP_BUILD_DATE', false, true, true],
            'a constant C registers without a stub'   => ['IMAGETYPE_SVG', false, true, true],
            'a constant added in 8.6'                 => ['ARRAY_FILTER_USE_VALUE', false, false, true],
            'a constant removed in 8.5'               => ['OPENSSL_ALGO_DSS1', true, false, false],
        ];
    }

    #[DataProvider('changedBuiltins')]
    #[Test]
    public function theTargetDecidesTheBuiltinsThatChangedAfterPhp84(string $name, bool $php84, bool $php85, bool $php86): void
    {
        foreach ([[PhpVersion::Php84, $php84], [PhpVersion::Php85, $php85], [PhpVersion::Php86, $php86]] as [$target, $expected]) {
            $registry = new BuiltinRegistry($target);

            self::assertSame($expected, $registry->has($name), $target->name);
            self::assertSame($expected, $registry->has($name, includeRuntime: false), $target->name . ', no runtime');
            self::assertSame($expected, $registry->hasStrict($name), $target->name . ', strict');
            self::assertSame($expected, $registry->hasStrict($name, includeRuntime: false), $target->name . ', strict, no runtime');
        }
    }

    #[Test]
    public function eachKindIsAskedOnItsOwn(): void
    {
        $php84 = new BuiltinRegistry(PhpVersion::Php84);
        $php85 = new BuiltinRegistry(PhpVersion::Php85);
        $php86 = new BuiltinRegistry(PhpVersion::Php86);

        self::assertTrue($php86->hasOfKind('clamp', SymbolKind::Function_, includeRuntime: false));
        self::assertFalse($php85->hasOfKind('clamp', SymbolKind::Function_));
        self::assertFalse($php86->hasOfKind('clamp', SymbolKind::Class_));
        self::assertTrue($php86->hasOfKind('\Io\Poll\Handle', SymbolKind::Interface_, includeRuntime: false));
        self::assertFalse($php85->hasOfKind('Io\Poll\Handle', SymbolKind::Interface_));
        self::assertTrue($php86->hasOfKind('SortDirection', SymbolKind::Enum_, includeRuntime: false));
        self::assertTrue($php86->hasOfKind('Time\Duration', SymbolKind::Trait_, includeRuntime: false), 'class-like kinds share one namespace');
        self::assertTrue($php86->hasOfKind('ARRAY_FILTER_USE_VALUE', SymbolKind::Constant, includeRuntime: false));
        self::assertFalse($php85->hasOfKind('ARRAY_FILTER_USE_VALUE', SymbolKind::Constant));
        self::assertFalse($php86->hasOfKind('array_filter_use_value', SymbolKind::Constant), 'constants keep their case');
        self::assertTrue($php84->hasOfKind('OPENSSL_ALGO_DSS1', SymbolKind::Constant, includeRuntime: false));
        self::assertFalse($php85->hasOfKind('OPENSSL_ALGO_DSS1', SymbolKind::Constant));
    }

    #[Test]
    public function theOtherBuiltinsAnswerAsWithoutATarget(): void
    {
        $registry = new BuiltinRegistry(PhpVersion::Php84);

        self::assertTrue($registry->has('strlen', includeRuntime: false));
        self::assertTrue($registry->has('assert'));
        self::assertFalse($registry->has('assert', includeRuntime: false));
        self::assertTrue($registry->hasOfKind('assert', SymbolKind::Function_));
        self::assertTrue($registry->hasOfKind('ReflectionNamedType', SymbolKind::Class_));
        self::assertTrue($registry->hasOfKind('E_USER_DEPRECATED', SymbolKind::Constant));
        self::assertFalse($registry->has('kariricode_parser_no_such_function'));
        self::assertFalse($registry->hasOfKind('Vendor\Never\Loaded', SymbolKind::Class_));
    }

    #[Test]
    public function withoutATargetTheRunningPhpDecides(): void
    {
        $registry = new BuiltinRegistry();

        self::assertSame(self::internalFunction('clamp'), $registry->has('clamp'));
        self::assertSame(self::internalFunction('array_first'), $registry->hasOfKind('array_first', SymbolKind::Function_));
        self::assertSame(self::internalConstant('PHP_BUILD_DATE'), $registry->hasStrict('PHP_BUILD_DATE'));
        self::assertFalse($registry->has('snmp_init_mib', includeRuntime: false));
    }

    #[Test]
    public function deprecatedSinceNamesTheFirstTargetThatDeprecates(): void
    {
        self::assertSame(PhpVersion::Php86, BuiltinRegistry::deprecatedSince('\IS_DOUBLE', SymbolKind::Function_));
        self::assertSame(PhpVersion::Php85, BuiltinRegistry::deprecatedSince('curl_close', SymbolKind::Function_));
        self::assertSame(PhpVersion::Php84, BuiltinRegistry::deprecatedSince('utf8_encode', SymbolKind::Function_), 'deprecated in 8.2');
        self::assertNull(BuiltinRegistry::deprecatedSince('strlen', SymbolKind::Function_));
        self::assertSame(PhpVersion::Php84, BuiltinRegistry::deprecatedSince('E_STRICT', SymbolKind::Constant));
        self::assertSame(PhpVersion::Php85, BuiltinRegistry::deprecatedSince('DATE_RFC7231', SymbolKind::Constant));
        self::assertSame(PhpVersion::Php86, BuiltinRegistry::deprecatedSince('\SORT_LOCALE_STRING', SymbolKind::Constant));
        self::assertNull(BuiltinRegistry::deprecatedSince('e_strict', SymbolKind::Constant), 'constants keep their case');
        self::assertNull(BuiltinRegistry::deprecatedSince('utf8_encode', SymbolKind::Constant));
        self::assertNull(BuiltinRegistry::deprecatedSince('utf8_encode', SymbolKind::Class_));
    }

    #[Test]
    public function noCuratedBuiltinChangesAfterPhp84(): void
    {
        foreach ([BuiltinVersions::FUNCTIONS, BuiltinVersions::CLASSES, BuiltinVersions::CONSTANTS] as $changed) {
            foreach (array_keys($changed) as $name) {
                self::assertNull(BuiltinRegistry::kind($name), $name);
            }
        }
    }

    #[Test]
    public function theRunningPhpHasWhatItsVersionHasAndNothingElse(): void
    {
        $target = match (PHP_MAJOR_VERSION * 100 + PHP_MINOR_VERSION) {
            804     => PhpVersion::Php84,
            805     => PhpVersion::Php85,
            806     => PhpVersion::Php86,
            default => null,
        };

        if ($target === null) {
            self::markTestSkipped('BuiltinVersions covers PHP 8.4 to 8.6');
        }

        $registry = new BuiltinRegistry($target);
        $missing  = [];

        foreach (array_keys(BuiltinVersions::FUNCTIONS) as $name) {
            if (!$registry->hasOfKind($name, SymbolKind::Function_, includeRuntime: false) && self::internalFunction($name)) {
                $missing[] = $name;
            }
        }

        foreach (array_keys(BuiltinVersions::CLASSES) as $name) {
            if (!$registry->hasOfKind($name, SymbolKind::Class_, includeRuntime: false) && self::internalClassLike($name)) {
                $missing[] = $name;
            }
        }

        foreach (array_keys(BuiltinVersions::CONSTANTS) as $name) {
            if (!$registry->hasOfKind($name, SymbolKind::Constant, includeRuntime: false) && self::internalConstant($name)) {
                $missing[] = $name;
            }
        }

        self::assertSame([], $missing, 'the running PHP has them, its version should not');
        self::assertSame($target !== PhpVersion::Php84, self::internalFunction('array_first'));
        self::assertSame($target === PhpVersion::Php86, self::internalFunction('clamp'));
    }

    private static function internalFunction(string $name): bool
    {
        return \function_exists($name) && (new \ReflectionFunction($name))->isInternal();
    }

    private static function internalClassLike(string $name): bool
    {
        $exists = class_exists($name, false) || interface_exists($name, false) || trait_exists($name, false) || enum_exists($name, false);

        return $exists && (new \ReflectionClass($name))->isInternal();
    }

    private static function internalConstant(string $name): bool
    {
        foreach (get_defined_constants(true) as $extension => $constants) {
            if ($extension !== 'user' && \array_key_exists($name, $constants)) {
                return true;
            }
        }

        return false;
    }
}
