#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."
out="$PWD/build/j733"
old_api="$(cat "$out/evidence/php-api.txt")"
new_api="$(bash tools/experiments/j733-module-api.sh)"
test "$old_api" != "$new_api"
# PHP's loader reports API mismatch but may still exit zero after a startup warning.
php -n -d extension="$out/kc_lexer_research.so" -r '
if (extension_loaded("kc_lexer_research") || function_exists("kc_research_collect")) {
    fwrite(STDERR,"Incompatible binary admitted\n");
    exit(1);
}
echo "Incompatible binary rejected\n";
' > "$out/evidence/abi-rejection.txt" 2>&1
cat "$out/evidence/abi-rejection.txt"
grep -E "^Module[[:space:]]+compiled with module API=$old_api[[:space:]]*$" "$out/evidence/abi-rejection.txt"
grep -E "^PHP[[:space:]]+compiled with module API=$new_api[[:space:]]*$" "$out/evidence/abi-rejection.txt"
grep -F "Incompatible binary rejected" "$out/evidence/abi-rejection.txt"
php -n -r 'echo json_encode(["php"=>PHP_VERSION,"zts"=>PHP_ZTS,"debug"=>PHP_DEBUG]),PHP_EOL;' > "$out/evidence/rejection-runtime.json"
