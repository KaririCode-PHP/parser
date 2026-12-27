<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Conformance;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── Public API surface (ADR-019) ─────────────────────────────────────
//
// Every type of the package says in its docblock whether it is stable
// (@api, under the compatibility promise), public but experimental
// (@experimental) or internal (@internal). A stable type's public methods
// and properties take and return stable types only, so that the promise
// holds for what they expose.

final class ApiSurfaceTest extends TestCase
{
    private const string NAMESPACE = 'KaririCode\\Parser\\';

    /**
     * Optional parameters of an internal type on the stable surface, each
     * with why it stays.
     */
    private const array INTERNAL_PARAMETERS = [
        'KaririCode\\Parser\\Core\\Lexer\\PhpLexer::tokens($comments)' => 'the comment buffer the parser passes (ADR-015); optional',
    ];

    #[Test]
    public function everyTypeDeclaresItsTier(): void
    {
        $tiers = [];

        foreach (self::types() as $type) {
            $tier = self::tier($type->getDocComment());
            self::assertNotNull($tier, $type->getName() . ': one of @api, @experimental or @internal');
            $tiers[$tier] = ($tiers[$tier] ?? 0) + 1;
        }

        ksort($tiers);
        self::assertSame(['api', 'experimental', 'internal'], array_keys($tiers));
    }

    #[Test]
    public function theStableSurfaceExposesOnlyStableTypes(): void
    {
        $leaks = [];

        foreach (self::types() as $type) {
            if (self::tier($type->getDocComment()) !== 'api') {
                continue;
            }

            foreach (self::exposed($type) as $where => $name) {
                if (!str_starts_with($name, self::NAMESPACE) || isset(self::INTERNAL_PARAMETERS[$where])) {
                    continue;
                }

                $leak = self::typeLeak($where, $name);
                if ($leak !== null) {
                    $leaks[] = $leak;
                }
            }

            $parent = $type->getParentClass();

            if ($parent !== false && str_starts_with($parent->getName(), self::NAMESPACE) && self::tier($parent->getDocComment()) !== 'api') {
                $leaks[] = $type->getName() . ' extends ' . $parent->getName();
            }
        }

        self::assertSame([], $leaks);
    }

    private static function typeLeak(string $where, string $name): ?string
    {
        if (!class_exists($name) && !interface_exists($name) && !enum_exists($name)) {
            return "$where: $name, unknown";
        }

        return self::tier((new \ReflectionClass($name))->getDocComment()) !== 'api' ? "$where: $name" : null;
    }

    #[Test]
    public function theEntryPointsAreStable(): void
    {
        foreach (['Core\\Parser\\PhpParser', 'ValueObject\\ParseConfig', 'ValueObject\\ParseResult', 'Core\\Diagnostic\\DiagnosticBag', 'Core\\Semantic\\NameBinder', 'Core\\Semantic\\PhpTypeChecker', 'Core\\Visitor\\NodeTraverser', 'Core\\Visitor\\PrettyPrinter', 'Core\\AST\\Node', 'Integration\\LspDiagnosticBridge'] as $name) {
            $class = self::NAMESPACE . $name;
            self::assertTrue(class_exists($class), $name);
            self::assertSame('api', self::tier((new \ReflectionClass($class))->getDocComment()), $name);
        }
    }

    /** @return \Generator<int, \ReflectionClass<object>> every class, interface, trait and enum of src */
    private static function types(): \Generator
    {
        $root  = \dirname(__DIR__, 2) . '/src/';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                /** @var class-string $name */
                $name = self::NAMESPACE . str_replace('/', '\\', substr($file->getPathname(), \strlen($root), -4));

                yield new \ReflectionClass($name);
            }
        }
    }

    /** The one tier a type's docblock declares, or null. */
    private static function tier(string|false $docComment): ?string
    {
        $count = preg_match_all('/^\s*\*\s*@(api|experimental|internal)\b/m', (string) $docComment, $matches);

        return $count === 1 ? $matches[1][0] : null;
    }

    /**
     * The classes the public methods and properties $type declares take
     * and return, but methods tagged @internal.
     *
     * @param \ReflectionClass<object> $type
     *
     * @return \Generator<string, string> where => class name
     */
    private static function exposed(\ReflectionClass $type): \Generator
    {
        foreach ($type->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() !== $type->getName() || str_contains((string) $method->getDocComment(), '@internal')) {
                continue;
            }

            $where = $type->getName() . '::' . $method->getName();

            foreach ($method->getParameters() as $parameter) {
                foreach (self::classes($parameter->getType()) as $name) {
                    yield "$where(\${$parameter->getName()})" => $name;
                }
            }

            foreach (self::classes($method->getReturnType()) as $name) {
                yield "$where()" => $name;
            }
        }

        yield from self::exposedProperties($type);
    }

    /**
     * @param \ReflectionClass<object> $type
     *
     * @return \Generator<string, string>
     */
    private static function exposedProperties(\ReflectionClass $type): \Generator
    {
        foreach ($type->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->getDeclaringClass()->getName() === $type->getName()) {
                foreach (self::classes($property->getType()) as $name) {
                    yield $type->getName() . '::$' . $property->getName() => $name;
                }
            }
        }
    }

    /** @return list<string> the class names of $type, through unions and intersections */
    private static function classes(?\ReflectionType $type): array
    {
        if ($type instanceof \ReflectionNamedType) {
            return $type->isBuiltin() || \in_array(needle: strtolower($type->getName()), haystack: ['self', 'static', 'parent'], strict: true) ? [] : [$type->getName()];
        }

        if ($type instanceof \ReflectionUnionType || $type instanceof \ReflectionIntersectionType) {
            return array_merge([], ...array_map(self::classes(...), $type->getTypes()));
        }

        return [];
    }
}
