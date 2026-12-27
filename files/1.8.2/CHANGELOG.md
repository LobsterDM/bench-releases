# Changelog

All notable changes to Bench core. Versions follow [semantic versioning](https://semver.org/). Sites install new versions from **Admin → Updates** (see README → Updates).

## Unreleased

## v1.8.2 — Automatic updates work on every kind of hosting

- **Fix releases now install by themselves on all servers.** On hosting where PHP can't carry on after sending a page (plain FastCGI or CGI, and PHP as an Apache module), Bench only looked for updates when someone opened the admin, so a quiet site could go weeks without security fixes. Now, when a check is due, a page view makes the site ask itself to do it in a separate request. That request is signed by the site, does nothing unless a check is due, and only goes to the site's own address. If the server can't reach itself, Bench tries less and less often, and still checks during admin visits as before.
  - **A site that's stuck on an older version needs this update installed by hand once**, from Admin → Updates. It looks after itself from then on.
- **A brief server or Cloudflare error no longer undoes a good update.** If the site answers with a "gateway" error (502–504, or Cloudflare's 520–530) straight after an update, Bench tries again twice. If the error stays, the old version is put back as before, but the update gets one more automatic try a day later instead of being skipped for good. An error in Bench itself still undoes the update straight away.
- **The admin warns you when a fix release is overdue.** If one hasn't installed within 48 hours of coming out, every admin screen says so, with the reason.
- **Claude can see whether updates are installing.** The connector's site overview (`get_site`) includes when the site last checked, any error, the last update, and whether a fix release is overdue. It's only shown to a signed-in Claude connection.
- Tests: `tests/updater.sh` (background updates, their tokens and waits, server errors after an update, overdue warnings), `tests/connector.sh` (`get_site`).

## v1.8.1 — Security fixes, and Claude can check the site's PHP version

- **Claude can see which PHP the site runs.** The connector's site overview (`get_site`) now includes the PHP version, how PHP runs (e.g. as an Apache module or PHP-FPM), whether it has the security fixes Bench knows about, any PHP warnings from Admin → Security, and the date that PHP version stops getting security fixes. Someone looking after several Bench sites can ask Claude which hosts need to update PHP. It's only shown to a signed-in Claude connection, never on public pages.
- **Security fixes** (20 December 2026 security review):
  - **Admin → Security knows about PHP's 17 December 2026 security release** (5 critical bugs, mainly affecting PHP running as an Apache module). Sites on PHP older than 8.2.37, 8.3.38, 8.4.29, 8.5.14 or 8.6.1 get a red warning to pass to the host. PHP release candidates (e.g. 8.4.29RC1) are no longer counted as the finished release.
  - **Claude can't add scripts to pages while it isn't allowed to edit code.** Custom HTML / embed sections can only be added or changed in the admin (Claude can still move, hide or remove them, and edit the rest of the page). Restoring a page or item backup through Claude, or Undo in Admin → Connections, is refused if it would bring back embed code that isn't there now; Admin → Backups can still restore it.
  - **The Google Analytics ID counts as code for Claude**, because a Google Tag Manager container can run any script. Claude can't change it unless it's allowed to edit code; editors can, as before.
  - **Facebook and Instagram links must be web addresses.** Anything else (such as `javascript:`) is dropped, including values saved before this version; an address typed without `https://` gets it added.
  - **Nobody can block the owner from connecting Claude.** Sign-ins in progress aren't stored any more: the sign-in form carries the request, signed by the site, so opening lots of sign-in links can't push out the owner's. Each sign-in can only be used once.
  - **Claude sign-in accepts this site's address in any letter case, with or without `www.` and `:443`**, so it no longer fails on hosts where the address Claude uses differs slightly from Bench's.
  - **Editors aren't logged out in the middle of a slow upload.** After the session ID changes, requests already on their way can use the old one for 5 minutes (was 1), and after that the old ID no longer sends a cookie that replaced the new one.
  - **A cookie named `*` or `bench…` in Other cookies no longer makes Reject impossible.** Such names are ignored when deleting cookies, and the visitor's own choice is never deleted.
  - Restoring a backup writes the file in one step, so a half-restored file is never served.
  - Tests: `tests/smoke.sh` (PHP advisory and versions), `tests/connector.sh` (code permission for pages, sections, the Google ID and restores; social links; sign-in links; address check; session ID changes), `tests/consent.sh` (cookie names).

## v1.8.0 — Security fixes, cookie banner, privacy notice and the Editorial theme

- **Security fixes** (December 2026 security review):
  - **Admin → Security knows about PHP's 19 November 2026 security release** (PHPAfterShell, CVE-2026-126714, and 6 more critical bugs). Sites on PHP older than 8.2.36, 8.3.37, 8.4.28 or 8.5.13 get a red warning to pass to the host. It also warns once a PHP branch stops getting security fixes (PHP 8.2 from 1 January 2027), with the date and which version to move to.
  - **Claude sign-in hardened.** The sign-in link's `state` (1–255 printable characters) and `resource` (this site's own MCP address) are checked, and the token endpoint checks `resource` too. Sign-ins in progress are no longer kept in the PHP session, so nothing from the link is written into session files; the session only holds a random value tying the sign-in to the browser.
  - **Request bodies are read in full or refused** with `413` (64 KB for Claude sign-in, 2 MB for the admin, 12 MB for the connector), never left half-read, which closes the PHP-FPM request smuggling bug (CVE-2026-129289) on hosts that reuse connections. `web.config` and the nginx rules in the README also cap requests at 13 MB.
  - **Admin sessions:** the cookie is marked Secure behind Cloudflare or a proxy too, and is named `__Host-bench_admin` on HTTPS at the root of a domain (so everyone is logged out once after updating). Editors are signed out after 2 hours without using the admin or 12 hours after logging in (`session_idle_minutes`, `session_max_hours` in `config.php`); unsaved edits are kept, as before. The session ID changes every 15 minutes.
  - **Log out is a button** that sends the security token, so another website can't log editors out with a link. It looks the same.
  - **Claude's `restore_backup`, and Undo in Admin → Connections, keep the current code settings** (Extra `<head>` code, form embed, analytics and marketing code) while Claude isn't allowed to edit code, so an old settings backup can't bring back old scripts.
  - **Updates on hosts without curl** (Fasthosts Windows) follow redirects only to `https://` on GitHub or the update server itself, at most 5, and always send `https` in lower case (CVE-2026-128064).
  - Tests: PHP advisory and end-of-life dates (`tests/smoke.sh`), sign-in checks, request sizes, sessions, logout and restores (`tests/connector.sh`), 413s on Apache (`tests/apache.sh`), redirects without curl (`tests/updater.sh`).
- **Fix: images broke on some hosts.** `uploads/.htaccess` no longer asks for `Options -ExecCGI`, which hosts such as Fasthosts don't allow in `.htaccess`; there it turned every image into a 500 error. Scripts in `uploads/` are still refused by the file's other rules.
- **Cookie banner and cookie page**, built in, for UK GDPR / PECR. Set up in **Settings → Cookies**.
  - **Google Analytics:** enter the ID (`G-…`, or `GTM-…` for Tag Manager) and Bench adds the Google tag with Consent Mode v2. By default Google's script doesn't load at all until the visitor accepts; "Consent Mode advanced" is an option. Tick *Google Ads / advertising features* if the tag is linked to Ads, and visitors are also asked about marketing cookies.
  - **Other tracking code** (Clarity, Hotjar, Meta Pixel, LinkedIn…) goes in *Other analytics code* or *Marketing code* and only runs once that category is accepted.
  - **The banner** appears only when the site has something optional to ask about, and only until the visitor chooses. Accept and Reject are equally prominent. It sits at the top of the page in the normal flow (no overlay, so it never hides focused content, and no layout shift for returning visitors), and focus moves to the confirmation after a choice.
  - **The cookie page** (`/cookies` by default, changeable) lists every cookie by category, with a form to change the choice. It works with no setup; if a page has that address, the list follows its sections. Google Analytics' and Bench's own cookies are listed automatically; add others in *Other cookies*. Plugins can list theirs with `register_cookie()`.
  - Withdrawing consent deletes that category's cookies and reloads the page so running scripts stop. Offering a new category asks visitors again.
  - Every theme has a *Cookies* link in the footer. **Custom themes:** add `<?= bench_body_open() ?>` straight after the skip link and `<?= bench_cookie_link() ?>` in the footer. Without the first, the banner still appears (moved up by script).
  - **Admin → Security** warns if analytics or tracking code is in Extra `<head>` code, the form embed or an HTML section, where it runs before visitors agree, and says which ID to move for Google Analytics.
  - Welsh wording throughout (please have a Welsh speaker check it before a bilingual site goes live).
  - Tests: `tests/consent.sh` (server checks, plus browser checks in `tests/consent.py`), and the accessibility suite now runs every theme with the banner showing, plus the cookie page.
- **Privacy notice**, built in at `/privacy` (Settings → **Privacy**). It writes itself from the site's settings, so it stays accurate when features change: the contact form service, Google Analytics and other consent code, Google Fonts (if the theme uses them), the Google Maps embed, Cloudflare (detected from the request) and the host. Owners add their legal name, an optional ICO number, how long they keep enquiries and anything else they do. If a page already has that address, it's shown as it is (the owner's own policy). The admin help says it's a starting point, not legal advice.
  - Every theme's footer links to it; contact forms have a one-line note linking to it, and the cookie page links to it.
  - Custom themes: add `<?= bench_privacy_link() ?>` beside `bench_cookie_link()` in the footer.
- **Google Maps loads only when asked.** The contact section's map is now a *Show map* button with an *Open in Google Maps* link, because Google sets cookies through the embed. The cookie page and privacy notice mention it when a page uses the map.
- **New theme: Editorial**, for blog-led sites such as agencies, advice sites and publishers. White pages, a deep red brand colour and coral buttons (both changeable in Settings), and system fonts, so there's nothing to download but one stylesheet.
  - With the Blog plugin on, a *Topics* bar under the header links to each blog category (on phones the topics move into the menu), and the footer gets a Topics column.
  - The last menu item is shown as a button, e.g. "Book a consultation".
  - Published pages that aren't in the menu (cookie policy, guides…) are listed under *More* in the footer.
  - The first post in a full blog grid becomes a wide featured card; post text is set in a serif for easier long reading.
  - A page whose sections have no main heading (e.g. a home page that opens with a list of posts) gets one for screen readers.
  - Built and tested to WCAG 2.2 AAA like the other themes; the accessibility suite now runs it too (default and custom colours, Welsh, and 200% text).
- Welsh wording for "Topics", "Blog topics" and "More".

## v1.7.1 — No false web-shell warning after an update

- **Admin → Security no longer reports update backups as unexpected PHP files.** Before an update, Bench saves copies of the files it's about to replace in `content/_updates/backups/`. The web-shell check now recognises these copies, but only after checking each one is byte-for-byte the file Bench saved (by its SHA-256, recorded in the backup from this version on, and for older backups taken from the previous release's file list). Anything else in that folder, or a copy that's been changed since, is still reported.
- **Tests:** the updater test checks that update backups don't trigger the warning, and that a file planted in a backup folder, or an edited copy, still does.

## v1.7.0 — Text follows the visitor's text size

- **Text follows the visitor's own text size.** All themes and the Car Stock, Van Stock and Blog plugins now size text in `rem` and switch layouts at `em` breakpoints, and pages include `<meta name="text-scale" content="scale">`. Someone who has set larger text in their browser, or on their phone (iOS Dynamic Type, Android font size), now gets larger text; before, only zooming worked. At the normal text size, pages look exactly as before (checked screen by screen in every theme), except:
  - On 320px-wide phones, car and van cards and Trade's features list no longer run 10–20px into the right-hand margin (auto-fitting grids now use `minmax(min(…rem, 100%), 1fr)`).
  - Large text layouts: long words in headings, the footer business name, captions, contact details and form hints wrap rather than widen the page; on a phone with large text the header's call and menu buttons can move to a second row, vehicle key facts go to one column, and the View button can sit under the price (`@media (max-width: 18em)`, which never matches at the normal text size). The floating call button on Fresh and Executive wraps instead of running off the screen.
  - **For theme authors:** size text in `rem` (never `px`), use `em` in media queries, and don't set a font size on `html` or `:root`.
- **Tests:** the accessibility suite now also runs every public page with the browser's text size at 200%, on desktop and on a 390px phone (`BENCH_A11Y_TEXT_SCALE`). The pixel contrast sampler handles large-text runs, and an unmeasured sample now records why.

## v1.6.3 — Updates on 32-bit PHP

- **Update checks now work on 32-bit PHP without sodium**, which some Windows hosting still runs (Fasthosts, for one). There, every release was reported as *"not signed by the Bench release key"*: Bench's built-in signature check needs 64-bit PHP, and the pure-PHP library's 32-bit version turned out to reject about 1 in 6 genuine signatures, so it can't be used either.
- **Releases now carry a second signature (ECDSA P-256)** alongside the existing one. Sites on 32-bit PHP without sodium check it with PHP's OpenSSL extension, which does the maths natively. All other sites keep checking the original signature exactly as before.
- **Sites on 32-bit PHP need `bench-1.6.3.zip` uploaded by FTP once.** After that, updates work from Admin → Updates.
- CI builds a 32-bit PHP (OpenSSL; no sodium, zip or curl) and runs the whole updater test with the site on it (`tests/build-php32.sh`, `BENCH_SITE_PHP=… tests/updater.sh`).

## v1.6.2 — Updates work on servers without trusted certificates

- **Update checks now work on Windows hosting such as Fasthosts.** PHP there has no list of trusted certificate authorities, so every check failed with *"unable to get local issuer certificate"*. Bench now ships Mozilla's list (`core/vendor/cacert/cacert.pem`, from certifi) and retries with it when the server's own list is missing. Certificates are still fully checked: a server whose certificate isn't trusted is still refused.
- **Sites on 1.6.1 or earlier with this problem can't download this release themselves,** so upload `bench-1.6.2.zip` by FTP once.
- **Admin → Updates** no longer says "Bench is up to date" when the check failed. It says Bench couldn't check, and the pop-up gives the reason.

## v1.6.1 — Short links on Windows hosting, faster pages

- **Short links now work on Windows hosting** such as Fasthosts' Windows plans. These servers run IIS, which ignores `.htaccess`, so links stayed as `index.php?p=vans`. Bench now ships a **`web.config`** that gives IIS the same short links, folder protections, read-only public pages and security headers as `.htaccess`. Tested on Fasthosts (IIS 10, PHP 8.3).
- **Admin → Security** recognises IIS and reports whether the `web.config` rules are active, instead of warning about `.htaccess`.
- Updates keep a customised `web.config` (saving the new one as `web.config.new`), as they already did for `.htaccess`.
- Apache never serves `web.config` or `*.new` files.
- Bench also reads IIS's `X-Original-URL`, so the address a visitor asked for is used even if a server rewrites `REQUEST_URI`.
- **Faster-feeling pages** (from Google's Modern Web Guidance; see the project's Modern Web Guidance plan):
  - Photos now carry their width and height, so the page no longer jumps as they load.
  - The main photo at the top of a page (a hero background, a vehicle's first photo, a blog post's image) is fetched first.
- **Contact forms:** fields now start as "not invalid" for screen readers, so Firefox and Safari no longer read empty required fields as "invalid entry" before anyone has typed.
- **Admin:** text boxes grow with their text using the browser's own `field-sizing` where it's supported, with the old script as a fallback. Other small modernisations (`replaceChildren()`, `structuredClone()`) prepare the admin for a stricter Content Security Policy (Trusted Types).
- **Photo viewer (lightbox) uses the browser's own dialog** (`<dialog>` with `showModal()`). Screen readers can no longer wander into the page behind it, and the browser handles Escape, the back gesture on phones and returning focus to the photo. A click outside the photo closes it (`closedby="any"`, with a small fallback for older Safari). It looks the same. Themes in `custom/themes/` with their own lightbox CSS need the new `.lightbox` rules (see any built-in theme's `style.css`): a closed `<dialog>` must not be given `display`.
- New helpers for themes and plugins: `media_dims($path)` prints `width`/`height` for an uploaded image, and `bench_lcp_image($path)` marks the page's main image so `bench_head()` preloads it.

