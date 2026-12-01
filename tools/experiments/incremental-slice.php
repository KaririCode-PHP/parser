<?php

declare(strict_types=1);

require __DIR__ . '/../quality/bootstrap.php';

use KaririCode\Parser\AST\Stmt\BlockNode;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ParseResult;
use KaririCode\Parser\ValueObject\Span;

/**
 * Research only: a closed grammar of independent top-level assignments,
 * LF line endings, positive decimal integers, equal-width line replacement.
 * All other edits reparse fully. No semantic reuse or public API change.
 */
final class IncrementalSlice
{
    private const string LINE = '/\A\$[a-z][a-z0-9]* = [1-9][0-9]*;\z/D';

    private ParseResult $result;
    private array $lines;
    private bool $certified;
    public int $hits = 0;
    public int $fallbacks = 0;

    public function __construct(private readonly PhpParser $parser, private readonly ParseConfig $config, string $source)
    {
        $this->lines = explode("\n", $source);
        $this->result = $this->parser->parse($source, $this->config);
        $this->certified = $this->certify();
    }

    private function certify(): bool
    {
        if ($this->lines[0] !== '<?php' || end($this->lines) !== '' || !$this->result->ast instanceof BlockNode || !$this->result->diagnostics->isEmpty()) {
            return false;
        }

        foreach (array_slice($this->lines, 1, -1) as $line) {
            if (preg_match(self::LINE, $line) !== 1) {
                return false;
            }
        }

        return count($this->result->ast->statements()) === count($this->lines) - 2;
    }

    public function replace(int $line, string $replacement): ParseResult
    {
        if ($line < 1 || $line >= count($this->lines) - 1) {
            throw new InvalidArgumentException('Not a statement line');
        }

        $old = $this->lines[$line];
        $this->lines[$line] = $replacement;
        if ($this->certified && $this->result->ast instanceof BlockNode && strlen($old) === strlen($replacement) && preg_match(self::LINE, $replacement) === 1) {
            // Whitespace-only prefix keeps byte, line and column coordinates
            // without lexing or parsing the preceding statement tokens.
            $prefix = implode("\n", array_slice($this->lines, 1, $line - 1));
            $padding = $line === 1 ? '' : preg_replace('/[^\n]/', ' ', $prefix) . "\n";
            $fragment = $this->parser->parse("<?php\n" . $padding . $replacement . "\n", $this->config);
            if ($fragment->ast instanceof BlockNode && $fragment->diagnostics->isEmpty() && count($fragment->ast->statements()) === 1) {
                $nodes = $this->result->ast->statements();
                $nodes[$line - 1] = $fragment->ast->statements()[0];
                $root = new BlockNode($nodes, Span::merge($nodes[0]->span(), $nodes[count($nodes) - 1]->span()));
                ++$this->hits;
                $this->result = new ParseResult(ast: $root, diagnostics: new DiagnosticBag());

                return $this->result;
            }
        }

        ++$this->fallbacks;
        $source = implode("\n", $this->lines);
        $this->lines = explode("\n", $source);
        $this->result = $this->parser->parse($source, $this->config);
        $this->certified = $this->certify();

        return $this->result;
    }
}

function identity(ParseResult $r): string
{
    return serialize([$r->ast, $r->diagnostics->all(), $r->diagnostics->isTruncated()]);
}

function sourceOf(int $size): string
{
    $s = "<?php\n";
    for ($i = 0; $i < $size; ++$i) {
        $s .= '$v' . $i . " = 12345;\n";
    }

    return $s;
}

$config = new ParseConfig(bind: false, typeCheck: false, targetVersion: PhpVersion::Php86);
$parser = new PhpParser();
$report = [];
foreach ([64, 256, 1024] as $size) {
    $source = sourceOf($size);
    $lines = explode("\n", $source);
    $edits = [];
    for ($i = 0; $i < 24; ++$i) {
        $line = 1 + (($i * 127) % $size);
        $edits[] = [$line, '$v' . ($line - 1) . ' = ' . (23456 + $i) . ';'];
    }
    $session = new IncrementalSlice($parser, $config, $source);
    foreach ($edits as [$line, $replacement]) {
        $lines[$line] = $replacement;
        if (identity($session->replace($line, $replacement)) !== identity($parser->parse(implode("\n", $lines), $config))) {
            throw new RuntimeException('Identity mismatch at size ' . $size . ' line ' . $line);
        }
    }
    if ($session->hits !== count($edits)) {
        throw new RuntimeException('Expected certified edits to reuse AST');
    }
    $times = ['full' => [], 'incremental' => []];
    for ($round = 0; $round < 6; ++$round) {
        foreach ($round % 2 === 0 ? ['full', 'incremental'] : ['incremental', 'full'] as $variant) {
            $lines = explode("\n", $source);
            $session = new IncrementalSlice($parser, $config, $source);
            $start = hrtime(true);
            foreach ($edits as [$line, $replacement]) {
                if ($variant === 'incremental') {
                    $session->replace($line, $replacement);
                } else {
                    $lines[$line] = $replacement;
                    $parser->parse(implode("\n", $lines), $config);
                }
            }
            $times[$variant][] = (hrtime(true) - $start) / 1e6;
        }
    }
    $report[$size] = ['edits' => count($edits), 'full_ms' => $times['full'], 'incremental_ms' => $times['incremental']];
}
$fallbacks = 0;
foreach (['$v0 = 1;', '$v0 = "123";', '$v0 = 12345', '$v0 = /*x*/1;', '$v0 = 12345; ?>', '$v0 = 01234;', "\$v0 = 12345;\n\$extra = 1;", '$v0 = ;'] as $replacement) {
    $source = sourceOf(64);
    $lines = explode("\n", $source);
    $session = new IncrementalSlice($parser, $config, $source);
    $lines[1] = $replacement;
    if (identity($session->replace(1, $replacement)) !== identity($parser->parse(implode("\n", $lines), $config)) || $session->fallbacks !== 1) {
        throw new RuntimeException('Fallback mismatch');
    }
    ++$fallbacks;
}
echo json_encode(['php' => PHP_VERSION, 'certified_edits' => 72, 'fallback_cases' => $fallbacks, 'workloads' => $report], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
