"""Read exclusive function/line and inclusive call-site edges from Xdebug.
Time-event units are preserved, and edges are not summed with self cost.
"""
from collections import defaultdict
import gzip,json,re,sys
from pathlib import Path
path=Path(sys.argv[1]); out=Path(sys.argv[2]);out.mkdir(parents=True,exist_ok=True)
files={}; names={}; selfcost=defaultdict(int); lines=defaultdict(int); edges=defaultdict(lambda:[0,0])
file=fn=cfile=cfn=None;pending=None;event=None;event_name=None;prev=0
def resolve(value,table):
    m=re.fullmatch(r"\((\d+)\)(?: (.*))?",value)
    if not m:return value
    key,name=m.groups()
    if name:table[key]=name
    return table.get(key,"("+key+")")
opener=gzip.open if path.suffix==".gz" else open
with opener(path,"rt",encoding="utf-8",errors="replace") as stream:
    for raw in stream:
        s=raw.strip()
        if s.startswith("events:"):
            ev=s.split()[1:]
            event=next((i for i,x in enumerate(ev) if x.lower().startswith("time")),None)
            event_name=ev[event] if event is not None else None
        elif s.startswith("fl="):file=resolve(s[3:],files)
        elif s.startswith("fn="):fn=resolve(s[3:],names);pending=None;prev=0
        elif s.startswith("cfl="):cfile=resolve(s[4:],files)
        elif s.startswith("cfn="):cfn=resolve(s[4:],names)
        elif s.startswith("calls="):pending=int(s[6:].split()[0])
        elif event is not None and fn and re.match(r"^(?:\d+|[+*-])",s):
            fields=s.split()
            if len(fields)<=event+1:continue
            pos=fields[0]
            if pos=="*":line=prev
            elif pos[0] in "+-":line=prev+int(pos)
            else:line=int(pos)
            prev=line
            cost=int(fields[event+1])
            if pending is not None:
                key=(file,fn,line,cfile,cfn)
                edges[key][0]+=pending;edges[key][1]+=cost;pending=None
            else:
                selfcost[(file,fn)]+=cost;lines[(file,fn,line)]+=cost
assert event is not None and selfcost and edges
total=sum(selfcost.values())
def library(f,n):
    return "KaririCode" in (n or "") or "PhpParser" in (n or "") or "/src/" in (f or "") or "/nikic/php-parser/" in (f or "")
report={"event":event_name,"total_exclusive_cost":total,
        "functions":[{"file":f,"function":n,"exclusive_cost":c,"share":c/total} for (f,n),c in sorted(selfcost.items(),key=lambda p:-p[1])],
        "lines":[{"file":f,"function":n,"line":l,"exclusive_cost":c} for (f,n,l),c in sorted(lines.items(),key=lambda p:-p[1]) if library(f,n)],
        "edges":[{"caller_file":f,"caller":n,"line":l,"callee_file":cf,"callee":cn,"calls":v[0],"inclusive_cost":v[1]} for (f,n,l,cf,cn),v in sorted(edges.items(),key=lambda p:-p[1][1]) if library(f,n)]}
(out/"callgraph.json").write_text(json.dumps(report,indent=2))
