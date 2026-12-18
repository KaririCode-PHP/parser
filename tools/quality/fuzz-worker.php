<?php

declare(strict_types=1);

// Only parses bytes from stdin. Never evaluates the input.
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use KaririCode\Parser\Core\AST\Expr\BinaryNode;
use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Expr\UnaryNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ParseResult;
use KaririCode\Parser\ValueObject\ResourceLimits;

function snapshot(ParseResult $result): string
{
    $hash = hash_init('sha256');
    $stack = $result->ast === null ? [] : [$result->ast];

    while ($stack !== []) {
        /** @var Node $node */
        $node = array_pop($stack);
        $children = $node->children();
        $span = $node->span();
        $payload = match (true) {
            $node instanceof LiteralNode => [$node->literalKind()->name, $node->value()],
            $node instanceof VariableNode => [$node->name()],
            $node instanceof BinaryNode, $node instanceof UnaryNode => [$node->operator()->name],
            default => [],
        };
        hash_update($hash, serialize([$node->kind()->name, $span->start->offset, $span->end->offset, count($children), $payload]));

        foreach (array_reverse($children) as $child) {
            $stack[] = $child;
        }
    }

    foreach ($result->diagnostics->all() as $diagnostic) {
        if ($diagnostic->code < 9500 || $diagnostic->code > 9999) {
            throw new RuntimeException('Diagnostic outside reserved block');
        }

        hash_update($hash, serialize([$diagnostic->code, $diagnostic->severity->name, $diagnostic->pass->name, $diagnostic->message, $diagnostic->span->start->offset, $diagnostic->span->end->offset]));
    }

    if ($result->diagnostics->count() > 1001 || ($result->ast === null && !$result->hasErrors())) {
        throw new RuntimeException('Diagnostic budget or rejection invariant violated');
    }

    return hash_final($hash);
}

$source = stream_get_contents(STDIN, 65537);
if ($source === false || strlen($source) > 65536) {
    throw new RuntimeException('Worker input exceeds harness ceiling');
}
$config = new ParseConfig(limits: new ResourceLimits(maxSourceBytes: 65536, maxTokens: 4096, maxNodes: 4096, maxTreeDepth: 128, maxRecursionDepth: 128));
$parser = new PhpParser();
$first = $parser->parse($source, $config);
$second = $parser->parse($source, $config);

if (($first->ast === null) !== ($second->ast === null) || snapshot($first) !== snapshot($second)) {
    throw new RuntimeException('Non-deterministic parse result');
}

if ($parser->parse('<?php echo 1;', $config)->hasErrors()) {
    throw new RuntimeException('Parser cannot be reused after adversarial input');
}

echo json_encode(['status' => 'ok', 'rejected' => $first->ast === null, 'errors' => $first->diagnostics->errorCount()], JSON_THROW_ON_ERROR), "\n";
