#!/usr/bin/env bash
# Source contract for the audited production host-tooling install workflow.
#
# Static, hermetic and offline: it reads the workflow YAML plus the documents it
# must stay in sync with, and never contacts GitHub or production. It asserts the
# authority boundaries that make the dispatch safe:
#
#   - workflow_dispatch only, from main, in the protected production environment;
#   - bound to the exact current origin/main SHA and an exact confirm token;
#   - a checkout pinned to that SHA, with no rolling branch ref;
#   - only the three documented production SSH secrets, and every remote-shell
#     step carries the documented SSH user;
#   - an append-only cron install whose marker makes a re-run idempotent;
#   - it copies and runs the backup tool, and never restores, deploys, migrates,
#     purges, deletes a point or reads a credential.
set -Eeuo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
REAL_CAT="$(command -v cat)"
[[ -n "$REAL_CAT" ]] || { echo 'FAIL cat is required' >&2; exit 1; }
workflow="$ROOT/.github/workflows/install-production-host-tooling.yml"
pr_gate="$ROOT/.github/workflows/pr-runtime-gate.yml"
deploy_workflow="$ROOT/.github/workflows/deploy-production.yml"
purge_workflow="$ROOT/.github/workflows/purge-production-test-data.yml"
backup_sh="$ROOT/deployment/qa/backup-point.sh"
restore_sh="$ROOT/deployment/qa/restore-point.sh"
health_sh="$ROOT/deployment/qa/backup-health.sh"
cutover_sh="$ROOT/deployment/qa/upload-cutover-backup.sh"
runbook="$ROOT/docs/BACKUP-ROLLBACK-RUNBOOK.md"
agents="$ROOT/AGENTS.md"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

pass(){ printf 'PASS  %s\n' "$1"; }
fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }
need(){ grep -Fq -- "$2" "$1" || fail "$(basename "$1") is missing required boundary: $2"; }
forbid(){ if grep -Fq -- "$2" "$1"; then fail "$(basename "$1") must not contain: $2"; fi; }
forbid_re(){ if grep -Eqi -- "$2" "$1"; then fail "$(basename "$1") must not contain the pattern: $2"; fi; }

# --------------------------------------------------------------- presence ---
[[ -f "$workflow" ]] || fail 'the host-tooling install workflow is missing'
[[ -f "$pr_gate" ]] || fail '.github/workflows/pr-runtime-gate.yml is missing'
[[ -f "$runbook" ]] || fail 'docs/BACKUP-ROLLBACK-RUNBOOK.md is missing'
[[ -f "$agents" ]] || fail 'AGENTS.md is missing'
bash -n "$backup_sh" || fail 'backup-point.sh is not valid bash'
bash -n "$restore_sh" || fail 'restore-point.sh is not valid bash'
bash -n "$health_sh" || fail 'backup-health.sh is not valid bash'
bash -n "$cutover_sh" || fail 'upload-cutover-backup.sh is not valid bash'
pass 'the workflow, the documents and all four host tools are present and parse'

# ------------------------------------------------------- dispatch surface ---
need "$workflow" 'workflow_dispatch:'
need "$workflow" 'commit_sha:'
need "$workflow" 'confirm:'
need "$workflow" 'required: true'
need "$workflow" 'environment: production'
need "$workflow" 'permissions:'
need "$workflow" 'contents: read'
need "$workflow" 'group: delnavazan-production-deploy'
need "$workflow" 'cancel-in-progress: false'
need "$workflow" 'retention-days: 90'
forbid "$workflow" '  push:'
forbid "$workflow" '  pull_request:'
forbid "$workflow" '  schedule:'
forbid "$workflow" '  workflow_call:'
forbid "$workflow" 'workflow_run:'
forbid "$workflow" 'continue-on-error'
pass 'dispatch is workflow_dispatch only, in the protected production environment, serialized with the deploy'

