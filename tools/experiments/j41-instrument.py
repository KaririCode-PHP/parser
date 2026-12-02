"""Instrument disposable source snapshots, never mix census with timed runs."""
from pathlib import Path
import re
import shutil
import sys

root = Path(sys.argv[1])
mode = sys.argv[2]
if mode == "candidate":
    for name in ["Parser/Pratt/ExpressionParser.php", "Parser/PhpParser.php"]:
        p = root / name
        s = p.read_text()
        old = "return $inner->withAttribute('parenthesized', true);"
        if s.count(old) != 1:
            raise RuntimeError("Unexpected annotation anchor: " + name)
        new = """return $cursor->budget() === null && $inner->attribute('parenthesized') === true
            ? $inner
            : $inner->withAttribute('parenthesized', true);"""
        p.write_text(s.replace(old, new))
elif mode == "instrument":
    paths = sorted((root / "AST").rglob("*.php"))
    paths += [root / "ValueObject" / (name + ".php") for name in ["Position", "Span", "Token"]]
    touched = 0
    for p in paths:
        s = p.read_text()
        if p.name == "Node.php":
            old = "$clone = clone $this;"
            if s.count(old) != 1:
                raise RuntimeError("Clone anchor changed")
            p.write_text(s.replace(old, old + "\n        \\KcAllocationProbe::copied($this::class);"))
            continue
        if "function __construct(" not in s:
            if re.search(r"\b(?:abstract class|interface|trait)\b", s):
                continue
            raise RuntimeError("Missing concrete constructor: " + str(p))
        pattern = r"(function __construct\([^{}]*?\)\s*\{)"
        s, count = re.subn(pattern, lambda m: m.group(1) + "\n        \\KcAllocationProbe::created(__CLASS__);\n", s)
        if count != 1:
            raise RuntimeError("Unexpected constructor shape: " + str(p))
        p.write_text(s)
        touched += 1
    if touched < 70:
        raise RuntimeError("Incomplete constructor census")
    print("Instrumented constructors:", touched)
else:
    raise RuntimeError("Invalid mode")
