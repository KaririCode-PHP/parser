<?php

declare(strict_types=1);

// Exact research implementations extracted from G.2, G.4 and G.6.
// Only identity helper names changed to avoid a collision.

use KaririCode\Parser\Core\AST\Decl\ClassNode;
use KaririCode\Parser\Core\AST\Decl\EnumNode;
use KaririCode\Parser\Core\AST\Decl\FunctionNode;
use KaririCode\Parser\Core\AST\Decl\InterfaceNode;
use KaririCode\Parser\Core\AST\Decl\TraitNode;
use KaririCode\Parser\Core\AST\Expr\FunctionCallNode;
use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\ReturnNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\AbstractTypeKind;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\PositionEncoding;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Integration\LspDiagnosticBridge;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\AutomaticFunctionEffects;
use KaririCode\Parser\Core\Semantic\CallGraphBuilder;
use KaririCode\Parser\Core\Semantic\FunctionEffectSummary;
use KaririCode\Parser\Core\Semantic\InferredFunctionIndex;
use KaririCode\Parser\Core\Semantic\InterproceduralCallGraph;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ParseResult;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;

/** @return array{list<Token>, DiagnosticBag} */
function fullLex(string $source): array
{
    $bag = new DiagnosticBag();

    return [iterator_to_array((new PhpLexer())->tokens($source, $bag), false), $bag];
}

/**
 * Research-only lexical restart at a real semicolon token in PHP mode.
 * No claim of parser-level statement boundary or suffix convergence.
 * Relex the entire remaining suffix; never reuse diagnostics.
 */
final class LexicalRestartSlice
{
    private string $source;
    private array $tokens;
    private DiagnosticBag $bag;
    public int $restarts = 0;
    public int $fallbacks = 0;
    public int $reused = 0;

    public function __construct(string $source)
    {
        $this->source = $source;
        [$this->tokens, $this->bag] = fullLex($source);
    }

    public function edit(int $start, int $end, string $text): array
    {
        if ($start < 0 || $end < $start || $end > strlen($this->source)) {
            throw new InvalidArgumentException('Invalid byte edit');
        }
        $next = substr($this->source, 0, $start) . $text . substr($this->source, $end);
        $checkpoint = $this->bag->isEmpty() ? $this->checkpoint($start) : null;
        $this->source = $next;
        if ($checkpoint !== null) {
            [$index, $offset] = $checkpoint;
            $bag = new DiagnosticBag();
            $suffix = iterator_to_array((new PhpLexer())->fragment($next, $offset, $bag), false);
            if ($bag->isEmpty()) {
                $this->tokens = [...array_slice($this->tokens, 0, $index + 1), ...$suffix];
                $this->bag = $bag;
                ++$this->restarts;
                $this->reused += $index + 1;

                return [$this->tokens, $this->bag];
            }
        }

        ++$this->fallbacks;
        [$this->tokens, $this->bag] = fullLex($next);

        return [$this->tokens, $this->bag];
    }

    /** @return array{int, int}|null */
    private function checkpoint(int $start): ?array
    {
        $checkpoint = null;
        foreach ($this->tokens as $i => $token) {
            if ($token->span->end->offset >= $start) {
                break;
            }
            if ($token->kind === TokenKind::Semicolon && $token->lexeme === ';') {
                $checkpoint = [$i, $token->span->end->offset];
            }
        }

        return $checkpoint;
    }
}

function lexicalIdentity(array $result): string
{
    [$tokens, $bag] = $result;

    return serialize([$tokens, $bag->all(), $bag->isTruncated()]);
}


/**
 * Research only: clean top-level named declarations without attributes.
 * Reuse the unchanged prefix AST; reparse the changed and shifted suffix.
 * Independently project old suffix token positions and require exact equality.
 * Never mutate or pretend to relocate existing immutable suffix AST nodes.
 */
final class RegionSession
{
    private ParseResult $result;
    private string $source;
    private ?array $snapshot = null;
    public int $hits = 0;
    public int $fallbacks = 0;
    public int $reusedPrefix = 0;
    public int $relocatedTokens = 0;
    public bool $verifyLsp = true;

    public function __construct(private readonly PhpParser $parser, private readonly ParseConfig $config, string $source)
    {
        $this->source = $source;
        $this->result = $parser->parse($source, $config);
        $this->refreshSnapshot();
    }

