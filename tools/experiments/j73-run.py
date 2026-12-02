import json,os,statistics,subprocess,sys
from pathlib import Path

root=Path.cwd()
out=root/"build/j73"
out.mkdir(parents=True,exist_ok=True)
variant="wide"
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
    global variant
    variant=mode
    parser.write_text(patched.replace("J72NativeLexer","J73ExtensionLexer") if mode=="extension" else patched if mode=="ffi" else original)
    subprocess.run(["php","-l",str(parser)],check=True,stdout=subprocess.DEVNULL)
def run(script,*args,ffi=True,extension=True):
    return json.loads(subprocess.check_output(["taskset","-c",str(cpu),"php",
        "-d","memory_limit=512M","-d","opcache.enable_cli=0","-d","opcache.jit=0",
        "-d","ffi.enable="+("1" if ffi else "0"),"-d","auto_prepend_file="+str(root/"tools/experiments/j73-prepend.php"),
        *(["-d","extension="+str(root/"build/j72/kc_lexer_research.so")] if variant=="extension" and extension else []),
        script,*args],env={**os.environ,"J72_RECORD_MODE":"compact-local"},text=True,timeout=180))
def save(name,row):
    (out/(name+".json")).write_text(json.dumps(row,indent=2))
try:
    modes=["baseline","ffi","extension"]
    lexical={"baseline":"baseline","ffi":"native","extension":"extension"}
    identities={}
    censuses={}
    for mode in modes:
        select(mode)
        if mode!="baseline":
            census=run("tools/experiments/j73-lexer.php",corpus,"census",lexical[mode])
            censuses[mode]=census
            save(mode+"-census",census)
        identities[mode]={"lexer":run("tools/experiments/j73-lexer.php",corpus,"identity",lexical[mode]),
                          "parser":run("tools/quality/indexed-syntax-benchmark.php",corpus,"identity")}
        save(mode+"-identity",identities[mode])
    assert all(v==identities["baseline"] for v in identities.values()),"Output identity mismatch"
    assert censuses["ffi"]==censuses["extension"],"Admission changed"
    select("extension")
    assert run("tools/quality/indexed-syntax-benchmark.php",corpus,"identity",extension=False)==identities["baseline"]["parser"],"Absent extension fallback mismatch"
    print(json.dumps({"identity":identities["extension"],"census":censuses}),flush=True)
    orders=[["baseline","ffi","extension"],["ffi","extension","baseline"],["extension","baseline","ffi"],
            ["extension","ffi","baseline"],["ffi","baseline","extension"],["baseline","extension","ffi"]]
    summary={}
    for lane in ["lex","syntax","semantic","semantic86"]:
        rows={m:[] for m in modes}
        for i,order in enumerate(orders):
            for mode in order:
                select(mode)
                row=run("tools/experiments/j73-lexer.php",corpus,"lex",lexical[mode]) if lane=="lex" else run("tools/quality/indexed-syntax-benchmark.php",corpus,lane,"10")
                rows[mode].append(row);save(f"{lane}-{mode}-{i}",row)
        a=rows["baseline"]
        keys=set(a[0])-{"p50_ms","p95_ms","peak_rss_bytes","observations_ms"}
        assert all(all(r[k]==a[0][k] for k in keys) for rs in rows.values() for r in rs)
        entry={}
        for ref,mode in [("baseline","ffi"),("baseline","extension"),("ffi","extension")]:
            a,b=rows[ref],rows[mode]
            pairs=[100*(1-y["p50_ms"]/x["p50_ms"]) for x,y in zip(a,b)]
            def delta(k):return 100*(statistics.median(r[k] for r in b)/statistics.median(r[k] for r in a)-1)
            reduction=statistics.median(pairs);p95=delta("p95_ms");rss=delta("peak_rss_bytes")
            entry[ref+"_vs_"+mode]={"reference_p50_ms":statistics.median(r["p50_ms"] for r in a),
                "candidate_p50_ms":statistics.median(r["p50_ms"] for r in b),"paired_reductions_pct":pairs,
                "reduction_pct":reduction,"p95_change_pct":p95,"rss_change_pct":rss,
                "eligible":p95<=2 and rss<=2 and (reduction>=5 and min(pairs)>0 if lane=="syntax" else reduction>=-2)}
        summary[lane]=entry
        print(json.dumps({lane:entry}),flush=True)
    save("summary",summary)
    if not all(x["baseline_vs_extension"]["eligible"] and x["ffi_vs_extension"]["eligible"] for x in summary.values()):
        raise SystemExit("Zend extension did not meet performance gates")
finally:
    parser.write_text(original)
