#!/usr/bin/env bash
# SPEC-004 §5.29–§5.30 / ANTI-15:
# Captures opcache.jit_debug=0x3b000 telemetry (root traces, side traces,
# aborts, exit-counter exhaustions, top side-exit hotspots) AND runs
# deterministic steady-state Cachegrind in BOTH OPcache and Tracing JIT modes.
#
# Usage:
#   ./16-tracing-jit-cachegrind-and-debug.sh <parser dir> <corpus dir> [php binary]
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
root="${1:?pass KaririCode Parser repo path}"
corpus="${2:?pass corpus directory (e.g. vendor/nikic/php-parser/lib)}"
php_bin="${3:-php}"

command -v valgrind >/dev/null || { echo "Valgrind required" >&2; exit 2; }
"$php_bin" -d opcache.enable_cli=1 -d opcache.jit=tracing -d opcache.jit_buffer_size=128M -r 'if (!(opcache_get_status(false)["jit"]["on"] ?? false)) exit(1);'
log="$(mktemp)"
trap 'rm -f "$log"' EXIT

echo "=== 1. opcache.jit_debug=0x3b000 Telemetry ($php_bin) ==="
EBOOK_MODE=jit "$php_bin" -d memory_limit=1G \
  -d opcache.enable_cli=1 \
  -d opcache.jit=tracing \
  -d opcache.jit_buffer_size=128M \
  -d opcache.jit_debug=0x3b000 \
  "$here/08-steady-state-instructions.php" "$root" 2 1 "$corpus" >/dev/null 2>"$log"

python3 - "$log" <<'PY'
import collections, re, sys
txt = open(sys.argv[1], errors='replace').read()
roots = len(re.findall(r'---- TRACE \d+ start \((?:loop|enter|return)\)', txt))
sides = len(re.findall(r'---- TRACE \d+ start \(side trace', txt))
aborts = collections.Counter(re.findall(r'---- TRACE \d+ abort \(([^)]+)\)', txt))
exits = collections.Counter(re.findall(r'TRACE \d+ exit \d+ ([^ ]+)', txt))
print(f"root_traces={roots}  side_traces={sides}  total_aborts={sum(aborts.values())}  logged_exits={sum(exits.values())}")
print("top_aborts:", aborts.most_common(6))
print("top_exit_functions:")
for fn, cnt in exits.most_common(10):
    print(f"  {cnt:4d}  {fn}")
PY

echo ""
echo "=== 2. Deterministic Steady-State Cachegrind (OPcache vs Tracing JIT) ==="
PHP_BIN="$php_bin" "$here/08-steady-state-instructions.sh" --mode=opcache "$root" "$corpus"
PHP_BIN="$php_bin" "$here/08-steady-state-instructions.sh" --mode=tracing "$root" "$corpus"
