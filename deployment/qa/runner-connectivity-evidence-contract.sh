#!/usr/bin/env bash
# Offline contract and behavior checks for non-mutating runner connectivity evidence.
set -Eeuo pipefail
root="$(cd "$(dirname "$BASH_SOURCE")/../.." && pwd)"
script="$root/deployment/qa/runner-connectivity-evidence.py"
python_bin="$(command -v python3)"
fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }
[[ -f "$script" ]] || fail 'runner connectivity evidence script is missing'
"$python_bin" - "$script" <<'PY' || fail 'runner connectivity evidence script syntax invalid'
import pathlib,sys
compile(pathlib.Path(sys.argv[1]).read_text(), sys.argv[1], 'exec')
PY
for needle in 'RUNNER_CONNECTIVITY_EVIDENCE=' 'confirmed_pre_connect' 'ambiguous_transport_failure' 'GITHUB_RUN_ID' 'GITHUB_RUN_ATTEMPT' 'https://api.ipify.org' 'https://api64.ipify.org' '--connect-timeout' '--max-time' '--proto' '=https' 'socket.getaddrinfo' 'proxy_environment_present' 'limitations' 'dns_resolution_timeout' 'banner_prefix'; do
  grep -Fq -- "$needle" "$script" || fail "runner connectivity evidence missing $needle"
done
# Every production SSH workflow must invoke the non-mutating evidence step before configuring SSH.
"$python_bin" - "$root" <<'PY' || fail 'production workflow evidence wiring contract failed'
import pathlib,sys
root=pathlib.Path(sys.argv[1])
workflows=[
 'deactivate-production-maintenance','delete-test-student','deploy-production','diagnose-intro-preflight',
 'diagnose-post-intro-enrolment','diagnose-production-google-oauth','diagnose-production-release',
 'diagnose-production-static-serving','dispatch-production-calendar-projections','enr11-course-repair',
 'install-production-host-tooling','provision-production-legal-pages','provision-production-projection-worker',
 'provision-production-reschedule-actors','publish-articles','purge-production-test-data',
 'reconcile-duplicate-students','record-intro-continuation-override','recover-production-calendar-job',
 'recover-sms-provider-error-114','remove-introductory-enrolment','remove-stray-canonical-lessons',
 'retire-imported-enrolment','reverse-intro-no-show']
evidence='Collect runner connectivity evidence'
command='python3 deployment/qa/runner-connectivity-evidence.py --host cp119.hosting-cloud.net --port 22 || true'
configure_names=['Configure pinned production SSH access','Configure pinned production SSH','Configure SSH']
def job_blocks(text):
    blocks={}
    current=None
    buf=[]
    in_jobs=False
    for line in text.splitlines():
        if line.strip()=='jobs:' and line.startswith('jobs:'):
            in_jobs=True
            continue
        if not in_jobs:
            continue
        import re
        m=re.match(r'^  ([A-Za-z0-9_-]+):\s*$', line)
        if m:
            if current is not None:
                blocks[current]='\n'.join(buf)
            current=m.group(1)
            buf=[]
        elif current is not None:
            buf.append(line)
    if current is not None:
        blocks[current]='\n'.join(buf)
    return blocks

for name in workflows:
    text=(root/'.github/workflows'/f'{name}.yml').read_text()
    if name == 'deploy-production':
        blocks=job_blocks(text)
        if text.count(evidence) != 2: raise SystemExit(f'{name}: split SSH jobs must each carry one evidence step')
        for job in ('deploy','recover'):
            body=blocks.get(job)
            if body is None: raise SystemExit(f'{name}: missing split SSH job {job}')
            if body.count(evidence) != 1: raise SystemExit(f'{name}/{job}: missing or duplicate evidence step')
            if command not in body: raise SystemExit(f'{name}/{job}: evidence command invalid')
            evidence_at=body.index(f'- name: {evidence}')
            configure_at=[body.index(f'- name: {n}') for n in configure_names if f'- name: {n}' in body]
            if not configure_at: raise SystemExit(f'{name}/{job}: missing SSH configuration step')
            if evidence_at > min(configure_at): raise SystemExit(f'{name}/{job}: evidence step must run before SSH configuration')
        for job in ('source-gate','verify','finalize'):
            body=blocks.get(job, '')
            if evidence in body: raise SystemExit(f'{name}/{job}: non-SSH job must not carry connectivity evidence')
        continue
    if evidence not in text: raise SystemExit(f'{name}: missing evidence step')
    if command not in text: raise SystemExit(f'{name}: evidence command invalid')
    if text.count(evidence) != 1: raise SystemExit(f'{name}: evidence step not unique')
    evidence_at=text.index(f'- name: {evidence}')
    configure_at=[text.index(f'- name: {n}') for n in configure_names if f'- name: {n}' in text]
    if not configure_at: raise SystemExit(f'{name}: missing SSH configuration step')
    if evidence_at > min(configure_at): raise SystemExit(f'{name}: evidence step must run before SSH configuration')