    private static function eligible(Node $node): bool
    {
        return ($node instanceof FunctionNode || $node instanceof ClassNode || $node instanceof TraitNode || $node instanceof InterfaceNode || $node instanceof EnumNode)
            && $node->name() !== '' && $node->attributeGroups() === [];
    }

    private static function lex(string $source, ?int $offset = null): ?array
    {
        $bag = new DiagnosticBag();
        $lexer = new PhpLexer();
        $tokens = iterator_to_array($offset === null ? $lexer->tokens($source, $bag) : $lexer->fragment($source, $offset, $bag), false);

        return $bag->isEmpty() ? $tokens : null;
    }

    /** @return array{list<Token>, list<Token>, list<Token>}|null */
    private static function partition(array $tokens, int $start, int $end): ?array
    {
        $before = [];
        $inside = [];
        $after = [];
        foreach ($tokens as $token) {
            $a = $token->span->start->offset;
            $b = $token->span->end->offset;
            if ($token->kind === TokenKind::Eof || $a >= $end) {
                $after[] = $token;
            } elseif ($b <= $start) {
                $before[] = $token;
            } elseif ($a >= $start && $b <= $end) {
                $inside[] = $token;
            } else {
                return null;
            }
        }

        return [$before, $inside, $after];
    }

    public function edit(int $start, int $end, string $replacement, ?array $lexed = null): ParseResult
    {
        if ($start < 0 || $end < $start || $end > strlen($this->source)) {
            throw new InvalidArgumentException('Invalid byte edit');
        }
        $next = substr($this->source, 0, $start) . $replacement . substr($this->source, $end);
        $candidate = $this->tryRegion($next, $start, $end, $replacement);
        $this->source = $next;
        if ($candidate !== null) {
            ++$this->hits;
            $this->result = $candidate;
        } else {
            ++$this->fallbacks;
            $this->result = $this->parser->parse($next, $this->config);
            $this->refreshSnapshot($lexed);
        }

        return $this->result;
    }

    private function refreshSnapshot(?array $lexed = null): void
    {
        $this->snapshot = null;
        if (!$this->result->ast instanceof BlockNode || !$this->result->diagnostics->isEmpty()
            || strlen($this->source) > 65536 || !str_starts_with($this->source, "<?php\n")) {
            return;
        }
        foreach ($this->result->ast->statements() as $node) {
            if (!self::eligible($node)) {
                return;
            }
        }
        $this->snapshot = $lexed === null ? self::lex($this->source) : ($lexed[1]->isEmpty() ? $lexed[0] : null);
    }

    private function tryRegion(string $next, int $start, int $end, string $replacement): ?ParseResult
    {
        if ($this->snapshot === null || !$this->result->ast instanceof BlockNode || !$this->result->diagnostics->isEmpty()
            || strlen($next) > 65536
            || !str_starts_with($next, "<?php\n")) {
            return null;
        }
        $nodes = $this->result->ast->statements();
        foreach ($nodes as $node) {
            if (!self::eligible($node)) {
                return null;
            }
        }
        foreach ($nodes as $i => $node) {
            $a = $node->span()->start->offset;
            $b = $node->span()->end->offset;
            if ($start <= $a || $end >= $b) {
                continue;
            }
            $newEnd = $b + strlen($replacement) - ($end - $start);
            $suffix = $this->certifySuffix($next, $a, $b, $newEnd);
            if ($suffix === null || count($suffix) !== count($nodes) - $i) {
                return null;
            }
            foreach ($suffix as $j => $replacementNode) {
                if (!self::eligible($replacementNode) || $replacementNode::class !== $nodes[$i + $j]::class) {
                    return null;
                }
            }
            if ($suffix[0]->span()->start->offset !== $a || $suffix[0]->span()->end->offset !== $newEnd) {
                return null;
            }
            $nodes = [...array_slice($nodes, 0, $i), ...$suffix];
            $this->reusedPrefix += $i;
            $root = new BlockNode($nodes, Span::merge($nodes[0]->span(), $nodes[count($nodes) - 1]->span()));

            return new ParseResult(ast: $root, diagnostics: new DiagnosticBag());
        }

        return null;
    }

