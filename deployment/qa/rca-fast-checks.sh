#!/usr/bin/env bash
# Lightweight deterministic gate for RCA-2 presentation-only changes.
# This script is executed from a trusted base-branch copy in CI, never from a PR
# author's copy. It re-checks classification, whitespace, secrets, conflict
# markers, and relevant CSS contracts; it never weakens RCA-3 safeguards.
set -Eeuo pipefail

fail() { printf 'FAIL RCA fast check: %s\n' "$1" >&2; exit 1; }
[[ $# == 2 ]] || fail 'usage: rca-fast-checks.sh <base-ref> <head-ref>'
base_ref="$1"
head_ref="$2"
script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
classifier="$script_dir/rca-classifier.sh"
[[ -f "$classifier" ]] || fail 'trusted RCA classifier is unavailable'

out="$(bash "$classifier" "$base_ref" "$head_ref")" || fail 'classifier failed (fail closed)'
[[ "$(grep -c '^RCA=' <<<"$out" || true)" == 1 ]] || fail 'classifier must emit exactly one RCA line'
rca="$(sed -n 's/^RCA=//p' <<<"$out")"
justification="$(sed -n 's/^JUSTIFICATION=//p' <<<"$out")"
[[ "$rca" == 'RCA-2' ]] || fail "classification is ${rca:-unknown}; lightweight fast path only accepts RCA-2"

# Patch hygiene and shell diff whitespace.
git diff --check "$base_ref" "$head_ref" || fail 'diff whitespace errors'

changed=()
while IFS= read -r path; do
  [[ -n "$path" ]] && changed+=("$path")
done < <(git -c core.quotepath=false diff --name-only --diff-filter=ACMRTD "$base_ref" "$head_ref")
(( ${#changed[@]} > 0 )) || fail 'no changed files in RCA-2 diff'

# Secret scan over added lines only. Presentation changes should never add
# secrets; fail closed on common credential shapes.
added="$(git diff --unified=0 "$base_ref" "$head_ref" -- "${changed[@]}" | sed -n 's/^+//p' || true)"
if grep -Eiq -- "-----BEGIN (RSA |EC |DSA |OPENSSH )?PRIVATE KEY-----|AKIA[0-9A-Z]{16}|gh[pousr]_[A-Za-z0-9]{20,}|xox[baprs]-[A-Za-z0-9-]{10,}|sk_live_[A-Za-z0-9]{10,}|AIza[0-9A-Za-z_-]{35}|(password|secret|api[_-]?key|token)[[:space:]]*[:=][[:space:]]*[\"'][^\"']{8,}" <<<"$added"; then
  fail 'secret-like value detected in added lines'
fi

# Conflict markers or executable PHP/script tags in any changed content.
for path in "${changed[@]}"; do
  [[ -f "$path" ]] || continue
  if grep -Eq '^(<<<<<<<|=======|>>>>>>>)' "$path"; then fail "conflict marker in $path"; fi
  case "$path" in
    *.css)
      if LC_ALL=C grep -Eiq '(^|[^[:alnum:]_])(@import|@font-face|expression[[:space:]]*\(|url[[:space:]]*\(|javascript:|(^|[^-[:alnum:]_])behavior[[:space:]]*:|-moz-binding|-o-link|<script|</style|<\?|<!|<%|</)' "$path"; then
        fail "unsafe CSS construct in $path"
      fi
      ;;
  esac
done

# Relevant targeted contract for CSS changes; image-only changes still run the
# generic checks. The CSS architecture contract is read-only and quick.
if printf '%s\n' "${changed[@]}" | grep -q '\.css$'; then
  command -v php >/dev/null 2>&1 || fail 'PHP 8.3 is required for the targeted CSS contract'
  php platform/tests/css-architecture-contract.php || fail 'CSS architecture contract failed'
fi

printf 'RCA_FAST_CHECKS=PASS\n'
printf 'RCA=%s\n' "$rca"
printf 'JUSTIFICATION=%s\n' "$justification"
printf 'CHANGED_COUNT=%s\n' "${#changed[@]}"
printf 'CHECKS=classifier,whitespace,secret-scan,conflict-scan,css-content,targeted-css-contract\n'