# ---------------------------------------------------------- main-only gate ---
need "$workflow" 'refs/heads/main'
need "$workflow" '^[0-9a-f]{40}$'
need "$workflow" 'git fetch --no-tags origin'
need "$workflow" "'+refs/heads/main:refs/remotes/origin/main'"
need "$workflow" 'origin_main="$(git rev-parse origin/main)"'
need "$workflow" '[[ "$origin_main" == "$COMMIT_SHA" ]]'
need "$workflow" 'must still be current origin/main'
need "$workflow" '[[ "$(git rev-parse HEAD)" == "$COMMIT_SHA" ]]'
need "$workflow" '[[ "$GITHUB_SHA" == "$COMMIT_SHA" ]]'
need "$workflow" 'ref: ${{ github.sha }}'
need "$workflow" 'persist-credentials: false'
need "$workflow" 'needs: verify'
# No rolling ref may be checked out, and no privileged job may check out a ref
# chosen by a dispatch input (the untrusted-checkout rule): the run commit is
# checked out and proven equal to the requested SHA instead.
forbid "$workflow" 'ref: main'
forbid "$workflow" 'ref: ${{ github.ref }}'
forbid "$workflow" 'ref: ${{ inputs.commit_sha }}'
pass 'the workflow refuses anything but the exact current origin/main SHA'

# ----------------------------------------------------------- confirm token ---
need "$workflow" "[[ \"\$CONFIRM\" == 'INSTALL_HOST_TOOLING' ]]"
[[ "$(grep -Fc "INSTALL_HOST_TOOLING" "$workflow")" -ge 2 ]] \
  || fail 'the confirm token must be validated in the gate job and again before installing'
pass 'the exact INSTALL_HOST_TOOLING confirm token is required and re-checked'

# ------------------------------------------------- the three documented keys --
need "$workflow" 'PRODUCTION_SSH_USER'
need "$workflow" 'PRODUCTION_SSH_PRIVATE_KEY: ${{ secrets.PRODUCTION_SSH_PRIVATE_KEY }}'
need "$workflow" 'PRODUCTION_KNOWN_HOSTS: ${{ secrets.PRODUCTION_KNOWN_HOSTS }}'
need "$workflow" 'Known-hosts secret must pin cp119.hosting-cloud.net'
need "$workflow" 'cp119.hosting-cloud.net'

# Exactly the three documented secrets: no other secret can be reached from a
# step that installs on, or runs against, the production host.
secrets_used="$(grep -o 'secrets\.[A-Za-z0-9_]*' "$workflow" | sed 's/^secrets\.//' | LC_ALL=C sort -u || true)"
expected_secrets="$(printf '%s\n' PRODUCTION_KNOWN_HOSTS PRODUCTION_SSH_PRIVATE_KEY PRODUCTION_SSH_USER | LC_ALL=C sort -u)"
[[ "$secrets_used" == "$expected_secrets" ]] \
  || fail "the workflow must reference exactly the three documented production SSH secrets; found: $(printf '%s ' $secrets_used)"

# Every step that opens a remote shell or copies to the host must carry the
# documented SSH user. A remote step without it would have to invent another
# identity, which this workflow is not allowed to do.
mkdir -p "$tmp/steps"
awk -v out="$tmp/steps" '
  /^      - name: / { n++; file = sprintf("%s/step-%02d.txt", out, n) }
  n > 0 { print > file }
' "$workflow"
remote_steps=0
for step in "$tmp"/steps/step-*.txt; do
  [[ -f "$step" ]] || continue
  if grep -Eq '^[[:space:]]*(ssh|scp)[[:space:]]' "$step"; then
    remote_steps=$((remote_steps + 1))
    grep -Fq 'PRODUCTION_SSH_USER' "$step" \
      || fail "step $(basename "$step") opens a remote shell without PRODUCTION_SSH_USER"
    grep -Fq 'secrets.PRODUCTION_SSH_USER' "$step" \
      || fail "step $(basename "$step") opens a remote shell without the documented secret source"
  fi
done
(( remote_steps >= 3 )) \
  || fail "expected the directory, tooling, cron and rollback-point steps to run over SSH; found $remote_steps"
pass "every remote-shell step ($remote_steps) uses only the three documented secrets"

