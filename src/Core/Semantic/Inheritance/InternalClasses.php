<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic\Inheritance;

use KaririCode\Parser\Enum\PhpVersion;

/**
 * The internal class-likes of a target version, linked as Zend registers
 * them: the own methods in stub order, then the parent's table, then the
 * methods of the interfaces the class names that it lacks, each override
 * remembering the method it overrides as its prototype; the interfaces
 * of the parent and of each named interface join the class's own.
 * Only the extensions every PHP build has are known (InternalClassData);
 * a class of any other extension is unknown, as it is to a build without
 * that extension.
 *
 * Preconditions: names are looked up in lower case, without a leading
 * backslash.
 * Thread-safety: not thread-safe; decodes each class once and keeps it
 * (the classes it builds are never changed after). PhpTypeChecker keeps
 * one instance per target version for the trees it checks.
 * Side effects: none.
 * Example: (new InternalClasses(PhpVersion::Php86))->find('arrayiterator')
 * References: ADR-018; Zend/zend_API.c, zend_register_internal_class_ex(),
 * zend_class_implements(); Zend/zend_inheritance.c,
 * zend_do_inheritance_ex(), do_interface_implementation() (php-src 8.4–8.6).
 *
 * @internal
 */
final class InternalClasses
{
    /** The bit of each version in InternalClassData. */
    private const array BITS = ['Php84' => 1, 'Php85' => 2, 'Php86' => 4];

    /** @var array<string, ClassShape|false> */
    private array $classes = [];

    public function __construct(private readonly PhpVersion $version) {}

    public function find(string $key): ?ClassShape
    {
        if (!isset($this->classes[$key])) {
            $this->classes[$key] = $this->load($key) ?? false;
        }

        $class = $this->classes[$key];

        return $class === false ? null : $class;
    }

    /** @return list<string> the names of every interface $class implements */
    public function interfacesOf(ClassShape $class): array
    {
        return array_values(array_map(static fn(ClassShape $interface): string => $interface->name, $class->interfaces));
    }

    /** The JSON entry of $key for the target version, if it declares the class. */
    private function entry(string $key): ?string
    {
        $bit = self::BITS[$this->version->name];

        foreach (InternalClassData::CLASSES[$key] ?? [] as $mask => $entry) {
            if (($mask & $bit) !== 0) {
                return $entry;
            }
        }

        return null;
    }

    private function load(string $key): ?ClassShape
    {
        $json = $this->entry($key);

        if ($json === null) {
            return null;
        }

        /** @var array{string, int, ?string, list<string>, list<array{string, int, int, ?string, int, list<array{string, ?string, int, int, ?string}>}>, list<array{string, int, ?string}>, list<array{string, int, ?string}>} $data json_decode() returns mixed; tools/quality/internal-classes.php writes InternalClassData in this shape (E-077). */
        $data  = json_decode(json: $json, associative: true, flags: JSON_THROW_ON_ERROR);
        $class = new ClassShape(name: $data[0], flags: $data[1], parentName: $data[2], interfaceNames: $data[3]);

        // The class answers lookups of itself while it links, as Zend's
        // tables hold a class before its interfaces are done.
        $this->classes[$key] = $class;

        foreach ($data[4] as $method) {
            $class->methods[strtolower($method[0])] = self::method(data: $method, scope: $class);
        }

        foreach ($data[5] as [$name, $flags, $type]) {
            $class->properties[$name] = new MemberShape(name: $name, scope: $class, flags: $flags, type: $type === null ? null : TypeShape::parse($type));
        }

        foreach ($data[6] as [$name, $flags, $type]) {
            $class->constants[$name] = new MemberShape(name: $name, scope: $class, flags: $flags, type: $type === null ? null : TypeShape::parse($type));
        }

        $this->inherit($class);

        return $class;
    }

    /** @param array{string, int, int, ?string, int, list<array{string, ?string, int, int, ?string}>} $data */
    private static function method(array $data, ClassShape $scope): MethodShape
    {
        [$name, $flags, $required, $return, $tentative, $params] = $data;
        $shapes = [];

        foreach ($params as [$param, $type, $mode, $variadic, $default]) {
            $shapes[] = new ParamShape(name: $param, type: $type === null ? null : TypeShape::parse($type), mode: $mode, variadic: $variadic === 1, default: $default);
        }

        return new MethodShape(
            name: $name,
            scope: $scope,
            flags: $flags,
            params: $shapes,
            required: $required,
            returnType: $return === null ? null : TypeShape::parse($return),
            tentative: $tentative === 1,
        );
    }

    private function inherit(ClassShape $class): void
    {
        $parent = $class->parentName === null ? null : $this->find(strtolower($class->parentName));

        if ($parent !== null) {
            $class->parent = $parent;
            $class->interfaces = $parent->interfaces;
            self::inheritMethods(class: $class, from: $parent);
            $class->properties += $parent->properties;
            $class->constants += $parent->constants;
        }

        foreach ($class->interfaceNames as $name) {
            $interface = $this->find(strtolower($name));

            if ($interface === null) {
                continue;
            }

            $class->interfaces[$interface->key()] = $interface;
            $class->interfaces += $interface->interfaces;
            self::inheritMethods(class: $class, from: $interface);
            $class->constants += $interface->constants;
        }
    }

    /** do_inherit_method(): overrides keep their place and learn their prototype; the rest is appended. */
    private static function inheritMethods(ClassShape $class, ClassShape $from): void
    {
        foreach ($from->methods as $key => $method) {
            $own = $class->methods[$key] ?? null;

            if ($own === null) {
                $class->methods[$key] = $method;

                continue;
            }

            $prototype = $own === $method || $class->is(ClassShape::INTERFACE) ? null : $method->overridePrototype();

            if ($prototype !== null) {
                $class->methods[$key] = $own->withPrototype($prototype);
            }
        }
    }
}
