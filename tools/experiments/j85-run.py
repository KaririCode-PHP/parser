"""Same-host fused compatibility experiment, pure and native lexer controls."""
import json,os,statistics,subprocess,sys
from pathlib import Path
root=Path.cwd()
out=root/"build/j85"
out.mkdir(parents=True,exist_ok=True)
corpus=sys.argv[1]
cpu=min(os.sched_getaffinity(0))
parser=root/"src/Parser/PhpParser.php"
expression=root/"src/Parser/Pratt/ExpressionParser.php"
original=parser.read_bytes()
original_expression=expression.read_bytes()
anchor="        $probe = new DiagnosticBag();\n        $tokens = [];\n        foreach ($this->lexer->tokens(source: $source, bag: $probe) as $token) {"
patch=r"""        $native = \J73ExtensionLexer::collect($source, self::MAX_INDEXED_TOKENS);
        if ($native !== null) {
            $this->lexMs = self::elapsedMs($start);

            return TokenCursor::fromTokens(tokens: $native, bag: $this->bag, retainHistory: false);
        }
"""
def restore():
    parser.write_bytes(original)
    expression.write_bytes(original_expression)
def select(mode):
    restore()
    if mode in ["specialized","zend-specialized"]:
        subprocess.run([sys.executable,"tools/experiments/j85-generate.py",str(root)],check=True)
    if mode in ["zend","zend-specialized"]:
        s=parser.read_text()
        assert s.count(anchor)==1
        parser.write_text(s.replace(anchor,patch+anchor))
    for p in [parser,expression]:
        subprocess.run(["php","-l",str(p)],check=True,stdout=subprocess.DEVNULL)
def run(mode,lane,load=True):
    cmd=["taskset","-c",str(cpu),"php","-d","memory_limit=512M","-d","opcache.enable_cli=0","-d","opcache.jit=0","-d","ffi.enable=0",
         "-d","auto_prepend_file="+str(root/"tools/experiments/j73-extension.php")]
    if mode.startswith("zend") and load:
        cmd+=["-d","extension="+str(root/"build/j72/kc_lexer_research.so")]
    return json.loads(subprocess.check_output(cmd+["tools/experiments/j85-benchmark.php",corpus,lane,"10"],env={**os.environ,"XDEBUG_MODE":"off"},text=True,timeout=240))
def save(name,row):
    (out/(name+".json")).write_text(json.dumps(row,indent=2))
modes=["baseline","specialized","zend","zend-specialized"]
try:
    identities={}
    for mode in modes:
        select(mode)
        identities[mode]=run(mode,"identity")
        save(mode+"-identity",identities[mode])
        assert identities[mode]==identities["baseline"],("Identity",mode)
    select("zend-specialized")
    assert run("zend-specialized","identity",load=False)==identities["baseline"]
    print(json.dumps({"identity":identities["zend-specialized"]}),flush=True)
    if os.environ.get("J85_OWN")=="1":
        select("specialized")
        subprocess.run(["php","vendor/bin/phpunit","--no-progress"],check=True,timeout=300)
        select("zend-specialized")
        # Unit suite exercises the specialized parser, with native load only for this arm.
        subprocess.run(["php","-d","ffi.enable=0","-d","extension="+str(root/"build/j72/kc_lexer_research.so"),"-d","auto_prepend_file="+str(root/"tools/experiments/j73-extension.php"),"vendor/bin/phpunit","--no-progress"],check=True,timeout=300)
    design=[0,1,3,2]
    orders=[[modes[(x+i)%4] for x in design] for i in range(4)]
    orders += [list(reversed(o)) for o in orders]
    summary={}
    for lane in ["syntax84","syntax","semantic84","semantic","semantic86"]:
        rows={m:[] for m in modes}
        for i,order in enumerate(orders):
            for mode in order:
                select(mode)
                row=run(mode,lane)
                rows[mode].append(row);save(f"{lane}-{mode}-{i}",row)
        keys=set(rows["baseline"][0])-{"p50_ms","p95_ms","peak_rss_bytes","observations_ms"}
        assert all(all(r[k]==rows["baseline"][0][k] for k in keys) for rs in rows.values() for r in rs)
        entry={}
        for ref,mode in [("baseline","specialized"),("zend","zend-specialized"),("baseline","zend")]:
            a,b=rows[ref],rows[mode]
            pairs=[100*(1-y["p50_ms"]/x["p50_ms"]) for x,y in zip(a,b)]
            def delta(k):return 100*(statistics.median(r[k] for r in b)/statistics.median(r[k] for r in a)-1)
            reduction=statistics.median(pairs);p95=delta("p95_ms");rss=delta("peak_rss_bytes")
            entry[ref+"_vs_"+mode]={"reference_p50_ms":statistics.median(r["p50_ms"] for r in a),
                "candidate_p50_ms":statistics.median(r["p50_ms"] for r in b),"paired_reductions_pct":pairs,
                "reduction_pct":reduction,"p95_change_pct":p95,"rss_change_pct":rss,
                "eligible":p95<=2 and rss<=2 and (reduction>=5 and min(pairs)>0 if lane in ["syntax84","syntax"] else reduction>=-2)}
        summary[lane]=entry
        print(json.dumps({lane:entry}),flush=True)
    save("summary",summary)
    if not all(x["baseline_vs_specialized"]["eligible"] and x["zend_vs_zend-specialized"]["eligible"] for x in summary.values()):
        raise SystemExit("Pratt specialization did not meet all gates")
finally:
    restore()
