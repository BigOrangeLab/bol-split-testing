<div align="center"><table width="60%"><tr>
<td width="70"><a href="https://www.bigorangelab.com/"><img src="https://avatars.githubusercontent.com/u/18298036?s=200&v=4" width="50" alt="Big Orange Lab"></a></td>
<td valign="middle"><strong><a href="https://www.bigorangelab.com/">Big Orange Lab</a></strong> is a full-service digital agency specializing in WordPress and HubSpot website design, development, branding, and UX for B2B organizations.</td>
</tr></table></div>

---

![BOL Split Testing](assets/banner-772x250.png)

# BOL Split Testing

A single-file WordPress plugin that A/B tests the site homepage against an external payments app, splitting visitors by a configurable percentage and tracking display/redirect counts.

[![Try it live in WordPress Playground](https://img.shields.io/badge/Try%20it-WordPress%20Playground-3858E9?logo=wordpress&logoColor=white)](https://playground.wordpress.net/?blueprint-url=https://raw.githubusercontent.com/BigOrangeLab/bol-split-testing/trunk/.github/blueprint.json)

## What it does

Visitors landing on the homepage are randomly assigned to one of two groups:

- **Group A (Displays)** — stays on the WordPress homepage.
- **Group B (Redirects)** — gets redirected (HTTP 307) to a configured payments app URL (e.g. `https://payments.example.com`).

The assignment is decided once per visitor and pinned for 7 days via the `bol_landing_variant` cookie, so a given visitor always sees the same variant for the duration of the test. Search engine crawlers and logged-in administrators are always excluded from the test and simply see the homepage.

## Routing methods

The plugin supports two mutually exclusive routing strategies, selectable from the settings page:

- **Client-side (JS Hybrid) — recommended.** An inline script in `wp_head` decides the variant in the browser and redirects via `window.location.replace()`. This works transparently with WP Engine's server-side page caching, since the cached PHP response never changes — only the browser branches.
- **Server-side (PHP).** `template_redirect` decides and redirects server-side. **This requires a WP Engine cache exclusion rule for `/`** — without it, cached responses will serve stale redirect decisions to visitors.

Both methods share the same decision logic (bypass checks, cookie name/lifetime, percentage roll) implemented independently in PHP and JS.

## Decision flow

Both routing methods walk through the same sequence of checks before ever touching the roll or the cookie. The PHP path (`bol_server_side_redirect()`) runs this on every request via `template_redirect`; the JS path (`bol_client_side_script()` + `assets/js/frontend.js`) runs the bypass checks in PHP at enqueue time (so bypassed visitors never even receive the script), then re-derives the rest in the browser against a page that may be cached indefinitely.

```mermaid
flowchart TD
    A[Request to front-end homepage] --> B{Is test active?<br/>bol_is_test_active}
    B -- No --> Z[Show normal homepage<br/>no cookie, no tracking]
    B -- Yes --> C{Bypass query param<br/>present? e.g. ?bypass_ab=1}
    C -- Yes --> Z
    C -- No --> D{Privileged role bypass?<br/>bol_should_bypass_for_role<br/>Editor+, or Contributor+ if enabled<br/>skipped entirely at 100%}
    D -- Yes --> Z
    D -- No --> E{Known search bot UA?<br/>bol_is_search_bot}
    E -- Yes --> Z
    E -- No --> F{bol_landing_variant<br/>cookie already set?}
    F -- "redirect" --> G[307 redirect to target URL<br/>no re-roll, no re-count]
    F -- "keep" --> H[Show homepage<br/>no re-roll, no re-count]
    F -- Not set --> I[Roll: random 0-99 < percentage?]
    I -- Yes --> J[Set cookie = redirect, 7 days<br/>increment bol_count_redirects<br/>307 redirect to target URL]
    I -- No --> K[Set cookie = keep, 7 days<br/>increment bol_count_displays<br/>show homepage]

    subgraph PHP["Server-side PHP method"]
        direction TB
        P1[Everything above runs inline<br/>on template_redirect, every request]
    end

    subgraph JS["JS Hybrid method"]
        direction TB
        J1[B–E run in PHP at wp_enqueue_scripts<br/>bypassed visitors never get the script]
        J2[bolFrontendData localized:<br/>percentage, target/track/redirect URLs, schedule]
        J3[frontend.js re-checks schedule<br/>if Conditionally Enabled, then F-K<br/>in the browser, against a cached page]
        J4[keep: fetch POST /track<br/>redirect: navigate to<br/>/redirect-and-track uncached REST route]
        J1 --> J2 --> J3 --> J4
    end
```

A few things the diagram compresses:

- **"Is test active?"** folds in the tri-state `bol_status` option and, for "Conditionally Enabled," the full schedule check (date range, day-of-week, time-of-day window, evaluated in the site's timezone). For the JS Hybrid method this check is re-run **in the browser on every pageview** (see `isScheduleActive()` in `assets/js/frontend.js`), because the enqueued script itself lives on a page that may be served from cache — PHP can't be the one deciding "is now inside the window" once and bake that into the cached HTML.
- **Bypassed visitors are never counted** — the display/redirect tallies only increment inside the roll step (`I`), so returning early at any of `B`–`E` skips tracking entirely.
- **The cookie is the only state that persists a decision.** There's no server-side lookup keyed by IP or user — once `bol_landing_variant` is set to `redirect` or `keep`, that decision short-circuits everything downstream of `F` for the next 7 days, in both PHP and JS.
- **PHP and JS intentionally duplicate this logic** rather than sharing code, since one runs server-side per-request and the other runs client-side against a cached response — see `CLAUDE.md` for why, and keep both in sync when changing the rules.

## Settings

Configurable from **Tools → BOL Split Testing** in wp-admin:

| Option | Description |
|---|---|
| Enable Split Test | Tri-state: **Disabled**, **Enabled**, or **Conditionally Enabled**. |
| Schedule (Conditionally Enabled only) | Start/end date-time, active days of the week, and an active time-of-day window (site timezone) — see below. |
| Redirect Target URL | Destination URL for Group B. |
| Redirect Split Percentage | Percent (0–100) of visitors redirected to the target. |
| Routing Method | `js_hybrid` (default) or `php`. |
| Bypass Query Parameter | Query key (default `bypass_ab`) that skips the test entirely, e.g. `/?bypass_ab=1`. |
| Exclude Logged-In Users | Checkbox. Editors and above are always bypassed (never redirected/counted, shown an admin-bar link instead); enabling this extends that bypass down to Contributors and Authors. Ignored — everyone is redirected — when Redirect Split Percentage is 100. |

The same page displays running totals of displays vs. redirects, with a button to reset the counters.

### Conditional scheduling

When **Enable Split Test** is set to "Conditionally Enabled," the test only runs during a configured recurring window: an optional start/end date-time, a set of active days of the week, and an active time-of-day range (a start time later than the end time is treated as spanning midnight). All schedule times are evaluated in the **site's** configured timezone, which is restated on the settings page; the admin UI also flags if your browser's timezone differs from the site's, since schedule times are not adjusted for the viewer. A read-only weekly calendar preview on the settings page visualizes the configured active windows across all 7 days.

Because the recommended JS Hybrid routing method relies on a page-cached `<script>` block, the schedule can't be evaluated once at cache-generation time — the schedule data is shipped to the browser and re-evaluated on every pageview so that a window opening or closing takes effect immediately, without waiting on cache regeneration.

## REST API

Two routes back the JS hybrid method (both public, since they're called from anonymous visitor browsers):

- `POST /wp-json/bol-split-testing/v1/track` — increments the display counter.
- `GET /wp-json/bol-split-testing/v1/redirect-and-track` — increments the redirect counter and issues the 307 redirect to the target URL. The browser navigates directly to this endpoint (rather than tracking via `fetch` and redirecting client-side) so the redirect itself passes through an uncached endpoint.

## Requirements

- WordPress with the REST API enabled (default).
- If using the server-side PHP routing method on WP Engine, a cache exclusion rule for the homepage (`/`) is required.

## Development

Single-file plugin (`bol-split-testing.php`), no build step, no dependencies. See `CLAUDE.md` for architecture notes when working on this codebase with an AI coding assistant.

Fully translatable — text domain `bol-split-testing`, translations loaded from `languages/`. Run `composer run i18n` to regenerate `languages/bol-split-testing.pot` after adding or changing user-facing strings.

## Branding

| Hex | Usage |
|---|---|
| `#2A2622` | Dark ink — headings, icon background |
| `#F4793A` | Primary accent — buttons, active state |
| `#D65A1F` | Accent hover/active |
| `#FDE4D2` | Light accent backgrounds, borders |
| `#FAF8F5` | Page/canvas background |

Brand assets live in [`assets/`](assets/):

- `logo-lockup.svg` — full logo with wordmark, used on the plugin's settings page in wp-admin.
- `plugin-icon.svg` / `icon-128x128.png` / `icon-256x256.png` — square plugin icon.
- `banner.svg` / `banner-1544x500.png` / `banner-772x250.png` — WordPress.org-style plugin banner.
- `admin-menu-icon.svg` — monochrome icon sized for a wp-admin menu entry.
