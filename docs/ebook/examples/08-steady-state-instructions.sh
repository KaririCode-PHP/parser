#!/usr/bin/env bash
# Exploratory adjacent-pass differences. Not the official locked gate.
# Usage: ./08-steady-state-instructions.sh [--mode=plain|opcache|tracing] root corpus...
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
mode=opcache
if [[ "${1:-}" == --mode=* ]]; then mode="${1#--mode=}"; shift; fi
root="${1:?parser root required}"; shift
[[ $# -gt 0 ]] || { echo 'corpus required' >&2; exit 2; }
php_bin="${PHP_BIN:-php}"
flags=(-d memory_limit=2G)
case "$mode" in
 plain) flags+=(-d opcache.enable_cli=0);;
 opcache) flags+=(-d opcache.enable_cli=1 -d opcache.jit=off);;
 tracing) flags+=(-d opcache.enable_cli=1 -d opcache.jit=tracing -d opcache.jit_buffer_size=128M);;
 *) echo "Unknown mode: $mode" >&2; exit 2;;
esac
command -v valgrind >/dev/null || { echo 'Valgrind required' >&2; exit 2; }
if [[ "$mode" == tracing ]]; then
  "$php_bin" "${flags[@]}" -r 'if (!(opcache_get_status(false)["jit"]["on"] ?? false)) exit(1);'
fi
expected="$mode"; [[ "$mode" != tracing ]] || expected=jit
export EBOOK_MODE="$expected"
tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' EXIT
ir() {
  local passes="$1" out="$tmp/$1.cg"; shift
  valgrind --tool=cachegrind --cache-sim=no --branch-sim=no --cachegrind-out-file="$out" \
    "$php_bin" "${flags[@]}" "$here/08-steady-state-instructions.php" "$root" "$passes" 4 "$@" >&2
  awk '/^summary:/ {print $2; found=1} END {if (!found) exit 1}' "$out"
}
for ((r=1;r<=${EBOOK_IR_ROUNDS:-2};r++)); do
  zero="$(ir 0 "$@")"; one="$(ir 1 "$@")"; two="$(ir 2 "$@")"
  printf 'mode=%s round=%d p0=%s p1=%s p2=%s delta10=%d delta21=%d\n' "$mode" "$r" "$zero" "$one" "$two" "$((one-zero))" "$((two-one))"
done
printf 'Inspect adjacent deltas and between-run drift; subtraction is not a proof of steady state.\n'
