"""Pinned same-runner competition; report differences rather than hide them."""
import hashlib
import json
import os
from pathlib import Path
import statistics
import subprocess
import sys

root = Path(__file__).resolve().parents[2]
out = Path(sys.argv[1])
external = Path(sys.argv[2])
out.mkdir(parents=True, exist_ok=True)
cpu = min(os.sched_getaffinity(0))
script = root / "tools/experiments/competition-j1.php"
engines = {
    "kariri": ("kariri", root / "vendor/autoload.php"),
    "nikic59": ("nikic", root / "vendor/autoload.php"),
    "nikic510": ("nikic", external / "vendor/autoload.php"),
}
lanes = {
    "own": root / "src",
    "nikic": root / "vendor/nikic/php-parser/lib",
    "symfony-console": external / "vendor/symfony/console",
}
report = {"cpu": cpu, "revision": subprocess.check_output(["git", "rev-parse", "HEAD"], text=True).strip(),
          "locks": {str(p): hashlib.sha256(p.read_bytes()).hexdigest()
                    for p in [root / "composer.lock", external / "composer.lock"]},
          "lanes": {}}
orders = [list(engines), list(reversed(engines)),
          ["nikic59", "kariri", "nikic510"], ["nikic510", "kariri", "nikic59"]]

def run(engine, manifest, mode):
    name, autoload = engines[engine]
    cmd = ["taskset", "-c", str(cpu), "php", "-d", "memory_limit=512M",
           "-d", "opcache.enable_cli=0", "-d", "opcache.jit=0",
           str(script), name, str(autoload), str(manifest), mode]
    return json.loads(subprocess.check_output(cmd, text=True, timeout=90))

for lane, directory in lanes.items():
    paths = sorted(p for p in directory.rglob("*.php")
                   if p.is_file() and p.stat().st_size < 61440
                   and not {"test", "tests", "fixture", "fixtures"}.intersection(
                       v.lower() for v in p.relative_to(directory).parts[:-1]))
    if not paths:
        raise RuntimeError("Empty corpus: " + lane)
    manifest = out / (lane + "-manifest.json")
    manifest.write_text(json.dumps([{"id": p.relative_to(directory).as_posix(),
                                    "path": str(p),
                                    "sha256": hashlib.sha256(p.read_bytes()).hexdigest()}
                                   for p in paths], sort_keys=True))
    verified = {e: run(e, manifest, "verify") for e in engines}
    for e, v in verified.items():
        (out / f"{lane}-{e}-verify.json").write_text(json.dumps(v, indent=2))
    rows = {e: [] for e in engines}
    for order in orders:
        for e in order:
            r = run(e, manifest, "measure")
            v = verified[e]
            for k in ["engine", "php", "version", "reference", "target", "files",
                      "bytes", "manifest_sha256", "acceptance", "opcache_cli", "jit"]:
                if r[k] != v[k]:
                    raise RuntimeError("Unstable comparison: " + lane + "/" + e + "/" + k)
            rows[e].append(r)
            (out / f"{lane}-{e}-{len(rows[e])}.json").write_text(json.dumps(r, indent=2))
    baseline = verified["kariri"]
    for e, v in verified.items():
        for k in ["php", "target", "files", "bytes", "manifest_sha256", "opcache_cli", "jit"]:
            if v[k] != baseline[k]:
                raise RuntimeError("Incomparable contract: " + k)
    for e, version in [("nikic59", "5.9.0"), ("nikic510", "5.10.0")]:
        if verified[e]["version"].lstrip("v") != version:
            raise RuntimeError("Incorrect competitor pin")
    entry = {"files": baseline["files"], "bytes": baseline["bytes"], "engines": {}, "comparisons": {}}
    for e, samples in rows.items():
        entry["engines"][e] = {"accepted": verified[e]["accepted"],
                                "version": verified[e]["version"],
                                "reference": verified[e]["reference"],
                                **{k: statistics.median(r[k] for r in samples)
                                   for k in ["p50_ms", "p95_ms", "peak_rss_bytes"]}}
    for e in ["nikic59", "nikic510"]:
        a, b = baseline["observations"], verified[e]["observations"]
        acceptance = [k for k in a if a[k]["accepted"] != b[k]["accepted"]]
        common = [k for k in a if a[k]["accepted"] and b[k]["accepted"]]
        structure = [k for k in common if a[k]["declarations"] != b[k]["declarations"]]
        ratio = statistics.median(x["p50_ms"]/y["p50_ms"]
                                  for x, y in zip(rows["kariri"], rows[e]))
        entry["comparisons"][e] = {
            "acceptance_differences": acceptance, "common_accepted": len(common),
            "declaration_multiset_differences": structure,
            "paired_kariri_to_nikic_ratio": ratio,
            "reduction_to_match_pct": max(0, 100*(1-1/ratio)),
            "comparable_on_measured_invariants": not acceptance and not structure,
        }
    report["lanes"][lane] = entry
    print(json.dumps({lane: entry}, indent=2), flush=True)
(out / "summary.json").write_text(json.dumps(report, indent=2))
