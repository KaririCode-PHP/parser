"""Generate isolated baseline/PHP bulk/native variants, never modify main."""
from pathlib import Path
import sys

src = Path(sys.argv[1]).read_text()
dest = Path(sys.argv[2])
dest.mkdir(parents=True, exist_ok=True)
(dest / "baseline.php").write_text(src)

def once(s, old, new):
    if s.count(old) != 1:
        raise RuntimeError("Unexpected lexer anchor: " + old)
    return s.replace(old, new)

old = """                $this->advance();
                if ($char === "\\n") {
                    ++$this->line;
                    $this->col = 0;
                }

                continue;"""
new = """                if ($this->budget === null) {
                    $this->consumeWhitespaceRun();
                } else {
                    $this->advance();
                    if ($char === "\\n") {
                        ++$this->line;
                        $this->col = 0;
                    }
                }

                continue;"""
bulk = once(src, old, new)
# Replace the three decimal runs (integer, fraction, exponent); leave radix and
# all resource-budgeted loops unchanged. Do not alter grammar or token creation.
import re
pattern = r'(?m)^(\s*)while \(\$this->offset < \$this->length && \(\(\$c = \$this->source\[\$this->offset\]\) >= \'0\' && \$c <= \'9\' \|\| \$c === \'_\'\)\) \{\n\1    \$this->checkpointScan\(\);\n\1    \$this->advance\(\);\n\1\}'
def repl(m):
    indent = m.group(1)
    return indent + "if ($this->budget === null) {\n" + indent + "    $this->consumeDecimalRun();\n" + indent + "} else {\n" + "\n".join("    "+l for l in m.group(0).splitlines()) + "\n" + indent + "}"
bulk, count = re.subn(pattern, repl, bulk)
if count != 3:
    raise RuntimeError(f"Expected 3 decimal loops, got {count}")
methods = """    private function consumeWhitespaceRun(): void
    {
        $length = strspn($this->source, " \\t\\r\\n", $this->offset);
        $text = substr($this->source, $this->offset, $length);
        $this->offset += $length;
        $lines = substr_count($text, "\\n");
        $this->line += $lines;
        $this->col = $lines === 0 ? $this->col + $length : $length - (int) strrpos($text, "\\n") - 1;
    }

    private function consumeDecimalRun(): void
    {
        $length = strspn($this->source, '0123456789_', $this->offset);
        $this->offset += $length;
        $this->col += $length;
    }

"""
anchor = "    private function advance(): void\n"
bulk = once(bulk, anchor, methods+anchor)
(dest / "bulk.php").write_text(bulk)
native = once(bulk, "    private string $source = '';", "    private ?string $runMap = null;\n    private string $source = '';")
native = once(native, "        $this->budget = $budget;", "        $this->budget = $budget;\n        $this->runMap = $budget === null ? NativeRunMap::build($source) : null;")
native = once(native, "        $this->budget = $context?->budget;", "        $this->budget = $context?->budget;\n        $this->runMap = null;")
native = once(native, '        $length = strspn($this->source, " \\t\\r\\n", $this->offset);', '''        $length = $this->runMap === null ? strspn($this->source, " \\t\\r\\n", $this->offset) : ord($this->runMap[$this->offset]);
        if ($length === 255) {
            $length = strspn($this->source, " \\t\\r\\n", $this->offset);
        }''')
native = once(native, "        $length = strspn($this->source, '0123456789_', $this->offset);", """        $first = $this->source[$this->offset] ?? '';
        if ($first === '' || !(($first >= '0' && $first <= '9') || $first === '_')) {
            return;
        }
        $length = $this->runMap === null ? strspn($this->source, '0123456789_', $this->offset) : ord($this->runMap[$this->offset]);
        if ($length === 255) {
            $length = strspn($this->source, '0123456789_', $this->offset);
        }""")
(dest / "native.php").write_text(native)