## v1.6.0 — Blog plugin and bilingual sites (English and Welsh)

- **This is a feature release,** so sites offer it in **Admin → Updates** and wait for someone to click **Update**. Before updating a site with a customised `.htaccess`, see the server rule change below.
- **New Blog plugin** (Admin → Plugins → Blog): posts with a featured image, categories, tags, author and date, like WordPress.
  - **Schedule posts:** pick a future publish date and the post goes live by itself at that time. Scheduled and draft posts are hidden from visitors but can be previewed while logged in.
  - A **Blog posts** section for the main blog list (category links, page numbers, category, tag and author archives) or a "latest posts" strip on any page.
  - Post pages at `/blog/<post-title>` with breadcrumbs, tags, newer/older links, `BlogPosting` structured data and a share image; an RSS feed at `/blog/feed`.
  - The post editor has the Accessibility check, and its text box has an **Image** button for photos in the post.
  - Claude can write and schedule posts through the connector.
- **New field types for plugins:** `datetime`, `multiselect` (checkboxes) and `tags`, plus typing suggestions (`suggest`) and options worked out on demand.
- **New collection options:** readable item addresses (`clean_ids`), `before_save`, `describe`, `subroutes`, `a11y_check` and `help`. Collection items can now have their own SEO title.
- Rich text keeps images (`<img>` from `uploads/` or `https://`, with their alt text). The Accessibility check flags images in text without a description.
- New icons: `pen` and `user`.
- `tests/blog.sh` (in the smoke CI job); the AAA audit now covers the blog list, archives, a post and the post editor.
- **Bilingual sites (optional), e.g. English and Welsh.** Switch on in Admin → Settings → Languages. Off by default, so existing sites don't change.
  - The second language lives under `/cy/` (or `/en/` on a Welsh-first site). Pages can have their own address in each language (`/cy/cysylltu`).
  - The page editor, vehicle editor and Settings show a translation box under every text field. Blank boxes fall back to the main language. The Pages list shows how much of each page is translated.
  - A language link in the top bar of every theme. `<html lang>`, `hreflang` and `og:locale` are set for each language. Fixed wording in themes, sections, forms, bench.js and the Car Stock, Van Stock and Blog plugins goes through `t()`. Blog dates show Welsh month names, and blog categories get a Welsh translation (Settings → Blog), line by line.
  - Welsh wording ships in `core/lang/cy.php` and the plugins' `lang/cy.php`. It's a first draft: have it checked by a Welsh speaker. `custom/lang/cy.php` overrides any of it for one site.
  - The Claude connector can read and write translations (`_t`). It merges them per language and marks translatable fields in `get_schema`.
  - Enquiry forms on Welsh pages send `language: Welsh` with the message.
  - Page addresses made from Welsh titles keep their letters: "Cysylltu â ni" becomes `cysylltu-a-ni`. Language codes such as `cy` can't be used as page addresses.
