"""Same-corpus differential profiling, separate raw, coarse probes and Xdebug."""
import hashlib, json, os, statistics, subprocess, sys
from pathlib import Path

root = Path.cwd()
external = Path(sys.argv[1])
lane = sys.argv[2]
out = Path("build/j83") / lane
out.mkdir(parents=True, exist_ok=True)
cpu = min(os.sched_getaffinity(0))
engines = {
    "kariri": ("kariri", root/"vendor/autoload.php", root/"src"),
    "zend": ("kariri", root/"vendor/autoload.php", root/"src"),
    "nikic510": ("nikic", external/"vendor/autoload.php", external/"vendor/nikic/php-parser/lib/PhpParser"),
}
directory = {"own":root/"src","nikic":root/"vendor/nikic/php-parser/lib","symfony":external/"vendor/symfony/console"}[lane]
# Freeze bytes BEFORE any engine source is patched. The own and nikic
# cohorts contain the files being instrumented.
frozen = out/"frozen"
entries=[]
for p in sorted(directory.rglob("*.php")):
    rel = p.relative_to(directory)
    if p.stat().st_size >= 61440 or {"test","tests","fixture","fixtures"}.intersection(x.lower() for x in rel.parts[:-1]):
        continue
    data = p.read_bytes()
    dst = frozen/rel
    dst.parent.mkdir(parents=True, exist_ok=True)
    dst.write_bytes(data)
    entries.append({"id":rel.as_posix(),"path":str(dst.resolve()),"sha256":hashlib.sha256(data).hexdigest()})
assert entries
manifest=out/"manifest.json"
manifest.write_text(json.dumps(entries,sort_keys=True))
def save(name,row):
    (out/(name+".json")).write_text(json.dumps(row,indent=2))
parser=root/"src/Parser/PhpParser.php"
anchor="        $probe = new DiagnosticBag();\n        $tokens = [];\n        foreach ($this->lexer->tokens(source: $source, bag: $probe) as $token) {"
def run(e,mode,graph_dir=None):
    saved=parser.read_bytes()
    try:
        if e=="zend":
            text=saved.decode()
            assert text.count(anchor)==1
            text=text.replace(anchor,r"""        $native = \J73ExtensionLexer::collect($source, self::MAX_INDEXED_TOKENS);
        if ($native !== null) {
            ++\J7Probe::$nativeHits;
            $this->lexMs = self::elapsedMs($start);

            return TokenCursor::fromTokens(tokens: $native, bag: $this->bag, retainHistory: false);
        }
        ++\J7Probe::$nativeMisses;
"""+anchor)
            parser.write_text(text)
        return execute(e,mode,graph_dir)
    finally:
        parser.write_bytes(saved)
def execute(e,mode,graph_dir=None):
    engine,autoload,_=engines[e]
    env={**os.environ,"XDEBUG_MODE":"profile" if graph_dir else "off"}
    cmd=["taskset","-c",str(cpu),"php","-d","memory_limit=512M","-d","opcache.enable_cli=0","-d","opcache.jit=0"]
    cmd+=["-d","ffi.enable=0","-d","auto_prepend_file="+str(root/"tools/experiments/j73-extension.php")]
    if e=="zend":cmd+=["-d","extension="+str(root/"build/j72/kc_lexer_research.so")]
    if graph_dir:
        graph_dir.mkdir(parents=True,exist_ok=True)
        cmd+=["-d","xdebug.start_with_request=yes","-d",f"xdebug.output_dir={graph_dir.resolve()}","-d","xdebug.use_compression=1"]
    cmd+=["tools/experiments/j83-profile.php",engine,str(autoload),str(manifest.resolve()),mode]
    return json.loads(subprocess.check_output(cmd,env=env,text=True,timeout=240))
