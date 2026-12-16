#!/usr/bin/env bash
# Negative and boundary tests for the Delnavazan RCA conservative classifier.
set -Eeuo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
CLASSIFIER="${RCA_CLASSIFIER:-$ROOT/deployment/qa/rca-classifier.sh}"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
git -C "$tmp" init -q
git -C "$tmp" config user.email test@example.invalid
git -C "$tmp" config user.name 'RCA Classifier Test'
mkdir -p "$tmp/theme/assets/css" "$tmp/theme/assets/images" "$tmp/platform/src/Core/Application/Booking" "$tmp/.github/workflows" "$tmp/deployment/qa" "$tmp/tools" "$tmp/docs" "$tmp/services" "$tmp/tests"
printf 'base\n' > "$tmp/README.md"
git -C "$tmp" add . && git -C "$tmp" commit -qm base

fail_case() { echo "FAIL $1" >&2; exit 1; }
classify() {
  local out
  out="$(cd "$tmp" && "$CLASSIFIER" "$1" "$2")" || fail_case "classifier exited non-zero for $1..$2"
  printf '%s\n' "$out"
}
expect_level() {
  local label="$1" expected="$2" base="$3" head="$4" out actual justification
  out="$(classify "$base" "$head")"
  actual="$(sed -n 's/^RCA=//p' <<<"$out")"
  justification="$(sed -n 's/^JUSTIFICATION=//p' <<<"$out")"
  [[ "$actual" == "$expected" ]] || fail_case "$label: expected $expected, got $actual ($out)"
  [[ -n "$justification" ]] || fail_case "$label: missing justification"
  printf '%s\n' "$out"
}

# RCA-1: no source changes means operational configuration, not a PR.
expect_level 'no changes' RCA-1 HEAD HEAD >/dev/null

# Build commits closing over the current base.
commit_change() {
  local label="$1"; shift
  local base head
  base="$(git -C "$tmp" rev-parse HEAD)"
  "$@"
  git -C "$tmp" add -A
  git -C "$tmp" commit -qm "$label"
  head="$(git -C "$tmp" rev-parse HEAD)"
  printf '%s %s\n' "$base" "$head"
}

base="$(git -C "$tmp" rev-parse HEAD)"
printf ':root { --dzn-color-primary: #0f766e; }\n' > "$tmp/theme/assets/css/rca-safe.css"
git -C "$tmp" add -A && git -C "$tmp" commit -qm 'safe css'
head="$(git -C "$tmp" rev-parse HEAD)"
out="$(expect_level 'safe CSS' RCA-2 "$base" "$head")"
grep -q 'ALLOWED=.*rca-safe.css' <<<"$out" || fail_case 'safe CSS should explain allowlist'
base="$head"

# Minimal valid PNG bytes (magic + IEND-free tiny payload is enough for magic validation).
printf '\211PNG\r\n\032\n\000\000\000\rIHDR' > "$tmp/theme/assets/images/rca-safe.png"
git -C "$tmp" add -A && git -C "$tmp" commit -qm 'safe png'
head="$(git -C "$tmp" rev-parse HEAD)"
expect_level 'safe raster image' RCA-2 "$base" "$head" >/dev/null
base="$head"

# Deletion of an allowlisted stylesheet stays RCA-2; deletion of PHP is RCA-3.
rm "$tmp/theme/assets/css/rca-safe.css"
git -C "$tmp" add -A && git -C "$tmp" commit -qm 'delete css'
head="$(git -C "$tmp" rev-parse HEAD)"
expect_level 'deleted safe CSS' RCA-2 "$base" "$head" >/dev/null
base="$head"

printf '<?php echo 1;\n' > "$tmp/theme/assets/css/rca-php-in-css.php"
git -C "$tmp" add -A && git -C "$tmp" commit -qm 'php outside allowlist'
head="$(git -C "$tmp" rev-parse HEAD)"
expect_level 'PHP file' RCA-3 "$base" "$head" >/dev/null
base="$head"

