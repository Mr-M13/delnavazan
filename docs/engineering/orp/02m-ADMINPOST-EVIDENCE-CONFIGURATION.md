# DZN-ORP-001 — Admin-post Evidence: Configuration Centre Slice (Phase 1 working annex)

**Status:** Phase 1 IN PROGRESS — source-verified working evidence for one controller / nine admin-post hooks from source baseline `84874479` (2026-12-19), added on branch `audit/orp-phase1-adminpost-config-20261219`. This is not a complete admin-post inventory, gate submission or live WordPress request/runtime result.

**Purpose.** Record registration, capabilities, nonces, inputs/validation, outputs/redirects/errors, delegated writes/audit/idempotency and ownership for `ConfigurationCentreController` (`platform/src/Admin/Controller/ConfigurationCentreController.php:1–450`, registered at `platform/delnavazan-platform.php:112`). The broader register remains `02a-ENTRY-POINT-REGISTER.md` §2; earlier admin-post slices are `02k-ADMINPOST-EVIDENCE-FINANCE.md` and `02l-ADMINPOST-EVIDENCE-AUTHORITY.md`.

## 1. Registration and common request guard

`register()` loops the nine actions and adds `admin_post_<action>` → `handle()`:

| Hook | Purpose |
|---|---|
| `admin_post_dzn_configuration_save_draft` | Save configuration draft values |
| `admin_post_dzn_configuration_publish_draft` | Publish an owned draft |
| `admin_post_dzn_configuration_discard_draft` | Discard a draft |
| `admin_post_dzn_configuration_restore` | Restore a historical version |
| `admin_post_dzn_configuration_notification_draft` | Save notification copy draft |
| `admin_post_dzn_configuration_notification_preview` | Generate notification preview |
| `admin_post_dzn_configuration_notification_publish` | Publish notification copy |
| `admin_post_dzn_configuration_pricing_preview` | Preview regional pricing |
| `admin_post_dzn_configuration_pricing_publish` | Publish regional pricing |

`handle()` reads POST `action`, `section`, `search` (sanitized) and dispatches. Branch handlers call `requirePost(action, capability)`, which requires `REQUEST_METHOD === POST` (else `wp_die` 405 `Method not allowed.` title `Delnavazan`), `current_user_can($capability)` (else `wp_die` 403 `Forbidden`), and `check_admin_referer($action)`. Some notification/pricing branches add capability checks inside the branch as described below. Exceptions are caught and redirected with an escaped error key (sanitized code, unknown fallback `configuration_failed`); redirects use `wp_safe_redirect(admin_url('admin.php?' . http_build_query($args)))` with `page=dzn-configuration` and exit.

`screen()` (GET) requires `ConfigurationService::VIEW_CAPABILITY` or `manage_options` (else `wp_die` 403); it reads and sanitizes section/search, loads `ConfigurationService::draftForOwner(current_user)`, and renders the dashboard screen including notice, navigation/search, generic configuration, notifications, pricing and inline styles. GET has no nonce. `renderNotice()` consumes GET error/notice keys (success notice map and error-sentence map of 23 known codes including `sensitive_confirmation_required`, `stale_configuration_version`, `publish_reason_required`, `pricing_region_invalid`, `pricing_authority_required`, `notification_template_permission_required`, `reason_too_long`, `configuration_action_unknown`, etc.; output escaped). No environment gate is present.

## 2. Configuration draft/publish/restore branches

**Capabilities:** `save_draft` and `discard_draft` require `ConfigurationService::MANAGE_CAPABILITY`; `publish_draft` and `restore` require `ConfigurationService::PUBLISH_CAPABILITY`. Delegated service: `ConfigurationService(new WordPressConfigurationRepository(), attachment-validator closure requiring `function_exists('wp_attachment_is_image') && wp_attachment_is_image($id) && get_post_type($id) === 'attachment'`)`.

