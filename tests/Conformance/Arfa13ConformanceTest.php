<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Conformance;

use KaririCode\Parser\Diagnostic\DiagnosticCode;
use PHPUnit\Framework\TestCase;

// ── ARFA 1.3 / Spec V4.0 Conformance — errata E-001 … E-012 ──────────
//
// Each erratum is checked mechanically against src/ so that the
// compliance matrix in SPEC-003 is a test result, not a claim.

final class Arfa13ConformanceTest extends TestCase
{
    /** @var array<string, string>|null path → source */
    private static ?array $sources = null;

    /** @return array<string, string> */
    private static function sources(): array
    {
        if (self::$sources === null) {
            self::$sources = [];
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__, 2) . '/src'));

            foreach ($it as $file) {
                if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                    self::$sources[$file->getPathname()] = (string) file_get_contents($file->getPathname());
                }
            }

            ksort(self::$sources);
        }

        return self::$sources;
    }

    /** @param list<string> $violations */
    private function assertNone(array $violations, string $rule): void
    {
        self::assertSame([], $violations, "{$rule} violated in:\n" . implode("\n", $violations));
    }

    public function testE001NoJsonSerialize(): void
    {
        self::assertNone(array_keys(array_filter(self::sources(), static fn(string $s): bool => (bool) preg_match('/function\s+jsonSerialize\s*\(/', $s))), 'E-001');
    }

    public function testE002NoPropertyHooksOnReadonlyClasses(): void
    {
        self::assertNone(array_keys(array_filter(self::sources(), static fn(string $s): bool => str_contains($s, 'readonly class')
            && (bool) preg_match('/\$\w+\s*(=[^;{]*)?\{\s*(final\s+)?&?(get|set)\b/', $s))), 'E-002');
    }

    public function testE003BackedEnumsAreJustified(): void
    {
        self::assertNone(array_keys(array_filter(self::sources(), static fn(string $s): bool => (bool) preg_match('/^enum\s+\w+\s*:\s*(string|int)\b/m', $s)
            && !str_contains($s, 'E-003'))), 'E-003');
    }

    public function testE004NoToArrayOrFromArray(): void
    {
        self::assertNone(array_keys(array_filter(self::sources(), static fn(string $s): bool => (bool) preg_match('/function\s+(toArray|fromArray)\s*\(/', $s))), 'E-004');
    }

    public function testE006ConcreteClassesAreFinal(): void
    {
        $extended = [];
        foreach (self::sources() as $s) {
            preg_match_all('/\bextends\s+\\\\?([\w\\\\]+)/', $s, $m);
            foreach ($m[1] as $parent) {
                $extended[substr((string) strrchr('\\' . $parent, '\\'), 1)] = true;
            }
        }

        $violations = [];
        foreach (self::sources() as $path => $s) {
            if (preg_match('/^(?:readonly\s+)?class\s+(\w+)/m', $s, $m) === 1 && !isset($extended[$m[1]])) {
                $violations[] = $path; // non-final, non-abstract leaf class
            }
        }

        self::assertNone($violations, 'E-006');
    }

    public function testE008SectionMarkersAre72Characters(): void
    {
        $violations = [];
        foreach (self::sources() as $path => $s) {
            foreach (explode("\n", $s) as $i => $line) {
                $t = trim($line);
                if (str_starts_with($t, '// ──') && str_ends_with($t, '─') && mb_strlen($t) !== 72) {
                    $violations[] = sprintf('%s:%d (%d chars)', $path, $i + 1, mb_strlen($t));
                }
            }
        }

        self::assertNone($violations, 'E-008');
    }

    public function testE009ConformanceLevelDeclaredInComposer(): void
    {
        $composer = json_decode((string) file_get_contents(\dirname(__DIR__, 2) . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);

        self::assertIsArray($composer);
        $extra = $composer['extra'] ?? null;
        self::assertIsArray($extra);
        $kariricode = $extra['kariricode'] ?? null;
        self::assertIsArray($kariricode, 'extra.kariricode (Spec V4.3.3 §29.3 G4, E-044)');
        $arfa = $kariricode['arfa'] ?? null;
        self::assertIsArray($arfa);
        self::assertSame('1.3', $arfa['version'] ?? null);
        self::assertContains($arfa['level'] ?? null, [1, 2], 'ARFA 1.3 defines levels 1 and 2 only (E-009)');
    }

    public function testE010OneClassLikePerFile(): void
    {
        self::assertNone(array_keys(array_filter(self::sources(), static fn(string $s): bool => preg_match_all(
            '/^(?:(?:final|abstract|readonly)\s+)*(?:class|interface|trait|enum)\s+\w+/m',
            $s,
        ) !== 1)), 'E-010');
    }

    public function testE011ExceptionsUseSemanticFactories(): void
    {
        $violations = [];
        foreach (self::sources() as $path => $s) {
            $inExceptionDir = str_contains($path, '/src/Exception/');
            $isConcrete     = preg_match('/^final class \w+/m', $s) === 1;
            if ($inExceptionDir && $isConcrete && !str_contains($s, 'public static function')) {
                $violations[] = "{$path}: no static factory";
            }
            if (!$inExceptionDir && preg_match('/throw\s+new\s+/', $s) === 1) {
                $violations[] = "{$path}: throw-site construction";
            }
        }

        self::assertNone($violations, 'E-011');
    }

    public function testE012StrictTypesEverywhere(): void
    {
        self::assertNone(array_keys(array_filter(self::sources(), static fn(string $s): bool => !str_starts_with($s, "<?php\n\ndeclare(strict_types=1);"))), 'E-012');
    }

    public function testNoInterfaceSuffix(): void
    {
        self::assertNone(array_keys(array_filter(self::sources(), static fn(string $s): bool => (bool) preg_match('/^interface\s+\w+Interface\b/m', $s))), 'V4.0 naming');
    }

    public function testValueObjectsAreFinalReadonly(): void
    {
        self::assertNone(array_keys(array_filter(self::sources(), static fn(string $s): bool => str_contains($s, 'namespace KaririCode\\Parser\\ValueObject;')
            && preg_match('/^final readonly class\s+\w+/m', $s) !== 1)), 'V4.0 value objects');
    }

    public function testNoRedundantReadonlyInsideReadonlyClasses(): void
    {
        self::assertNone(array_keys(array_filter(self::sources(), static fn(string $s): bool => str_contains($s, 'readonly class')
            && (bool) preg_match('/(public|private|protected)\s+readonly\s+/', $s))), 'V4.0 double readonly');
    }

    public function testNoPackageAuthorLicenseTags(): void
    {
        self::assertNone(array_keys(array_filter(self::sources(), static fn(string $s): bool => (bool) preg_match('/@(package|author|license)\b/', $s))), 'V4.0 docblocks');
    }

    public function testErrorCodeRangesAreDistinct(): void
    {
        $codes = DiagnosticCode::all();

        self::assertCount(\count($codes), array_unique($codes));
    }

    public function testAllCodesInParserRange(): void
    {
        foreach (DiagnosticCode::all() as $code) {
            self::assertGreaterThanOrEqual(9500, $code);
            self::assertLessThanOrEqual(9999, $code);
        }
    }
}
