<?php

declare(strict_types=1);

// Independent review of the PHP 8.6 target (docs/quality/php86-review.md):
// differentials against nikic/php-parser, Zend 8.6 and the builtin data of
// PHPStan, Psalm and JetBrains phpstorm-stubs, on the conformance corpus.
//
//   ast       call shapes (positional, named, spread and placeholder arguments),
//             keyed by the end offset of each call, and pipes, keyed by where
//             their operands end and start, of every source Zend 8.6 compiles,
//             against nikic/php-parser for PHP 8.6; then the spans of calls,
//             fetches, binary operations, assignments, ternaries and `${…}`
//             variables, which cover the parentheses of their operands and
//             the braces of `${…}` in both trees;
//   printer   the PrettyPrinter output of each such source must compile under
//             Zend 8.6 with the same compile-time deprecations, parse again and
//             give nikic/php-parser the same AST as the original;
//   builtins  the functions, class-likes and constants BuiltinVersions says PHP
//             8.5 and 8.6 added or removed, against phpstan/php-8-stubs and
//             phpstorm-stubs (bundled in the PHPStan phar) and Psalm's CallMap.
//
// Usage:
//   php tools/quality/php86-review.php ast --results results-8.6.json --sources DIR --tree packages=DIR
//   php8.6 tools/quality/php86-review.php printer --results results-8.6.json --sources DIR --tree packages=DIR
//   php tools/quality/php86-review.php builtins --phpstan .kcode/vendor/phpstan/phpstan/phpstan.phar --psalm .kcode/vendor/vimeo/psalm/dictionaries
//
// --results is a `conformance.php run` result for PHP 8.6 (its Zend verdicts
// choose the sources), --sources the directory `conformance.php extract`
// wrote, --tree the package trees of the run. The printer differential runs
// the PHP binary that runs it as the Zend engine.

require __DIR__ . '/bootstrap.php';

use KaririCode\Parser\Core\AST\Expr as E;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\Symbol\BuiltinVersions;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;

ini_set('memory_limit', '4G');

/** @return array<string, list<string>> */
function options(array $argv): array
{
    $options = [];

    for ($i = 2; $i < count($argv); $i += 2) {
        $options[ltrim($argv[$i], '-')][] = $argv[$i + 1] ?? '';
    }

    return $options;
}

/** @return array<string, string> the sources Zend 8.6 compiles, by case id */
function compiledSources(array $options): array
{
    $cases = json_decode((string) file_get_contents($options['results'][0]), true, flags: JSON_THROW_ON_ERROR)['cases'];
    $index = array_flip(json_decode((string) file_get_contents($options['sources'][0] . '/index.json'), true, flags: JSON_THROW_ON_ERROR));
    $trees = [];

    foreach ($options['tree'] ?? [] as $tree) {
        [$name, $dir] = explode('=', $tree, 2);
        $trees[$name] = $dir;
    }

    $sources = [];

    foreach ($cases as $case) {
        if (!($case['zend']['ok'] ?? false)) {
            continue;
        }

        [$root, $rest] = explode('/', $case['id'], 2);
        $path          = isset($trees[$root]) ? $trees[$root] . '/' . $rest : (isset($index[$case['id']]) ? $options['sources'][0] . '/' . $index[$case['id']] . '.php' : null);

        if ($path !== null) {
            $sources[$case['id']] = $path;
        }
    }

    return $sources;
}

function nikic86(): \PhpParser\Parser
{
    return (new \PhpParser\ParserFactory())->createForVersion(\PhpParser\PhpVersion::fromString('8.6'));
}

// ── ast ──────────────────────────────────────────────────────────────

function ourArgument(Node $argument): string
{
    return match (true) {
        $argument instanceof E\NamedArgumentNode       => $argument->name() . ':' . ($argument->value() instanceof E\ArgumentPlaceholderNode ? '?' : 'v'),
        $argument instanceof E\ArgumentPlaceholderNode => '?',
        $argument instanceof E\VariadicPlaceholderNode => '...',
        $argument instanceof E\SpreadNode              => '...v',
        default                                        => 'v',
    };
}

