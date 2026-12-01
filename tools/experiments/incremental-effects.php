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
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\Semantic\AutomaticFunctionEffects;
use KaririCode\Parser\Semantic\FunctionEffectSummary;
use KaririCode\Parser\Semantic\InferredFunctionIndex;
use KaririCode\Parser\Enum\AbstractTypeKind;

/**
 * Research certificate, not a general PHP dependency index.
 * Only uniquely named global functions, each with one return of a decimal
 * integer or a fully qualified zero-argument direct call. No source execution.
 * All unsupported or unresolved units fail closed. Only generic function
 * effect summaries are reused, not arbitrary semantic diagnostics.
 */
final readonly class DependencySnapshot
{
    /** @param array<string, string> $fingerprints */
    private function __construct(public InterproceduralCallGraph $graph, public array $fingerprints, public array $functions, public BlockNode $unit) {}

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

        return new self($graph, $fingerprints, $functions, $parsed->ast);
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
            return in_array($value->literalKind(), [TokenKind::KwTrue, TokenKind::KwFalse, TokenKind::KwNull], true)
                || ($value->literalKind() === TokenKind::LiteralInteger && preg_match('/\A[1-9][0-9]{0,8}\z/D', $value->value()) === 1)
                || ($value->literalKind() === TokenKind::LiteralString && preg_match("/\A'[a-z]*'\z/D", $value->value()) === 1);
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
 * Keep first-availability round with every certified summary. A cached
 * callee cannot shorten the reference engine's sixteen synchronous rounds.
 * In this closed one-return grammar there is at most one dependency.
 * Cycles have no seed and remain unknown, never guessed as nonthrowing.
 */
final class IncrementalEffects
{
    /** @var array<string, array{FunctionEffectSummary, int}|null> */
    private array $entries = [];
    public int $computed = 0;

    /** @param array<string, array{FunctionEffectSummary, int}|null> $retained */
    public function __construct(private readonly DependencySnapshot $snapshot, array $retained = [])
    {
        $this->entries = $retained;
    }

    public function resolve(string $key, array $active = []): ?array
    {
        if (array_key_exists($key, $this->entries)) {
            return $this->entries[$key];
        }
        if (isset($active[$key])) {
            return null;
        }
        $active[$key] = true;
        $known = [];
        $level = 1;
        foreach ($this->snapshot->graph->calleesOf($key) as $target) {
            $entry = $this->resolve($target, $active);
            if ($entry === null || $entry[1] >= 16) {
                return $this->entries[$key] = null;
            }
            $known[$target] = $entry[0];
            $level = max($level, $entry[1] + 1);
        }
        ++$this->computed;
        $summary = AutomaticFunctionEffects::infer($this->snapshot->functions[$key], $known);

        return $this->entries[$key] = $summary === null ? null : [$summary, $level];
    }

    public function complete(): array
    {
        foreach (array_keys($this->snapshot->functions) as $key) {
            $this->resolve($key);
        }
        ksort($this->entries);

        return $this->entries;
    }
}

function fullEffects(BlockNode $unit): array
{
    $index = InferredFunctionIndex::fromGlobalBlock($unit);
    if ($index === null) {
        throw new RuntimeException('Full index unavailable');
    }
    $result = [];
    foreach ($unit->statements() as $node) {
        if (!$node instanceof FunctionNode) {
            throw new RuntimeException('Not a function unit');
        }
        $key = strtolower($node->name());
        $span = Span::zero();
        $call = new FunctionCallNode(new NameNode('\\' . $key, $span), [], $span);
        $result[$key] = serialize($index->resolve($call));
    }
    ksort($result);

    return $result;
}

function incrementalValues(array $entries): array
{
    $result = [];
    foreach ($entries as $key => $entry) {
        $result[$key] = serialize($entry[0] ?? null);
    }
    ksort($result);

    return $result;
}

function snapshotOf(string $body): DependencySnapshot
{
    return DependencySnapshot::capture('<?php ' . $body) ?? throw new RuntimeException('Uncertified fixture: ' . $body);
}

function updateEffects(DependencySnapshot $old, DependencySnapshot $new, array $entries): array
{
    $dirty = array_fill_keys(invalidated($old, $new), true);
    $retained = array_diff_key(array_intersect_key($entries, $new->functions), $dirty);
    $engine = new IncrementalEffects($new, $retained);

    return [$engine->complete(), count($retained), $engine->computed];
}

function checkEffectSequence(array $versions): void
{
    $old = null;
    $entries = [];
    foreach ($versions as $body) {
        $new = snapshotOf($body);
        $entries = $old === null ? (new IncrementalEffects($new))->complete() : updateEffects($old, $new, $entries)[0];
        if (incrementalValues($entries) !== fullEffects($new->unit)) {
            throw new RuntimeException('Semantic summary differential mismatch: ' . $body);
        }
        $old = $new;
    }
}

function effectCorpus(int $groups, int $depth, string $literal): string
{
    $source = '';
    for ($g = 0; $g < $groups; ++$g) {
        for ($d = 0; $d < $depth; ++$d) {
            $name = 'g' . $g . 'f' . $d;
            $value = $d === $depth - 1 ? ($g === 0 ? $literal : '1234') : '\g' . $g . 'f' . ($d + 1) . '()';
            $source .= 'function ' . $name . '(){return ' . $value . ';} ';
        }
    }

    return $source;
}

$checks = 0;
$base = 'function a(){return \b();} function b(){return \c();} function c(){return 1234;} function d(){return 4444;}';
foreach ([
    [$base, str_replace('1234', 'true', $base), str_replace('1234', 'null', $base), $base],
    [$base, str_replace('\c()', '\d()', $base), $base],
    [$base, $base . ' function e(){return true;}', $base],
    [$base, str_replace(' function d(){return 4444;}', '', $base), $base],
    ['function a(){return \b();} function b(){return \a();}', 'function a(){return \b();} function b(){return true;}', 'function a(){return \b();} function b(){return \a();}'],
    ['function a(){return \a();}', 'function a(){return true;}'],
    [effectCorpus(1, 17, '1234'), effectCorpus(1, 17, 'true'), effectCorpus(1, 17, 'null')],
    [effectCorpus(1, 16, '1234'), effectCorpus(1, 16, 'true')],
    ['function A(){return \B();} function B(){return 1234;}', 'function A(){return \B();} function B(){return true;}'],
] as $versions) {
    checkEffectSequence($versions);
    $checks += count($versions);
}

$probe = snapshotOf(effectCorpus(1, 17, 'true'));
$entries = (new IncrementalEffects($probe))->complete();
if ($entries['g0f0'] !== null || $entries['g0f1'][1] !== 16
    || !$entries['g0f1'][0]->returnType->contains(AbstractTypeKind::True_)) {
    throw new RuntimeException('Propagation budget or type not preserved');
}

$unsupported = [
    'function a(){return \missing();}',
    'function a($x){return $x;}',
    'function a(){return __LINE__;}',
    'function a(){return $f();}',
    'function a(){return 1234;} function A(){return true;}',
    'namespace X; function a(){return 1234;}',
    'class C { function a(){return true;} }',
    'function a(){return 1234;} echo a();',
    'function a(){return 1234;',
    'function a(){return \a(1);}',
];
foreach ($unsupported as $body) {
    if (DependencySnapshot::capture('<?php ' . $body) !== null) {
        throw new RuntimeException('Unsafe certification');
    }
}

mt_srand(60419);
for ($i = 0; $i < 128; ++$i) {
    $groups = mt_rand(2, 8);
    $depth = mt_rand(2, 20);
    checkEffectSequence([effectCorpus($groups, $depth, '1234'), effectCorpus($groups, $depth, 'true'), effectCorpus($groups, $depth, 'null')]);
    $checks += 3;
}

$report = [];
foreach ([32, 128, 192] as $size) {
    $groups = intdiv($size, 16);
    $times = ['full' => [], 'incremental' => []];
    for ($round = 0; $round < 6; ++$round) {
        foreach ($round % 2 === 0 ? ['full', 'incremental'] : ['incremental', 'full'] as $variant) {
            $old = snapshotOf(effectCorpus($groups, 16, '1234'));
            $entries = (new IncrementalEffects($old))->complete();
            $parser = new PhpParser();
            $config = new ParseConfig(bind: false, typeCheck: false, targetVersion: PhpVersion::Php86);
            $start = hrtime(true);
            for ($i = 0; $i < 12; ++$i) {
                $body = effectCorpus($groups, 16, $i % 2 === 0 ? 'true' : 'null');
                if ($variant === 'incremental') {
                    $new = snapshotOf($body);
                    [$entries, $retained, $computed] = updateEffects($old, $new, $entries);
                    if ($retained !== $size - 16 || $computed !== 16) {
                        throw new RuntimeException('Unexpected recomputation');
                    }
                    $old = $new;
                } else {
                    $unit = $parser->parse('<?php ' . $body, $config)->ast;
                    if (!$unit instanceof BlockNode) {
                        throw new RuntimeException('Missing full AST');
                    }
                    $full = fullEffects($unit);
                }
            }
            $times[$variant][] = (hrtime(true) - $start) / 1e6;
            if ($variant === 'incremental' && incrementalValues($entries) !== fullEffects($old->unit)) {
                throw new RuntimeException('Timed differential mismatch');
            }
        }
    }
    $report[$size] = ['recomputed' => 16, 'retained' => $size - 16, 'times_ms' => $times];
}
echo json_encode(['php' => PHP_VERSION, 'summary_versions' => $checks, 'rejected_units' => count($unsupported), 'workloads' => $report], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
