#!/usr/bin/env bash
# Dry-run by default. Requires a clone of KaririCode-PHP/parser, git and gh.
# Delete only archived branch heads, never active/open/protected work.
set -euo pipefail
repo=KaririCode-PHP/parser
plan=planning/parser-evolution-checklist
archive_ref="refs/remotes/origin/$plan"
manifest=docs/quality/archived-research-refs-2026-12-02.tsv
mode="${1:---dry-run}"
if [[ "$mode" != --dry-run && "$mode" != --apply ]]; then
    echo "Usage: bash cleanup-archived-research-branches.sh [--dry-run|--apply]" >&2
    exit 2
fi
command -v git >/dev/null
command -v gh >/dev/null
case "$(git remote get-url origin)" in
    https://github.com/KaririCode-PHP/parser|https://github.com/KaririCode-PHP/parser.git|git@github.com:KaririCode-PHP/parser.git|git@github.com:KaririCode-PHP/parser|ssh://git@github.com/KaririCode-PHP/parser.git) ;;
    *) echo "Unexpected origin; refusing cleanup" >&2; exit 2 ;;
esac
gh auth status --hostname github.com
git fetch origin "refs/heads/$plan:$archive_ref"
tmp="$(mktemp)"
trap 'rm -f "$tmp"' EXIT
git show "$archive_ref:$manifest" > "$tmp"
# Check every archived commit before any destructive operation.
while IFS=$'\t' read -r sha branch; do
    [[ "$sha" =~ ^[0-9a-f]{40}$ ]]
    [[ "$branch" == diagnostic/* || "$branch" == preflight/* ]]
    git check-ref-format "refs/heads/$branch"
    git merge-base --is-ancestor "$sha" "$archive_ref"
done < "$tmp"
if [[ "$mode" == --apply ]]; then
    backup="parser-archived-research-$(git rev-parse --short=12 "$archive_ref").bundle"
    if [[ -e "$backup" ]]; then
        git bundle verify "$backup"
        git bundle list-heads "$backup" | grep -F "$(git rev-parse "$archive_ref") $archive_ref" >/dev/null
    else
        git bundle create "$backup" "$archive_ref"
        git bundle verify "$backup"
    fi
    printf 'Verified backup: %s\n' "$backup"
fi
eligible=0; deleted=0; skipped=0
while IFS=$'\t' read -r sha branch; do
    ref="refs/heads/$branch"
    remote="$(git ls-remote --heads origin "$ref")"
    if [[ -z "$remote" ]]; then
        printf 'SKIP absent: %s\n' "$branch"
        skipped=$((skipped+1)); continue
    fi
    current="$(printf '%s\n' "$remote" | cut -f1)"
    if [[ "$current" != "$sha" ]]; then
        printf 'SKIP changed: %s\n' "$branch"
        skipped=$((skipped+1)); continue
    fi
    open="$(gh api --hostname github.com --method GET "repos/$repo/pulls" -f state=open -f head="KaririCode-PHP:$branch" --jq 'length')"
    if [[ "$open" != 0 ]]; then
        printf 'SKIP open PR: %s\n' "$branch"
        skipped=$((skipped+1)); continue
    fi
    active="$(gh api --hostname github.com --paginate --method GET "repos/$repo/actions/runs" -f branch="$branch" -f per_page=100 --jq '.workflow_runs[] | select(.status != "completed") | .id')"
    if [[ -n "$active" ]]; then
        printf 'SKIP active workflow: %s\n' "$branch"
        skipped=$((skipped+1)); continue
    fi
    eligible=$((eligible+1))
    if [[ "$mode" == --apply ]]; then
        # Explicit expected head protects against concurrent branch updates.
        git push --force-with-lease="$ref:$sha" origin ":$ref"
        deleted=$((deleted+1))
    else
        printf 'WOULD DELETE %s at %s\n' "$branch" "$sha"
    fi
done < "$tmp"
printf 'Eligible: %d; deleted: %d; skipped: %d\n' "$eligible" "$deleted" "$skipped"
