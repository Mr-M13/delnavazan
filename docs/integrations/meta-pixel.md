# Meta Pixel (Facebook & Instagram ads)

Browser-side Meta Pixel for the public marketing site. It is **off by default** and appears in
**Settings → Integrations → Meta Pixel** (protected route `dzn-integration-meta-pixel`). Loading and
events are **consent-first and default-deny**: Meta's script, advertising cookies and events are
never created until a visitor explicitly accepts marketing consent in the site's built-in Cookie
settings controls.

## Scope

| Event | When | Data |
| --- | --- | --- |
| `PageView` | After affirmative marketing consent is accepted on an eligible public page | None beyond the normal Meta Pixel request |
| `Lead` | Once after a successful public introductory booking response (`theme/assets/js/booking.js`), keyed by the server-issued `REQ-…` booking reference | `content_name=intro_booking_request`, stable `eventID` = booking request reference |

Deliberately **not** implemented:

- Advanced matching or any customer-information parameter (name, email, phone, country, IP, user agent).
- Server-side Conversions API delivery. That needs a business access token, customer-information
  parameters and a separate privacy review; it is a later phase.
- Attribution storage (`fbc`, `fbp` values read by the platform), offline events, value/currency, historical backfill or additional conversion events.
- Tracking signed-in portal users, administration requests, feeds, previews, non-public hosts or robots.

## Consent-first loading

1. **Default denial.** `MetaPixel.php` only emits a non-executable public configuration meta tag
   (`<meta name="dzn-meta-pixel-id">`) on eligible anonymous public pages. It never prints
   `fbevents.js`, `fbq('init')`, `PageView` or the legacy `<noscript>` pixel image.
2. **Affirmative gate.** `theme/assets/js/consent.js` reads `dzn_marketing_consent`; only the exact
   value `accepted` allows loading `https://connect.facebook.net/en_US/fbevents.js`. An absent,
   `denied`, `false`, `0`, `no`, unknown or withdrawn value leaves Meta completely unloaded: no
   external script request, no `_fbp`/`_fbc` cookie and no event transmission.
3. **Accessible controls.** `theme/inc/consent.php` renders a non-modal first-visit banner and a
   native `<dialog>` Cookie settings control with Accept, Reject, Withdraw consent and Close
   actions, reachable from the footer policy links. Controls work without blocking booking or
   portal functionality.
4. **Reject/withdraw.** Reject or Withdraw writes `dzn_marketing_consent=denied`, removes `_fbp`
   and `_fbc` from the current host/parent domain where possible, suppresses the helper and, on
   the next page load, prevents Meta's loader from being emitted again. When the provider script
   already executed, withdrawal first sends its `consent`/`revoke` command through
   `fbq.callMethod`, then removes the injected loader element and replaces both `window.fbq` and
   `window._fbq` with a frozen, non-configurable inert function so a late or background provider
   callback cannot re-attach or queue more events. Withdrawal propagates to other open documents on
   the same origin through `BroadcastChannel`, with a `localStorage` storage-event fallback; each
   receiving document performs the same provider revoke, loader removal, cookie deletion and
   helper shutdown. Already-sent requests cannot be recalled, and a third-party script that has
   already been fetched or executed cannot be forcibly killed by page JavaScript; the revoke
   command, removed loader, locked global and cross-document propagation are best-effort browser
   controls. If a browser blocks those APIs, closing/reloading the page remains the strongest
   containment. A fresh page load is required to re-enable a pixel that was already loaded and
   then withdrawn.
5. **Accept.** Accept writes `dzn_marketing_consent=accepted` (180 days) and loads the pixel
   immediately without reloading the page, so an in-progress booking form is not cleared.
6. **Server eligibility.** The configuration meta tag is emitted only when the integration is
   enabled with a valid 5–20 digit pixel id, the request is not admin/AJAX/cron/REST/feed/preview/
   Customizer/robots, the visitor is not signed in, `home_url()` is a public host (default
   `delnavazan.com` and `www.delnavazan.com`, filterable with `dzn_meta_pixel_public_hosts`), and
   the `dzn_meta_pixel_should_render` filter has not vetoed it.