# ------------------------------------------------------------- install body --
need "$workflow" 'deployment/qa/backup-point.sh:dzn-backup-point.sh'
need "$workflow" 'deployment/qa/restore-point.sh:dzn-restore-point.sh'
need "$workflow" 'deployment/qa/backup-health.sh:dzn-backup-health.sh'
need "$workflow" 'bash -n deployment/qa/backup-health.sh'
need "$workflow" 'deployment/qa/upload-cutover-backup.sh:dzn-upload-cutover-backup.sh'
need "$workflow" 'bash -n deployment/qa/upload-cutover-backup.sh'
need "$workflow" 'mkdir -p "$HOME/bin"'
need "$workflow" 'chmod 700 "$HOME/bin"'
need "$workflow" 'chmod 700 "$HOME/bin/$name"'
need "$workflow" 'mv -f "$HOME/bin/.$name.new" "$HOME/bin/$name"'
need "$workflow" 'bash -n "$HOME/bin/$name"'
need "$workflow" 'BYTES='
pass 'all four reviewed scripts are copied atomically, 0700, and proven complete and valid'

# ------------------------------------------------------ cron is idempotent ---
need "$workflow" "readonly CRON_MARKER='dzn-backup-point.sh\" >> \"\$HOME/backups/delnavazan-rollback-points/cron.log\"'"
need "$workflow" '7 3 * * *'
need "$workflow" "readonly CRON_DB_MARKER='dzn-backup-point.sh\" --database-only'"
need "$workflow" '23 * * * *'
need "$workflow" 'database-cron.log'
need "$workflow" 'read_crontab(){'
need "$workflow" 'no changes written'
need "$workflow" 'crontab readback lost an existing unrelated line'
need "$workflow" 'crontab - <<< "$desired"'
need "$workflow" 'lock_dir="$HOME/.dzn-host-tooling-cron.lock"'
need "$workflow" 'existing crontab changed during planning; no changes written'
need "$workflow" 'LC_ALL=C crontab -l >"$out" 2>"$err"'
need "$workflow" 'no crontab for %s'
need "$workflow" 'cmp -s "$err" "$expected"'
need "$workflow" 'could not read captured existing crontab safely; no changes written'
need "$workflow" 'id -un'
need "$workflow" 'grep -Fc -- "${markers[$i]}" <<< "$current"'
need "$workflow" "labels=('CRON' 'CRON_DB' 'CRON_HEALTH')"
need "$workflow" "states[\$i]='installed'"
need "$workflow" "states[\$i]='existing-left-untouched'"
need "$workflow" "[[ \"\$count\" == '1' ]]"
need "$workflow" "[[ \"\$db_count\" == '1' ]]"
need "$workflow" 'CRON_LINES=%s'
need "$workflow" 'CRON_DB_LINES=%s'
db_marker="$(sed -n "s/^[[:space:]]*readonly CRON_DB_MARKER='\(.*\)'\$/\1/p" "$workflow" | head -1)"
db_line="$(sed -n "s/^[[:space:]]*readonly CRON_DB_LINE='\(.*\)'\$/\1/p" "$workflow" | head -1)"
[[ -n "$db_marker" && -n "$db_line" && "$db_line" == *"$db_marker"* ]] || fail "CRON_DB_MARKER must be a literal substring of CRON_DB_LINE (marker='$db_marker' line='$db_line')"
full_marker="$(sed -n "s/^[[:space:]]*readonly CRON_MARKER='\(.*\)'\$/\1/p" "$workflow" | head -1)"
full_line="$(sed -n "s/^[[:space:]]*readonly CRON_LINE='\(.*\)'\$/\1/p" "$workflow" | head -1)"
[[ -n "$full_marker" && -n "$full_line" && "$full_line" == *"$full_marker"* ]] || fail "CRON_MARKER must be a literal substring of CRON_LINE"
health_marker="$(sed -n "s/^[[:space:]]*readonly CRON_HEALTH_MARKER='\(.*\)'\$/\1/p" "$workflow" | head -1)"
health_line="$(sed -n "s/^[[:space:]]*readonly CRON_HEALTH_LINE='\(.*\)'\$/\1/p" "$workflow" | head -1)"
[[ -n "$health_marker" && -n "$health_line" && "$health_line" == *"$health_marker"* ]] || fail "CRON_HEALTH_MARKER must be a literal substring of CRON_HEALTH_LINE"
need "$workflow" 'CRON_SCHEDULE=expected-host-0307'
need "$workflow" 'CRON_DB_SCHEDULE=expected-hourly-23'
need "$workflow" "readonly CRON_HEALTH_MARKER='dzn-backup-health.sh'"
need "$workflow" '47 * * * *'
need "$workflow" 'health.log'
need "$workflow" "[[ \"\$health_count\" == '1' ]]"
need "$workflow" 'CRON_HEALTH_LINES=%s'
need "$workflow" 'CRON_HEALTH_SCHEDULE=expected-hourly-47'
forbid "$workflow" 'crontab -r'
forbid "$workflow" 'crontab -i'
forbid "$workflow" 'prune-production-backups'
pass 'the host full, hourly database and hourly health cron lines are append-only, marker-guarded and proven single after install'

