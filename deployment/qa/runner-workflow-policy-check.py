#!/usr/bin/env python3
"""Offline runner-policy check for ORP-INFRA-007 Phase 1 + Phase 2.

Validates the approved ubuntu-slim job set, bounded timeouts, validation/source-lock
separation for PHP-dependent workflows, preserved SSH/connectivity/production controls,
absence of local PHP/privileged tooling/blind remote retries in slim mutating jobs,
deploy-production split slim jobs, and that publish-articles remains on ubuntu-24.04.
"""
from pathlib import Path
import re
import sys

WORKFLOWS = [
    'deactivate-production-maintenance', 'delete-test-student', 'deploy-production',
    'diagnose-intro-preflight', 'diagnose-post-intro-enrolment',
    'diagnose-production-google-oauth', 'diagnose-production-release',
    'diagnose-production-static-serving', 'dispatch-production-calendar-projections',
    'enr11-course-repair', 'install-production-host-tooling',
    'provision-production-legal-pages', 'provision-production-projection-worker',
    'provision-production-reschedule-actors', 'publish-articles',
    'purge-production-test-data', 'reconcile-duplicate-students',
    'record-intro-continuation-override', 'recover-production-calendar-job',
    'recover-sms-provider-error-114', 'remove-introductory-enrolment',
    'remove-stray-canonical-lessons', 'retire-imported-enrolment', 'reverse-intro-no-show',
]
DIAGNOSTICS = [
    'diagnose-intro-preflight', 'diagnose-post-intro-enrolment',
    'diagnose-production-google-oauth', 'diagnose-production-release',
    'diagnose-production-static-serving',
]
PHP_CONTRACTS = {
    'diagnose-intro-preflight': 'intro-preflight-diagnostic-contract.sh',
    'diagnose-post-intro-enrolment': 'diagnose-post-intro-enrolment-contract.sh',
    'diagnose-production-release': 'production-release-diagnostic-contract.sh',
}
SOURCE_FILE_LOCKS = {
    'diagnose-intro-preflight': [
        'deployment/qa/intro-preflight-diagnostic.sh',
        'deployment/qa/diagnose-intro-preflight.php',
        'deployment/qa/runner-connectivity-evidence.py',
    ],
    'diagnose-post-intro-enrolment': [
        'deployment/qa/diagnose-post-intro-enrolment.sh',
        'deployment/qa/diagnose-post-intro-enrolment.php',
        'deployment/qa/runner-connectivity-evidence.py',
    ],
    'diagnose-production-release': [],
}
DEFAULT_TOOLING = (
    'for tool in bash git python3 jq curl ssh ssh-keygen install tar base64 grep sed awk '
    'tail mktemp tr tee cat rm sleep wc date cut head; do'
)
INSTALL_TOOLING = (
    'for tool in bash git python3 jq ssh ssh-keygen install tar base64 grep sed awk '
    'tail mktemp tr tee cat rm sleep wc date cut head; do'
)
DEPLOY_SPLIT_SLIM_JOBS = {
    'deploy-production': ('source-gate', 'deploy', 'verify', 'recover', 'finalize'),
}
DEPLOY_SPLIT_SLIM = {'deploy-production': {'deploy', 'recover'}}
MUTATING_SLIM = {
    'deactivate-production-maintenance': 'restore',
    'delete-test-student': 'delete-student',
    'dispatch-production-calendar-projections': 'dispatch',
    'enr11-course-repair': 'repair',
    'install-production-host-tooling': 'install',
    'provision-production-legal-pages': 'provision',
    'provision-production-projection-worker': 'provision',
    'provision-production-reschedule-actors': 'provision',
    'purge-production-test-data': 'purge',
    'reconcile-duplicate-students': 'reconcile-students',
    'record-intro-continuation-override': 'override-preparation',
    'recover-production-calendar-job': 'recover',
    'recover-sms-provider-error-114': 'sms-provider-error-114',
    'remove-introductory-enrolment': 'remove-introductory-enrolment',
    'remove-stray-canonical-lessons': 'remove-stray-lessons',
    'retire-imported-enrolment': 'retire-enrolment',
    'reverse-intro-no-show': 'reverse-no-show',
}
MAIN_CHECKOUT_MUTATING = {
    'deactivate-production-maintenance',
    'dispatch-production-calendar-projections',
    'install-production-host-tooling',
    'provision-production-legal-pages',
    'provision-production-projection-worker',
    'provision-production-reschedule-actors',
    'recover-production-calendar-job',
}
MUTATING_VALIDATE = {
    'delete-test-student': {
        'contracts': ['delete-test-student-contract.sh'],
        'locks': [
            'deployment/qa/delete-test-student.sh',
            'deployment/qa/delete-test-student.php',
            'deployment/qa/purge-test-data-tables.php',
            'deployment/qa/runner-connectivity-evidence.py',
        ],
    },
    'dispatch-production-calendar-projections': {
        'contracts': ['production-calendar-projection-dispatch-contract.sh'], 'locks': [],
    },
    'enr11-course-repair': {
        'contracts': ['enr11-repair-contract.sh'],
        'locks': [
            'deployment/qa/enr11-repair.sh',
            'deployment/qa/enr11-repair.php',
            'deployment/qa/runner-connectivity-evidence.py',
        ],
    },
    'provision-production-legal-pages': {
        'contracts': ['provision-production-legal-pages-contract.sh'], 'locks': [],
    },
    'provision-production-projection-worker': {
        'contracts': ['provision-production-projection-worker-contract.sh'], 'locks': [],
    },
    'provision-production-reschedule-actors': {
        'contracts': [
            'provision-production-reschedule-actors-contract.sh',
            'provision-production-reschedule-actors-unit.php',
            'production-mutation-guard-unit.sh',
        ],
        'locks': [],
    },
    'purge-production-test-data': {
        'contracts': [
            'purge-production-test-data-contract.sh',
            'purge-test-data-contract.sh',
        ],
        'locks': [
            'deployment/qa/purge-test-data.sh',
            'deployment/qa/purge-test-data.php',
            'deployment/qa/purge-test-data-tables.php',
            'deployment/qa/runner-connectivity-evidence.py',
        ],
    },
    'record-intro-continuation-override': {
        'contracts': ['record-intro-continuation-override-contract.sh'],
        'locks': [
            'deployment/qa/record-intro-continuation-override.sh',
            'deployment/qa/record-intro-continuation-override.php',
            'deployment/qa/runner-connectivity-evidence.py',
        ],
    },
    'recover-production-calendar-job': {
        'contracts': ['production-calendar-job-recovery-contract.sh'], 'locks': [],
    },
    'recover-sms-provider-error-114': {
        'contracts': ['sms-provider-error-114-recovery-contract.sh'],
        'locks': [
            'deployment/qa/sms-provider-error-114-recovery.sh',
            'deployment/qa/sms-provider-error-114-recovery.php',
            'deployment/qa/production-mutation-guard.sh',
            'deployment/qa/runner-connectivity-evidence.py',
        ],
    },
    'remove-introductory-enrolment': {
        'contracts': ['remove-introductory-enrolment-contract.sh'],
        'locks': [
            'deployment/qa/remove-introductory-enrolment.sh',
            'deployment/qa/remove-introductory-enrolment.php',
            'deployment/qa/purge-test-data-tables.php',
            'deployment/qa/runner-connectivity-evidence.py',
        ],
    },
    'remove-stray-canonical-lessons': {
        'contracts': ['remove-stray-canonical-lessons-contract.sh'],
        'locks': [
            'deployment/qa/remove-stray-canonical-lessons.sh',
            'deployment/qa/remove-stray-canonical-lessons.php',
            'deployment/qa/runner-connectivity-evidence.py',
        ],
    },
    'retire-imported-enrolment': {
        'contracts': ['retire-imported-enrolment-contract.sh'],
        'locks': [
            'deployment/qa/retire-imported-enrolment.sh',
            'deployment/qa/retire-imported-enrolment.php',
            'deployment/qa/purge-test-data-tables.php',
            'deployment/qa/runner-connectivity-evidence.py',
        ],
    },
    'reverse-intro-no-show': {
        'contracts': ['reverse-intro-no-show-contract.sh'],
        'locks': [
            'deployment/qa/reverse-intro-no-show.sh',
            'deployment/qa/reverse-intro-no-show.php',
            'deployment/qa/runner-connectivity-evidence.py',
        ],
    },
}


