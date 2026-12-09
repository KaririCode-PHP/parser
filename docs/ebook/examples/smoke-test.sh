#!/usr/bin/env bash
# Full mode requires checkout, dependencies, Valgrind, and all companion scripts.
# EBOOK_STANDALONE_ONLY=1 runs available standalone scripts and reports skips.
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
php_bin="${1:-php}"
root="${2:-$(cd "$here/../../.." && pwd)}"
export EBOOK_ROUNDS=2 EBOOK_TARGET_SECONDS=0.002
unset EBOOK_SAMPLES EBOOK_MODE
standalone=(01-enum-dispatch.php 02-objects-vs-columns.php 03-spans-on-demand.php 04-named-arguments.php 05-method-vs-column.php 06-lookup-sets.php 09-cow-array-object-separation.php 10-coalesce-vs-isset-jit.php 11-finally-and-hooks-in-loops.php 12-megamorphic-dispatch-vs-context.php 13-zend-mm-bin-cliffs-and-bitpacking.php 14-c-simd-scanners-vs-php-loops.php 15-fifo-vs-lifo-diamond-worklist.php)
for f in "$here"/*.php; do "$php_bin" -l "$f" >/dev/null; done
for f in "$here"/*.sh; do bash -n "$f"; done
runs=0; skipped=0
for mode in plain opcache jit; do
  case "$mode" in
    plain) flags=(-d opcache.enable_cli=0);;
    opcache) flags=(-d opcache.enable_cli=1 -d opcache.jit=off);;
    jit) flags=(-d opcache.enable_cli=1 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M);;
  esac
  for f in "${standalone[@]}"; do
    if [[ ! -f "$here/$f" && "${EBOOK_STANDALONE_ONLY:-0}" == 1 ]]; then
      printf 'SKIP %s %s (absent)\n' "$mode" "$f"; ((skipped+=1)); continue
    fi
    printf 'RUN %s %s\n' "$mode" "$f"
    # No CLI flags after the script: older examples may interpret them as input files.
    EBOOK_MODE="$mode" "$php_bin" "${flags[@]}" "$here/$f"
    ((runs+=1))
  done
  if [[ -f "$here/02-objects-vs-columns.php" ]]; then
    printf 'RUN %s 02-objects-vs-columns.php explicit isolation (default source and supplied file)\n' "$mode"
    EBOOK_MODE="$mode" "$php_bin" "${flags[@]}" "$here/02-objects-vs-columns.php" --isolated
    EBOOK_MODE="$mode" "$php_bin" "${flags[@]}" "$here/02-objects-vs-columns.php" "$here/05-method-vs-column.php" --isolated
    ((runs+=2))
  elif [[ "${EBOOK_STANDALONE_ONLY:-0}" == 1 ]]; then
    printf 'SKIP %s explicit isolation checks (example 02 absent)\n' "$mode"; ((skipped+=2))
  fi
  if [[ "${EBOOK_STANDALONE_ONLY:-0}" == 1 ]]; then
    printf 'SKIP %s repository-dependent 07 and 08\n' "$mode"; ((skipped+=2)); continue
  fi
  [[ -f "$root/vendor/autoload.php" ]] || { echo 'Missing Composer dependencies' >&2; exit 1; }
  EBOOK_MODE="$mode" "$php_bin" "${flags[@]}" "$here/07-engine-tokenizer.php" "$root"
  EBOOK_MODE="$mode" "$php_bin" "${flags[@]}" "$here/08-steady-state-instructions.php" "$root" 0 32 "$root/src/ValueObject"
  ((runs+=2))
done
if [[ "${EBOOK_STANDALONE_ONLY:-0}" == 1 ]]; then
  echo 'SKIP Cachegrind and JIT forensic scripts 08 and 16'; ((skipped+=2))
else
  for mode in plain opcache; do PHP_BIN="$php_bin" EBOOK_IR_ROUNDS=1 "$here/08-steady-state-instructions.sh" --mode="$mode" "$root" "$root/src/ValueObject"; ((runs+=1)); done
  EBOOK_IR_ROUNDS=1 "$here/16-tracing-jit-cachegrind-and-debug.sh" "$root" "$root/src/ValueObject" "$php_bin"; ((runs+=1))
fi
printf 'Smoke summary: %d successful executions, %d explicit skips.\n' "$runs" "$skipped"
if ((skipped > 0)); then echo 'PARTIAL VALIDATION — not full publication gate'; else echo 'Full smoke suite passed (not a statistical performance or conformance certification).'; fi
