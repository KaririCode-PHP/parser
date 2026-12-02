"""Disposable cursor prototype; preserve public Token return types and marks."""
from pathlib import Path
import sys
root=Path(sys.argv[1])
mode=sys.argv[2]
assert mode in ["buffer","kind"]
p=root/"src/Token/TokenCursor.php"
s=p.read_text()
def once(old,new):
    global s
    assert s.count(old)==1,old
    s=s.replace(old,new)
once("    private int $nextIndex = 0;", "    private ?\\J82Buffer $native = null;\n\n    private int $nextIndex = 0;")
anchor="    // ── Navigation ───────────────────────────────────────────────────────"
once(anchor,r"""    /** Experimental unbudgeted indexed path only. */
    public static function fromNative(\J82Buffer $native, DiagnosticBag $bag): self
    {
        $cursor = self::fromTokens([], $bag, retainHistory: false);
        $cursor->native = $native;
        $cursor->nextIndex = $native->count;

        return $cursor;
    }

    private function tokenAt(int $index): Token
    {
        if ($this->native !== null && $index >= $this->firstRetained && $index >= 0 && $index < $this->nextIndex) {
            return $this->buffer[$index] ??= $this->native->tokenAt($index);
        }

        return $this->buffer[$index] ?? $this->eof;
    }

"""+anchor)
once("$token = $this->buffer[$target] ?? $this->eof;", "$token = $this->tokenAt($target);")
once("return $this->buffer[$this->position - 1] ?? $this->eof;", "return $this->tokenAt($this->position - 1);")
if mode=="kind":
    once("return $this->peek()->kind === $kind;", """if ($this->native !== null) {
            return $this->native->kindAt($this->position) === $kind;
        }

        return $this->peek()->kind === $kind;""")
    once("if ($this->peek()->kind === $kind) {", """if ($this->check($kind)) {""")
    once("return $this->peek()->kind === TokenKind::Eof;", "return $this->check(TokenKind::Eof);")
p.write_text(s)
