"""Same-contract structural query workload, including parse/build/output."""
import hashlib
import json
import os
from pathlib import Path
import statistics
import subprocess
import sys

root = Path(__file__).resolve().parents[2]
out = Path(sys.argv[1]).resolve()
requests = int(sys.argv[2])
batch = int(sys.argv[3])
out.mkdir(parents=True, exist_ok=True)
cpu = min(os.sched_getaffinity(0))
manifest = out / "manifest.json"
entries = []
for name, directory in [("own", root/"src"), ("external", root/"vendor/nikic/php-parser/lib")]:
    for p in sorted(directory.rglob("*.php")):
        relative = p.relative_to(directory)
        if p.is_file() and p.stat().st_size < 61440 and not {"test", "tests", "fixture", "fixtures"}.intersection(x.lower() for x in relative.parts[:-1]):
            entries.append({"id": name+"/"+relative.as_posix(), "path": str(p), "sha256": hashlib.sha256(p.read_bytes()).hexdigest()})
manifest.write_text(json.dumps(entries, sort_keys=True))
if not entries:
    raise RuntimeError("Empty manifest")
def run(mode):
    cmd = ["taskset", "-c", str(cpu), "php", "-d", "memory_limit=512M", "-d", "opcache.enable_cli=0", "-d", "opcache.jit=0",
           str(root/"tools/experiments/j433-benchmark.php"), mode, str(requests), str(manifest), str(batch)]
    return json.loads(subprocess.check_output(cmd, text=True, timeout=90))

verify = run("verify") if requests == 1 else None
variants = ["reference", "array", "fused", "adaptive"]
rows = {v: [] for v in variants}
for order in [variants, list(reversed(variants)), ["fused", "adaptive", "reference", "array"], ["array", "reference", "adaptive", "fused"]]:
    for v in order:
        r = run(v)
        rows[v].append(r)
        (out/f"{v}-{len(rows[v])}.json").write_text(json.dumps(r, indent=2))
ref = rows["reference"][0]
for rs in rows.values():
    for r in rs:
        assert all(r[k] == ref[k] for k in ["php", "files", "bytes", "manifest", "accepted", "digest", "requests", "batch_size"])
report = {"verify": verify, "files": ref["files"], "bytes": ref["bytes"], "accepted": ref["accepted"],
          "requests": requests, "batch_size": batch, "digest": ref["digest"], "modes": {}}
for v, rs in rows.items():
    vals = {k: statistics.median(r[k] for r in rs) for k in ["p50_ms", "p95_ms", "rss_bytes"]}
    vals["paired_reduction_pct"] = statistics.median(100*(1-b["p50_ms"]/a["p50_ms"]) for a,b in zip(rows["reference"],rs))
    vals["paired_vs_array_pct"] = statistics.median(100*(1-b["p50_ms"]/a["p50_ms"]) for a,b in zip(rows["array"],rs))
    vals["p95_change_pct"] = 100*(vals["p95_ms"]/statistics.median(r["p95_ms"] for r in rows["reference"])-1)
    vals["rss_change_pct"] = 100*(vals["rss_bytes"]/statistics.median(r["rss_bytes"] for r in rows["reference"])-1)
    vals["paired_vs_fused_pct"] = statistics.median(100*(1-b["p50_ms"]/a["p50_ms"]) for a,b in zip(rows["fused"],rs))
    vals["paired_reductions_pct"] = [100*(1-b["p50_ms"]/a["p50_ms"]) for a,b in zip(rows["reference"],rs)]
    vals["stats"] = rs[0]["stats"]
    assert all(r["stats"] == rs[0]["stats"] for r in rs)
    report["modes"][v] = vals
print(json.dumps(report, indent=2), flush=True)
(out/"summary.json").write_text(json.dumps(report, indent=2))
