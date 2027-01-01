#!/usr/bin/env bash
# Offline proof that the shared mutation guard reads deployed build/schema identity without
# executing plugin code, refuses stale schemas before mutation, and fails closed on bad input.
set -Eeuo pipefail
root="$(cd "$(dirname "$BASH_SOURCE")/../.." && pwd)"
guard="$root/deployment/qa/production-mutation-guard.sh"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
mkdir -p "$work/bin" "$work/wp-content/plugins/delnavazan-platform"
plugin="$work/wp-content/plugins/delnavazan-platform/delnavazan-platform.php"
log="$work/wp.log"
marker="$work/plugin-executed"
export WP_STUB_LOG="$log"
: > "$log"
printf '<?php defined("ABSPATH") || exit;\n' > "$work/wp-load.php"
printf '<?php // stub config\n' > "$work/wp-config.php"
cat > "$work/bin/wp" <<'STUB'
#!/usr/bin/env bash
printf '%s\n' "$*" >> "$WP_STUB_LOG"
case " $* " in
  *" --skip-plugins --skip-themes eval "*)
    printf '%s' "${WP_STUB_SCHEMA:-66}"
    exit 0
    ;;
  *)
    printf 'unsafe wp invocation: %s\n' "$*" >&2
    exit 9
    ;;
esac
STUB
chmod 700 "$work/bin/wp"
export PATH="$work/bin:$PATH"
sha_valid="bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb"
sha_mismatch="cccccccccccccccccccccccccccccccccccccccc"
cat > "$plugin" <<PHP
<?php
defined( 'ABSPATH' ) || exit;
define( 'DZN_PLATFORM_VERSION', '0.1.0' );
define( 'DZN_PLATFORM_SCHEMA_VERSION', '66' );
define( 'DZN_PLATFORM_BUILD_ID', 'main-${sha_valid:0:12}' );
file_put_contents( '${marker}', 'plugin code executed' );
PHP
fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }
run_guard(){ ( source "$guard"; "$@" ) >"$work/out" 2>"$work/err"; }
expect_ok(){
  local name="$1"; shift
  local rc=0; run_guard "$@" || rc=$?
  [[ "$rc" == 0 ]] || { cat "$work/out" "$work/err" >&2; fail "$name failed with $rc"; }
  [[ ! -s "$work/err" ]] || { cat "$work/err" >&2; fail "$name wrote stderr"; }
}
expect_fail(){
  local name="$1"; shift
  local rc=0; run_guard "$@" || rc=$?
  [[ "$rc" != 0 ]] || fail "$name unexpectedly succeeded"
}
# Valid identity: plugin parsed statically; only a skipped-plugin/theme schema read uses WP-CLI.
expect_ok 'valid build/schema' dzn_mutation_verify_build "$work" "$sha_valid"
[[ "$(wc -l < "$log" | tr -d ' ')" == 1 ]] || fail 'valid build check must make exactly one WP-CLI call'
grep -Fq -- '--skip-plugins --skip-themes eval' "$log" || fail 'schema read must skip plugins and themes'
if grep -Fq -- '--path=' "$log" && grep -Eq -- '--path=[^ ]+ eval ' "$log"; then
  fail 'guard must never call normal plugin-loaded wp eval'
fi
[[ ! -e "$marker" ]] || fail 'plugin code must not be executed by build verification'

# Invalid attestation fails without any WP-CLI call.
: > "$log"
expect_fail 'invalid attestation' dzn_mutation_verify_attestation 'invalid-token'
[[ ! -s "$log" ]] || fail 'invalid attestation must not run WP-CLI'
grep -Fq 'protected mutation attestation token is invalid' "$work/err" || fail 'invalid attestation reason missing'

# Build mismatch and stale schema fail closed without executing plugin code.
: > "$log"
expect_fail 'build mismatch' dzn_mutation_verify_build "$work" "$sha_mismatch"
[[ ! -s "$log" ]] || fail 'build mismatch must fail before schema read'
export WP_STUB_SCHEMA=65
expect_fail 'stale schema' dzn_mutation_verify_build "$work" "$sha_valid"
unset WP_STUB_SCHEMA
grep -Fq 'refusing to trigger migration' "$work/err" || fail 'stale schema refusal reason missing'
grep -Fq -- '--skip-plugins --skip-themes eval' "$log" || fail 'stale schema check must use skipped-plugin schema read'
[[ ! -e "$marker" ]] || fail 'stale schema check must not execute plugin code'

# A return/exit before the identity header or a duplicate identity is rejected without execution.
cat > "$plugin" <<PHP
<?php
defined( 'ABSPATH' ) || exit;
return;
define( 'DZN_PLATFORM_SCHEMA_VERSION', '66' );
define( 'DZN_PLATFORM_BUILD_ID', 'main-${sha_valid:0:12}' );
file_put_contents( '${marker}', 'plugin code executed' );
PHP
expect_fail 'early return header' dzn_mutation_verify_build "$work" "$sha_valid"
cat > "$plugin" <<PHP
<?php
defined( 'ABSPATH' ) || exit;
define( 'DZN_PLATFORM_SCHEMA_VERSION', '66' );
define( 'DZN_PLATFORM_BUILD_ID', 'main-${sha_valid:0:12}' );
define( 'DZN_PLATFORM_BUILD_ID', 'main-${sha_valid:0:12}' );
PHP
expect_fail 'duplicate identity' dzn_mutation_verify_build "$work" "$sha_valid"
[[ ! -e "$marker" ]] || fail 'invalid plugin headers must not execute plugin code'
echo 'production mutation guard unit passed'
