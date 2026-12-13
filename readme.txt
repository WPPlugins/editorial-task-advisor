=== Editorial Task Advisor ===
Contributors: kawasakiaieditorialdesk
Tags: ai, editorial-workflow, content-audit, search-console, analytics
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.13
License: GPL-3.0-only
License URI: https://www.gnu.org/licenses/gpl-3.0.html

See which posts to update next. Draft or rewrite posts with your own AI key. Then review and hit Publish.

== Description ==

Editorial Task Advisor is an independent product from COMDECIS. It is not affiliated with or endorsed by the WordPress project.

Editorial Task Advisor reviews your published content, site profile and available site signals to recommend the editorial task that deserves attention today. Use the draft workspace to save a local outline for a new topic or a rewrite plan for an existing post.

Opening the dashboard does not start paid generation. You choose when to create a draft, check its content, and decide whether to publish, schedule or replace an article.

= Free features =

* Site-wide analysis, Site Status and one daily recommended task with its reasons.
* Local title suggestions for a topic, without a license or an AI API key. This does not create or change an article.
* Optional read-only Google Search Console and Google Analytics signals.
* Automatic recommendation refresh when WordPress scheduling is enabled and running.
* Site profile, article rules, connections, diagnostics, history and safety status.
* Published Article Health observations for search, revenue, freshness, links, offers, distribution and technical state. These observations do not automatically repair articles.
* Read-only detection and counting of supported PrettyLinks and ThirstyAffiliates data.
* Optional read-only MCP integration, off by default and dependent on the required components.

* Single-article text generation and rewriting with your own OpenAI, Gemini or Claude key. Site analysis, local outlines and local rewrite plans work without a key.


== Installation ==

MySQL or MariaDB is required for the full set of operational workflows. Selected installation and Search Console settings workflows are compatible with SQLite Database Integration 3.1.3; Pro generation and full SQLite runtime coverage are not claimed.

See docs/INSTALL.md for the Japanese setup and usage guide.

1. Back up WordPress files and the database before installation or updates.
2. Install and activate Editorial Task Advisor in WordPress.
3. Open the plugin's Setup screen, describe your site and prepare the site analysis.
4. Connect Search Console and Analytics only if you want those optional read-only inputs.
5. Review Today's recommendation and its evidence. Enable automatic checks if wanted; they depend on WordPress scheduling and site operation.

Local outline drafts and rewrite plans need no API key. In Free, an administrator can optionally use Settings → AI provider keys over HTTPS to store a separate OpenAI, Gemini or Claude key. WordPress stores each key encrypted in its options database. The screen shows only its status. Saving a key and previewing the selected content both stay local. To request a draft, review the recipient and text, then explicitly approve that request. Removing a key here does not revoke it at the provider.

= If processing stops =

Check the draft list and plugin history before repeating an interrupted save. A rewrite plan is a separate draft; the source article stays intact.

== Frequently Asked Questions ==

= Does Free create or publish articles automatically? =

No. Free provides analysis and recommendations. Automatic daily checks do not start paid article or image generation.

= Does Pro publish automatically? =

No. Generation is started by a person and creates review drafts. Publishing, scheduling, replacement and deletion remain human decisions.

= How do I install Pro from Free? =

Back up the site, obtain the licensed Pro ZIP from your Freemius customer account, deactivate Free, and upload and activate Pro in WordPress. The Free account-return screen provides the manual installation route; it does not start an automatic installation countdown.

= Do I need Google Search Console or Google Analytics? =

No. Both are optional read-only evidence sources. WordPress content remains available for analysis without them.

= Are AI API fees included? =

No. For optional AI writing, you need your own key with available usage at the selected provider. Provider charges are separate from the plugin license and follow the provider's pricing and terms. Free does not enforce an ETA spending cap for these requests. Check your provider pricing and usage before sending.

= What happens if a Pro license expires? =

New premium generation stops when valid entitlement cannot be confirmed. Existing posts, drafts, settings and history are not deleted merely because a license expires. Update and support rights depend on your purchased license terms.

= Does every theme support the same layout? =

No. Standard WordPress blocks are supported by the available output route. Theme-specific bubbles, icons and other presentation depend on the theme or adapter. Review the saved result on your site, including a narrow screen.

= How do I replace an old server task that calls the plugin's bin/cron.php file? =

