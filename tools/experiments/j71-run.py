"""Same-corpus differential profiling, separate raw, coarse probes and Xdebug."""
import hashlib, json, os, statistics, subprocess, sys
from pathlib import Path

root = Path.cwd()
external = Path(sys.argv[1])
lane = sys.argv[2]
out = Path("build/j71") / lane
out.mkdir(parents=True, exist_ok=True)
cpu = min(os.sched_getaffinity(0))
engines = {
    "kariri": ("kariri", root/"vendor/autoload.php", root/"src"),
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

parser = root/"src/Parser/PhpParser.php"
original = parser.read_bytes()
anchor = "        $probe = new DiagnosticBag();\n        $tokens = [];\n        foreach ($this->lexer->tokens(source: $source, bag: $probe) as $token) {"
replacement = """        $replayed = \\J71Replay::load($source);
        if ($replayed !== null) {
            $this->lexMs = self::elapsedMs($start);

            return TokenCursor::fromTokens(tokens: $replayed, bag: $this->bag, retainHistory: false);
        }
""" + anchor
if original.decode().count(anchor)!=1:
    raise RuntimeError("Indexed probe anchor drift")
patched = original.decode().replace(anchor,replacement).encode()
def run(mode,verify=False):
    parser.write_bytes(patched if mode in ["reconstruct","reuse"] else original)
    try:
        subprocess.run(["php","-l",str(parser)],check=True,stdout=subprocess.DEVNULL)
        return json.loads(subprocess.check_output([
            "taskset","-c",str(cpu),"php","-d","memory_limit=512M",
            "-d","opcache.enable_cli=0","-d","opcache.jit=0",
            "tools/experiments/j71-replay.php",str(root/"vendor/autoload.php"),
            str(manifest.resolve()),mode,"verify" if verify else "measure"
        ],env={**os.environ,"XDEBUG_MODE":"off"},text=True,timeout=150))
    finally:
        parser.write_bytes(original)
modes=["baseline","reconstruct","reuse"]
identities={m:run(m,True) for m in modes}
keys=["php","files","bytes","manifest","eligible","eligible_tokens","digest"]
for m,r in identities.items():
    assert all(r[k]==identities["baseline"][k] for k in keys)
    save(m+"-verify",r)
orders=[["baseline","reconstruct","reuse"],["reconstruct","reuse","baseline"],
        ["reuse","baseline","reconstruct"],["reuse","reconstruct","baseline"],
        ["reconstruct","baseline","reuse"],["baseline","reuse","reconstruct"]]
rows={m:[] for m in modes+["native-raw","custom-raw"]}
for i,order in enumerate(orders):
    for m in order+(["native-raw","custom-raw"] if i%2==0 else ["custom-raw","native-raw"]):
        r=run(m)
        assert all(r[k]==identities["baseline"][k] for k in keys if k!="digest")
        rows[m].append(r)
        save(f"{m}-{i}",r)
report={"diagnostic_only":True,"files":len(entries),"lane":lane,"eligible":identities["baseline"]["eligible"],
        "eligible_tokens":identities["baseline"]["eligible_tokens"],"engines":{}}
for m,rs in rows.items():
    entry={k:statistics.median(r[k] for r in rs) for k in ["p50_ms","p95_ms","lex_p50_ms","parse_p50_ms","rss_bytes"]}
    if m in modes:
        reductions=[100*(1-y["p50_ms"]/x["p50_ms"]) for x,y in zip(rows["baseline"],rs)]
        entry["paired_reductions_pct"]=reductions
        entry["reduction_pct"]=statistics.median(reductions)
    entry["counts"]=rs[0]["counts"]
    report["engines"][m]=entry
save("summary",report)
print(json.dumps(report,indent=2))
