"""Same-corpus differential profiling, separate raw, coarse probes and Xdebug."""
import hashlib, json, os, statistics, subprocess, sys
from pathlib import Path

root = Path.cwd()
external = Path(sys.argv[1])
lane = sys.argv[2]
out = Path("build/j723") / lane
out.mkdir(parents=True, exist_ok=True)
cpu = min(os.sched_getaffinity(0))
engines = {
    "kariri": ("kariri", root/"vendor/autoload.php", root/"src"),
    "ffi": ("kariri", root/"vendor/autoload.php", root/"src"),
    "nikic59": ("nikic", root/"vendor/autoload.php", root/"vendor/nikic/php-parser/lib/PhpParser"),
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

# Exact J.7.2.2 scanner and adapter, without further candidate changes.
parser=root/"src/Parser/PhpParser.php"
original=parser.read_bytes()
anchor="        $probe = new DiagnosticBag();\n        $tokens = [];\n        foreach ($this->lexer->tokens(source: $source, bag: $probe) as $token) {"
assert original.decode().count(anchor)==1
patched=original.decode().replace(anchor,r"""        $native = \J72NativeLexer::collect($source, self::MAX_INDEXED_TOKENS);
        if ($native !== null) {
            $this->lexMs = self::elapsedMs($start);

            return TokenCursor::fromTokens(tokens: $native, bag: $this->bag, retainHistory: false);
        }
"""+anchor).encode()
def run(e,mode):
    engine,autoload,_=engines[e]
    parser.write_bytes(patched if e=="ffi" else original)
    try:
        env={**os.environ,"XDEBUG_MODE":"off","J72_RECORD_MODE":"compact-local"}
        cmd=["taskset","-c",str(cpu),"php","-d","memory_limit=512M","-d","opcache.enable_cli=0","-d","opcache.jit=0",
            "-d","ffi.enable=1","-d","auto_prepend_file="+str(root/"tools/experiments/j72-native.php"),
            "tools/experiments/j723-competition.php",engine,str(autoload),str(manifest.resolve()),mode]
        result=json.loads(subprocess.check_output(cmd,env=env,text=True,timeout=180))
        if e=="ffi":
            assert result["native_hits_last_batch"]>0,"No native acceleration"
        else:
            assert result["native_hits_last_batch"]==0 and result["native_misses_last_batch"]==0
        return result
    finally:
        parser.write_bytes(original)

verified={e:run(e,"verify") for e in engines}
keys=["php","target","files","bytes","manifest_sha256","acceptance","accepted","opcache_cli","jit"]
for e,v in verified.items():
    save(e+"-verify",v)
    assert v["accepted"]==len(entries)
    assert all(v[k]==verified["kariri"][k] for k in keys)
    assert v["observations"]==verified["kariri"]["observations"]
    if e.startswith("nikic"):
        assert v["version"].lstrip("v")=={"nikic59":"5.9.0","nikic510":"5.10.0"}[e]
assert verified["ffi"]["identity_digest"]==verified["kariri"]["identity_digest"],"Full Kariri output mismatch"
print(json.dumps({"identity":True,"files":len(entries),"native_hits":verified["ffi"]["native_hits_last_batch"],"native_misses":verified["ffi"]["native_misses_last_batch"]}),flush=True)
orders=[["kariri","ffi","nikic510","nikic59"],
        ["ffi","nikic59","kariri","nikic510"],
        ["nikic59","nikic510","ffi","kariri"],
        ["nikic510","kariri","nikic59","ffi"]]
rows={e:[] for e in engines}
for i,order in enumerate(orders):
    for e in order:
        r=run(e,"measure")
        assert all(r[k]==verified[e][k] for k in keys+["version","reference","native_hits_last_batch","native_misses_last_batch"])
        rows[e].append(r)
        save(f"{e}-{i}",r)
    print(json.dumps({"round":i,"p50_ms":{e:rows[e][-1]["p50_ms"] for e in engines}}),flush=True)
summary={"diagnostic_only":True,"lane":lane,"files":len(entries),"bytes":verified["kariri"]["bytes"],
         "php":verified["kariri"]["php"],"native_hits":verified["ffi"]["native_hits_last_batch"],
         "native_misses":verified["ffi"]["native_misses_last_batch"],"engines":{},"comparisons":{}}
for e,rs in rows.items():
    summary["engines"][e]={k:statistics.median(r[k] for r in rs) for k in ["p50_ms","p95_ms","peak_rss_bytes"]}
    summary["engines"][e]["reference"]=verified[e]["reference"]
def median(e,k):return summary["engines"][e][k]
pairs=[100*(1-b["p50_ms"]/a["p50_ms"]) for a,b in zip(rows["kariri"],rows["ffi"])]
summary["comparisons"]["ffi_vs_php"]={"paired_reductions_pct":pairs,"reduction_pct":statistics.median(pairs),
    "p95_change_pct":100*(median("ffi","p95_ms")/median("kariri","p95_ms")-1),
    "rss_change_pct":100*(median("ffi","peak_rss_bytes")/median("kariri","peak_rss_bytes")-1)}
for e in ["nikic59","nikic510"]:
    before=median("kariri","p50_ms")/median(e,"p50_ms")
    after=median("ffi","p50_ms")/median(e,"p50_ms")
    summary["comparisons"][e]={"php_ratio":before,"ffi_ratio":after,
        "php_gap_ms":median("kariri","p50_ms")-median(e,"p50_ms"),
        "ffi_gap_ms":median("ffi","p50_ms")-median(e,"p50_ms"),
        "excess_gap_reduction_pct":100*(before-after)/(before-1) if before>1 else None,
        "paired_php_ratios":[a["p50_ms"]/b["p50_ms"] for a,b in zip(rows["kariri"],rows[e])],
        "paired_ffi_ratios":[a["p50_ms"]/b["p50_ms"] for a,b in zip(rows["ffi"],rows[e])]}
save("summary",summary)
print(json.dumps({"competition":summary}),flush=True)