def job_blocks(text):
    lines = text.splitlines()
    jobs = {}
    in_jobs = False
    current = None
    buf = []
    for line in lines:
        if line.strip() == 'jobs:' and line.startswith('jobs:'):
            in_jobs = True
            continue
        if not in_jobs:
            continue
        m = re.match(r'^  ([A-Za-z0-9_-]+):\s*$', line)
        if m:
            if current is not None:
                jobs[current] = '\n'.join(buf)
            current = m.group(1)
            buf = []
        elif current is not None:
            buf.append(line)
    if current is not None:
        jobs[current] = '\n'.join(buf)
    return jobs


def require(ok, message):
    if not ok:
        raise SystemExit(message)


def step_blocks(job_body):
    chunks = []
    current = []
    for line in job_body.splitlines():
        if re.match(r'^      - name:\s*', line) and current:
            chunks.append('\n'.join(current))
            current = [line]
        else:
            current.append(line)
    if current:
        chunks.append('\n'.join(current))
    return chunks


def check_deploy_split_job(name, job, body):
    labels = DEPLOY_SPLIT_SLIM_JOBS[name]
    require(job in labels, f'{name}: unexpected job {job}')
    expected_label = 'ubuntu-slim' if job in DEPLOY_SPLIT_SLIM['deploy-production'] else 'ubuntu-24.04'
    require(
        re.search(rf'^    runs-on:\s*{re.escape(expected_label)}\s*$', body, re.M) is not None,
        f'{name}/{job}: split job must run on {expected_label}',
    )
    if job in ('source-gate', 'verify', 'finalize'):
        require(
            re.search(r'^    runs-on:\s*ubuntu-24\.04\s*$', body, re.M) is not None,
            f'{name}/{job}: non-SSH validation/verification job must stay on ubuntu-24.04',
        )
        tm = re.search(r'^    timeout-minutes:\s*(\d+)\s*$', body, re.M)
        require(
            tm is not None and int(tm.group(1)) <= (35 if job == 'verify' else 15),
            f'{name}/{job}: ubuntu-24.04 job needs bounded timeout-minutes',
        )
        if job == 'verify':
            for needle in (
                'production-smoke.sh https://delnavazan.com',
                'production-smoke-decision.sh',
                'needs: deploy',
                'id: smoke',
                'id: confirmation',
                'handoff_status',
                'production-deploy-stage-',
                'actions/download-artifact@v4',
                'id: upload_verify_stage',
                'verify_upload_outcome',
            ):
                require(needle in body, f'{name}/{job}: missing split verification control {needle}')
        if job == 'source-gate':
            for needle in (
                'validated-commit-gate.sh',
                'refs/heads/main',
                'persist-credentials: false',
                'deployment/qa/production-deployment-contract.sh',
                'git rev-parse HEAD',
            ):
                require(needle in body, f'{name}/{job}: missing source gate control {needle}')
        if job == 'finalize':
            for needle in (
                'needs: [source-gate, deploy, verify, recover]',
                'actions/download-artifact@v4',
                'actions/upload-artifact@v4',
                'production-deployment-${{ inputs.commit_sha }}',
                'production-deploy-stage-',
                'production-verify-stage-',
                'production-rollback-stage-',
                'handoff_status',
                'Notify maintainers of deployment failure',
                'gh issue create',
                'stage_upload_outcome',
                'release_upload_outcome',
                'verify_upload_outcome',
                'id: upload_final_record',
                'RECORD_VERIFY_OUTCOME',
                'id: verify_record',
                "if: always() && steps.outcome.outputs.release_ok != 'true'",
            ):
                require(needle in body, f'{name}/{job}: missing finalize control {needle}')
        return
    tooling = DEFAULT_TOOLING
    for needle in (
        'environment: production', 'Verify ubuntu-slim runner tooling',
        'Collect runner connectivity evidence', 'Configure pinned production SSH access',
        'persist-credentials: false', 'refs/heads/main', tooling,
        'StrictHostKeyChecking yes', 'BatchMode yes', 'ConnectTimeout 20',
        'ServerAliveInterval 15', 'ServerAliveCountMax 3',
        'python3 deployment/qa/runner-connectivity-evidence.py --host cp119.hosting-cloud.net --port 22 || true',
    ):
        require(needle in body, f'{name}/{job}: slim split job missing control {needle}')
    require(
        'git rev-parse HEAD' in body or 'git rev-parse origin/main' in body,
        f'{name}/{job}: slim split job missing exact-revision validation',
    )
    evidence_at = body.index('- name: Collect runner connectivity evidence')
    ssh_at = body.index('- name: Configure pinned production SSH access')
    require(
        evidence_at < ssh_at,
        f'{name}/{job}: connectivity evidence must precede SSH configuration',
    )
    tm = re.search(r'^    timeout-minutes:\s*(\d+)\s*$', body, re.M)
    require(
        tm is not None and int(tm.group(1)) <= 15,
        f'{name}/{job}: ubuntu-slim job needs timeout-minutes <= 15',
    )
    require(
        re.search(r'(^|\s)(docker|sudo|podman|apt-get)\s', body) is None,
        f'{name}/{job}: slim split job must not use privileged or container tooling',
    )
    require(
        re.search(r'^\s*php(\s|$)', body, re.M) is None,
        f'{name}/{job}: slim split job must not invoke local PHP',
    )
    for block in step_blocks(body):
        if 'continue-on-error:' in block:
            require(
                job == 'deploy' and 'uses: actions/upload-artifact@v4' in block,
                f'{name}/{job}: slim split job must not continue after remote failure outside artifact upload',
            )
    exec_lines = []
    in_python_heredoc = False
    for line in body.splitlines():
        stripped = line.strip()
        if in_python_heredoc:
            if stripped == 'PY':
                in_python_heredoc = False
            continue
        if stripped.endswith("<<'PY'"):
            in_python_heredoc = True
            continue
        if not stripped.startswith('#'):
            exec_lines.append(line)
    allowed_loops = {tooling}
    for line in exec_lines:
        stripped = line.strip()
        if re.search(r'\bretry\b', stripped, re.I) is not None:
            raise SystemExit(f'{name}/{job}: slim split job must not introduce retry handling')
        if re.match(r'^(for|while|until)\b', stripped) is not None and stripped not in allowed_loops:
            raise SystemExit(f'{name}/{job}: slim split job must not introduce a loop/retry construct')
        if re.search(r'\b(for\s+attempt|while\s+.*attempt|until\s+.*attempt)\b', stripped, re.I) is not None:
            raise SystemExit(f'{name}/{job}: slim split job must not introduce automatic remote retry')
    if job == 'deploy':
        for needle in (
            'needs: source-gate',
            'production-deploy.sh "$TARGET" "$COMMIT_SHA"',
            'DZN_CUTOVER_OFFSITE_BACKUP:',
            'production-deploy-stage-',
            'production-release-',
            'id: upload_deploy_stage',
            'id: upload_release_package',
            'stage_upload_outcome',
            'release_upload_outcome',
            'backup_path_sha256',
        ):
            require(needle in body, f'{name}/{job}: missing deploy split control {needle}')
    if job == 'recover':
        for needle in (
            'needs: [deploy, verify]',
            'needs.verify.outputs.maintenance',
            "if: always() && needs.deploy.result == 'success' && (needs.verify.result != 'success' || needs.verify.outputs.decision_outcome != 'success' || needs.verify.outputs.maintenance == 'yes')",
            "needs.verify.result != 'success'",
            "needs.verify.outputs.decision_outcome != 'success'",
            'production-rollback-decision.sh',
            'production-auto-rollback.sh',
            'production-rollback-stage-',
            'Fail closed when the smoke decision is unavailable',
            "if: always() && needs.verify.outputs.maintenance == 'yes'",
            "if: always() && needs.verify.outputs.maintenance != 'yes'",
            "steps.validate.outcome == 'success'",
            "steps.configure_ssh.outcome == 'success'",
            'id: download_record',
            'actions/download-artifact@v4',
            "steps.download_record.outcome == 'success'",
            'DEPLOY_RECORD_DIGEST',
            'deploy-stage',
        ):
            require(needle in body, f'{name}/{job}: missing recover split control {needle}')


