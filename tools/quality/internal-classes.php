<?php

declare(strict_types=1);

// Writes src/Core/Semantic/Inheritance/InternalClassData.php: the classes,
// interfaces, traits and enums of the extensions every PHP build has
// (Core, date, hash, json, pcre, random, Reflection, SPL, standard and,
// from 8.5, uri), as their stubs (*.stub.php) declare them at the php-src
// tags below, with the default values Zend prints from their arginfo
// headers (*_arginfo.h). Zend links a user class to an internal parent at
// compile time with these signatures (ADR-018). Each class is one JSON
// string per run of identical versions; the summary goes to standard
// error. tools/quality/internal-classes-check.php compares the data with
// the reflection of the Zend builds.
//
// Usage: php tools/quality/internal-classes.php <php-src checkout> > src/Core/Semantic/Inheritance/InternalClassData.php

require __DIR__ . '/bootstrap.php';

use KaririCode\Parser\Core\AST\Decl;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\Inheritance\TypeShape;
use KaririCode\Parser\ValueObject\ParseConfig;

/** The tags, each with the bit that marks it in the data. */
const TAGS = ['php-8.4.28' => 1, 'php-8.5.13' => 2, 'php-8.6.0' => 4];

/** The stubs of the extensions every build has. */
const STUBS = '#\A(Zend|main|ext/(date|hash|json|pcre|random|reflection|spl|standard|uri))/(?!.*/tests?/)[^/]+(/[^/]+)*\.stub\.php\z#';

if ($argc !== 2) {
    fwrite(STDERR, "Usage: php tools/quality/internal-classes.php <php-src checkout>\n");

    exit(2);
}

$checkout = $argv[1];
$parser   = new PhpParser();
$classes  = [];