7. **Filter veto.** `dzn_meta_pixel_consent_granted` may return `false` to veto an already accepted
   cookie, but returning `true` cannot manufacture consent without the accepted cookie.

## Lead event

`theme/assets/js/consent.js` exposes only `window.dznMetaPixel.trackLead(reference)`. It:

- validates the server-issued booking reference (`REQ-` + 26-character UID alphabet);
- sends only `Lead` with fixed `content_name=intro_booking_request` and `eventID` = reference;
- records each sent reference in a one-shot set so repeated calls for the same reference are
  ignored, while the `eventID` gives Meta its own deduplication key;
- returns `false` and sends nothing before consent, after withdrawal, before the pixel is loaded
  or for an invalid reference.

`booking.js` invokes it only after `response.ok && result.success && result.request_reference` from
the public booking-requests endpoint. Failed, refused or replayed submissions never create a Lead;
the tracking call is wrapped so it can never interrupt the booking confirmation flow. No generic
`track()` helper or additional event name is exposed.

## Privacy obligations before enabling

Meta may set advertising cookies such as `_fbp` and `_fbc` only after acceptance. The cookie-policy
and privacy-policy drafts
(`platform/content/legal/cookie-policy.html`, `platform/content/legal/privacy-policy.html`) describe
this optional use, the built-in Cookie settings controls and withdrawal, and remain **drafts**
subject to owner/legal review before publication. Publication is a separate manual action; never
publish a draft as part of a code deployment.

## Verification and limits

- The unit/contract suites prove the PHP configuration gates, default-deny cookie semantics,
  consent UI markup, client-side loading gate, no script/cookie/event before consent,
  accept/reject/withdraw behavior, provider-double revoke/loader-removal/locked-global behavior,
  withdrawal during load and after init, two-document BroadcastChannel/storage propagation,
  one-shot Lead dedupe and fixed payload. They use synthetic local fixtures and make no Meta
  request.
- Local admin validation checks only pixel id format and the enable switch; it never contacts Meta
  and proves configuration, not delivery or attribution.
- A successful request to Meta is not proof of attribution. Meta Events Manager Test Events,
  browser network inspection and the published policy copy are the post-deployment verification
  surfaces.

## Operations

- **Temporary disable:** in **Settings → Integrations → Meta Pixel**, untick *Load the Meta Pixel on
  the public marketing site* and save. This uses the existing authorised admin-post control and
  takes effect on the next page load. Record the expected impact: Meta stops receiving browser
  PageView/Lead signals, ad attribution and campaign optimisation may be incomplete, and Events
  Manager may show a gap or warning until re-enabled; essential academy booking/portal functions
  are unaffected.
- After deployment, verify from a signed-out public page: no `fbevents.js`/`_fbp`/`facebook.com/tr`
  request before acceptance; Accept loads PageView; Reject/Withdraw sends provider consent revoke,
  removes the loader and leaves no Meta script/cookie after reload; a second open tab stops
  receiving events; booking/portal flows still work. Use synthetic booking data only if a Lead
  check is required in an approved test environment.
- The status card on **Settings → Integrations** shows enabled/configured state, affirmative
  consent mode and the last local validation only.
- No server-side Conversions API implementation exists in this repository. Any external report of
  a connected CAPI source is tracked by the ORP read-only investigation; do not create a new CAPI
  implementation during this corrective work.

## Tests

```bash
php platform/tests/meta-pixel-unit.php
php platform/tests/meta-pixel-consent-contract.php
node platform/tests/meta-pixel-consent-unit.js
php platform/tests/integration-control-plane-contract.php
php platform/tests/legal-pages-contract.php
```

All five commands are wired into the required `PHP source contracts` job (`pr-runtime-gate.yml`).
