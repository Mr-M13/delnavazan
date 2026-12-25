# DZN-ORP-001 — Consolidated legal and privacy decision brief (2026-12-24)

**Prepared for:** Academy Administrator (owner/business decision) and legal/privacy adviser.
**Purpose:** present the three open legal/privacy decisions in plain language (not finding IDs alone), with current implementation/policy, discrepancies, options, recommendations, implications, minimum implementation and legal-review need. **No policy page was published or edited by this brief.** This is not legal advice.

**Administrator decision update (2026-12-25):** the Academy Administrator approved **A-15.1** (prepare/align corrected privacy and cookie drafts; publication conditional on legal/privacy review; verify actual Meta Pixel affirmative-consent enforcement and accuracy of published disclosures; use authorised process to temporarily disable affected tracking if compliance cannot be achieved promptly; no unreviewed legal claims), **A-15.2** (tiered retention policy direction rather than universal 25 years; separate requirements prepared in [`30-TIERED-RETENTION-POLICY-REQUIREMENTS-20261225.md`](30-TIERED-RETENTION-POLICY-REQUIREMENTS-20261225.md); final periods/publication subject to legal/privacy review; maintain Meet capture/transcription containment until affirmative consent and withdrawal enforcement verified), and **A-15.3** (remove unnecessary browser-side `ipwho.is`/equivalent external lookup; prefer stored/manual/local privacy-preserving alternative; preserve pricing/currency/experience; minimum change with regression/browser verification; no new external dependency). Verification recorded in `31` §4 confirms the deployed Meta Pixel implementation enforces affirmative consent (default-deny, pixel loader only after `dzn_marketing_consent=accepted`, withdrawal cleanup, tests pass), while published `/privacy-policy/` and `/cookie-policy/` still serve old v1.0-draft content stating no advertising pixel/analytics exists; the mismatch remains open, legal review/publication is required, and temporary Pixel disable through the authorised operator/admin path is recommended until publication (no approved config-change workflow/authenticated admin session available to this session; tracked as operator/Administrator action). No unreviewed policy was published; `ORP-GOV-006`, `ORP-GOV-004` and `ORP-SEC-004` remain OPEN.

---

## Decision 1 — Published website policies vs the live consent-gated Meta Pixel (`ORP-GOV-006`)

### Current implementation and published policy

- Current production (as of 2026-12-25) serves `main-21660cea110f` (production SHA `21660cea110f0a801aebec3ca53ba2ec407e0e7e`, deploy run `51660893841`; when this brief was prepared on 2026-12-24 production served `main-b39bcf2dacb4` / SHA `b39bcf2dacb4cf9695073d63d160100b2c610520`); the approved Meta Pixel corrective PRs #1317/#1319 remain deployed historically (PR #1317/#1319 were releases at `main-e346373ed42c`/`main-3ab36b69fe53`). Public pages emit only a non-executable pixel-id meta tag; the Meta loader/events load only after affirmative marketing consent (`dzn_marketing_consent=accepted`). Absent/denied/withdrawn consent prevents script/cookie/event creation; banner and Cookie settings provide Accept, Reject, Withdraw and Close; withdrawal clears `_fbp`/`_fbc` and neutralises the loaded helper. Only `PageView` and one `Lead` after a successful booking request are sent (booking reference as event ID; no personal data/advanced matching). Server-side Meta Conversions API is not implemented in this repository.
- **Published** `/privacy-policy/` and `/cookie-policy/` are still the older pages that state no advertising pixel/tracker or consent platform exists and describe opt-out-only behavior.
- Updated **draft** sources `platform/content/legal/privacy-policy.html` and `cookie-policy.html` (version `1.2-draft-2026-12-23`) correctly describe Meta Pixel, affirmative consent, withdrawal, cookies and data minimisation, but are **unpublished** pending owner/legal review. Updated policy typography/layout was deployed in #1319 without changing published content.

### Identified discrepancy

The published legal notices contradict the live data processing and user controls. They tell visitors that Meta Pixel/consent mechanism does not exist when a consent-gated pixel is active and capable of loading after consent. This is a confirmed transparency/accuracy defect in live public notices, not merely a source wording issue. No evidence of unauthorised data disclosure beyond the consent-gated Pixel was found; whether an external Conversions API connection in Meta Events Manager exists is a separate operational-evidence item (`ORP-DATA-002`, not decided here).

### Available options

