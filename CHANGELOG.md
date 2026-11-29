# Changelog

All notable changes to `laravel-visitor` will be documented in this file.

## v1.4 - 2026-11-29

- Added a friendly block page: blocked (403) and rate-limited (429) browsers now see an explanation of what happened, when an automatic block expires, and a reference to quote. JSON clients get `{"message", "reason"}`, others get plain text. Configure via `block_page` (`enabled`, `view`, `contact`).
- Added optional human verification using a self-hosted Altcha proof-of-work challenge (requires `grantholle/laravel-altcha` and `ALTCHA_HMAC_KEY`). Solving it sets a signed pass cookie, bound to the visitor's IP and User-Agent, that lifts automatic blocks only. Manual blocks and bot rules still apply, and rate limiting still counts. Configure via `challenge`.
- Added `rate_limit.action` and `probe_404.action` (`block` by default, or `challenge`) to show the challenge instead of writing an IP block. Clients that ignore `escalate_after` challenges within `escalate_window` minutes are then blocked.
- Fixed tracking middleware being dropped from the `web` group when the HTTP kernel resolves after the package boots.

## v1.3 - 2026-11-28

- Automatic blocks (probe paths, 404 threshold, rate limit) now block the IP only, never the header fingerprint. A fingerprint is shared by every visitor on the same browser and locale, so auto-blocking one locked out unrelated visitors site-wide. Manual fingerprint blocks still apply.
- The request rate limiter now counts per IP + fingerprint instead of per fingerprint, so combined traffic from many visitors no longer trips it.
- The 404 threshold now counts distinct missing paths per IP, so refreshing one broken page no longer gets a visitor blocked.
- Added `exempt_authenticated` (default `true`): logged-in users skip the 404 counter and rate limiter and are never auto-blocked. Persistent blocks still apply.

## v1.2 - 2026-10-28

- Added `allow_paths` config to exempt trusted paths from bot blocking.
- Added explicit `allow_agents` by name.
- Improved bot verification using a daily IP range update, allowing stricter blocking of unverified bots by default.
- Modified default ignore paths and added `verify` to untracked paths.
- Fail gracefully when the database is missing (tries to create an sqlite file first).
- Aesthetic improvements to the Filament visitor resources.
- Fixed `expires_at` cache storage causing hits not to be logged.
- Fixed missing-table migrations not being logged correctly, which caused duplication errors.
- Fixed serialized job incompatible data.
- Fixed visit data exceeding column lengths.

## v1.1 - 2026-06-25

- Updated migration to allow for better identification of bots, blocked, and verified visits.
- Automatic recognition and blocking of probing and scraping behavior.
- Improved Filament reporting, along with button-press blocking of bot agents.

## v1.0 - 2026-06-23

Initial release of a minimalist visitor stats.