foreach (TAGS as $tag => $bit) {
    $listing = explode("\n", (string) shell_exec('git -C ' . escapeshellarg($checkout) . ' ls-tree -r --name-only ' . escapeshellarg($tag)));
    $count   = 0;

    foreach ($listing as $file) {
        if (preg_match(STUBS, $file) !== 1) {
            continue;
        }

        $code   = show($checkout, $tag, $file);
        $code   = (string) preg_replace('/\bfunction (exit|die|clone)\(/', 'function construct_$1(', $code);
        $result = $parser->parse($code, new ParseConfig(bind: false, typeCheck: false));

        if ($result->ast === null || $result->hasErrors()) {
            throw new RuntimeException("{$tag}:{$file} does not parse");
        }

        $arginfo = arginfo(show($checkout, $tag, substr($file, 0, -9) . '_arginfo.h'));

        foreach (classes(nodes: $result->ast->children(), namespace: '', code: $code) as [$name, $node, $namespace]) {
            $classes[strtolower($name)][$bit] = json_encode(describe(node: $node, name: $name, context: [$namespace, $code, $arginfo]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            ++$count;
        }
    }

    fwrite(STDERR, "{$tag}: {$count} class-likes\n");
}

ksort($classes);
echo source($classes);

function show(string $checkout, string $tag, string $file): string
{
    $code = shell_exec('git -C ' . escapeshellarg($checkout) . ' show ' . escapeshellarg($tag . ':' . $file) . ' 2>/dev/null');

    if (!is_string($code) || $code === '') {
        throw new RuntimeException("{$tag}:{$file} is missing");
    }

    return $code;
}

/**
 * The class-likes of a stub, each with its namespaced name and namespace.
 *
 * @param list<Node> $nodes
 *
 * @return Generator<int, array{string, Decl\ClassNode|Decl\InterfaceNode|Decl\TraitNode|Decl\EnumNode, string}>
 */
function classes(array $nodes, string $namespace, string $code): Generator
{
    foreach ($nodes as $node) {
        if ($node instanceof Decl\NamespaceNode) {
            $namespace = (string) $node->name();

            if ($node->statements() !== []) {
                yield from classes(nodes: $node->statements(), namespace: $namespace, code: $code);
                $namespace = '';
            }
        } elseif ($node instanceof Decl\ClassNode || $node instanceof Decl\InterfaceNode || $node instanceof Decl\TraitNode || $node instanceof Decl\EnumNode) {
            yield [qualify(name: $node->name(), namespace: $namespace), $node, $namespace];
        }
    }
}

function qualify(string $name, string $namespace): string
{
    if (str_starts_with($name, '\\')) {
        return substr($name, 1);
    }

    return $namespace === '' ? $name : $namespace . '\\' . $name;
}

/**
 * The parameters of each arginfo block: name, send mode and default, and
 * whether its return type is tentative; aliases resolved.
 *
 * @return array<string, array{tentative: bool, required: int, params: list<array{string, int, ?string}>}>
 */
function arginfo(string $header): array
{
    $blocks  = [];
    $aliases = [];
    $current = null;

    foreach (explode("\n", $header) as $line) {
        $line = trim($line);

        if (preg_match('/\A#define (arginfo_\w+) (arginfo_\w+)\z/', $line, $m) === 1) {
            $aliases[$m[1]] = $m[2];
        } elseif (preg_match('/\AZEND_BEGIN_ARG_(\w+)\((.*)\)\z/', $line, $m) === 1) {
            $arguments = arguments($m[2]);
            $current   = $arguments[0];
            $required  = str_starts_with($m[1], 'INFO_EX') ? $arguments[3] : $arguments[2];
            $blocks[$current] = ['tentative' => str_contains($m[1], 'TENTATIVE'), 'required' => (int) $required, 'params' => []];
        } elseif ($current !== null && preg_match('/\AZEND_ARG_(\w+)\((.*)\)\z/', $line, $m) === 1) {
            $arguments = arguments($m[2]);
            $mode      = match ($arguments[0]) {
                '0'                    => 0,
                '1', 'ZEND_SEND_BY_REF' => 1,
                'ZEND_SEND_PREFER_REF' => 2,
                default                => throw new RuntimeException('send mode ' . $arguments[0]),
            };
            $last    = $arguments[count($arguments) - 1];
            $default = str_starts_with($last, '"') ? stripcslashes(substr($last, 1, -1)) : null;
            $blocks[$current]['params'][] = [$arguments[1], $mode, $default];
        } elseif ($line === 'ZEND_END_ARG_INFO()') {
            $current = null;
        }
    }

    foreach ($aliases as $alias => $target) {
        while (isset($aliases[$target])) {
            $target = $aliases[$target];
        }

        $blocks[$alias] = $blocks[$target] ?? throw new RuntimeException("{$alias} aliases unknown {$target}");
    }

    return $blocks;
}

/**
 * The arguments of a C macro call, string literals kept whole.
 *
 * @return list<string>
 */
function arguments(string $list): array
{
    $arguments = [];
    $current   = '';
    $quoted    = false;

    for ($i = 0, $n = strlen($list); $i < $n; ++$i) {
        $char = $list[$i];

        if ($quoted && $char === '\\') {
            $current .= $char . $list[++$i];

            continue;
        }

        if ($char === '"') {
            $quoted = !$quoted;
        } elseif ($char === ',' && !$quoted) {
            $arguments[] = trim($current);
            $current     = '';

            continue;
        }

        $current .= $char;
    }

    $arguments[] = trim($current);

    return $arguments;
}

/**
 * One class-like as the data stores it: name, flags, parent, interfaces,
 * methods, properties and constants.
 *
 * @param array{string, string, array<string, array{tentative: bool, required: int, params: list<array{string, int, ?string}>}>} $context
 *
 * @return list<mixed>
 */
function describe(Decl\ClassNode|Decl\InterfaceNode|Decl\TraitNode|Decl\EnumNode $node, string $name, array $context): array
{
    [$namespace] = $context;
    $resolve     = static fn(string $type): string => match (strtolower($type)) {
        'self'  => $name,
        default => qualify(name: $type, namespace: $namespace),
    };
    $flags = match (true) {
        $node instanceof Decl\InterfaceNode => 1,
        $node instanceof Decl\TraitNode     => 2,
        $node instanceof Decl\EnumNode      => 4,
        default                             => ($node->isFinal() ? 8 : 0) | ($node->isAbstract() ? 16 : 0) | ($node->isReadonly() ? 32 : 0),
    };
    $parent     = $node instanceof Decl\ClassNode && $node->extends_() !== null ? $resolve($node->extends_()->name()) : null;
    $interfaces = match (true) {
        $node instanceof Decl\InterfaceNode => $node->extends_(),
        $node instanceof Decl\TraitNode     => [],
        default                             => $node->implements_(),
    };

    $data = [
        $name,
        $flags,
        $parent,
        array_map(static fn(Node $interface): string => $resolve($interface instanceof NameNode ? $interface->name() : ''), $interfaces),
        methods(node: $node, name: $name, context: [$resolve, $context[2]]),
        properties(node: $node, resolve: $resolve, readonly: $flags & 32),
        constants(node: $node, resolve: $resolve),
    ];

    return $node instanceof Decl\EnumNode ? enum(data: $data, backing: $node->scalarType() === null ? null : TypeShape::fromNode(node: $node->scalarType(), resolve: $resolve)?->toString()) : $data;
}

/**
 * What zend_register_internal_enum() adds to an enum: UnitEnum, and
 * BackedEnum when it has a backing type; cases(), and from() and
 * tryFrom(); the readonly properties name and value.
 *
 * @param list<mixed> $data
 *
 * @return list<mixed>
 */
function enum(array $data, ?string $backing): array
{
    /** @var list<string> $interfaces */
    $interfaces = $data[3];
    /** @var list<list<mixed>> $methods */
    $methods = $data[4];
    $data[3] = ['UnitEnum', ...($backing === null ? [] : ['BackedEnum']), ...$interfaces];
    $data[4] = [...$methods, ['cases', 1, 0, 'array', 0, []]];
    $data[5] = [['name', 64, 'string']];

    if ($backing !== null) {
        $data[4] = [...$data[4], ['from', 1, 1, 'static', 0, [['value', 'string|int', 0, 0, null]]], ['tryFrom', 1, 1, '?static', 0, [['value', 'string|int', 0, 0, null]]]];
        $data[5][] = ['value', 64, $backing];
    }

    return $data;
}

/**
 * @param array{Closure(string): string, array<string, array{tentative: bool, required: int, params: list<array{string, int, ?string}>}>} $context
 *
 * @return list<list<mixed>>
 */
function methods(Decl\ClassNode|Decl\InterfaceNode|Decl\TraitNode|Decl\EnumNode $node, string $name, array $context): array
{
    [$resolve, $arginfo] = $context;
    $methods             = [];

    foreach ($node->members() as $member) {
        if (!$member instanceof Decl\MethodNode) {
            continue;
        }

        $key  = 'arginfo_class_' . str_replace('\\', '_', $name) . '_' . $member->name();
        $info = $arginfo[$key] ?? throw new RuntimeException("{$key} is missing");

        if (count($info['params']) !== count($member->params())) {
            throw new RuntimeException("{$key}: arginfo and stub disagree on the parameters");
        }

        $params = [];

        foreach ($member->params() as $i => $param) {
            [$argName, $mode, $default] = $info['params'][$i];

            if ($argName !== $param->name()) {
                throw new RuntimeException("{$key}: \${$argName} is \${$param->name()} in the stub");
            }

            $type     = TypeShape::fromNode(node: $param->type(), resolve: $resolve)?->toString();
            $params[] = [$argName, $type, $mode, $param->isVariadic() ? 1 : 0, $default];
        }

        $abstract  = $member->isAbstract() || $node instanceof Decl\InterfaceNode;
        $methods[] = [
            $member->name(),
            ($member->isStatic() ? 1 : 0) | ($member->isFinal() ? 2 : 0) | ($abstract ? 4 : 0) | visibility($member->visibility()) | ($member->returnsRef() ? 32 : 0),
            $info['required'],
            TypeShape::fromNode(node: $member->returnType(), resolve: $resolve)?->toString(),
            $info['tentative'] ? 1 : 0,
            $params,
        ];
    }

    return $methods;
}

function visibility(Visibility $visibility): int
{
    return match ($visibility) {
        Visibility::Private   => 8,
        Visibility::Protected => 16,
        Visibility::Public    => 0,
    };
}

/**
 * @param Closure(string): string $resolve
 *
 * @return list<list<mixed>>
 */
function properties(Decl\ClassNode|Decl\InterfaceNode|Decl\TraitNode|Decl\EnumNode $node, Closure $resolve, int $readonly): array
{
    $properties = [];

    foreach ($node->members() as $member) {
        if (!$member instanceof Decl\PropertyNode) {
            continue;
        }

        $flags = ($member->isStatic() ? 1 : 0) | ($member->isFinal() ? 2 : 0) | ($member->isAbstract() ? 4 : 0) | visibility($member->visibility())
            | ($member->isReadonly() || $readonly !== 0 ? 64 : 0);

        $properties[] = [$member->name(), $flags, TypeShape::fromNode(node: $member->type(), resolve: $resolve)?->toString()];
    }

    return $properties;
}

/**
 * @param Closure(string): string $resolve
 *
 * @return list<list<mixed>>
 */
function constants(Decl\ClassNode|Decl\InterfaceNode|Decl\TraitNode|Decl\EnumNode $node, Closure $resolve): array
{
    $constants = [];

    foreach ($node->members() as $member) {
        if ($member instanceof Decl\ClassConstantNode) {
            $constants[] = [$member->name(), ($member->isFinal() ? 2 : 0) | visibility($member->visibility()), TypeShape::fromNode(node: $member->type(), resolve: $resolve)?->toString()];
        }
    }

    return $constants;
}

/** @param array<string, array<int, string>> $classes */
function source(array $classes): string
{
    $lines = [];
    $runs  = 0;

    foreach ($classes as $key => $versions) {
        $masks = [];

        foreach ($versions as $bit => $json) {
            $masks[$json] = ($masks[$json] ?? 0) | $bit;
        }

        $runs += count($masks);
        $entries = [];

        foreach ($masks as $json => $mask) {
            $entries[] = $mask . ' => ' . var_export((string) $json, true);
        }

        $lines[] = '        ' . var_export($key, true) . ' => [' . implode(', ', $entries) . '],';
    }

    fwrite(STDERR, count($classes) . " class-likes, {$runs} entries\n");

    return <<<PHP
        <?php

        declare(strict_types=1);

        namespace KaririCode\\Parser\\Core\\Semantic\\Inheritance;

        /**
         * The class-likes of the extensions every PHP build has, as php-src
         * 8.4.28, 8.5.13 and 8.6.0 declare them: per lower-case name, one JSON
         * string per set of versions (bit 1: 8.4, 2: 8.5, 4: 8.6) that declare
         * it alike. Each string is [name, flags, parent, interfaces, methods,
         * properties, constants]; InternalClasses decodes it.
         *
         * Preconditions: none; generated by tools/quality/internal-classes.php
         * from the stubs and arginfo headers of those tags, and checked
         * against the reflection of the Zend builds by
         * tools/quality/internal-classes-check.php.
         * Thread-safety: constants only.
         * Side effects: none.
         * Example: InternalClassData::CLASSES['exception'][7]
         * References: ADR-018; php-src build/gen_stub.php.
         *
         * @internal
         */
        final class InternalClassData
        {
            /** @var array<string, array<int, string>> */
            public const array CLASSES = [

        PHP . implode("\n", $lines) . "\n    ];\n}\n";
}