def check_validate_job(name, jobs, contracts, locks, require_exact=False, label='validate'):
    require(label in jobs, f'{name}: missing {label} job')
    v = jobs[label]
    require(
        re.search(r'^    runs-on:\s*ubuntu-24\.04\s*$', v, re.M) is not None,
        f'{name}: {label} job must stay on ubuntu-24.04',
    )
    vtm = re.search(r'^    timeout-minutes:\s*(\d+)\s*$', v, re.M)
    require(
        vtm is not None and int(vtm.group(1)) <= 15,
        f'{name}: {label} job needs bounded timeout-minutes <= 15',
    )
    for needle in ('refs/heads/main', 'persist-credentials: false', 'actions/checkout@v5'):
        require(needle in v, f'{name}: {label} job missing control {needle}')
    require(
        'ref: ${{ github.sha }}' in v or 'ref: main' in v,
        f'{name}: {label} job must check out trusted dispatched main',
    )
    require(
        re.search(r'ref:\s*\$\{\{\s*inputs\.', v) is None,
        f'{name}: {label} job must not check out an input ref',
    )
    for contract in contracts:
        require(contract in v, f'{name}: {label} job missing offline validation {contract}')
    if locks:
        require(
            'bash deployment/qa/diagnostic-source-lock.sh "$SOURCE_SHA"' in v,
            f'{name}: {label} job must lock executed source_sha files to trusted main',
        )
        for path in locks:
            require(path in v, f'{name}: {label} source lock missing {path}')
    if require_exact:
        require(
            'git merge-base --is-ancestor' in v or 'git rev-parse HEAD' in v,
            f'{name}: {label} job missing exact-revision validation',
        )


