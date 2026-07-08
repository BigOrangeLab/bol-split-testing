# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Overview

WordPress plugin (`bol-split-testing.php`) that A/B tests the site homepage against an external payments app (e.g. `https://payments.example.com`), splitting visitors by a configurable percentage and tracking display/redirect counts. All PHP logic lives in the single root file; front-end and admin JS/CSS live under `assets/js/` and `assets/css/` and are enqueued rather than inlined. All identifiers use the `bol_` function/option prefix (no build-time namespace — this is a functions-based plugin, not a class/autoloaded one).

## Commands

- `composer install` — installs PHPCS + WordPress Coding Standards (WPCS) + PHPCompatibilityWP dev dependencies.
- `composer run lint` (or `vendor/bin/phpcs`) — lint PHP against `phpcs.xml.dist` (WordPress ruleset, PHP 7.0+ compat, `bol_` prefix enforced via `PrefixAllGlobals`).
- `composer run lint:fix` (or `vendor/bin/phpcbf`) — auto-fix what PHPCS can.
- `php -l bol-split-testing.php` — quick syntax sanity check (no PHPUnit test suite exists in this repo).
- `npm install` — installs `@wordpress/scripts`.
- `npm run lint:js` — ESLint over `assets/js/` (wp-scripts default WordPress JS config).
- `npm run lint:css` — Stylelint over `assets/css/` (wp-scripts default WordPress CSS config).
- `npm run lint` — both of the above.

## Architecture

Two mutually-exclusive routing strategies, controlled by the `bol_method` option:

- **`js_hybrid`** (default, recommended) — `bol_client_side_script()` (hooked to `wp_enqueue_scripts`, priority 1) enqueues `assets/js/frontend.js` and localizes the decision data (`bolFrontendData`: bypass param, target URL, REST endpoints, percentage, schedule) via `wp_localize_script()`. The JS file itself decides the variant client-side and redirects via `window.location.replace()`. This is the method the admin UI recommends because it works transparently with WP Engine's server-side page caching — the cached PHP-rendered page and its enqueued asset URLs never change per-visitor; only the browser branches based on the localized data and its own cookie state.
- **`php`** — `bol_server_side_redirect()` (hooked to `template_redirect`, priority 5) does the same decision server-side via `wp_redirect()`. Using this mode in production **requires a WP Engine cache exclusion rule for `/`**, or visitors will get stuck on stale cached redirect decisions — this constraint is documented directly in the admin UI copy.

Both paths share the same decision model:
- A cookie named `bol_landing_variant` (7-day expiry) pins a visitor to `redirect` or `keep` once rolled, so the split is sticky per-visitor rather than per-request.
- The roll is `rand()`/`Math.random()` against `bol_percentage` (0–100).
- Bypasses apply before any roll/redirect: privileged users (`bol_is_privileged_user()` — always true for `edit_others_posts` capability holders, i.e. Editor and above; also true for `edit_posts` holders, i.e. Contributor and above, when the `bol_exclude_contributors` checkbox is enabled), requests carrying the `bol_bypass_param` query key (default `bypass_ab`), and known search-bot user agents (`bol_is_search_bot()` — Googlebot, Bingbot, Slurp, DuckDuckGo, Baidu, Yandex, Sogou, Exabot, Facebot, ia_archiver, Twitterbot, LinkedInBot). Bot/role bypasses exist specifically to protect SEO indexing and avoid locking staff out of the homepage — bypassed users are also never counted in the display/redirect tallies, since they return before the roll/tracking logic runs. `bol_should_bypass_for_role()` wraps `bol_is_privileged_user()` with one override: at `bol_percentage` 100, the role bypass is skipped entirely (search-bot and query-param bypasses are untouched) so a full rollout genuinely includes everyone, including staff.
- Both routing strategies only ever act on `is_front_page()` and never in `is_admin()`.

Two REST routes back the JS hybrid path (registered in `bol_register_routes()`, both public with `__return_true` permission callbacks since they must be reachable from anonymous visitor browsers):
- `POST /wp-json/bol-split-testing/v1/track` — increments the display counter when the JS decides "keep" (fire-and-forget `fetch`/XHR from the browser).
- `GET /wp-json/bol-split-testing/v1/redirect-and-track` — increments the redirect counter and issues the actual 307 to the target URL; the JS navigates the browser here (rather than incrementing via `fetch` then redirecting itself) specifically so the redirect happens through an *uncached* endpoint.

