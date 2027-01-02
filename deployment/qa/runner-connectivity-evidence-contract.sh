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
for name in workflows:
    text=(root/'.github/workflows'/f'{name}.yml').read_text()
    if evidence not in text: raise SystemExit(f'{name}: missing evidence step')
    if command not in text: raise SystemExit(f'{name}: evidence command invalid')
    if text.count(evidence) != 1: raise SystemExit(f'{name}: evidence step not unique')
    evidence_at=text.index(f'- name: {evidence}')
    configure_at=[text.index(f'- name: {n}') for n in configure_names if f'- name: {n}' in text]
    if not configure_at: raise SystemExit(f'{name}: missing SSH configuration step')
    if evidence_at > min(configure_at): raise SystemExit(f'{name}: evidence step must run before SSH configuration')
print(f'production workflow evidence wiring: {len(workflows)} workflows PASS')
PY
# ORP-INFRA-007 runner policy: only the read-only diagnostic SSH jobs may run on the
# unprivileged ubuntu-slim pool; PHP-dependent offline contracts run in a bounded
# ubuntu-24.04 validation job while the slim job keeps exact revision and read-only controls.
"$python_bin" - "$root" <<'PY' || fail 'production workflow runner policy contract failed'
import pathlib,re,sys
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
diagnostics=['diagnose-intro-preflight','diagnose-post-intro-enrolment','diagnose-production-google-oauth','diagnose-production-release','diagnose-production-static-serving']
php_contracts={
 'diagnose-intro-preflight':'intro-preflight-diagnostic-contract.sh',
 'diagnose-post-intro-enrolment':'diagnose-post-intro-enrolment-contract.sh',
 'diagnose-production-release':'production-release-diagnostic-contract.sh',
}
source_file_locks={
 'diagnose-intro-preflight':['deployment/qa/intro-preflight-diagnostic.sh','deployment/qa/diagnose-intro-preflight.php','deployment/qa/runner-connectivity-evidence.py'],
 'diagnose-post-intro-enrolment':['deployment/qa/diagnose-post-intro-enrolment.sh','deployment/qa/diagnose-post-intro-enrolment.php','deployment/qa/runner-connectivity-evidence.py'],
 'diagnose-production-release':[],
}
def job_blocks(text):
    lines=text.splitlines(); jobs={}; in_jobs=False; current=None; buf=[]
    for line in lines:
        if line.strip()=='jobs:' and line.startswith('jobs:'):
            in_jobs=True; continue
        if not in_jobs: continue
        m=re.match(r'^  ([A-Za-z0-9_-]+):\s*$',line)
        if m:
            if current is not None: jobs[current]='\n'.join(buf)
            current=m.group(1); buf=[]
        elif current is not None:
            buf.append(line)
    if current is not None: jobs[current]='\n'.join(buf)
    return jobs