def check(root):
    root = Path(root)
    all_slim_jobs = []
    for name in WORKFLOWS:
        text = (root / '.github/workflows' / f'{name}.yml').read_text()
        jobs = job_blocks(text)
        require(bool(jobs), f'{name}: no jobs parsed')
        for job, body in jobs.items():
            m = re.search(r'^    runs-on:\s*(\S+)\s*$', body, re.M)
            require(m is not None, f'{name}/{job}: missing runs-on')
            label = m.group(1)
            require(
                label in ('ubuntu-24.04', 'ubuntu-slim'),
                f'{name}/{job}: unexpected runner label {label}',
            )
            if name == 'deploy-production':
                check_deploy_split_job(name, job, body)
                if label == 'ubuntu-slim':
                    all_slim_jobs.append(f'{name}/{job}')
                continue
            if label != 'ubuntu-slim':
                continue
            all_slim_jobs.append(f'{name}/{job}')
            if name in DIAGNOSTICS and job == 'diagnose':
                for needle in (
                    'environment: production', 'Verify ubuntu-slim diagnostic tooling',
                    'Collect runner connectivity evidence', 'StrictHostKeyChecking yes',
                    'BatchMode yes', 'ConnectTimeout 20', 'ServerAliveInterval 15',
                    'ServerAliveCountMax 3', 'persist-credentials: false', 'refs/heads/main',
                    'bash -n deployment/qa/', 'actions/upload-artifact@v4', DEFAULT_TOOLING,
                ):
                    require(needle in body, f'{name}/{job}: slim diagnostic missing control {needle}')
                require(
                    'git rev-parse HEAD' in body or 'git merge-base --is-ancestor' in body,
                    f'{name}/{job}: slim diagnostic missing exact-revision validation',
                )
                require(
                    re.search(r'^\s+confirm:', text, re.M) is None
                    and re.search(r'ATTESTATION_TOKEN|DZN_MUTATION_ATTESTATION|PURGE_ATTESTATION', text) is None,
                    f'{name}: read-only diagnostic must not carry confirm or attestation token',
                )
                tm = re.search(r'^    timeout-minutes:\s*(\d+)\s*$', body, re.M)
                require(
                    tm is not None and int(tm.group(1)) <= 15,
                    f'{name}/{job}: ubuntu-slim job needs timeout-minutes <= 15',
                )
                require(
                    re.search(r'(^|\s)(docker|sudo|podman|apt-get)\s', body) is None,
                    f'{name}/{job}: slim diagnostic must not use privileged or container tooling',
                )
            elif MUTATING_SLIM.get(name) == job:
                tooling = INSTALL_TOOLING if name == 'install-production-host-tooling' else DEFAULT_TOOLING
                ssh_controls = () if name == 'recover-sms-provider-error-114' else (
                    'StrictHostKeyChecking yes', 'BatchMode yes', 'ConnectTimeout 20',
                    'ServerAliveInterval 15', 'ServerAliveCountMax 3',
                )
                for needle in (
                    'environment: production', 'Verify ubuntu-slim runner tooling',
                    'Collect runner connectivity evidence', 'persist-credentials: false',
                    'refs/heads/main', tooling,
                ) + ssh_controls:
                    require(needle in body, f'{name}/{job}: slim mutating job missing control {needle}')
                if name == 'recover-sms-provider-error-114':
                    sms_script = (root / 'deployment/qa/sms-provider-error-114-recovery.sh').read_text()
                    for setting in (
                        'StrictHostKeyChecking=yes', 'BatchMode=yes', 'ConnectTimeout=20',
                        'ServerAliveInterval=15', 'ServerAliveCountMax=3',
                    ):
                        require(setting in sms_script, f'{name}: recovery wrapper missing SSH control {setting}')
                require(
                    'git rev-parse HEAD' in body or 'git rev-parse origin/main' in body
                    or 'git merge-base --is-ancestor' in body,
                    f'{name}/{job}: slim mutating job missing exact-revision validation',
                )
                if name in MAIN_CHECKOUT_MUTATING:
                    require(
                        '[[ "$(git rev-parse HEAD)" == "$COMMIT_SHA" ]]' in body,
                        f'{name}/{job}: main-checkout slim job must require HEAD == COMMIT_SHA',
                    )
                tm = re.search(r'^    timeout-minutes:\s*(\d+)\s*$', body, re.M)
                require(
                    tm is not None and int(tm.group(1)) <= 15,
                    f'{name}/{job}: ubuntu-slim job needs timeout-minutes <= 15',
                )
                require(
                    re.search(r'(^|\s)(docker|sudo|podman|apt-get)\s', body) is None,
                    f'{name}/{job}: slim mutating job must not use privileged or container tooling',
                )
                require(
                    re.search(r'^\s*php(\s|$)', body, re.M) is None,
                    f'{name}/{job}: slim mutating job must not invoke local PHP',
                )
                require(
                    re.search(r'^\s*continue-on-error:', body, re.M) is None,
                    f'{name}/{job}: slim mutating job must not continue after remote failure',
                )
                exec_lines = [l for l in body.splitlines() if not l.strip().startswith('#')]
                allowed_loops = {DEFAULT_TOOLING if name != 'install-production-host-tooling' else INSTALL_TOOLING}
                if name == 'install-production-host-tooling':
                    allowed_loops.add(
                        "for pair in 'deployment/qa/backup-point.sh:dzn-backup-point.sh' "
                        "'deployment/qa/restore-point.sh:dzn-restore-point.sh' "
                        "'deployment/qa/backup-health.sh:dzn-backup-health.sh' "
                        "'deployment/qa/upload-cutover-backup.sh:dzn-upload-cutover-backup.sh'; do"
                    )
                    allowed_loops.add('for i in 0 1 2; do')
                for line in exec_lines:
                    stripped = line.strip()
                    if re.search(r'\bretry\b', stripped, re.I) is not None:
                        raise SystemExit(
                            f'{name}/{job}: slim mutating job must not introduce retry handling'
                        )
                    if re.match(r'^(for|while|until)\b', stripped) is not None and stripped not in allowed_loops:
                        raise SystemExit(
                            f'{name}/{job}: slim mutating job must not introduce a loop/retry construct'
                        )
                    if re.search(r'\b(for\s+attempt|while\s+.*attempt|until\s+.*attempt)\b', stripped, re.I) is not None:
                        raise SystemExit(
                            f'{name}/{job}: slim mutating job must not introduce automatic remote retry'
                        )
                if name in MUTATING_VALIDATE:
                    require(
                        re.search(r'^    needs:\s*validate\s*$', body, re.M) is not None,
                        f'{name}/{job}: slim job must declare job-level needs: validate',
                    )
                    for contract in MUTATING_VALIDATE[name]['contracts']:
                        require(
                            contract not in body,
                            f'{name}/{job}: moved validation {contract} must not run on slim job',
                        )
                elif name == 'install-production-host-tooling':
                    require(
                        re.search(r'^    needs:\s*verify\s*$', body, re.M) is not None,
                        f'{name}/{job}: install job must declare job-level needs: verify',
                    )
            else:
                raise SystemExit(f'{name}/{job}: ubuntu-slim job is not in the approved migration set')
        if name in DIAGNOSTICS:
            require('runs-on: ubuntu-slim' in text, f'{name}: read-only diagnostic SSH job must run on ubuntu-slim')
            candidates = [
                n for n in (
                    'Configure pinned production SSH access', 'Configure pinned production SSH',
                    'Configure SSH',
                ) if f'- name: {n}' in text
            ]
            require(bool(candidates), f'{name}: missing SSH configuration step')
            require(
                text.count('- name: Collect runner connectivity evidence') == 1,
                f'{name}: connectivity evidence step must be unique',
            )
            require(
                text.index('- name: Collect runner connectivity evidence')
                <= min(text.index(f'- name: {n}') for n in candidates),
                f'{name}: connectivity evidence must precede SSH configuration',
            )
            require(
                'bash -n deployment/qa/' in text or 'bash deployment/qa/' in text,
                f'{name}: missing diagnostic validation',
            )
        contract = PHP_CONTRACTS.get(name)
        if contract:
            check_validate_job(name, jobs, [contract], SOURCE_FILE_LOCKS[name], require_exact=True)
            require('needs: validate' in jobs['diagnose'], f'{name}: slim diagnose job must depend on validate')
            require(contract not in jobs['diagnose'], f'{name}: PHP-dependent contract must not run on the slim job')
        elif name in DIAGNOSTICS:
            require('validate' not in jobs, f'{name}: tooling-compatible diagnostic does not need a separate validate job')
        if name in MUTATING_VALIDATE:
            cfg = MUTATING_VALIDATE[name]
            check_validate_job(name, jobs, cfg['contracts'], cfg['locks'])
            if name == 'provision-production-reschedule-actors':
                require(
                    'php deployment/qa/provision-production-reschedule-actors-unit.php' in jobs['validate'],
                    f'{name}: validate job missing PHP unit proof',
                )
        if name == 'install-production-host-tooling':
            check_validate_job(
                name, jobs,
                ['install-host-tooling-contract.sh', 'backup-rollback-contract.sh'], [],
                label='verify',
            )
        require(
            name != 'publish-articles' or 'runs-on: ubuntu-slim' not in text,
            f'{name}: held workflow must remain on ubuntu-24.04',
        )
        if name in ('deactivate-production-maintenance', 'reconcile-duplicate-students'):
            require('validate' not in jobs, f'{name}: PHP-free single-job migration does not need a separate validate job')
    expected_slim = sorted(
        [f'{name}/diagnose' for name in DIAGNOSTICS]
        + [f'{name}/{job}' for name, job in MUTATING_SLIM.items()]
        + [f'{name}/{job}' for name, jobs_set in DEPLOY_SPLIT_SLIM.items() for job in jobs_set]
    )
    require(sorted(all_slim_jobs) == expected_slim, f'unexpected ubuntu-slim job set: {sorted(all_slim_jobs)}')
    all_workflow_slim = []
    for wf in sorted((root / '.github/workflows').glob('*.yml')):
        for job, body in job_blocks(wf.read_text()).items():
            m = re.search(r'^    runs-on:\s*(\S+)\s*$', body, re.M)
            if m and m.group(1) == 'ubuntu-slim':
                all_workflow_slim.append(f'{wf.stem}/{job}')
    require(
        sorted(all_workflow_slim) == expected_slim,
        f'ubuntu-slim jobs outside approved list: {sorted(all_workflow_slim)}',
    )
    return (
        f'production workflow runner policy: {len(DIAGNOSTICS)} read-only diagnostics + '
        f'{len(MUTATING_SLIM)} compatible production jobs + '
        f'{sum(len(jobs) for jobs in DEPLOY_SPLIT_SLIM.values())} deploy-production split jobs on ubuntu-slim PASS'
    )


if __name__ == '__main__':
    if len(sys.argv) != 2:
        raise SystemExit('usage: runner-workflow-policy-check.py <repo-root>')
    print(check(Path(sys.argv[1])))
