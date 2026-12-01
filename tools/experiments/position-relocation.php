<?php

declare(strict_types=1);

require __DIR__ . '/../quality/bootstrap.php';

use KaririCode\Parser\AST\Decl\ClassNode;
use KaririCode\Parser\AST\Decl\EnumNode;
use KaririCode\Parser\AST\Decl\FunctionNode;
use KaririCode\Parser\AST\Decl\InterfaceNode;
use KaririCode\Parser\AST\Decl\TraitNode;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\AST\Stmt\BlockNode;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Lexer\PhpLexer;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ParseResult;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PositionEncoding;
use KaririCode\Parser\Integration\LspDiagnosticBridge;
use KaririCode\Parser\ValueObject\Token;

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
        $this->snapshot = self::lex($source);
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

    public function edit(int $start, int $end, string $replacement): ParseResult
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
            $this->snapshot = self::lex($next);
        }

        return $this->result;
    }

    private function tryRegion(string $next, int $start, int $end, string $replacement): ?ParseResult
    {
        if (!$this->result->ast instanceof BlockNode || !$this->result->diagnostics->isEmpty()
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

function identity(ParseResult $r): string
{
    return serialize([$r->ast, $r->diagnostics->all(), $r->diagnostics->isTruncated()]);
}

function applyEdit(string $source, int $start, int $end, string $text): string
{
    return substr($source, 0, $start) . $text . substr($source, $end);
}

$config = new ParseConfig(bind: false, typeCheck: false, targetVersion: PhpVersion::Php86);
$parser = new PhpParser();
$fixtures = [
    ["function a(){return 111;}\nfunction b(){return 222;}", '222', '333', true],
    ["class A { function f(){ return 111; } }\nclass B { function f(){ return 222; } }", '222', '333', true],
    ["trait T { function f(){return 111;} }\nclass A { use T; }", '111', '222', true],
    ["interface I { const X = 111; }\nenum E { case A; }", '111', '222', true],
    ["function a(){return 'x;y';}\nfunction b(){return 222;}", 'x;y', 'a;b', true],
    ["function a(){/* x;y */return 111;}\nfunction b(){return 222;}", 'x;y', 'a;b', true],
    ["function a(){return 111;}\nfunction b(){return 222;}", '222', '4444', true],
    ["function a(){return 111;}\nfunction b(){return 222;}", '222', '/*x', false],
    ["function a(){return 111;}\nfunction b(){return 222;}", '222', '?>x', false],
    ["#[A] function a(){return 111;}\nfunction b(){return 222;}", '222', '333', false],
    ["namespace A;\nfunction a(){return 111;}", '111', '222', false],
    ["function a(){return 111;}\necho 222;", '111', '222', false],
    ["function a(){return 111;}\nfunction b(){return 222;}", '111', "1\n1", false],
    ["function a(){return 111;} function b(){return 222;}", '111', '123456', true],
    ["function a(){return 111;}\nfunction b(){return 222;}", '111', "1 +\n 2", true],
    ["function a(){return 111;}\nfunction b(){return 222;}", '111', '1', true],
    ["function a(){return 'é';}\r\nfunction b(){return '😀';}", 'é', '😀abc', true],
    ["function a(){return 'é';} function b(){return '😀';}", 'é', 'x', true],
    ["function a(){/*hello*/return 111;}\nfunction b(){return 222;}", 'hello', "line\r\nother", true],
    ["function a(){return 111;}\nfunction b(){return 222;}", '111;}', '1;}  ', false],
];
$hits = 0;
$fallbacks = 0;
foreach ($fixtures as [$body, $needle, $replacement, $expected]) {
    $source = "<?php\n" . $body . "\n";
    $a = strpos($source, $needle);
    if ($a === false) {
        throw new RuntimeException('Missing fixture needle');
    }
    $b = $a + strlen($needle);
    $session = new RegionSession($parser, $config, $source);
    $result = $session->edit($a, $b, $replacement);
    if (identity($result) !== identity($parser->parse(applyEdit($source, $a, $b, $replacement), $config))
        || ($session->hits === 1) !== $expected) {
        throw new RuntimeException('Fixture mismatch: ' . $body . ' / ' . $replacement);
    }
    $hits += $session->hits;
    $fallbacks += $session->fallbacks;
}
$sequence = "<?php\nfunction a(){return 111;}\nfunction b(){return 222;}\nfunction c(){return 333;}\n";
$session = new RegionSession($parser, $config, $sequence);
foreach ([['222', '44444'], ['111', '555'], ['333', '666'], ['44444', '777'], ['777', '/*x'], ['/*x', '888']] as [$needle, $text]) {
    $offset = strpos($sequence, $needle);
    if ($offset === false) {
        throw new RuntimeException('Missing sequential edit');
    }
    $end = $offset + strlen($needle);
    $sequence = applyEdit($sequence, $offset, $end, $text);
    if (identity($session->edit($offset, $end, $text)) !== identity($parser->parse($sequence, $config))) {
        throw new RuntimeException('Sequential snapshot mismatch');
    }
}
$hits += $session->hits;
$fallbacks += $session->fallbacks;
mt_srand(17031);
$seed = "<?php\nfunction a(){ return 'x;y'; }\nclass B { function f(){ /*comment*/ return 123; } }\nfunction c(){return 345;}\n";
$atoms = ['', ';', '}', '{', '/*', '*/', '?>', '<?', '123', '"', "'", "\n", 'abc'];
for ($i = 0; $i < 512; ++$i) {
    $a = mt_rand(0, strlen($seed));
    $b = min(strlen($seed), $a + mt_rand(0, 5));
    $text = $atoms[mt_rand(0, count($atoms) - 1)];
    $session = new RegionSession($parser, $config, $seed);
    if (identity($session->edit($a, $b, $text)) !== identity($parser->parse(applyEdit($seed, $a, $b, $text), $config))) {
        throw new RuntimeException('Fuzz mismatch at ' . $i);
    }
    $hits += $session->hits;
    $fallbacks += $session->fallbacks;
}
$report = [];
foreach ([32, 128, 512] as $size) {
    $source = "<?php\n";
    for ($i = 0; $i < $size; ++$i) {
        $source .= 'function f' . $i . "(){ return 12345; }\n";
    }
    $offset = strrpos($source, '12345');
    if ($offset === false) {
        throw new RuntimeException('Missing benchmark edit');
    }
    $times = ['full' => [], 'region' => []];
    for ($round = 0; $round < 4; ++$round) {
        foreach ($round % 2 === 0 ? ['full', 'region'] : ['region', 'full'] as $variant) {
            $session = new RegionSession($parser, $config, $source);
            $session->verifyLsp = false;
            $current = $source;
            $length = 5;
            $start = hrtime(true);
            for ($i = 0; $i < 12; ++$i) {
                $text = $i % 2 === 0 ? '9876543' : '12';
                if ($variant === 'region') {
                    $session->edit($offset, $offset + $length, $text);
                } else {
                    $current = substr_replace($current, $text, $offset, $length);
                    $parser->parse($current, $config);
                }
                $length = strlen($text);
            }
            $times[$variant][] = (hrtime(true) - $start) / 1e6;
            if ($variant === 'region' && $session->hits !== 12) {
                throw new RuntimeException('Unexpected benchmark fallback');
            }
        }
    }
    $report[$size] = $times;
}
echo json_encode(['php' => PHP_VERSION, 'identity_cases' => count($fixtures) + 512 + 6, 'hits' => $hits, 'fallbacks' => $fallbacks, 'workloads' => $report], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
