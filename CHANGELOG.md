# Changelog

All notable changes to the goya24 WordPress plugin. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versions follow [Semantic Versioning](https://semver.org).

## [Unreleased]

## [0.2.1] — 2026-12-30

### Fixed

- Every handler that reads a request, saves settings, or runs an `admin-post` action checks a nonce (or, for `POST /goya24/v1/connect`, the one-time connection state) and, where a signed-in user is involved, `current_user_can( 'manage_options' )`. Input is unslashed and sanitized.
- The WooCommerce store-authorization return now carries a nonce, so a forged `success=1` cannot mark the store connected. The return URL is built with `add_query_arg`, not `wp_nonce_url()`, so WooCommerce is not given an HTML-escaped `&amp;` query string.
- Internal option writes (connect, store return, disconnect) keep workspace name, connected-at and store-connected-at. The settings sanitizer was dropping those fields whenever `update_option()` ran after the setting was registered, which is every admin request.
- Bundled `languages/*-fa_IR.po` and `.mo` files are left out of the zip. WordPress.org language packs supply translations. The `.pot` template stays in the repository for translators and is not required in the zip.
- `load_plugin_textdomain()` is gone. The plugin requires WordPress 6.3, and WordPress has loaded directory translations on its own since 4.6.

### Changed

- The readme short description and opening lines say this is the official goya24 connector, that the messenger speaks Persian and English, and that a WooCommerce order's status changes only after a teammate approves.

## [0.2.0] — 2026-12-22

### Changed

- Signed-in users are introduced with a server-signed HS256 JWT (`data-user-token`) when the identity secret is set. The token carries `sub`, `iat`, `exp` and optional `name`, `email`, `phone`, `plan` and `attributes`. Default lifetime is one hour, capped at 24 hours. The secret stays in WordPress and never reaches the browser.
- The legacy HMAC of the user id (`Goya24_Identity::sign()`) is still computed and sent as `data-user.hash`, so older loaders keep working. Without a secret the plugin still emits unsigned `data-user`.
- `goya24_user` may now supply `phone` and a flat `attributes` map. WooCommerce fills `phone` from the customer's billing phone when the filter has not already set one.

### Fixed

- Array alignment in the WooCommerce store-failure redirect, so `composer lint` (phpcs) passes. No change to how the messenger or connection works.
- `readme.txt` Tested up to WordPress 7.2, matching the current WordPress.org version Plugin Check requires.

## [0.1.0] — 2026-09-12

### Added

- The messenger on every public page, loaded `async` from goya24, with the site's language, the chosen colours and corner.
- One-button connection: _Settings → goya24 → Connect to goya24_. goya24 posts the workspace key and identity secret to `POST /wp-json/goya24/v1/connect`, guarded by a one-time state; nothing is copied by hand. The key and secret can still be pasted under _Advanced_, or pinned with `GOYA24_KEY` / `GOYA24_IDENTITY_SECRET` / `GOYA24_ORIGIN` in `wp-config.php`.
- Signed-in users introduced with proof: the server signs the user's id with the workspace secret. `goya24_user` can rewrite or veto what is sent, `goya24_should_load` keeps the messenger off a page, `goya24_tag_attributes` edits the tag.
- WooCommerce: the customer's checkout name on the tag, HPOS compatibility declared, and _Connect the store_ through WooCommerce's own `wc-auth` screen with a short-lived, site-bound token that goya24 verifies before storing the keys.
- `GET /wp-json/goya24/v1/status` for goya24's install check.
- Persian translation of the settings screen.

[Unreleased]: https://github.com/Goya-24/goya24-wordpress/compare/v0.2.1...HEAD
[0.2.1]: https://github.com/Goya-24/goya24-wordpress/compare/v0.2.0...v0.2.1
[0.2.0]: https://github.com/Goya-24/goya24-wordpress/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/Goya-24/goya24-wordpress/releases/tag/v0.1.0
