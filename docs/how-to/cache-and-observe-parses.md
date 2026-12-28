# How to cache trees and observe parses

Reuse the tree of a source you have parsed before, in the parser's own memory
with `optimize: true` or in a cache your processes share with
`KaririCodeCacheBridge`, and report how long each pass takes to your metrics
with `KaririCodeEventDispatcherBridge`. Both bridges take any object with the
methods they call, so no cache or event package is required.

## Reuse trees within a process

With `optimize: true`, a parser keeps the trees of the sources it parsed
without a diagnostic, and a parse of the same source text returns the same
tree without lexing or parsing it again:

```php
use KaririCode\Parser\Core\Optimization\AstCache;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;

$parser = new PhpParser(cache: new AstCache(capacity: 256));
$config = new ParseConfig(optimize: true);
$source = '<?php function total(array $items): int { return array_sum($items); }';

$first = $parser->parse($source, $config);
$second = $parser->parse($source, $config);

assert($second->ast === $first->ast);                          // the same tree
assert(array_keys($second->passTimings) === ['Optimize']);     // no Lex, no Parse
```

The cache keeps the most recently used trees, 32 by default; a capacity of 0
turns it off. What it does not do:

- It stores only trees whose lexing and parsing produced no diagnostic, so a
  hit never hides a syntax error.
- The binder and the type checker, when the parser has them, run on every
  parse, hit or not: their results depend on the configuration.
- A parse with resource limits does not use it.

Trees are immutable, so two results can share one.

## Share trees between processes

`KaririCodeCacheBridge` keeps the trees in a cache of its own and, when you
give it one, in an external cache: any object with `get($key, $default)` and
`set($key, $value)`, such as a PSR-16 cache. The external cache must store
objects as it is given them. A serializing cache does when it may rebuild the
classes of the tree: with `kariricode/cache`, pass those of `Core\AST`, `Enum`
and `ValueObject` to its `PhpSerializer`, or each read is a miss. Here an array
stands in for it:

```php
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Integration\KaririCodeCacheBridge;

$shared = new class {
    /** @var array<string, mixed> */
    public array $items = [];

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->items[$key] ?? $default;
    }

    public function set(string $key, mixed $value, mixed $ttl = null): bool
    {
        $this->items[$key] = $value;

        return true;
    }
};

function treeOf(string $source, PhpParser $parser, KaririCodeCacheBridge $cache): ?Node
{
    $ast = $cache->get($source);

    if ($ast === null) {
        $result = $parser->parse($source);
        $ast = $result->ast;

        if ($ast !== null && ! $result->hasErrors()) {
            $cache->put($source, $ast);
        }
    }

    return $ast;
}

$source = '<?php echo strtoupper($name);';

$tree = treeOf($source, new PhpParser(), new KaririCodeCacheBridge($shared));

// Another process: another parser and another bridge, the same shared cache.
$again = treeOf($source, new PhpParser(), new KaririCodeCacheBridge($shared));

assert($tree !== null && $again !== null);
assert(count($shared->items) === 1);
assert(str_starts_with(array_key_first($shared->items), 'parser.'));
```

The bridge stores trees, not diagnostics, so `treeOf()` stores only trees of
sources without errors; a tool that reports errors parses again when it needs
them. The key is `parser.` and the SHA-224 of a format version and the source:
no source can be written to collide with another's key, and a release that
changes the format of the trees uses new keys, so the old entries are not read.
A tree that nests deeper than 512 levels stays in the bridge's own cache, out of
the external one. Writing a tree out walks it once, which takes about a sixth
of the time the tree took to parse
([SPEC-004 §5.9](../SPEC/SPEC-004-performance-optimisation-catalogue.md)).

## Report the time of each pass

Every `ParseResult` has the milliseconds each pass took, by the name of its
`PassKind`. `KaririCodeEventDispatcherBridge` sends them as `PassCompleted`
events to any object with `dispatch($event)`, such as a PSR-14 dispatcher:

```php
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Event\PassCompleted;
use KaririCode\Parser\Integration\KaririCodeEventDispatcherBridge;

$dispatcher = new class {
    /** @var list<object> */
    public array $events = [];

    public function dispatch(object $event): object
    {
        $this->events[] = $event;

        return $event;
    }
};

$result = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse('<?php echo 1;');

assert($result->timing(PassKind::Parse) > 0.0);

(new KaririCodeEventDispatcherBridge($dispatcher))->emitResult($result);

$passes = array_map(static fn (PassCompleted $event): string => $event->pass->name, $dispatcher->events);

assert($passes === ['Lex', 'Parse', 'Bind', 'TypeCheck']);
assert($dispatcher->events[1]->diagnosticCount === 0);
```

There is one event per pass the result timed, in the order of `PassKind`,
with the number of diagnostics that pass reported. A listener can turn them
into a histogram per pass, which shows where the time of a slow file goes. A
parse stopped by a resource limit does not promise a timing for every pass.

## Related

- [ADR-009](../ADR/ADR-009-optimize-pass-ast-memoization.md): what
  `optimize` caches and why only clean trees.
- [`AstCache`](../../src/Core/Optimization/AstCache.php),
  [`KaririCodeCacheBridge`](../../src/Integration/KaririCodeCacheBridge.php)
  and [`KaririCodeEventDispatcherBridge`](../../src/Integration/KaririCodeEventDispatcherBridge.php)
  in the API reference.
- The [Ecosystem](../usage.md#ecosystem) section of the usage guide: every
  bridge and what it expects.
