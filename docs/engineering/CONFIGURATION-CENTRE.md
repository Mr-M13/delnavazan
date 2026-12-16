# Academy Configuration Centre (RCA Phase 2)

The Academy Configuration Centre is the single operational configuration surface inside the
existing `Delnavazan` Academy Dashboard. It implements RCA-1 configuration-first changes: supported
operational changes are made through an authorised, validated, versioned and audited configuration
operation without a source branch, pull request or deployment.

## Location and permissions

- Admin page: **Delnavazan → Configuration Centre** (`dzn-configuration`), rendered inside
  `AdminShellController` with the existing dashboard navigation, styling and responsive/RTL layout.
- Capabilities (granted to Administrators; removed from Teacher/Student roles by migration 101):
  - `dzn_view_configuration` — view catalogue, values and history;
  - `dzn_manage_configuration` — save/discard own drafts and preview proposed values;
  - `dzn_publish_configuration` — publish drafts/values and restore versions.
- Delegated sections also enforce their existing authorities:
  - Notification copy requires `dzn_manage_notification_templates` (view requires
    `dzn_view_notification_authority`).
  - Pricing requires `RegionalPricingService::VIEW_CAPABILITY` to view and
    `RegionalPricingService::MANAGE_CAPABILITY` (or `manage_options`) to preview/publish.
- Capability escaping (`manage_options` etc.) is unchanged: the Configuration Centre never grants
  access that the acting user did not already hold.

## Sections

1. **Content**: homepage headings/lead/CTA, story, enrol, pricing, FAQ, journal, public notice
   HTML, academy description, FAQ/help text, dashboard instructions, portal help/empty state,
   footer note/contact email/phone/Instagram URL, SEO home title/description.
2. **Notifications**: quick edit, preview and publish of email template subject/body through the
   canonical `NotificationTemplateLibrary`/`NotificationCatalogue`, with history, Meta approval
   separation and a link to the full Notifications workspace for other channels/providers.
   Reminder lead-time business parameters are edited in Business parameters.
3. **Appearance**: seven validated brand colour tokens, typography/button/radius/spacing/layout/
   dashboard density/banner style structured options, validated WordPress media logo attachment and
   an approved inline icon allowlist. PWA manifest identity/icon remain canonical in App settings.
   No arbitrary CSS/JS/PHP editor.
4. **Policies**: wording-only fields for cancellation, replacement, renewal, payment deadline,
   booking hold, introductory arrangement, term duration and instalments. Executable rules remain
   in their canonical policy services/database rows; wording edits never change executable logic.
5. **Pricing**: regional standard/introductory price bundles edited through the canonical
   append-only `RegionalPricingService` (`previewBundle` filtered to the affected region, and single-region `saveRegion` so other regions are preserved). Changes apply prospectively
   to new offers; accepted arrangements, invoices, payment plans, enrolments and completed
   transactions keep their frozen records. Promotions and course catalogue remain in Finance.
6. **Business parameters**: editable, bounded reminder lead times used by the canonical reminder
   workers (introductory and lesson reminders, 5–10080 minutes, default 1440 = existing 24h
   behaviour). Other operational thresholds are shown read-only with their canonical owner,
   units, scope, default and dependency notes rather than exposing every constant.
7. **Feature management**: controlled flags for public announcements, student portal
   announcements, teacher portal announcements and dashboard instructions. Flags only gate
   presentation/optional surface; they never bypass permissions, payment/security rules, or
   alter existing bookings/enrolments. Disabling hides the surface without deleting records.
8. **Navigation**: labels, ordering, visibility and administrator audience for the existing
   dashboard areas. Visibility/audience affects presentation only; route capability checks
   remain authoritative and are never bypassed by configuration.
9. **Translations**: centrally editable Persian/English terminology keys with placeholder
   validation, fallback pairing (fa/en), searchable metadata and RTL-compatible rendering.
10. **Announcements**: up to 20 scheduled public/student/teacher/all announcements with safe plain
    text, optional validated http/https link, style preset, enabled flag, UTC start/end dates and
    audience targeting. Public announcements render via `wp_body_open`; portal announcements
    overlay the existing portal model and fall back to the existing demo/empty behaviour.

