# DZN-ORP-001 — Production deployment incident and recovery (2026-12-25)

**Status:** incident record and remediation evidence for the failed canonical deploy of `main-cdf44f70dfa2` (PR #1359, A-15.3 / `ORP-SEC-004`). Production availability was restored through the approved maintenance-only recovery workflow; the live site was verified by full read-only smoke and browser checks on the new build. **Clean release remediation succeeded:** after rollback fix PR #1361 merged `09a63ae12184938c33d317d4de83a80c4f7a542b`, canonical deploy run `51734061388` succeeded for `main-09a63ae12184` (schema 66 unchanged, smoke PASS, maintenance not required, issue #1360 closed). The original run `51731193524` remains historical **failed** incident evidence; all 38 findings remain **OPEN/unwaived** and `ORP-SEC-004` remains **OPEN** pending formal/independent closure.

## 1. Release identity and failure timeline

| Item | Evidence |
|---|---|
| Source PR / reviewed head | PR #1359 (`fix/orp-sec-004-remove-ipwho-20261225`); exact reviewed head `e2578211920f86841f19e8261a058f1bb1ae22b0`; temporary DeepSeek independent-session review (temporary substitution, not GPT-6.2 approval) `APPROVED`; required CI `27/27` SUCCESS; normal merge |
| Merged main SHA | `cdf44f70dfa29e0efce2d135acaa63f7eabe2ebd` (2026-12-25T05:13:30Z; merge commit of PR #1359) |
| Canonical deploy run | `51731193524` (`deploy-production.yml`, dispatched from `main` at 2026-12-25T05:21:30Z for exact SHA `cdf44f70dfa29e0efce2d135acaa63f7eabe2ebd`) |
| Post-merge main gate | PR runtime gate run `51730177607` completed SUCCESS for exact `cdf44f70dfa29e0efce2d135acaa63f7eabe2ebd`; deployment source gate passed |
| Deployment result | Deployment script committed `status=deployed`: before build `main-21660cea110f`, after build `main-cdf44f70dfa2`, schema `66` unchanged, completed-migrations list identical, `db_compatibility=unchanged`, plugin active, stylesheet `delnavazan-theme`; backup `/home/delnavaz/backups/delnavazan-production-cutover/20261225T052334Z-2463565-cdf44f70dfa29e0efce2d135acaa63f7eabe2ebd`; artifact `production-deployment-cdf44f70dfa29e0efce2d135acaa63f7eabe2ebd` (ID `17827516923`), immutable release artifact `production-release-cdf44f70dfa29e0efce2d135acaa63f7eabe2ebd` (ID `17826848076`) |
| Primary smoke (05:23:51–05:24:04Z) | **FAIL**: static theme assets (`/wp-content/themes/delnavazan-theme/style.css`, `navigation.js`, `booking.js`) returned HTTP 200, while all dynamic/PHP routes (`/`, `/enrol/`, legal pages, `/wp-json/`, `/wp-json/delnavazan-platform/v1/booking-options`, `/booking/`, `/login/`, `/wp-login.php`, `/admin-operations/`, `/wp-admin/`, `/student-portal/`, `/teacher-portal/`, `/wp-sitemap.xml`, `www`) returned **HTTP 403** with `body_marker: Access Denied`, `server: cloudflare`, `x-turbo-charged-by: LiteSpeed`, `cf-cache-status: DYNAMIC`, `cf-ray ...-IAD` |
| Confirmation smoke (05:24:04–05:24:05Z) | **FAIL**: independent probes for `/`, `/enrol/`, `/login/`, `/wp-json/` also returned HTTP 403 `Access Denied` |
| Maintenance activation | 05:24:05Z smoke decision failed closed (primary+confirmation failure); run activated WordPress maintenance mode at 05:24:08Z (`MAINTENANCE_BEFORE=active` during subsequent recovery); release marked `smoke_failed`, `maintenance_mode=enabled` |
| Automatic application rollback | **FAILED** at 05:24:13Z with `FAIL backup archive is missing previous application files`; rollback record `{"auto_rollback":"failed","database_restore":"not_performed","maintenance_mode":"enabled","reason":"rollback_script_failed_or_invalid_record","script_exit_code":1,"status":"failed"}`. No database restore was attempted or performed; schema/migrations remained unchanged. Failure issue #1360 was created |
| Recovery run | `deactivate-production-maintenance.yml` run `51731649304` dispatched from `main` for exact `cdf44f70dfa29e0efce2d135acaa63f7eabe2ebd` with confirm `DEACTIVATE_MAINTENANCE`; succeeded 2026-12-25T05:25:23Z: `MAINTENANCE_BEFORE=active`, `Success: Deactivated Maintenance mode.`, `MAINTENANCE_AFTER=inactive` |

## 2. Diagnosis

### 2.1 Dynamic-route HTTP 403 during runner smoke

The smoke failure was **not** a PHP fatal, parse error or WordPress maintenance response: static assets from the new theme returned HTTP 200 while every PHP/dynamic route returned HTTP 403 `Access Denied` with the same Cloudflare/LiteSpeed headers from runner ray region `-IAD`. Immediately after recovery, the same live build passed the complete read-only smoke from the coordinator host (every route HTTP 200/301/302 as expected; `RESULT: PASS`) and passed live browser verification (§3). The exact trigger of the runner-specific 403 is **not established** by available evidence; it is consistent with an edge/host WAF or security rule blocking dynamic requests from that GitHub-hosted runner address during the deployment window, rather than an application defect in the new build. Confirmation requires operator/host WAF/edge log evidence and a clean canonical deploy retry; no firewall or hosting security control was changed by this session.

### 2.2 Automatic rollback path defect

`deployment/qa/production-auto-rollback.sh` extracted `application-files.tar.gz` with `tar -C "$stage" -xzf ... plugins/delnavazan-platform themes/delnavazan-theme`, then checked `$stage/wp-content/plugins/delnavazan-platform/delnavazan-platform.php` and `$stage/wp-content/themes/delnavazan-theme/style.css`. The deployment preflight creates the archive relative to `$root/wp-content` (`tar -C "$root/wp-content" -czf ... plugins/delnavazan-platform themes/delnavazan-theme`), so the entries are `plugins/...` and `themes/...`. Extracting into `$stage` placed them at `$stage/plugins/...` and `$stage/themes/...`, so the staged paths under `$stage/wp-content/...` were absent and rollback always refused before live mutation. The backup archive itself was present and valid; the defect was the staging directory path mismatch in the rollback script.

**Fix in this PR (branch `fix/orp-deploy-auto-rollback-20261225`):** create `$stage/wp-content` and extract the archive there before checking/using the staged plugin/theme paths; add source assertions and an offline extraction regression to `deployment/qa/production-rollback-contract.sh` proving an archive rooted at `wp-content` extracts to `$stage/wp-content/plugins/...` and `$stage/wp-content/themes/...` and not outside `wp-content`. No database restore or migration was added.

## 3. Post-recovery live verification (read-only)

- **Availability:** `curl https://delnavazan.com/` returned HTTP 200 after recovery; maintenance inactive (recovery run verification).
- **Served build evidence:** localized `window.dznThemePricing` contains only `storageKey`, `regions`, `countryToRegion`, `defaultRegion`; `detectUrl` is absent; served `pricing-region.js?ver=1798175610` (last-modified 2026-12-25 05:13:30 GMT) contains no `fetch`, `ipwho`, `detectUrl`, `countryToRegion` or `manuallySelected`; homepage HTML contains no `ipwho.is`/`detectUrl` markers (baseline `main-21660cea110f` did contain them).
- **Full smoke:** `bash deployment/qa/production-smoke.sh https://delnavazan.com` → `RESULT: PASS` (home, enrol, five legal pages, CSS/JS assets, booking-options API, booking redirect, login, wp-login, admin operations, protected admin/student/teacher redirects, REST index, sitemap, forbidden development paths blocked, www redirect).
- **Browser verification (Chromium via in-app browser, 2026-12-25):**
  - Fresh load: default region `US`, price `US$۲۵۰.۰۰`, instalment `US$۱۲۵.۰۰`, Persian regional copy present, selector 28 options; no `ipwho.is` resource or network request; zero console errors; resource origins only `https://delnavazan.com` and existing `https://static.cloudflareinsights.com`.
  - Manual selection `AU`: displays `A$۲۵۰.۰۰` and `A$۱۲۵.۰۰`; persisted in `localStorage` as `AU` and survives reload; zero `ipwho.is` requests.
  - Placeholder selection: shows neutral amount/instalment (`—`) and neutral Persian guidance; existing stored preference is not overwritten; reload restores stored `AU`.
  - Clearing local preference and reloading returns to the configured `US` default; zero `ipwho.is` requests throughout.
- **Serving state at recovery time:** production files were the `main-cdf44f70dfa2` build (schema 66 unchanged, database not restored, maintenance inactive), verified by the checks above. The original canonical deploy run `51731193524` remains **failed**.

## 4. Follow-up required (completed 2026-12-25)

1. **Completed:** rollback extraction fix PR #1361 (temporary DeepSeek independent-session review APPROVED exact `7e7557eba576433371baece37be52c7cd6261708`; required CI 27/27; merged `09a63ae12184938c33d317d4de83a80c4f7a542b`); canonical `deploy-production.yml` run `51734061388` succeeded for exact `main` SHA `09a63ae12184938c33d317d4de83a80c4f7a542b` (primary smoke `RESULT: PASS`, `status=deployed`, schema 66 unchanged, `db_compatibility=unchanged`, maintenance `not_required`/inactive, release/deployment artifacts preserved). The runner-specific 403 did not recur; if it recurs in future, collect operator/host WAF/edge evidence before any control change.
2. **Open prerequisite remains:** `ORP-SEC-004` stays **OPEN** pending formal/independent closure; temporary substitution review is not GPT-6.2 approval.
3. **Completed:** issue #1360 updated with the clean release outcome and closed 2026-12-25T05:47:51Z (clean run `51734061388`, build `main-09a63ae12184`, smoke PASS). No database restore or migration was performed; schema 66 and migrations identical.

## 5. Clean release retry outcome (2026-12-25)

- Rollback fix PR #1361 merged `09a63ae12184938c33d317d4de83a80c4f7a542b` at 2026-12-25T05:38:40Z after exact-head CI 27/27 SUCCESS and temporary DeepSeek independent-session review APPROVED exact `7e7557eb` (not GPT-6.2 approval).
- Post-merge main PR runtime gate `51733360479` completed SUCCESS for exact `09a63ae12184938c33d317d4de83a80c4f7a542b` (number 4197, push event).
- Canonical deploy run `51734061388` (dispatched 2026-12-25T05:44:21Z from `main` for exact `09a63ae12184938c33d317d4de83a80c4f7a542b`) completed **SUCCESS**:
  - deployment record `status=deployed`, before build `main-cdf44f70dfa2`, after build `main-09a63ae12184`, schema 66 unchanged, migrations identical, `db_compatibility=unchanged`, plugin active, stylesheet `delnavazan-theme`; deployment artifact `production-deployment-09a63ae12184938c33d317d4de83a80c4f7a542b` (ID `17828471937`), release artifact `production-release-09a63ae12184938c33d317d4de83a80c4f7a542b` (ID `17828751821`);
  - `production-verification.json`: `{"status":"passed","primary_smoke":"success","confirmation_smoke":"skipped","maintenance_mode":"not_required"}`; primary smoke `RESULT: PASS`; confirmation/rollback failure steps were skipped because smoke passed; maintenance remained inactive;
  - live homepage HTTP 200, no `ipwho.is`/`detectUrl` markers, served `pricing-region.js?ver=1798177120`; issue #1360 closed.
- **Incident/risk note:** incident #1360 was resolved by clean release; runner-specific 403 cause remains unconfirmed historical evidence (not reproduced on retry). Clean deploy writes no production data beyond the release; no database restore/migration.

**All 38 findings remain OPEN/unwaived; production serves `main-09a63ae12184` after clean canonical deploy run `51734061388`; `ORP-SEC-004` remains OPEN pending formal/independent closure; no database restore or production data write was performed.**
