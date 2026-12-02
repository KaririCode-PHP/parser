"""Factorial component ablation on frozen inputs; complete parse contract."""
import json
import os
from pathlib import Path
import statistics
import subprocess
import sys

root = Path(__file__).resolve().parents[2]
out = Path(sys.argv[1]).resolve()
corpus = Path(sys.argv[2]).resolve()
snap = Path(sys.argv[3]).resolve()
lane = sys.argv[4]
out.mkdir(parents=True, exist_ok=True)
cpu = min(os.sched_getaffinity(0))
components = {
    "lexer": ["src/Lexer/PhpLexer.php"],
    "cursor": ["src/Token/TokenCursor.php"],
    "compat": ["src/Parser/PhpParser.php", "src/Parser/Php84CompatibilityRules.php"],
}
paths = [p for ps in components.values() for p in ps]
variants = {"baseline": [], "lexer": ["lexer"], "cursor": ["cursor"],
            "compat": ["compat"], "combined": list(components)}

def install(variant):
    enabled = {p for group in variants[variant] for p in components[group]}
    for path in paths:
        origin = snap / ("candidate" if path in enabled else "baseline") / path
        (root/path).write_bytes(origin.read_bytes())

def run(mode):
    command = ["taskset", "-c", str(cpu), "php", "-d", "memory_limit=512M",
               "-d", "opcache.enable_cli=0", "-d", "opcache.jit=0",
               str(root/"tools/experiments/j44-benchmark.php"), str(corpus), mode, "6"]
    return json.loads(subprocess.check_output(command, text=True, timeout=90))

try:
    identities = {}
    for v in variants:
        install(v)
        identities[v] = run("identity")
    assert len({json.dumps(r, sort_keys=True) for r in identities.values()}) == 1, "Full parse identity mismatch"
    (out/"identity.json").write_text(json.dumps(identities, indent=2))
    modes = ["syntax84", "semantic84", "syntax86", "semantic86"]
    if lane == "own":
        modes += ["syntax85", "semantic85", "dense84"]
    orders = [list(variants), list(reversed(variants)),
              ["cursor", "compat", "baseline", "combined", "lexer"],
              ["lexer", "combined", "baseline", "compat", "cursor"]]
    results = {m: {v: [] for v in variants} for m in modes}
    for round_no, order in enumerate(orders, 1):
        for v in order:
            install(v)
            for m in modes:
                r = run(m)
                results[m][v].append(r)
                (out/f"{m}-{v}-{round_no}.json").write_text(json.dumps(r, indent=2))
    report = {"lane": lane, "identity": identities["baseline"], "modes": {}}
    for mode, rows in results.items():
        ref = rows["baseline"][0]
        for rs in rows.values():
            for r in rs:
                assert all(r[k] == ref[k] for k in ["php", "files", "bytes", "corpus_digest", "accepted"])
        med = {v: {k: statistics.median(r[k] for r in rs)
                   for k in ["p50_ms", "p95_ms", "peak_rss_bytes"]} for v,rs in rows.items()}
        summary = {}
        for v, rs in rows.items():
            paired = [100*(1-b["p50_ms"]/a["p50_ms"]) for a,b in zip(rows["baseline"],rs)]
            vals = med[v].copy()
            vals["paired_reductions_pct"] = paired
            vals["median_reduction_pct"] = statistics.median(paired)
            vals["p95_change_pct"] = 100*(med[v]["p95_ms"]/med["baseline"]["p95_ms"]-1)
            vals["rss_change_pct"] = 100*(med[v]["peak_rss_bytes"]/med["baseline"]["peak_rss_bytes"]-1)
            vals["eligible"] = (min(paired)>0 and vals["median_reduction_pct"]>=5
                                and vals["p95_change_pct"]<=2 and vals["rss_change_pct"]<=2)
            vals["no_regression"] = (vals["median_reduction_pct"]>=-2
                                     and vals["p95_change_pct"]<=2 and vals["rss_change_pct"]<=2)
            summary[v] = vals
        # Multiplicative independence is only a diagnostic expectation,
        # not an attribution or an assumption used for promotion.
        expected = [100*(1-(l["p50_ms"]/a["p50_ms"])*(c["p50_ms"]/a["p50_ms"])*(k["p50_ms"]/a["p50_ms"]))
                    for a,l,c,k in zip(rows["baseline"],rows["lexer"],rows["cursor"],rows["compat"])]
        summary["interaction_pp"] = summary["combined"]["median_reduction_pct"]-statistics.median(expected)
        report["modes"][mode] = summary
    print(json.dumps(report, indent=2), flush=True)
    (out/"summary.json").write_text(json.dumps(report, indent=2))
finally:
    install("combined")
