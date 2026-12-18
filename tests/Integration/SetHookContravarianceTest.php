<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── Set-hook parameter types against the PHP 8.4 compiler ────────────
//
// Each decision was taken from `php -l` (PHP 8.4.28): "Type of parameter
// ... must be compatible with property type" or no error. Rule 9812 is
// conservative: a class type it cannot relate without the hierarchy is
// accepted, as `php -l` does at compile time.

final class SetHookContravarianceTest extends TestCase
{
    /** @return array<string, array{string, bool}> */
    public static function cases(): array
    {
        return [
            'nullable property, non-null parameter' => ['public ?int $x { set(int $v) { $this->x = $v; } }', true],
            'non-null property, nullable parameter' => ['public int $x { set(?int $v) { $this->x = (int) $v; } }', false],
            'array property, iterable parameter'    => ['public array $x { set(iterable $v) { $this->x = [...$v]; } }', false],
            'iterable property, array parameter'    => ['public iterable $x { set(array $v) { $this->x = $v; } }', true],
            'true property, bool parameter'         => ['public true $x { set(bool $v) { $this->x = true; } }', false],
            'false property, bool parameter'        => ['public false $x { set(bool $v) { $this->x = false; } }', false],
            'bool property, true parameter'         => ['public bool $x { set(true $v) { $this->x = $v; } }', true],
            'union property, one member parameter'  => ['public int|string $x { set(int $v) { $this->x = $v; } }', true],
            'mixed parameter'                       => ['public int $x { set(mixed $v) { $this->x = (int) $v; } }', false],
            'float property, int parameter'         => ['public float $x { set(int $v) { $this->x = $v; } }', true],
            'same nullable type'                    => ['public ?string $x { set(?string $v) { $this->x = $v; } }', false],
            'class member in the parameter'         => ['public string $x { set(Stringable|string $v) { $this->x = (string) $v; } }', false],
            'unrelated classes'                     => ['public Foo $x { set(Bar $v) { $this->x = $v; } }', false],
        ];
    }

    #[DataProvider('cases')]
    #[Test]
    public function theDecisionIsTheCompilers(string $property, bool $incompatible): void
    {
        $diagnostics = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse("<?php class A { {$property} }")->diagnostics->all();
        $codes       = array_map(static fn(Diagnostic $diagnostic): int => $diagnostic->code, $diagnostics);

        self::assertSame($incompatible ? [DiagnosticCode::SET_PARAM_NOT_CONTRAVARIANT] : [], $codes);
    }
}