function nikicArgument(\PhpParser\Node $argument): string
{
    if ($argument instanceof \PhpParser\Node\ArgPlaceholder) {
        return ($argument->name === null ? '' : $argument->name->toString() . ':') . '?';
    }

    if ($argument instanceof \PhpParser\Node\VariadicPlaceholder) {
        return '...';
    }

    assert($argument instanceof \PhpParser\Node\Arg);

    return $argument->unpack ? '...v' : ($argument->name === null ? '' : $argument->name->toString() . ':') . 'v';
}

/** @return array{array<int, string>, array<string, true>} the calls of our tree by end offset, and its pipes */
function ourShapes(Node $root): array
{
    $calls = [];
    $pipes = [];
    $stack = [$root];

    while ($stack !== []) {
        $node = array_pop($stack);
        $kind = match (true) {
            $node instanceof E\FunctionCallNode       => 'func',
            $node instanceof E\MethodCallNode         => $node->isNullSafe() ? 'nsmethod' : 'method',
            $node instanceof E\StaticCallNode         => 'static',
            $node instanceof E\NewNode                => 'new',
            $node instanceof E\PartialApplicationNode => $node->member() === null && $node->nameExpression() === null ? 'func' : ($node->isStatic() ? 'static' : 'method'),
            default                                   => null,
        };

        if ($kind !== null) {
            $calls[$node->span()->end->offset] = $kind . '(' . implode(',', array_map(ourArgument(...), $node->arguments())) . ')';
        }

        if ($node instanceof E\BinaryNode && $node->operator()->name === 'PipeForward') {
            $pipes[$node->left()->span()->end->offset . '|>' . $node->right()->span()->start->offset] = true;
        }

        foreach ($node->children() as $child) {
            $stack[] = $child;
        }
    }

    return [$calls, $pipes];
}

/**
 * @param list<\PhpParser\Node> $statements
 *
 * @return array{array<int, string>, array<string, true>} the calls of nikic's tree by end offset, and its pipes
 */
function nikicShapes(array $statements): array
{
    $calls = [];
    $pipes = [];

    foreach ((new \PhpParser\NodeFinder())->find($statements, static fn(\PhpParser\Node $node): bool => $node instanceof \PhpParser\Node\Expr\CallLike || $node instanceof \PhpParser\Node\Expr\BinaryOp\Pipe) as $node) {
        $end = $node->getEndFilePos() + 1;

        if ($node instanceof \PhpParser\Node\Expr\BinaryOp\Pipe) {
            $pipes[($node->left->getEndFilePos() + 1) . '|>' . $node->right->getStartFilePos()] = true;

            continue;
        }

        $kind = match (true) {
            $node instanceof \PhpParser\Node\Expr\FuncCall           => 'func',
            $node instanceof \PhpParser\Node\Expr\NullsafeMethodCall => 'nsmethod',
            $node instanceof \PhpParser\Node\Expr\MethodCall         => 'method',
            $node instanceof \PhpParser\Node\Expr\StaticCall         => 'static',
            $node instanceof \PhpParser\Node\Expr\New_               => 'new',
            default                                                 => 'other:' . $node->getType(),
        };
        $calls[$end] = $kind . '(' . implode(',', array_map(nikicArgument(...), $node->getRawArgs())) . ')';
    }

    return [$calls, $pipes];
}