    /** @return list<Node>|null */
    private function certifySuffix(string $next, int $a, int $oldEnd, int $newEnd): ?array
    {
        if ($this->snapshot === null || $newEnd <= $a) {
            return null;
        }
        $original = self::partition($this->snapshot, $a, $oldEnd);
        if ($original === null || $original[0] === [] || $original[1] === []) {
            return null;
        }
        $previous = $original[0][count($original[0]) - 1];
        if (!in_array($previous->kind, [TokenKind::OpenTag, TokenKind::RightBrace], true)
            || preg_match('/\A[ \t\r\n]*\z/D', substr($next, $previous->span->end->offset, $a - $previous->span->end->offset)) !== 1) {
            return null;
        }
        $suffix = self::lex($next, $a);
        $changed = $suffix === null ? null : self::partition($suffix, $a, $newEnd);
        if ($changed === null || $changed[1] === [] || $changed[0] !== []) {
            return null;
        }
        $last = $changed[1][count($changed[1]) - 1];
        if ($last->kind !== TokenKind::RightBrace || $last->span->end->offset !== $newEnd) {
            return null;
        }

        $oldAnchor = self::positionAt($this->source, $oldEnd);
        $newAnchor = self::positionAt($next, $newEnd);
        $projected = [];
        foreach ($original[2] as $token) {
            $projected[] = new Token($token->kind, $token->lexeme, new Span(
                self::translate($token->span->start, $oldAnchor, $newAnchor),
                self::translate($token->span->end, $oldAnchor, $newAnchor),
            ));
        }
        if (serialize($projected) !== serialize($changed[2])) {
            return null;
        }
        if ($this->verifyLsp && !self::lspMatches($projected, $changed[2], $next)) {
            throw new RuntimeException('LSP coordinate mismatch');
        }

        $padding = preg_replace('/[^\n]/', ' ', substr($next, 6, $a - 6));
        $fragment = "<?php\n" . $padding . substr($next, $a);
        $fragmentTokens = self::lex($fragment);
        $isolated = $fragmentTokens === null ? null : self::partition($fragmentTokens, $a, $newEnd);
        if ($isolated === null || serialize([$isolated[1], $isolated[2]]) !== serialize([$changed[1], $changed[2]])) {
            return null;
        }
        $parsed = $this->parser->parse($fragment, $this->config);
        if (!$parsed->ast instanceof BlockNode || !$parsed->diagnostics->isEmpty() || $parsed->ast->statements() === []) {
            return null;
        }
        // Snapshot is refreshed by edit() on any subsequent rejection.
        $this->snapshot = [...$original[0], ...$changed[1], ...$changed[2]];
        $this->relocatedTokens += count($projected);

        return $parsed->ast->statements();
    }

    private static function positionAt(string $source, int $offset): Position
    {
        $prefix = substr($source, 0, $offset);
        $last = strrpos($prefix, "\n");

        return new Position(1 + substr_count($prefix, "\n"), $last === false ? $offset : $offset - $last - 1, $offset);
    }

    private static function translate(Position $p, Position $old, Position $new): Position
    {
        return new Position(
            $p->line + $new->line - $old->line,
            $p->column + ($p->line === $old->line ? $new->column - $old->column : 0),
            $p->offset + $new->offset - $old->offset,
        );
    }

    /** @param list<Token> $projected
     * @param list<Token> $observed
     */
    private static function lspMatches(array $projected, array $observed, string $source): bool
    {
        $left = new DiagnosticBag();
        $right = new DiagnosticBag();
        foreach (array_slice($projected, 0, 16) as $i => $token) {
            $left->hint(code: 9600, pass: PassKind::Parse, message: 'coordinate probe', span: $token->span);
            $right->hint(code: 9600, pass: PassKind::Parse, message: 'coordinate probe', span: $observed[$i]->span);
        }
        $bridge = new LspDiagnosticBridge();
        foreach (PositionEncoding::cases() as $encoding) {
            if ($bridge->toLsp($left, $source, $encoding) !== $bridge->toLsp($right, $source, $encoding)) {
                return false;
            }
        }

        return true;
    }
}

function syntaxIdentity(ParseResult $r): string
{
    return serialize([$r->ast, $r->diagnostics->all(), $r->diagnostics->isTruncated()]);
}

function applyEdit(string $source, int $start, int $end, string $text): string
{
    return substr($source, 0, $start) . $text . substr($source, $end);
}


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

    public static function capture(string $source, ?ParseResult $parsed = null): ?self
    {
        if (strlen($source) > 65536) {
            return null;
        }
        $parsed ??= (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false, targetVersion: PhpVersion::Php86));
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