print(f'production workflow evidence wiring: {len(workflows)} workflows PASS')
PY
# ORP-INFRA-007 runner policy (Phase 1 + Phase 2): validated offline by the helper,
# with negative self-tests on a temporary workflow copy proving violations are rejected.
[[ -f "$root/deployment/qa/runner-workflow-policy-check.py" ]] || fail 'runner workflow policy checker is missing'
"$python_bin" "$root/deployment/qa/runner-workflow-policy-check.py" "$root" || fail 'production workflow runner policy contract failed'
"$python_bin" - "$root" <<'PY_POLICY_SELF_TEST' || fail 'runner policy negative self-test failed'
import importlib.util, pathlib, shutil, sys, tempfile
root = pathlib.Path(sys.argv[1])
spec = importlib.util.spec_from_file_location('runner_workflow_policy', root / 'deployment/qa/runner-workflow-policy-check.py')
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)
with tempfile.TemporaryDirectory() as td:
    tmp = pathlib.Path(td)
    shutil.copytree(root / '.github/workflows', tmp / '.github/workflows')
    (tmp / 'deployment/qa').mkdir(parents=True)
    (tmp / 'deployment/qa/sms-provider-error-114-recovery.sh').write_text(
        'StrictHostKeyChecking=yes BatchMode=yes ConnectTimeout=20 ServerAliveInterval=15 ServerAliveCountMax=3\n'
    )
    def must_fail(workflow, old, new, needle):
        path = tmp / '.github/workflows' / f'{workflow}.yml'
        original = path.read_text()
        if old not in original:
            raise AssertionError(f'negative self-test setup missing marker in {workflow}')
        try:
            path.write_text(original.replace(old, new, 1))
            try:
                module.check(tmp)
            except SystemExit as error:
                if needle not in str(error):
                    raise AssertionError(f'negative self-test refused with unexpected error: {error}')
                return
            raise AssertionError(f'negative self-test expected rejection for {workflow}: {needle}')
        finally:
            path.write_text(original)
    must_fail('publish-articles', '    runs-on: ubuntu-24.04', '    runs-on: ubuntu-slim', 'not in the approved migration set')
    must_fail('deploy-production', '    runs-on: ubuntu-24.04', '    runs-on: ubuntu-slim', 'must run on ubuntu-24.04')
    must_fail('deploy-production', '    timeout-minutes: 14\n', '', 'timeout-minutes')
    must_fail('deploy-production', '      - name: Deploy exact current-main SHA\n', '      - name: Deploy exact current-main SHA\n        continue-on-error: true\n', 'must not continue after remote failure outside artifact upload')
    must_fail('deploy-production', "    if: always() && needs.deploy.result == 'success' && (needs.verify.result != 'success' || needs.verify.outputs.decision_outcome != 'success' || needs.verify.outputs.maintenance == 'yes')", "    if: always() && needs.deploy.result == 'success' && needs.verify.outputs.maintenance == 'yes'", 'missing recover split control')
    must_fail('deactivate-production-maintenance', '      - name: Verify ubuntu-slim runner tooling',
              '      - name: Loop step\n        shell: bash\n        run: |\n          for i in 1 2; do ssh host true; done\n\n      - name: Verify ubuntu-slim runner tooling',
              'loop/retry')
    must_fail('delete-test-student', '    timeout-minutes: 12\n', '', 'timeout-minutes')
    must_fail('delete-test-student', '          bash deployment/qa/diagnostic-source-lock.sh "$SOURCE_SHA" \\\n', '', 'source_sha files')
    must_fail('delete-test-student', '      - name: Verify ubuntu-slim runner tooling',
              '      - name: Leaked validation\n        shell: bash\n        run: |\n          bash deployment/qa/delete-test-student-contract.sh\n\n      - name: Verify ubuntu-slim runner tooling',
              'moved validation')
    must_fail('dispatch-production-calendar-projections',
              '          [[ "$(git rev-parse HEAD)" == "$COMMIT_SHA" ]] || { echo \'Checked out source must match the requested exact main SHA.\' >&2; exit 1; }\n',
              '', 'HEAD == COMMIT_SHA')