- **Server rule change:** the short-link rewrite in `.htaccess` and `router.php` now allows three-part addresses (`/cy/ceir/<id>`). Sites with a customised `.htaccess` get the new file as `.htaccess.new`. Copy the `RewriteRule … {0,2}` line across, or Welsh vehicle pages return 404 on Apache.
- **Themes copied into `custom/themes/`** keep working. To get the language link and the right `<html lang>` on Welsh pages, add `bench_language_switcher()` and `bench_html_lang()` (see `themes/trade/layout.php`).
- New `tests/i18n.sh` (bilingual sites, in the CI smoke job). `tests/blog.sh` covers a Welsh blog. `tests/connector.sh` covers translations, and the AAA audit has two bilingual runs.

## v1.5.2 — Updates work on hosts without sodium or zip

- **Updates now work on hosts that don't have PHP's sodium or zip extensions**, such as Fasthosts. Admin → Updates no longer asks you to get them enabled.
  - Without sodium, Bench checks each release's signature with built-in pure-PHP code (from paragonie/sodium_compat, the same code WordPress uses for this).
  - Without zip, Bench downloads only the files that changed, one at a time, and checks every file against the signed release before installing anything.
  - Hosts that have both work exactly as before.
- **Sites on 1.5.1 without sodium can't check this release themselves,** so upload `bench-1.5.2.zip` by FTP once. After that, updates install from Admin → Updates.
- Releases now also publish their files unpacked (`files/X.Y.Z/` in the release channel), with the file list's hash in the signed manifest.
- The updater test runs a second time with sodium and zip removed (`BENCH_NO_EXT=1 tests/updater.sh`).

