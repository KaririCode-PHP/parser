import json
import os
import shutil
import statistics
import subprocess
import sys
from pathlib import Path

root = Path.cwd()
out = Path("build/j66")
out.mkdir(parents=True, exist_ok=True)
corpus = sys.argv[1]
cpu = min(os.sched_getaffinity(0))
paths = ["src/ValueObject/Token.php", "src/Lexer/PhpLexer.php", "src/Parser/PhpParser.php", "src/Parser/Pratt/ExpressionParser.php", "src/Parser/Pratt/StringInterpolation.php", "src/Parser/Recovery/ErrorRecovery.php", "src/Token/TokenCursor.php"]
extra = root / "src/ValueObject/InternalScalarToken.php"
original = {p: (root / p).read_bytes() for p in paths}

def execute(script, *args):
    return json.loads(subprocess.check_output(["taskset", "-c", str(cpu), "php", "-d", "memory_limit=512M", "-d", "opcache.enable_cli=0", "-d", "opcache.jit=0", script, *args], text=True, timeout=180))

def select(variant):
    extra.unlink(missing_ok=True)
    for p, content in original.items():
        (root / p).write_bytes(content)
    if variant != "baseline":
        subprocess.run([sys.executable, "tools/experiments/j66-generate.py", str(root), variant], check=True)
        for p in [*paths, str(extra.relative_to(root))]:
            subprocess.run(["php", "-l", p], check=True)
            (out / ("generated-" + variant + "-" + Path(p).name)).write_bytes((root / p).read_bytes())

def save(name, row):
    (out / (name + ".json")).write_text(json.dumps(row, indent=2))

try:
    identities = {}
    for variant in ["baseline", "method", "scalar"]:
        select(variant)
        identities[variant] = {
            "lexer": execute("tools/experiments/j66-lexer.php", corpus, "identity", variant),
            "parser": execute("tools/quality/indexed-syntax-benchmark.php", corpus, "identity"),
        }
        save(variant + "-identity", identities[variant])
    if any(v != identities["baseline"] for v in identities.values()):
        raise SystemExit("Exact lexer or parser identity mismatch")
    print(json.dumps({"identity": identities["scalar"]}), flush=True)
    report = {}
    orders = [
        ["baseline","method","scalar"], ["method","scalar","baseline"],
        ["scalar","baseline","method"], ["baseline","scalar","method"],
        ["method","baseline","scalar"], ["scalar","method","baseline"],
    ]
    for lane in ["lex","syntax","semantic","semantic86"]:
        rows = {v: [] for v in orders[0]}
        for i, order in enumerate(orders):
            for variant in order:
                select(variant)
                row = execute("tools/experiments/j66-lexer.php", corpus, "lex", variant) if lane == "lex" else execute("tools/quality/indexed-syntax-benchmark.php", corpus, lane, "10")
                rows[variant].append(row)
                save(f"{lane}-{variant}-{i}", row)
        a = rows["baseline"]
        keys = set(a[0]) - {"p50_ms","p95_ms","peak_rss_bytes","observations_ms"}
        if not all(all(r[k]==a[0][k] for k in keys) for rs in rows.values() for r in rs):
            raise SystemExit("Benchmark metadata mismatch")
        entry = {}
        for variant in ["method","scalar"]:
            b = rows[variant]
            paired = [100*(1-y["p50_ms"]/x["p50_ms"]) for x,y in zip(a,b)]
            def delta(key):
                return 100*(statistics.median(r[key] for r in b)/statistics.median(r[key] for r in a)-1)
            reduction = statistics.median(paired)
            p95,rss = delta("p95_ms"),delta("peak_rss_bytes")
            primary = lane == "syntax"
            entry[variant] = {"baseline_p50_ms":statistics.median(r["p50_ms"] for r in a),"candidate_p50_ms":statistics.median(r["p50_ms"] for r in b),"paired_reductions_pct":paired,"reduction_pct":reduction,"p95_change_pct":p95,"rss_change_pct":rss,"eligible":p95<=2 and rss<=2 and (min(paired)>0 and reduction>=5 if primary else reduction>=-2)}
        report[lane] = entry
        print(json.dumps({lane:entry}),flush=True)
    save("summary",report)
    if not all(v["scalar"]["eligible"] for v in report.values()):
        raise SystemExit("Direct scalar consumption did not meet all gates")
finally:
    extra.unlink(missing_ok=True)
    for p, content in original.items():
        (root / p).write_bytes(content)