# Behavioral cron-install proof (offline; fake crontab stub only). Extracts the
# actual remote shell step from the workflow and verifies: failed read refuses
# without writing, confirmed-absent crontab installs all three lines, and an
# existing unrelated line is preserved across install and repeated install with
# no duplicate lines and no second write.
cron_step="$tmp/cron-step.yml"
cron_remote="$tmp/cron-remote.sh"
awk '/- name: Install the host cron entries idempotently/{flag=1} /- name: Take the first rollback point/{flag=0} flag' "$workflow" > "$cron_step"
awk "/<<'REMOTE'/{flag=1;next} /^          REMOTE\$/{flag=0} flag" "$cron_step" | sed 's/^          //' > "$cron_remote"
grep -Fq 'read_crontab(){' "$cron_remote" || fail 'could not extract the cron remote step for behavioral proof'
bash -n "$cron_remote" || fail 'extracted cron remote step is not valid bash'
cron_home="$tmp/cron-home"
cron_bin="$tmp/cron-bin"
cron_state="$tmp/cron-state.txt"
cron_log="$tmp/cron-writes.log"
mkdir -p "$cron_home/bin" "$cron_home/backups/delnavazan-rollback-points" "$cron_bin"
printf '#!/usr/bin/env bash\nexit 0\n' > "$cron_home/bin/dzn-backup-point.sh"
printf '#!/usr/bin/env bash\nexit 0\n' > "$cron_home/bin/dzn-backup-health.sh"
chmod 700 "$cron_home/bin/dzn-backup-point.sh" "$cron_home/bin/dzn-backup-health.sh"
cat > "$cron_bin/crontab" <<'STUB'
#!/usr/bin/env bash
set -Eeuo pipefail
state="${CRON_STUB_FILE:?}"; log="${CRON_STUB_LOG:?}"
if [[ "${1:-}" == '-l' ]]; then
  if [[ "${CRON_STUB_FAIL_READ:-0}" == '1' ]]; then printf 'crontab: permission denied\n' >&2; exit 2; fi
  if [[ "${CRON_STUB_AMBIGUOUS_READ:-0}" == '1' ]]; then printf '15 2 * * * /usr/bin/true existing-job\n'; printf 'no crontab for %s\nwarning: extra diagnostic\n' "$(id -un)" >&2; exit 1; fi
  if [[ -n "${CRON_STUB_READ_CASE:-}" ]]; then
    case "$CRON_STUB_READ_CASE" in
      newline-stdout) printf '\n'; printf 'no crontab for %s\n' "$(id -un)" >&2; exit 1 ;;
      unterminated-extra) printf 'no crontab for %s\nunexpected-extra' "$(id -un)" >&2; exit 1 ;;
      wrong-account) printf 'no crontab for someone-else\n' >&2; exit 1 ;;
      *) exit 99 ;;
    esac
  fi
  if [[ "${CRON_STUB_CHANGE_ON_SECOND_READ:-0}" == '1' ]]; then
    count_file="${state}.reads"; reads=0
    if [[ -f "$count_file" ]]; then reads="$("$REAL_CAT" "$count_file")"; fi
    reads=$((reads + 1)); printf '%s\n' "$reads" > "$count_file"
    if (( reads >= 2 )); then
      if [[ -f "$state" ]]; then "$REAL_CAT" "$state"; fi
      printf '15 3 * * * /usr/bin/true concurrent-edit-job\n'
      exit 0
    fi
  fi
  if [[ -f "$state" ]]; then "$REAL_CAT" "$state"; exit 0; fi
  printf 'no crontab for %s\n' "$(id -un)" >&2; exit 1
