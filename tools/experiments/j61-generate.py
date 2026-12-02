"""Generate a disposable collector from exact streaming scanner bodies."""
import re
import sys
from pathlib import Path

root = Path(sys.argv[1])
lexer = root / "src/Lexer/PhpLexer.php"
parser = root / "src/Parser/PhpParser.php"
source = lexer.read_text()
p = parser.read_text()

def clone_scanner(name):
    pattern = rf"(?ms)^    private function {name}\(\): \\Generator\n    \{{\n(.*?)^    \}}\n"
    matches = list(re.finditer(pattern, source))
    if len(matches) != 1:
        raise SystemExit(f"Unexpected scanner shape: {name}")
    body = matches[0].group(1)
    body = re.sub(r"(?m)^([ \t]*)yield from \$this->scanInlineHtml\(\);$", r"\1if (!$this->scanInlineHtmlCollect($tokens, $limit)) {\n\1    return false;\n\1}", body)
    def emit(m):
        indent, expression = m.groups()
        return indent + "if (\\count($tokens) === $limit) {\n" + indent + "    return false;\n" + indent + "}\n" + indent + "$tokens[] = " + expression + ";"
    body, n = re.subn(r"(?ms)^([ \t]*)yield (?!from )(.+?);[ \t]*$", emit, body)
    expected = {"scanPhp": 12, "scanInlineHtml": 4}[name]
    if n != expected or re.search(r"(?m)^\s*yield\b", body):
        raise SystemExit(f"Unexpected yield count {name}: {n}")
    body = re.sub(r"(?m)^([ \t]*)return;$", r"\1return true;", body)
    return "    /** @param list<Token> $tokens */\n    private function " + name + "Collect(array &$tokens, int $limit): bool\n    {\n" + body + "\n        return true;\n    }\n"

collect = r'''
    /** @return list<Token>|null */
    public function collectIndexed(string $source, DiagnosticBag $bag, int $limit): ?array
    {
        if (\strlen($source) > 65536 || $limit < 1 || $limit > 16384) {
            return null;
        }
        $this->source = $source;
        $this->length = \strlen($source);
        $this->offset = 0;
        $this->line = 1;
        $this->col = 0;
        $this->bag = $bag;
        $this->budget = null;
        $this->nextCheckpoint = 0;
        $this->stepsUntilCheckpoint = 2048;
        $this->checkpointSpan = null;
        $tokens = [];
        if (!$this->scanInlineHtmlCollect($tokens, $limit) || !$this->scanPhpCollect($tokens, $limit)) {
            return null;
        }

        return $bag->isEmpty() ? $tokens : null;
    }
'''
# Fail closed on upstream layout drift. Public streaming methods untouched.
assert source.rstrip().endswith("}")
new_source = source.rstrip()[:-1] + collect + "\n" + clone_scanner("scanPhp") + "\n" + clone_scanner("scanInlineHtml") + "}\n"
old = r'''        $tokens = [];
        foreach ($this->lexer->tokens(source: $source, bag: $probe) as $token) {
            if (\count($tokens) === self::MAX_INDEXED_TOKENS) {
                $this->lexMs = self::elapsedMs($start);

                return null;
            }
            $tokens[] = $token;
        }
        $this->lexMs = self::elapsedMs($start);

        return $probe->isEmpty() ? TokenCursor::fromTokens(tokens: $tokens, bag: $this->bag, retainHistory: false) : null;'''
new = r'''        $tokens = $this->lexer->collectIndexed(source: $source, bag: $probe, limit: self::MAX_INDEXED_TOKENS);
        $this->lexMs = self::elapsedMs($start);

        return $tokens !== null ? TokenCursor::fromTokens(tokens: $tokens, bag: $this->bag, retainHistory: false) : null;'''
if p.count(old) != 1:
    raise SystemExit("Unexpected parser admission shape")
lexer.write_text(new_source)
parser.write_text(p.replace(old, new))
