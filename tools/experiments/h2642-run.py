import json
import os
import statistics
import subprocess
import sys
from pathlib import Path

out = Path("build/h2642")
out.mkdir(parents=True, exist_ok=True)
encoding = sys.argv[1]
cpu = min(os.sched_getaffinity(0))
orders = [
    ["reference", "direct", "prefix256", "prefix1024"],
    ["direct", "prefix1024", "reference", "prefix256"],
    ["prefix256", "reference", "prefix1024", "direct"],
    ["prefix1024", "prefix256", "direct", "reference"],
]
rows = {v: [] for v in orders[0]}
for i, order in enumerate(orders):
    for mode in order:
        r = json.loads(subprocess.check_output(
            ["taskset", "-c", str(cpu), "php", "-d", "memory_limit=512M",
             "-d", "opcache.enable_cli=0", "-d", "opcache.jit=0",
             "tools/experiments/h2642-admission.php", mode, encoding], text=True, timeout=240))
        rows[mode].append(r)
        (out / f"{i}-{mode}.json").write_text(json.dumps(r, indent=2))
ref = rows["reference"][0]
for rs in rows.values():
    for r in rs:
        assert all(r[k] == ref[k] for k in ["php","encoding","manifest","digest","edge_digest","edge_cases"])
        assert set(r["lanes"]) == set(ref["lanes"])
        for k,v in r["lanes"].items():
            assert all(v[m] == ref["lanes"][k][m] for m in ["cases","diagnostics","repeats"])
report = {"diagnostic_only": True, "encoding": encoding, "php":ref["php"], "manifest":ref["manifest"], "digest":ref["digest"], "edge_digest":ref["edge_digest"], "edge_cases":ref["edge_cases"], "lanes":{}}
for lane in ref["lanes"]:
    a = [r["lanes"][lane] for r in rows["reference"]]
    entry = {k:ref["lanes"][lane][k] for k in ["cases","diagnostics","repeats"]}
    entry["reference_p50_ms"] = statistics.median(r["p50_ms"] for r in a)
    for mode in ["direct","prefix256","prefix1024"]:
        b = [r["lanes"][lane] for r in rows[mode]]
        paired = [100*(1-y["p50_ms"]/x["p50_ms"]) for x,y in zip(a,b)]
        entry[mode] = {"p50_ms":statistics.median(r["p50_ms"] for r in b),
                       "paired_reductions_pct":paired, "reduction_pct":statistics.median(paired),
                       "p95_change_pct":100*(statistics.median(r["p95_ms"] for r in b)/statistics.median(r["p95_ms"] for r in a)-1)}
    report["lanes"][lane] = entry
    print(json.dumps({lane:entry}), flush=True)
report["rss_bytes"] = {mode:statistics.median(r["peak_rss_bytes"] for r in rs) for mode,rs in rows.items()}
(out/"summary.json").write_text(json.dumps(report,indent=2))
# Exploratory policy sweep, not a production acceptance run. All policies
# and all lanes are retained, including negative results.
