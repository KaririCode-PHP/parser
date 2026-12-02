import json, os, statistics, subprocess, sys
from pathlib import Path

out = Path(sys.argv[1])
encoding = sys.argv[2]
out.mkdir(parents=True, exist_ok=True)
cpu = min(os.sched_getaffinity(0))
variants = ["reference", "bounded", "direct"]
def run(mode, lane):
    return json.loads(subprocess.check_output(
        ["taskset", "-c", str(cpu), "php", "-d", "memory_limit=512M",
         "-d", "opcache.enable_cli=0", "-d", "opcache.jit=0",
         "tools/experiments/h26-benchmark.php", mode, lane, encoding],
        text=True, timeout=90))
report = {"encoding": encoding, "verify": run("verify", "ordinary") if encoding == "all" else None, "lanes": {}}
for lane in ["ordinary", "malformed", "malformed-convert", "dense"]:
    rows = {v: [] for v in variants}
    for i in range(4):
        for v in [variants, list(reversed(variants)), ["bounded", "direct", "reference"], ["reference", "direct", "bounded"]][i]:
            r = run(v, lane)
            rows[v].append(r)
            (out/f"{lane}-{v}-{i}.json").write_text(json.dumps(r, indent=2))
    ref = rows["reference"][0]
    assert all(all(r[k]==ref[k] for k in ["php","files","digest","lane","encoding","samples"]) for rs in rows.values() for r in rs)
    result = {}
    for v, rs in rows.items():
        vals = {k:statistics.median(r[k] for r in rs) for k in ["p50_ms","p95_ms","rss_bytes"]}
        paired = [100*(1-b["p50_ms"]/a["p50_ms"]) for a,b in zip(rows["reference"],rs)]
        vals["paired_reductions_pct"] = paired
        vals["reduction_pct"] = statistics.median(paired)
        vals["p95_change_pct"] = 100*(vals["p95_ms"]/statistics.median(r["p95_ms"] for r in rows["reference"])-1)
        vals["rss_change_pct"] = 100*(vals["rss_bytes"]/statistics.median(r["rss_bytes"] for r in rows["reference"])-1)
        vals["eligible"] = vals["p95_change_pct"]<=2 and vals["rss_change_pct"]<=2 and (min(paired)>0 and vals["reduction_pct"]>=5 if lane=="dense" else vals["reduction_pct"]>=-2)
        vals["vs_bounded_pct"] = statistics.median(100*(1-b["p50_ms"]/a["p50_ms"]) for a,b in zip(rows["bounded"],rs))
        result[v] = vals
    report["lanes"][lane] = result
    print(json.dumps({lane:result}), flush=True)
print(json.dumps(report,indent=2))
(out/"summary.json").write_text(json.dumps(report,indent=2))

if not all(lane['direct']['eligible'] for lane in report['lanes'].values()):
    raise SystemExit('Production LSP performance gate failed')