function astDifferential(array $options): void
{
    $ours   = new PhpParser();
    $nikic  = nikic86();
    $config = new ParseConfig(targetVersion: PhpVersion::Php86, bind: false, typeCheck: false);
    $stats  = ['sources' => 0, 'skipped' => 0, 'calls' => 0, 'partial applications' => 0, 'placeholders' => 0, 'pipes' => 0, 'differences' => 0, 'spans' => 0, 'span differences' => 0];
    $shapes = [];

    foreach (compiledSources($options) as $id => $path) {
        $source = (string) file_get_contents($path);
        $result = $ours->parse($source, $config);
        $errors = new \PhpParser\ErrorHandler\Collecting();
        $tree   = $nikic->parse($source, $errors);

        if ($result->ast === null || $result->hasErrors() || $tree === null || $errors->hasErrors()) {
            ++$stats['skipped'];

            continue;
        }

        ++$stats['sources'];
        [$ourCalls, $ourPipes]     = ourShapes($result->ast);
        [$nikicCalls, $nikicPipes] = nikicShapes($tree);
        $stats['calls'] += count($nikicCalls);
        $stats['pipes'] += count($nikicPipes);

        foreach ($nikicCalls as $shape) {
            $stats['placeholders'] += substr_count($shape, '?');
            $stats['partial applications'] += (int) (str_contains($shape, '?') || preg_match('/,\.\.\.\)\z/', $shape) === 1);
        }

        $ourSpans   = ourSpans(root: $result->ast, source: $source);
        $nikicSpans = nikicSpans(statements: $tree, source: $source);
        $stats['spans'] += array_sum($nikicSpans);

        foreach (array_keys($ourSpans + $nikicSpans) as $span) {
            $missing = abs(($ourSpans[$span] ?? 0) - ($nikicSpans[$span] ?? 0));

            if ($missing > 0) {
                $stats['span differences'] += $missing;
                $shapes['span ' . (($ourSpans[$span] ?? 0) > ($nikicSpans[$span] ?? 0) ? 'only ours' : 'only nikic')][] = $id . ' @' . $span;
            }
        }

        foreach ([['call', $ourCalls, $nikicCalls], ['pipe', $ourPipes, $nikicPipes]] as [$what, $a, $b]) {
            foreach (array_keys($a + $b) as $key) {
                if (($a[$key] ?? null) !== ($b[$key] ?? null)) {
                    ++$stats['differences'];
                    $shapes[$what . ': ours ' . json_encode($a[$key] ?? null) . ', nikic ' . json_encode($b[$key] ?? null)][] = $id . ' @' . $key;
                }
            }
        }
    }

    report($stats, $shapes);
}

/** @return array<string, int> the spans (`start-end`) of our calls, fetches, binary operations, assignments, ternaries and `${…}` variables, counted */
function ourSpans(Node $root, string $source): array
{
    $spans = [];
    $stack = [[$root, true]];

    while ($stack !== []) {
        [$node, $named] = array_pop($stack);

        if ($node instanceof E\FunctionCallNode || $node instanceof E\MethodCallNode || $node instanceof E\StaticCallNode || $node instanceof E\NewNode
            || $node instanceof E\PartialApplicationNode || $node instanceof E\PropertyAccessNode || $node instanceof E\ArrayAccessNode
            || $node instanceof E\ClassConstAccessNode || $node instanceof E\BinaryNode || $node instanceof E\CoalesceNode
            || ($node instanceof E\AssignNode && !($node->value() instanceof E\UnaryNode && $node->value()->operator()->name === 'Ampersand')) || $node instanceof E\TernaryNode
            || ($named && $node instanceof E\VariableNode && substr($source, $node->span()->start->offset, 2) === '${')) {
            $key         = $node->span()->start->offset . '-' . $node->span()->end->offset;
            $spans[$key] = ($spans[$key] ?? 0) + 1;
        }

        // `C::${expr}`: nikic's static property fetch holds the expression, no variable.
        foreach ($node->children() as $child) {
            $stack[] = [$child, !($node instanceof E\ClassConstAccessNode && $child === $node->nameExpression())];
        }
    }

    return $spans;
}

/**
 * @param list<\PhpParser\Node> $statements
 *
 * @return array<string, int> the spans of the same nodes in nikic's tree, counted
 */
