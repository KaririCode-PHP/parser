"""Generate native tables from the exact PHP lexical taxonomy."""
import re
from pathlib import Path
root=Path.cwd()
out=root/"build/j72"
out.mkdir(parents=True,exist_ok=True)
kinds=re.findall(r"(?m)^\s*case (\w+);", (root/"src/Enum/TokenKind.php").read_text())
assert len(kinds)>100 and len(kinds)==len(set(kinds))
kw=re.findall(r"'([a-z_]+)'\s*=>\s*TokenKind::(\w+)",(root/"src/Lexer/KeywordMap.php").read_text())
assert len(kw)>70
lexer=(root/"src/Lexer/PhpLexer.php").read_text()
ops=[]
for name in ["TRIPLE_OPERATORS","DOUBLE_OPERATORS"]:
    block=lexer.split("private const array "+name+" = [",1)[1].split("];",1)[0]
    ops+=re.findall(r"'([^']+)'\s*=>\s*TokenKind::(\w+)",block)
single=lexer.split("$single = match ($c) {",1)[1].split("};",1)[0]
ops+= [(x.replace("\\\\","\\"),y) for x,y in re.findall(r"'([^']+)'\s*=>\s*TokenKind::(\w+)",single)]
assert len(ops)==61 and len(set(x for x,y in ops))==len(ops),len(ops)
import json
def literal(s):return json.dumps(s).replace("?", r"\?")
def hash_name(s):
    h=2166136261
    for c in s.encode():
        h=((h^c)*16777619)&0xffffffff
    return h
assert len(set(hash_name(k) for k,v in kw))==len(kw)
lines=["/* Generated from PHP sources. Do not edit. */","enum {"]
lines += [f"    K_{k} = {i}," for i,k in enumerate(kinds)]
lines += ["};","static uint32_t keyword(const unsigned char *p, uint32_t n) {",
          "    uint32_t h=2166136261u;",
          "    for(uint32_t j=0;j<n;j++) h=(h^lower(p[j]))*16777619u;",
          "    switch(h) {"]
for word,kind in kw:
    lines += [f"    case {hash_name(word)}u: if(eq_lower(p,n,{literal(word)})) return K_{kind}; break;"]
lines += ["    }","    return K_Identifier;","}","static uint32_t op(const unsigned char *p,uint32_t n,uint32_t *width) {","    switch(p[0]) {"]
for ch in sorted(set(x[0] for x,y in ops)):
    lines += [f"    case {ord(ch)}:"]
    for word,kind in sorted((x for x in ops if x[0][0]==ch),key=lambda v:-len(v[0])):
        lines += [f"        if(n >= {len(word)}u && memcmp(p,{literal(word)},{len(word)}u)==0) {{ *width={len(word)}u; return K_{kind}; }}"]
    lines += ["        break;"]
lines += ["    }","    return UINT32_MAX;","}"]
(out/"tables.h").write_text("\n".join(lines)+"\n")
(out/"kinds.json").write_text(json.dumps(kinds))
