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
default_tooling='for tool in bash git python3 jq curl ssh ssh-keygen install tar base64 grep sed awk tail mktemp tr tee cat rm sleep; do'
install_tooling='for tool in bash git python3 jq ssh ssh-keygen install tar base64 grep sed awk tail mktemp tr tee cat rm sleep; do'
mutating_slim={
 'deactivate-production-maintenance':'restore',
 'delete-test-student':'delete-student',
 'dispatch-production-calendar-projections':'dispatch',
 'enr11-course-repair':'repair',
 'install-production-host-tooling':'install',
 'provision-production-legal-pages':'provision',
 'provision-production-projection-worker':'provision',
 'provision-production-reschedule-actors':'provision',
 'purge-production-test-data':'purge',
 'reconcile-duplicate-students':'reconcile-students',
 'record-intro-continuation-override':'override-preparation',
 'recover-production-calendar-job':'recover',
 'recover-sms-provider-error-114':'sms-provider-error-114',
 'remove-introductory-enrolment':'remove-introductory-enrolment',
 'remove-stray-canonical-lessons':'remove-stray-lessons',
 'retire-imported-enrolment':'retire-enrolment',
 'reverse-intro-no-show':'reverse-no-show',
}
mutating_validate={
 'delete-test-student':{'contracts':['delete-test-student-contract.sh'],'locks':['deployment/qa/delete-test-student.sh','deployment/qa/delete-test-student.php','deployment/qa/purge-test-data-tables.php','deployment/qa/runner-connectivity-evidence.py']},
 'dispatch-production-calendar-projections':{'contracts':['production-calendar-projection-dispatch-contract.sh'],'locks':[]},
 'enr11-course-repair':{'contracts':['enr11-repair-contract.sh'],'locks':['deployment/qa/enr11-repair.sh','deployment/qa/enr11-repair.php','deployment/qa/runner-connectivity-evidence.py']},
 'provision-production-legal-pages':{'contracts':['provision-production-legal-pages-contract.sh'],'locks':[]},
 'provision-production-projection-worker':{'contracts':['provision-production-projection-worker-contract.sh'],'locks':[]},
 'provision-production-reschedule-actors':{'contracts':['provision-production-reschedule-actors-contract.sh','provision-production-reschedule-actors-unit.php','production-mutation-guard-unit.sh'],'locks':[]},
 'purge-production-test-data':{'contracts':['purge-production-test-data-contract.sh','purge-test-data-contract.sh'],'locks':['deployment/qa/purge-test-data.sh','deployment/qa/purge-test-data.php','deployment/qa/purge-test-data-tables.php','deployment/qa/runner-connectivity-evidence.py']},
 'record-intro-continuation-override':{'contracts':['record-intro-continuation-override-contract.sh'],'locks':['deployment/qa/record-intro-continuation-override.sh','deployment/qa/record-intro-continuation-override.php','deployment/qa/runner-connectivity-evidence.py']},
 'recover-production-calendar-job':{'contracts':['production-calendar-job-recovery-contract.sh'],'locks':[]},
 'recover-sms-provider-error-114':{'contracts':['sms-provider-error-114-recovery-contract.sh'],'locks':['deployment/qa/sms-provider-error-114-recovery.sh','deployment/qa/sms-provider-error-114-recovery.php','deployment/qa/production-mutation-guard.sh','deployment/qa/runner-connectivity-evidence.py']},
 'remove-introductory-enrolment':{'contracts':['remove-introductory-enrolment-contract.sh'],'locks':['deployment/qa/remove-introductory-enrolment.sh','deployment/qa/remove-introductory-enrolment.php','deployment/qa/purge-test-data-tables.php','deployment/qa/runner-connectivity-evidence.py']},
 'remove-stray-canonical-lessons':{'contracts':['remove-stray-canonical-lessons-contract.sh'],'locks':['deployment/qa/remove-stray-canonical-lessons.sh','deployment/qa/remove-stray-canonical-lessons.php','deployment/qa/runner-connectivity-evidence.py']},
 'retire-imported-enrolment':{'contracts':['retire-imported-enrolment-contract.sh'],'locks':['deployment/qa/retire-imported-enrolment.sh','deployment/qa/retire-imported-enrolment.php','deployment/qa/purge-test-data-tables.php','deployment/qa/runner-connectivity-evidence.py']},
 'reverse-intro-no-show':{'contracts':['reverse-intro-no-show-contract.sh'],'locks':['deployment/qa/reverse-intro-no-show.sh','deployment/qa/reverse-intro-no-show.php','deployment/qa/runner-connectivity-evidence.py']},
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
def require(ok,message):
    if not ok: raise SystemExit(message)
def check_validate_job(name,jobs,contracts,locks,require_exact=False,label='validate'):
    require(label in jobs,f'{name}: missing {label} job')
    v=jobs[label]
    require(re.search(r'^    runs-on:\s*ubuntu-24\.04\s*$',v,re.M) is not None,f'{name}: {label} job must stay on ubuntu-24.04')
    vtm=re.search(r'^    timeout-minutes:\s*(\d+)\s*$',v,re.M)
    require(vtm is not None and int(vtm.group(1))<=15,f'{name}: {label} job needs bounded timeout-minutes <= 15')
    for needle in ('refs/heads/main','persist-credentials: false','actions/checkout@v5'):
        require(needle in v,f'{name}: {label} job missing control {needle}')
    require('ref: ${{ github.sha }}' in v or 'ref: main' in v,f'{name}: {label} job must check out trusted dispatched main')
    require(re.search(r'ref:\s*\$\{\{\s*inputs\.',v) is None,f'{name}: {label} job must not check out an input ref')
    for contract in contracts:
        require(contract in v,f'{name}: {label} job missing offline validation {contract}')
    if locks:
        require('bash deployment/qa/diagnostic-source-lock.sh "$SOURCE_SHA"' in v,f'{name}: {label} job must lock executed source_sha files to trusted main')
        for path in locks:
            require(path in v,f'{name}: {label} source lock missing {path}')
    if require_exact:
        require('git merge-base --is-ancestor' in v or 'git rev-parse HEAD' in v,f'{name}: {label} job missing exact-revision validation')
all_slim_jobs=[]
for name in workflows:
    text=(root/'.github/workflows'/f'{name}.yml').read_text()
    jobs=job_blocks(text)
    require(bool(jobs),f'{name}: no jobs parsed')
    for job,body in jobs.items():
        m=re.search(r'^    runs-on:\s*(\S+)\s*$',body,re.M)
        require(m is not None,f'{name}/{job}: missing runs-on')
        label=m.group(1)
        require(label in ('ubuntu-24.04','ubuntu-slim'),f'{name}/{job}: unexpected runner label {label}')
        if label=='ubuntu-slim':
            all_slim_jobs.append(f'{name}/{job}')
            if name in diagnostics and job=='diagnose':
                for needle in ('environment: production','Verify ubuntu-slim diagnostic tooling','Collect runner connectivity evidence','StrictHostKeyChecking yes','BatchMode yes','ConnectTimeout 20','ServerAliveInterval 15','ServerAliveCountMax 3','persist-credentials: false','refs/heads/main','bash -n deployment/qa/','actions/upload-artifact@v4',default_tooling):
                    require(needle in body,f'{name}/{job}: slim diagnostic missing control {needle}')
                require('git rev-parse HEAD' in body or 'git merge-base --is-ancestor' in body,f'{name}/{job}: slim diagnostic missing exact-revision validation')
                require(re.search(r'^\s+confirm:',text,re.M) is None and re.search(r'ATTESTATION_TOKEN|DZN_MUTATION_ATTESTATION|PURGE_ATTESTATION',text) is None,f'{name}: read-only diagnostic must not carry confirm or attestation token')
                tm=re.search(r'^    timeout-minutes:\s*(\d+)\s*$',body,re.M)
                require(tm is not None and int(tm.group(1))<=15,f'{name}/{job}: ubuntu-slim job needs timeout-minutes <= 15')
                require(re.search(r'(^|\s)(docker|sudo|podman|apt-get)\s',body) is None,f'{name}/{job}: slim diagnostic must not use privileged or container tooling')
            elif mutating_slim.get(name)==job:
                tooling=install_tooling if name=='install-production-host-tooling' else default_tooling
                ssh_controls=() if name=='recover-sms-provider-error-114' else ('StrictHostKeyChecking yes','BatchMode yes','ConnectTimeout 20','ServerAliveInterval 15','ServerAliveCountMax 3')
                for needle in ('environment: production','Verify ubuntu-slim runner tooling','Collect runner connectivity evidence','persist-credentials: false','refs/heads/main',tooling)+ssh_controls:
                    require(needle in body,f'{name}/{job}: slim mutating job missing control {needle}')
                if name=='recover-sms-provider-error-114':
                    sms_script=(root/'deployment/qa/sms-provider-error-114-recovery.sh').read_text()
                    for setting in ('StrictHostKeyChecking=yes','BatchMode=yes','ConnectTimeout=20','ServerAliveInterval=15','ServerAliveCountMax=3'):
                        require(setting in sms_script,f'{name}: recovery wrapper missing SSH control {setting}')
                require('git rev-parse HEAD' in body or 'git rev-parse origin/main' in body or 'git merge-base --is-ancestor' in body,f'{name}/{job}: slim mutating job missing exact-revision validation')
                tm=re.search(r'^    timeout-minutes:\s*(\d+)\s*$',body,re.M)
                require(tm is not None and int(tm.group(1))<=15,f'{name}/{job}: ubuntu-slim job needs timeout-minutes <= 15')
                require(re.search(r'(^|\s)(docker|sudo|podman|apt-get)\s',body) is None,f'{name}/{job}: slim mutating job must not use privileged or container tooling')
                require(re.search(r'^\s*php(\s|$)',body,re.M) is None,f'{name}/{job}: slim mutating job must not invoke local PHP')
                exec_lines=[l for l in body.splitlines() if not l.strip().startswith('#')]
                require(not any(re.search(r'\b(?:for\s+attempt|while\s+.*attempt|retry)\b',l,re.I) for l in exec_lines),f'{name}/{job}: slim mutating job must not introduce automatic remote retry (ambiguous remote execution handling)')
                if name in mutating_validate:
                    require('needs: validate' in body,f'{name}/{job}: slim job must depend on validate')
                    contract_slim=mutating_validate[name]['contracts'][0] if name!='provision-production-reschedule-actors' else 'provision-production-reschedule-actors-contract.sh'
                    require(contract_slim not in body,f'{name}/{job}: PHP-dependent contract must not run on slim job')
                elif name=='install-production-host-tooling':
                    require('needs: verify' in body,f'{name}/{job}: install job must depend on verify')
            else:
                raise SystemExit(f'{name}/{job}: ubuntu-slim job is not in the approved migration set')
    if name in diagnostics:
        require('runs-on: ubuntu-slim' in text,f'{name}: read-only diagnostic SSH job must run on ubuntu-slim')
        candidates=[n for n in ('Configure pinned production SSH access','Configure pinned production SSH','Configure SSH') if f'- name: {n}' in text]
        require(bool(candidates),f'{name}: missing SSH configuration step')
        require(text.count('- name: Collect runner connectivity evidence')==1,f'{name}: connectivity evidence step must be unique')
        require(text.index('- name: Collect runner connectivity evidence')<=min(text.index(f'- name: {n}') for n in candidates),f'{name}: connectivity evidence must precede SSH configuration')
        require('bash -n deployment/qa/' in text or 'bash deployment/qa/' in text,f'{name}: missing diagnostic validation')
    contract=php_contracts.get(name)
    if contract:
        check_validate_job(name,jobs,[contract],source_file_locks[name],require_exact=True)
        require('needs: validate' in jobs['diagnose'],f'{name}: slim diagnose job must depend on validate')
        require(contract not in jobs['diagnose'],f'{name}: PHP-dependent contract must not run on the slim job')
    elif name in diagnostics:
        require('validate' not in jobs,f'{name}: tooling-compatible diagnostic does not need a separate validate job')
    if name in mutating_validate:
        cfg=mutating_validate[name]
        check_validate_job(name,jobs,cfg['contracts'],cfg['locks'])
        if name=='provision-production-reschedule-actors':
            require('php deployment/qa/provision-production-reschedule-actors-unit.php' in jobs['validate'],f'{name}: validate job missing PHP unit proof')
    if name=='install-production-host-tooling':
        check_validate_job(name,jobs,['install-host-tooling-contract.sh','backup-rollback-contract.sh'],[],label='verify')
    require(name not in ('deploy-production','publish-articles') or 'runs-on: ubuntu-slim' not in text,f'{name}: held workflow must remain on ubuntu-24.04')
    if name in ('deactivate-production-maintenance','reconcile-duplicate-students'):
        require('validate' not in jobs,f'{name}: PHP-free single-job migration does not need a separate validate job')
expected_slim=sorted([f'{name}/diagnose' for name in diagnostics]+[f'{name}/{job}' for name,job in mutating_slim.items()])
require(sorted(all_slim_jobs)==expected_slim,f'unexpected ubuntu-slim job set: {sorted(all_slim_jobs)}')
all_workflow_slim=[]
for wf in sorted((root/'.github/workflows').glob('*.yml')):
    for job,body in job_blocks(wf.read_text()).items():
        m=re.search(r'^    runs-on:\s*(\S+)\s*$',body,re.M)
        if m and m.group(1)=='ubuntu-slim': all_workflow_slim.append(f'{wf.stem}/{job}')
require(sorted(all_workflow_slim)==expected_slim,f'ubuntu-slim jobs outside approved list: {sorted(all_workflow_slim)}')
print(f'production workflow runner policy: {len(diagnostics)} read-only diagnostics + {len(mutating_slim)} compatible production jobs on ubuntu-slim PASS')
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