function nikicSpans(array $statements, string $source): array
{
    $spans = [];
    $kinds = [\PhpParser\Node\Expr\CallLike::class, \PhpParser\Node\Expr\PropertyFetch::class, \PhpParser\Node\Expr\NullsafePropertyFetch::class,
        \PhpParser\Node\Expr\StaticPropertyFetch::class, \PhpParser\Node\Expr\ArrayDimFetch::class, \PhpParser\Node\Expr\ClassConstFetch::class,
        \PhpParser\Node\Expr\BinaryOp::class, \PhpParser\Node\Expr\Instanceof_::class, \PhpParser\Node\Expr\Assign::class,
        \PhpParser\Node\Expr\AssignOp::class, \PhpParser\Node\Expr\Ternary::class];

    foreach ((new \PhpParser\NodeFinder())->find($statements, static function (\PhpParser\Node $node) use ($kinds, $source): bool {
        if ($node instanceof \PhpParser\Node\Expr\Variable) {
            return substr($source, $node->getStartFilePos(), 2) === '${';
        }

        foreach ($kinds as $kind) {
            if ($node instanceof $kind) {
                return true;
            }
        }

        return false;
    }) as $node) {
        $key         = $node->getStartFilePos() . '-' . ($node->getEndFilePos() + 1);
        $spans[$key] = ($spans[$key] ?? 0) + 1;
    }

    return $spans;
}

// ── printer ──────────────────────────────────────────────────────────

/**
 * nikic's dump of $source with positions, comments and Nop left out, and
 * grouped constants, properties and use types normalised as the tree keeps
 * them (tools/quality/roundtrip.php).
 */
function nikicDump(\PhpParser\Parser $nikic, string $source): string
{
    $strip = new class extends \PhpParser\NodeVisitorAbstract {
        /** @return int|list<\PhpParser\Node>|null */
        public function leaveNode(\PhpParser\Node $node): int|array|null
        {
            if ($node instanceof \PhpParser\Node\Stmt\Nop) {
                return \PhpParser\NodeVisitor::REMOVE_NODE;
            }

            if ($node instanceof \PhpParser\Node\Stmt\ClassConst && count($node->consts) > 1) {
                return array_map(static fn(\PhpParser\Node\Const_ $const): \PhpParser\Node\Stmt\ClassConst => new \PhpParser\Node\Stmt\ClassConst([$const], $node->flags, [], $node->attrGroups, $node->type), $node->consts);
            }

            if ($node instanceof \PhpParser\Node\Stmt\Property && count($node->props) > 1) {
                return array_map(static fn(\PhpParser\Node\PropertyItem $item): \PhpParser\Node\Stmt\Property => new \PhpParser\Node\Stmt\Property($node->flags, [$item], [], $node->type, $node->attrGroups, $node->hooks), $node->props);
            }

            if ($node instanceof \PhpParser\Node\Stmt\GroupUse && $node->type !== \PhpParser\Node\Stmt\Use_::TYPE_UNKNOWN) {
                foreach ($node->uses as $use) {
                    $use->type = $node->type;
                }

                $node->type = \PhpParser\Node\Stmt\Use_::TYPE_UNKNOWN;
            }

            return null;
        }
    };

    return (new \PhpParser\NodeDumper())->dump((new \PhpParser\NodeTraverser($strip))->traverse($nikic->parse($source) ?? []));
}

/**
 * Lints each printed file with this PHP binary: the files Zend rejects,
 * and the deprecations it raises in the others, normalised as conformance.php does.
 *
 * @param list<string> $files
 *
 * @return array{array<string, string>, array<string, list<string>>}
 */
function lint(array $files): array
{
    $output = [];
    exec(escapeshellarg(PHP_BINARY) . ' -n -d error_reporting=-1 -d display_errors=1 -l ' . implode(' ', array_map(escapeshellarg(...), $files)) . ' 2>&1', $output);
    $rejected     = array_fill_keys($files, '?');
    $deprecations = [];

    foreach ($output as $line) {
        if (preg_match('/\ANo syntax errors detected in (\S+)\z/', $line, $m) === 1) {
            unset($rejected[$m[1]]);
        } elseif (preg_match('/\ADeprecated: (.*) in (\S+) on line \d+\z/', $line, $m) === 1) {
            $deprecations[$m[2]][] = (string) preg_replace(['/\A(?:\S+::)?\S*\(\): /', '/class@anonymous\S*?\$\w+/'], ['', 'class@anonymous'], $m[1]);
        } elseif (preg_match('/\A(?:PHP )?(?:Parse|Fatal) error: (.*) in (\S+) on line \d+\z/', $line, $m) === 1 && isset($rejected[$m[2]])) {
            $rejected[$m[2]] = $m[1];
        }
    }

    return [$rejected, $deprecations];
}