## v1.5.1 — Automatic updates switched on

- **Updates now work.** This release has Bench's release signing key built in, so from here on sites find new versions in **Admin → Updates** and install fix releases by themselves. Sites on 1.5.0 or earlier need 1.5.1 uploaded by FTP once (the update package, `bench-1.5.1.zip`).
- **Admin → Claude is now Admin → Connections.** Same screen and the same address (`admin/?view=claude`), just a clearer name in the menu and page title.

## v1.5.0 — Updates, Claude connector, media trash and Executive theme

- **Admin → Updates:** sites now update themselves from the Bench release channel, like WordPress.
  - Bench checks twice a day. **Fix releases** (1.5.0 → 1.5.1) install automatically unless turned off; **feature releases** wait for someone to click **Update**.
  - Every release is **signed**. A site checks the signature, the package hash and every file's hash before installing, so a hacked download server can't push code to sites.
  - Before installing, the files being replaced are backed up. Afterwards the site's home page and admin are loaded, and **a broken update is rolled back automatically**. **Go back to …** undoes the last update by hand.
  - Only files Bench ships are replaced. `content/`, `uploads/`, `custom/` and `config.php` are never touched. A customised `.htaccess` is kept, with the new one saved as `.htaccess.new`.
  - Visitors see a short "back in a moment" page while files are swapped.
  - `'updates' => false` in `config.php` turns it off (for sites deployed with Git); automatic updates are off on Git checkouts anyway.