- **Save draft (`ACTION_SAVE_DRAFT`):** reads `draft_id` (nullable), `postedValues($section)`, and sanitized `reason`; calls `service()->saveDraft(draft_id, current user id, values, reason)`; redirects with section/search/preview=1/notice `draft_saved`/draft id. `postedValues()` reads POST `values`, keeps only keys in `ConfigurationCatalogue::all()` whose definition section matches the requested section; booleans normalized with `!empty`, `html` values taken as scalar string, others as scalar strings; announcements rows are collected from POST `announcements` and rows with nonempty title/message are kept under `announcements.items`.
- **Discard draft (`ACTION_DISCARD_DRAFT`):** calls `service()->discardDraft(draft_id, current user)` and redirects notice `draft_discarded`.
- **Publish draft (`ACTION_PUBLISH_DRAFT`):** reads `draft_id`, `reason`, `idempotency_key`, and `confirmed()`; calls `service()->publishDraft(draft_id, current user, reason, idempotency_key, confirmed())`; redirects notice `published` with version/result batch id. `confirmed()` treats POST `confirm_sensitive` values `true`, `'1'`, or `1` as true.
- **Restore (`ACTION_RESTORE`):** reads `config_key`, optional integer `version`, `reason`, `idempotency_key`, `confirmed()`; calls `service()->restore(config_key, version, user, reason, idempotency_key, confirmed())`; redirects notice `restored`.

The controller passes the current WordPress user id and request idempotency key to `ConfigurationService`; validation, draft ownership, stale-version checks, confirmation requirements, commit semantics, persistence and audit are owned by the service/repository (their transaction/audit behavior was not run locally). Draft form rendering includes `draft_id`, nonce, idempotency key, reason, confirmation checkbox when required/stale, and stale-draft warning; restore history shows version/actor/effective/reason/status rows and restore forms when publish-capable. Fields are escaped with `esc_attr`/`esc_html`/`esc_textarea`/`wp_kses_post` as appropriate; announcement rows allow up to 20 rows with title/message/audience/style/UTC start/end/link/enabled fields.

## 3. Notification-copy branch

`ACTION_NOTIFICATION_DRAFT`, `ACTION_NOTIFICATION_PREVIEW`, `ACTION_NOTIFICATION_PUBLISH` share notification handling. `intent` defaults to `draft`/`preview`/`publish` as appropriate, sanitized and constrained to `draft|preview|publish` (else `publish`).

- Preview requires `dzn_view_notification_authority`.
- Draft requires `dzn_manage_notification_templates`.
- Publish requires `PUBLISH_CAPABILITY` **and** `dzn_manage_notification_templates`, else throws `RuntimeException('notification_template_permission_required')`.
- Inputs: `event_key`, `locale` (default `fa-IR`), `subject`, `body`, `reason`, and `NotificationTemplateLibrary`.
- Draft calls `saveDraft(eventKey, 'email', locale, subject, body)` and redirects notice `notification_draft_saved`.
- Preview calls `preview(..., 'email', locale)` and stores transient `dzn_config_notification_preview_<user>` for 300 seconds (`event_key`, `locale`, `preview`) and redirects notice `notification_preview`.
- Publish requires nonempty `reason` (`publish_reason_required`), `confirmed()` (`sensitive_confirmation_required`), then `library->publish(eventKey, 'email', locale, subject, body, 'authored', null, 'configuration-centre:' . mb_substr(reason, 0, 200))`, followed by `WordPressConfigurationRepository->audit('configuration.notification_published', 'notification:' . eventKey . ':' . locale, current user, idempotency_key, reason, gmdate('Y-m-d H:i:s'))`; redirects notice `notification_published`. The preview transient is consumed/deleted and rendered with `wp_kses_post`; history table shows up to 12 versions. Outputs escaped; provider Meta approval state is not changed by local copy edits (library authority; runtime not executed locally).

## 4. Pricing branch