fi
if [[ "${1:-}" == '-' ]]; then
  tmpf="$(mktemp)"; "$REAL_CAT" > "$tmpf"; printf 'write\n' >> "$log"; mv -f "$tmpf" "$state"; exit 0
fi
exit 99
STUB
chmod 700 "$cron_bin/crontab"
cat > "$cron_bin/cat" <<'STUB'
#!/usr/bin/env bash
if [[ "${CRON_STUB_FAIL_CAT_OUT:-0}" == '1' ]]; then exit 1; fi
exec "$REAL_CAT" "$@"
STUB
chmod 700 "$cron_bin/cat"
run_cron(){
  env HOME="$cron_home" PATH="$cron_bin:$PATH" REAL_CAT="$REAL_CAT" CRON_STUB_FILE="$cron_state" CRON_STUB_LOG="$cron_log" \
    CRON_STUB_FAIL_READ="${CRON_STUB_FAIL_READ:-0}" CRON_STUB_AMBIGUOUS_READ="${CRON_STUB_AMBIGUOUS_READ:-0}" \
    CRON_STUB_FAIL_CAT_OUT="${CRON_STUB_FAIL_CAT_OUT:-0}" \
    CRON_STUB_READ_CASE="${CRON_STUB_READ_CASE:-}" CRON_STUB_CHANGE_ON_SECOND_READ="${CRON_STUB_CHANGE_ON_SECOND_READ:-0}" bash "$cron_remote"
}
full_line='7 3 * * * /bin/bash "$HOME/bin/dzn-backup-point.sh" >> "$HOME/backups/delnavazan-rollback-points/cron.log" 2>&1'
db_line='23 * * * * /bin/bash "$HOME/bin/dzn-backup-point.sh" --database-only >> "$HOME/backups/delnavazan-rollback-points/database-cron.log" 2>&1'
health_line='47 * * * * /bin/bash "$HOME/bin/dzn-backup-health.sh" >> "$HOME/backups/delnavazan-rollback-points/health.log" 2>&1'
# 1) failed crontab read must refuse and never overwrite the existing crontab
printf '15 2 * * * /usr/bin/true unrelated-job\n' > "$cron_state"
cp "$cron_state" "$tmp/cron-state-before"
: > "$cron_log"
rc=0
out="$(CRON_STUB_FAIL_READ=1 run_cron 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'cron install accepted a failed crontab read'
grep -Fq 'could not read existing crontab safely' <<< "$out" || fail "cron failed-read refusal reason missing: $out"
[[ ! -s "$cron_log" ]] || fail 'cron failed-read refusal invoked a crontab write'
cmp -s "$cron_state" "$tmp/cron-state-before" || fail 'cron failed-read refusal modified the existing crontab'
# 2) confirmed absent crontab installs all three lines in one write
rm -f "$cron_state"; : > "$cron_log"
out="$(run_cron 2>&1)" || fail "cron absent-crontab install failed: $out"
grep -Fq 'CRON=installed' <<< "$out" && grep -Fq 'CRON_DB=installed' <<< "$out" && grep -Fq 'CRON_HEALTH=installed' <<< "$out" || fail "cron install markers missing: $out"
[[ "$(wc -l < "$cron_log" | tr -d ' ')" == '1' ]] || fail 'cron install must write all three lines in one crontab write'
[[ "$(grep -Fxc -- "$full_line" "$cron_state")" == '1' && "$(grep -Fxc -- "$db_line" "$cron_state")" == '1' && "$(grep -Fxc -- "$health_line" "$cron_state")" == '1' ]] || fail 'cron absent-crontab install did not write all three exact lines'
# 3) existing unrelated job is preserved; repeat install is a no-op with no duplicates
printf '15 2 * * * /usr/bin/true unrelated-job\n' > "$cron_state"
: > "$cron_log"
out="$(run_cron 2>&1)" || fail "cron existing-line install failed: $out"
grep -Fq '15 2 * * * /usr/bin/true unrelated-job' "$cron_state" || fail 'cron install lost an existing unrelated line'
[[ "$(wc -l < "$cron_state" | tr -d ' ')" == '4' ]] || fail 'cron existing-line install line count wrong'
[[ "$(wc -l < "$cron_log" | tr -d ' ')" == '1' ]] || fail 'cron existing-line install write count wrong'
cp "$cron_state" "$tmp/cron-state-after-first"
: > "$cron_log"
out="$(run_cron 2>&1)" || fail "cron repeat install failed: $out"
grep -Fq 'CRON=existing-left-untouched' <<< "$out" && grep -Fq 'CRON_DB=existing-left-untouched' <<< "$out" && grep -Fq 'CRON_HEALTH=existing-left-untouched' <<< "$out" || fail "cron repeat markers missing: $out"
[[ ! -s "$cron_log" ]] || fail 'cron repeat install must not write crontab'
cmp -s "$cron_state" "$tmp/cron-state-after-first" || fail 'cron repeat install modified crontab'
[[ "$(grep -Fxc -- "$full_line" "$cron_state")" == '1' && "$(grep -Fxc -- "$db_line" "$cron_state")" == '1' && "$(grep -Fxc -- "$health_line" "$cron_state")" == '1' ]] || fail 'cron repeat install duplicated or altered lines'
# 4) ambiguous failed read (stdout plus multi-line diagnostic) must refuse with no write
printf '15 2 * * * /usr/bin/true unrelated-job\n' > "$cron_state"
cp "$cron_state" "$tmp/cron-state-before"
: > "$cron_log"
rc=0
out="$(CRON_STUB_AMBIGUOUS_READ=1 run_cron 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'cron install accepted an ambiguous failed read'
grep -Fq 'could not read existing crontab safely' <<< "$out" || fail "cron ambiguous-read refusal reason missing: $out"
[[ ! -s "$cron_log" ]] || fail 'cron ambiguous-read refusal invoked a crontab write'
cmp -s "$cron_state" "$tmp/cron-state-before" || fail 'cron ambiguous-read refusal modified the existing crontab'
# 4b) newline-only stdout, unterminated extra stderr and wrong-account absence must all refuse with no write
for read_case in newline-stdout unterminated-extra wrong-account; do
  printf '15 2 * * * /usr/bin/true unrelated-job\n' > "$cron_state"
  cp "$cron_state" "$tmp/cron-state-before"; : > "$cron_log"
  rc=0
  out="$(CRON_STUB_READ_CASE="$read_case" run_cron 2>&1)" || rc=$?
  [[ "$rc" != 0 ]] || fail "cron install accepted malformed absence read case: $read_case"
  grep -Fq 'could not read existing crontab safely' <<< "$out" || fail "cron malformed-absence refusal missing for $read_case: $out"
  [[ ! -s "$cron_log" ]] || fail "cron malformed-absence refusal invoked a write for $read_case"
  cmp -s "$cron_state" "$tmp/cron-state-before" || fail "cron malformed-absence refusal modified state for $read_case"
