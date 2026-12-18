# How to parse untrusted code

Bound what one parse of code you did not write may use (bytes, tokens, nodes,
depth and time), stop it when the request that asked for it is cancelled, and
move it to a separate process when you need limits the parser cannot enforce
by itself. Use this for code that arrives over the network: an upload, a paste
in a web form, a request to a language server you expose.

## Set limits

Limits are off by default. Pass a `ResourceLimits` in the `ParseConfig` to
turn them on:

```php
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;

$config = new ParseConfig(limits: new ResourceLimits(
    maxSourceBytes: 1_048_576,
    maxTokens: 100_000,
    maxNodes: 100_000,
    maxTreeDepth: 256,
    maxRecursionDepth: 256,
    maxDurationMs: 500,
));

$result = (new PhpParser())->parse("<?php echo 'ok';", $config);
assert($result->hasErrors() === false);

$oversized = (new PhpParser())->parse('<?php // ' . str_repeat('x', 2_000_000), $config);

assert($oversized->ast === null);
assert($oversized->diagnostics->errors()[0]->code === 9626);
assert($oversized->diagnostics->errors()[0]->message === 'Resource limit exceeded: source bytes');
```

A parse that exceeds a limit stops, returns a null tree and records diagnostic
9626, whose message names the limit. It does not throw, and it does not return
the part of the tree it had built: a partial tree of an attack is not a tree to
analyse.

| Parameter | What it counts | Default when limits are on |
| --- | --- | --- |
| `maxSourceBytes` | bytes of the source | 16 MiB |
| `maxTokens` | tokens of the lexer, end of file excluded | 500,000 |
| `maxNodes` | nodes the parser builds | 500,000 |
| `maxTreeDepth` | depth of the tree, the root at depth 1 | 1,024 |
| `maxRecursionDepth` | nested statements and expressions being parsed | 1,024 |
| `maxDurationMs` | milliseconds since the parse started | none |
| `cancellationProbe` | a closure asked whether to stop | none |

Without limits, the parser still refuses to nest deeper than 1,024 levels: it
reports the excess as an error and skips the rest of the source. The limits
add the other dimensions, and report any excess as 9626 with a null tree. A
parse with limits does not use the cache of `optimize: true`.

## Stop a parse that is no longer wanted

`cancellationProbe` is a closure the parser calls at its checkpoints: on entry, at
tokens and nodes, inside long lexer loops, and at each node the native binder
and type checker visit. When it returns `true`, the parse stops as if a limit
had been reached:

```php
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;

$checks = 0;
$cancellationProbe = static function () use (&$checks): bool {
    return ++$checks > 50;   // a real probe reads a flag the request sets
};

$result = (new PhpParser())->parse(
    '<?php ' . str_repeat('$total += $price * $quantity;', 100),
    new ParseConfig(limits: new ResourceLimits(cancellationProbe: $cancellationProbe)),
);

assert($result->ast === null);
assert($result->diagnostics->errors()[0]->message === 'Resource limit exceeded: cancelled');
```

The parser calls the probe thousands of times for a file of a few hundred
lines, so it must be cheap (read a flag, compare a clock), and it must not
throw. A language server sets the flag when the client sends `$/cancelRequest`
or a newer version of the document.

## Use one parser per request

A `PhpParser` parses one source at a time. It can be reused for the next
source, but not entered again while it parses: a call to `parse()` from inside
a parse, from a probe or a custom pass, throws `LogicException`. Give each
concurrent request, such as a Fiber or a Swoole coroutine, its own parser.

## Isolate the parse in a process

The limits are cooperative: the parser checks them between units of work, so
they bound what a parse builds, not the memory or the time of a single step,
and they cannot stop code outside the parser. When a bound must hold whatever
happens (a service that parses code from strangers), run the parse in a
separate PHP process with its own `memory_limit` and `max_execution_time`, and
kill it when a wall-clock deadline passes.

The worker reads the source on its standard input and writes the errors as
JSON. Save it as `parse-worker.php` in the directory you start the parent
from:

```php
declare(strict_types=1);

require 'vendor/autoload.php';

use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;

$source = stream_get_contents(STDIN);
$result = (new PhpParser())->parse($source === false ? '' : $source, new ParseConfig(
    limits: new ResourceLimits(maxSourceBytes: 1_048_576, maxDurationMs: 2_000),
));

$errors = [];
foreach ($result->diagnostics->errors() as $error) {
    $errors[] = ['code' => $error->code, 'line' => $error->span->start->line, 'message' => $error->message];
}

echo json_encode(['parsed' => $result->ast !== null, 'errors' => $errors], JSON_THROW_ON_ERROR), PHP_EOL;
```

The parent starts the worker with its limits, sends the source, and kills the
worker if it has not answered in time:

```php
// illustrative: runs where parse-worker.php, the file above, is in the working directory
/**
 * @return array{parsed: bool, errors: list<array{code: int, line: int, message: string}>}|null
 *         null when the worker failed or ran out of time
 */
function parseIsolated(string $source, int $timeoutSeconds = 5): ?array
{
    $process = proc_open(
        [PHP_BINARY, '-d', 'memory_limit=128M', '-d', 'max_execution_time=' . $timeoutSeconds, 'parse-worker.php'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );

    if (! is_resource($process)) {
        return null;
    }

    fwrite($pipes[0], $source);
    fclose($pipes[0]);

    stream_set_blocking($pipes[1], false);
    $output = '';
    $deadline = microtime(true) + $timeoutSeconds;

    while (! feof($pipes[1]) && microtime(true) < $deadline) {
        $read = [$pipes[1]];
        $write = $except = null;
        if (stream_select($read, $write, $except, 0, 100_000) > 0) {
            $output .= (string) fread($pipes[1], 65_536);
        }
    }

    $finished = feof($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    if (! $finished) {
        proc_terminate($process, 9);   // the wall-clock deadline passed
    }

    $exitCode = proc_close($process);

    return $finished && $exitCode === 0 ? json_decode($output, true, flags: JSON_THROW_ON_ERROR) : null;
}

$report = parseIsolated("<?php\necho ;\n");

assert($report === ['parsed' => true, 'errors' => [
    ['code' => 9601, 'line' => 2, 'message' => "Expected expression, got ';' (Semicolon)"],
]]);
```

`max_execution_time` counts the time the worker's script runs, and
`memory_limit` stops it with a fatal error when it allocates more; either way
the worker exits with a status other than 0 and the parent gets `null`. The
deadline of the parent covers what the worker's own limits do not, such as a
worker that waits. What matters is that the process that parses can die
without taking the one that serves with it.

## Related

- [ADR-013](../ADR/ADR-013-streaming-and-resource-budgets.md): the streaming
  cursor, the budgets and why their checks are cooperative.
- [`ResourceLimits`](../../src/ValueObject/ResourceLimits.php) and
  [`ParseConfig`](../../src/ValueObject/ParseConfig.php) in the API
  reference.
- [SECURITY.md](../../SECURITY.md): the threat model of the package.
