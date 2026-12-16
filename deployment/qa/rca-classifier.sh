#!/usr/bin/env bash
# Delnavazan Rapid Change Architecture (RCA) conservative change classifier.
#
# This script is deliberately deterministic and file/content based. It never
# reads PR labels, titles, descriptions, agent declarations, or environment
# overrides. Any path or content outside the narrow RCA-2 presentation
# allowlist is RCA-3. Mixed changes inherit the highest risk category.
#
# Usage: rca-classifier.sh <base-ref> <head-ref>
# Output: key=value lines (RCA=RCA-1|RCA-2|RCA-3, RCA_LEVEL=1|2|3, ...).
# Consumers must require exactly one RCA= line with an exact allowlisted value.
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
unsafe_flags=()

raw_diff_file="$(mktemp)"
blob_tmp=""
cleanup() {
  rm -f "$raw_diff_file"
  if [[ -n "${blob_tmp:-}" ]]; then rm -f "$blob_tmp"; fi
}
trap cleanup EXIT
git -c core.quotepath=false diff --raw -z --no-ext-diff --find-renames "$base_ref" "$head_ref" > "$raw_diff_file" || fail 'git diff failed'
parse_raw() {
  local meta oldmode newmode oldsha newsha status score path1 path2 unsafe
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
    unsafe=0
    if [[ "$path1" =~ [[:cntrl:]] || "$path2" =~ [[:cntrl:]] ]]; then unsafe=1; fi
    old_paths+=("$path1")
    new_paths+=("$path2")
    modes+=("$oldmode:$newmode")
    statuses+=("$status")
    unsafe_flags+=("$unsafe")
    if (( unsafe == 1 )); then
      # Never echo control characters into key=value output; a newline in a
      # filename could otherwise inject a second RCA= line.
      files+=("[unsafe-path]")
    else
      files+=("$path1")
      if [[ "$path2" != "$path1" ]]; then files+=("$path2"); fi
    fi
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

# Read a blob once into a temp file so early-exit tools (grep -q/head) never
# close a pipe on git show and trigger SIGPIPE under pipefail.
read_blob() {
  local ref="$1" path="$2" dest="$3"
  git cat-file blob "$ref:$path" > "$dest" 2>/dev/null
}

is_safe_css() {
  local ref="$1" path="$2" tmp size
  case "$path" in
    theme/assets/css/*.css|platform/assets/css/*.css) ;;
    *) return 1 ;;
  esac
  tmp="$(mktemp)"
  blob_tmp="$tmp"
  if ! size="$(git cat-file -s "$ref:$path" 2>/dev/null)"; then cleanup_blob; return 1; fi
  if [[ ! "$size" =~ ^[0-9]+$ || "$size" -gt 1048576 ]]; then cleanup_blob; return 1; fi
  if (( size == 0 )); then cleanup_blob; return 0; fi
  if ! read_blob "$ref" "$path" "$tmp"; then cleanup_blob; return 1; fi
  # Reject binary/non-text content and anything that can fetch, import,
  # execute, obfuscate, or smuggle markup. Plain presentation CSS only.
  if ! LC_ALL=C grep -Iq . "$tmp"; then cleanup_blob; return 1; fi
  if LC_ALL=C grep -Eiq '(^|[^[:alnum:]_])(@import|@font-face|expression[[:space:]]*\(|url[[:space:]]*\(|image-set[[:space:]]*\(|javascript:|vbscript:|(^|[^-[:alnum:]_])behavior[[:space:]]*:|-moz-binding|-o-link|</?style|<script|<\?|<!|<%|</)' "$tmp"; then
    cleanup_blob
    return 1
  fi
  if LC_ALL=C grep -q '\\' "$tmp"; then cleanup_blob; return 1; fi
  cleanup_blob
  return 0
}

cleanup_blob() {
  if [[ -n "${blob_tmp:-}" ]]; then rm -f "$blob_tmp"; fi
  blob_tmp=""
}

is_safe_image() {
  local ref="$1" path="$2" tmp size hex
  case "$path" in
    theme/assets/images/*.png|theme/assets/images/*.jpg|theme/assets/images/*.jpeg|theme/assets/images/*.webp|theme/assets/images/*.gif|theme/assets/images/*.ico|\
    platform/assets/images/*.png|platform/assets/images/*.jpg|platform/assets/images/*.jpeg|platform/assets/images/*.webp|platform/assets/images/*.gif|platform/assets/images/*.ico)
      ;;
    *) return 1 ;;
  esac
  tmp="$(mktemp)"
  blob_tmp="$tmp"
  if ! size="$(git cat-file -s "$ref:$path" 2>/dev/null)"; then cleanup_blob; return 1; fi
  if [[ ! "$size" =~ ^[0-9]+$ || "$size" -le 0 || "$size" -gt 5242880 ]]; then cleanup_blob; return 1; fi
  if ! read_blob "$ref" "$path" "$tmp"; then cleanup_blob; return 1; fi
  hex="$(head -c 16 "$tmp" | od -An -tx1 | tr -d ' \n')"
  cleanup_blob
  case "$path" in
    *.png) [[ "$hex" == 89504e470d0a1a0a* ]] ;;
    *.jpg|*.jpeg) [[ "$hex" == ffd8ff* ]] ;;
    *.gif) [[ "$hex" == 474946383761* || "$hex" == 474946383961* ]] ;;
    *.webp) [[ "$hex" == 52494646????????56454250* ]] ;;
    *.ico) [[ "$hex" == 00000100* ]] ;;
    *) return 1 ;;
  esac
}

is_allowlisted_path() {
  case "$1" in
    theme/assets/css/*.css|platform/assets/css/*.css|\
    theme/assets/images/*.png|theme/assets/images/*.jpg|theme/assets/images/*.jpeg|theme/assets/images/*.webp|theme/assets/images/*.gif|theme/assets/images/*.ico|\
    platform/assets/images/*.png|platform/assets/images/*.jpg|platform/assets/images/*.jpeg|platform/assets/images/*.webp|platform/assets/images/*.gif|platform/assets/images/*.ico)
      return 0 ;;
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

  if [[ "${unsafe_flags[$i]}" == 1 ]]; then
    level=3
    blockers+=("unsafe path containing control characters is never allowlisted")
    continue
  fi

  # Symlinks, submodules, type changes, and executable-bit changes are never
  # low risk, even if the path looks like a stylesheet.
  if [[ ( "$oldmode" != 000000 && "$oldmode" != 100644 ) || ( "$newmode" != 000000 && "$newmode" != 100644 ) || ( "$oldmode" != 000000 && "$newmode" != 000000 && "$oldmode" != "$newmode" ) || "$status" == T* || "$status" == U* ]]; then
    level=3
    blockers+=("$display: mode/type change ($oldmode -> $newmode status $status) is not allowlisted")
    continue
  fi

  # Every path involved in the change must pass path policy. For a rename this
  # checks both the source and destination, so moving a PHP file into a CSS
  # path can never be treated as low risk. Domain keywords apply only outside
  # the narrow presentation asset allowlist (e.g. booking.css is presentation).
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
    esac
    if ! is_allowlisted_path "$p"; then
      case "$p" in
        *migration*|*Migration*|*schema*|*Schema*|*booking*|*Booking*|*enrol*|*Enrol*|*attendance*|*Attendance*|\
        *auth*|*Auth*|*oauth*|*OAuth*|*google*|*Google*|*meet*|*Meet*|*stripe*|*Stripe*|*payment*|*Payment*|\
        *recording*|*Recording*|*notification*|*Notification*|*calendar*|*Calendar*|*consent*|*Consent*|\
        platform/delnavazan-platform.php)
          path_ok=0
          blockers+=("$display: protected domain/security/finance/notification/runtime path $p")
          break
          ;;
      esac
    fi
  done
  if (( path_ok == 0 )); then
    level=3
    continue
  fi

  matched=1
  if [[ "$status" == R* || "$status" == C* ]]; then
    # Rename/copy: source path policy applies, and both source (base) and
    # destination (head) content must satisfy the allowlist for their suffix.
    if ! is_allowlisted_path "$oldp" || ! is_allowlisted_path "$newp"; then matched=0; fi
    case "$oldp" in
      *.css) is_safe_css "$base_ref" "$oldp" || { matched=0; blockers+=("$oldp: renamed CSS source content failed safety validation"); } ;;
      *.png|*.jpg|*.jpeg|*.webp|*.gif|*.ico) is_safe_image "$base_ref" "$oldp" || { matched=0; blockers+=("$oldp: renamed raster source failed magic/size validation"); } ;;
      *) matched=0 ;;
    esac
    case "$newp" in
      *.css) is_safe_css "$head_ref" "$newp" || { matched=0; blockers+=("$newp: renamed CSS destination content contains disallowed construct or is not valid text"); } ;;
      *.png|*.jpg|*.jpeg|*.webp|*.gif|*.ico) is_safe_image "$head_ref" "$newp" || { matched=0; blockers+=("$newp: renamed raster destination is oversized or has invalid magic bytes"); } ;;
      *) matched=0 ;;
    esac
    if (( matched == 1 )); then
      notes+=("$oldp -> $newp: renamed allowlisted presentation asset")
      allowed+=("$display")
    else
      blockers+=("$display: rename is not within the narrow presentation allowlist")
      level=3
    fi
    continue
  fi

  for p in "${paths_to_check[@]}"; do
    case "$p" in
      theme/assets/css/*.css|platform/assets/css/*.css)
        if [[ "$status" == D* ]]; then
          notes+=("$p: deleted presentation stylesheet (allowlisted)")
        elif is_safe_css "$head_ref" "$p"; then
          notes+=("$p: safe presentation CSS (allowlisted)")
        else
          matched=0
          blockers+=("$p: CSS content contains disallowed import/url/executable/escape construct or is not valid text")
        fi
        ;;
      theme/assets/images/*.png|theme/assets/images/*.jpg|theme/assets/images/*.jpeg|theme/assets/images/*.webp|theme/assets/images/*.gif|theme/assets/images/*.ico|\
      platform/assets/images/*.png|platform/assets/images/*.jpg|platform/assets/images/*.jpeg|platform/assets/images/*.webp|platform/assets/images/*.gif|platform/assets/images/*.ico)
        if [[ "$status" == D* ]]; then
          notes+=("$p: deleted raster presentation image (allowlisted)")
        elif is_safe_image "$head_ref" "$p"; then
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
  done
  if (( matched == 0 )); then level=3; fi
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
# line for safe GitHub Actions outputs. All dangerous control-character paths
# were excluded above before reaching this point.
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