- **`custom/` folder** for site-specific changes that survive updates, like a WordPress child theme: copy any theme file to `custom/themes/<theme>/` to override it, or add `custom/custom.css`.
- **Claude connector.** Claude can edit a Bench site from a chat: change page text and sections, add or update vehicles and other collection items, add photos from a web address, and change site settings.
  - Switch it on in the new **Admin → Claude** screen, then add `https://<site>/admin/mcp.php` to Claude as a custom connector and sign in with a Bench login. It's off by default.
  - Sign-in is OAuth 2.1 with PKCE and dynamic client registration, with a Bench login and an "Allow Claude?" page (`admin/oauth.php`). Only Claude's addresses (and localhost) can receive sign-in codes. Tokens are stored hashed. Access tokens last an hour; refresh tokens last 30 days and are single use.
  - 22 tools (`admin/mcp.php`): read the site, pages, sections, items, settings, media and backups, and change pages, sections, items and settings. Upload images by URL (public addresses only), restore backups.
  - Claude can't change logins, plugins, updates, security settings or script-running "code" settings (`'connector_allow_code' => true` allows the last).
  - Every change goes through the same code as the admin (new `core/content-ops.php`), is backed up, and is listed in Admin → Claude with **Undo**. **Connected** apps can be disconnected.
  - `.htaccess` / nginx: `/.well-known/oauth-*` metadata, POSTs allowed to the connector endpoints, and the `Authorization` header passed to PHP.
  - New test `tests/connector.sh` (in the smoke CI job). The Apache test checks the connector routes, and the accessibility audit covers Admin → Claude.
