#!/usr/bin/env bash
# Source contract for the audited WhatsApp template-prune workflow.
#
# Static, hermetic and offline: it reads the workflow YAML, the worker script, the
# retired list, the current manifest and the documents it must stay in sync with,
# and never contacts GitHub, Telnyx or production. It asserts the authority
# boundaries that make the dispatch safe:
#
#   - workflow_dispatch only, from main, in the protected production environment;
#   - bound to the exact current origin/main SHA and an exact confirm token;
#   - a checkout pinned to that SHA, with no rolling branch ref;
#   - default mode is dry_run (never apply by default);
#   - only the two documented provider secrets, never printed and fail closed;
#   - the retired list is validated offline against the current manifest (exact
#     reviewed names, no duplicate, no wildcard, no current-manifest name) before
#     any network call;
#   - the worker can list (GET) and delete one exact reviewed template (DELETE)
#     only; no create, update or send verb exists anywhere;
#   - an unlisted provider template is reported but never deleted.
set -Eeuo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
workflow="$ROOT/.github/workflows/prune-whatsapp-templates.yml"
script="$ROOT/deployment/notifications/whatsapp-template-prune.py"
manifest="$ROOT/deployment/notifications/whatsapp-templates.json"
retired="$ROOT/deployment/notifications/whatsapp-retired-templates.json"
pr_gate="$ROOT/.github/workflows/pr-runtime-gate.yml"
agents="$ROOT/AGENTS.md"

pass(){ printf 'PASS  %s\n' "$1"; }
fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }
need(){ grep -Fq -- "$2" "$1" || fail "$(basename "$1") is missing required boundary: $2"; }
forbid(){ if grep -Fq -- "$2" "$1"; then fail "$(basename "$1") must not contain: $2"; fi; }
forbid_w(){ if grep -Fqw -- "$2" "$1"; then fail "$(basename "$1") must not contain the word: $2"; fi; }
forbid_re(){ if grep -Eqi -- "$2" "$1"; then fail "$(basename "$1") must not contain the pattern: $2"; fi; }

# --------------------------------------------------------------- presence ---
[[ -f "$workflow" ]] || fail 'the WhatsApp template-prune workflow is missing'
[[ -f "$script" ]] || fail 'deployment/notifications/whatsapp-template-prune.py is missing'
[[ -f "$manifest" ]] || fail 'deployment/notifications/whatsapp-templates.json is missing'
[[ -f "$retired" ]] || fail 'deployment/notifications/whatsapp-retired-templates.json is missing'
[[ -f "$pr_gate" ]] || fail '.github/workflows/pr-runtime-gate.yml is missing'
[[ -f "$agents" ]] || fail 'AGENTS.md is missing'
python3 -m py_compile "$script" || fail 'whatsapp-template-prune.py is not valid Python'
pass 'the workflow, the worker script, the manifest, the retired list and the documents are present and parse'

# ------------------------------------------------------- dispatch surface ---
need "$workflow" 'workflow_dispatch:'
need "$workflow" 'commit_sha:'
need "$workflow" 'confirm:'
need "$workflow" 'mode:'
need "$workflow" 'options: [dry_run, apply]'
need "$workflow" 'default: dry_run'
need "$workflow" 'required: true'
need "$workflow" 'environment: production'
need "$workflow" 'permissions:'
need "$workflow" 'contents: read'
need "$workflow" 'group: delnavazan-whatsapp-template-prune'
need "$workflow" 'cancel-in-progress: false'
need "$workflow" 'retention-days: 90'
forbid "$workflow" 'default: apply'
forbid "$workflow" '  push:'
forbid "$workflow" '  pull_request:'
forbid "$workflow" '  schedule:'
forbid "$workflow" '  workflow_call:'
forbid "$workflow" 'workflow_run:'
forbid "$workflow" 'continue-on-error'
pass 'dispatch is workflow_dispatch only, defaults to dry_run, in the protected production environment'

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
forbid "$workflow" 'ref: main'
forbid "$workflow" 'ref: ${{ github.ref }}'
forbid "$workflow" 'ref: ${{ inputs.commit_sha }}'
pass 'the workflow refuses anything but the exact current origin/main SHA'

# ----------------------------------------------------------- confirm token ---
need "$workflow" "[[ \"\$CONFIRM\" == 'PRUNE_WA_TEMPLATES' ]]"
[[ "$(grep -Fc "PRUNE_WA_TEMPLATES" "$workflow")" -ge 2 ]] \
  || fail 'the confirm token must be validated in the gate job and again before deleting'
pass 'the exact PRUNE_WA_TEMPLATES confirm token is required and re-checked'

# ------------------------------------------- exactly the two provider secrets --
need "$workflow" 'TELNYX_API_KEY: ${{ secrets.TELNYX_API_KEY }}'
need "$workflow" 'TELNYX_WABA_ID: ${{ secrets.TELNYX_WABA_ID }}'
need "$workflow" '::add-mask::'
need "$workflow" 'must be configured in the production environment'
secrets_used="$(grep -o 'secrets\.[A-Za-z0-9_]*' "$workflow" | sed 's/^secrets\.//' | LC_ALL=C sort -u || true)"
expected_secrets="$(printf '%s\n' TELNYX_API_KEY TELNYX_WABA_ID | LC_ALL=C sort -u)"
[[ "$secrets_used" == "$expected_secrets" ]] \
  || fail "the workflow must reference exactly the two documented Telnyx secrets; found: $(printf '%s ' $secrets_used)"
need "$script" 'os.environ'
pass 'only TELNYX_API_KEY and TELNYX_WABA_ID are reachable, read from the environment and never printed'