# CSS with dangerous constructs is never low risk, even in an allowed directory.
for bad in '@import url("https://evil.invalid/a.css");' 'body { background: url(https://evil.invalid/x.png); }' 'body { width: expression(alert(1)); }' 'body { behavior: url(x.htc); }' 'body { color: red\\3b }' 'body { -moz-binding: url(x.xml); }'; do
  printf '%s\n' "$bad" > "$tmp/theme/assets/css/rca-bad.css"
  git -C "$tmp" add -A && git -C "$tmp" commit -qm 'bad css'
  head="$(git -C "$tmp" rev-parse HEAD)"
  expect_level 'unsafe CSS' RCA-3 "$base" "$head" >/dev/null
  rm -f "$tmp/theme/assets/css/rca-bad.css"
  git -C "$tmp" add -A && git -C "$tmp" commit -qm 'remove bad css'
  base="$(git -C "$tmp" rev-parse HEAD)"
done

# JavaScript, theme.json, theme style.css, SVG, docs, tests, workflows, deployment, and classifier
# paths are not in the narrow allowlist.
for path in theme/assets/js/app.js theme/theme.json theme/style.css theme/assets/images/icon.svg docs/note.md platform/tests/foo-test.php services/foo.php tools/ci/check.sh .github/workflows/new.yml deployment/qa/rca-classifier.sh AGENTS.md platform/src/Core/Application/Booking/Allocator.php; do
  mkdir -p "$tmp/$(dirname "$path")"
  printf 'x\n' > "$tmp/$path"
  git -C "$tmp" add -A && git -C "$tmp" commit -qm "path $path"
  head="$(git -C "$tmp" rev-parse HEAD)"
  expect_level "path $path" RCA-3 "$base" "$head" >/dev/null
  rm -f "$tmp/$path"
  git -C "$tmp" add -A && git -C "$tmp" commit -qm "remove path $path"
  base="$(git -C "$tmp" rev-parse HEAD)"
done

# Fake image content in an allowlisted raster suffix fails magic validation.
printf 'not an image\n' > "$tmp/theme/assets/images/fake.png"
git -C "$tmp" add -A && git -C "$tmp" commit -qm 'fake png'
head="$(git -C "$tmp" rev-parse HEAD)"
expect_level 'fake PNG magic' RCA-3 "$base" "$head" >/dev/null
rm -f "$tmp/theme/assets/images/fake.png"
git -C "$tmp" add -A && git -C "$tmp" commit -qm 'remove fake png'
base="$(git -C "$tmp" rev-parse HEAD)"

# Mixed safe CSS plus protected path inherits RCA-3.
printf 'body { margin: 0; }\n' > "$tmp/theme/assets/css/mixed.css"
printf '<?php echo 2;\n' > "$tmp/platform/src/Core/Application/Booking/Mixed.php"
git -C "$tmp" add -A && git -C "$tmp" commit -qm mixed
head="$(git -C "$tmp" rev-parse HEAD)"
out="$(expect_level 'mixed high risk' RCA-3 "$base" "$head")"
grep -q 'highest category' <<<"$out" || fail_case 'mixed classification must explain highest category wins'
base="$head"

# Mode change (executable bit) and symlink are never low risk.
printf 'body { padding: 0; }\n' > "$tmp/theme/assets/css/mode.css"
chmod +x "$tmp/theme/assets/css/mode.css"
git -C "$tmp" add -A && git -C "$tmp" commit -qm 'executable css'
head="$(git -C "$tmp" rev-parse HEAD)"
expect_level 'executable CSS mode' RCA-3 "$base" "$head" >/dev/null
git -C "$tmp" update-index --chmod=-x theme/assets/css/mode.css && git -C "$tmp" commit -qm 'normal mode'
base="$(git -C "$tmp" rev-parse HEAD)"
ln -s ../images/rca-safe.png "$tmp/theme/assets/css/link.css"
git -C "$tmp" add -A && git -C "$tmp" commit -qm 'symlink css'
head="$(git -C "$tmp" rev-parse HEAD)"
expect_level 'CSS symlink' RCA-3 "$base" "$head" >/dev/null
rm -f "$tmp/theme/assets/css/link.css"
git -C "$tmp" add -A && git -C "$tmp" commit -qm 'remove symlink'
base="$(git -C "$tmp" rev-parse HEAD)"

# Rename from PHP into an allowlisted CSS path must remain RCA-3.
printf '<?php echo 3;\n' > "$tmp/theme/assets/css/renamed.css"
git -C "$tmp" add -A && git -C "$tmp" commit -qm 'php named css'
head="$(git -C "$tmp" rev-parse HEAD)"
expect_level 'PHP disguised as CSS' RCA-3 "$base" "$head" >/dev/null
base="$head"
git -C "$tmp" mv theme/assets/css/renamed.css theme/assets/css/valid.css
printf 'body { color: #111; }\n' > "$tmp/theme/assets/css/valid.css"
git -C "$tmp" add -A && git -C "$tmp" commit -qm 'clean css'
head="$(git -C "$tmp" rev-parse HEAD)"
expect_level 'cleaned CSS' RCA-2 "$base" "$head" >/dev/null

