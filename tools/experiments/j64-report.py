import json
from pathlib import Path

root = Path("build/j64")
summary = {}
for cohort in ["own", "nikic"]:
    for mode in ["syntax", "semantic86"]:
        raw, inst = [json.loads((root/f"{cohort}-{mode}-{v}.json").read_text()) for v in ["raw", "instrumented"]]
        assert all(raw[k] == inst[k] for k in ["php","files","bytes","accepted","manifest","digest"])
        by_kind = inst["patterns_by_kind"]
        counts = [sum(v[i] for v in by_kind.values()) for i in range(4)]
        assert sum(counts)>0 and min(counts)>=0
        assert sum(inst["first_read_sites"].values()) == counts[1] + counts[2] + 2*counts[3]
        assert all(x>=0 for vs in by_kind.values() for x in vs)
        total = sum(counts)
        summary[cohort+"-"+mode] = {
            "files":inst["files"], "digest":inst["digest"], "constructed":total,
            "neither_lexeme_nor_span":counts[0], "lexeme_only":counts[1],
            "span_only":counts[2], "both":counts[3],
            "no_span_pct":100*(counts[0]+counts[1])/total,
            "no_lexeme_pct":100*(counts[0]+counts[2])/total,
            "all_reads":inst["reads"], "untracked_reads":inst["untracked_reads"],
            "top_kinds_without_span":dict(sorted(by_kind.items(),key=lambda p:-(p[1][0]+p[1][1]))[:20]),
            "top_first_read_sites":dict(list(inst["first_read_sites"].items())[:30]),
        }
(root/"summary.json").write_text(json.dumps(summary,indent=2))
print(json.dumps(summary,indent=2))