# -------------------------------------------------- retired-list validation --
need "$script" 'REQUIRED_PROVIDER = "telnyx"'
need "$script" 'ALLOWED_LANGUAGES = ("fa", "en")'
need "$script" 'NAME_PATTERN = re.compile'
need "$script" 'delnavazan_'
need "$script" 'MAX_RETIRED = 200'
need "$script" 'duplicates'
need "$script" 'still in the current manifest'
need "$script" 'missing a reason'
need "$script" 'filter[waba_id]'
need "$script" 'page[size]'
need "$script" 'total_pages'
need "$script" 'DELETE_PACING_SECONDS = 1'
need "$script" 'time.sleep(DELETE_PACING_SECONDS)'
need "$script" 'UNLISTED'
need "$script" 'never deletes it'
need "$script" 'if key in reviewed or key in current'
need "$script" 'current = {(entry["name"], entry["language"]) for entry in validated}'
need "$script" '"DELETE"'
need "$script" 'message_templates'
pass 'the retired list is validated offline against the current manifest before any network call'

# ------------------------------------------------- offline retired truth ----
python3 "$script" --manifest "$manifest" --retired "$retired" --mode validate-only >/dev/null \
  || fail 'the reviewed retired list does not pass the offline validation'
pass 'the reviewed retired list passes offline validation'

python3 - "$retired" "$manifest" <<'PY'
import json
import sys

retired_path, manifest_path = sys.argv[1], sys.argv[2]
retired = {entry["name"] for entry in json.load(open(retired_path, encoding="utf-8"))["retired"]}
manifest = {template["name"] for template in json.load(open(manifest_path, encoding="utf-8"))["templates"]}
replaced = {
    "delnavazan_enrolment_ready_v2_fa": "delnavazan_enrolment_ready_v4_fa",
    "delnavazan_renewal_term_lapsed_student_v2_fa": "delnavazan_renewal_term_lapsed_student_v4_fa",
}
for obsolete, current in replaced.items():
    if obsolete not in retired:
        raise SystemExit("the obsolete Marketing template %s must be listed for pruning" % obsolete)
    if current not in manifest:
        raise SystemExit("the replacement Utility template %s must be in the current manifest" % current)
# The owner accepted a Marketing provider row for this one service reminder, so the
# current follow-up template must stay in the manifest while the obsolete names are
# retired. The two marketing templates above still need a Utility replacement.
if "delnavazan_enrolment_followup_v3_fa" not in manifest:
    raise SystemExit("the current follow-up survey template must be in the manifest")
for obsolete in ("delnavazan_enrolment_followup_fa", "delnavazan_enrolment_followup_v2_fa"):
    if obsolete not in retired:
        raise SystemExit("the obsolete follow-up template %s must be listed for pruning" % obsolete)
PY
pass 'the two transactional Marketing replacements are current and every obsolete follow-up template is retired'

tmpdir="$(mktemp -d)"
trap 'rm -rf "$tmpdir"' EXIT
python3 - "$retired" "$manifest" "$tmpdir/bad.json" <<'PY'
import json
import sys

retired_path, manifest_path, target = sys.argv[1], sys.argv[2], sys.argv[3]
retired = json.load(open(retired_path, encoding="utf-8"))
manifest = json.load(open(manifest_path, encoding="utf-8"))
current = manifest["templates"][0]
bad = dict(retired)
bad["retired"] = [{"name": current["name"], "language": current["language"], "reason": "must be refused"}]
with open(target, "w", encoding="utf-8") as handle:
    json.dump(bad, handle, ensure_ascii=False)
PY
if python3 "$script" --manifest "$manifest" --retired "$tmpdir/bad.json" --mode validate-only >/dev/null 2>&1; then
  fail 'a retired entry naming a current manifest template must fail offline validation'
fi
pass 'a retired entry naming a current manifest template fails offline validation'

# ----------------------------------------- no create/update verb, delete only --
for target in "$workflow" "$script"; do
  forbid_w "$target" 'POST'
  forbid_w "$target" 'PUT'
  forbid_w "$target" 'PATCH'
  forbid "$target" '-X POST'
  forbid "$target" '-X PUT'
  forbid "$target" '-X PATCH'
done
forbid_re "$script" "method[[:space:]]*=[[:space:]]*[\"'](POST|PUT|PATCH)"
pass 'the workflow and worker can list and delete only; no create, update or send verb exists'

# ------------------------------------------------- no hardcoded credential ----
for target in "$workflow" "$script"; do
  forbid_re "$target" 'BEGIN (RSA|OPENSSH|EC) PRIVATE KEY'
  forbid_re "$target" 'AKIA[0-9A-Z]{16}'
  forbid_re "$target" '(sk_live_|whsec_|ghp_|github_pat_)'
  forbid_re "$target" 'Bearer[[:space:]]+[A-Za-z0-9]'
  forbid_re "$target" "(password|passwd|client[_-]?secret|api[_-]?key)[[:space:]]*[:=][[:space:]]*[\"']"
done
pass 'no hardcoded credential, private key or literal bearer token is reachable'

# ------------------------------------------------ documentation agreement ---
need "$pr_gate" 'bash -n deployment/notifications/whatsapp-template-prune-contract.sh'
need "$pr_gate" 'bash deployment/notifications/whatsapp-template-prune-contract.sh'
need "$agents" 'prune-whatsapp-templates.yml'
need "$agents" 'whatsapp-template-prune-contract.sh'
need "$agents" 'PRUNE_WA_TEMPLATES'
pass 'the PR gate and AGENTS.md describe this workflow and its limits'

printf 'PASS WhatsApp template-prune workflow contract\n'
