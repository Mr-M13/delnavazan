# DZN-ORP-001 — Meta Pixel Conversions API discrepancy investigation (read-only)

**Date:** 2026-12-23
**Status:** Read-only investigation in progress; external evidence required; no Conversions API implementation created
**Related finding:** `ORP-DATA-002` (P2, potential risk) in [`08-AUDIT-FINDINGS.md`](08-AUDIT-FINDINGS.md)
**Authorising instruction:** Administrator approval 2026-12-23, corrective work item 3 ("Investigate the CAPI discrepancy", read-only; do not create a new CAPI implementation; escalate if administrator access or external evidence is required).

## 1. Question

Why does Meta Events Manager report a connected Conversions API (CAPI) source for dataset `888269353885959` when no corresponding implementation has been identified in the repository?

## 2. Repository and public evidence gathered (read-only, 2026-12-23)

### 2.1 Current repository and history

- Search of the current tree and git history for Meta Conversions API markers (`graph.facebook.com/*/events`, `test_event_code`, `action_source`, `data_processing_options`, `fbp`/`fbc` server-side use, Meta access-token conversion senders, `capi`) found no Meta CAPI endpoint, sender, token use or event payload implementation.
- The only Meta advertising integration is browser-side `platform/src/Integrations/MetaPixel.php` (introduced by PR #833 / commit `88c5c5e8`, canonical block adjustment `79d60d93`). Its only events are `PageView` and post-success `Lead`. It deliberately implements no server-side CAPI and contains no server token or customer-information parameters.
- `graph.facebook.com` usages in repository source are WhatsApp messaging/template/group APIs only (`MetaWhatsAppAdapter`, `MetaWhatsAppTemplateDiscoveryService`, `WhatsAppGroupClient`, `IntegrationTestRunner`), not conversion events. The guarded Meta WhatsApp template workflow uses only `META_ACCESS_TOKEN`/`META_WABA_ID` for template list/create, not CAPI.
- `platform/src/Integrations/ChatGptAdsConversionWorker.php` is a server-side **OpenAI Ads** conversion worker (`https://bzr.openai.com/v1/events`, `appointment_scheduled`, PR #625 history / commits `01d7aabb`, `39a3a9bf`, `ab96b98c`), not Meta Conversions API. Its provider, payload and event ID format (`dzn-intro-…`) are unrelated to Meta dataset `888269353885959`.
- No repository branch/history file matching `MetaPixel|meta-pixel|CAPI|facebook|MetaConversions|Pixel` contains a Meta CAPI sender; historical Meta Pixel versions only emitted the browser snippet/noscript fallback.

### 2.2 Public production observation (unauthenticated)

- `https://delnavazan.com/` fetched on 2026-12-23 (HTTP 200, Cloudflare edge `cf-cache-status: DYNAMIC`, HTML 113,019 bytes). The HTML contained:
  - the existing browser-side Meta Pixel snippet for dataset `888269353885959` (`fbq(`, `connect.facebook.net/en_US/fbevents.js`, `www.facebook.com/tr?id=888269353885959&ev=PageView&noscript=1`, `window.dznMetaPixel`);
  - no Google Tag Manager/`gtag(` script, no `dzn_marketing_consent` cookie setter, no `dzn-meta-pixel-id` meta tag (that tag belongs to the corrective branch not yet deployed), and no server CAPI endpoint in page source;
  - public scripts limited to the theme JS, Cloudflare email-decode static script and no marketing tag manager.
- Browser network capture on the same homepage observed `static.cloudflareinsights.com/beacon.min.js`, `connect.facebook.net/en_US/fbevents.js`, `connect.facebook.net/signals/config/888269353885959…`, `https://www.facebook.com/tr/`, `https://ipwho.is/` and an unidentified external `POST https://k6-e4e4123be8e54363900a90353991ca93.ecs.us-west-1.on.aws/events?cee=no`. The last endpoint is not present in repository source and has **not** been established as Meta CAPI or as related to dataset `888269353885959`; it is recorded as an external telemetry observation requiring operator/CDN evidence if relevant.

### 2.3 What the repository can and cannot prove

Repository evidence proves only that **this repository does not contain a Meta CAPI implementation or send Meta conversion events**. It cannot prove what external WordPress plugins/mu-plugins, edge/Cloudflare features, tag managers, hosting/vendor integrations, manually configured Meta CAPI Gateway/partner connections or historical external systems do with dataset `888269353885959`. No secrets, tokens or production admin data were read or copied. The in-app browser narrative `wp-admin` route redirected to the public login page with no authenticated administrator session, so Meta Events Manager and production plugin lists could not be inspected directly by this session.

## 3. Plausible explanations to verify (not findings yet)

1. A separate active WordPress plugin or must-use plugin (not in this repository) implements Meta Conversions API and uses the same dataset/pixel id.
2. A tag manager/edge integration (Cloudflare Zaraz/Workers/other CDN or hosting integration) or a Meta partner/CAPI Gateway connection is configured server-side.
3. Meta Events Manager's "connected" indicator reflects a legacy/other-domain setup, a partner connection, or a pixel/dataset association not created by this plugin; exact warning semantics need Meta-side evidence.
4. An unrelated endpoint (for example the unidentified `k6-…on.aws` POST) is external telemetry rather than Meta CAPI; this must not be labelled CAPI without evidence.

## 4. Required administrator/Meta read-only evidence (escalated)

Please provide or authorise an operator with administrator/Meta Business/Cloudflare access to gather (read-only; never paste token values):

1. **WordPress active extensions (names/versions only):** Admin → Plugins (active + must-use plugins), or a read-only operator WP-CLI report such as `wp plugin list --status=active --fields=name,title,version,status` and a names-only JSON of `active_plugins` plus `array_keys(get_mu_plugins())`. Note any Meta/Facebook/Pixel/CAPI/tag-manager plugin.
2. **Relevant settings presence only (no values):** whether options/constants named for Meta/Facebook/Pixel/CAPI/fbp/fbc/CAPI Gateway/test-event exist in `wp_options`/`wp-config.php` (report names/booleans, never token or secret values).
3. **Meta Events Manager (dataset `888269353885959`):** Data Sources → connected sources (Pixel/CAPI/partner integrations, connection dates/status), the exact outstanding warning text/screenshot, diagnostic details, recent event history (event names, channels, source, test/production), and whether any other domain/app shares the dataset.
4. **Meta Business Manager / CAPI Gateway:** partner integrations, Conversions API Gateway or manual setup records, token creation/rotation dates (not token values), system-user/app associations.
5. **Edge/tag manager/CDN:** Cloudflare Zaraz/Workers/Insights (or other CDN/hosting panel) tracking/CAPI modules, Google Tag Manager/server-side containers, any vendor-managed Meta integration.
6. **Historical/host evidence:** any outbound server requests to `graph.facebook.com/.../events` or CAPI endpoints in authorised read-only server/edge logs, and any removed/out-of-repo deployment notes or prior vendor setup. Do not provide credentials or raw customer data.
7. **Temporary disable confirmation:** operator action in **Settings → Integrations → Meta Pixel** (uncheck *Load the Meta Pixel on the public marketing site* and save) while corrective PR #1317 is pending; this session could not perform it because no authenticated admin session exists. Expected temporary impact: Meta stops receiving browser PageView/Lead signals, attribution/campaign optimisation may be incomplete and Events Manager may show a gap/warning; essential academy booking/portal functions are unaffected.

## 5. Disposition

- `ORP-DATA-002` remains **OPEN / POTENTIAL_RISK P2**; no CAPI implementation was created and no production change was made by this investigation.
- The corrective PR #1317 (consent-first Meta Pixel gate; merged `e346373e`, deployed run `51317356463` at 2026-12-23T11:12:12Z) preserves the explicit no-server-CAPI boundary. Post-deploy public HTML/network check confirmed only the consent-gated browser config/controller and no repository/server CAPI endpoint.
- Escalated to Academy Administrator / operator for the evidence in §4; update this document and `ORP-DATA-002` when evidence is received. Do not downgrade/close the finding on repository evidence alone.