## Options (all via `get_option`/`update_option`, no custom DB tables)

- `bol_status` — tri-state master switch: `disabled` | `enabled` | `conditional`. Replaces the legacy `bol_enabled` checkbox option; `bol_get_status()` reads it with a fallback to the old boolean option so existing installs don't silently reset. `bol_enabled` is no longer written.
- `bol_schedule_start` / `bol_schedule_end` — optional `datetime-local` strings (`Y-m-d\TH:i`), only consulted when status is `conditional`.
- `bol_schedule_days` — array of `sun|mon|tue|wed|thu|fri|sat`; defaults to all 7 when unset, so switching to "Conditionally Enabled" for the first time behaves like "Enabled" until narrowed.
- `bol_schedule_time_start` / `bol_schedule_time_end` — `H:i` strings, default `00:00`/`23:59`. A start time later than the end time is treated as spanning midnight.
- `bol_method` — `js_hybrid` (default) or `php`.
- `bol_target_url` — payments app URL to redirect Group B to.
- `bol_percentage` — 0–100, percent of visitors redirected to the target.
- `bol_bypass_param` — query param name that skips the test entirely.
- `bol_exclude_contributors` — checkbox; when enabled, extends the role bypass (see `bol_is_privileged_user()` above) down to Contributor and above, not just Editor and above.
- `bol_count_displays` / `bol_count_redirects` — running totals, reset from the admin UI.

## Conditional scheduling

