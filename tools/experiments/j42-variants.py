"""Generate disposable variants; no production PHP files are changed in Git."""
from pathlib import Path
import re
import sys

root = Path(sys.argv[1])
mode = sys.argv[2]
if mode not in ("kind", "records"):
    raise RuntimeError("Unknown variant")

def once(s, old, new):
    if s.count(old) != 1:
        raise RuntimeError("Unexpected anchor: " + old)
    return s.replace(old, new)

p = root / "Token/TokenCursor.php"
s = p.read_text()
anchor = "    public function consume(): Token\n"
methods = r"""    /** Experimental kind-only read; preserve budgeted checkpoint semantics. */
    public function peekKind(int $offset = 0): TokenKind
    {
        if ($this->budget !== null) {
            return $this->peek($offset)->kind;
        }

        $target = $this->position + $offset;
        if ($target >= $this->nextIndex) {
            $this->fillTo($target);
        }

        $entry = $this->buffer[$target] ?? $this->eof;

        return is_array($entry) ? $entry[0] : $entry->kind;
    }

    public function previousKind(): TokenKind
    {
        $entry = $this->buffer[$this->position - 1] ?? $this->eof;

        return is_array($entry) ? $entry[0] : $entry->kind;
    }

    /** Consume when no Token value escapes to the caller. */
    public function skip(): void
    {
        if ($this->budget !== null) {
            $this->consume();

            return;
        }

        $this->peekKind();
        ++$this->position;
        $this->releaseHistory();
        $this->bag?->tickCascade();
    }

    public function matchKind(TokenKind $kind): bool
    {
        if ($this->budget !== null) {
            return $this->match($kind) !== null;
        }
        if ($this->peekKind() !== $kind) {
            return false;
        }

        $this->skip();

        return true;
    }

    public function expectDiscard(TokenKind $kind): void
    {
        if ($this->budget !== null || $this->peekKind() !== $kind) {
            $this->expect($kind);

            return;
        }

        $this->skip();
    }

"""
# Keep one shared kind/discard implementation in both generated arms.
s = once(s, anchor, methods+anchor)
s = once(s, "return $this->peek()->kind === $kind;", "return $this->peekKind() === $kind;")
s = once(s, "return $this->peek()->kind === TokenKind::Eof;", "return $this->peekKind() === TokenKind::Eof;")
if mode == "records":
    s = once(s, "$token = $this->buffer[$target] ?? $this->eof;", "$token = $this->materializeAt($target);")
    s = once(s, "return $this->buffer[$this->position - 1] ?? $this->eof;", "return $this->materializeAt($this->position - 1);")
    materialize = r"""    /** Materialize at most once per retained slot; never deduplicate identities. */
    private function materializeAt(int $index): Token
    {
        $entry = $this->buffer[$index] ?? $this->eof;
        if ($entry instanceof Token) {
            return $entry;
        }

        [$kind, $lexeme, $startLine, $startCol, $start, $endLine, $endCol, $end] = $entry;

        return $this->buffer[$index] = new Token(
            kind: $kind,
            lexeme: $lexeme,
            span: new Span(
                new Position(line: $startLine, column: $startCol, offset: $start),
                new Position(line: $endLine, column: $endCol, offset: $end),
            ),
        );
    }

"""
    s = once(s, "    private function releaseHistory(): void\n", materialize+"    private function releaseHistory(): void\n")
p.write_text(s)

total = 0
for name in ["Parser/PhpParser.php", "Parser/Pratt/ExpressionParser.php", "Parser/Recovery/ErrorRecovery.php"]:
    p = root / name
    s = p.read_text()
    substitutions = [
        (r"\$cursor->current\(\)->kind", "$cursor->peekKind()"),
        (r"\$cursor->peek\((\d+)\)->kind", r"$cursor->peekKind(\1)"),
        (r"\$cursor->previous\(\)->kind", "$cursor->previousKind()"),
        (r"(?m)^(\s*)\$cursor->consume\(\);$", r"\1$cursor->skip();"),
        (r"(?m)^(\s*)\$cursor->expect\((TokenKind::\w+)\);$", r"\1$cursor->expectDiscard(\2);"),
        (r"\$cursor->match\((TokenKind::\w+)\) !== null", r"$cursor->matchKind(\1)"),
        (r"\$cursor->match\((TokenKind::\w+)\) === null", r"!$cursor->matchKind(\1)"),
    ]
    for pattern, replacement in substitutions:
        s, count = re.subn(pattern, replacement, s)
        total += count
    if name == "Parser/PhpParser.php" and mode == "records":
        s = once(s, "foreach ($this->lexer->tokens(source: $source, bag: $probe) as $token)", "foreach ($this->lexer->compactTokens(source: $source, bag: $probe) as $token)")
    p.write_text(s)
if total < 40:
    raise RuntimeError("Insufficient consumer migration")
print("Kind/discard call sites:", total)

if mode == "records":
    p = root / "Lexer/PhpLexer.php"
    s = p.read_text()
    s = once(s, "    private string $source = '';", "    private bool $compact = false;\n    private string $source = '';")
    # Only the parser's unbudgeted transactional probe calls compactTokens.
    # Ordinary tokens(), fragment(), and streaming fallback remain eager.
    anchor = "    /** @return \\Generator<int, Token, mixed, void> */\n    private function scanPhp()"
    compact = r"""    public function compactTokens(string $source, DiagnosticBag $bag): \Generator
    {
        $this->compact = true;
        try {
            yield from $this->tokens(source: $source, bag: $bag);
        } finally {
            $this->compact = false;
        }
    }

"""
    s = once(s, anchor, compact+anchor)
    s, count = re.subn(r"(\): )(\?Token|Token)(?=\s*[{])", lambda m:m.group(1)+("Token|array|null" if m.group(2)=="?Token" else "Token|array"), s)
    if count != 8:
        raise RuntimeError("Unexpected scanner return count: "+str(count))
    s = once(s, "        return new Token(\n            kind: $kind,", """        if ($this->compact) {
            return [$kind, $lexeme, $startLine, $startCol, $start, $this->line, $this->col, $end];
        }

        return new Token(
            kind: $kind,""")
    p.write_text(s)
