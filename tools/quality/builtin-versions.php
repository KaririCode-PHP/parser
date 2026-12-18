<?php

declare(strict_types=1);

// Writes src/Core/Semantic/Symbol/BuiltinVersions.php: the global functions,
// class-likes and constants that php-src added or removed after PHP 8.4,
// by version, and the functions and constants it deprecates, by the first
// version that deprecates them (ADR-004 amendment). The source is the
// stubs (*.stub.php) of the php-src tags below; the internal symbols of
// Zend builds of the same versions, when given, add the few that C
// registers without a stub. The summary goes to standard error.
//
// Usage: php tools/quality/builtin-versions.php <php-src checkout> [<php 8.4> <php 8.5> <php 8.6>]
//            > src/Core/Semantic/Symbol/BuiltinVersions.php
//        <php 8.x> tools/quality/builtin-versions.php --dump   (what the given binaries run)

const TAGS = ['Php84' => 'php-8.4.28', 'Php85' => 'php-8.5.13', 'Php86' => 'php-8.6.0'];

/** Language constructs Zend registers as functions. */
const CONSTRUCTS = ['die' => true, 'exit' => true, 'clone' => true];

const KINDS = ['functions', 'classes', 'constants'];

if (($argv[1] ?? '') === '--dump') {
    echo json_encode(runtimeSymbols(), JSON_THROW_ON_ERROR), "\n";

    exit(0);
}

require __DIR__ . '/bootstrap.php';

use KaririCode\Parser\Core\Semantic\Symbol\BuiltinRegistry;

if ($argc !== 2 && $argc !== 5) {
    fwrite(STDERR, "Usage: php tools/quality/builtin-versions.php <php-src checkout> [<php 8.4> <php 8.5> <php 8.6>]\n");

    exit(2);
}

$checkout = $argv[1];
$binaries = $argc === 5 ? array_combine(array_keys(TAGS), \array_slice($argv, 2)) : [];
$present  = [];
$found    = [];

foreach (TAGS as $version => $tag) {
    [$present[$version], $extensions] = stubSymbols($checkout, $tag);

    if (isset($binaries[$version])) {
        $runtime = json_decode((string) shell_exec(escapeshellarg($binaries[$version]) . ' ' . escapeshellarg(__FILE__) . ' --dump'), true, flags: JSON_THROW_ON_ERROR);

        if (!str_starts_with($runtime['version'], substr($tag, 4, 3) . '.')) {
            throw new RuntimeException("{$binaries[$version]} runs PHP {$runtime['version']}, not {$tag}");
        }

        foreach (KINDS as $kind) {
            foreach ($runtime[$kind] as $key => $symbol) {
                $extension = strtolower($symbol['ext']);

                if (!isset($present[$version][$kind][$key]) && !isset(CONSTRUCTS[$key]) && (isset($extensions[$extension]) || \in_array($extension, ['core', 'zend opcache'], true))) {
                    $present[$version][$kind][$key] = $symbol;
                    $found[$kind][$key][]           = $tag;
                }
            }
        }
    }
}

$versions   = array_keys(TAGS);
$changed    = [];
$deprecated = [];

foreach (KINDS as $kind) {
    $keys = array_unique(array_merge(...array_map(static fn(string $v): array => array_keys($present[$v][$kind]), $versions)));
    sort($keys);

    foreach ($keys as $key) {
        $in      = array_map(static fn(string $v): bool => isset($present[$v][$kind][$key]), $versions);
        $added   = $in[0] ? null : $versions[(int) array_search(true, $in, true)];
        $removed = null;

        foreach ($versions as $i => $version) {
            if ($i > 0 && $in[$i - 1] && !$in[$i]) {
                $removed = $version;
            }
        }

        if ($added !== null || $removed !== null) {
            $changed[$kind][$key] = [$added, $removed, latest($present, $versions, $kind, $key)];
        }

        foreach ($versions as $version) {
            if (($present[$version][$kind][$key]['deprecated'] ?? false) === true) {
                $deprecated[$kind][$key] = [$version, latest($present, $versions, $kind, $key)];

                break;
            }
        }
    }
}

