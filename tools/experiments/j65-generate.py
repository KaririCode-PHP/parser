"""Disposable internal indexed-token span experiment. No production edits committed."""
import sys
from pathlib import Path

root = Path(sys.argv[1])
variant = sys.argv[2]
if variant not in ("hook", "lazy"):
    raise SystemExit("Invalid variant")
def edit(path, old, new):
    p = root / path
    s = p.read_text()
    if s.count(old) != 1:
        raise SystemExit("Anchor drift: " + path + " " + old[:60])
    p.write_text(s.replace(old,new))

edit("src/ValueObject/Token.php", """final readonly class Token
{
    public function __construct(
        public TokenKind $kind,
        public string    $lexeme,
        public Span      $span,
    ) {}""", r"""final class Token
{
    private int $pendingLine = 0;
    private int $pendingColumn = 0;
    private int $pendingOffset = 0;

    public private(set) Span $span {
        get {
            if (!isset($this->span)) {
                $length = \strlen($this->lexeme);
                $this->span = new Span(
                    new Position($this->pendingLine, $this->pendingColumn, $this->pendingOffset),
                    new Position($this->pendingLine, $this->pendingColumn + $length, $this->pendingOffset + $length),
                );
            }
            return $this->span;
        }
    }

    public function __construct(
        public readonly TokenKind $kind,
        public readonly string $lexeme,
        ?Span $span,
    ) {
        if ($span !== null) {
            $this->span = $span;
        }
    }

    public static function deferred(TokenKind $kind, string $lexeme, int $line, int $column, int $offset): self
    {
        $token = new self($kind, $lexeme, null);
        $token->pendingLine = $line;
        $token->pendingColumn = $column;
        $token->pendingOffset = $offset;
        return $token;
    }""")
if variant == "hook":
    sys.exit(0)
lexer = root / "src/Lexer/PhpLexer.php"
s = lexer.read_text()
anchor = "    public function tokens(string $source, ?DiagnosticBag $bag = null, ?ResourceBudget $budget = null): \\Generator"
if s.count(anchor) != 1:
    raise SystemExit("Token stream signature drift")
s = s.replace(anchor, "    private bool $experimentalIndexed = false;\n\n" + anchor.replace(" = null):", " = null, bool $experimentalIndexed = false):"))
# Anchor uniquely to the unbudgeted whole-source generator.
old = "        $this->budget = $budget;\n        $this->nextCheckpoint = 0;"
if s.count(old) != 1:
    raise SystemExit("Lexer reset drift")
s = s.replace(old, "        $this->experimentalIndexed = $experimentalIndexed && $budget === null;\n" + old)
old = "        } finally {\n            $this->budget = null;\n        }\n    }"
if s.count(old) != 1:
    raise SystemExit("Generator finally drift")
s = s.replace(old, "        } finally {\n            $this->experimentalIndexed = false;\n            $this->budget = null;\n        }\n    }")
old = "        $this->budget = $context?->budget;"
if s.count(old) != 1:
    raise SystemExit("Fragment reset drift")
s = s.replace(old, "        $this->experimentalIndexed = false;\n" + old)
old = "    ): Token {\n        return new Token(\n            kind: $kind,"
if s.count(old) != 1:
    raise SystemExit("Token factory drift")
new = r"""    ): Token {
        if ($this->experimentalIndexed && match ($kind) {
            TokenKind::LeftParen, TokenKind::Comma, TokenKind::Arrow,
            TokenKind::Colon, TokenKind::Assign, TokenKind::DoubleColon,
            TokenKind::DoubleArrow, TokenKind::Identical, TokenKind::NotIdentical,
            TokenKind::BoolAnd, TokenKind::BoolOr => true,
            default => false,
        }) {
            $length = \strlen($lexeme);
            if ($startLine === $this->line && $end - $start === $length && $this->col - $startCol === $length) {
                return Token::deferred($kind, $lexeme, $startLine, $startCol, $start);
            }
        }
        return new Token(
            kind: $kind,"""
lexer.write_text(s.replace(old,new))
edit("src/Parser/PhpParser.php",
     "foreach ($this->lexer->tokens(source: $source, bag: $probe) as $token) {",
     "foreach ($this->lexer->tokens(source: $source, bag: $probe, experimentalIndexed: true) as $token) {")