- Admin nav labels stay available to screen readers on phones.
- **Media trash.** Deleting a vehicle, page or other item, or removing a photo from one and saving, moves each of its photos that nothing else uses to **Admin → Media → Trash**. Trashed photos go out of `uploads/` into `content/_trash/`, so they're off the website straight away.
  - In the trash: **Restore** one, **Delete for good**, or **Empty trash** to permanently delete everything.
  - Restoring an item or page from **Backups** brings its photos back from the trash.
  - Photos still used anywhere else are never moved. That includes rich text, settings, and items of plugins that are switched off.
  - **Media** now shows where each image is used, can filter to unused images, and has **Move unused to trash**. Its ✕ button now moves an image to the trash instead of deleting it outright, and warns if the image is in use.
  - Turn it off with `'media_trash' => false` in `config.php`.
  - New `core/media.php`, and API actions `trash_unused`, `trash_restore`, `trash_delete` and `trash_empty`. `media` now returns usage and the trash.
  - New test `tests/media.sh` (runs in the smoke CI job). The accessibility audit now covers the Trash tab.
- **Executive theme:** midnight blue, champagne gold and Cormorant Garamond headings, for chauffeurs, executive travel and professional services. Dark hero with an optional photo behind an overlay, ruled FAQs and features, framed call to action. Tested to WCAG 2.2 AAA with default and custom colours.
- New icons: `plane`, `briefcase`, `rings`, `glass`, `route`.
- **Fix (all themes):** the focused "Skip to content" link could sit over the sticky header (WCAG 2.4.12) when the announcement bar was short or switched off. When focused, it's now a full-width bar that pushes the page down. The keyboard tests now also check this with no announcement bar.
- **Release workflow** (`.github/workflows/release.yml` and `tools/release.php`): runs the tests, builds the update and full-install packages, signs them and publishes them to the release channel.
- Reflow fix: no sideways scrolling at 320px when the web fonts don't load (WCAG 1.4.10).
- Git repository, GitHub Actions CI (lint and smoke on PHP 8.2–8.4, updater, Apache security rules, WCAG 2.2 AAA audit), test suite in `tests/`, contributing guide and pull request template.
- `BENCH_VERSION` is now 1.5.0.