// A versioned name must be versioned in one kind only, and no curated name
// may be versioned: BuiltinRegistry relies on both.
foreach ($changed as $kind => $symbols) {
    foreach ($symbols as $key => [, , $symbol]) {
        if (BuiltinRegistry::kind($symbol['name']) !== null) {
            throw new RuntimeException("Curated built-in {$symbol['name']} changes after PHP 8.4");
        }

        foreach (KINDS as $other) {
            $otherKey = $other === 'constants' ? $symbol['name'] : strtolower($symbol['name']);

            foreach ($versions as $version) {
                if ($other !== $kind && isset($present[$version][$other][$otherKey])) {
                    throw new RuntimeException("{$symbol['name']} is a {$kind} that changes after PHP 8.4 and also one of the {$other}");
                }
            }
        }
    }
}

echo source($changed, $deprecated);

foreach ($found as $kind => $symbols) {
    fwrite(STDERR, \sprintf("%s without a stub: %d", $kind, \count($symbols)));

    foreach (array_intersect_key($symbols, $changed[$kind] ?? []) as $key => $tags) {
        fwrite(STDERR, \sprintf('; %s (%s) changes', $key, implode(', ', $tags)));
    }

    fwrite(STDERR, "\n");
}

foreach (KINDS as $kind) {
    $added = array_count_values(array_map(static fn(array $c): string => $c[0] === null ? 'none' : $c[0], $changed[$kind] ?? []));
    $gone  = \count(array_filter($changed[$kind] ?? [], static fn(array $c): bool => $c[1] !== null));
    fwrite(STDERR, \sprintf("%s: added in 8.5 %d, in 8.6 %d; removed %d; deprecated %d\n", $kind, $added['Php85'] ?? 0, $added['Php86'] ?? 0, $gone, \count($deprecated[$kind] ?? [])));
}

/**
 * The global functions, class-likes and constants that the stubs of a tag
 * declare, outside tests and the test extensions, and the extension
 * directories of the tag.
 *
 * @return array{array<string, array<string, array<string, mixed>>>, array<string, true>}
 */
function stubSymbols(string $checkout, string $tag): array
{
    $listing    = explode("\n", (string) shell_exec('git -C ' . escapeshellarg($checkout) . ' ls-tree -r --name-only ' . escapeshellarg($tag)));
    $symbols    = ['functions' => [], 'classes' => [], 'constants' => []];
    $extensions = [];

    foreach ($listing as $file) {
        if (preg_match('#\Aext/([^/]+)/#', $file, $m) === 1) {
            $extensions[strtolower($m[1])] = true;
        }

        if (!str_ends_with($file, '.stub.php') || preg_match('#/tests?/|\Aext/(zend_test|dl_test|skeleton)/#', $file) === 1) {
            continue;
        }

        $extension = preg_match('#\Aext/([^/]+)/#', $file, $m) === 1 ? $m[1] : \dirname($file);
        $code      = (string) shell_exec('git -C ' . escapeshellarg($checkout) . ' show ' . escapeshellarg($tag . ':' . $file));

        foreach (declarations($code) as [$kind, $name, $isDeprecated]) {
            $key                    = $kind === 'constants' ? $name : strtolower($name);
            $symbols[$kind][$key] = ['name' => $name, 'ext' => $extension, 'deprecated' => $isDeprecated];
        }
    }

    if ($symbols['functions'] === []) {
        throw new RuntimeException("No stubs at {$tag} in {$checkout}");
    }

    return [$symbols, $extensions];
}

/**
 * The top-level declarations of a stub: functions, class-likes and
 * constants, each with whether a #[\Deprecated] attribute or an
 * @deprecated tag precedes it.
 *
 * @return list<array{string, string, bool}>
 */