done
# 4c) a successful crontab -l whose captured stdout file cannot be read must fail closed with no write
printf '15 2 * * * /usr/bin/true unrelated-job\n' > "$cron_state"
cp "$cron_state" "$tmp/cron-state-before"; : > "$cron_log"
rc=0
out="$(CRON_STUB_FAIL_CAT_OUT=1 run_cron 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'cron install accepted a failed captured-crontab read'
grep -Fq 'could not read captured existing crontab safely; no changes written' <<< "$out" || fail "cron captured-read failure reason missing: $out"
[[ ! -s "$cron_log" ]] || fail 'cron captured-read failure invoked a write'
cmp -s "$cron_state" "$tmp/cron-state-before" || fail 'cron captured-read failure modified state'
# 5) concurrent edit detected by pre-write recheck must refuse with no write
rm -f "${cron_state}.reads"; : > "$cron_log"
rc=0
out="$(CRON_STUB_CHANGE_ON_SECOND_READ=1 run_cron 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'cron install accepted a concurrent crontab edit during planning'
grep -Fq 'changed during planning; no changes written' <<< "$out" || fail "cron concurrent-edit refusal reason missing: $out"
[[ ! -s "$cron_log" ]] || fail 'cron concurrent-edit refusal invoked a crontab write'
cmp -s "$cron_state" "$tmp/cron-state-before" || fail 'cron concurrent-edit refusal modified the existing crontab'
rm -f "${cron_state}.reads"
# 6) large existing crontab must preserve every line/order without SIGPIPE/pipefail false failure
: > "$cron_state"; : > "$tmp/cron-expected-state"
for i in $(seq 1 250); do printf '15 2 * * * /usr/bin/true unrelated-job-%s\n' "$i" >> "$cron_state"; done
cp "$cron_state" "$tmp/cron-expected-state"
printf '%s\n%s\n%s\n' "$full_line" "$db_line" "$health_line" >> "$tmp/cron-expected-state"
: > "$cron_log"
out="$(run_cron 2>&1)" || fail "cron large-crontab install failed: $out"
[[ "$(wc -l < "$cron_log" | tr -d ' ')" == '1' ]] || fail 'cron large-crontab install must write once'
cmp -s "$cron_state" "$tmp/cron-expected-state" || fail 'cron large-crontab install lost, reordered or duplicated existing lines'
# 6b) duplicate unrelated existing lines must be preserved in order and multiplicity
printf '15 2 * * * /usr/bin/true duplicate-job\n05 4 * * * /usr/bin/true middle-job\n15 2 * * * /usr/bin/true duplicate-job\n' > "$cron_state"
cp "$cron_state" "$tmp/cron-expected-duplicate-state"
printf '%s\n%s\n%s\n' "$full_line" "$db_line" "$health_line" >> "$tmp/cron-expected-duplicate-state"
: > "$cron_log"
out="$(run_cron 2>&1)" || fail "cron duplicate-unrelated-line install failed: $out"
cmp -s "$cron_state" "$tmp/cron-expected-duplicate-state" || fail 'cron install did not preserve duplicate unrelated lines/order'
# 7) duplicate marker lines refuse to modify
{ printf '%s\n' "$full_line"; printf '%s\n' "$full_line"; } > "$cron_state"
cp "$cron_state" "$tmp/cron-state-before"; : > "$cron_log"
rc=0
out="$(run_cron 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'cron install accepted duplicate existing marker lines'
grep -Fq 'refusing to modify' <<< "$out" || fail "cron duplicate-marker refusal reason missing: $out"
[[ ! -s "$cron_log" ]] || fail 'cron duplicate-marker refusal invoked a crontab write'
cmp -s "$cron_state" "$tmp/cron-state-before" || fail 'cron duplicate-marker refusal modified the existing crontab'
# 8) existing host-local lock must refuse with no write
mkdir -p "$cron_home/.dzn-host-tooling-cron.lock"
: > "$cron_log"
rc=0
out="$(run_cron 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'cron install ignored an existing host-local lock'
grep -Fq 'another host-tooling cron install holds the lock' <<< "$out" || fail "cron lock refusal reason missing: $out"
[[ ! -s "$cron_log" ]] || fail 'cron lock refusal invoked a crontab write'
rmdir "$cron_home/.dzn-host-tooling-cron.lock"
pass 'cron install fails closed on failed/ambiguous reads, concurrent edits, duplicate markers and locks; preserves large/unrelated jobs and is idempotent on repeat'

