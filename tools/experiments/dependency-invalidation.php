<?php

declare(strict_types=1);

require __DIR__ . '/../quality/bootstrap.php';

use KaririCode\Parser\AST\Decl\FunctionNode;
use KaririCode\Parser\AST\Expr\FunctionCallNode;
use KaririCode\Parser\AST\Expr\LiteralNode;
use KaririCode\Parser\AST\Expr\NameNode;
use KaririCode\Parser\AST\Stmt\BlockNode;
use KaririCode\Parser\AST\Stmt\ReturnNode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Semantic\CallGraphBuilder;
use KaririCode\Parser\Semantic\InterproceduralCallGraph;
use KaririCode\Parser\ValueObject\ParseConfig;

/**
 * Research certificate, not a general PHP dependency index.
 * Only uniquely named global functions, each with one return of a decimal
 * integer or a fully qualified zero-argument direct call. No source execution.
 * All unsupported or unresolved units fail closed; no semantic summary reuse.
 */
final readonly class DependencySnapshot
{
    /** @param array<string, string> $fingerprints */
    private function __construct(public InterproceduralCallGraph $graph, public array $fingerprints) {}

    public static function capture(string $source): ?self
    {
        if (strlen($source) > 65536) {
            return null;
        }
        $parsed = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false, targetVersion: PhpVersion::Php86));
        if (!$parsed->ast instanceof BlockNode || !$parsed->diagnostics->isEmpty()) {
            return null;
        }

        $functions = [];
        $fingerprints = [];
        foreach ($parsed->ast->statements() as $node) {
            if (!$node instanceof FunctionNode || !self::eligible($node)) {
                return null;
            }
            $key = strtolower($node->name());
            if (isset($functions[$key]) || count($functions) >= 256) {
                return null;
            }
            $functions[$key] = $node;
            // Exact structural identity includes all spans; position changes
            // deliberately over-invalidate rather than dropping metadata.
            $fingerprints[$key] = serialize($node);
        }

        $graph = CallGraphBuilder::build($functions);
        if ($graph === null) {
            return null;
        }
        foreach ($functions as $key => $node) {
            if ($graph->hasUnresolved($key)) {
                return null;
            }
        }

        return new self($graph, $fingerprints);
    }

    private static function eligible(FunctionNode $node): bool
    {
        $body = $node->body();
        if ($node->name() === '' || $node->params() !== [] || $node->returnType() !== null
            || $node->returnsRef() || $node->attributeGroups() !== [] || !$body instanceof BlockNode
            || count($body->statements()) !== 1) {
            return false;
        }
        $statement = $body->statements()[0];
        $value = $statement instanceof ReturnNode ? $statement->value() : null;
        if ($value instanceof LiteralNode) {
            return $value->literalKind() === TokenKind::LiteralInteger && preg_match('/\A[1-9][0-9]*\z/D', $value->value()) === 1;
        }

        return $value instanceof FunctionCallNode && $value->arguments() === []
            && $value->callee() instanceof NameNode
            && preg_match('/\A\\\\[a-zA-Z_][a-zA-Z0-9_]*\z/D', $value->callee()->name()) === 1;
    }
}

/**
 * Walk the union of old and new reverse edges. A removed edge or declaration
 * cannot hide a previously dependent caller. Cycles terminate by visited set.
 */
function invalidated(DependencySnapshot $old, DependencySnapshot $new): array
{
    $keys = array_keys($old->fingerprints + $new->fingerprints);
    $pending = [];
    foreach ($keys as $key) {
        if (($old->fingerprints[$key] ?? null) !== ($new->fingerprints[$key] ?? null)
            || $old->graph->calleesOf($key) !== $new->graph->calleesOf($key)) {
            $pending[] = $key;
        }
    }

    $seen = [];
    while ($pending !== []) {
        $key = array_pop($pending);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        foreach ([$old->graph->callersOf($key), $new->graph->callersOf($key)] as $callers) {
            foreach ($callers as $caller) {
                $pending[] = $caller;
            }
        }
    }

    $result = array_keys($seen);
    sort($result);

    return $result;
}

/**
 * Independent forward-reachability oracle. This digest is a transitive
 * dependency manifest, NOT a type/effect summary or a runtime result.
 */
function manifest(DependencySnapshot $snapshot, string $key): string
{
    $reachable = [];
    $pending = [$key];
    while ($pending !== []) {
        $name = array_pop($pending);
        if (isset($reachable[$name])) {
            continue;
        }
        $reachable[$name] = [
            $snapshot->fingerprints[$name],
            $snapshot->graph->calleesOf($name),
        ];
        foreach ($snapshot->graph->calleesOf($name) as $target) {
            $pending[] = $target;
        }
    }
    ksort($reachable);

    return hash('sha256', serialize($reachable));
}

function fullManifests(DependencySnapshot $snapshot): array
{
    $result = [];
    foreach (array_keys($snapshot->fingerprints) as $key) {
        $result[$key] = manifest($snapshot, $key);
    }
    ksort($result);

    return $result;
}

/** @return array{array<string, string>, list<string>} */
function updateManifests(DependencySnapshot $old, DependencySnapshot $new, array $previous): array
{
    $dirty = invalidated($old, $new);
    $dirtySet = array_fill_keys($dirty, true);
    $result = [];
    foreach (array_keys($new->fingerprints) as $key) {
        $result[$key] = isset($dirtySet[$key]) || !isset($previous[$key])
            ? manifest($new, $key)
            : $previous[$key];
    }
    ksort($result);

    return [$result, $dirty];
}

