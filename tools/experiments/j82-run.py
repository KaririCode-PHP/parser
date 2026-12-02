import json,os,statistics,subprocess,sys
from pathlib import Path

root=Path.cwd()
out=root/"build/j82"
out.mkdir(parents=True,exist_ok=True)
variant="wide"
corpus=sys.argv[1]
cpu=min(os.sched_getaffinity(0))
parser=root/"src/Parser/PhpParser.php"
cursor=root/"src/Token/TokenCursor.php"
original=parser.read_text()
original_cursor=cursor.read_bytes()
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
    cursor.write_bytes(original_cursor)
    if mode in ["buffer","kind"]:
        subprocess.run([sys.executable,"tools/experiments/j82-generate.py",str(root),mode],check=True)
        text=original.replace(anchor,r"""        $packed = \J82Buffer::scan($source, self::MAX_INDEXED_TOKENS);
        if ($packed !== null) {
            $this->lexMs = self::elapsedMs($start);

            return TokenCursor::fromNative($packed, $this->bag);
        }
"""+anchor)
    else:
        text=patched.replace("J72NativeLexer","J73ExtensionLexer") if mode=="zend" else original
    parser.write_text(text)
    for path in [parser,cursor]:
        subprocess.run(["php","-l",str(path)],check=True,stdout=subprocess.DEVNULL)
def run(script,*args,extension=True):
    cmd=["taskset","-c",str(cpu),"php","-d","memory_limit=512M","-d","opcache.enable_cli=0",
         "-d","opcache.jit=0","-d","ffi.enable=0","-d","auto_prepend_file="+str(root/"tools/experiments/j82-buffer.php")]
    if variant!="baseline" and extension:
        lib="kc_lexer_research.so" if variant=="zend" else "kc_buffer_research.so"
        cmd+=["-d","extension="+str(root/"build/j72"/lib)]
    return json.loads(subprocess.check_output(cmd+[script,*args],env={**os.environ,"XDEBUG_MODE":"off"},text=True,timeout=240))
def save(name,row):
    (out/(name+".json")).write_text(json.dumps(row,indent=2))
try:
    modes=["baseline","zend","buffer","kind"]
    lexical={"baseline":"baseline","zend":"extension","buffer":"buffer","kind":"buffer"}
    identities={}
    censuses={}
    for mode in modes:
        select(mode)
        if mode!="baseline":
            census=run("tools/experiments/j82-lexer.php",corpus,"census",lexical[mode])
            censuses[mode]=census
            save(mode+"-census",census)
        identities[mode]={"lexer":run("tools/experiments/j82-lexer.php",corpus,"identity",lexical[mode]),
                          "parser":run("tools/quality/indexed-syntax-benchmark.php",corpus,"identity")}
        save(mode+"-identity",identities[mode])
    assert all(v==identities["baseline"] for v in identities.values()),"Output identity mismatch"
    assert all(c==censuses["zend"] for c in censuses.values()),"Admission changed"
    select("kind")
    assert run("tools/quality/indexed-syntax-benchmark.php",corpus,"identity",extension=False)==identities["baseline"]["parser"],"Absent extension fallback mismatch"
    print(json.dumps({"identity":identities["kind"],"census":censuses}),flush=True)
    design=[0,1,3,2]
    orders=[[modes[(x+i)%4] for x in design] for i in range(4)]
    orders += [list(reversed(o)) for o in orders]
    summary={}
    for lane in ["lex","syntax","semantic","semantic86"]:
        rows={m:[] for m in modes}
        for i,order in enumerate(orders):
            for mode in order:
                select(mode)
                row=run("tools/experiments/j82-lexer.php",corpus,"lex",lexical[mode]) if lane=="lex" else run("tools/quality/indexed-syntax-benchmark.php",corpus,lane,"10")
                rows[mode].append(row);save(f"{lane}-{mode}-{i}",row)
        a=rows["baseline"]
        keys=set(a[0])-{"p50_ms","p95_ms","peak_rss_bytes","observations_ms"}
        assert all(all(r[k]==a[0][k] for k in keys) for rs in rows.values() for r in rs)
        entry={}
        for ref,mode in [("baseline","zend"),("zend","buffer"),("buffer","kind"),("zend","kind"),("baseline","kind")]:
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
    if not all(x["baseline_vs_kind"]["eligible"] and x["zend_vs_kind"]["eligible"] for k,x in summary.items() if k!="lex"):
        raise SystemExit("Native buffer cursor did not meet performance gates")
finally:
    parser.write_text(original)
    cursor.write_bytes(original_cursor)
