# Third-party services

Editorial Task Advisor uses external services only according to edition and configuration.

## Freemius

Purpose:
- optional Free SDK opt-in;
- Pro licensing and entitlement;
- account management;
- checkout;
- Premium update distribution.

On the initial Free connection screen, choosing Skip keeps Free available without registering. If you opt in, Freemius can receive your name and email, site URL and installation identifier, site title and language, the plugin, SDK, WordPress and PHP versions, and whether Editorial Task Advisor is active or has been uninstalled. The separate Plugins & Themes List switch starts on. You can turn it off before connecting. When enabled, it allows the SDK to sync the names, slugs, versions and activation status of installed plugins and themes. Pro requires Freemius communication for license/entitlement and Premium update delivery.

- Privacy: https://freemius.com/privacy/
- Terms: https://freemius.com/terms/

## Google Search Console / Google Analytics

Optional read-only editorial evidence when configured. The plugin can operate without Google.

- Terms: https://policies.google.com/terms
- Privacy: https://policies.google.com/privacy
- Google API Services User Data Policy: https://developers.google.com/terms/api-services-user-data-policy

## Optional single-article AI request

The preview stays on this site. Only when an administrator confirms this particular request does the site send the displayed text, writing instructions and model settings to the selected provider over HTTPS, authenticated with that provider’s saved API key. The provider also receives the server’s connection IP and may charge the key owner. Review the exact request and the provider’s policies before sending. A successful response is saved as a separate unpublished draft. If the outcome is uncertain, check the draft list and your provider account before considering a new request.

* OpenAI — Terms: https://openai.com/policies/services-agreement/ Privacy: https://openai.com/policies/privacy-policy/
* Google Gemini — Terms: https://ai.google.dev/gemini-api/terms Privacy: https://policies.google.com/privacy
* Anthropic Claude — Terms: https://www.anthropic.com/legal/commercial-terms Privacy: https://www.anthropic.com/legal/privacy

## European Central Bank (ECB) Data Portal

Optional and default OFF. Only when an administrator explicitly enables the reference exchange-rate option in basic settings does the site request public ECB USD/JPY reference-rate data. The value is used only for display/reference conversion; MARR budget enforcement remains USD-denominated.

- API overview: https://data.ecb.europa.eu/help/api/overview
- Usage terms: https://www.ecb.europa.eu/services/using-our-site/disclaimer/html/index.en.html
- Data Portal privacy: https://data.ecb.europa.eu/privacy-statement-ecb-data-portal

## MCP clients

Optional and default OFF. When enabled and its dependency is available, MARR exposes only a fixed read-only editorial allowlist. It does not grant publish, replace, delete, settings-write, budget-write, API-key access, safety bypass, or unconditional paid-generation authority.

## Editorial Task Advisor diagnostics service

The Free admin screen offers manual report submission and receipt-status checks. The separate Pro admin entry does not register these two actions. The service endpoint is `https://diagnostics.aieditorialdesk.com/api/v1/diagnostics`. When an administrator chooses to send a report and no valid support registration is stored, the plugin first sends a POST to `/register` with a newly generated random installation ID, plugin version, protocol version and confirmation of consent. The plugin then sends a signed POST to `/reports`. The payload is the allowlisted `diagnostics-v2` snapshot plus an optional short symptom note and up to three PNG/JPEG/WebP screenshots selected by the administrator. No screenshot is captured automatically, and image contents are not automatically redacted. Review images before sending. Article bodies, OpenAI API keys, Google tokens/private keys, email addresses, WordPress passwords, and `wp-config.php` are not part of the diagnostics snapshot. If the service rejects the installation ID or signature, that send action can register again and retry the report once. The receiver issues a receipt ID, applies replay/rate-limit controls, and encrypts report payloads at rest. Under the published policy, reports become eligible for deletion after the default 90-day retention period. Security and anti-abuse records may have different retention periods.

The administrator can separately check a saved receipt's status while the support registration is present. This sends a GET to `/reports/{receipt_id}` with an empty body. Signed requests carry the installation ID, timestamp, a one-time nonce and a signature. The status check sends no diagnostic snapshot, note or screenshots.

- Diagnostics service privacy and terms: https://www.aieditorialdesk.com/ai-editorial-desk-diagnostics-service-privacy-terms/

Manual support diagnostics consent is separate from optional COMDECIS improvement sharing. Neither support nor Freemius consent enables improvement sharing.