def wrap(s,statement,label):
    if s.count(statement)!=1:
        raise RuntimeError("Anchor drift: "+statement)
    # All anchors are complete single statements. Only accepted files are
    # profiled. Error paths that throw are not treated as timing evidence.
    return s.replace(statement,"$j7Clock = hrtime(true); "+statement+" \\J7Probe::add('"+label+"', $j7Clock);")
def patched(e):
    _,_,src=engines[e]
    if e in ["kariri","zend"]:
        p=src/"Parser/PhpParser.php"
        s=p.read_text()
        for stmt,label in [
            ("[$ast, $timings] = $this->parseSyntax(source: $source, optimize: $config->optimize && $budget === null, budget: $budget);","syntax_total"),
            ("Php84CompatibilityRules::check(node: $ast, bag: $this->bag, budget: $budget);","compat84"),
            ("Php85CompatibilityRules::check(node: $ast, bag: $this->bag, budget: $budget);","compat85"),
            ("$timings = $this->runSemantic(ast: $ast, config: $config, timings: $timings, budget: $budget);","semantic_dispatch"),
        ]:
            s=wrap(s,stmt,label)
        return {p:s}
    p=src/"ParserAbstract.php"
    s=p.read_text()
    for stmt,label in [
        ("$this->tokens = $this->lexer->tokenize($code, $this->errorHandler);","lexer_total"),
        ("$result = $this->doParse();","grammar"),
        ("$traverser->traverse($result);","comments"),
    ]:
        s=wrap(s,stmt,label)
    q=src/"Lexer.php"
    t=q.read_text()
    for stmt,label in [
        ("$tokens = @Token::tokenize($code);","native_tokenizer"),
        ("$this->postprocessTokens($tokens, $errorHandler);","lexer_postprocess"),
    ]:
        t=wrap(t,stmt,label)
    return {p:s,q:t}
def phases(e):
    variants=patched(e)
    original={p:p.read_bytes() for p in variants}
    try:
        for p,s in variants.items():
            p.write_text(s)
            subprocess.run(["php","-l",str(p)],check=True,stdout=subprocess.DEVNULL)
        yield
    finally:
        for p,content in original.items():
            p.write_bytes(content)
from contextlib import contextmanager
phase_context=contextmanager(phases)
keys=["engine","php","version","reference","target","files","bytes","manifest_sha256","acceptance","opcache_cli","jit","native_hits","native_misses"]
def equal(a,b,ks):
    if any(a[k]!=b[k] for k in ks):
        raise RuntimeError("Identity or metadata mismatch")
verified={e:run(e,"verify") for e in engines}
for e,v in verified.items():
    save(e+"-verify",v)
    if v["accepted"]!=len(entries):
        raise RuntimeError("Accepted workload required")
    if e=="nikic510" and v["version"].lstrip("v") != "5.10.0":
        raise RuntimeError("Version drift")
    equal(verified["kariri"],v,["php","target","files","bytes","manifest_sha256","acceptance"])
    if any(v["observations"][k]!=verified["kariri"]["observations"][k] for k in v["observations"]):
        raise RuntimeError("Common declaration mismatch")
    if e=="zend":
        assert v["identity_digest"]==verified["kariri"]["identity_digest"]
        assert v["native_hits"]=={"own":273,"nikic":268,"symfony":120}[lane]
        assert v["native_hits"]+v["native_misses"]==len(entries)
    else:
        assert v["native_hits"]==v["native_misses"]==0
    with phase_context(e):
        check=run(e,"verify")
        equal(v,check,keys+["identity_digest","observations"])
        save(e+"-instrumented-verify",check)
rows={e:{"raw":[],"phase":[]} for e in engines}
labels=["kariri","zend","nikic510"]
orders=[[labels[(i+j)%3] for j in range(3)] for i in range(3)]
orders += [list(reversed(o)) for o in orders]
for i,order in enumerate(orders):
    for e in order:
        for mode in (["raw","phase"] if i%2==0 else ["phase","raw"]):
            if mode=="phase":
                with phase_context(e):
                    r=run(e,"phase")
            else:
                r=run(e,"measure")
            equal(verified[e],r,keys)
            rows[e][mode].append(r)
            save(f"{e}-{mode}-{i}",r)