**Upgrading from 1.4.0 or earlier:** sites before 1.5.0 can't update themselves yet, so install 1.5.0 by hand once: unzip `bench-1.5.0.zip` (the update package, not `-full`) and upload its contents over the site by FTP. It contains no content, uploads or `config.php`, so nothing the client edited is overwritten. From then on, updates arrive in Admin → Updates.

## v1.4.0 — 2026-10-22 — Accessibility (WCAG 2.2 AAA)

- **Contrast:**
  - 7:1 for text in both themes and the admin; 3:1 for field borders and graphics.
  - Fresh buttons now use black text (white on coral had been 2.9:1).
  - Colours chosen in Settings are auto-adjusted to stay AAA, and the admin explains any change.
- **Keyboard and focus:**
  - Two-tone focus ring, 44px targets, skip link, and focus never hidden under the sticky header or mobile call bar.
  - The closed mobile menu is out of the Tab order, and opening it puts its links straight after the button.
  - The photo lightbox is a modal dialog (focus trapped, Escape returns focus).
- **No surprises:** stock filters no longer submit on change, and public links no longer open new windows.
- **Forms:** labels linked to fields, hints, required fields explained, text errors with a focused summary, and the honeypot hidden from assistive tech.
- **Text:** about 78 characters per line, 1.5 line spacing, paragraph gaps, reflow at 320px. Supports reduced motion and forced colours.
- **Admin:**
  - Labelled fields; real dialogs and ARIA tabs; section and list tools outside `<summary>`.
  - Sessions never lose unsaved work: keep-alive, no reload on 401.
  - Error messages persist until dismissed.
- **Content tools:** alt text fields for *Text & image* and gallery photos, an **Abbr** button, and an **Accessibility check** panel in the page editor.
- `BENCH_VERSION` is now 1.4.0.

## v1.3.0 — 2026-10-22 — Security hardening (PHP2Shell)

- **`.htaccess`:**
  - Public pages refuse anything but GET/HEAD, and multipart is only accepted by `admin/api.php`, so PHP never parses a request body outside the admin.
  - Blocks internals, `config.php`, `router.php`, plugin PHP, hidden files (not `.well-known`) and `.md`/`.zip`/`.patch` files.
  - Safer mod_php settings, and `X-Powered-By` removed.
- **Admin → Security:**
  - Checks PHP against known advisories (`core/security.php`), risky ini settings, HTTPS and whether the hardening rules are active.
  - Detects unexpected PHP files (web shells) and writable code.
  - Red banner while a critical PHP fix is missing; `security_acknowledged` in `config.php` covers backported fixes.
- **Admin hardening:** Content-Security-Policy with nonces, strict session mode, safer image path validation, and an optional IP allowlist (`admin/.htaccess`).
- nginx equivalents in the README.

## v1.2.0 — 2026-10-22 — Van Stock and automatic short links

- **Van Stock plugin:** vehicles collection with VAT-aware pricing, stock numbers and a van listings section, alongside Car Stock.
- **`pretty_urls` = `'auto'`:**
  - Short links switch on once the server is seen routing them, with an admin warning until then.
  - `ErrorDocument` fallback for hosts without mod_rewrite.
- **Trade theme:** dark and alt call-to-action fixes; AutoDealer and AutoRepair business types.
- PATH_INFO no longer counts as a working short link, and the listing count reads "1 car matches".

## v1.1.0 — 2026-10-19 — Plugins and Car Stock

- **Flat-file core:**
  - JSON content files with a PHP guard line, atomic writes and automatic backups.
  - A block-based page editor, settings, media library and backups.
- **Themes:** Trade and Fresh, with per-theme template overrides.
- **Contact forms:** via Web3Forms, Formspree, Basin or embeds — the server never sends mail.
- **Plugin system:** collections, section types, settings tabs and hooks.
- **Car Stock plugin** with the Ely Bridge Motors demo; demo packs switchable in the admin.
