"""Disposable direct-consumption scalar token, not a public API change."""
import re
import sys
from pathlib import Path

root = Path(sys.argv[1])
variant = sys.argv[2]
if variant not in ("method", "scalar"):
    raise SystemExit("Unknown variant")
def once(s, old, new):
    if s.count(old) != 1:
        raise SystemExit("Anchor drift: " + old[:90])
    return s.replace(old, new)

p = root / "src/ValueObject/Token.php"
s = p.read_text()
# Same readonly public fields, constructor and serialization. Only add an
# explicit accessor in the disposable method-control and scalar variants.
s = once(s, "    public function is(TokenKind $kind): bool",
"""    public function span(): Span
    {
        return $this->span;
    }

    public function is(TokenKind $kind): bool""")
p.write_text(s)
p = root / "src/ValueObject/InternalScalarToken.php"
if p.exists():
    raise SystemExit("Unexpected scalar token class")
p.write_text(r"""<?php

declare(strict_types=1);

namespace KaririCode\Parser\ValueObject;

use KaririCode\Parser\Enum\TokenKind;

// Experimental internal object. Coordinates are exact lexer values,
// including multiline and malformed byte sequences.
final class InternalScalarToken
{
    private ?Span $materialized = null;

    public function __construct(
        public readonly TokenKind $kind,
        public readonly string $lexeme,
        private readonly int $startLine,
        private readonly int $startColumn,
        private readonly int $startOffset,
        private readonly int $endLine,
        private readonly int $endColumn,
        private readonly int $endOffset,
    ) {}

    public function span(): Span
    {
        return $this->materialized ??= new Span(
            new Position($this->startLine, $this->startColumn, $this->startOffset),
            new Position($this->endLine, $this->endColumn, $this->endOffset),
        );
    }

    public function isOneOf(TokenKind ...$kinds): bool
    {
        foreach ($kinds as $kind) {
            if ($this->kind === $kind) {
                return true;
            }
        }
        return false;
    }

    public function is(TokenKind $kind): bool
    {
        return $this->kind === $kind;
    }
}
""")
# The explicit accessor migration is identical for both arms.
consumers = {
    "src/Parser/PhpParser.php": 103,
    "src/Parser/Pratt/ExpressionParser.php": 76,
    "src/Parser/Pratt/StringInterpolation.php": 12,
    "src/Parser/Recovery/ErrorRecovery.php": 10,
    "src/Token/TokenCursor.php": 2,
}
for name, expected in consumers.items():
    p = root / name
    s = p.read_text()
    s, count = re.subn(r"->span\b(?!\s*\()", "->span()", s)
    if count != expected:
        raise SystemExit(f"Unexpected span access count {name}: {count}")
    if "use KaririCode\\Parser\\ValueObject\\Token;" in s:
        s = once(s, "use KaririCode\\Parser\\ValueObject\\Token;",
                 "use KaririCode\\Parser\\ValueObject\\Token;\nuse KaririCode\\Parser\\ValueObject\\InternalScalarToken;")
        s = re.sub(r"\bToken (\$\w+)", r"Token|InternalScalarToken \1", s)
        if name.endswith("TokenCursor.php"):
            s = s.replace("private readonly Token|InternalScalarToken $eof;", "private readonly Token $eof;")
            s, n = re.subn(r"(\): )(\?Token|Token)(?=\s*\{)", lambda m: m.group(1)+("Token|InternalScalarToken|null" if m.group(2)=="?Token" else "Token|InternalScalarToken"), s)
            if n != 6:
                raise SystemExit(f"Unexpected cursor navigation count: {n}")
    if variant == "scalar" and name.endswith("PhpParser.php"):
        s = once(s, "foreach ($this->lexer->tokens(source: $source, bag: $probe) as $token)",
                 "foreach ($this->lexer->scalarTokens(source: $source, bag: $probe) as $token)")
    p.write_text(s)

if variant == "method":
    sys.exit(0)

p = root / "src/Lexer/PhpLexer.php"
s = p.read_text()
s = once(s, "use KaririCode\\Parser\\ValueObject\\Token;", "use KaririCode\\Parser\\ValueObject\\Token;\nuse KaririCode\\Parser\\ValueObject\\InternalScalarToken;")
s = once(s, "    private string $source = '';",
         "    private bool $scalar = false;\n    private string $source = '';")
anchor = "    /** @return \\Generator<int, Token, mixed, void> */\n    private function scanPhp()"
s = once(s, anchor, r"""    /** Experimental indexed-only scanner entry. */
    public function scalarTokens(string $source, DiagnosticBag $bag): \Generator
    {
        $this->scalar = true;
        try {
            yield from $this->tokens(source: $source, bag: $bag);
        } finally {
            $this->scalar = false;
        }
    }

""" + anchor)
s, n = re.subn(r"(\): )(\?Token|Token)(?=\s*[{])", lambda m:m.group(1)+("Token|InternalScalarToken|null" if m.group(2)=="?Token" else "Token|InternalScalarToken"), s)
if n != 8:
    raise SystemExit(f"Unexpected lexer return count: {n}")
s = once(s, "        return new Token(\n            kind: $kind,", r"""        if ($this->scalar) {
            return new InternalScalarToken(
                $kind, $lexeme, $startLine, $startCol, $start,
                $this->line, $this->col, $end,
            );
        }

        return new Token(
            kind: $kind,""")
p.write_text(s)