def partition(e,s):
    p=s["probe_ms"]
    wall=s["wall_ms"]
    if e in ["kariri","zend"]:
        lex=s["existing_pass_ms"].get("Lex",0)
        parse=s["existing_pass_ms"].get("Parse",0)
        syntax=p["syntax_total"]
        compat=p.get("compat84",0)+p.get("compat85",0)
        return {"lexer":lex,"grammar":parse,"postcheck":compat,"syntax_residual":syntax-lex-parse,
                "other":wall-syntax-compat,
                "semantic_dispatch_nested":p.get("semantic_dispatch",0)}
    lexer=p["lexer_total"]
    return {"lexer":lexer,"grammar":p["grammar"],"postcheck":p.get("comments",0),"syntax_residual":0,
            "other":wall-lexer-p["grammar"]-p.get("comments",0),
            "native_tokenizer_nested":p.get("native_tokenizer",0),
            "lexer_postprocess_nested":p.get("lexer_postprocess",0),
            "lexer_other_nested":lexer-p.get("native_tokenizer",0)-p.get("lexer_postprocess",0)}
summary={"diagnostic_only":True,"lane":lane,"files":len(entries),"cpu":cpu,
         "revision":subprocess.check_output(["git","rev-parse","HEAD"],text=True).strip(),
         "engines":{},"gap":{}}
for e,v in rows.items():
    raw=statistics.median(r["p50_ms"] for r in v["raw"])
    instrumented=statistics.median(r["p50_ms"] for r in v["phase"])
    samples=[partition(e,s) for r in v["phase"] for s in r["phase_samples"]]
    agg={k:statistics.median(x[k] for x in samples) for k in samples[0]}
    summary["engines"][e]={"raw_p50_ms":raw,"phase_p50_ms":instrumented,
                           "instrumentation_overhead_pct":100*(instrumented/raw-1),
                           "phase_median_ms":agg,"reference":verified[e]["reference"]}
    # Profile original (unpatched) engine. Profiler timing is diagnostic
    # only and NOT subtracted from raw timing.
    gd=out/e/"graph"
    r=run(e,"graph",gd)
    equal(verified[e],r,keys)
    save(e+"-graph-contract",r)
    profiles=list(gd.glob("cachegrind.out.*"))
    if len(profiles)!=1:
        raise RuntimeError("Expected one Xdebug profile")
    subprocess.run([sys.executable,"tools/experiments/j83-callgraph.py",str(profiles[0]),str(out/e)],check=True)
    top=json.loads((out/e/"callgraph.json").read_text())
    summary["engines"][e]["profile_top15"]=top["functions"][:15]
    summary["engines"][e]["profile_top15_edges"]=top["edges"][:15]
for e in ["kariri","zend"]:
    a=summary["engines"][e]
    b=summary["engines"]["nikic510"]
    summary["gap"][e]={"raw_ratio":a["raw_p50_ms"]/b["raw_p50_ms"],
                       "raw_gap_ms":a["raw_p50_ms"]-b["raw_p50_ms"],
                       "instrumented_phase_deltas_ms":{k:a["phase_median_ms"][k]-b["phase_median_ms"][k] for k in ["lexer","grammar","postcheck","syntax_residual","other"]},
                       "note":"postcheck differs in meaning; medians not additive; phase deltas diagnostic"}
    if e=="zend":
        phases=a["phase_median_ms"]
        gap=summary["gap"][e]["raw_gap_ms"]
        summary["gap"][e]["diagnostic_phase_ceilings"]={k:{"phase_ms":phases[k],"gap_to_phase_ratio":gap/phases[k] if phases[k]>0 else None} for k in ["lexer","grammar","postcheck"]}
save("summary",summary)
print(json.dumps({"residual_profile":summary}),flush=True)