### Optional screenshots in support reports (0.10.32)
A support report may include up to three PNG, JPEG, or WebP images that the administrator explicitly selects, drops, or pastes into the support form. The plugin does not capture the screen automatically and does not collect images from the Media Library or filesystem. Server-side validation checks the actual image data as well as the extension, with a 2 MB per-image limit and a 5 MB combined limit. Image contents are not automatically redacted, so the administrator must review the preview and remove images containing secrets or personal information before sending.


## Product-support responsibility boundary

Editorial Task Advisor support covers the plugin's installation, setup, product features, license-related product behavior, reproducible plugin bugs, and product troubleshooting. It does not guarantee resolution of third-party provider outages, manage a user's OpenAI/Google billing or account, provide unrelated general WordPress development, or perform legal review of generated content. AI output can be inaccurate or incomplete and should be reviewed before publication.

## Optional improvement counters / 任意の改善用集計

Improvement collection is OFF by default and requires its own administrator consent.
The local adapter counts only eight fixed action-request/error categories, for at most
30 UTC dates. It excludes article content, URLs, IP/email, user/license identifiers,
authentication values, cookies and freeform logs. A fresh random purpose identifier
is scoped to this product and consent; it is not a shared customer identifier.
Counts are approximate, bounded observations, not billing or unique-user records.

Local collection/export does not authorize remote sharing. A separate administrator
POST/nonce/capability-controlled opt-in enables only the fixed HTTPS receiver at
`https://aieditorialdesk.com/wp-json/comdecis-feedback/v1/`. Reports use exactly
13 fields and at most eight bounded integer counters. The site first stores a
new 256-bit capability and independent purpose UUID, then enrolls that dedicated
capability. Public enrollment is a low-trust, self-asserted product/purpose binding;
it is not customer or purchaser authentication. No existing WordPress, support,
Freemius, license or Owner credentials are reused.

New aggregate batches are normally at least six hours apart, within the receiver's four-new-batches-per-UTC-day cap. Maintenance admits at most one request per pass, with a five-second timeout,
no redirects, no cookies and WordPress's normal verified TLS/CA handling. Unknown
results retain the same canonical batch/body and dedicated capability; up to three
bounded attempts are allowed while sharing consent stays active, then sharing
pauses. No article, provider, purchase or secret-upload operation is replayed.
Expired frozen reports are never redated or silently assigned a new batch ID.

Stop first persists sharing OFF with a new consent epoch, retaining the old sender
capability only for erasure. A previously admitted request may finish. Stale ACKs
cannot restore sharing or replace the newer state. The receiver's exact erasure ACK
confirms deletion under that dedicated sender capability, not another credential.
Grants expire after 30 days of inactivity; expiry pauses batch transmission, while the same dedicated key can still request erasure.
An offline/unknown result never confirms erasure; fresh enrollment is blocked while
erasure custody is pending. Local collection remains a separate choice.

Raw received aggregates expire no later than 30 days from their oldest UTC date.
Minimal product/purpose/capability/batch hash markers remain under bounded-capacity
no-replay controls after raw expiry or erase; this is not a promise that all
identifiers disappear. The plugin does not put URLs, IPs, emails, article content,
user/license IDs, authentication values, cookies or freeform logs in the JSON.
Normal hosting access logs can contain connection IP/metadata outside the plugin's
complete control. Manual exports and hosting logs are not erased by this feature.


Improvement receiver privacy and controls: https://www.aieditorialdesk.com/en/data-and-privacy/
Product/service terms: https://www.aieditorialdesk.com/en/purchase-terms/


## Authenticated native operational controls

The optional private `marr_article_control` and `marr_paid_stop` resources use the site's existing authenticated WordPress REST connection. They do not add a third-party host, credential, OAuth grant or browser service. Reading status or a quote, discovering a type or reading metadata does not call an AI provider. Administrative ownership, capabilities, exact request identity and current native state remain required.

Unpaid reevaluation, explicit ordinary paid arming and once-only approval are separate write commands. Approval starts only the existing authorized bounded AI workflow, using the already registered provider credential on the server; no credential is returned to the caller. The dedicated stop control can only set the paid stop ON. These controls never publish or delete posts, reset fee holds or silently retry an unknown operation. A confirmed operation stores bounded immutable operational intent/outcome records, distinct from WordPress posts. Existing OpenAI, public-source and privacy disclosures above still apply to the normal workflow.

## Awin documentation link

AED does not send data to an Awin API or generate Awin links. It can record a tracking/deep link supplied by the site operator; the Awin developer documentation is a reference link. If you follow an Awin link, that website's own terms and privacy practices apply.

Free writing requests use the API account attached to the administrator’s key. Its provider may charge for a request; Free does not enforce an ETA spending cap. Review your provider pricing and usage before sending.
