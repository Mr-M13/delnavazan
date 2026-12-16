#!/usr/bin/env bash
# Delnavazan Rapid Change Architecture (RCA) conservative change classifier.
#
# This script is deliberately deterministic and file/content based. It never
# reads PR labels, titles, descriptions, agent declarations, or environment
# overrides. Any path or content outside the narrow RCA-2 presentation
# allowlist is RCA-3. Mixed changes inherit the highest risk category.
#
# Usage: rca-classifier.sh <base-ref> <head-ref>
# Output: key=value lines (RCA=RCA-1|RCA-2|RCA-3, RCA_LEVEL=1|2|3, ...)
set -Eeuo pipefail

fail() { printf 'RCA_CLASSIFIER_ERROR=%s\n' "$1" >&2; exit 2; }
[[ $# == 2 ]] || fail 'usage: rca-classifier.sh <base-ref> <head-ref>'
base_ref="$1"
head_ref="$2"

git rev-parse --is-inside-work-tree >/dev/null 2>&1 || fail 'not inside a git work tree'
git cat-file -e "$base_ref^{commit}" 2>/dev/null || fail "base ref not found: $base_ref"
git cat-file -e "$head_ref^{commit}" 2>/dev/null || fail "head ref not found: $head_ref"

# Raw diff gives us status, old/new modes, and both paths for renames. Include
# deletions, renames, type changes, and unmerged entries: omitting any of them
# would let an author hide a protected change from the classifier.
files=()
modes=()
statuses=()
old_paths=()
new_paths=()

# Parse git diff --raw -z records. Each record is ":oldmode newmode oldsha
# newsha status[ score]" NUL followed by NUL-terminated path(s). Read directly
# from the process substitution because Bash variables cannot hold NUL bytes.
raw_diff_file="$(mktemp)"
trap 'rm -f "$raw_diff_file"' EXIT
git -c core.quotepath=false diff --raw -z --no-ext-diff --find-renames "$base_ref" "$head_ref" > "$raw_diff_file" || fail 'git diff failed'
parse_raw() {
  local meta oldmode newmode oldsha newsha status score path1 path2
  while IFS= read -r -d '' meta; do
    [[ "$meta" == :* ]] || continue
    meta="${meta#:}"
    IFS=' ' read -r oldmode newmode oldsha newsha status score <<<"$meta"
    if [[ "$status" == R* || "$status" == C* ]]; then
      IFS= read -r -d '' path1 || fail 'malformed rename record'
      IFS= read -r -d '' path2 || fail 'malformed rename record'
    else
      IFS= read -r -d '' path1 || fail 'malformed path record'
      path2="$path1"
    fi
    old_paths+=("$path1")
    new_paths+=("$path2")
    modes+=("$oldmode:$newmode")
    statuses+=("$status")
    files+=("$path1")
    if [[ "$path2" != "$path1" ]]; then files+=("$path2"); fi
  done < "$raw_diff_file"
}
parse_raw

count="${#new_paths[@]}"
if (( count == 0 )); then
  printf 'RCA=RCA-1\nRCA_LEVEL=1\nJUSTIFICATION=no source changes detected; operational configuration changes use the authorised admin configuration interface without a PR or deployment\nCHANGED_FILES=\nBLOCKERS=none\n'
  exit 0
fi

level=1  # RCA-1 cannot describe source changes; any source change is at least RCA-2.
blockers=()
allowed=()
notes=()

is_safe_css() {
  local path="$1" size
  case "$path" in
    theme/assets/css/*.css|platform/assets/css/*.css) ;;
    *) return 1 ;;
  esac
  size="$(git cat-file -s "$head_ref:$path" 2>/dev/null)" || return 1
  [[ "$size" =~ ^[0-9]+$ && "$size" -le 1048576 ]] || return 1
  (( size == 0 )) && return 0
  # Reject binary/non-text content and anything that can fetch, import,
  # execute, obfuscate, or smuggle markup. Plain presentation CSS only.
  if ! git show "$head_ref:$path" | LC_ALL=C grep -Iq .; then return 1; fi
  if git show "$head_ref:$path" | LC_ALL=C grep -Eiq '(^|[^[:alnum:]_])(@import|@font-face|expression[[:space:]]*\(|url[[:space:]]*\(|image-set[[:space:]]*\(|javascript:|vbscript:|behavior[[:space:]]*:|-moz-binding|-o-link|</?style|<script|<\?|<!|<%|</)'; then
    return 1
  fi
  if git show "$head_ref:$path" | LC_ALL=C grep -q '\\'; then
    return 1
  fi
  return 0
}

is_safe_image() {
  local path="$1" size hex
  case "$path" in
    theme/assets/images/*.png|theme/assets/images/*.jpg|theme/assets/images/*.jpeg|theme/assets/images/*.webp|theme/assets/images/*.gif|theme/assets/images/*.ico|\
    platform/assets/images/*.png|platform/assets/images/*.jpg|platform/assets/images/*.jpeg|platform/assets/images/*.webp|platform/assets/images/*.gif|platform/assets/images/*.ico)
      ;;
    *) return 1 ;;
  esac
  size="$(git cat-file -s "$head_ref:$path" 2>/dev/null)" || return 1
  [[ "$size" =~ ^[0-9]+$ && "$size" -gt 0 && "$size" -le 5242880 ]] || return 1
  hex="$(git show "$head_ref:$path" 2>/dev/null | head -c 16 | od -An -tx1 | tr -d ' \n')" || return 1
  case "$path" in
    *.png) [[ "$hex" == 89504e470d0a1a0a* ]] ;;
    *.jpg|*.jpeg) [[ "$hex" == ffd8ff* ]] ;;
    *.gif) [[ "$hex" == 474946383761* || "$hex" == 474946383961* ]] ;;
    *.webp) [[ "$hex" == 52494646????????56454250* ]] ;;
    *.ico) [[ "$hex" == 00000100* ]] ;;
    *) return 1 ;;
  esac
}

for ((i = 0; i < count; i++)); do
  status="${statuses[$i]}"
  oldmode="${modes[$i]%%:*}"
  newmode="${modes[$i]##*:}"
  oldp="${old_paths[$i]}"
  newp="${new_paths[$i]}"
  display="$newp"

  # Symlinks, submodules, type changes, and executable-bit changes are never
  # low risk, even if the path looks like a stylesheet.
  if [[ ( "$oldmode" != 000000 && "$oldmode" != 100644 ) || ( "$newmode" != 000000 && "$newmode" != 100644 ) || ( "$oldmode" != 000000 && "$newmode" != 000000 && "$oldmode" != "$newmode" ) || "$status" == T* || "$status" == U* ]]; then
    level=3
    blockers+=("$display: mode/type change ($oldmode -> $newmode status $status) is not allowlisted")
    continue
  fi

  # Every path involved in the change must be in the narrow allowlist. For a
  # rename this checks both the source and destination, so moving a PHP file
  # into a CSS path can never be treated as low risk.
  paths_to_check=("$oldp")
  [[ "$newp" == "$oldp" ]] || paths_to_check+=("$newp")
  path_ok=1
  for p in "${paths_to_check[@]}"; do
    case "$p" in
      .github/workflows/*|.github/*|deployment/*|AGENTS.md|platform/runtime/*|services/*|tools/*|docs/*)
        path_ok=0
        blockers+=("$display: protected engineering/governance path $p always requires RCA-3")
        break
        ;;
      *migration*|*Migration*|*schema*|*Schema*|*booking*|*Booking*|*enrol*|*Enrol*|*attendance*|*Attendance*|\
      *auth*|*Auth*|*oauth*|*OAuth*|*google*|*Google*|*meet*|*Meet*|*stripe*|*Stripe*|*payment*|*Payment*|\
      *recording*|*Recording*|*notification*|*Notification*|*calendar*|*Calendar*|*consent*|*Consent*|\
      platform/delnavazan-platform.php)
        path_ok=0
        blockers+=("$display: protected domain/security/finance/notification/runtime path $p")
        break
        ;;
    esac
  done
  if (( path_ok == 0 )); then
    level=3
    continue
  fi

  matched=0
  for p in "${paths_to_check[@]}"; do
    case "$p" in
      theme/assets/css/*.css|platform/assets/css/*.css)
        matched=1
        if [[ "$status" == D* ]]; then
          notes+=("$p: deleted presentation stylesheet (allowlisted)")
        elif is_safe_css "$p"; then
          notes+=("$p: safe presentation CSS (allowlisted)")
        else
          matched=0
          blockers+=("$p: CSS content contains disallowed import/url/executable/escape construct or is not valid text")
        fi
        ;;
      theme/assets/images/*.png|theme/assets/images/*.jpg|theme/assets/images/*.jpeg|theme/assets/images/*.webp|theme/assets/images/*.gif|theme/assets/images/*.ico|\
      platform/assets/images/*.png|platform/assets/images/*.jpg|platform/assets/images/*.jpeg|platform/assets/images/*.webp|platform/assets/images/*.gif|platform/assets/images/*.ico)
        matched=1
        if [[ "$status" == D* ]]; then
          notes+=("$p: deleted raster presentation image (allowlisted)")
        elif is_safe_image "$p"; then
          notes+=("$p: safe raster image (allowlisted, <=5 MiB, magic-verified)")
        else
          matched=0
          blockers+=("$p: raster image is missing, oversized, or has invalid magic bytes")
        fi
        ;;
      *)
        matched=0
        blockers+=("$p: not in the narrow RCA-2 allowlist (CSS in theme/platform assets/css or raster image in theme/platform assets/images)")
        ;;
    esac
    if (( matched == 0 )); then level=3; fi
  done
  if (( matched == 1 )); then allowed+=("$display"); fi
done

if (( level == 3 )); then
  rca_label='RCA-3'; rca_level=3
  # A classifier can only escalate. Mixed changes inherit the highest category.
  if (( ${#allowed[@]} > 0 )); then
    justification="RCA-3 conservative classification: mixed change includes allowlisted presentation paths and protected/high-risk paths; highest category wins"
  else
    justification="RCA-3 conservative classification: change is outside the narrow RCA-2 presentation allowlist or failed a content/safety check; full safeguards apply"
  fi
else
  rca_label='RCA-2'; rca_level=2
  justification="RCA-2 narrow allowlist: only safe presentation CSS or verified raster images changed; no JavaScript, PHP, schema, workflow, deployment, protected domain, or executable content detected"
  level=2
fi

# Deduplicate blocker/note output deterministically and keep each value on one
# line for safe GitHub Actions outputs.
blocker_text="none"
if (( ${#blockers[@]} > 0 )); then
  blocker_text="$(printf '%s\n' "${blockers[@]}" | awk '!seen[$0]++' | paste -sd ';' - | cut -c1-1600)"
fi
note_text="none"
if (( ${#notes[@]} > 0 )); then
  note_text="$(printf '%s\n' "${notes[@]}" | awk '!seen[$0]++' | paste -sd ';' - | cut -c1-1600)"
fi
changed_text="$(printf '%s\n' "${files[@]}" | awk '!seen[$0]++' | paste -sd ',' - | cut -c1-1600)"

printf 'RCA=%s\n' "$rca_label"
printf 'RCA_LEVEL=%s\n' "$rca_level"
printf 'JUSTIFICATION=%s\n' "$justification"
printf 'BLOCKERS=%s\n' "$blocker_text"
printf 'ALLOWED=%s\n' "$note_text"
printf 'CHANGED_FILES=%s\n' "$changed_text"