1. **Approve and publish corrected drafts after legal review (recommended).** Keep the deployed default-deny Pixel; publish the updated privacy/cookie pages through the existing legal-page provisioning process; verify live pages and public behavior.
2. **Temporarily disable Meta Pixel in the Integrations settings while legal review/publication completes.** This removes the live processing but does not fix the outdated policy text; it also reduces advertising measurement until re-enabled. Operator-only change (no session production mutation).
3. **Leave current pages and pixel unchanged.** Not recommended: the published notice/processing mismatch remains.

### Recommended option

**Option 1, with Option 2 as an operator risk-reduction measure if legal review/publication cannot complete promptly.** Publishing the corrected notices aligns the public disclosures with the already-deployed consent-first behavior and preserves the approved measurement setup. Enablement must continue to respect the existing default-deny consent controls and the pending operator check that published notices describe the use (the admin screen already warns this before enabling).

### Privacy, operational and legal implications

- **Privacy:** accurate transparency and consent disclosure; visitors can understand the optional marketing purpose, cookie names, withdrawal and data sent to Meta. Keep `PageView`/`Lead` data minimisation (no personal data/advanced matching).
- **Operational:** publication is a content change through the existing legal provisioning/publishing path; no schema/code change; post-publication live verification needed. If Option 2 is used, disabling affects ad measurement only, not booking/portal/classroom behavior.
- **Legal:** current published text risks non-compliance with privacy/consent transparency obligations (Australian Privacy Act and applicable overseas rules); legal review should confirm wording, retention, controller identity, overseas processing/disclosure (Meta), cookie rules and complaint paths. This is not legal advice.

### Minimum corrective implementation

1. Owner/legal review and approval of the updated `privacy-policy.html` and `cookie-policy.html` drafts (and any linked retention/legal-entity wording).
2. Publish through the existing approved legal provisioning/publishing process; do not overwrite by direct DB edit.
3. Verify live `/privacy-policy/` and `/cookie-policy/` content matches approved drafts and includes Meta Pixel/consent/withdrawal/cookie disclosures.
4. Keep default-deny loader and existing cookie settings; record legal review/publication evidence and retain `legal-pages-contract.php` checks.

### Is external legal review required?

**Yes — recommended/required before publication for an Australian academy with international students.** At minimum owner/legal review; professional legal advice is appropriate for privacy-policy wording, overseas disclosure (Meta), cookie-consent standard and complaint handling. If the Administrator temporarily disables Pixel first, publication can follow legal review without ongoing live contradiction.

---

## Decision 2 — Recording and research retention/legal wording (`ORP-GOV-004`)

### Current implementation and published policy