`ACTION_PRICING_PREVIEW` and `ACTION_PRICING_PUBLISH` share pricing handling. `intent` defaults to `preview`/`publish`. Preview requires `PUBLISH_CAPABILITY` (post guard) or `dzn_view_finance_authority`; publish requires `PUBLISH_CAPABILITY`. Both additionally require `current_user_can(RegionalPricingService::MANAGE_CAPABILITY)` or `manage_options`, else `RuntimeException('pricing_authority_required')`.

- Inputs: `region` uppercase/sanitized and required to be a key in `RegionalPricingRule::REGIONS` else `pricing_region_invalid`; `idempotency_key`; `introductory_mode` default `free`; `regions[region]` standard_price/introductory_price sanitized; `reason`; `confirmed()`.
- Preview calls `RegionalPricingService->previewBundle(input, array(region))`, stores transient `dzn_config_pricing_preview_<user>` for 300 seconds (`region`, `preview`), and redirects notice `pricing_preview`.
- Publish requires `confirmed()` (`sensitive_confirmation_required`) and nonempty trimmed `reason` (`publish_reason_required`); calls `saveRegion(region_code, standard_price, introductory_mode, introductory_price, gmdate('Y-m-d H:i:s'))`, then `WordPressConfigurationRepository->audit('configuration.pricing_published', 'pricing:' . region, current user, idempotency_key, reason, gmdate('Y-m-d H:i:s'))`, and redirects section=pricing/region/notice `pricing_published`. Pricing preview transient is consumed/deleted; active pricing/history tables and form are escaped; effective rows are owned by RegionalPricingService (append-only prospective pricing not runtime-verified locally).

## 5. Rendering, escaping and tests

`renderGenericSection()` handles search/config entries, active values, draft changes/base versions and `validateDraftFreshness`; previews/publishes/discards/edits are capability-gated; managed-by external keys become read-only cards; version history with restore forms is capability-gated. `renderNotifications()` is visible only to `dzn_view_notification_authority` or `manage_options`; `renderPricing()` is visible to `RegionalPricingService::VIEW_CAPABILITY` or `manage_options`. Output uses WordPress escaping helpers and `wp_kses_post` for the notification preview; scripts are limited to inline styles (no inline JavaScript observed in this controller).

Executed locally on native PHP 8.3.35 for this docs increment (both exit 0): `platform/tests/configuration-centre-contract.php` (`Configuration centre contract: PASS`) and `platform/tests/configuration-centre-unit.php` (`Configuration centre unit: PASS`). `tools/ci/check.sh lint` passed (`php -l 1951 tracked files; whitespace clean (worktree, index, committed)`). No live WordPress admin request, nonce/capability evaluation, database transaction, draft/publish/restore, notification-library provider mapping, pricing preview/publish, audit persistence or concurrency/idempotency replay was executed locally.

Open runtime verification: effective WordPress capability/nonce enforcement through real hooks, request-method enforcement, exception/redirect notice behavior, `ConfigurationService` transaction/audit/idempotency/version-conflict semantics, repository persistence, notification copy preview/publish and provider approval unchanged state, pricing preview/publish effective-row/region/time-boundary behavior, managed/externally-authoritative key handling, announcement row sanitization, and full dependency/call-graph ownership.

## 6. Ownership and coverage limits

- Ownership: `ConfigurationCentreController` → `ConfigurationService` / `WordPressConfigurationRepository` / `ConfigurationCatalogue` + `NotificationTemplateLibrary` / `NotificationCatalogue` + `RegionalPricingService` / `RegionalPricingRule`; capability constants `ConfigurationService::VIEW_CAPABILITY`, `MANAGE_CAPABILITY`, `PUBLISH_CAPABILITY`, `RegionalPricingService::MANAGE_CAPABILITY`/`VIEW_CAPABILITY`, `dzn_view_notification_authority`, `dzn_manage_notification_templates`.
- This entry maps one controller / nine admin-post hooks in `02a-ENTRY-POINT-REGISTER.md` §2 (remaining admin-post handlers pending detailed mapping); no new runtime defect is claimed from source inspection.
