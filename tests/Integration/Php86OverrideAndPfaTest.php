<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class Php86OverrideAndPfaTest extends TestCase
{
    /** @return array<string, array{string, bool}> */
    public static function overrideCases(): array
    {
        return [
            'missing class' => ['class C { #[\Override] const X = 1; }', false],
            'missing enum' => ['enum E { #[\Override] case A; }', false],
            'missing interface' => ['interface I { #[\Override] const X = 1; }', false],
            'protected parent' => ['class P { protected const X = 1; } class C extends P { #[\Override] public const X = 2; }', true],
            'private parent' => ['class P { private const X = 1; } class C extends P { #[\Override] public const X = 2; }', false],
            'transitive interface' => ['interface I { const X = 1; } interface J extends I {} class C implements J { #[\Override] const X = 2; }', true],
            'closed missing parent' => ['class P {} class C extends P { #[\Override] const X = 2; }', false],
            'enum interface' => ['interface I { const A = 1; } enum E implements I { #[\Override] case A; }', true],
            'unknown external' => ['class C extends External { #[\Override] const X = 2; }', true],
            'namespace local attribute' => ['namespace App; class C { #[Override] const X = 1; }', true],
            'imported attribute' => ['namespace App; use \Override as O; class C { #[O] const X = 1; }', false],
            'case sensitive constants' => ['class P { const x = 1; } class C extends P { #[\Override] const X = 2; }', false],
            'trait deferred' => ['trait T { #[\Override] const X = 1; }', true],
        ];
    }

    #[DataProvider('overrideCases')]
    #[Test]
    public function overrideContracts(string $body, bool $accepted): void
    {
        $result = self::parser()->parse('<?php ' . $body, new ParseConfig(targetVersion: PhpVersion::Php86));
        self::assertSame($accepted, !$result->hasErrors(), $body);
    }

    /**
     * zend_inheritance_check_override() on a constant: the class that holds
     * it, a trait's using class, and the constant (php-src 8.6.0
     * attributes/override/constants). An anonymous class is named up to the
     * NUL byte of zend_generate_anon_class_name(), as the other override
     * messages name it; Zend prints its file and line after it.
     *
     * @return array<string, array{string, string}>
     */
    public static function overrideMessages(): array
    {
        return [
            'a class' => ['class Demo { #[\Override] public const C = 1; }', 'Demo::C'],
            'an interface in a namespace' => ['namespace A\B; interface IFace { #[\Override] const I = 1; }', 'A\B\IFace::I'],
            'an enum case' => ['enum Demo { #[\Override] case C; }', 'Demo::C'],
            'a private parent constant' => ['class Base { private const C = 1; } class Child extends Base { #[\Override] public const C = 2; }', 'Child::C'],
            'a trait constant names the using class' => ['trait DemoTrait { #[\Override] public const T = 1; } class UsesTrait { use DemoTrait; }', 'UsesTrait::T'],
            'an anonymous class' => ['new class () { #[\Override] public const C = 1; };', 'class@anonymous::C'],
            'an anonymous class names its parent as resolved' => ['namespace N; use N\Base as B; class Base {} new class extends B { #[\Override] const C = 1; };', 'N\Base@anonymous::C'],
            'an anonymous class names its first interface' => ['interface I {} interface J {} new class implements I, J { #[\Override] const C = 1; };', 'I@anonymous::C'],
        ];
    }

    #[DataProvider('overrideMessages')]
    #[Test]
    public function overrideMessagesAreZends(string $body, string $constant): void
    {
        $result = self::parser()->parse('<?php ' . $body, new ParseConfig(targetVersion: PhpVersion::Php86));

        self::assertSame(["{$constant} has #[\\Override] attribute, but no matching parent constant exists"], array_map(static fn($error): string => $error->message, $result->diagnostics->errors()));
    }

    /** @return array<string, array{string, bool}> */
    public static function lintCases(): array
    {
        /** @var array<string, array{string, bool}> $cases */
        $cases = require __DIR__ . '/../Fixture/php86-lint-cases.php';

        return $cases;
    }

    #[DataProvider('lintCases')]
    #[Test]
    public function parserMatchesExpectedCompileTimeAcceptance(string $body, bool $accepted): void
    {
        $result = self::parser()->parse('<?php ' . $body, new ParseConfig(targetVersion: PhpVersion::Php86));
        self::assertSame($accepted, !$result->hasErrors(), $body);
    }

    #[DataProvider('lintCases')]
    #[Test]
    public function zend86Differential(string $body, bool $accepted): void
    {
        if (PHP_VERSION_ID < 80600 || PHP_VERSION_ID >= 80700) {
            self::markTestSkipped('Requires Zend PHP 8.6.');
        }

        $source = '<?php ' . $body;
        $path = tempnam(sys_get_temp_dir(), 'zend86-');
        self::assertNotFalse($path);
        try {
            self::assertSame(strlen($source), file_put_contents($path, $source));
            $output = [];
            $status = -1;
            exec(escapeshellarg(PHP_BINARY) . ' -n -l ' . escapeshellarg($path) . ' 2>&1', $output, $status);
            self::assertContains($status, [0, 255], implode("\n", $output));
            self::assertSame($accepted, $status === 0, $body . ': ' . implode("\n", $output));
            $result = self::parser()->parse($source, new ParseConfig(targetVersion: PhpVersion::Php86));
            self::assertSame($status === 0, !$result->hasErrors(), $body);
        } finally {
            unlink($path);
        }
    }

    /** @return array<string, array{string, bool}> */
    public static function compositionCases(): array
    {
        /** @var array<string, array{string, bool}> $cases */
        $cases = require __DIR__ . '/../Fixture/php86-composition-cases.php';

        return $cases;
    }

    #[DataProvider('compositionCases')]
    #[Test]
    public function closedCompositionContracts(string $body, bool $accepted): void
    {
        $result = self::parser()->parse('<?php ' . $body, new ParseConfig(targetVersion: PhpVersion::Php86));
        self::assertSame($accepted, !$result->hasErrors(), $body);
    }

    private static function parser(): PhpParser
    {
        return new PhpParser(new NameBinder(), new PhpTypeChecker());
    }
}
