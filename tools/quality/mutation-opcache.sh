#!/bin/sh
# OPcache file cache for mutation runs (ADR-023).
#
# Prints the environment under which every PHP process of a mutation run -
# Infection, its initial PHPUnit run and each mutant process - loads the
# compiled PHPUnit, tool and test code from a file cache instead of compiling
# it again. src/ and build/ are never cached: a mutant process compiles the
# code under test through Infection's include interceptor, as without it.
#
#   tools/quality/mutation-opcache.sh >> "$GITHUB_ENV"      # GitHub Actions
#   eval "$(tools/quality/mutation-opcache.sh --export)"    # a local shell
set -eu
here=$(cd "$(dirname "$0")" && pwd -P)
root=$(cd "${MUTATION_OPCACHE_ROOT:-$here/../..}" && pwd -P)
base=${RUNNER_TEMP:-${TMPDIR:-/tmp}}
# Separate campaigns/checkouts must never rewrite one another's blacklist.
# Workers in a campaign inherit the same private directory.
umask 077
mkdir -p "$base"
dir=$(mktemp -d "$base/parser-mutation-opcache.XXXXXXXX")
mkdir "$dir/cache"
printf '%s/src/*\n%s/build/*\n' "$root" "$root" > "$dir/blacklist.txt"
prefix=
quote=
if [ "${1:-}" = --export ]; then
    prefix='export '
    quote="'"
fi
printf '%sPHP_INI_SCAN_DIR=%s%s:%s%s\n' "$prefix" "$quote" "${PHP_INI_SCAN_DIR-}" "$here/php" "$quote"
printf '%sMUTATION_OPCACHE_DIR=%s%s%s\n' "$prefix" "$quote" "$dir/cache" "$quote"
printf '%sMUTATION_OPCACHE_BLACKLIST=%s%s%s\n' "$prefix" "$quote" "$dir/blacklist.txt" "$quote"