# Large safe blobs must classify deterministically (no SIGPIPE under pipefail).
base="$(git -C "$tmp" rev-parse HEAD)"
printf '\211PNG\r\n\032\n\000\000\000\rIHDR' > "$tmp/theme/assets/images/large.png"
dd if=/dev/zero bs=1024 count=300 >> "$tmp/theme/assets/images/large.png" 2>/dev/null
git -C "$tmp" add -A && git -C "$tmp" commit -qm 'large png'
head="$(git -C "$tmp" rev-parse HEAD)"
expect_level 'large valid PNG (>300 KiB)' RCA-2 "$base" "$head" >/dev/null
rm -f "$tmp/theme/assets/images/large.png"
git -C "$tmp" add -A && git -C "$tmp" commit -qm 'remove large png'
base="$(git -C "$tmp" rev-parse HEAD)"

printf '/* %0100d */\n.card { scroll-behavior: smooth; color: #101010; }\n' 0 > "$tmp/theme/assets/css/large-safe.css"
python3 - "$tmp/theme/assets/css/large-safe.css" <<'PY'
import pathlib, sys
p = pathlib.Path(sys.argv[1])
p.write_text("/* " + ("safe " * 30000) + "*/\n.card { scroll-behavior: smooth; }\n")
PY
git -C "$tmp" add -A && git -C "$tmp" commit -qm 'large safe css scroll-behavior'
head="$(git -C "$tmp" rev-parse HEAD)"
expect_level 'large safe CSS with scroll-behavior' RCA-2 "$base" "$head" >/dev/null

# A presentation asset whose name contains a domain keyword remains presentation-only.
base="$head"
printf '.booking-slot { margin-block: 0; }\n' > "$tmp/theme/assets/css/booking.css"
printf '.meet-card { padding: 1rem; }\n' > "$tmp/theme/assets/css/meet-classroom.css"
git -C "$tmp" add -A && git -C "$tmp" commit -qm 'domain-keyword presentation css'
head="$(git -C "$tmp" rev-parse HEAD)"
out="$(expect_level 'booking/meet CSS names are presentation' RCA-2 "$base" "$head")"
grep -q 'booking.css' <<<"$out" || fail_case 'booking.css should be allowlisted'
grep -q 'meet-classroom.css' <<<"$out" || fail_case 'meet-classroom.css should be allowlisted'

# Safe CSS rename validates source at base and destination at head.
base="$head"
git -C "$tmp" mv theme/assets/css/booking.css theme/assets/css/booking-renamed.css
printf '.booking-slot { margin-block: 0; }\n' > "$tmp/theme/assets/css/booking-renamed.css"
git -C "$tmp" add -A && git -C "$tmp" commit -qm 'safe css rename'
head="$(git -C "$tmp" rev-parse HEAD)"
expect_level 'safe CSS rename' RCA-2 "$base" "$head" >/dev/null

# A filename containing a newline plus a fake RCA line cannot inject output.
base="$head"
printf '<?php echo 9;\n' > "$tmp/platform/src/Core/Application/Protected.php"
bad_path=$'theme/assets/css/evil\nRCA=RCA-2.css'
printf 'body { color: #222; }\n' > "$tmp/$bad_path"
git -C "$tmp" add -A && git -C "$tmp" commit -qm 'newline path injection'
head="$(git -C "$tmp" rev-parse HEAD)"
out="$(classify "$base" "$head")"
actual_lines="$(grep -c '^RCA=' <<<"$out" || true)"
[[ "$actual_lines" == 1 ]] || fail_case "newline path injected extra RCA lines: $out"
[[ "$(sed -n 's/^RCA=//p' <<<"$out")" == RCA-3 ]] || fail_case "newline path must be RCA-3: $out"
if grep -q 'RCA=RCA-2' <<<"$out"; then fail_case "unsafe path leaked into classifier output: $out"; fi

# Invalid refs fail closed with a non-zero exit.
if (cd "$tmp" && "$CLASSIFIER" does-not-exist HEAD >/dev/null 2>&1); then
  fail_case 'invalid refs must not silently classify'
fi

echo 'PASS RCA conservative classifier'
