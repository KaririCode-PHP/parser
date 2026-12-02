import json
import os
import statistics
import subprocess
import sys
from pathlib import Path

out = Path(sys.argv[1])
encoding = sys.argv[2]
out.mkdir(parents=True, exist_ok=True)
cpu = min(os.sched_getaffinity(0))
orders = [
    ["reference-a", "reference-b", "direct", "bounded"],
    ["reference-b", "bounded", "reference-a", "direct"],
    ["direct", "reference-a", "bounded", "reference-b"],
    ["bounded", "direct", "reference-b", "reference-a"],
]
rows = {v: [] for v in orders[0]}
for i, order in enumerate(orders):
    for arm in order:
        mode = "reference" if arm.startswith("reference-") else arm
        row = json.loads(subprocess.check_output(
            ["taskset", "-c", str(cpu), "php", "-d", "memory_limit=512M",
             "-d", "opcache.enable_cli=0", "-d", "opcache.jit=0",
             "tools/experiments/h263-components.php", mode, encoding],
            text=True, timeout=150))
        rows[arm].append(row)
        (out / f"{i}-{arm}.json").write_text(json.dumps(row, indent=2))
        print(json.dumps({"round": i, "arm": arm, "phases": {k: {m: v[m] for m in ["p50_ms","p95_ms"]} for k,v in row["phases"].items()}, "admission": row["admission"]}), flush=True)
ref = rows["reference-a"][0]
assert all(all(r[k] == ref[k] for k in ["php","encoding","files","manifest","digest","convert_digest","histogram","admission"]) for rs in rows.values() for r in rs)
assert all(set(r["isolated"]) == set(ref["isolated"]) for rs in rows.values() for r in rs)

def compare(left, right, scope, key):
    a = [r[scope][key] for r in rows[left]]
    b = [r[scope][key] for r in rows[right]]
    paired = [100 * (1-y["p50_ms"]/x["p50_ms"]) for x,y in zip(a,b)]
    p95 = 100*(statistics.median(r["p95_ms"] for r in b)/statistics.median(r["p95_ms"] for r in a)-1)
    return {"reference_p50_ms": statistics.median(r["p50_ms"] for r in a),
            "candidate_p50_ms": statistics.median(r["p50_ms"] for r in b),
            "paired_reductions_pct": paired, "reduction_pct": statistics.median(paired), "p95_change_pct": p95}

report = {"diagnostic_only": True, "encoding": encoding, "php": ref["php"],
          "files": ref["files"], "manifest": ref["manifest"], "digest": ref["digest"],
          "histogram": ref["histogram"], "admission": ref["admission"], "comparisons": {}}
for a,b in [("reference-a","reference-b"), ("reference-b","reference-a"), ("reference-a","direct"), ("reference-b","direct"), ("reference-a","bounded")]:
    report["comparisons"][a+"_vs_"+b] = {scope: {k: compare(a,b,scope,k) for k in ref[scope]} for scope in ["phases","isolated"]}
report["gc"] = {arm: {"runs": sum(g["runs"] for r in rs for g in r["phase_gc"]), "collected": sum(g["collected"] for r in rs for g in r["phase_gc"]), "phase_rss_bytes": statistics.median(r["phase_rss_bytes"] for r in rs)} for arm,rs in rows.items()}
(out / "summary.json").write_text(json.dumps(report, indent=2))
print(json.dumps(report, indent=2), flush=True)
# No performance acceptance is inferred from instrumented timings. The
# original H.2.6 gate remains failed. A workflow success means evidence only.
