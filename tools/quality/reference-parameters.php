<?php

declare(strict_types=1);

// Writes src/Core/Parser/BuiltinReferenceParameters.php: the internal functions
// that take a parameter by reference, as their stubs (*.stub.php) declare
// them at the php-src tags below: `&$x`, or `@prefer-ref $x` in the doc
// comment, which Zend sends by reference too (ARG_SHOULD_BE_SENT_BY_REF).
// Zend compiles a variable argument of a function it knows at compile
// time as a write when the parameter takes it by reference, and as a read
// otherwise (zend_compile_args()). The summary goes to standard error.
//
// Usage: php tools/quality/reference-parameters.php <php-src checkout> > src/Core/Parser/BuiltinReferenceParameters.php

require __DIR__ . '/bootstrap.php';

use KaririCode\Parser\Core\AST\Decl\FunctionNode;
use KaririCode\Parser\Core\AST\Decl\NamespaceNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;

const TAGS = ['php-8.4.28', 'php-8.5.13', 'php-8.6.0'];

if ($argc !== 2) {
    fwrite(STDERR, "Usage: php tools/quality/reference-parameters.php <php-src checkout>\n");

    exit(2);
}

$checkout  = $argv[1];
$parser    = new PhpParser();
$functions = [];

foreach (TAGS as $tag) {
    $listing = explode("\n", (string) shell_exec('git -C ' . escapeshellarg($checkout) . ' ls-tree -r --name-only ' . escapeshellarg($tag)));
    $found   = 0;

    foreach ($listing as $file) {
        if (!str_ends_with($file, '.stub.php') || preg_match('#/tests?/|\Aext/(zend_test|dl_test|skeleton)/#', $file) === 1) {
            continue;
        }

        // `exit`, `die` and `clone` are constructs that Zend registers as
        // functions; their stubs are not PHP, and none takes a reference.
        $code   = (string) shell_exec('git -C ' . escapeshellarg($checkout) . ' show ' . escapeshellarg($tag . ':' . $file));
        $code   = (string) preg_replace('/\bfunction (exit|die|clone)\(/', 'function construct_$1(', $code);
        $result = $parser->parse($code, new ParseConfig(bind: false, typeCheck: false));

        if ($result->ast === null || $result->hasErrors()) {
            throw new RuntimeException("{$tag}:{$file} does not parse");
        }

        foreach (functions($result->ast, '') as [$name, $parameters]) {
            ++$found;

            if (!in_array(true, array_map(static fn(string $p): bool => str_contains($p, '&'), $parameters), true)) {
                continue;
            }

            $key = strtolower($name);

            if (isset($functions[$key]) && $functions[$key][1] !== $parameters) {
                fwrite(STDERR, "{$name} changes at {$tag}: " . implode(', ', $functions[$key][1]) . ' → ' . implode(', ', $parameters) . "\n");
            }

            $functions[$key] = [$name, $parameters];
        }
    }

    fwrite(STDERR, "{$tag}: {$found} functions\n");
}

ksort($functions);
fwrite(STDERR, count($functions) . " functions take a parameter by reference\n");
echo source($functions);

/**
 * The top-level functions of a stub, namespaced ones included, each with its
 * parameters: the name, after `&` when it takes it by reference and `...`
 * when it is variadic.
 *
 * @return list<array{string, list<string>}>
 */
function functions(Node $root, string $namespace): array
{
    $found = [];

    foreach ($root->children() as $node) {
        if ($node instanceof NamespaceNode) {
            $found = [...$found, ...functions($node, (string) $node->name())];

            continue;
        }

        if (!$node instanceof FunctionNode) {
            continue;
        }

        $preferred = [];

        if (preg_match_all('/@prefer-ref \$(\w+)/', $node->docComment()?->text ?? '', $m) > 0) {
            $preferred = array_flip($m[1]);
        }

        $parameters = [];

        foreach ($node->params() as $param) {
            $name         = ltrim($param->name(), '$');
            $parameters[] = ($param->isByRef() || isset($preferred[$name]) ? '&' : '') . ($param->isVariadic() ? '...' : '') . $name;
        }

        $found[] = [($namespace === '' ? '' : $namespace . '\\') . $node->name(), $parameters];
    }

    return $found;
}

/** @param array<string, array{string, list<string>}> $functions */
function source(array $functions): string
{
    $lines = [];

    foreach ($functions as $key => [, $parameters]) {
        $lines[] = '        ' . var_export($key, true) . ' => [' . implode(', ', array_map(static fn(string $p): string => var_export($p, true), $parameters)) . '],';
    }

    $body = implode("\n", $lines);

    return <<<PHP
        <?php

        declare(strict_types=1);

        namespace KaririCode\\Parser\\Core\\Parser;

        /**
         * The internal functions that take a parameter by reference, with their
         * parameters: the name, after `&` when the function takes it by reference
         * (`&\$x` or `@prefer-ref \$x` in its stub) and `...` when it is variadic.
         * Zend compiles a variable passed to such a parameter of a function it
         * knows at compile time as a write (zend_compile_args()). Generated by
         * tools/quality/reference-parameters.php from the stubs of php-src
         * 8.4.28, 8.5.13 and 8.6.0; do not edit.
         *
         * Preconditions: keys are lowercase, without a leading backslash.
         * Thread-safety: constant data.
         * Side effects: none.
         * Example: BuiltinReferenceParameters::FUNCTIONS['preg_match'][2] === '&matches'
         * References: zend_compile.c, zend_compile_args() (php-src).
         *
         * @internal
         */
        final class BuiltinReferenceParameters
        {
            /** @var array<string, list<string>> */
            public const array FUNCTIONS = [
        {$body}
            ];

            private function __construct() {}
        }

        PHP;
}
