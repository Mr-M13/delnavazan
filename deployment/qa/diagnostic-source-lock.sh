#!/usr/bin/env bash
# Verify the diagnostic files the slim job will execute from SOURCE_SHA are byte-identical
# to the trusted main snapshot whose offline contracts were just validated.
set -Eeuo pipefail

fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }
[[ $# -ge 2 ]] || fail 'usage: diagnostic-source-lock.sh <full-40-char-source-sha> <path>...'
sha="$1"
shift
[[ "$sha" =~ ^[0-9a-f]{40}$ ]] || fail 'source SHA must be a full 40-character commit SHA'
for path in "$@"; do
  [[ "$path" == deployment/qa/* ]] || fail "diagnostic source path is outside deployment/qa: $path"
  [[ "$path" != *..* ]] || fail "diagnostic source path is not normalised: $path"
  git cat-file -e "$sha:$path" 2>/dev/null || fail "Reviewed source SHA is missing $path"
  git diff --quiet "$sha" HEAD -- "$path" \
    || fail "Reviewed source SHA file differs from trusted main: $path"
done
echo "diagnostic source file lock: PASS ($# files)"