# ---------------------------------------------- first point, off-site off ---
need "$workflow" 'DZN_BACKUP_REMOTE= bash "$HOME/bin/dzn-backup-point.sh"'
need "$workflow" 'ROLLBACK_POINT=ok'
need "$workflow" 'OFFSITE=skipped'
need "$workflow" 'BUILD=main-[0-9a-f]{12}'
need "$workflow" 'SCHEMA=[0-9]+'
forbid_re "$workflow" 'DZN_BACKUP_REMOTE=[^[:space:]]'
forbid "$workflow" 'DZN_BACKUP_ROOT='
forbid "$workflow" 'rclone copy'
forbid "$workflow" 'rclone config'
forbid "$workflow" 'rclone.conf'
pass 'the first point is taken with off-site copy deliberately disabled and verified'

# ------------------------------------------- restore is operator-only, only --
# The restore tool may be *copied* for the operator; it must never be run, and
# no CI path may open a maintenance window or import a database.
forbid "$workflow" '--confirm RESTORE'
forbid "$workflow" 'RESTORE=ok'
forbid "$workflow" 'dzn-restore-point.sh --'
forbid "$workflow" 'restore-point.sh --point'
forbid "$workflow" 'restore-point.sh --dry-run'
forbid "$workflow" 'bash ~/bin/dzn-restore-point.sh'
forbid "$workflow" 'bash "$HOME/bin/dzn-restore-point.sh"'
forbid "$workflow" 'maintenance-mode'
forbid "$workflow" 'db import'
forbid "$workflow" 'wp --path='
need "$workflow" 'never restores'
pass 'the workflow cannot restore, open a maintenance window or import a database'

