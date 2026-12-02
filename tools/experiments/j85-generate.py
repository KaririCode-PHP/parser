"""Generate a specialized no-budget Pratt hot path from the original grammar."""
from pathlib import Path
import sys
root=Path(sys.argv[1])
p=root/"src/Parser/Pratt/ExpressionParser.php"
s=p.read_text()
def once(text,old,new):
    if text.count(old)!=1:raise RuntimeError("Anchor drift: "+old[:120])
    return text.replace(old,new)
a=s.index("    private function parseAt(")
b=s.index("    private function parseInfix(",a)
c=s.index("    /**\n     * Arguments after",b)
def body(method):
    opening=method.index("\n    {\n")+len("\n    {\n")
    closing=method.rindex("\n    }")
    return method[opening:closing]+"\n"
prefix=body(s[a:b])
infix=body(s[b:c])
# Preserve all prefix dispatch, missing operand handling, array-hole
# checks, assignment exception, precedence, diagnostic and LED ordering.
# Only remove budget observations in a branch proved to be unbudgeted.
prefix=once(prefix,"        $cursor->budget()?->observe($left);\n","")
infix=once(infix,"            $cursor->budget()?->observe($left);\n","")
combined=once(prefix,"        return $this->parseInfix(cursor: $cursor, left: $left, minBp: $minBp);\n",infix)
# In the no-budget branch depth and finally are shared with the original.
# No new recursive path or bypass of ErrorRecovery::MAX_DEPTH. The
# original parseAt/parseInfix stay for budgeted and clone-specific calls.
anchor="        try {\n            $node = $this->parseAt($cursor, $minBp);"
special="        try {\n            if ($budget === null) {\n"+"".join("        "+line if line.strip() else line for line in combined.splitlines(keepends=True))+"            }\n\n            $node = $this->parseAt($cursor, $minBp);"
p.write_text(once(s,anchor,special))