function declarations(string $code): array
{
    $tokens     = token_get_all($code);
    $count      = \count($tokens);
    $namespace  = '';
    $depth      = 0;
    $braced     = null;
    $deprecated = false;
    $found      = [];

    for ($i = 0; $i < $count; ++$i) {
        $token = $tokens[$i];

        if (!\is_array($token)) {
            $depth += $token === '{' ? 1 : ($token === '}' ? -1 : 0);

            if ($token === '}' && $braced !== null && $depth === $braced) {
                [$namespace, $braced] = ['', null];
            }

            continue;
        }

        if ($token[0] === T_CURLY_OPEN || $token[0] === T_DOLLAR_OPEN_CURLY_BRACES) {
            ++$depth;

            continue;
        }

        if ($depth !== ($braced === null ? 0 : $braced + 1)) {
            continue;
        }

        if ($token[0] === T_NAMESPACE) {
            $j         = next_significant($tokens, $i);
            $namespace = '';

            if (\is_array($tokens[$j]) && \in_array($tokens[$j][0], [T_STRING, T_NAME_QUALIFIED], true)) {
                $namespace = $tokens[$j][1];
                $j         = next_significant($tokens, $j);
            }

            if ($tokens[$j] === '{') {
                [$braced, $depth] = [$depth, $depth + 1];
            }

            $i = $j;

            continue;
        }

        if ($token[0] === T_DOC_COMMENT && str_contains($token[1], '@deprecated')) {
            $deprecated = true;
        }

        if ($token[0] === T_ATTRIBUTE) {
            [$text, $i] = attribute($tokens, $i);
            $deprecated = $deprecated || preg_match('/\A#\[\\\\?Deprecated\b/', $text) === 1;

            continue;
        }

        $kind = match ($token[0]) {
            T_FUNCTION                                 => 'functions',
            T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM      => 'classes',
            T_CONST                                    => 'constants',
            default                                    => null,
        };

        if ($kind === null) {
            continue;
        }

        $j = next_significant($tokens, $i);
        $j = $tokens[$j] === '&' ? next_significant($tokens, $j) : $j;

        if (\is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
            $found[]    = [$kind, ($namespace === '' ? '' : $namespace . '\\') . $tokens[$j][1], $deprecated];
            $deprecated = false;
            $i          = $j;
        }
    }

    return $found;
}

/** @param list<array{int, string, int}|string> $tokens */
function next_significant(array $tokens, int $i): int
{
    $count = \count($tokens);

    for (++$i; $i < $count; ++$i) {
        if (!\is_array($tokens[$i]) || !\in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            return $i;
        }
    }

    return $count;
}

/**
 * The text of the attribute group that opens at $i, and the index of its
 * closing bracket.
 *
 * @param list<array{int, string, int}|string> $tokens
 *
 * @return array{string, int}
 */
function attribute(array $tokens, int $i): array
{
    $text  = '#[';
    $level = 1;

    for ($j = $i + 1; $level > 0; ++$j) {
        $piece = \is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
        $level += $piece === '[' ? 1 : ($piece === ']' ? -1 : 0);
        $text .= $piece;
    }

    return [$text, $j - 1];
}

/**
 * The declaration of a symbol in the latest version that has it.
 *
 * @param array<string, array<string, array<string, array<string, mixed>>>> $present
 * @param list<string>                                                     $versions
 *
 * @return array<string, mixed>
 */
function latest(array $present, array $versions, string $kind, string $key): array
{
    foreach (array_reverse($versions) as $version) {
        if (isset($present[$version][$kind][$key])) {
            return $present[$version][$kind][$key];
        }
    }

    throw new LogicException("{$kind} {$key} is in no version");
}

/**
 * The internal functions, class-likes and constants of the running PHP,
 * keyed as the stubs are.
 *
 * @return array<string, mixed>
 */
