import json
import os
import shutil
import statistics
import subprocess
import sys
from pathlib import Path

root = Path.cwd()
out = Path("build/j61")
out.mkdir(parents=True, exist_ok=True)
corpus = sys.argv[1]
cpu = min(os.sched_getaffinity(0))
paths = ["src/Lexer/PhpLexer.php", "src/Parser/PhpParser.php"]
original = {p: (root / p).read_bytes() for p in paths}

def execute(script, *args):
    return json.loads(subprocess.check_output(["taskset", "-c", str(cpu), "php", "-d", "memory_limit=512M", "-d", "opcache.enable_cli=0", "-d", "opcache.jit=0", script, *args], text=True, timeout=180))

def select(variant):
    for p, content in original.items():
        (root / p).write_bytes(content)
    if variant == "candidate":
        subprocess.run([sys.executable, "tools/experiments/j61-generate.py", str(root)], check=True)
        for p in paths:
            subprocess.run(["php", "-l", p], check=True)
            (out / ("generated-" + Path(p).name)).write_bytes((root / p).read_bytes())

def save(name, row):
    (out / (name + ".json")).write_text(json.dumps(row, indent=2))

try:
    identities = {}
    for variant in ["baseline", "candidate"]:
        select(variant)
        identities[variant] = {
            "lexer": execute("tools/experiments/j61-lexer.php", corpus, "identity", variant),
            "parser": execute("tools/quality/indexed-syntax-benchmark.php", corpus, "identity"),
        }
        save(variant + "-identity", identities[variant])
    if identities["baseline"] != identities["candidate"]:
        raise SystemExit("Exact lexer or parser identity mismatch")
    print(json.dumps({"identity": identities["candidate"]}), flush=True)
    report = {}
    for lane in ["lex", "syntax", "semantic", "semantic86"]:
        rows = {"baseline": [], "candidate": []}
        for i in range(4):
            for variant in (["baseline","candidate"] if i % 2 == 0 else ["candidate","baseline"]):
                select(variant)
                row = execute("tools/experiments/j61-lexer.php", corpus, "lex", variant) if lane == "lex" else execute("tools/quality/indexed-syntax-benchmark.php", corpus, lane, "10")
                rows[variant].append(row)
                save(f"{lane}-{variant}-{i}", row)
        a,b = rows["baseline"],rows["candidate"]
        keys = set(a[0]) - {"p50_ms","p95_ms","peak_rss_bytes","observations_ms"}
        if not all(all(r[k]==a[0][k] for k in keys) for rs in rows.values() for r in rs):
            raise SystemExit("Benchmark metadata mismatch")
        paired = [100*(1-y["p50_ms"]/x["p50_ms"]) for x,y in zip(a,b)]
        def delta(key):
            return 100*(statistics.median(r[key] for r in b)/statistics.median(r[key] for r in a)-1)
        reduction = statistics.median(paired)
        p95,rss = delta("p95_ms"),delta("peak_rss_bytes")
        primary = lane == "syntax"
        report[lane] = {"baseline_p50_ms":statistics.median(r["p50_ms"] for r in a),"candidate_p50_ms":statistics.median(r["p50_ms"] for r in b),"paired_reductions_pct":paired,"reduction_pct":reduction,"p95_change_pct":p95,"rss_change_pct":rss,"eligible":p95<=2 and rss<=2 and (min(paired)>0 and reduction>=5 if primary else reduction>=-2)}
        print(json.dumps({lane:report[lane]}),flush=True)
    save("summary",report)
    if not all(v["eligible"] for v in report.values()):
        raise SystemExit("Collector experiment did not meet all gates")
finally:
    for p, content in original.items():
        (root / p).write_bytes(content)
