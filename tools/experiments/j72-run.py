import json,os,statistics,subprocess,sys
from pathlib import Path

root=Path.cwd()
out=root/"build/j72"
corpus=sys.argv[1]
cpu=min(os.sched_getaffinity(0))
parser=root/"src/Parser/PhpParser.php"
original=parser.read_text()
anchor="        $probe = new DiagnosticBag();\n        $tokens = [];\n        foreach ($this->lexer->tokens(source: $source, bag: $probe) as $token) {"
assert original.count(anchor)==1
patched=original.replace(anchor,r"""        $native = \J72NativeLexer::collect($source, self::MAX_INDEXED_TOKENS);
        if ($native !== null) {
            $this->lexMs = self::elapsedMs($start);

            return TokenCursor::fromTokens(tokens: $native, bag: $this->bag, retainHistory: false);
        }
"""+anchor)
def select(mode):
    parser.write_text(patched if mode=="native" else original)
    subprocess.run(["php","-l",str(parser)],check=True,stdout=subprocess.DEVNULL)
def run(script,*args,ffi=True):
    return json.loads(subprocess.check_output(["taskset","-c",str(cpu),"php",
        "-d","memory_limit=512M","-d","opcache.enable_cli=0","-d","opcache.jit=0",
        "-d","ffi.enable="+("1" if ffi else "0"),"-d","auto_prepend_file="+str(root/"tools/experiments/j72-native.php"),
        script,*args],text=True,timeout=180))
def save(name,row):
    (out/(name+".json")).write_text(json.dumps(row,indent=2))
try:
    select("baseline")
    # auto_prepend_file has already loaded the class; require_once is safe.
    census=run("tools/experiments/j72-lexer.php",corpus,"census","native")
    save("census",census);print(json.dumps({"census":census}),flush=True)
    identity={}
    for mode in ["baseline","native"]:
        select(mode)
        identity[mode]={"lexer":run("tools/experiments/j72-lexer.php",corpus,"identity",mode),
                        "parser":run("tools/quality/indexed-syntax-benchmark.php",corpus,"identity")}
        save(mode+"-identity",identity[mode])
    assert identity["baseline"]==identity["native"],"Output identity mismatch"
    select("native")
    assert run("tools/quality/indexed-syntax-benchmark.php",corpus,"identity",ffi=False)==identity["baseline"]["parser"],"Disabled FFI fallback mismatch"
    print(json.dumps({"identity":identity["native"]}),flush=True)
    summary={}
    for lane in ["lex","syntax","semantic","semantic86"]:
        rows={m:[] for m in ["baseline","native"]}
        for i,order in enumerate([["baseline","native"],["native","baseline"],["native","baseline"],["baseline","native"]]):
            for mode in order:
                select(mode)
                row=run("tools/experiments/j72-lexer.php",corpus,"lex",mode) if lane=="lex" else run("tools/quality/indexed-syntax-benchmark.php",corpus,lane,"10")
                rows[mode].append(row);save(f"{lane}-{mode}-{i}",row)
        a,b=rows["baseline"],rows["native"]
        keys=set(a[0])-{"p50_ms","p95_ms","peak_rss_bytes","observations_ms"}
        assert all(all(r[k]==a[0][k] for k in keys) for r in a+b)
        pairs=[100*(1-y["p50_ms"]/x["p50_ms"]) for x,y in zip(a,b)]
        def delta(k):return 100*(statistics.median(r[k] for r in b)/statistics.median(r[k] for r in a)-1)
        reduction=statistics.median(pairs);p95=delta("p95_ms");rss=delta("peak_rss_bytes")
        summary[lane]={"baseline_p50_ms":statistics.median(r["p50_ms"] for r in a),
            "native_p50_ms":statistics.median(r["p50_ms"] for r in b),"paired_reductions_pct":pairs,
            "reduction_pct":reduction,"p95_change_pct":p95,"rss_change_pct":rss,
            "eligible":p95<=2 and rss<=2 and (reduction>=5 and min(pairs)>0 if lane=="syntax" else reduction>=-2)}
        print(json.dumps({lane:summary[lane]}),flush=True)
    save("summary",summary)
    if not all(x["eligible"] for x in summary.values()):
        raise SystemExit("Native lexer did not meet performance gates")
finally:
    parser.write_text(original)
