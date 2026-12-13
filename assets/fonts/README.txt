AI Editorial Desk persistent cover-font runtime note

Font binary files are intentionally not part of the distribution archive.
AI Editorial Desk stores the administrator-registered cover font in its persistent directory
under the WordPress uploads basedir: marr-assets/fonts/.

The administrator may register a TrueType/OpenType font. Registration verifies
file size, font signature, SHA-256, durable metadata readback and an actual text
render using the current WordPress site name. Normal plugin updates,
deactivation and reactivation do not remove the persistent asset.

For backward compatibility, the internal persistent filename and explicit legacy
migration path may retain an older filename. That filename is not a product
requirement and does not mean the registered font must be a particular family or
language. A legacy plugin-local font, when present, is used only by the explicit
migration action and is not the normal runtime dependency.

Missing, unreadable, modified or unusable font bytes stop cover processing before
a paid image call.

See LICENSE_OFL.txt for the license notice shipped with this package. Users are
responsible for ensuring that any font they upload is licensed for their use.
