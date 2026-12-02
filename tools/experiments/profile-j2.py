"""Same cohorts and single-core settings as J.1; isolated phase probes."""
import hashlib
import json
import os
from pathlib import Path
import statistics
import subprocess
import sys

root = Path(__file__).resolve().parents[2]
out = Path(sys.argv[1]).resolve()
external = Path(sys.argv[2]).resolve()
out.mkdir(parents=True, exist_ok=True)
cpu = min(os.sched_getaffinity(0))
lanes = {"own": root / "src",
         "nikic": root / "vendor/nikic/php-parser/lib",
         "symfony-console": external / "vendor/symfony/console"}
modes = ["lex", "cursor", "syntax84", "syntax85", "syntax86", "semantic84", "compat"]
report = {"cpu": cpu, "revision": subprocess.check_output(["git", "rev-parse", "HEAD"], text=True).strip(),
          "lanes": {}}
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
    rows = {m: [] for m in modes}
    for order in [modes, list(reversed(modes)), modes[3:]+modes[:3], list(reversed(modes[3:]+modes[:3]))]:
        for mode in order:
            cmd = ["taskset", "-c", str(cpu), "php", "-d", "memory_limit=512M",
                   "-d", "opcache.enable_cli=0", "-d", "opcache.jit=0",
                   str(root/"tools/experiments/profile-j2.php"), mode, str(manifest)]
            r = json.loads(subprocess.check_output(cmd, text=True, timeout=90))
            rows[mode].append(r)
            (out / f"{lane}-{mode}-{len(rows[mode])}.json").write_text(json.dumps(r, indent=2))
    ref = rows["syntax84"][0]
    for mode, rs in rows.items():
        for r in rs:
            assert all(r[k] == ref[k] for k in ["php", "manifest_sha256", "files", "bytes"])
            assert all(r[k] == rs[0][k] for k in ["accepted", "acceptance_digest", "diagnostics", "tokens"])
    assert rows["lex"][0]["tokens"] == rows["cursor"][0]["tokens"]
    assert ref["accepted"] == ref["files"]
    summary = {"files": ref["files"], "bytes": ref["bytes"], "modes": {}}
    for mode, rs in rows.items():
        phases = [p for r in rs for p in r["phase_samples_ms"]]
        summary["modes"][mode] = {
            **{k: statistics.median(r[k] for r in rs) for k in ["p50_ms", "p95_ms", "peak_rss_bytes"]},
            "phase_median_ms": {key: statistics.median(p.get(key, 0) for p in phases)
                                for key in sorted({key for p in phases for key in p})},
            "accepted": rs[0]["accepted"], "diagnostics": rs[0]["diagnostics"], "tokens": rs[0]["tokens"]}
    report["lanes"][lane] = summary
    print(json.dumps({lane: summary}, indent=2), flush=True)
(out/"summary.json").write_text(json.dumps(report, indent=2))
