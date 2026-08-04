=== BOL Split Testing ===
Contributors: georgestephanis
Tags: ab testing, split test, redirect, landing page
Requires at least: 5.0
Tested up to: 6.7
Requires PHP: 7.0
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A/B split testing tool to randomly route visitors between the WordPress homepage and an external payments app, tracking results.

== Description ==

BOL Split Testing randomly assigns homepage visitors into one of two groups:

* **Displays (Group A)** — stay on the WordPress homepage.
* **Redirects (Group B)** — are redirected (HTTP 307) to a configured target URL, such as an external payments app.

The assignment is decided once per visitor and pinned for 7 days via a cookie, so each visitor consistently sees the same variant for the duration of the test. Search engine crawlers (Googlebot, Bingbot, Yahoo Slurp, DuckDuckGo, Baidu, Yandex, Sogou, Exabot, Facebot, ia_archiver, Twitterbot, LinkedInBot) and logged-in administrators are always excluded and simply see the homepage, protecting SEO rankings and preventing lockouts.

= Routing methods =

* **Client-side (JS Hybrid) — recommended.** Decides the variant in the visitor's browser and redirects via JavaScript. Compatible with server-side page caching (e.g. WP Engine), since the cached page itself never changes.
* **Server-side (PHP).** Decides and redirects at the PHP layer via `template_redirect`. Requires a cache exclusion rule for the homepage (`/`) on hosts with server-side page caching, or visitors may be served stale redirect decisions.

= Settings =

Configurable from **Tools → BOL Split Testing**:

* Enable/disable the split test.
* Redirect target URL.
* Redirect split percentage (0–100).
* Routing method (JS Hybrid or PHP).
* Bypass query parameter, to view the homepage without being routed into the test (e.g. `?bypass_ab=1`).
* Optionally exclude Contributors and Authors (not just Editors and above) from the split test, with an admin bar link to preview the alternate test. This exclusion is ignored -- everyone is redirected -- when the split percentage is 100.

The same screen shows running totals of displays vs. redirects, with an option to reset the counters.

== Installation ==

1. Upload the plugin files to the `/wp-content/plugins/bol-split-testing` directory, or install the plugin through the WordPress plugins screen directly.
2. Activate the plugin through the "Plugins" screen in WordPress.
3. Go to **Tools → BOL Split Testing** to configure the target URL, split percentage, and routing method.

== Frequently Asked Questions ==

= Will this affect my SEO? =

No. Known search engine crawlers are detected by user agent and always served the homepage without being redirected or cookie-marked.

= Will administrators get redirected to the payments app? =

No. Logged-in users with the `manage_options` capability are always excluded from the test.

= Which routing method should I use? =

The Client-side (JS Hybrid) method is recommended, as it works correctly with server-side page caching without any additional host configuration. Use the Server-side (PHP) method only if you've also configured a cache exclusion rule for the homepage.

== Changelog ==

= 1.0.2 =
* Add CSP evaluation validation notice, configurable redirection delay, and privacy policy content suggestions.

= 1.0.1 =
* Schedule settings: show the configured time-of-day window translated into the admin's browser timezone when it differs from the site's.

= 1.0.0 =
* Initial release.
