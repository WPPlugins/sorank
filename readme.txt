=== Sorank ===
Contributors: sorank
Tags: seo, publishing, rest-api, yoast, rank-math
Requires at least: 5.6
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 2.6.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect WordPress to Sorank and publish SEO-optimized AI articles with images, metadata, categories, drafts, and scheduled workflows.

== Description ==

Sorank is the official WordPress connector for the [Sorank SEO platform](https://www.sorank.com). It connects your site to Sorank so you can generate, schedule, publish, and update SEO-focused articles without copying content between tools.

Connect in one click from your WordPress admin. No WordPress password, Application Password, or API key needs to be copied into Sorank.

**A Sorank account is required.** Content generation and planning happen in Sorank. This plugin securely delivers the finished content to your WordPress site.

= Features =

* **AI-powered SEO content** - Generate articles in Sorank from target keywords, search intent, competitor research, and your business context.
* **Automatic or draft publishing** - Publish directly to WordPress or send articles as drafts for review before they go live.
* **Content scheduling** - Plan your editorial calendar in Sorank and let scheduled articles reach WordPress at the right time.
* **Complete article delivery** - Send the title, slug, formatted body, inline images, featured image, and WordPress category in one workflow.
* **SEO metadata** - Write SEO titles, meta descriptions, and focus keywords for Yoast SEO and Rank Math.
* **Update existing articles** - Push Sorank edits to an already published WordPress article without creating a duplicate. When Sorank shortens a URL (for example by removing an outdated year), WordPress redirects the old URL.
* **SEO audit fixes** - Apply the fixes you approve in Sorank (SEO title, meta description, canonical, noindex, structured data, images and links) to existing posts, including posts built with Elementor. Only the approved fields change, and posts edited in WordPress meanwhile are never overwritten.
* **Publish status control** - Move connected articles between draft and published status from Sorank.
* **Theme and builder compatibility** - Preserve rendering for Elementor, Elementor Pro Theme Builder, OceanWP, and standard WordPress themes.
* **Secure one-click connection** - Pair your site without sharing your WordPress credentials or manually creating an API key.
* **Faster indexing with IndexNow** - The plugin serves the IndexNow key file of your Sorank connection, so Sorank notifies Bing, Yandex, Seznam, Naver, Yep and Amazon each time it publishes an article.

= How It Works =

1. Install and activate the Sorank plugin from WordPress.org.
2. Open the new **Sorank** menu in your WordPress admin and click **Connect to Sorank**.
3. Authorize the site in your Sorank account. No API key needs to be copied.
4. Generate or schedule an article in Sorank and choose whether it should be published immediately or saved as a draft.
5. Sorank sends the article, images, category, and SEO metadata directly to your site. Future edits can update the same WordPress post.

= Built for Reliable WordPress Publishing =

Sorank publishes through a dedicated `/wp-json/sorank/v1/*` REST namespace instead of relying on the standard post endpoints. This keeps the integration isolated and avoids common conflicts with security layers that heavily restrict `/wp-json/wp/v2/*`.

Each publishing request is authenticated with an encrypted bearer token created during pairing. The plugin can receive an article and its images in a single request, reducing partial publications and synchronization errors.

= Security =

* Connection and settings actions require a WordPress administrator and are protected by WordPress nonces.
* Pairing uses a state value and PKCE-style code verification to prevent intercepted authorization codes from being reused.
* The Sorank access token is encrypted with AES-256-CBC using a random secret generated for this WordPress installation.
* Every Sorank REST request must present the valid bearer token, which is compared using `hash_equals`.
* Disconnecting removes the local token. Uninstalling removes all Sorank plugin options and temporary pairing data.

== Installation ==

1. Sign up for a free Sorank account at https://www.sorank.com if you do not already have one.
2. Install the plugin from the WordPress.org plugin directory or by uploading the ZIP archive from your WordPress admin.
3. Activate the plugin.
4. In your WordPress admin, click the new **Sorank** menu in the sidebar.
5. Click **Connect to Sorank**. You will be redirected to Sorank to authorize this WordPress site.
6. After authorization, you are redirected back to your WordPress admin and the page now shows **Connected**.
7. In your Sorank dashboard, pick the WordPress site you just connected as a publishing destination.

== Frequently Asked Questions ==

= Do I need a Sorank account? =

Yes. This plugin is a connector to the Sorank SEO platform. Without a Sorank account, the **Connect** button cannot complete the pairing. You can create a free account at https://www.sorank.com.

= Does the plugin store my password? =

No. The pairing flow never transmits your WordPress password to Sorank. Sorank only receives a bearer token issued specifically for this connection. The local copy is encrypted with a random per-install secret stored in your WordPress database with autoload disabled.

= How do I disconnect? =

Two options:

* In your WordPress admin, open the **Sorank** page and click **Disconnect**. The plugin notifies Sorank and deletes the stored token.
* In your Sorank dashboard, open the WordPress integration and click **Disconnect**. Sorank notifies the plugin and the token is removed from your site.

If your WordPress site is temporarily unreachable when Sorank tries to disconnect, Sorank still removes the integration from its side; the stored token on your WordPress site can be deleted by clicking **Disconnect** again from the Sorank admin page once your site is back online.

= I see "Could not encrypt the Sorank token" =

This means PHP's `openssl` extension or `random_bytes` function is unavailable on your host. Check with your hosting provider that the OpenSSL extension is enabled. If you previously upgraded from 2.0.4 or earlier and your `AUTH_KEY` was empty, paste a fresh set of keys from https://api.wordpress.org/secret-key/1.1/salt/ into `wp-config.php` and try pairing again.

= Why does the plugin keep disconnecting every few days? =

Pre-2.0.5 versions of the plugin encrypted the token with a key derived from your site `AUTH_KEY`. Some security plugins (iThemes Security, Wordfence, ...) rotate the WordPress salts on a schedule, which made the encrypted token unreadable and forced you to re-pair. Update to 2.0.5+ to switch to a per-install secret that survives salt rotations. After updating, your existing token is migrated transparently on the next API call; no action required.

= Clicking "Connect to Sorank" does nothing =

Your site probably sends a Content Security Policy whose `form-action` rule only allows the site itself, for example `Header set Content-Security-Policy "form-action 'self'"` in `.htaccess` or a security headers plugin. Before version 2.6.1, Chrome, Edge and Safari applied that rule to the redirect to Sorank and silently cancelled it.

Update the plugin to version 2.6.1 or later: the button is now a link, which this rule does not cover, so you can keep your policy. If you cannot update yet, add Sorank to the rule: `form-action 'self' https://app.sorank.com`.

= Do I need to enable Application Passwords or change my Wordfence settings? =

No. The plugin does not use WordPress Application Passwords: pairing uses a one-time code and a token issued for this connection only. Wordfence's "Disable WordPress application passwords" option, and similar options in other security plugins or at your host, can stay enabled.

If the connection still fails while a security plugin is active:

1. Check that clicking **Connect to Sorank** opens Sorank. If nothing happens, see the previous question.
2. In Wordfence, open **Tools > Live Traffic** and look for a blocked request to `/wp-admin/admin.php?page=sorank` or to `/wp-json/sorank/`. When the firewall blocked it, click **Add Param to Firewall Allowlist** on that request, then retry the connection from the **Sorank** menu.

Every `/wp-json/sorank/` route requires the Sorank access token, so allowing these requests does not open them to anyone else.

= Sorank says my site is connected, but publishing fails with "Missing Authorization header." =

Some hosts (typically Apache running PHP as CGI/FastCGI) remove the standard HTTP `Authorization` header before WordPress can read it. Pairing still succeeds, but every request Sorank sends afterwards is rejected, so disconnecting and reconnecting does not help.

1. Update the Sorank plugin to version 2.1.5 or later. Sorank also sends the token in an `X-Sorank-Authorization` header, which these hosts forward, so no server change is needed.
2. If it still fails, add this line at the top of the `.htaccess` file at the root of your WordPress site, above `# BEGIN WordPress`:

`SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1`

3. If you cannot edit `.htaccess` (for example on Nginx or managed hosting), send this to your hosting support: "Please forward the HTTP Authorization header to PHP for requests to /wp-json/ on my site (for example with CGIPassAuth On, or SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1 on Apache). The Sorank plugin uses it to authenticate publishing requests."

= Sorank cannot sync categories or publish on a site protected by All-In-One Security (AIOS) =

AIOS's "Disallow unauthorized REST requests" option rejects every REST request that does not come from a logged-in WordPress user, including Sorank's server-to-server calls. Since version 2.1.6 the plugin adds its `sorank/v1` routes to the AIOS REST allow-list automatically, so you can keep that option enabled. Every Sorank route still requires the Sorank access token. Update the plugin, then retry from Sorank.

= My SEO meta description / focus keyword is empty after publishing =

The plugin writes both Yoast SEO and Rank Math meta keys on every publish, but you need the corresponding SEO plugin (Yoast or Rank Math) to be active and at least one of them to be selected in your Sorank publishing settings.

= Does the plugin work with Elementor? =

Yes. The plugin includes Elementor compatibility: published posts render correctly both on Elementor-powered blog pages and on sites using Elementor Pro Theme Builder "Single Post" templates. The plugin detects a "Single Post" template and lets it display Sorank articles; the **Elementor Theme Builder compatibility** option on the Sorank settings page applies the same behavior when no template is detected. SEO audit fixes you approve in Sorank also apply inside the text, heading and image widgets of posts built in the Elementor editor, without changing their other widgets or styles.

= Does the plugin send anything when I am not publishing? =

No. Outbound calls to Sorank only happen during pairing (initiated by you) and disconnect (initiated by you). Article publishing requests are inbound calls from Sorank to your site, not the other way around.

= What is the /<key>.txt file served by the plugin? =

It is the IndexNow key file of your Sorank connection. IndexNow (used by Bing, Yandex, Seznam, Naver, Yep and Amazon) checks that file before accepting the list of pages Sorank publishes on your site. Sorank sends the key with its authenticated requests; the plugin answers only that exact path, with the key alone. Key files created by other IndexNow plugins keep working.

== Screenshots ==

1. The Sorank admin page when the site is not yet connected.
2. The same page after a successful pairing, with the connected Sorank account and site URL.
3. The Elementor Theme Builder compatibility setting.

== External Services ==

This plugin connects to Sorank (https://www.sorank.com), an SEO SaaS that publishes articles to your site. The connection is required for the plugin to function: without it, the **Connect** button cannot pair your site and no articles can be published.

= Sorank pairing exchange =

When you click **Connect to Sorank** in the WordPress admin, your browser is redirected to `https://app.sorank.com/integrations/wordpress/pair` with the following query parameters: your site URL, a random `state` nonce, a PKCE `code_challenge`, the plugin version, and a `return_url` pointing back to your WordPress admin.

After you authorize the pairing in Sorank, your browser is redirected back to your WordPress admin with a `pairing_code` and `state`. The plugin then makes a server-to-server POST request to `https://app.sorank.com/api/v1/cms-integrations/wordpress-plugin/exchange` containing your site URL, the pairing code, the state nonce, the PKCE code verifier, and the plugin version. Sorank responds with a long-lived bearer token and the email address of the Sorank account that authorized the pairing.

= Sorank disconnect notification =

When you click **Disconnect** in the WordPress admin, the plugin makes a best-effort POST request to `https://app.sorank.com/api/v1/cms-integrations/wordpress-plugin/notify-disconnect` containing your site URL and the bearer token. The plugin then deletes the local copy of the token regardless of whether Sorank could be reached.

= No other outbound calls =

The plugin does not send analytics, telemetry, error reports, or any other data to Sorank or to any third party. All other Sorank communications are inbound (Sorank calling your site's `/wp-json/sorank/v1/*` routes with a bearer token).

When Sorank publishes an article on your site, Sorank's servers (not the plugin) submit its URL to IndexNow (https://www.indexnow.org), the protocol shared by Bing, Yandex, Seznam, Naver, Yep and Amazon. IndexNow then reads the key file the plugin serves at `/<key>.txt` to confirm the submission comes from your site.

= Terms and privacy =

Sorank Terms of Use: https://www.sorank.com/terms-of-use
Sorank Privacy Policy: https://www.sorank.com/privacy-policy

== Privacy ==

The plugin stores the following on your WordPress site:

* `sorank_access_token`: the bearer token issued by Sorank during pairing, encrypted at rest.
* `sorank_encryption_secret`: a random 256-bit secret generated at first pairing and used to encrypt the access token. Never leaves the site.
* `sorank_authkey_fingerprint`: a one-way SHA-256 fingerprint of `AUTH_KEY` taken at install time. Used to detect (and report anonymously to Sorank) whether a security plugin rotated your salts, since salt rotation was the leading cause of disconnections before 2.0.5. The first 8 hex characters of the fingerprint are anonymized for the diagnostic.
* `sorank_connected_email`: the email address of the Sorank account that authorized the pairing.
* `sorank_connected_site_url`: the site URL recorded at pairing time.
* `sorank_connected_at`: the Unix timestamp of the pairing.
* `sorank_paired_user_id`: the ID of the WordPress administrator who connected the site (for a single site connected before 2.3.0, the first administrator allowed to save unfiltered HTML who opens the WordPress admin); Sorank writes run with that user's capabilities. Removed on disconnect.
* `sorank_theme_builder_compat`: the on/off value of the Elementor Theme Builder compatibility option.
* `sorank_indexnow_key`: the IndexNow key of your Sorank connection, public by design since it is served at `/<key>.txt`.
* `sorank_generated_layout_repair` and `sorank_generated_layout_repair_offset`: progress of the one-time conversion of articles published earlier as an Elementor layout back into standard posts.
* `sorank_media_cleanup` and `sorank_media_cleanup_cursor`: progress of the one-time removal of the unused copies of article images. Images Sorank uploads also carry the address they were imported from (`_sorank_source_url`), so a retry or an update of the same post reuses them, and the last time Sorank reused them (`_sorank_image_used_at`), so the cleanup leaves them alone; `_sorank_image_deleting` marks an image the cleanup is removing.
* Short-lived transients prefixed with `sorank_pairing_` containing the PKCE verifier during an in-progress pairing (auto-expire after 10 minutes).

All of these are removed when the plugin is uninstalled through the standard WordPress uninstall flow.

The plugin does not set cookies and does not track site visitors.

== Changelog ==

= 2.6.4 =
* Fix publications failing with WordPress's "There has been a critical error on this website" on hosts with a short PHP time limit (often 30 seconds): generating the thumbnails of several large images could outlast it. Each image and the final save of the article now get their own time budget.
* A retry after a failed publication reuses the images the failed attempt already imported, even when it stopped while WordPress was generating their thumbnails: the missing sizes are generated, the image is not uploaded again.
* Remove the unused copies of article images that failed attempts or updates left in the Media Library. Only exact copies of an image Sorank uploaded are removed (images the plugin recorded, or named the way Sorank names its images), and only when nothing on your site uses them: no post, page, excerpt, comment, category description, page builder element, gallery, featured image, logo, metadata or setting names their file or their ID, no plugin table (sliders, galleries, custom fields) references them, and no plugin recorded data on them. Images you uploaded yourself are never touched, and an image is kept whenever a check cannot complete. The cleanup runs in the background (WP-Cron), an hour after each publication or edit, and once over the articles earlier versions published, in small batches.
* When a PHP fatal error still interrupts a Sorank publication, the error returned to Sorank only names its kind (time limit, memory) and the plugin or theme involved, which helps Sorank support find the cause. The error text and file paths are no longer sent, even with WP_DEBUG_DISPLAY on.

= 2.6.3 =
* Fix duplicate images in the Media Library: when Sorank updates an article it already published, the plugin reuses the images it imported earlier for that article instead of adding a new copy on every update. New images are attached to their article, and each article keeps its own images, so updating one article never changes the alt text of another.
* Images imported by an earlier version, or deleted from the Media Library, are imported once more on the next update, then reused. The plugin records the source address of each image it imports in the attachment's `_sorank_source_url` field.

= 2.6.2 =
* Polylang support: articles published by Sorank are now filed under the language of the article instead of the site's default language, before their category is saved. Polylang no longer creates a copy of the category in the default language.
* The category list sent to Sorank includes the language of each category, so Sorank only offers an article the categories of its own language.
* An updated article keeps its language when it is already linked to translations. Sites without Polylang are unchanged.

= 2.6.1 =
* Fix the **Connect to Sorank** button doing nothing on sites whose Content Security Policy only allows form submissions to the site itself (`form-action 'self'`, often set in `.htaccess` or by a security headers plugin). Chrome, Edge and Safari applied that rule to the redirect to Sorank. The button is now a link, so it opens Sorank without any change to your security headers.

= 2.6.0 =
* Publish articles as native Gutenberg blocks (paragraphs, headings, lists, tables, images, quotes) on sites using the block editor, so they open as editable blocks instead of one Classic block. Posts already published keep their content until Sorank updates them.
* Sites using the Classic Editor, and posts displayed through an Elementor layout generated by Sorank, keep receiving the same HTML as before.
* Keep the size of article images bounded in the block editor and on the site.

= 2.5.0 =
* Serve the IndexNow key file of your Sorank connection at `/<key>.txt`, so Sorank can notify Bing, Yandex, Seznam, Naver, Yep and Amazon through IndexNow each time it publishes an article on your site. Sorank sends the key on its authenticated requests; the plugin keeps the last valid one and answers that exact path with the key alone, in plain text.
* Only that path is served: key files of other IndexNow plugins (Rank Math, Microsoft IndexNow) keep working, and every other request follows the normal WordPress flow. The key is removed when the plugin is uninstalled.

= 2.4.1 =
* Fix articles published by Sorank showing no title (H1), featured image or author on sites using an Elementor Pro Theme Builder "Single Post" template: the plugin now detects such a template and saves articles as standard WordPress posts so the template applies, without having to enable the Elementor Theme Builder compatibility option.
* When the compatibility mode applies (option enabled or template detected), articles Sorank published earlier as an Elementor layout are turned back into standard posts once, from the WordPress admin, so they get the site's single post layout too. Posts not published by Sorank and layouts built in the Elementor editor are never changed.
* In compatibility mode, a Sorank rewrite that replaces a layout built in the Elementor editor now saves the rewritten article as a standard post, so the Single Post template keeps applying.

= 2.4.0 =
* Apply Sorank SEO audit body fixes (links, image alt text, image replacements, headings) to posts built in the Elementor editor: `GET /wp-json/sorank/v1/articles/{id}` exposes the static text, heading and image widgets of the layout, and `POST /wp-json/sorank/v1/articles/patch` writes each change into its own widget. Other widgets, the layout and its styles stay untouched, and Elementor's cached render is purged so the live page shows the change.
* Add a `force_elementor_document` option to `POST /wp-json/sorank/v1/articles/update` so a Sorank audit rewrite replaces an Elementor layout with the rewritten article, even when the Elementor Theme Builder compatibility option is on.
* Advertise the new `articles.elementor_patch` and `articles.force_elementor_document` capabilities in `GET /wp-json/sorank/v1/site`.

= 2.3.0 =
* Add an authenticated `GET /wp-json/sorank/v1/articles/{id}` endpoint returning one post with its SEO title, meta description, focus keyword, canonical URL, noindex flag, featured image, Elementor state, revision and content hash, so Sorank can snapshot a post before applying an SEO audit fix.
* Add an authenticated `POST /wp-json/sorank/v1/articles/patch` endpoint for partial updates: only the fields sent are changed, an optional revision check refuses the update when the post changed in WordPress, and the body of posts built with Elementor is never overwritten (metadata fixes stay available).
* Write SEO title, meta description, canonical URL and noindex for Yoast SEO and Rank Math, with a built-in fallback when no SEO plugin is active.
* Store Article structured data (JSON-LD) sent by Sorank and print it only when the active SEO plugin does not already output Article schema.
* Run Sorank's authenticated writes with the capabilities of the administrator who connected the site, so WordPress's HTML filter applies exactly as for that administrator's own edits: on a standard site, embedded videos, scripts, forms, SVG and inline styles sent by Sorank are kept; on multisite (for site administrators who are not super admins) or with `DISALLOW_UNFILTERED_HTML`, new article bodies are filtered like the administrator's edits. Metadata-only fixes and status changes never alter the stored body. Sites connected with an earlier version keep the HTML filter until a pairing administrator is known: on a standard site, the first administrator allowed to save unfiltered HTML who next opens the WordPress admin is recorded; on multisite, no administrator is recorded until an administrator disconnects and reconnects the site from its Sorank settings page. Posts and images created by Sorank keep the author they had with earlier versions.
* Report the active SEO plugin in `GET /wp-json/sorank/v1/site` so Sorank offers SEO field fixes only where they reach the page, read SEO fields from the active SEO plugin only, keep SEO plugin variables such as `%%sitename%%` and percent signs in SEO text, and write the built-in SEO fields on publish and update when no SEO plugin is active.

= 2.2.0 =
* Add an authenticated, paginated, read-only `GET /wp-json/sorank/v1/articles` endpoint so Sorank can audit published post source content and SEO metadata without crawling every public URL.

= 2.1.6 =
* Fix category sync and publishing on sites protected by All-In-One Security (AIOS) with "Disallow unauthorized REST requests" enabled. The plugin now adds its `sorank/v1` routes to the AIOS REST allow-list, so Sorank's server-to-server requests are no longer rejected with "You are not authorized to perform this action.". Every route still requires the Sorank access token.

= 2.1.5 =
* Fix publishing on hosts that strip the HTTP Authorization header before it reaches PHP (Apache running PHP as CGI/FastCGI, common on shared hosting). Sorank now also sends its bearer token in an `X-Sorank-Authorization` header, which the plugin reads when `Authorization` is missing. The token is validated exactly as before. Sites where pairing succeeded but every publication failed with "Missing Authorization header." now work without any server change.

= 2.1.4 =
* Prevent duplicate articles when WordPress finishes a slow publication after Sorank loses the HTTP response. Repeated requests for the same Sorank article now return the original post, and concurrent requests share a durable publication claim.

= 2.1.3 =
* Allow Sorank to publish when no category is selected. WordPress now assigns the site's default category, while an explicitly selected category is still validated before publishing.

= 2.1.2 =
* Fix retroactive link edits not appearing on Elementor-built posts: after Sorank updates an already-published article, the plugin now purges Elementor's cached render (compiled CSS and cached element markup) so the refreshed content, including newly added editorial links, shows on the live page instead of a stale version. The update endpoint also reports whether the post is Elementor-managed.

= 2.1.1 =
* Make plugin version detection robust to security and optimization layers that strip response headers (SiteGround Security Optimizer's "Hide WordPress version", Wordfence, Cloudflare). The plugin version is now included in the JSON body of every `/wp-json/sorank/v1/*` response, so Sorank can connect, sync categories and publish without any hosting change even when the `X-Sorank-Plugin-Version` header is removed. The header is still emitted for backward compatibility.

= 2.1.0 =
* Add support for editing already-published articles from Sorank. A new `/wp-json/sorank/v1/articles/update` endpoint re-sideloads new images, rewrites in-body URLs and refreshes the post (title, content, slug, category, featured image, Yoast and Rank Math meta, Elementor data) in place via `wp_update_post`.
* Add a `/wp-json/sorank/v1/articles/status` endpoint so Sorank can unpublish an article (revert it to draft) or re-publish it later without creating a duplicate post or changing its URL.
* The publishing endpoint now honors a `status` field, enabling Sorank's "publish as draft" option so generated articles can be reviewed before going live.

= 2.0.5 =
* Fix recurring disconnections caused by WordPress salt rotation (notably from security plugins like iThemes Security). The token is now encrypted with a per-install secret stored in `wp_options` instead of `AUTH_KEY`, so rotating salts no longer invalidates the stored token. Existing 2.0.x tokens are migrated transparently on first read after upgrade; no re-pairing required for users on a non-rotated site.
* Add an anonymized diagnostic ping sent to Sorank when the plugin detects that `AUTH_KEY` has changed since the install fingerprint was recorded. Only the first 8 hex characters of the old and new SHA-256 fingerprints are sent; `AUTH_KEY` itself never leaves the site.

= 2.0.4 =
* Add `GET /sorank/v1/articles/by-slug` endpoint so Sorank can fetch a post's real permalink instead of synthesizing one. Fixes an edge case where the displayed published URL pointed to the wrong location after a slug collision.

= 2.0.3 =
* Remove the optional Plugin URI header from the main plugin file.

= 2.0.2 =
* Add "Elementor Theme Builder compatibility" option in the Sorank settings page. When enabled, articles are saved as plain WordPress posts so a Single Post Theme Builder template (Elementor Pro) applies via its display conditions.

= 2.0.1 =
* Fix Elementor Pro Theme Builder "Single Post" templates not applying to articles published via Sorank. Posts now use the default page template so Theme Builder display conditions can match.

= 2.0.0 =
* One-click pairing flow from your WordPress admin (no more Application Passwords).
* Custom REST API under `/wp-json/sorank/v1/` that avoids the rate limits of security plugins on `/wp-json/wp/v2/`.
* Single-request publishing: article and all images are handled in one call.
* Long-lived bearer token, encrypted at rest with your site `AUTH_KEY`.
* Disconnect from either side (WordPress admin or Sorank dashboard).
* Publishing preserves Yoast SEO, Rank Math, Elementor and OceanWP compatibility.

== Upgrade Notice ==

= 2.6.4 =
Fixes publications failing with a "critical error" on hosts with a short PHP time limit, and removes the duplicate article images earlier versions left in the Media Library.

= 2.6.3 =
Updating an article from Sorank no longer adds a copy of each of its images to the Media Library.

= 2.6.2 =
On Polylang sites, articles are published in their own language instead of the site's default language.

= 2.6.1 =
Fixes the Connect to Sorank button doing nothing on sites with a `form-action 'self'` Content Security Policy.

= 2.6.0 =
Articles published by Sorank now open as native blocks in the block editor instead of one Classic block.

= 2.5.0 =
Lets Sorank notify Bing and the other IndexNow search engines of every article it publishes on your site, by serving your connection's IndexNow key file.

= 2.4.1 =
Restores the title, featured image and author of Sorank articles on sites using an Elementor Pro "Single Post" template, including articles already published.

= 2.4.0 =
Required for applying Sorank SEO audit fixes and rewrites to posts built in the Elementor editor. Fixes change only the affected widgets; other widgets and styles are kept.

= 2.3.0 =
Required for applying Sorank SEO audit fixes to existing articles. Only the fields you approve in Sorank are changed, and Elementor layouts are preserved.

= 2.2.0 =
Enables faster source audits through the existing secure Sorank connection. The endpoint is read-only and does not modify posts.

= 2.1.6 =
Recommended update if your site uses All-In-One Security (AIOS). Sorank can sync categories and publish without disabling "Disallow unauthorized REST requests".

= 2.1.5 =
Recommended update if Sorank says your site is connected but publishing fails with "Missing Authorization header". No server change is needed after updating.

= 2.1.4 =
Recommended update for scheduled publishing. It prevents repeated requests after a timeout from creating duplicate posts.

= 2.1.3 =
Recommended update for sites that do not expose any selectable categories to Sorank. Articles can publish using the site's default WordPress category.

= 2.1.0 =
Adds article editing from Sorank: you can now update an already-published article on your site and unpublish or re-publish it without creating duplicate posts. Recommended update; no breaking change, existing connections keep working.

= 2.0.5 =
Strongly recommended update if you have been forced to re-pair the plugin manually over time. The token is now stored with a key that survives WordPress salt rotation by security plugins. Existing tokens migrate automatically on first read.

= 2.0.4 =
Recommended update. Sorank can now read back the real permalink of a published post, which avoids broken URLs when a slug clashes with an existing post or media file.

= 2.0.3 =
Housekeeping release. No functional change; safe to update.

= 2.0.2 =
Adds an Elementor Pro Theme Builder compatibility toggle for "Single Post" templates. No breaking change; existing connections keep working.
