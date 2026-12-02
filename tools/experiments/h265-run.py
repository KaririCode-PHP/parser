import json, os, statistics, subprocess, sys
from pathlib import Path

out = Path(sys.argv[1])
encoding = sys.argv[2]
out.mkdir(parents=True, exist_ok=True)
cpu = min(os.sched_getaffinity(0))
orders = [
    ["reference-a", "reference-b", "direct"],
    ["reference-b", "direct", "reference-a"],
    ["direct", "reference-a", "reference-b"],
    ["direct", "reference-b", "reference-a"],
]
def run(arm, lane):
    mode = "reference" if arm.startswith("reference") else arm
    return json.loads(subprocess.check_output(
        ["taskset", "-c", str(cpu), "php", "-d", "memory_limit=512M",
         "-d", "opcache.enable_cli=0", "-d", "opcache.jit=0",
         "tools/experiments/h265-benchmark.php", mode, lane, encoding],
        text=True, timeout=150))
report = {"encoding": encoding, "verify": run("verify", "ordinary"), "lanes": {}}
def compare(a,b,primary=False):
    paired = [100*(1-y["p50_ms"]/x["p50_ms"]) for x,y in zip(a,b)]
    def delta(key):
        return 100*(statistics.median(r[key] for r in b)/statistics.median(r[key] for r in a)-1)
    reduction = statistics.median(paired)
    p95,rss = delta("p95_ms"),delta("rss_bytes")
    return {"reference_p50_ms":statistics.median(r["p50_ms"] for r in a),
            "candidate_p50_ms":statistics.median(r["p50_ms"] for r in b),
            "paired_reductions_pct":paired,"reduction_pct":reduction,
            "p95_change_pct":p95,"rss_change_pct":rss,
            "eligible":p95<=2 and rss<=2 and (min(paired)>0 and reduction>=5 if primary else reduction>=-2)}
for lane in ["empty-convert","ordinary","malformed","malformed-convert","dense"]:
    rows = {v: [] for v in orders[0]}
    for i, order in enumerate(orders):
        for arm in order:
            r = run(arm,lane)
            rows[arm].append(r)
            (out/f"{lane}-{arm}-{i}.json").write_text(json.dumps(r,indent=2))
    a,b,c = rows["reference-a"],rows["reference-b"],rows["direct"]
    ref = a[0]
    assert all(all(r[k]==ref[k] for k in ["php","files","digest","lane","encoding","samples"]) for rs in rows.values() for r in rs)
    result = {"a_vs_b":compare(a,b),"b_vs_a":compare(b,a),
              "a_vs_direct":compare(a,c,lane=="empty-convert"),
              "b_vs_direct":compare(b,c,lane=="empty-convert")}
    report["lanes"][lane] = result
    print(json.dumps({lane:result}),flush=True)
(out/"summary.json").write_text(json.dumps(report,indent=2))
if not all(v["eligible"] for lane in report["lanes"].values() for v in lane.values()):
    raise SystemExit("Empty-bag standalone qualification failed")
