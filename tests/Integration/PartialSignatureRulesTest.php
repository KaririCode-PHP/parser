<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PartialSignatureRulesTest extends TestCase
{
    /** @return array<string, array{string, bool}> */
    public static function cases(): array
    {
        /** @var array<string, array{string, bool}> $cases */
        $cases = require __DIR__ . '/../Fixture/php86-signature-cases.php';

        return $cases;
    }

    #[DataProvider('cases')]
    #[Test]
    public function knownFunctionContracts(string $body, bool $warning): void
    {
        self::assertSame($warning, self::hasSignatureWarning($body), $body);
    }

    #[Test]
    public function unknownTargetsRemainConservative(): void
    {
        foreach ([
            '$g = unknown(?, ?);',
            '$f = function ($a) {}; $g = $f(?, ?);',
            'if ($x) { function f($a) {} } $g = f(?, ?);',
            'function f($a) {} namespace A; $g = f(?, ?);',
            'class C { static function f($a) {} } $c = C::class; $g = $c::f(?, ?);',
            // `new (C)` builds the class the constant C names, not class C.
            'class C { function f($a) {} } const C = "D"; $g = (new (C))->f(?, ?);',
        ] as $body) {
            self::assertFalse(self::hasSignatureWarning($body), $body);
        }
    }

    private static function hasSignatureWarning(string $body): bool
    {
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
        $result = $parser->parse('<?php ' . $body, new ParseConfig(targetVersion: PhpVersion::Php86));
        foreach ($result->diagnostics->all() as $diagnostic) {
            if ($diagnostic->code === DiagnosticCode::TYPE_MISMATCH && str_starts_with($diagnostic->message, 'Partial application of ')) {
                return true;
            }
        }

        return false;
    }
}
