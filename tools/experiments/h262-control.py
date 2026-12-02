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
# Each arm occupies every ordinal position once. A and B execute identical
# reference code in independent fresh processes. No selective repeat.
orders = [
    ["reference-a", "reference-b", "direct", "bounded"],
    ["reference-b", "bounded", "reference-a", "direct"],
    ["direct", "reference-a", "bounded", "reference-b"],
    ["bounded", "direct", "reference-b", "reference-a"],
]
rows = {v: [] for v in orders[0]}
for round_id, order in enumerate(orders):
    for arm in order:
        mode = "reference" if arm.startswith("reference-") else arm
        result = json.loads(subprocess.check_output(
            ["taskset", "-c", str(cpu), "php", "-d", "memory_limit=512M",
             "-d", "opcache.enable_cli=0", "-d", "opcache.jit=0",
             "tools/experiments/h26-benchmark.php", mode, "ordinary", encoding],
            text=True, timeout=120))
        rows[arm].append(result)
        (out / f"{round_id}-{arm}.json").write_text(json.dumps(result, indent=2))
        print(json.dumps({"round": round_id, "arm": arm, "result": result}), flush=True)
ref = rows["reference-a"][0]
assert all(all(r[k] == ref[k] for k in ["php", "files", "digest", "lane", "encoding", "samples"]) for rs in rows.values() for r in rs)
assert ref["samples"] == 20

def compare(a, b):
    left, right = rows[a], rows[b]
    reductions = [100 * (1 - y["p50_ms"] / x["p50_ms"]) for x, y in zip(left, right)]
    def delta(key):
        return 100 * (statistics.median(r[key] for r in right) / statistics.median(r[key] for r in left) - 1)
    p95, rss = delta("p95_ms"), delta("rss_bytes")
    median = statistics.median(reductions)
    return {"paired_reductions_pct": reductions, "reduction_pct": median,
            "p95_change_pct": p95, "rss_change_pct": rss,
            "eligible": median >= -2 and p95 <= 2 and rss <= 2}

report = {
    "encoding": encoding, "diagnostic_only": True,
    "aa_forward": compare("reference-a", "reference-b"),
    "aa_reverse": compare("reference-b", "reference-a"),
    "direct_vs_a": compare("reference-a", "direct"),
    "direct_vs_b": compare("reference-b", "direct"),
    "bounded_vs_a": compare("reference-a", "bounded"),
    "bounded_vs_b": compare("reference-b", "bounded"),
}
report["control_stable"] = report["aa_forward"]["eligible"] and report["aa_reverse"]["eligible"]
report["diagnostic_pass"] = report["control_stable"] and report["direct_vs_a"]["eligible"] and report["direct_vs_b"]["eligible"]
(out / "summary.json").write_text(json.dumps(report, indent=2))
print(json.dumps(report, indent=2))
if not report["diagnostic_pass"]:
    raise SystemExit("Ordinary control diagnostic inconclusive or candidate failed")