print('production workflow runner policy negative self-tests: 10 PASS')
PY_POLICY_SELF_TEST
tmp="$(mktemp -d)"
cleanup(){ [[ -n "${server_pid:-}" ]] && kill "$server_pid" 2>/dev/null || true; rm -rf "$tmp"; }
trap cleanup EXIT
[[ -f "$root/deployment/qa/diagnostic-source-lock.sh" ]] || fail 'diagnostic source lock helper is missing'
mkdir -p "$tmp/source-lock/deployment/qa"
(
  cd "$tmp/source-lock"
  git init -q
  git config user.email synthetic@dzn.invalid
  git config user.name Synthetic
  printf 'one\n' > deployment/qa/diag-fixture.sh
  git add deployment/qa/diag-fixture.sh
  git commit -qm one
  sha_one="$(git rev-parse HEAD)"
  printf 'two\n' > deployment/qa/diag-fixture.sh
  git commit -qam two
  sha_two="$(git rev-parse HEAD)"
  bash "$root/deployment/qa/diagnostic-source-lock.sh" "$sha_two" deployment/qa/diag-fixture.sh >/dev/null
  if bash "$root/deployment/qa/diagnostic-source-lock.sh" "$sha_one" deployment/qa/diag-fixture.sh >/dev/null 2>&1; then
    echo 'mismatched source file was accepted' >&2; exit 1
  fi
  if bash "$root/deployment/qa/diagnostic-source-lock.sh" "$sha_one" deployment/qa/missing-fixture.sh >/dev/null 2>&1; then
    echo 'missing source file was accepted' >&2; exit 1
  fi
) || fail 'diagnostic source lock mismatch/missing test failed'
mkdir -p "$tmp/bin" "$tmp/empty"
cat > "$tmp/bin/curl" <<'STUB'
#!/usr/bin/env bash
mode="${DZN_TEST_CURL_MODE:-ok}"
if [[ "$mode" == fail ]]; then echo 'SECRET-DO-NOT-UPLOAD curl failure' >&2; exit 7; fi
if [[ "$mode" == invalid ]]; then printf 'not-an-ip\n'; exit 0; fi
if [[ "$mode" == wrongfamily ]]; then if [[ "${1:-}" == -6 ]]; then printf '203.0.113.10\n'; else printf '203.0.113.11\n'; fi; exit 0; fi
if [[ "${1:-}" == -6 ]]; then printf '%s\n' "${DZN_TEST_V6:-2001:db8::10}"; else printf '%s\n' "${DZN_TEST_V4:-203.0.113.10}"; fi
STUB
chmod 700 "$tmp/bin/curl"
"$python_bin" - "$tmp/port" <<'PY' >"$tmp/server.log" 2>&1 &
import socket,sys
s=socket.socket(); s.setsockopt(socket.SOL_SOCKET,socket.SO_REUSEADDR,1); s.bind(('127.0.0.1',0)); s.listen(5)
open(sys.argv[1],'w').write(str(s.getsockname()[1]))
for index in range(4):
    c,_=s.accept()
    if index == 0:
        c.sendall(b'SSH-2.0-SyntheticTest\r\n')
    elif index == 1:
        c.close(); continue
    elif index == 2:
        c.sendall(b'NOT-SSH-BANNER\r\n')
    else:
        c.sendall(b'SSH-1.99-SyntheticLegacy\r\n')
    c.close()
