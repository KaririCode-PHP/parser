import json
from pathlib import Path
out=Path("build/j72")
kinds=json.loads((out/"kinds.json").read_text())
assert len(kinds)<65536
(out/"kind-names.h").write_text(
    "#define KC_KIND_COUNT "+str(len(kinds))+"\n#define KC_EOF_ID "+str(kinds.index("Eof"))+
    "\nstatic const char *const kc_kind_names[]={"+",".join(json.dumps(k) for k in kinds)+"};\n")
