#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."
root="$PWD"
out="$root/build/j733"
src="$out/source"
mkdir -p "$src" "$out/evidence"
test "$(php-config --version)" = "$(php -r 'echo PHP_VERSION;')"
python3 tools/experiments/j72-generate.py
python3 tools/experiments/j73-header.py
cp tools/experiments/j73-extension.c tools/experiments/j72-lexer.c build/j72/tables.h build/j72/kind-names.h "$src/"
cp tools/experiments/j733-config.m4 "$src/config.m4"
(
    cd "$src"
    phpize
    CFLAGS="-O3 -g" ./configure --enable-kc-lexer-research --with-php-config="$(command -v php-config)"
    make -j2
)
cp "$src/modules/kc_lexer_research.so" "$out/kc_lexer_research.so"
file "$out/kc_lexer_research.so" | tee "$out/evidence/binary.txt"
bash tools/experiments/j733-module-api.sh > "$out/evidence/php-api.txt"
phpize --version > "$out/evidence/phpize.txt"
php -n -i > "$out/evidence/php-info.txt"
grep -E '^(PHP API|PHP Extension|Zend Extension|Thread Safety|Debug Build)' "$out/evidence/php-info.txt" > "$out/evidence/php-build.txt"
php -n -d extension="$out/kc_lexer_research.so" -r '
if (!extension_loaded("kc_lexer_research") || !function_exists("kc_research_collect")) { exit(1); }
echo json_encode(["php"=>PHP_VERSION,"version_id"=>PHP_VERSION_ID,"zts"=>PHP_ZTS,"debug"=>PHP_DEBUG,
"machine"=>php_uname("m"),"os"=>PHP_OS_FAMILY,"int_bytes"=>PHP_INT_SIZE], JSON_THROW_ON_ERROR), PHP_EOL;
' > "$out/evidence/runtime.json"
cat "$out/evidence/runtime.json"
python3 - "$out" <<'PY'
import hashlib,json,sys,subprocess
from pathlib import Path
out=Path(sys.argv[1])
files=list((out/"source").glob("*.c"))+list((out/"source").glob("*.h"))+[out/"source"/"config.m4",out/"kc_lexer_research.so"]
manifest={"revision":subprocess.check_output(["git","rev-parse","HEAD"],text=True).strip(),
          "runtime":json.loads((out/"evidence/runtime.json").read_text()),
          "php_api":(out/"evidence/php-api.txt").read_text().strip(),
          "sha256":{p.name:hashlib.sha256(p.read_bytes()).hexdigest() for p in files}}
(out/"evidence/build-manifest.json").write_text(json.dumps(manifest,indent=2))
print(json.dumps({"build":manifest}),flush=True)
PY