The old standalone script is no longer included. If you already run it from your hosting scheduler, replace that task with the site's normal WordPress scheduler; do not run both. Verify the site's marr_tick schedule with WP-CLI's cron event list. For a server-scheduled WordPress setup, use the site's own wp-cron.php or WP-CLI cron event run --due-now as appropriate for your host. This does not enable paid execution or resume old work.

== Privacy and external services ==

Additional bundled service details are in docs/THIRD-PARTY-SERVICES.md.

Product-improvement sharing is OFF by default and requires separate administrator consent for the fixed COMDECIS receiver described below; local collection, support diagnostics and Freemius consent do not enable it. Sending a support report and checking its receipt are separate administrator actions. The allowlisted snapshot excludes article bodies and API credentials; the receiver returns a receipt ID.

External services may be used depending on edition and configuration:

* **Freemius** — optional SDK opt-in for Free plus Pro licensing/account management, checkout, and premium updates. On the initial Free connection screen, choosing Skip keeps Free available without registering. If you opt in, Freemius can receive your name and email, site URL and installation identifier, site title and language, the plugin, SDK, WordPress and PHP versions, and whether Editorial Task Advisor is active or has been uninstalled. The separate Plugins & Themes List switch starts on. You can turn it off before connecting. When enabled, it allows the SDK to sync the names, slugs, versions and activation status of installed plugins and themes. Pro licensing and updates require Freemius communication. Privacy: https://freemius.com/privacy/ Terms: https://freemius.com/terms/
* **Google Search Console / Google Analytics** — optional read-only editorial evidence. An administrator chooses the Google connection and property. OAuth shares the configured client credentials, callback, authorization code and requested scope; authorized reports use selected property identifiers, dates and filters. Tokens are sent to Google for refresh or revocation as applicable. Terms: https://policies.google.com/terms Privacy: https://policies.google.com/privacy Google API Services User Data Policy: https://developers.google.com/terms/api-services-user-data-policy In Pro, an administrator can explicitly read finalized Search Console comparisons for up to five existing eligible candidate articles per site and Pacific calendar day. Google receives public canonical URLs, the configured property, credential and two date windows. The action does not publish, change or generate any article. An unavailable or incomplete data window does not count as zero. The prior candidate ranking remains unchanged. The post-publication comparison requires a verified tracking start date (existing host configuration or MARR_GSC_TRACKING_SINCE).
* **European Central Bank** — Optional display of USD amounts in JPY. After the administrator enables external exchange rates, the first display that needs a missing or more than one-day-old rate requests the latest USD and JPY rates against EUR from data-api.ecb.europa.eu. The request contains the currency series, CSV format and plugin version. The ECB receives the server's connection IP. No article text, API credential or budget amount is in the request. USD spending limits use local settings. Rates are also available free from https://data.ecb.europa.eu/ . Terms: https://www.ecb.europa.eu/services/using-our-site/disclaimer/html/index.en.html Privacy: https://data.ecb.europa.eu/privacy-statement-ecb-data-portal
The preview stays on this site. Only when an administrator confirms this particular request does the site send the displayed text, writing instructions and model settings to the selected provider over HTTPS, authenticated with that provider’s saved API key. The provider also receives the server’s connection IP and may charge the key owner. Review the exact request and the provider’s policies before sending. A successful response is saved as a separate unpublished draft. If the outcome is uncertain, check the draft list and your provider account before considering a new request.

* OpenAI — Terms: https://openai.com/policies/services-agreement/ Privacy: https://openai.com/policies/privacy-policy/
* Google Gemini — Terms: https://ai.google.dev/gemini-api/terms Privacy: https://policies.google.com/privacy
* Anthropic Claude — Terms: https://www.anthropic.com/legal/commercial-terms Privacy: https://www.anthropic.com/legal/privacy

