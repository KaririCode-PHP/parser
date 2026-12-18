<?php

declare(strict_types=1);

// Conservative public API comparison against an independently installed release.
// Usage: php public-api.php snapshot /checkout > api.json
//        php public-api.php compare old.json new.json [major.json]
//        major.json, for a major release: {"moves": {old prefix: new prefix},
//        "renames": {old name: new name}, "breaks": [the issues it accepts,
//        each with its reason]}; the old snapshot is read through the moves
//        and renames, and only the listed breaks may remain (ADR-024).
//        php public-api.php self-test

function internal(Reflector $reflector): bool
{
    return preg_match('/@internal\b/', (string) $reflector->getDocComment()) === 1;
}

function signature(?ReflectionType $type): ?string
{
    if ($type === null) {
        return null;
    }
    if ($type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType) {
        $parts = array_map(signature(...), $type->getTypes());
        sort($parts);
        return ($type instanceof ReflectionUnionType ? 'union:' : 'intersection:') . implode(',', $parts);
    }
    return (string) $type;
}

function valueIdentity(mixed $value): string
{
    return base64_encode(serialize($value));
}

function snapshot(string $root): array
{
    require $root . '/vendor/autoload.php';
    $prefix = 'KaririCode\\Parser\\';
    $src = $root . '/src/';
    $result = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($src), -4));
        $class = new ReflectionClass($prefix . str_replace('/', '\\', $relative));
        if (!preg_match('/@api\b/', (string) $class->getDocComment())) {
            continue;
        }
        $parent = $class->getParentClass();
        $interfaces = $class->getInterfaceNames();
        sort($interfaces);
        $type = ['kind' => $class->isEnum() ? 'enum' : ($class->isInterface() ? 'interface' : ($class->isTrait() ? 'trait' : 'class')),
            'final' => $class->isFinal(), 'abstract' => $class->isAbstract(), 'readonly' => $class->isReadOnly(),
            'parent' => $parent ? $parent->getName() : null, 'interfaces' => $interfaces,
            'methods' => [], 'properties' => [], 'constants' => []];
        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (internal($method)) {
                continue;
            }
            $params = [];
            foreach ($method->getParameters() as $parameter) {
                $default = $parameter->isDefaultValueAvailable() ? valueIdentity($parameter->getDefaultValue()) : null;
                // ADR-019 expressly permits raising the default target.
                if ($parameter->getName() === 'targetVersion' && in_array($class->getShortName(), ['ParseConfig', 'SemanticContext'], true)) {
                    $default = 'target-policy';
                }
                $params[] = ['name' => $parameter->getName(), 'type' => signature($parameter->getType()),
                    'optional' => $parameter->isOptional(), 'variadic' => $parameter->isVariadic(),
                    'reference' => $parameter->isPassedByReference(), 'default' => $default];
            }
            $type['methods'][$method->getName()] = ['static' => $method->isStatic(), 'final' => $method->isFinal(),
                'abstract' => $method->isAbstract(), 'reference' => $method->returnsReference(),
                'return' => signature($method->getReturnType()), 'params' => $params];
        }
        foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if (internal($property)) {
                continue;
            }
            $type['properties'][$property->getName()] = ['type' => signature($property->getType()),
                'static' => $property->isStatic(), 'readonly' => $property->isReadOnly(),
                'privateSet' => $property->isPrivateSet(), 'protectedSet' => $property->isProtectedSet()];
        }
        foreach ($class->getReflectionConstants(ReflectionClassConstant::IS_PUBLIC) as $constant) {
            if (!internal($constant)) {
                $type['constants'][$constant->getName()] = ['type' => signature($constant->getType()),
                    'value' => valueIdentity($constant->getValue()), 'final' => $constant->isFinal()];
            }
        }
        $result[$class->getName()] = $type;
    }
    ksort($result);
    if ($result === []) {
        throw new RuntimeException('No stable API types found');
    }
    return $result;
}

/**
 * The old snapshot as the new major names it: each moved namespace prefix
 * and each renamed member, in keys and in signatures alike.
 */
function throughMajor(array $old, array $major): array
{
    $json = json_encode($old, JSON_THROW_ON_ERROR);
    $replace = [];

    foreach ($major['moves'] ?? [] as $from => $to) {
        $replace[json_encode($from, JSON_THROW_ON_ERROR)] = json_encode($to, JSON_THROW_ON_ERROR);
        $replace[substr(json_encode($from, JSON_THROW_ON_ERROR), 1, -1)] = substr(json_encode($to, JSON_THROW_ON_ERROR), 1, -1);
    }

    $old = json_decode(strtr($json, $replace), true, 512, JSON_THROW_ON_ERROR);
    $moves = $major['moves'] ?? [];
    // A default value is compared serialized: an object default names its
    // class, and its private properties carry it, so the moves apply there
    // too, with the lengths serialize() wrote for the old names.
    array_walk_recursive($old, static function (mixed &$value, int|string $key) use ($moves): void {
        if ($key !== 'default' || !is_string($value) || ($serialized = base64_decode($value, true)) === false) {
            return;
        }

        $moved = preg_replace_callback(
            '/(?<kind>[sO]):\\d+:"(?<text>[^"]*)"/',
            static function (array $token) use ($moves): string {
                $text = strtr($token['text'], $moves);

                return $token['kind'] . ':' . strlen($text) . ':"' . $text . '"';
            },
            $serialized,
        );
        $value = base64_encode((string) $moved);
    });

    foreach ($major['renames'] ?? [] as $from => $to) {
        [$type, $member] = explode('::', $from, 2);
        [, $renamed] = explode('::', $to, 2);

        foreach (['methods', 'properties', 'constants'] as $category) {
            if (isset($old[$type][$category][$member])) {
                $old[$type][$category][$renamed] = $old[$type][$category][$member];
                unset($old[$type][$category][$member]);
            }
        }
    }

    return $old;
}