function printerDifferential(array $options): void
{
    $cases   = [];
    $results = json_decode((string) file_get_contents($options['results'][0]), true, flags: JSON_THROW_ON_ERROR)['cases'];

    foreach ($results as $case) {
        $cases[$case['id']] = $case['zend']['deprecations'] ?? [];
    }

    $ours    = new PhpParser();
    $nikic   = nikic86();
    $printer = new PrettyPrinter();
    $config  = new ParseConfig(targetVersion: PhpVersion::Php86, bind: false, typeCheck: false);
    $dir     = sys_get_temp_dir() . '/php86-review-' . bin2hex(random_bytes(4));
    $stats   = ['sources' => 0, 'parser rejects' => 0, 'reparse errors' => 0, 'nikic AST differs' => 0, 'Zend rejects the print' => 0, 'deprecations differ' => 0];
    $shapes  = [];
    $batch   = [];
    mkdir($dir);

    $flush = static function () use (&$batch, &$stats, &$shapes, $cases): void {
        [$rejected, $deprecations] = lint(array_keys($batch));

        foreach ($batch as $file => $id) {
            if (isset($rejected[$file])) {
                ++$stats['Zend rejects the print'];
                $shapes['Zend rejects the print: ' . $rejected[$file]][] = $id;
            } else {
                $found = $deprecations[$file] ?? [];
                $want  = $cases[$id];
                sort($found);
                sort($want);

                if ($found !== $want) {
                    ++$stats['deprecations differ'];
                    $shapes['deprecations: ' . json_encode($want) . ' → ' . json_encode($found)][] = $id;
                }
            }

            unlink($file);
        }

        $batch = [];
    };

    foreach (compiledSources($options) as $id => $path) {
        $source = (string) file_get_contents($path);
        $result = $ours->parse($source, $config);

        if ($result->ast === null || $result->hasErrors()) {
            ++$stats['parser rejects'];

            continue;
        }

        ++$stats['sources'];
        $printed = $printer->printFile($result->ast);

        if ($ours->parse($printed, $config)->hasErrors()) {
            ++$stats['reparse errors'];
            $shapes['reparse error'][] = $id;
        }

        if (nikicDump($nikic, $source) !== nikicDump($nikic, $printed)) {
            ++$stats['nikic AST differs'];
            $shapes['nikic AST differs'][] = $id;
        }

        $file = $dir . '/' . count($batch) . '.php';
        file_put_contents($file, $printed);
        $batch[$file] = $id;

        if (count($batch) === 200) {
            $flush();
        }
    }

    $flush();
    rmdir($dir);
    report($stats, $shapes);
}

// ── builtins ─────────────────────────────────────────────────────────

/** @return array<string, array<string, array<string, true>>> what BuiltinVersions says changed, by kind and change */
function ourBuiltins(): array
{
    $changes = [];

    foreach (['functions' => BuiltinVersions::FUNCTIONS, 'classes' => BuiltinVersions::CLASSES, 'constants' => BuiltinVersions::CONSTANTS] as $kind => $map) {
        foreach ($map as $name => [$added, $removed]) {
            if ($added !== null) {
                $changes[$kind]['+' . $added->name][$name] = true;
            }

            if ($removed !== null) {
                $changes[$kind]['-' . $removed->name][$name] = true;
            }
        }
    }

    return $changes;
}