* **MCP clients** — optional and off by default. When enabled, only allowlisted read-only editorial information is exposed; no publish, replace, delete, settings-write, budget-write, or unconditional paid-generation authority is granted.
* **COMDECIS improvement receiver** — optional, separate administrator consent and OFF by default. Sends only strict aggregate reports to https://aieditorialdesk.com/wp-json/comdecis-feedback/v1/ . Reports have 13 fixed metadata/counter fields and at most eight integer counter categories; no articles, URLs, emails, IPs, user IDs, licenses, cookies or authentication values are included in the JSON. A dedicated random sender key is kept on this site, separate from support/Freemius/WordPress authentication. Public enrollment is a pseudonymous scope binding, not proof of purchaser identity. Raw aggregates cover at most 30 days; minimal replay-prevention hashes remain after expiry/deletion. Stop prevents new admission and queues erasure, while an already-admitted request may finish; offline erasure is not confirmed. Hosting access logs may retain connection metadata. Sharing privacy and controls: https://www.aieditorialdesk.com/en/data-and-privacy/ Terms: https://www.aieditorialdesk.com/en/purchase-terms/
* **Editorial Task Advisor diagnostics service** — The Free admin screen lets an administrator send a support report and check its receipt. The separate Pro admin entry does not register these two actions. On the first send, the plugin registers a random installation ID, plugin version, protocol version and confirmation of consent. The report contains the allowlisted diagnostics-v2 snapshot, optional short note, and up to three user-selected PNG/JPEG/WebP screenshots. No screen is captured automatically. The structured snapshot excludes article bodies, API keys, Google secrets, email addresses, WordPress passwords, and wp-config.php; image contents are not automatically redacted. Endpoint: https://diagnostics.aieditorialdesk.com/api/v1/diagnostics . If the service rejects the installation ID or signature, the same send action can register again and retry the report once. The receiver returns a receipt ID and encrypts report payloads at rest. Under the published policy, reports become eligible for deletion after the default 90-day retention period. Security and anti-abuse records may have different retention periods. With a saved receipt and support registration, the administrator can check its status. This sends the receipt ID in the URL and the installation ID, timestamp, one-time nonce and signature in headers. No report or screenshots are resent by this check. Service privacy and terms: https://www.aieditorialdesk.com/ai-editorial-desk-diagnostics-service-privacy-terms/

Deactivation or uninstall does not delete published posts. Current uninstall behavior intentionally retains Editorial Task Advisor settings, history, and dedicated tables to avoid accidental loss.

== Build and source ==

See docs/SOURCE-BUILD.md for bundle license and source/build information. First-party code remains separately available under GPL-2.0-or-later. The combined Freemius archive uses GPLv3; component notices are retained in LICENSE.txt and the corresponding directories.

This package includes readable plugin PHP/JavaScript, Composer manifests, and source/build references for bundled third-party assets. See docs/SOURCE-BUILD.md. Freemius Deployment creates the actual Free/Premium pair; Premium runtime files are excluded from the generated Free package.

== Changelog ==

= 1.0.13 =
* Keep WP-CLI commands running after activation by limiting the setup redirect to browser sessions.

= 1.0.12 =
* Clarify what Free sends, what it saves, and who bills for optional AI writing.

= 1.0.11 =
* Request one new draft or rewrite with a provider key after reviewing the destination and content.

= 1.0.10 =
* Access local draft tools directly and optionally enable reference exchange rates in basic settings.

= 1.0.9 =
* Separate Pro-only publishing code and tighten review validation, disclosures and registration.

= 1.0.8 =
* Retain the existing GSC reset safety on the active WordPress SQLite connection.

= 1.0.7 =
* Separate remaining Pro-only implementations from Free.
* Use WordPress scheduling and text-domain discovery for the editions.
* Clarify optional services and validate supported local paths.

= 1.0.6 =
* Clarify source and license notices and what optional connections send.
* Keep Pro writing modules in Pro only, while retaining existing workflow history.

= 1.0.5 =
* Update the bundled Freemius SDK to 2.13.5.
* Harden administrative review rendering and require explicit article and rollback targets.

= 1.0.3 =
* Accept valid Freemius registration replies and require secure HTTPS verification of Pro access.

= 1.0.1 =
* Prevent duplicate registration when Pro confirmation is interrupted.

= 1.0.0 =
* Keep the existing Freemius installation, posts, settings, history and unreconciled requests when updating.

= 0.11.51 =
* Protect optional read-only MCP connections and recover oversized legacy session metadata.
* Keep unavailable Google metrics distinct from measured zero values.
* Limit optional MCP integration to one coherent official Adapter 0.6.1, with default-off and private-ability boundaries retained.

= 0.11.50 =
* Reuse supported FAQ and list-box presentation from site examples, with user preferences and a standard-block fallback.
* Protect initial rewrite copies using the content actually saved by WordPress.
* Preserve full cover headlines with improved Japanese and English word boundaries for new images.
* Reconcile outline and declared internal-link metadata with the validated article body.

= 0.11.49 =
* Use Japanese or English for generated FAQ and reference headings in articles of those languages.
* Improve writing guidance for direct answers, ordered steps and preserving source conditions.
* Preserve article formatting choices and editable draft output.
* Improve administrator diagnostics for saved writing results without starting another AI generation or changing an article.