function compare(array $old, array $new): array
{
    if ($old === [] || $new === []) {
        throw new RuntimeException('Empty API snapshot');
    }
    $issues = [];
    foreach ($old as $name => $type) {
        if (!isset($new[$name])) {
            $issues[] = "$name: stable type removed";
            continue;
        }
        $next = $new[$name];
        foreach (['kind', 'parent'] as $key) {
            if ($type[$key] !== $next[$key]) {
                $issues[] = "$name: $key changed";
            }
        }
        foreach (['final', 'abstract', 'readonly'] as $key) {
            if (!$type[$key] && $next[$key]) {
                $issues[] = "$name: became $key";
            }
        }
        if (array_diff($type['interfaces'], $next['interfaces'])) {
            $issues[] = "$name: interface removed";
        }
        foreach (['methods', 'properties', 'constants'] as $category) {
            foreach ($type[$category] as $member => $contract) {
                $current = $next[$category][$member] ?? null;
                if ($current === null) {
                    $issues[] = "$name::$member: $category removed";
                    continue;
                }
                if ($category === 'methods') {
                    $before = $contract['params'];
                    $after = $current['params'];
                    unset($contract['params'], $current['params']);
                    $compatible = array_slice($after, 0, count($before)) === $before;
                    if (($type['kind'] === 'interface' || $contract['abstract']) && count($after) !== count($before)) {
                        $compatible = false;
                    }
                    foreach (array_slice($after, count($before)) as $parameter) {
                        $compatible = $compatible && $parameter['optional'];
                    }
                    if (!$compatible) {
                        $issues[] = "$name::$member: parameter contract changed";
                    }
                }
                if ($contract !== $current) {
                    $issues[] = "$name::$member: $category contract changed";
                }
            }
        }
        if ($type['kind'] === 'interface' || $type['abstract']) {
            foreach (array_diff_key($next['methods'], $type['methods']) as $member => $method) {
                if ($type['kind'] === 'interface' || $method['abstract']) {
                    $issues[] = "$name::$member: new implementation obligation";
                }
            }
        }
    }
    return $issues;
}

function selfTest(): void
{
    $parameter = ['name' => 'source', 'type' => 'string', 'optional' => false];
    $method = ['return' => 'int', 'abstract' => false, 'params' => [$parameter]];
    $type = ['kind' => 'class', 'parent' => null, 'final' => false, 'abstract' => false,
        'readonly' => false, 'interfaces' => [], 'methods' => ['parse' => $method],
        'properties' => [], 'constants' => []];
    $old = ['Parser' => $type];
    $new = $old;
    $new['Parser']['methods']['parse']['params'][] = ['name' => 'config', 'optional' => true];
    if (compare($old, $new) !== []) {
        throw new RuntimeException('Optional trailing argument falsely rejected');
    }
    $new = $old;
    $new['Parser']['methods']['parse']['params'][0]['name'] = 'input';
    if (count(compare($old, $new)) !== 1) {
        throw new RuntimeException('Named argument regression not detected');
    }
    $new = $old;
    unset($new['Parser']['methods']['parse']);
    if (count(compare($old, $new)) !== 1) {
        throw new RuntimeException('Removed method not detected');
    }
    $old['Parser']['kind'] = 'interface';
    $new = $old;
    $new['Parser']['methods']['added'] = $method;
    if (count(compare($old, $new)) !== 1) {
        throw new RuntimeException('Interface obligation not detected');
    }
    $new = $old;
    $new['Parser']['methods']['parse']['params'][] = ['name' => 'config', 'optional' => true];
    if (count(compare($old, $new)) !== 1) {
        throw new RuntimeException('Interface signature extension not detected');
    }
    echo "Public API self-test passed\n";
}

switch ($argv[1] ?? '') {
    case 'snapshot':
        echo json_encode(snapshot($argv[2]), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
        break;
    case 'compare':
        $old = json_decode(file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR);
        $new = json_decode(file_get_contents($argv[3]), true, 512, JSON_THROW_ON_ERROR);
        $major = isset($argv[4]) ? json_decode(file_get_contents($argv[4]), true, 512, JSON_THROW_ON_ERROR) : [];
        $issues = compare($major === [] ? $old : throughMajor($old, $major), $new);
        $accepted = array_keys($major['breaks'] ?? []);
        $unexpected = array_values(array_diff($issues, $accepted));
        $stale = array_values(array_diff($accepted, $issues));
        echo json_encode(['previous_types' => count($old), 'current_types' => count($new), 'accepted_breaks' => array_values(array_intersect($issues, $accepted)), 'review_required' => $unexpected, 'listed_but_absent' => $stale], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
        exit($unexpected === [] && $stale === [] ? 0 : 1);
    case 'self-test':
        selfTest();
        break;
    default:
        exit(2);
}
