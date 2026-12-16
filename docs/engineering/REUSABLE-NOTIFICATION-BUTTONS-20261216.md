# Reusable notification CTA buttons — 2026-12-16

This document describes the reusable call-to-action (CTA) button surface added to the notification
system: an authored `[button]` shortcode, validated at parse time before any recipient values enter
the template, rendered per channel, and persisted for the portal inbox.

## Feature

Authors may place one or more CTAs in a notification body:

```
[button url="{{portal_url}}" style="primary"]ورود به حساب کاربری[/button]
[button url="https://wa.me/61413413004?text=%D9%84%D8%BA%D9%88%20..." style="whatsapp"]درخواست لغو کلاس آشنایی[/button]
```

Supported surface:

- **Destination**: either a catalogue URL placeholder for the event/channel (e.g. `{{portal_url}}`,
  `{{attendance_review_url}}`), or a static HTTPS URL. Percent-encoded Persian text and query
  strings are preserved verbatim.
- **Styles**: `primary`, `secondary`, `whatsapp`, `payment`, `success`, `danger`, `neutral` —
  mapped to the existing `CommunicationDesignTokens` palette.
- **Alignment**: `right`, `center`, `left` (defaults follow the channel's direction: `right` for
  RTL, `left` for LTR). The website channel renders an `align` attribute on the wrapper.
- **Multiple buttons** in one body are supported and keep their authored order.
- **Editor**: the notification editor gains an Insert/Edit button form (label, destination —
  placeholder or static HTTPS URL —, style, alignment, live example swatch, insert/update).
  Previews show desktop email, mobile email, the portal-native representation and the plain-text
  alternative. The WhatsApp channel shows the Meta-approved template instead of a free-form
  button editor.

## Channel rendering

- **Email (desktop + mobile)**: a bulletproof table button (44px target via line-height and
  padding) inside the shared branded shell; authored buttons replace the legacy single footer CTA
  for that message. The plain-text alternative (AltBody) renders each button as its label followed
  by its URL.
- **Portal website**: native accessible RTL button using the theme's `dzn-button` control with a
  minimum 44px target; message HTML is persisted and escaped on display through `wp_kses_post`.
- **SMS**: text-only — the label followed by the URL (no markup).
- **Meta WhatsApp**: never accepts authored buttons. WhatsApp bodies must be part of a
  Meta-approved template; the editor explains this and shows the reviewed template mapping.
  Existing approval/consent behaviour is unchanged.

## Security rules (enforced at parse and on save)

- Non-HTTPS destinations are rejected (`https://` required).
- Script schemes, userinfo (`user:pass@`), whitespace, braces, quotes and oversized (>2048) URLs
  are rejected.
- Labels are plain text: HTML in a label is rejected, and labels are re-validated after variable
  substitution (injected tags are stripped, then an empty result is rejected).
- Attributes are restricted to `url`, `style`, `align`, once each; nested or malformed markers are
  rejected with a guidance message.
- Placeholders must come from the event/channel's catalogue contract. `claim_url`/`join_url` are
  refused on non-email channels, and the website inbox refuses bodies containing private
  invitation/join placeholders at all.
- Failures use the existing notification validation policy (`NotificationTemplateValidationException`);
  no URL or content is logged.
- Persisted portal button parts are re-validated on render: malformed rows degrade to the plain
  text body rather than throwing.

## Admin guidance (documented, not machine-enforced)

Buttons navigate only. There is no general action vocabulary (pay, cancel, RSVP): semantics that
require a server-side effect must go through existing first-party, read-only flows — the portal
link for the learner, the WhatsApp business line for cancellation (which only contacts the
business, it does not open or mutate a booking request) — or a new approved flow. An arbitrary
external HTTPS link cannot be verified as a safe action, so authors must only point buttons at
destinations that navigate.

## Pilot

`booking.confirmed.student` (Persian, email) now uses the authored copy requested by the owner:
portal button (`{{portal_url}}`, primary) and WhatsApp cancellation button (static encoded
`wa.me` URL, whatsapp). Other channels, locales and published versions are untouched; there is no
bulk migration.

## Data

- New `button_parts MEDIUMTEXT NULL` column on `dzn_portal_notifications` (migration
  `100_portal_notification_buttons`, schema version 64). Existing rows keep the plain text body;
  nothing is migrated or rewritten.
- Only structured, validated data is persisted. Display escapes everything.

## Tests

- `NotificationButtons` parse/reject/resolve/render unit coverage lives in
  `platform/tests/notification-management-unit.php` (section 13): nested/unknown/duplicate
  attributes, invalid styles and alignment, non-HTTPS and script destinations, HTML labels,
  unknown placeholders, substitution-time rejection, escaped email/portal markup, malformed
  persisted parts, percent-encoding preservation.
- Pilot assertions cover the ordered CTA anchors, no duplicate footer CTA, the Persian labels and
  the exact destinations in both HTML and plain text.
- Existing notification contracts (management, copy registry, copy integrity, readiness, preview,
  brand, waiting list, navigation) all pass unchanged or with the pilot's new label expectation.

## Limitations

- Container parity was not verified: checks ran on native PHP 8.3 with the CI extensions
  (`tools/ci/check.sh doctor`). The PR runtime gate is authoritative.
- No live sends: previews are synthetic (`.invalid` domains) and test delivery renders through the
  same production renderer with a recording `wp_mail`.
- Meta-approved template bodies are not re-rendered locally; the provider authority stays the
  source of truth for WhatsApp.
- Free-form WhatsApp CTAs remain unsupported by design (approved Meta templates only).
