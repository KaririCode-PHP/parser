"""Separate native object representation from consumer migration overhead."""
import itertools,json,os,statistics,subprocess,sys
from pathlib import Path
root=Path.cwd()
out=root/"build/j81"
out.mkdir(parents=True,exist_ok=True)
corpus=sys.argv[1]
cpu=min(os.sched_getaffinity(0))
paths=["src/ValueObject/Token.php","src/Parser/PhpParser.php","src/Parser/Pratt/ExpressionParser.php",
       "src/Parser/Pratt/StringInterpolation.php","src/Parser/Recovery/ErrorRecovery.php","src/Token/TokenCursor.php"]
extra=root/"src/ValueObject/InternalScalarToken.php"
assert not extra.exists()
original={p:(root/p).read_bytes() for p in paths}
parser=root/"src/Parser/PhpParser.php"
anchor="        $probe = new DiagnosticBag();\n        $tokens = [];\n        foreach ($this->lexer->tokens(source: $source, bag: $probe) as $token) {"
patch=r"""        $native = \BACKEND::collect($source, self::MAX_INDEXED_TOKENS);
        if ($native !== null) {
            $this->lexMs = self::elapsedMs($start);

            return TokenCursor::fromTokens(tokens: $native, bag: $this->bag, retainHistory: false);
        }
"""
def restore():
    extra.unlink(missing_ok=True)
    for p,v in original.items():(root/p).write_bytes(v)
def select(mode):
    restore()
    if mode in ["method","scalar"]:
        subprocess.run([sys.executable,"tools/experiments/j81-generate.py",str(root),"method"],check=True)
    s=parser.read_text()
    assert s.count(anchor)==1
    if mode!="baseline":
        backend="J81ScalarLexer" if mode=="scalar" else "J73ExtensionLexer"
        parser.write_text(s.replace(anchor,patch.replace("BACKEND",backend)+anchor))
    for p in paths+([str(extra)] if extra.exists() else []):
        subprocess.run(["php","-l",p],check=True,stdout=subprocess.DEVNULL)
def run(mode,script,*args,load=True):
    cmd=["taskset","-c",str(cpu),"php","-d","memory_limit=512M","-d","ffi.enable=0",
         "-d","opcache.enable_cli=0","-d","opcache.jit=0","-d","auto_prepend_file="+str(root/"tools/experiments/j81-scalar.php")]
    if mode!="baseline" and load:
        name="kc_scalar_research.so" if mode=="scalar" else "kc_lexer_research.so"
        cmd+=["-d","extension="+str(root/"build/j72"/name)]
    return json.loads(subprocess.check_output(cmd+[script,*args],env={**os.environ,"XDEBUG_MODE":"off"},text=True,timeout=240))
def save(name,row):
    (out/(name+".json")).write_text(json.dumps(row,indent=2))
modes=["baseline","zend","method","scalar"]
lexical={"baseline":"baseline","zend":"extension","method":"extension","scalar":"scalar"}
try:
    identities={};censuses={}
    for mode in modes:
        select(mode)
        if mode!="baseline":
            census=run(mode,"tools/experiments/j81-lexer.php",corpus,"census",lexical[mode])
            censuses[mode]=census
            save(mode+"-census",census)
        identities[mode]={"lexer":run(mode,"tools/experiments/j81-lexer.php",corpus,"identity",lexical[mode]),
                          "parser":run(mode,"tools/quality/indexed-syntax-benchmark.php",corpus,"identity")}
        save(mode+"-identity",identities[mode])
        if mode!="baseline":
            assert identities[mode]==identities["baseline"],("Identity",mode)
            assert censuses[mode]==censuses["zend"],("Admission",mode)
    select("scalar")
    assert run("scalar","tools/quality/indexed-syntax-benchmark.php",corpus,"identity",load=False)==identities["baseline"]["parser"]
    print(json.dumps({"identity":identities["scalar"],"census":censuses}),flush=True)
    # Williams design: each arm occupies each position once and precedes
    # each other arm once per four-order cycle. Eight independent blocks.
    design=[0,1,3,2]
    orders=[[modes[(x+i)%4] for x in design] for i in range(4)]
    orders+= [list(reversed(o)) for o in orders]
    summary={}
    for lane in ["lex","syntax","semantic","semantic86"]:
        rows={m:[] for m in modes}
        for i,order in enumerate(orders):
            for mode in order:
                select(mode)
                row=run(mode,"tools/experiments/j81-lexer.php",corpus,"lex",lexical[mode]) if lane=="lex" else run(mode,"tools/quality/indexed-syntax-benchmark.php",corpus,lane,"10")
                rows[mode].append(row);save(f"{lane}-{mode}-{i}",row)
        keys=set(rows["baseline"][0])-{"p50_ms","p95_ms","peak_rss_bytes","observations_ms"}
        assert all(all(r[k]==rows["baseline"][0][k] for k in keys) for rs in rows.values() for r in rs)
        entry={}
        for ref,mode in [("baseline","zend"),("zend","method"),("method","scalar"),("zend","scalar"),("baseline","scalar")]:
            a,b=rows[ref],rows[mode]
            pairs=[100*(1-y["p50_ms"]/x["p50_ms"]) for x,y in zip(a,b)]
            def delta(k):return 100*(statistics.median(r[k] for r in b)/statistics.median(r[k] for r in a)-1)
            reduction=statistics.median(pairs);p95=delta("p95_ms");rss=delta("peak_rss_bytes")
            entry[ref+"_vs_"+mode]={"reference_p50_ms":statistics.median(r["p50_ms"] for r in a),
                "candidate_p50_ms":statistics.median(r["p50_ms"] for r in b),
                "paired_reductions_pct":pairs,"reduction_pct":reduction,"p95_change_pct":p95,"rss_change_pct":rss,
                "eligible":p95<=2 and rss<=2 and (reduction>=5 and min(pairs)>0 if lane=="syntax" else reduction>=-2)}
        summary[lane]=entry
        print(json.dumps({lane:entry}),flush=True)
    save("summary",summary)
    if not all(x["zend_vs_scalar"]["eligible"] and x["baseline_vs_scalar"]["eligible"] for x in summary.values()):
        raise SystemExit("Native scalar candidate did not meet performance gates")
finally:
    restore()