all_slim=[]
for name in workflows:
    text=(root/'.github/workflows'/f'{name}.yml').read_text()
    jobs=job_blocks(text)
    if not jobs: raise SystemExit(f'{name}: no jobs parsed')
    for job,body in jobs.items():
        m=re.search(r'^    runs-on:\s*(\S+)\s*$',body,re.M)
        if not m: raise SystemExit(f'{name}/{job}: missing runs-on')
        label=m.group(1)
        if label not in ('ubuntu-24.04','ubuntu-slim'): raise SystemExit(f'{name}/{job}: unexpected runner label {label}')
        if label=='ubuntu-slim':
            all_slim.append(f'{name}/{job}')
            if name not in diagnostics or job!='diagnose': raise SystemExit(f'{name}/{job}: ubuntu-slim is allowed only for read-only diagnostics in this phase')
            for needle in ('environment: production','Verify ubuntu-slim diagnostic tooling','Collect runner connectivity evidence','StrictHostKeyChecking yes','BatchMode yes','ConnectTimeout 20','ServerAliveInterval 15','ServerAliveCountMax 3','persist-credentials: false','refs/heads/main','bash -n deployment/qa/','actions/upload-artifact@v4','for tool in bash git python3 jq curl ssh ssh-keygen install tar base64 grep sed awk tail mktemp tr tee cat rm sleep; do'):
                if needle not in body: raise SystemExit(f'{name}/{job}: slim diagnostic missing control {needle}')
            if 'git rev-parse HEAD' not in body and 'git merge-base --is-ancestor' not in body:
                raise SystemExit(f'{name}/{job}: slim diagnostic missing exact-revision validation')
            if re.search(r'^\s+confirm:',text,re.M) or re.search(r'ATTESTATION_TOKEN|DZN_MUTATION_ATTESTATION|PURGE_ATTESTATION',text):
                raise SystemExit(f'{name}: read-only diagnostic must not carry confirm or attestation token')
            tm=re.search(r'^    timeout-minutes:\s*(\d+)\s*$',body,re.M)
            if not tm or int(tm.group(1))>15: raise SystemExit(f'{name}/{job}: ubuntu-slim job needs timeout-minutes <= 15')
            if re.search(r'(^|\s)(docker|sudo|podman|apt-get)\s',body): raise SystemExit(f'{name}/{job}: slim diagnostic must not use privileged or container tooling')
    if name in diagnostics:
        if 'runs-on: ubuntu-slim' not in text: raise SystemExit(f'{name}: read-only diagnostic SSH job must run on ubuntu-slim')
        candidates=[n for n in ('Configure pinned production SSH access','Configure pinned production SSH','Configure SSH') if f'- name: {n}' in text]
        if not candidates: raise SystemExit(f'{name}: missing SSH configuration step')
        if text.count('- name: Collect runner connectivity evidence')!=1: raise SystemExit(f'{name}: connectivity evidence step must be unique')
        if text.index('- name: Collect runner connectivity evidence') > min(text.index(f'- name: {n}') for n in candidates):
            raise SystemExit(f'{name}: connectivity evidence must precede SSH configuration')
        if 'bash -n deployment/qa/' not in text and 'bash deployment/qa/' not in text: raise SystemExit(f'{name}: missing diagnostic validation')
    contract=php_contracts.get(name)
    if contract:
        if 'validate' not in jobs: raise SystemExit(f'{name}: PHP-dependent diagnostic needs an ubuntu-24.04 validate job')
        v=jobs['validate']; d=jobs['diagnose']
        if not re.search(r'^    runs-on:\s*ubuntu-24\.04\s*$',v,re.M): raise SystemExit(f'{name}: validate job must stay on ubuntu-24.04')
        if contract not in v: raise SystemExit(f'{name}: validate job must run existing offline contract {contract}')
        vtm=re.search(r'^    timeout-minutes:\s*(\d+)\s*$',v,re.M)
        if not vtm or int(vtm.group(1))>15: raise SystemExit(f'{name}: validate job needs bounded timeout-minutes <= 15')
        for needle in ('refs/heads/main','persist-credentials: false','actions/checkout@v5'):
            if needle not in v: raise SystemExit(f'{name}: validate job missing control {needle}')
        if 'ref: ${{ github.sha }}' not in v and 'ref: main' not in v:
            raise SystemExit(f'{name}: validate job must check out trusted dispatched main')
        if re.search(r'ref:\s*\$\{\{\s*inputs\.',v):
            raise SystemExit(f'{name}: validate job must not check out an input ref')
        if 'git merge-base --is-ancestor' not in v and 'git rev-parse HEAD' not in v:
            raise SystemExit(f'{name}: validate job missing exact-revision validation')
        if source_file_locks[name]:
            if 'bash deployment/qa/diagnostic-source-lock.sh "$SOURCE_SHA"' not in v:
                raise SystemExit(f'{name}: validate job must require executed source_sha files to match trusted main via diagnostic-source-lock.sh')
            for path in source_file_locks[name]:
                if path not in v: raise SystemExit(f'{name}: source file equality check missing {path}')
        if 'needs: validate' not in d: raise SystemExit(f'{name}: slim diagnose job must depend on validate')
        if contract in d: raise SystemExit(f'{name}: PHP-dependent contract must not run on the slim job')
    elif name in diagnostics:
        if 'validate' in jobs: raise SystemExit(f'{name}: tooling-compatible diagnostic does not need a separate validate job')
if sorted(all_slim)!=sorted(f'{name}/diagnose' for name in diagnostics):
    raise SystemExit(f'unexpected ubuntu-slim job set: {sorted(all_slim)}')
print(f'production workflow runner policy: {len(diagnostics)} read-only diagnostics on ubuntu-slim PASS')
PY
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
