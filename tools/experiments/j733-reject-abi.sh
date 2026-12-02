#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."
out="$PWD/build/j733"
old_api="$(cat "$out/evidence/php-api.txt")"
new_api="$(php-config --phpapi)"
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
grep -F "Module compiled with module API=$old_api" "$out/evidence/abi-rejection.txt"
grep -F "PHP compiled with module API=$new_api" "$out/evidence/abi-rejection.txt"
grep -F "Incompatible binary rejected" "$out/evidence/abi-rejection.txt"
php -n -r 'echo json_encode(["php"=>PHP_VERSION,"zts"=>PHP_ZTS,"debug"=>PHP_DEBUG]),PHP_EOL;' > "$out/evidence/rejection-runtime.json"