`bol_get_status()` resolves the tri-state option. `bol_is_schedule_active( $timestamp = null )` evaluates the date-range/day-of-week/time-of-day window against `current_time('timestamp')` (WP's UTC-epoch-shifted-to-site-local trick), including overnight-wrap handling when the time window's end is ≤ its start. `bol_is_test_active()` is the single entry point both routing paths gate on: `enabled` → always true, `conditional` → delegates to the schedule check, `disabled` → false.

**Why the JS hybrid path ships schedule data instead of deciding server-side:** the enqueued `assets/js/frontend.js` runs against a page-cached response specifically so the PHP layer never has to run per-request under WP Engine's caching. If the "is the schedule active" decision were baked in at cache-generation time, a schedule window opening or closing later would never take effect until the cache happened to regenerate. So for `conditional` status, the script is **always** enqueued, but `bolFrontendData.schedule` carries the full schedule (`start`, `end`, `days`, `timeStart`, `timeEnd`, `timezone`, `gmtOffset`), and `frontend.js`'s `isScheduleActive()` mirrors the exact same PHP evaluation logic (date bounds, day-of-week, overnight-wrap time window) using `Intl.DateTimeFormat` against the site's IANA timezone when available (DST-correct), falling back to fixed-offset math when the site only has a numeric UTC offset configured. If the schedule isn't active, the script returns before touching the cookie or firing any tracking request — so a previously-assigned sticky variant resumes automatically once the window reopens, with no bypass/roll/tracking logic running while inactive.

The PHP routing path (`bol_server_side_redirect()`) evaluates fresh on every request since it already requires a cache exclusion rule on `/` by design, so there's no equivalent staleness risk there.

## Admin UI

`bol_register_menu()` adds a single settings/stats page under **Tools → BOL Split Testing** (`bol_settings_page()`, slug `bol-split-testing`), registered with `add_management_page()` rather than `add_options_page()` specifically so it's reachable by Editors, not just Administrators — the Settings top-level menu itself requires `manage_options` regardless of a submenu's own capability, while Tools only requires `edit_posts`. Both the menu registration and the page's own internal capability check use `edit_others_posts` directly (not `bol_is_privileged_user()`), so settings management stays Editor-and-above only even when `bol_exclude_contributors` extends the split-test bypass itself down to Contributors. The page both processes its own form POSTs (nonce-protected via `bol_settings_nonce`) and renders live stats — there's no separate admin-post.php handler or AJAX involved. `bol_admin_enqueue_scripts()` (hooked to `admin_enqueue_scripts`) loads `assets/css/admin.css` and `assets/js/admin.js` only on this screen (checked via the `tools_page_bol-split-testing` hook suffix), localizing `bolAdminData.siteTz` for the timezone-mismatch check.

The "Enable Split Test" control is 3 radio buttons (`bol_status`). Selecting "Conditionally Enabled" reveals a schedule row (`#bol-schedule-row`, toggled by JS on radio `change`) with start/end date-time, day-of-week checkboxes, time-of-day inputs, a restatement of the site's configured timezone (via `wp_timezone()`), a mismatch notice that appears if `Intl.DateTimeFormat().resolvedOptions().timeZone` in the admin's own browser differs from the site's, and a read-only weekly calendar preview (`renderCalendar()` in `assets/js/admin.js`) driven entirely by the current state of the day/time inputs — this avoids maintaining the same overnight-wrap layout logic twice in PHP and JS.

`bol_admin_bar_menu()` (hooked to `admin_bar_menu`, priority 100) adds a toolbar item on the front-end homepage for Editor-or-above users, since they're bypassed from the test itself (via `bol_is_privileged_user()`) and would otherwise have no visibility into what percentage of regular visitors are being redirected. It renders whenever `bol_get_status()` isn't `disabled` — when `bol_is_test_active()` is true the node's title shows the current `bol_percentage`; when status is `conditional` but the schedule window is currently closed, it instead shows a "Scheduled (inactive)" title so staff know the test is configured but not currently running rather than seeing no indicator at all. Either way its link opens `bol_target_url` directly in a new tab so staff can preview the payments app without needing the bypass query param.

## Internationalization

Text domain is `bol-split-testing` (matches the admin menu/page slug, not the `bol_` function prefix or the `payit-landing-split-test` directory name) with `Domain Path: /languages`; `bol_load_textdomain()` (hooked to `init`) calls `load_plugin_textdomain()` against the plugin's own `languages/` folder.

- Every user-facing PHP string in `bol_settings_page()`, `bol_register_menu()`, and `bol_admin_bar_menu()` is wrapped (`__()`/`_e()`/`esc_html__()`/`esc_html_e()`/`esc_attr__()`/`esc_attr_e()`), with `/* translators: */` comments above any `sprintf()` with placeholders (e.g. the admin bar's percentage, the schedule section's timezone label).
- `assets/js/frontend.js` has no user-visible copy (redirects are silent) and needs no translation handling.
- `assets/js/admin.js` has one string with runtime-interpolated values (the timezone-mismatch notice) that a localized static map can't cover, so it's handled via WordPress's core `wp-i18n` script: `bol_admin_enqueue_scripts()` adds `wp-i18n` as a script dependency and calls `wp_set_script_translations( 'bol-split-testing-admin', 'bol-split-testing', plugin_dir_path( BOL_ST_FILE ) . 'languages' )`; `admin.js` destructures `const { __, sprintf } = wp.i18n;` and uses them directly (no build step required — `wp-i18n` is a core-registered global, not a bundled import).
- Everything else JS-side that's translatable (day-of-week abbreviations for the weekly calendar preview) is translated once in PHP and passed down via the existing `wp_localize_script( 'bol-split-testing-admin', 'bolAdminData', ... )` call as `bolAdminData.dayLabels` — reusing the same localization mechanism already in place rather than introducing a second one.
- `phpcs.xml.dist` pins `WordPress.WP.I18n`'s `text_domain` property to `bol-split-testing`, so PHPCS flags any string using the wrong or missing domain.
- Regenerate `languages/bol-split-testing.pot` with `composer run i18n` (wraps `wp i18n make-pot . languages/bol-split-testing.pot --domain=bol-split-testing`) after adding or changing translatable strings.

## Working in this file

- `composer.json`/`phpcs.xml.dist` wire up PHPCS + WPCS + PHPCompatibilityWP; run `composer run lint` before declaring a PHP change done.
- `package.json` wires up `@wordpress/scripts` for JS/CSS linting under `assets/`; run `npm run lint` before declaring a JS/CSS change done.
- Any change to the split-decision logic must be mirrored in *both* `bol_server_side_redirect()` (PHP path) and `assets/js/frontend.js` (JS hybrid path) — they intentionally duplicate the same rules (bypass checks, cookie name/lifetime, roll logic) in two languages.
- `BOL_ST_FILE` / `BOL_ST_VERSION` constants (defined at the top of `bol-split-testing.php`) back every `plugins_url()`/`wp_enqueue_*` call for the asset files — bump `BOL_ST_VERSION` when changing JS/CSS to bust caches.
