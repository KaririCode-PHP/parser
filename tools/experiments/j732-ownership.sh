#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."
out="$PWD/build/j732"
mkdir -p "$out"
native="$PWD/build/j72/kc_lexer_research.so"
test -f "$native"
php --ini > "$out/default-ini.txt"
php -m > "$out/default-modules.txt"
php -n -m > "$out/minimal-modules.txt"
php -n -d extension="$native" -m > "$out/native-modules.txt"
diff -u "$out/minimal-modules.txt" "$out/native-modules.txt" || true
run_check() {
    local label="$1"; shift
    local code=0
    USE_ZEND_ALLOC=0 valgrind --error-exitcode=99 --leak-check=full \
      --show-leak-kinds=definite --errors-for-leak-kinds=definite \
      --num-callers=30 --keep-debuginfo=yes \
      --log-file="$out/$label.txt" "$@" > "$out/$label.stdout" 2> "$out/$label.stderr" || code=$?
    printf '%s\t%s\n' "$label" "$code" | tee -a "$out/status.tsv"
    cat "$out/$label.stdout" "$out/$label.stderr"
    grep -E 'definitely lost:|indirectly lost:|ERROR SUMMARY:|All heap blocks were freed' "$out/$label.txt" || true
}
: > "$out/status.tsv"
# Full configuration is diagnostic: reproduce the unrelated startup leak
# without loading our extension. No suppressions or relaxed error codes.
run_check default-startup php -d opcache.enable_cli=0 -d opcache.jit=0 -r 'echo "default startup\n";'
run_check minimal-startup php -n -r 'echo "minimal startup\n";'
run_check extension-startup php -n -d extension="$native" -r 'if (!extension_loaded("kc_lexer_research")) { exit(10); } echo "extension startup\n";'
run_check isolated-churn php -n -d extension="$native" tools/experiments/j731-churn.php
run_check trace-control-args php -n -d zend.exception_ignore_args=0 tools/experiments/j732-trace-control.php
run_check trace-control-noargs php -n -d zend.exception_ignore_args=1 tools/experiments/j732-trace-control.php
run_check isolated-exception-args php -n -d zend.exception_ignore_args=0 -d extension="$native" tools/experiments/j731-exception.php
run_check isolated-exception-noargs php -n -d zend.exception_ignore_args=1 -d extension="$native" tools/experiments/j731-exception.php
# Every isolated arm must pass, including both startup controls.
python3 - "$out" <<'PY'
from pathlib import Path
import sys,json,re
p=Path(sys.argv[1])
status={k:int(v) for k,v in (line.split("\t") for line in (p/"status.tsv").read_text().splitlines())}
summary={}
for k,v in status.items():
    s=(p/(k+".txt")).read_text()
    m=re.search(r"ERROR SUMMARY:\s+([\d,]+) errors",s)
    if not m:raise SystemExit("Missing Valgrind summary: "+k)
    summary[k]={"exit":v,"errors":int(m[1].replace(",",""))}
print(json.dumps({"ownership":summary}),flush=True)
(p/"summary.json").write_text(json.dumps(summary,indent=2))
required=["minimal-startup","extension-startup","isolated-churn","trace-control-args","trace-control-noargs","isolated-exception-args","isolated-exception-noargs"]
assert all(summary[k]["exit"]==0 and summary[k]["errors"]==0 for k in required),"Isolated ownership gate failed"
assert "448 admitted streams" in (p/"isolated-churn.stdout").read_text()
for k in ["isolated-exception-args","isolated-exception-noargs"]:
    assert "nine failure points passed" in (p/(k+".stdout")).read_text()
for k in ["trace-control-args","trace-control-noargs"]:
    assert "PHP trace ownership control passed" in (p/(k+".stdout")).read_text()
PY