function runtimeSymbols(): array
{
    $symbols = ['version' => PHP_VERSION, 'functions' => [], 'classes' => [], 'constants' => []];

    foreach (get_defined_functions()['internal'] as $function) {
        $reflection                                         = new ReflectionFunction($function);
        $symbols['functions'][strtolower($reflection->getName())] = ['name' => $reflection->getName(), 'ext' => (string) $reflection->getExtensionName(), 'deprecated' => $reflection->isDeprecated()];
    }

    foreach ([...get_declared_classes(), ...get_declared_interfaces(), ...get_declared_traits()] as $class) {
        $reflection = new ReflectionClass($class);

        if ($reflection->isInternal()) {
            $symbols['classes'][strtolower($class)] = ['name' => $class, 'ext' => (string) $reflection->getExtensionName(), 'deprecated' => false];
        }
    }

    foreach (get_defined_constants(true) as $extension => $constants) {
        if ($extension !== 'user') {
            foreach (array_keys($constants) as $constant) {
                $symbols['constants'][$constant] = ['name' => $constant, 'ext' => $extension, 'deprecated' => false];
            }
        }
    }

    return $symbols;
}

/**
 * The PHP source of BuiltinVersions.
 *
 * @param array<string, array<string, array{?string, ?string, array<string, mixed>}>> $changed
 * @param array<string, array<string, array{string, array<string, mixed>}>>          $deprecated
 */
function source(array $changed, array $deprecated): string
{
    $version = static fn(?string $v): string => $v === null ? 'null' : 'PhpVersion::' . $v;
    $lines   = static function (array $entries, callable $value): string {
        $out = '';

        foreach ($entries as $key => $entry) {
            $out .= '        ' . var_export((string) $key, true) . ' => ' . $value($entry) . ",\n";
        }

        return $out;
    };
    $pair  = static fn(array $c): string => '[' . $version($c[0]) . ', ' . $version($c[1]) . ']';
    $since = static fn(array $d): string => $version($d[0]);
    $tags  = implode(', ', TAGS);

    return <<<PHP
        <?php

        declare(strict_types=1);

        namespace KaririCode\\Parser\\Core\\Semantic\\Symbol;

        use KaririCode\\Parser\\Enum\\PhpVersion;

        /**
         * The built-ins whose existence differs among the target versions, and
         * the ones PHP deprecates: global functions, class-likes and constants
         * that php-src added or removed after PHP 8.4, each by the version that
         * added it and the version that removed it (null for neither), and the
         * functions and constants deprecated, each by the first target that
         * deprecates it (Php84 for one deprecated at or before 8.4). Generated by
         * tools/quality/builtin-versions.php from the stubs of php-src
         * {$tags} and the internal symbols of those Zend builds;
         * do not edit by hand.
         *
         * Preconditions: functions and class-likes are keyed in lower case and
         * without a leading backslash, constants as PHP declares them.
         *
         * Thread-safety: constant data.
         *
         * Side effects: none.
         *
         * Example:
         *
         *     [\$added, \$removed] = BuiltinVersions::FUNCTIONS['clamp']; // [PhpVersion::Php86, null]
         *
         * References: ADR-004 (amendment); docs/quality/php86-readiness.md.
         *
         * @internal
         */
        final class BuiltinVersions
        {
            /** @var array<string, array{?PhpVersion, ?PhpVersion}> functions by the versions that added and removed them */
            public const array FUNCTIONS = [
        {$lines($changed['functions'] ?? [], $pair)}    ];

            /** @var array<string, array{?PhpVersion, ?PhpVersion}> class-likes by the versions that added and removed them */
            public const array CLASSES = [
        {$lines($changed['classes'] ?? [], $pair)}    ];

            /** @var array<string, array{?PhpVersion, ?PhpVersion}> constants by the versions that added and removed them */
            public const array CONSTANTS = [
        {$lines($changed['constants'] ?? [], $pair)}    ];

            /** @var array<string, PhpVersion> functions by the first target that deprecates them */
            public const array DEPRECATED_FUNCTIONS = [
        {$lines($deprecated['functions'] ?? [], $since)}    ];

            /** @var array<string, PhpVersion> constants by the first target that deprecates them */
            public const array DEPRECATED_CONSTANTS = [
        {$lines($deprecated['constants'] ?? [], $since)}    ];
        }

        PHP;
}