function snapshot(string $body): DependencySnapshot
{
    return DependencySnapshot::capture('<?php ' . $body) ?? throw new RuntimeException('Unexpected uncertified fixture: ' . $body);
}

function checkPair(string $before, string $after, ?array $expected = null): void
{
    $old = snapshot($before);
    $new = snapshot($after);
    [$updated, $dirty] = updateManifests($old, $new, fullManifests($old));
    if ($updated !== fullManifests($new)) {
        throw new RuntimeException('Manifest oracle mismatch');
    }
    if ($expected !== null && $dirty !== $expected) {
        throw new RuntimeException('Wrong invalidation: ' . json_encode($dirty));
    }
}

$base = 'function a(){return \b();} function b(){return \c();} function c(){return 111;} function d(){return 444;}';
checkPair($base, str_replace('111', '222', $base), ['a', 'b', 'c']);
checkPair($base, $base, []);
checkPair($base, str_replace('\c()', '\d()', $base), ['a', 'b']);
checkPair($base, $base . ' function e(){return 555;}', ['e']);
checkPair($base, str_replace(' function d(){return 444;}', '', $base), ['d']);
checkPair(
    'function a(){return \b();} function b(){return \a();} function c(){return 111;}',
    'function a(){return \b();} function b(){return 222; } function c(){return 111;}',
    ['a', 'b'],
);
checkPair(
    'function a(){return \a();} function b(){return 111;}',
    'function a(){return 222; } function b(){return 111;}',
);
checkPair($base, str_replace('111', '123456', $base), ['a', 'b', 'c', 'd']);
checkPair(
    'function A(){return \B();} function B(){return 111;}',
    'function A(){return \B();} function B(){return 222;}',
    ['a', 'b'],
);

$unsupported = [
    'function a(){return \missing();}',
    'function a($x){return $x;}',
    'function a(){return __LINE__;}',
    'function a(){return \b();} function b(){return 1;} function B(){return 2;}',
    'namespace X; function a(){return 111;}',
    'class C { function f(){return 111;} }',
    'function a(){return 111;} echo a();',
    'function a(){return eval("1");}',
    'function a(){return $f();}',
    'function a(){return \a(1);}',
    'function a(){return 111;',
    'function a(){return 111;} function b(){return \c();}',
];
foreach ($unsupported as $body) {
    if (DependencySnapshot::capture('<?php ' . $body) !== null) {
        throw new RuntimeException('Unsafe certificate: ' . $body);
    }
}
$tooMany = '<?php ';
for ($i = 0; $i < 257; ++$i) {
    $tooMany .= 'function f' . $i . '(){return 123;} ';
}
if (DependencySnapshot::capture($tooMany) !== null) {
    throw new RuntimeException('Exceeded callable bound');
}

function dependencyCorpus(int $groups, int $depth, int $literal): string
{
    $source = '';
    for ($g = 0; $g < $groups; ++$g) {
        for ($d = 0; $d < $depth; ++$d) {
            $name = 'g' . $g . 'f' . $d;
            $value = $d === $depth - 1 ? (string) ($g === 0 ? $literal : 111) : '\g' . $g . 'f' . ($d + 1) . '()';
            $source .= 'function ' . $name . '(){return ' . $value . ';} ';
        }
    }

    return $source;
}

mt_srand(19237);
for ($i = 0; $i < 128; ++$i) {
    $groups = mt_rand(2, 8);
    $depth = mt_rand(2, 10);
    $old = dependencyCorpus($groups, $depth, 111);
    $new = dependencyCorpus($groups, $depth, mt_rand(200, 999));
    checkPair($old, $new);
}

$report = [];
foreach ([32, 128, 192] as $size) {
    $depth = 16;
    $groups = intdiv($size, $depth);
    $times = ['full' => [], 'incremental' => []];
    for ($round = 0; $round < 6; ++$round) {
        foreach ($round % 2 === 0 ? ['full', 'incremental'] : ['incremental', 'full'] as $variant) {
            $old = snapshot(dependencyCorpus($groups, $depth, 111));
            $cached = fullManifests($old);
            $start = hrtime(true);
            for ($i = 0; $i < 12; ++$i) {
                // Include fresh full parser and graph construction for both arms.
                $new = snapshot(dependencyCorpus($groups, $depth, 200 + $i));
                if ($variant === 'incremental') {
                    [$cached, $dirty] = updateManifests($old, $new, $cached);
                    if (count($dirty) !== $depth) {
                        throw new RuntimeException('Unexpected invalidation count');
                    }
                } else {
                    $cached = fullManifests($new);
                }
                $old = $new;
            }
            $times[$variant][] = (hrtime(true) - $start) / 1e6;
            if ($cached !== fullManifests($old)) {
                throw new RuntimeException('Timed sequence mismatch');
            }
        }
    }
    $report[$size] = ['dirty' => $depth, 'reused' => $size - $depth, 'times_ms' => $times];
}
echo json_encode(['php' => PHP_VERSION, 'oracle_pairs' => 137, 'rejected_units' => count($unsupported) + 1, 'workloads' => $report], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
