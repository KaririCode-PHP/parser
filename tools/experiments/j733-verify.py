"""Portable, correctness-only qualification; no host-dependent timing claims."""
import json,subprocess,sys
from pathlib import Path
root=Path.cwd()
out=root/"build/j733"
ev=out/"evidence"
native=out/"kc_lexer_research.so"
external=Path(sys.argv[1])
php=["php","-d","ffi.enable=0","-d","opcache.enable_cli=0","-d","opcache.jit=0"]
load=["-d","extension="+str(native)]
def run(script,*args,extension=False,prepend=False):
    cmd=php+(load if extension else [])
    if prepend:cmd+=["-d","auto_prepend_file="+str(root/"tools/experiments/j73-prepend.php")]
    return json.loads(subprocess.check_output(cmd+[script,*map(str,args)],text=True,timeout=300))
def save(name,data):
    (ev/(name+".json")).write_text(json.dumps(data,indent=2))
subprocess.run(["php","-n",*load,"tools/experiments/j73-smoke.php"],check=True)
for ignore in ["0","1"]:
    subprocess.run(["php","-n","-d","zend.exception_ignore_args="+ignore,
                    "tools/experiments/j732-trace-control.php"],check=True)
    subprocess.run(["php","-n",*load,"-d","zend.exception_ignore_args="+ignore,
                    "tools/experiments/j731-exception.php"],check=True)
subprocess.run(["php","-n",*load,"tools/experiments/j731-churn.php"],check=True)

parser=root/"src/Parser/PhpParser.php"
original=parser.read_bytes()
anchor="        $probe = new DiagnosticBag();\n        $tokens = [];\n        foreach ($this->lexer->tokens(source: $source, bag: $probe) as $token) {"
assert original.decode().count(anchor)==1
patched=original.decode().replace(anchor,r"""        $native = \J73ExtensionLexer::collect($source, self::MAX_INDEXED_TOKENS);
        if ($native !== null) {
            $this->lexMs = self::elapsedMs($start);

            return TokenCursor::fromTokens(tokens: $native, bag: $this->bag, retainHistory: false);
        }
"""+anchor).encode()
corpora={"own":out/"frozen/src","nikic":root/"vendor/nikic/php-parser/lib",
         "symfony":external/"vendor/symfony/console"}
expected={"own":(276,273),"nikic":(268,268),"symfony":(125,120)}
summary={}
try:
    for lane,corpus in corpora.items():
        parser.write_bytes(original)
        census=run("tools/experiments/j73-lexer.php",corpus,"census","extension",extension=True)
        assert (census["files"],census["native_files"])==expected[lane],("Corpus/admission drift",lane,census)
        baseline_lex=run("tools/experiments/j73-lexer.php",corpus,"identity","baseline")
        native_lex=run("tools/experiments/j73-lexer.php",corpus,"identity","extension",extension=True)
        assert baseline_lex==native_lex,("Lexical identity",lane)
        baseline_parser=run("tools/quality/indexed-syntax-benchmark.php",corpus,"identity",prepend=True)
        parser.write_bytes(patched)
        native_parser=run("tools/quality/indexed-syntax-benchmark.php",corpus,"identity",extension=True,prepend=True)
        absent_parser=run("tools/quality/indexed-syntax-benchmark.php",corpus,"identity",prepend=True)
        assert baseline_parser==native_parser==absent_parser,("Parser identity or absent-extension fallback",lane)
        summary[lane]={"census":census,"lexical":native_lex,"parser":native_parser}
        save(lane,summary[lane])
        print(json.dumps({"portable_identity":lane,**summary[lane]}),flush=True)
finally:
    parser.write_bytes(original)
save("portable-summary",summary)
