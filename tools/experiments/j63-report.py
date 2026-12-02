import json
import sys
from pathlib import Path

root = Path("build/j63")
report = {}
for corpus in ["own", "nikic"]:
    for mode in ["syntax", "semantic"]:
        raw, inst = [json.loads((root/f"{corpus}-{mode}-{v}.json").read_text()) for v in ["raw","instrumented"]]
        assert all(raw[k] == inst[k] for k in ["files","bytes","accepted","digest"])
        assert {k:v["reachable"] for k,v in raw["classes"].items() if v["reachable"]} == {k:v["reachable"] for k,v in inst["classes"].items() if v["reachable"]}
        assert sum(v["created"] for v in inst["sites"].values()) == sum(v["constructors"]+v["clones"] for v in inst["groups"].values())
        assert sum(v["reachable"] for v in inst["sites"].values()) == sum(v["reachable"] for v in inst["groups"].values())
        ranks = sorted(inst["sites"].items(), key=lambda x: (-x[1]["not_returned"], x[0]))
        report[corpus+"-"+mode] = {"files":inst["files"], "digest":inst["digest"],"groups":inst["groups"],"sites":len(ranks),"top30_not_returned":dict(ranks[:30])}
(root/"summary.json").write_text(json.dumps(report,indent=2))
print(json.dumps(report,indent=2))
