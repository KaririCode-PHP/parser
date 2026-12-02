"""Derive prefix guards from the exact operator tables; modify only disposable lexer."""
import re
import sys
from pathlib import Path

path = Path(sys.argv[1]) / "src/Lexer/PhpLexer.php"
source = path.read_text()
def prefixes(table, length):
    m = re.search(r"private const array " + table + r" = \[(.*?)\n    \];", source, re.S)
    if m is None:
        raise SystemExit("Missing operator table")
    entries = re.findall(r"'([^']+)' => TokenKind::\w+,", m.group(1))
    if len(entries) != (9 if length == 3 else 25) or any(len(x) != length for x in entries):
        raise SystemExit("Unexpected operator table shape")
    return "".join(sorted(set(x[0] for x in entries)))
triple = prefixes("TRIPLE_OPERATORS", 3)
double = prefixes("DOUBLE_OPERATORS", 2)
old = r'''        $lexeme = substr(string: $this->source, offset: $start, length: 3);
        $kind = self::TRIPLE_OPERATORS[$lexeme] ?? null;

        if ($kind === null) {
            $lexeme = substr(string: $lexeme, offset: 0, length: 2);
            $kind = self::DOUBLE_OPERATORS[$lexeme] ?? null;
        }'''
new = r'''        $c = $this->source[$start];
        $kind = null;
        $lexeme = $c;
        if (str_contains('TRIPLE_PREFIX', $c)) {
            $lexeme = substr(string: $this->source, offset: $start, length: 3);
            $kind = self::TRIPLE_OPERATORS[$lexeme] ?? null;
        }

        if ($kind === null && str_contains('DOUBLE_PREFIX', $c)) {
            $lexeme = substr(string: $this->source, offset: $start, length: 2);
            $kind = self::DOUBLE_OPERATORS[$lexeme] ?? null;
        }'''.replace("TRIPLE_PREFIX", triple).replace("DOUBLE_PREFIX", double)
if source.count(old) != 1:
    raise SystemExit("Unexpected operator scanner shape")
source = source.replace(old, new)
old_c = "        $c = $this->source[$start];\n        $single = match ($c) {"
if source.count(old_c) != 1:
    raise SystemExit("Unexpected single token dispatch")
path.write_text(source.replace(old_c, "        $single = match ($c) {"))
