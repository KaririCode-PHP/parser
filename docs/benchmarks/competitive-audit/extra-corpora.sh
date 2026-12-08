#!/bin/bash
set -u
root="$PWD"
php="${AUDIT_PHP:-$root/build/audit/runtime/php-8.4}"
out="$root/build/audit/raw/extra-corpora"
mkdir -p "$out"
cp .kcode/composer.lock "$out/devkit-composer.lock"
for entry in phpunit:.kcode/vendor/phpunit/phpunit/src psalm:.kcode/vendor/vimeo/psalm/src function:vendor/nikic/php-parser/lib; do
 label=${entry%%:*}
 corpus=${entry#*:}
 for e in kariricode nikic microsoft phpactor; do
  opts=(-d opcache.enable_cli=1 -d opcache.jit_buffer_size=0)
  if [[ $label == function ]]; then opts=(-d opcache.enable_cli=1 -d opcache.jit_buffer_size=128M -d opcache.jit=function); fi
  engine=$e
  if [[ $e == microsoft || $e == phpactor ]]; then
   export TOLERANT_AUTOLOAD="$root/build/audit/$e/vendor/autoload.php"
   engine=tolerant
  fi
  timeout 90 "$php" -d memory_limit=1G -d display_errors=stderr "${opts[@]}" tools/quality/parser-benchmark.php "$engine" "$corpus" 5 > "$out/$label-$e.json" 2> "$out/$label-$e.json.stderr"
  printf '%s\n' "$?" > "$out/$label-$e.json.exit"
 done
 "$php" -r 'require "tools/quality/bootstrap.php"; foreach (corpus($argv[1]) as $file) printf("%s  %s\n", hash_file("sha256", $file), $file);' "$corpus" > "$out/$label-sha256.txt"
done
