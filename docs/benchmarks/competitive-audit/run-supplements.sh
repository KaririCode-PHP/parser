#!/bin/bash
set -u
# Composer, kcode and their PHP should be available on PATH.
root="$PWD"
php="${AUDIT_PHP:-$root/build/audit/runtime/php-8.4}"
audit="$root/docs/benchmarks/competitive-audit"
raw="$root/build/audit/raw"
mkdir -p "$raw"/{quality,history,lifecycle,large-retention,scaling,acceptance,profile,native}
run() {
  local out="$1"
  shift
  if [[ -f "$out.exit" ]]; then return; fi
  timeout --kill-after=10s 240 "$@" > "$out" 2> "$out.stderr"
  printf '%s\n' "$?" > "$out.exit"
}
for name in own nikic symfony; do
  case "$name" in
   own) corpus=build/perf/own/src;;
   nikic) corpus=vendor/nikic/php-parser/lib;;
   symfony) corpus=build/perf/symfony;;
  esac
  for ver in 8.4 8.5 8.6; do
    run "$raw/acceptance/$name-kariricode-$ver.json" "$php" "$audit/acceptance.php" kariricode "$corpus" "$ver"
  done
  run "$raw/acceptance/$name-nikic.json" "$php" "$audit/acceptance.php" nikic "$corpus"
  for engine in microsoft phpactor; do
    run "$raw/acceptance/$name-$engine.json" env TOLERANT_AUTOLOAD="$root/build/audit/$engine/vendor/autoload.php" "$php" -d display_errors=stderr "$audit/acceptance.php" tolerant "$corpus"
  done
  run "$raw/quality/differential-$name.log" "$php" tools/quality/differential.php "$corpus"
  run "$raw/quality/roundtrip-$name.log" "$php" tools/quality/roundtrip.php "$corpus"
done
for mode in lex cursor syntax semantic warm-cache; do
 run "$raw/profile/$mode.json" "$php" -d opcache.enable_cli=1 tools/quality/parser-profile.php "$mode" vendor/nikic/php-parser/lib 8
done
run "$raw/profile/dataflow.json" "$php" tools/quality/semantic-performance.php
run "$raw/profile/identity.json" "$php" tools/quality/indexed-syntax-benchmark.php vendor/nikic/php-parser/lib identity
for kind in cache external controls inheritance inheritance-empty inheritance-wide worker; do
 run "$raw/profile/$kind.json" "$php" -d memory_limit=1G -d opcache.enable_cli=1 "$audit/scenarios.php" "$kind"
done
for engine in kariricode nikic; do
 run "$raw/profile/recovery-$engine.json" "$php" -d memory_limit=1G -d opcache.enable_cli=1 "$audit/scenarios.php" recovery "$engine"
done
run "$raw/native/zend-php-ast.json" "$php" -d extension=ast -d opcache.enable_cli=1 "$audit/scenarios.php" native
pair=(kariricode nikic)
for repeat in 1 2 3; do
 for access in offset start end both; do
  for idx in 0 1; do
   engine=${pair[$(((repeat + idx) % 2))]}
   run "$raw/lifecycle/$engine-$access-$repeat.json" "$php" -d memory_limit=1G -d opcache.enable_cli=1 "$audit/lifecycle.php" "$engine" vendor/nikic/php-parser/lib "$access"
  done
 done
done
if [[ -f "$root/build/audit/fixtures/echo-4194304.php" ]]; then
 for ref in 351cb69 42193b8 a0c4bd3 current; do
  dir="$root/build/audit/history/$ref"
  if [[ $ref == current ]]; then dir="$root"; fi
  (cd "$dir" && run "$raw/large-retention/$ref.json" "$php" -d memory_limit=2G -d opcache.enable_cli=1 "$audit/lifecycle.php" kariricode "$root/build/audit/fixtures/echo-4194304.php" retain)
 done
 run "$raw/large-retention/nikic.json" "$php" -d memory_limit=2G -d opcache.enable_cli=1 "$audit/lifecycle.php" nikic "$root/build/audit/fixtures/echo-4194304.php" retain
fi
for mode in opcache tracing; do
  flags=(-d opcache.enable_cli=1 -d opcache.jit_buffer_size=0)
  if [[ $mode == tracing ]]; then flags=(-d opcache.enable_cli=1 -d opcache.jit_buffer_size=128M -d opcache.jit=tracing); fi
  refs=(351cb69 42193b8 a0c4bd3 current)
  for round in 0 1 2; do
   for i in 0 1 2 3; do
     ref=${refs[$(((i+round)%4))]}
     dir="$root/build/audit/history/$ref"
     if [[ $ref == current ]]; then dir="$root"; fi
     (cd "$dir" && run "$raw/history/$mode-$ref-$round.json" "$php" -d memory_limit=1G "${flags[@]}" tools/quality/parser-benchmark.php kariricode "$root/vendor/nikic/php-parser/lib" 10)
   done
  done
done
file_idx=0
for file in "$root"/build/audit/fixtures/{echo,tokens,malformed,interpolation,arrays,expressions,closures,heredoc}-*.php; do
 size=$(stat -c%s "$file")
 if ((size > 4194304)) && [[ $file != */echo-* ]]; then continue; fi
 if ((size > 262144)) && [[ $file != */echo-* && $file != */interpolation-* ]]; then continue; fi
 for idx in 0 1; do
  engine=${pair[$(((file_idx + idx) % 2))]}
  run "$raw/scaling/${engine}-$(basename "$file" .php).json" "$php" -d memory_limit=1G -d opcache.enable_cli=1 tools/quality/parser-benchmark.php "$engine" "$file" 5
 done
 file_idx=$((file_idx + 1))
done
run "$raw/quality/phpunit.log" composer test
run "$raw/quality/conformance.log" composer test-conformance
run "$raw/quality/complexity.log" composer complexity
run "$raw/quality/phpstan.log" kcode run phpstan analyse --debug --no-progress --memory-limit=1G
run "$raw/quality/psalm.log" kcode run psalm --no-cache --show-info=false --threads=1
run "$raw/quality/style.log" composer cs-check
run "$raw/quality/fuzz.log" composer fuzz-isolated
run "$raw/quality/inheritance-php86.log" "${AUDIT_PHP86:-$root/build/audit/runtime/php-8.6}" tools/quality/inheritance-oracle.php check
run "$raw/quality/php86-conformance.json" "${AUDIT_PHP86:-$root/build/audit/runtime/php-8.6}" tools/quality/php86-conformance.php
run "$raw/quality/recovery.log" "$php" tools/quality/recovery.php 268 20260929 vendor/nikic/php-parser/lib
