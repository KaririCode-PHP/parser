<?php

declare(strict_types=1);

// Compares src/Core/Semantic/Inheritance/InternalClassData.php with what the
// running Zend build reports by reflection, for the version it is: every
// class-like of the extensions every build has, its flags, parent,
// interfaces and own methods (flags, required count, return type and
// whether it is tentative, parameters with send mode, type, variadic and
// the default Zend prints), properties and constants; and the order of
// all methods, inherited ones included, which is the order Zend checks
// them in (ReflectionClass::getMethods() walks the function table).
// Exits 1 on any difference.
//
// Usage: php8.x -n tools/quality/internal-classes-check.php

require __DIR__ . '/bootstrap.php';

use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Semantic\Inheritance\InternalClassData;
use KaririCode\Parser\Core\Semantic\Inheritance\InternalClasses;
use KaririCode\Parser\Core\Semantic\Inheritance\MethodShape;

const EXTENSIONS = ['core', 'date', 'hash', 'json', 'pcre', 'random', 'reflection', 'spl', 'standard', 'uri'];

$version = match (PHP_MAJOR_VERSION * 100 + PHP_MINOR_VERSION) {
    804 => PhpVersion::Php84,
    805 => PhpVersion::Php85,
    806 => PhpVersion::Php86,
    default => throw new RuntimeException('No data for PHP ' . PHP_VERSION),
};
$bit      = ['Php84' => 1, 'Php85' => 2, 'Php86' => 4][$version->name];
$internal = new InternalClasses($version);
$problems = [];
$checked  = 0;

foreach (InternalClassData::CLASSES as $key => $versions) {
    $json = null;

    foreach ($versions as $mask => $entry) {
        if (($mask & $bit) !== 0) {
            $json = $entry;
        }
    }

    if ($json === null) {
        if (class_exists($key, false) || interface_exists($key, false) || trait_exists($key, false)) {
            $problems[] = "{$key}: the build declares it, the data does not for this version";
        }

        continue;
    }

    /** @var array{string, int, ?string, list<string>, list<list<mixed>>, list<list<mixed>>, list<list<mixed>>} $data */
    $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

    if (!class_exists($data[0], false) && !interface_exists($data[0], false) && !trait_exists($data[0], false)) {
        $problems[] = "{$data[0]}: in the data, not in the build";

        continue;
    }

    ++$checked;
    $class    = new ReflectionClass($data[0]);
    $problems = [...$problems, ...compareClass(class: $class, data: $data, internal: $internal)];
}

foreach ([...get_declared_classes(), ...get_declared_interfaces(), ...get_declared_traits()] as $name) {
    $class = new ReflectionClass($name);

    if ($class->isInternal() && in_array(strtolower((string) $class->getExtensionName()), EXTENSIONS, true) && !isset(InternalClassData::CLASSES[strtolower($name)])) {
        $problems[] = "{$name}: the build declares it ({$class->getExtensionName()}), the data does not";
    }
}

foreach ($problems as $problem) {
    echo $problem, "\n";
}

echo PHP_VERSION, ": {$checked} class-likes checked, ", count($problems), " differences\n";

exit($problems === [] ? 0 : 1);

/**
 * @param array{string, int, ?string, list<string>, list<list<mixed>>, list<list<mixed>>, list<list<mixed>>} $data
 *
 * @return list<string>
 */