# ----------------------------------------- no deploy, no delete, no secrets --
forbid "$workflow" 'production-deploy.sh'
forbid "$workflow" 'deploy-production.yml'
forbid "$workflow" 'purge-test-data.sh'
forbid "$workflow" 'PURGE_ATTESTATION'
forbid "$workflow" 'public_html'
forbid "$workflow" 'rm -rf'
forbid "$workflow" 'curl '
forbid "$workflow" 'wget '
forbid "$workflow" 'crontab -r'
forbid_re "$workflow" 'BEGIN (RSA|OPENSSH|EC) PRIVATE KEY'
forbid_re "$workflow" 'AKIA[0-9A-Z]{16}'
forbid_re "$workflow" '(password|passwd|api[_-]?key|client[_-]?secret)[[:space:]]*[:=][[:space:]]*[^[:space:]]'
forbid_re "$workflow" '(sk_live_|whsec_|ghp_|github_pat_)'
forbid "$workflow" 'wp-config'
pass 'no deploy, delete, purge, web-tree write, download or hardcoded credential is reachable'

# ------------------------------------------------ documentation agreement ---
need "$pr_gate" 'bash -n deployment/qa/install-host-tooling-contract.sh'
need "$pr_gate" 'bash deployment/qa/install-host-tooling-contract.sh'
need "$pr_gate" 'bash -n deployment/qa/backup-health-contract.sh'
need "$pr_gate" 'bash deployment/qa/backup-health-contract.sh'
need "$runbook" 'install-production-host-tooling.yml'
need "$runbook" 'INSTALL_HOST_TOOLING'
need "$runbook" 'commit_sha'
need "$runbook" 'operator-only'
need "$runbook" 'DZN_BACKUP_REMOTE'
need "$runbook" 'dzn-backup-health.sh'
need "$runbook" '47 * * * *'
need "$runbook" 'external-provider reconciliation'
need "$runbook" 'dzn-upload-cutover-backup.sh'
need "$runbook" 'Encrypted pre-deployment cutover'
need "$runbook" 'copy four reviewed'
need "$agents" 'install-production-host-tooling.yml'
need "$agents" 'dzn-upload-cutover-backup.sh'
need "$agents" 'install-host-tooling-contract.sh'
need "$agents" 'INSTALL_HOST_TOOLING'
need "$agents" 'dzn-backup-health.sh'
pass 'the PR gate, the runbook and AGENTS.md describe this workflow and its limits'

# The install path must never be duplicated into the release or purge paths.
if grep -Fq 'install-production-host-tooling' "$deploy_workflow"; then
  fail 'the deploy workflow must not install host tooling'
fi
if grep -Fq 'install-production-host-tooling' "$purge_workflow"; then
  fail 'the purge workflow must not install host tooling'
fi
pass 'the install path is confined to its own workflow'

printf 'PASS production host-tooling install workflow contract\n'
