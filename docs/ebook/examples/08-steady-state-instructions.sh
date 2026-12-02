#!/usr/bin/env bash
# Instructions per steady-state pass: (Ir with 2 passes - Ir with 0 passes) / 2.
# Usage: ./08-steady-state-instructions.sh /path/to/parser /path/to/corpus [/path/to/corpus ...]
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
root="$1"; shift

ir() { # passes corpora... -> total instructions
  local out passes="$1"; shift
  out="$(mktemp)"
  valgrind --tool=cachegrind --cache-sim=no --cachegrind-out-file="$out" \
    php -d memory_limit=2G "$here/08-steady-state-instructions.php" "$root" "$passes" 4 "$@" >/dev/null 2>&1
  awk '/^summary:/ {print $2}' "$out"
  rm -f "$out"
}

zero="$(ir 0 "$@")"
two="$(ir 2 "$@")"
echo "instructions per pass: $(( (two - zero) / 2 ))"
