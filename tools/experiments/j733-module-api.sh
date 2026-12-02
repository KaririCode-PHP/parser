#!/usr/bin/env bash
# PHP Extension API (ZEND_MODULE_API_NO), not Zend Extension API.
set -euo pipefail
info="$(php -n -i)"
api="$(printf '%s\n' "$info" | awk -F ' => ' '$1 == "PHP Extension" && $2 ~ /^[0-9]+$/ { print $2 }')"
# PHP API and PHP Extension may coincide; require the actual module API field.
if ! [[ "$api" =~ ^[0-9]{8}$ ]]; then
    printf 'Cannot determine runtime PHP Extension API\n' >&2
    exit 1
fi
header="$(php-config --include-dir)/Zend/zend_modules.h"
test -f "$header"
header_api="$(awk '$1=="#define" && $2=="ZEND_MODULE_API_NO" {print $3}' "$header")"
if [[ "$api" != "$header_api" ]]; then
    printf 'PHP module API mismatch: runtime=%s header=%s\n' "$api" "$header_api" >&2
    exit 1
fi
printf '%s\n' "$api"