/** @return array<string, array<string, array<string, true>>> the functions and classes phpstan/php-8-stubs has per version */
function php8Stubs(string $phar): array
{
    require_once 'phar://' . $phar . '/vendor/phpstan/php-8-stubs/Php8StubsMap.php';
    $maps    = [];
    $changes = [];

    foreach ([80400 => 'Php84', 80500 => 'Php85', 80600 => 'Php86'] as $id => $version) {
        $map            = new PHPStan\Php8StubsMap($id);
        $maps[$version] = ['functions' => $map->functions, 'classes' => $map->classes];
    }

    foreach (['functions', 'classes'] as $kind) {
        foreach ([['Php84', 'Php85'], ['Php85', 'Php86']] as [$before, $after]) {
            $changes[$kind]['+' . $after] = array_fill_keys(array_keys(array_diff_key($maps[$after][$kind], $maps[$before][$kind])), true);
            $changes[$kind]['-' . $after] = array_fill_keys(array_keys(array_diff_key($maps[$before][$kind], $maps[$after][$kind])), true);
        }
    }

    return $changes;
}

/** @return array<string, array<string, array<string, true>>> the functions Psalm's CallMap adds and drops in 8.5 */
function psalmCallMap(string $dictionaries): array
{
    $functions = static fn(string $file): array => array_change_key_case(array_filter(require $dictionaries . '/' . $file, static fn(int|string $key): bool => !str_contains((string) $key, '::'), ARRAY_FILTER_USE_KEY), CASE_LOWER);
    [$php84, $php85] = [$functions('CallMap_84.php'), $functions('CallMap_85.php')];

    return ['functions' => [
        '+Php85' => array_fill_keys(array_keys(array_diff_key($php85, $php84)), true),
        '-Php85' => array_fill_keys(array_keys(array_diff_key($php84, $php85)), true),
    ]];
}

/** @return array{?string, ?string} the versions a phpstorm stub declares its symbol from and up to */
function stubAvailability(\PhpParser\Node $node): array
{
    $from = preg_match('/@since\s+(\d+\.\d+)/', $node->getDocComment()?->getText() ?? '', $m) === 1 ? $m[1] : null;
    $to   = null;

    foreach ($node->attrGroups ?? [] as $group) {
        foreach ($group->attrs as $attribute) {
            if (!str_ends_with($attribute->name->toString(), 'PhpStormStubsElementAvailable')) {
                continue;
            }

            foreach ($attribute->args as $i => $argument) {
                if (!$argument->value instanceof \PhpParser\Node\Scalar\String_) {
                    continue;
                }

                if (($argument->name?->toString() ?? ($i === 0 ? 'from' : 'to')) === 'from') {
                    $from = $argument->value->value;
                } else {
                    $to = $argument->value->value;
                }
            }
        }
    }

    return [$from, $to];
}

/** @return list<array{string, string, \PhpParser\Node}> the global symbols a stub declares: kind, name, declaration */
function stubSymbols(array $statements, string $namespace = ''): array
{
    $symbols = [];
    $prefix  = static fn(string $name): string => ltrim($namespace . '\\' . $name, '\\');

    foreach ($statements as $statement) {
        $symbols = [...$symbols, ...match (true) {
            $statement instanceof \PhpParser\Node\Stmt\Namespace_ => stubSymbols($statement->stmts, $statement->name?->toString() ?? ''),
            $statement instanceof \PhpParser\Node\Stmt\If_        => stubSymbols($statement->stmts, $namespace),
            $statement instanceof \PhpParser\Node\Stmt\Function_  => [['functions', strtolower($prefix($statement->name->toString())), $statement]],
            $statement instanceof \PhpParser\Node\Stmt\ClassLike && $statement->name !== null => [['classes', strtolower($prefix($statement->name->toString())), $statement]],
            $statement instanceof \PhpParser\Node\Stmt\Const_     => array_map(static fn(\PhpParser\Node\Const_ $const): array => ['constants', $prefix($const->name->toString()), $statement], $statement->consts),
            $statement instanceof \PhpParser\Node\Stmt\Expression && $statement->expr instanceof \PhpParser\Node\Expr\FuncCall && $statement->expr->name instanceof \PhpParser\Node\Name
                && strtolower($statement->expr->name->toString()) === 'define' && ($statement->expr->args[0]->value ?? null) instanceof \PhpParser\Node\Scalar\String_ => [['constants', $statement->expr->args[0]->value->value, $statement]],
            default => [],
        }];
    }

    return $symbols;
}

