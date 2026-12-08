#!/bin/bash
# Counter simulation only. Name an actual PHP binary and configure its ini before running.
set -euo pipefail
php=${1:?Usage: native-profile.sh /path/to/php84}
out=build/audit/raw/cachegrind
mkdir -p "$out"
for mode in opcache tracing; do
 flags=(-d opcache.enable_cli=1 -d opcache.jit=disable -d opcache.jit_buffer_size=0)
 if [[ $mode == tracing ]]; then
  flags=(-d opcache.enable_cli=1 -d opcache.jit=tracing -d opcache.jit_buffer_size=128M)
 fi
 for engine in kariricode nikic; do
  for passes in 1 2; do
   key="$mode-$engine-$passes"
   if [[ -f "$out/$key.exit" ]]; then continue; fi
   code=0
   timeout 180 valgrind --tool=cachegrind --cache-sim=yes --branch-sim=yes --cachegrind-out-file=/dev/null \
    "$php" -d memory_limit=1G "${flags[@]}" tools/quality/parser-instructions.php \
    "$engine" vendor/nikic/php-parser/lib "$passes" > "$out/$key.json" 2> "$out/$key.log" || code=$?
   printf '%s\n' "$code" > "$out/$key.exit"
  done
 done
done