s.close()
PY
server_pid=$!
for _ in $(seq 1 50); do [[ -s "$tmp/port" ]] && break; sleep 0.1; done
port="$(cat "$tmp/port" 2>/dev/null || true)"
[[ "$port" =~ ^[0-9]+$ ]] || fail 'synthetic SSH listener did not start'
run_evidence(){
  PATH="$tmp/bin:$PATH" GITHUB_RUN_ID=99123 GITHUB_RUN_ATTEMPT=2 GITHUB_WORKFLOW='Synthetic workflow' GITHUB_JOB='synthetic_job' GITHUB_SHA="$(printf 'a%.0s' {1..40})" DZN_SECRET_CANARY='SECRET-DO-NOT-UPLOAD' \
    "$python_bin" "$script" --host 127.0.0.1 --port "$port" --output "$tmp/evidence.json"
}
out="$("run_evidence")" || fail 'evidence step must exit zero for a successful probe'
printf '%s' "$out" | grep -Fq 'RUNNER_CONNECTIVITY_EVIDENCE=' || fail 'evidence line prefix missing'
if printf '%s' "$out" | grep -Fq 'SyntheticTest' || printf '%s' "$out" | grep -Fq 'SSH-2.0-'; then fail 'evidence leaked raw SSH banner'; fi
if printf '%s' "$out" | grep -Fq 'SECRET-DO-NOT-UPLOAD'; then fail 'evidence leaked unrelated secret'; fi
"$python_bin" - "$out" "$tmp/evidence.json" "$port" <<'PY' || fail 'success evidence payload assertions failed'
import json,sys,pathlib
raw=sys.argv[1].strip(); line=[x for x in raw.splitlines() if x.startswith('RUNNER_CONNECTIVITY_EVIDENCE=')]
assert len(line)==1, raw
data=json.loads(line[0].split('=',1)[1])
assert data['schema']=='runner_connectivity_evidence_v1'
assert data['run_id']=='99123' and data['run_attempt']=='2'
assert data['target_host']=='127.0.0.1' and data['target_port']==int(sys.argv[3])
assert data['public_ip']['ipv4']['address']=='203.0.113.10' and data['public_ip']['ipv6']['address']=='2001:db8::10'
assert data['dns']['status']=='ok'
assert data['probe']['outcome']=='ok_ssh2_banner' and data['probe']['transport_class']=='ok'
assert isinstance(data['probe']['duration_ms'],int) and data['probe']['started_at_utc'].endswith('Z')
assert data['dns']['addresses'][0]['address']=='127.0.0.1'
assert json.loads(pathlib.Path(sys.argv[2]).read_text())['probe']['transport_class']=='ok'
PY
# Ambiguous: TCP connected then closed before banner.
out2="$("run_evidence")" || fail 'ambiguous probe must still exit zero'
"$python_bin" - "$out2" <<'PY' || fail 'ambiguous evidence assertions failed'
import json,sys
data=json.loads([x for x in sys.argv[1].splitlines() if x.startswith('RUNNER_CONNECTIVITY_EVIDENCE=')][0].split('=',1)[1])
assert data['probe']['outcome']=='connection_closed_before_banner' and data['probe']['transport_class']=='ambiguous_transport_failure'
PY
# Unexpected non-SSH banner is also ambiguous.
out3="$("run_evidence")" || fail 'unexpected banner probe must still exit zero'
"$python_bin" - "$out3" <<'PY' || fail 'unexpected banner evidence assertions failed'
import json,sys
data=json.loads([x for x in sys.argv[1].splitlines() if x.startswith('RUNNER_CONNECTIVITY_EVIDENCE=')][0].split('=',1)[1])
assert data['probe']['outcome']=='unexpected_banner' and data['probe']['transport_class']=='ambiguous_transport_failure'
PY
# Legacy SSH banner is accepted as an SSH transport without emitting its text.
out4="$("run_evidence")" || fail 'legacy SSH banner probe must still exit zero'
"$python_bin" - "$out4" <<'PY' || fail 'legacy SSH banner assertions failed'
import json,sys
data=json.loads([x for x in sys.argv[1].splitlines() if x.startswith('RUNNER_CONNECTIVITY_EVIDENCE=')][0].split('=',1)[1])
assert data['probe']['outcome']=='ok_ssh_banner' and data['probe']['transport_class']=='ok' and data['probe']['banner_prefix']=='ssh_other'
assert 'SyntheticLegacy' not in sys.argv[1]
PY
# Discovery failure plus pre-connect probe failure must not block and must not leak.
"$python_bin" -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1]); s.close()' >"$tmp/closed_port"
closed_port="$(cat "$tmp/closed_port")"
out5="$(PATH="$tmp/bin:$PATH" DZN_TEST_CURL_MODE=fail GITHUB_RUN_ID=7 GITHUB_RUN_ATTEMPT=1 "$python_bin" "$script" --host 127.0.0.1 --port "$closed_port")" || fail 'discovery/probe failure must exit zero'
printf '%s' "$out5" | grep -Fq 'SECRET-DO-NOT-UPLOAD' && fail 'curl stderr leaked into evidence'
"$python_bin" - "$out5" <<'PY' || fail 'failure evidence assertions failed'
import json,sys
data=json.loads([x for x in sys.argv[1].splitlines() if x.startswith('RUNNER_CONNECTIVITY_EVIDENCE=')][0].split('=',1)[1])
assert data['public_ip']['ipv4']['available'] is False and data['public_ip']['ipv4']['error']=='discovery_request_failed'
assert data['probe']['transport_class']=='confirmed_pre_connect'
PY
# Invalid and wrong-family public IP responses must be rejected safely.
out6="$(PATH="$tmp/bin:$PATH" DZN_TEST_CURL_MODE=invalid GITHUB_RUN_ID=8 GITHUB_RUN_ATTEMPT=1 "$python_bin" "$script" --host 127.0.0.1 --port "$closed_port")" || fail 'invalid IP response must not block'
"$python_bin" - "$out6" <<'PY' || fail 'invalid IP response assertions failed'
import json,sys
data=json.loads([x for x in sys.argv[1].splitlines() if x.startswith('RUNNER_CONNECTIVITY_EVIDENCE=')][0].split('=',1)[1])
assert data['public_ip']['ipv4']['available'] is False and data['public_ip']['ipv4']['error']=='invalid_ip_response'
PY
out7="$(PATH="$tmp/bin:$PATH" DZN_TEST_CURL_MODE=wrongfamily GITHUB_RUN_ID=8 GITHUB_RUN_ATTEMPT=1 "$python_bin" "$script" --host 127.0.0.1 --port "$closed_port")" || fail 'wrong-family IP response must not block'
"$python_bin" - "$out7" <<'PY' || fail 'wrong-family IP response assertions failed'
import json,sys
data=json.loads([x for x in sys.argv[1].splitlines() if x.startswith('RUNNER_CONNECTIVITY_EVIDENCE=')][0].split('=',1)[1])
assert data['public_ip']['ipv4']['available'] is True and data['public_ip']['ipv6']['available'] is False and data['public_ip']['ipv6']['error']=='ip_family_mismatch'
PY
# Missing curl must be unavailable, not fatal.
out8="$(PATH="$tmp/empty" GITHUB_RUN_ID=9 GITHUB_RUN_ATTEMPT=1 "$python_bin" "$script" --host 127.0.0.1 --port "$closed_port")" || fail 'missing curl must not block evidence step'
printf '%s' "$out8" | grep -Fq '"error":"curl_unavailable"' || fail 'missing curl not classified'
# Bounded DNS failure classification when resolution produces no addresses.
"$python_bin" - "$script" <<'PY' || fail 'DNS failure classification assertion failed'
import importlib.util,sys
spec=importlib.util.spec_from_file_location('runner_connectivity_evidence', sys.argv[1])
module=importlib.util.module_from_spec(spec); spec.loader.exec_module(module)
result=module.probe_target('203.0.113.1',22,{'status':'failed','error':'dns_resolution_failed','addresses':[]})
assert result['outcome']=='dns_failure' and result['transport_class']=='confirmed_pre_connect'
PY
echo 'runner connectivity evidence contract: PASS'