/** @return array<string, array<string, array<string, true>>> the symbols phpstorm-stubs declares available from 8.5 or 8.6, or up to 8.4 or 8.5 */
function phpstormStubs(string $phar): array
{
    $root = 'phar://' . $phar . '/vendor/jetbrains/phpstorm-stubs/';
    require_once $root . 'PhpStormStubsMap.php';
    $map     = current(array_filter(get_declared_classes(), static fn(string $class): bool => str_ends_with($class, 'JetBrains\\PHPStormStub\\PhpStormStubsMap')));
    $parser  = (new \PhpParser\ParserFactory())->createForVersion(\PhpParser\PhpVersion::fromString('8.4'));
    $changes = array_fill_keys(['functions', 'classes', 'constants'], array_fill_keys(['+Php85', '-Php85', '+Php86', '-Php86'], []));

    foreach (array_unique([...array_values(constant($map . '::FUNCTIONS')), ...array_values(constant($map . '::CLASSES')), ...array_values(constant($map . '::CONSTANTS'))]) as $file) {
        foreach (stubSymbols($parser->parse((string) file_get_contents($root . $file)) ?? []) as [$kind, $name, $node]) {
            [$from, $to] = stubAvailability($node);

            foreach (['8.5' => 'Php85', '8.6' => 'Php86'] as $release => $version) {
                if ($from === $release) {
                    $changes[$kind]['+' . $version][$name] = true;
                }

                if ($to === ($release === '8.5' ? '8.4' : '8.5')) {
                    $changes[$kind]['-' . $version][$name] = true;
                }
            }
        }
    }

    return $changes;
}

function builtinDifferential(array $options): void
{
    $ours   = ourBuiltins();
    $others = [
        'phpstan/php-8-stubs' => php8Stubs($options['phpstan'][0]),
        'phpstorm-stubs'      => phpstormStubs($options['phpstan'][0]),
        'Psalm CallMap'       => psalmCallMap($options['psalm'][0]),
    ];

    foreach (['functions', 'classes', 'constants'] as $kind) {
        foreach (['+Php85', '-Php85', '+Php86', '-Php86'] as $change) {
            $mine = array_keys($ours[$kind][$change] ?? []);
            printf("%s %s: BuiltinVersions %d\n", $kind, $change, count($mine));

            foreach ($others as $name => $theirs) {
                if (!isset($theirs[$kind][$change])) {
                    continue; // Psalm 6.19 has no PHP 8.6 map; Psalm and php-8-stubs list no constants
                }

                $their = array_keys($theirs[$kind][$change] ?? []);
                printf("  %s %d; only BuiltinVersions: %s; only %s: %s\n", $name, count($their), json_encode(array_values(array_diff($mine, $their))), $name, json_encode(array_values(array_diff($their, $mine))));
            }
        }
    }
}

// ──────────────────────────────────────────────────────────────────────

/** @param array<string, list<string>> $shapes */
function report(array $stats, array $shapes): void
{
    echo json_encode($stats, JSON_PRETTY_PRINT), "\n";
    uasort($shapes, static fn(array $a, array $b): int => count($b) <=> count($a));

    foreach ($shapes as $shape => $ids) {
        printf("%6d  %s  e.g. %s\n", count($ids), substr($shape, 0, 160), implode(', ', array_slice($ids, 0, 3)));
    }
}

$options = options($argv);

match ($argv[1] ?? '') {
    'ast'      => astDifferential($options),
    'printer'  => printerDifferential($options),
    'builtins' => builtinDifferential($options),
    default    => fwrite(STDERR, "Usage: php tools/quality/php86-review.php ast|printer|builtins [options]; see the header.\n"),
};
