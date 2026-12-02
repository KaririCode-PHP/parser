import json,os,statistics,subprocess,sys
from pathlib import Path

root=Path.cwd()
out=root/"build/j72"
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
    variant=mode if mode!="baseline" else "wide"
    parser.write_text(patched if mode!="baseline" else original)
    subprocess.run(["php","-l",str(parser)],check=True,stdout=subprocess.DEVNULL)
def run(script,*args,ffi=True):
    return json.loads(subprocess.check_output(["taskset","-c",str(cpu),"php",
        "-d","memory_limit=512M","-d","opcache.enable_cli=0","-d","opcache.jit=0",
        "-d","ffi.enable="+("1" if ffi else "0"),"-d","auto_prepend_file="+str(root/"tools/experiments/j72-native.php"),
        script,*args],env={**os.environ,"J72_RECORD_MODE":variant},text=True,timeout=180))
def save(name,row):
    (out/(name+".json")).write_text(json.dumps(row,indent=2))
try:
    modes=["baseline","wide","compact","compact-local"]
    identities={}
    censuses={}
    for mode in modes:
        select(mode)
        if mode!="baseline":
            census=run("tools/experiments/j72-lexer.php",corpus,"census","native")
            censuses[mode]=census
            save(mode+"-census",census)
        identities[mode]={"lexer":run("tools/experiments/j72-lexer.php",corpus,"identity","baseline" if mode=="baseline" else "native"),
                          "parser":run("tools/quality/indexed-syntax-benchmark.php",corpus,"identity")}
        save(mode+"-identity",identities[mode])
    assert all(v==identities["baseline"] for v in identities.values()),"Output identity mismatch"
    assert all(v==censuses["wide"] for v in censuses.values()),"Admission changed on real corpus"
    for mode in ["wide","compact","compact-local"]:
        select(mode)
        assert run("tools/quality/indexed-syntax-benchmark.php",corpus,"identity",ffi=False)==identities["baseline"]["parser"],"Disabled FFI fallback mismatch"
    print(json.dumps({"identity":identities["compact-local"],"census":censuses}),flush=True)
    summary={}
    orders=[["baseline","wide","compact-local","compact"],["wide","compact","baseline","compact-local"],
            ["compact","compact-local","wide","baseline"],["compact-local","baseline","compact","wide"]]
    for lane in ["lex","syntax","semantic","semantic86"]:
        rows={m:[] for m in modes}
        for i,order in enumerate(orders):
            for mode in order:
                select(mode)
                row=run("tools/experiments/j72-lexer.php",corpus,"lex","baseline" if mode=="baseline" else "native") if lane=="lex" else run("tools/quality/indexed-syntax-benchmark.php",corpus,lane,"10")
                rows[mode].append(row);save(f"{lane}-{mode}-{i}",row)
        a=rows["baseline"]
        keys=set(a[0])-{"p50_ms","p95_ms","peak_rss_bytes","observations_ms"}
        assert all(all(r[k]==a[0][k] for k in keys) for rs in rows.values() for r in rs)
        entry={}
        for ref,mode in [("baseline","wide"),("baseline","compact"),("wide","compact"),
                         ("baseline","compact-local"),("wide","compact-local"),("compact","compact-local")]:
            a,b=rows[ref],rows[mode]
            pairs=[100*(1-y["p50_ms"]/x["p50_ms"]) for x,y in zip(a,b)]
            def delta(k):return 100*(statistics.median(r[k] for r in b)/statistics.median(r[k] for r in a)-1)
            reduction=statistics.median(pairs);p95=delta("p95_ms");rss=delta("peak_rss_bytes")
            entry[ref+"_vs_"+mode]={"reference_p50_ms":statistics.median(r["p50_ms"] for r in a),
                "candidate_p50_ms":statistics.median(r["p50_ms"] for r in b),"paired_reductions_pct":pairs,
                "reduction_pct":reduction,"p95_change_pct":p95,"rss_change_pct":rss,
                "eligible":p95<=2 and rss<=2 and (reduction>=5 and min(pairs)>0 if lane=="syntax" and ref=="baseline" else reduction>=-2)}
        summary[lane]=entry
        print(json.dumps({lane:entry}),flush=True)
    save("compact-summary",summary)
    if not all(all(x[k]["eligible"] for k in ["baseline_vs_compact-local","wide_vs_compact-local","compact_vs_compact-local"]) for x in summary.values()):
        raise SystemExit("Specialized compact decoder did not meet performance gates")
    if summary["lex"]["compact_vs_compact-local"]["reduction_pct"]<3 or min(summary["lex"]["compact_vs_compact-local"]["paired_reductions_pct"])<=0:
        raise SystemExit("Specialized decoder did not demonstrate incremental lexical benefit")
finally:
    parser.write_text(original)