function compareClass(ReflectionClass $class, array $data, InternalClasses $internal): array
{
    $problems = [];
    $name     = $class->getName();
    $flags    = ($class->isInterface() ? 1 : 0) | ($class->isTrait() ? 2 : 0) | ($class->isEnum() ? 4 : 0) | ($class->isFinal() ? 8 : 0)
        | (($class->getModifiers() & ReflectionClass::IS_EXPLICIT_ABSTRACT) !== 0 ? 16 : 0) | ($class->isReadOnly() ? 32 : 0);
    $parent   = $class->getParentClass();

    $problems = [...$problems, ...differ("{$name} flags", $data[1], $flags)];
    $problems = [...$problems, ...differ("{$name} parent", $data[2], $parent === false ? null : $parent->getName())];

    $shape = $internal->find(strtolower($name));
    $all   = $class->getInterfaceNames();
    sort($all);
    $ours = $shape === null ? [] : $internal->interfacesOf($shape);
    sort($ours);
    $problems = [...$problems, ...differ("{$name} interfaces", $ours, $all)];

    // Reflection lists Closure::__invoke(), which Closure's handlers make
    // up; it is not in the function table, and no class extends Closure.
    $methods = array_values(array_filter($class->getMethods(), static fn(ReflectionMethod $m): bool => $name !== 'Closure' || $m->getName() !== '__invoke'));
    $own     = [];

    foreach ($methods as $method) {
        if ($method->getDeclaringClass()->getName() === $name) {
            $own[] = describeMethod($method);
        }
    }

    $problems = [...$problems, ...differ("{$name} methods", array_map(printedDefaults(...), $data[4]), $own)];

    $order = array_map(static fn(ReflectionMethod $m): string => $m->getDeclaringClass()->getName() . '::' . $m->getName(), $methods);
    $table = [];

    // Reflection leaves out the private methods of ancestors, which the
    // function table keeps.
    foreach ($shape?->methods ?? [] as $method) {
        if ($method->scope === $shape || !$method->is(MethodShape::PRIVATE)) {
            $table[] = $method->scope->name . '::' . $method->name;
        }
    }

    $problems = [...$problems, ...differ("{$name} method order", $table, $order)];

    $properties = [];

    foreach ($class->getProperties() as $property) {
        if ($property->getDeclaringClass()->getName() === $name) {
            $properties[] = [$property->getName(), propertyFlags($property), $property->hasType() ? normalise((string) $property->getType()) : null];
        }
    }

    $problems = [...$problems, ...differ("{$name} properties", $data[5], $properties)];

    $constants = [];

    foreach ($class->getReflectionConstants() as $constant) {
        if ($constant->getDeclaringClass()->getName() === $name && !$constant->isEnumCase()) {
            $constants[] = [$constant->getName(), ($constant->isFinal() ? 2 : 0) | visibilityOf($constant), $constant->hasType() ? normalise((string) $constant->getType()) : null];
        }
    }

    return [...$problems, ...differ("{$name} constants", $data[6], $constants)];
}

/** @return list<mixed> */
function describeMethod(ReflectionMethod $method): array
{
    $params = [];

    foreach ($method->getParameters() as $param) {
        $mode = !$param->isPassedByReference() ? 0 : ($param->canBePassedByValue() ? 2 : 1);
        $text = (string) $param;
        $default = preg_match('/ = (.*) \]\z/s', $text, $m) === 1 ? $m[1] : null;
        $params[] = [$param->getName(), $param->hasType() ? normalise((string) $param->getType()) : null, $mode, $param->isVariadic() ? 1 : 0, $default];
    }

    $tentative = $method->hasTentativeReturnType();
    $return    = $tentative ? $method->getTentativeReturnType() : $method->getReturnType();
    $flags     = ($method->isStatic() ? 1 : 0) | ($method->isFinal() ? 2 : 0) | ($method->isAbstract() ? 4 : 0) | visibilityOf($method) | ($method->returnsReference() ? 32 : 0);

    return [$method->getName(), $flags, $method->getNumberOfRequiredParameters(), $return === null ? null : normalise((string) $return), $tentative ? 1 : 0, $params];
}

function propertyFlags(ReflectionProperty $property): int
{
    return ($property->isStatic() ? 1 : 0) | ($property->isFinal() ? 2 : 0) | ($property->isAbstract() ? 4 : 0) | visibilityOf($property) | ($property->isReadOnly() ? 64 : 0);
}

function visibilityOf(ReflectionMethod|ReflectionProperty|ReflectionClassConstant $member): int
{
    return match (true) {
        $member->isPrivate()   => 8,
        $member->isProtected() => 16,
        default                => 0,
    };
}

/**
 * An optional parameter without a default in the arginfo prints as
 * `<default>`, in reflection as in Zend's messages.
 *
 * @param list<mixed> $method
 *
 * @return list<mixed>
 */
function printedDefaults(array $method): array
{
    foreach ($method[5] as $i => $param) {
        if ($i >= $method[2] && $param[3] === 0 && $param[4] === null) {
            $method[5][$i][4] = '<default>';
        }
    }

    return $method;
}

/** Reflection prints the `iterable` alias by its name; Zend's messages print what it stands for. */
function normalise(string $type): string
{
    return str_replace('iterable', 'Traversable|array', $type);
}

/** @return list<string> */
function differ(string $what, mixed $ours, mixed $zend): array
{
    if ($ours === $zend) {
        return [];
    }

    return ["{$what}: data " . json_encode($ours, JSON_UNESCAPED_SLASHES) . "\n    zend " . json_encode($zend, JSON_UNESCAPED_SLASHES)];
}
