# Source and build information

Editorial Task Advisor is maintained as one readable commercial source tree.
Freemius Deployment generates the actual Free and Premium variants. The
annotated Premium runtime files are physically excluded from Free; the full
commercial source archive must never be uploaded as a WordPress.org Free ZIP.
This documentation describes that build process, not a claim that a candidate
version has been deployed or released. Native Freemius version metadata and
the actual verified generated package identify its release state.

Own PHP and JavaScript are readable in the package. Composer manifests identify
the bundled dependencies. The internal source archive and tests are not a
public source-download substitute for the actual Free/Premium variants.

## Freemius WordPress SDK 2.13.5

The bundle pins upstream SDK 2.13.5 through composer.lock:
https://github.com/Freemius/wordpress-sdk/tree/0875c4ee3c941572f44d60cb2a687c54295db3d7

The bundled SDK includes one local source change in
vendor/freemius/wordpress-sdk/includes/class-freemius.php for AED Pro's initial
site, plan and license verification after registration. The complete modified
PHP file is readable in the bundle; it is not byte-identical to upstream.
The remaining SDK license notice and source/build references are preserved.
Upstream scripts, lockfile and build configuration are in that pinned tree.

## Freemius Pricing Page assets

The bundled compiled JavaScript retains its third-party notices.
Public human-readable source and build instructions for Pricing Page 1.4.1:
https://github.com/Freemius/pricing-page/commit/e698ea512a55839dda26be4a1fb7341e675d7053
Browse the source, LICENSE, README and package build configuration from the
pinned commit. No independent byte-for-byte rebuild is claimed.

## Licensing and editions

The combined bundle is distributed under GPLv3. The first-party code is
separately available under GPL-2.0-or-later; the SDK package declares
GPL-3.0-only. See LICENSE.txt and the existing vendor and JavaScript notices.
Freemius produces the separate Free and Pro packages. Verify both generated
archives separately; the combined source is not a Free distributable.

resources/reuse-manifest.json, when present, is historical engineering
provenance, not a current archive inventory or evidence of deployment.
