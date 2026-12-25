# DZN-ORP-001 — Production notification operational read-only diagnostic (2026-12-25)

**Status:** read-only production operational evidence from authorised `diagnose-production-release.yml` run **`51739878157`** for diagnostic source main `2d6b4945265324675790d6e336b7dfaca8d66174` (production application build `main-b521526869a6`). This record adds point-in-time read-only observations for the A-15 notification operational verification requirements in [`31`](31-NOTIFICATION-DIAGNOSTICS-AND-RUNTIME-COMPATIBILITY-INVESTIGATION-20261225.md) §3. It does **not** close, waive or downgrade any finding, does not authorize or perform any notification send/test, does not change rule-engine cutover, and is not full production operational certification. All 38 findings remain **OPEN/unwaived**; `ORP-NOT-001/002/003` remain **OPEN**; `ORP-INFRA-001` remains **OPEN**.

## 1. Diagnostic execution

| Item | Evidence |
|---|---|
| Workflow | `diagnose-production-release.yml`, dispatched from `main` for exact diagnostic source SHA `2d6b4945265324675790d6e336b7dfaca8d66174` (PR #1363 merge) |
| Run / artifact | Run `51739878157` completed SUCCESS (2026-12-25T06:29:57Z dispatch); artifact `production-release-diagnostic-2d6b4945265324675790d6e336b7dfaca8d66174` |
| Production application at observation | Build `main-b521526869a6`, schema `66`, WordPress `7.2`, plugin active, stylesheet `delnavazan-theme`, maintenance mode `inactive`, `cron_disabled=false` |
| WP-CLI runtime | PHP `8.1.34` (confirmed again; web/FPM and background worker runtime versions still unverified under `ORP-INFRA-001`) |
| Read-only boundary | `notification_operational.read_only=true`; SELECT/read operations only; no notification send, retry, dispatch, option/cron/DB mutation, or cutover change was performed |

## 2. Observed notification state

### 2.1 Rule engine and cutover

- **Cutover remains disabled/default:** `cutover_option_present=false`, `cutover_map=[]`, `cutover_enabled_count=0`, `cutover_enabled_events=[]`.
- Rule definitions/versions are empty (`rule_definition_states=[]`, `rule_version_states=[]`); no active or draft rules exist at observation.
- Rule event states: `{"processed":6}`; pending events `0`; pending older 15m/60m `0`; pending-age buckets zero.
- Rule deliveries: states `[]`; due `0`, overdue 15m `0`, retry-due `0`, retry-next-hour `0`, suppressed deliveries `0`.
- Rule attempts: `rule_attempt_outcomes=[]`; recent 24h rule log codes `[]`.
- **Interpretation:** rule-engine cutover is confirmed off/default in production; no rule-engine deliveries, pending events, retries or active rules were present at the observation point. The three ORP-NOT correction findings remain OPEN because formal operational verification and controlled test-recipient provider verification have not occurred.

### 2.2 Canonical notification queue/outbox and provider aggregates

- Canonical queue at observation: `notification_states={}`, `outbox_by_status={}`, `attempt_outcomes=[]`, `deliveries=[]`, `suppression_states={}`, `suppressed_notifications=0`.
- Bounded age/lease buckets all zero: `notification_pending_older_15m=0`, `notification_pending_older_60m=0`, `outbox_pending_older_15m=0`, `outbox_pending_older_60m=0`, `attempts_leased_older_15m=0`, `attempt_expired_leases=0`, `deliveries_unapplied=0`, `deliveries_observed_24h=0`.
- **Provider message aggregates (historic evidence; no contacts/bodies/provider references selected):**
  - Meta WhatsApp `sent`: `10` (oldest `2026-12-10 10:57:33`, newest `2026-12-19 12:31:50` UTC).
  - Historical Telnyx WhatsApp: `delivered=44`, `failed=3`, `sent=3` (oldest `2026-11-23 04:40:00`, newest `2026-12-08 14:56:28` UTC across states).
- **Provider webhook outcome aggregates (historic Telnyx evidence):** delivered/`test_delivery`=24; delivered/`delivery_tracked`=24; sent/`delivery_tracked`=24; sent/`test_delivery`=23; other/`ignored_inbound`=10; failed/`test_delivery`=3; sent/`unmapped_message`=1; failed/`unmapped_message`=1.
- **Provider webhook replay counters:** `total_replays=2`, `replayed_events=2` (historical Telnyx evidence).
- **Interpretation:** no queued/pending notification rows, leases, suppressions or recent (24h) deliveries were recorded at observation; historical provider message/webhook aggregates exist from earlier operation. This is a single read-only snapshot, not proof about traffic between snapshots or provider-side delivery for future sends.

### 2.3 Notification worker health

| Worker | Hook | Loaded / registered / scheduled | Recurrence / next run | Last outcome / last success | Attention / overdue |
|---|---|---|---|---|---|
| Notification dispatch | `dzn_notification_dispatch` | true / true / true (occurrences `1`) | `five_minutes`; next `2026-12-25 06:30:44` UTC | `success` at `2026-12-25 06:25:49` UTC; started/heartbeat same; consecutive failures `0`, active/timed-out runs `0`, internal failure code empty | `health_attention=false`, `overdue=false`, `schedule_status=scheduled` |
| Notification rule dispatch | `dzn_notification_rule_dispatch` | true / true / true (occurrences `1`) | `dzn_two_minutes`; next `2026-12-25 06:30:27` UTC | `success` at `2026-12-25 06:28:32` UTC; started/heartbeat same; consecutive failures `0`, active/timed-out runs `0`, internal failure code empty | `health_attention=false`, `overdue=false`, `schedule_status=scheduled` |

**Interpretation:** both notification workers are registered, scheduled and reporting recent successful runs with no failure/attention signal; WP-Cron is not disabled. Worker execution runtime binary/SAPI remains unverified separately.

### 2.4 Provider readiness (configuration booleans only)

`status=read`; `notification_runtime_configured=true`; `sms_ir_verified=true`; `whatsapp_send_ready=true`; `whatsapp_webhook_ready=true`.

These booleans indicate configuration readiness only; no provider handshake, test message or delivery was performed by this diagnostic. Controlled test-recipient provider verification remains future separately authorised work; no student/teacher/administrator message was sent.

## 3. Limits and findings disposition

- This run confirms in production: rule-engine cutover disabled/default, no pending rule engine or canonical queue/outbox work at observation, workers scheduled and healthy, provider configuration booleans ready, and historical provider message/webhook aggregates without sensitive fields.
- It does **not** prove: provider-side delivery of a newly sent message, end-to-end live traffic processing, token/copy rendering in production, future queue behaviour under load, or absence of traffic between snapshots; controlled test recipients remain required for provider verification.
- Query-failure honesty remains an advisory limitation of the diagnostic (`31` §3 and PR #1363 review): failed queries could appear as zero/empty; the workflow succeeded and emitted valid JSON with all expected keys, but no DB-error injection was performed in production.
- No production notification was sent; no cutover/option/schema/DB/cron change was made. All 38 findings remain **OPEN/unwaived**; `ORP-SEC-004` remains OPEN pending formal/independent closure; `ORP-INFRA-001` remains OPEN (WP-CLI PHP 8.1.34 confirmed; web/worker runtime versions still to establish).

## 4. Next steps

1. Keep rule-engine cutover off/default; no production traffic cutover until full operational/provider verification requirements are met.
2. Obtain separately approved controlled test-recipient provider verification evidence if the Administrator authorises it; never target real students/teachers.
3. Establish production web/FPM and worker runtime versions through authorised read-only host/operator evidence and prepare a tested PHP 8.3 upgrade/rollback plan (`ORP-INFRA-001`); no unplanned upgrade.
4. Re-run the read-only diagnostic after any later release/verification step and compare aggregate snapshots; record outcomes without closing findings until formal review criteria are met.