## Lifecycle and safeguards

1. **Draft** — values are saved in private drafts (`dzn_configuration_drafts`) with optimistic base
   versions; drafts are not visible to production reads. Drafts are owner-scoped.
2. **Validation** — `ConfigurationValidator` enforces type, range, allowlist, safe HTML/URLs,
   placeholder contracts, secret-key rejection, length bounds and announcement rules.
   Sensitive values (contact details, logo attachment) and delegated commercial/notification edits
   require explicit confirmation and usually a reason.
3. **Preview** — `previewValues`/`previewDraft` and the Admin preview panels show the proposed
   active values before publication; nothing is written to active config.
4. **Publish** — one atomic transaction (`START TRANSACTION`/`COMMIT`/`ROLLBACK`) locks affected
   keys, rejects stale expected versions (`stale_configuration_version`), validates again, writes
   active values + immutable versions + central audit events (`configuration.published` /
   `configuration.sensitive_published`), and stores an idempotency receipt
   (`dzn_configuration_commands`). A multi-key batch either commits together or rolls back.
5. **Audit/history** — append-only `dzn_configuration_versions` records key, previous/new value,
   version number, actor, reason, batch id, modified/published/effective timestamps and status.
   Restore creates a new version with audit evidence; it never deletes or rewrites history and never
   alters completed transactions or agreements. Active values are cached/invalidated through the
   runtime's fresh reads (`ConfigurationRuntime::reset()` available to tests/callers).

Invalid values, unknown/read-only/external-authority keys, secret-like keys, executable markup,
unsafe URLs, malformed placeholders, stale drafts, missing confirmation/reason and SQL/command
failures are rejected with controlled codes and operator sentences. No direct production database
editing is permitted.

## Authorised automation (same validation and publication service)

The admin UI, REST API and WP-CLI all call the same `ConfigurationService` and canonical delegated
services — no second write path.

### REST (`delnavazan-platform/v1`)

All routes require an authenticated user with the declared capability (`permission_callback`):

- `GET /configuration/catalogue`
- `GET /configuration/values`
- `GET /configuration/history?key=…`
- `POST /configuration/validate`
- `POST /configuration/draft`
- `POST /configuration/publish` (supports `dry_run`, `draft_id` or `values`,
  `expected_versions`, `idempotency_key`, `confirm_sensitive`, `reason`)
- `POST /configuration/restore` (supports `dry_run`, `version` or default)
- `POST /configuration/pricing` (delegates filtered `previewBundle` / canonical single-region `saveRegion`; supports `dry_run`,
  `confirm_sensitive`, `reason`, region rows and idempotency)
- `POST /configuration/notification` (delegates `NotificationTemplateLibrary` preview/publish;
  supports `dry_run`, `confirm_sensitive`, `reason`; publish requires notification capability)

### WP-CLI

```
wp dzn-config catalogue --user=<administrator>
wp dzn-config get <key> --user=<administrator>
wp dzn-config validate --values='{"content.home.cta_label":"…"}' --user=<administrator>
wp dzn-config draft --values='{…}' --reason='…' --user=<administrator>
wp dzn-config publish --values='{…}' --reason='…' --idempotency-key=<64hex> --expected-versions='{…}' [--confirm-sensitive] [--dry-run] --user=<administrator>
wp dzn-config history <key> --user=<administrator>
wp dzn-config restore <key> [--version=<n>] --reason='…' [--dry-run] [--confirm-sensitive] --user=<administrator>
wp dzn-config pricing --region=US --standard-price='45.00' --introductory-mode=free --reason='…' [--idempotency-key=<64hex>] [--dry-run] [--confirm-sensitive] --user=<administrator>
wp dzn-config notification --event=<key> --locale=fa-IR --subject='…' --body='…' --reason='…' [--idempotency-key=<64hex>] [--dry-run] [--confirm-sensitive] --user=<administrator>
```

Every command requires `--user` and checks capability with `user_can` before acting; output is
JSON. `--dry-run` performs validation/preview without writes. Pricing/notification commands
enforce their delegated capabilities and use their canonical services.

## Config-first operating rule