- Class recording is now under **consent-first containment** (Administrator policy 2026-12-24; implementation PR #1334 merged `81108f14` and deployed run `51584437392`, convergence remediation PR #1335 `2c54cb5a` and PR #1339 `b39bcf2d`, deployed run `51608141765` build `main-b39bcf2dacb4`, subsequently included in current production `main-21660cea110f`; final read-only diagnostic `51609878090` confirmed upcoming window 61 total / 0 configured / 61 disabled with 56 `recording_disabled` events, and diagnostic `51704160261` on `main-21660cea110f` confirms consent_first/upcoming 0 configured / 61 disabled with `provider_control_verified=false`): affirmative current Student/guardian and Teacher consent required; missing/declined/unverifiable consent prevents recording; withdrawal stops future capture/authorisation; Meet automated recording/transcription is disabled until provider withdrawal controls are verified (`provider_control_verified=false`; provider capability remains unverified). Research/AI use is a separate opt-in purpose.
- The legal draft `platform/content/legal/recording-and-ai-policy.html` (version `1.1-2026-11-27`) still states recording is active by default and not optional, and states recordings/metadata/backups are retained **25 years**; it expressly says the full legal entity name, exact legal basis for the 25-year retention and backup-deletion procedure require owner and legal-advisor confirmation.
- Public project copy has a bilingual conflict: Persian `theme/template-parts/recording/project-copy.php:88` says **ten-year** retention while English `:186` says **25-year** retention. The updated privacy draft also states 25 years for recordings/metadata; policy/legal drafts are unpublished.
- The existing recordings/archive control plane has retention/review/deletion mechanisms (short recordings <5 min removed from Drive after verified artifact; processed recordings archived to Mbox then original Drive deleted; legal-hold support; withdrawal disposition for retained recordings). These technical mechanisms do not by themselves decide the policy retention period.

### Identified discrepancy

Bilingual public copy gives conflicting retention durations (ten vs 25 years); the recording policy itself is not legally finalised and has not been updated from the previous default-on wording to the approved consent-first policy; the legal basis/entity/backup-deletion basis is explicitly unresolved. Pending legal review, publishing or relying on either wording risks misleading students/guardians and inconsistent operational retention expectations.

### Available options

**Historical note (superseded 2026-12-25 by approved A-15.2):** the options and recommendation in this Decision 2 section predate the Administrator's A-15.2 direction. A-15.2 approved a **tiered retention policy direction rather than universal 25-year retention** and stated that existing 10-year/25-year wording is not assumed legally appropriate. Refer to [`30-TIERED-RETENTION-POLICY-REQUIREMENTS-20261225.md`](30-TIERED-RETENTION-POLICY-REQUIREMENTS-20261225.md) for the current seven-category requirements; final periods and public policy publication remain subject to legal/privacy review. The options/recommendation below are retained only as historical context.

1. **Adopt one documented retention period across all languages/policies; recommended: commission legal review of 25-year retention for lesson recordings/metadata/backups, with a defined deletion/backup procedure and consent-first wording, unless the owner directs a shorter period.** If legal advice recommends a shorter period (e.g., 10 years), adopt that single period everywhere and adjust archive/retention configuration.
2. **Adopt ten-year retention** (aligning Persian copy) and update English copy, privacy/recording drafts and retention procedures accordingly.
3. **Tiered retention** (e.g., shorter raw/working copies, longer archived copies; shorter for withdrawn/declined or ceased relationships subject to legal obligations) with explicit per-category periods.
4. **Defer decision and leave copy/policy unchanged** — not recommended; conflicts and outdated default-on statements remain and must not be published.

### Recommended option

**Historical pre-A-15.2 recommendation (superseded by approved A-15.2 tiered direction, see `30`):** **Option 1 (single approved period, with legal review; default working assumption 25 years only if legal adviser confirms it and operationally supports backup deletion/legal hold)**. Also update the recording legal policy to the approved consent-first model, including: affirmative consent, withdrawal before/during class, provider limitations for Meet (automated capture disabled until compliant), optional separate research/AI use, authorised guardian access, access/security, retention/deletion and legal-hold/backup limitations. Adopt a single copy/policy source of truth so Persian and English cannot diverge again.

### Privacy, operational and legal implications

- **Privacy:** longer retention increases privacy exposure and deletion obligations; shorter retention reduces storage/exposure but may limit dispute/quality review. Guardian/minor consent and withdrawal expectations must match the policy.
- **Operational:** retention choice affects archive/Mbox retention rules, Drive deletion, backup retention, legal holds and restoration procedures; the archive deletion mechanism must align with the approved duration (currently policy and technical defaults may not be aligned). Meet provider limitation and receipt of recordings must be accurately described without claiming unsupported capability.
- **Legal:** retention of children’s/students’ lesson recordings, overseas storage (Pi/Mbox/Drive), backup deletion and legal-hold exceptions need legal review under applicable privacy/record-keeping law; legal entity/contact/controller details must be confirmed. This is not legal advice.

### Minimum corrective implementation

1. Administrator/legal decision records one retention period (and any tier/legal-hold/backup exceptions) and the responsible legal entity.
2. Update `recording-and-ai-policy.html` (including consent-first policy and provider limitation), `privacy-policy.html` retention statements, both `project-copy.php` languages and any consent notices/UI copy to the same approved facts; align `LegalPageProvisioner`/theme legal version metadata and add a consistency contract test.
3. Configure/verify archive retention, backup pruning and legal-hold/withdrawal deletion procedures against the approved period; document backup-deletion limitations transparently.
4. Publish reviewed legal policies only through the approved provisioning/publication process and verify live pages.

### Is external legal review required?

**Yes — recommended/required** for retention duration/basis, legal entity, children’s/guardian consent, backup deletion and international storage. At minimum owner/legal-advisor review; professional legal advice should confirm whether 25 years (or another period) is justified and how withdrawal/erasure interacts with backups and legal holds.

---

## Decision 3 — Third-party browser geolocation lookup (`ORP-SEC-004`)

### Current implementation and published policy

- `RegionalPricingService::publicConfig()` returns a hardcoded `detectUrl='https://ipwho.is/'`; theme helper `theme/inc/pricing.php` calls that authority and falls back to the same hardcoded endpoint if unavailable. `theme/assets/js/pricing-region.js` checks stored region first; if a valid stored/manual selection exists it skips the initial lookup. Otherwise browser fetches `config.detectUrl` with `cache:'no-store'` and `credentials:'omit'`; it ignores an in-flight response after a later manual selection, but cannot undo the request already sent. Server remains the price authority; no payment/user-entered data is intentionally sent.
- Current legal drafts mention currency/region preference stored locally and general third-party processors (Cloudflare/Meta), but do not clearly disclose the `ipwho.is` browser lookup/overseas IP processing; published policy status remains pending as above.

### Identified discrepancy

Visitors without a valid stored/manual region selection make a browser request to a third-party external service, exposing IP/request metadata and creating an external availability/privacy dependency; privacy notice/consent and production endpoint configuration are not verified; endpoint is hardcoded in two places with no operator disable/config control.

### Available options

1. **Disable the external lookup by default and use manual selection/server-side default; or make it deployment-configurable default-off (recommended).** Users choose region manually or receive a server-authoritative default; no third-party call unless explicitly enabled with a privacy-approved endpoint. Remove the hardcoded theme fallback or make both paths read the same default-off configuration.
2. **Keep a consent-aware external lookup** only after explicit disclosure/consent/approved privacy basis, with endpoint allowlist/config, timeout/failure fallback and server pricing authority.
3. **Self-host/use a local region detection path** (e.g., no geo lookup; country selection; server/CDN-provided approximation) avoiding third-party browser contact.
4. **Retain `ipwho.is` as-is with policy disclosure** — not recommended without privacy/legal review and operator configuration.

### Recommended option

**Option 1 / 3 (default-off; manual selection or server-authoritative default; no hardcoded third-party fallback).** This eliminates the privacy exposure and external availability dependency with minimal user impact, while preserving server-side price authority. If geo-detection convenience is wanted later, enable it only as a consent-aware, deployment-configured, documented endpoint after privacy review.

### Privacy, operational and legal implications

- **Privacy:** default-off removes IP/request metadata disclosure to a third party and reduces cross-border processing disclosure; if retained, requires privacy notice/cookie/consent assessment and vendor review.
- **Operational:** manual selection/local storage already exists; need clear UI default and no regression in pricing display; removal of fallback requires updating both PHP authority and JS/theme paths consistently. Avoids dependency on third-party availability/rate limits.
- **Legal:** default-off greatly reduces privacy-law surface; legal/privacy review should still ensure notices accurately describe any retained storage/processing. If any third-party lookup is retained, DPIA/consent/notice and overseas disclosure review are needed. This is not legal advice.

### Minimum corrective implementation

1. Remove hardcoded `https://ipwho.is/` from both `RegionalPricingService::publicConfig()` and `theme/inc/pricing.php` (or return empty when a new default-off setting is disabled); add an explicit settings/configuration option if enabled later, default off.
2. Update `pricing-region.js` to handle absent/disabled endpoint cleanly, present manual region choice/default, and never issue a request when disabled; keep server price authority.
3. Update privacy/cookie drafts/notices (if lookup retained, disclose purpose/recipient/country/consent; if removed, state no third-party geo lookup is used).
4. Add contract/browser tests: no selection + disabled => no third-party request; stored/manual selection => no request; enabled endpoint config path reads one authority; later manual selection behavior documented.

### Is external legal review required?

**Conditional — if the lookup remains or any third-party geo-processing is retained, yes** (privacy notice/consent/overseas disclosure/vendor assessment). If removed/default-off with no other third-party processing, owner/privacy review of the updated notice is still recommended, but a full external legal opinion is less critical than for Decisions 1–2.

---

## Consolidated recommendation to the Academy Administrator

1. Approve legal review/publication of corrected privacy/cookie drafts (Decision 1) and keep Meta Pixel consent-gated; consider temporary operator disable if publication will be delayed.
2. Direct a single retention/legal-basis decision for recordings and approve updating all bilingual/public/legal wording to the consent-first policy (Decision 2) before publication; do not publish unreviewed legal text.
3. Direct default-off removal of the third-party `ipwho.is` lookup, or approve a deployment-configurable consent-aware alternative only after privacy review (Decision 3).
4. Record decisions with owners and publication verification; keep `ORP-GOV-006`, `ORP-GOV-004`, `ORP-SEC-004` OPEN until implementation/publication/live verification and independent review are complete.