When Hamed requests a supported operational change (homepage wording, email copy, dashboard label,
approved visual token, announcement, reminder interval, translation, prospective regional price,
eligible feature toggle, restore previous configuration, etc.), execute the authorised
Configuration Centre/REST/CLI operation recorded in the audit trail instead of starting a source
branch/PR/deployment. Source development remains required for business logic, executable policies,
schemas/migrations, auth/permissions, financial calculations, provider delivery infrastructure,
new code/config surfaces or anything outside the validated catalogue. Never edit production config
tables directly.

## Storage and migration

Migration `101_configuration_centre` (schema `65`) adds four InnoDB tables:
`dzn_configuration_values`, `dzn_configuration_versions`, `dzn_configuration_drafts` and
`dzn_configuration_commands`. Installation is additive/idempotent, verified by
`Migrator::verify_configuration_centre_schema()` (tables, columns, InnoDB, unique `(config_key,
version)` and operational indexes). Existing options/data remain untouched; absence of a value
falls back to the catalogue default, preserving existing production behaviour. Notification copy
and regional pricing remain in their existing canonical tables/services.

## Tests and verification

- `php platform/tests/configuration-centre-unit.php` — catalogue/validator safety and service
  lifecycle with an in-memory repository: private drafts, preview, atomic publish, idempotency,
  stale concurrency conflict, sensitive confirmation, logo validation, append-only history,
  restore-new-version, defaults, search, refusal codes.
- `php platform/tests/configuration-centre-contract.php` — source contract for UI/nonces/caps,
  REST/CLI permission and dry-run/idempotency/audit paths, canonical notification/pricing
  delegation (no duplicate stores), theme/portal/homepage/worker hooks, no executable editors or
  inline JS handlers, migration 101/schema 65/capabilities and acceptance keys.
- Both run in the `PHP source contracts` job of `.github/workflows/pr-runtime-gate.yml`.

## Limitations / deliberate boundaries

- Policy wording is stored and editable but is not automatically injected into existing legal
  pages by this change (avoiding silent production policy-content changes); executable policies
  remain in their canonical services.
- Pricing edits via the centre update standard/introductory regional price bundles only;
  promotions, course catalogue and instalments stay in Finance. Accepted snapshots are immutable.
- Notification quick edit covers canonical email copy; other channels/provider mapping/Meta
  approval remain on the full Notifications workspace.
- Editing an announcement with plain text/safe link is supported; arbitrary HTML/JS/CSS is not.
- Local host verification did not run Docker/MariaDB runtime suites; CI provides full runtime
  coverage and the existing migration verifier runs on deployment.

## Rollback

- Operational values: publish/restore a previous configuration version (audited, no deploy).
- Code/schema rollback: revert the Phase 2 PR via normal governance. Migration 101 is additive
  (new tables only, no destructive alteration), so previous code keeps working; do not drop
  configuration tables operationally without a guarded export/restore procedure.


## Hardening and concurrency guarantees (RCA Phase 2 review)
- Admin, REST and WP-CLI require an explicit strict confirmation (`true` or `1`), reason, and canonical delegated capability for notification/pricing publication; dry runs validate drafts, expected versions and confirmation requirements without writing.
- Regional pricing edits use the canonical single-region `RegionalPricingService::saveRegion()` path so other regions' modes and prices are never rewritten; the region must exist in `RegionalPricingRule::REGIONS`.
- Publication commands are idempotent per operation, actor and payload, serialized by a database advisory lock around the transaction; stale versions are refused.
- Restoring an already-active value still appends a new immutable version and audit record.
- Pricing and notification publications write a central `dzn_platform_audit_events` record carrying the operator reason and idempotency key in addition to their canonical authority ledgers.
- Production student/teacher portals read published announcements; teacher announcements carry the canonical state shape; public notices render only on the front page and announcements inherit the banner style when no item style is set.
- New capabilities `dzn_view_configuration`, `dzn_manage_configuration`, `dzn_publish_configuration` are registered in `PermissionRegistry` and `StaffAccessService` (publish is sensitive); administrator-only grants remain the default.
- Migration 101 four configuration tables are classified as preserved configuration in the go-live purge table contract.
