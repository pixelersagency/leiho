# Changelog

All notable changes to Leiho (called Okno until 1.0.0-beta.11) are documented here. The project follows [Semantic Versioning](https://semver.org/). The plugin and the bridge package share one version number.

## [Unreleased]

## [1.1.8] — 2026-12-23

### Fixed

- **"Add Media" and "Add a gallery" missing in simplified mode.** Simplified mode turned the Code tab off by disabling quicktags, but `wp.editor.initialize()` only builds the media bar when both TinyMCE and quicktags are on. Editors and authors could only set the featured image. Quicktags stay on when the field takes media, and the Visual / Code tabs are removed instead.
- **Newsletter titles.** Characters that WordPress texturizes ("…", "’") were shown as codes (`&#8230;`) in the subject and title of article e-mails.

## [1.1.7] — 2026-12-08

### Fixed

- **Newsletter e-mails were never sent to subscribers.** Confirmed subscribers are private entries, and `get_the_title()` puts "Private:" before their title: the address was invalid and every recap, article and welcome e-mail failed (test sends to your own address worked). The address is now read raw (`Leiho_Newsletter::address()`); the test stubs add the prefix like WordPress, so this cannot come back unnoticed.

## [1.1.6] — 2026-12-03

### Changed

- **Newsletter screen.** Rebuilt for people who are not developers: a status card (sending on or off, subscribers, waiting for confirmation, e-mails sent); the four e-mails (weekly recap, new article, confirmation request, welcome) each with when it is sent, a preview and "Send me a test"; settings in sections (Sending, Weekly recap, News in the next recap) with a label and a plain explanation for every field and switches instead of checkboxes; the look of the e-mails (colour pickers, logos, fonts) and the sending pace folded into accordions; a sticky Save bar.
- **Subscribers.** Table with headers and a status per address (subscribed or not confirmed yet, unconfirmed addresses now listed), a count, an Export button, and "Add subscribers" (file or pasted addresses) separated from the list.

## [1.1.5] — 2026-12-03

### Added

- **Newsletter.** Forms › Newsletter. A Leiho form feeds the subscriber list (each message adds its address). Entries of the chosen content types get a "Send to newsletter subscribers" switch in the editor: once the entry is online, the e-mail leaves after a delay that lets the site rebuild. A recap of the week leaves on a set day and hour with the articles of the last 7 days, the upcoming events (filter `leiho_newsletter_events`) and an optional one-time "what is new"; an empty recap is not sent.
- **Double opt-in.** On by default: a new address waits for its owner to click the link of a confirmation e-mail (requests limited to one per 10 minutes per address), then receives a welcome e-mail. Unconfirmed addresses never receive the newsletter and are deleted after 7 days. Imported addresses (with consent) are confirmed.
- **Sending.** Through `wp_mail()` (the site's SMTP or mail plugin), one e-mail per subscriber in batches of 40 a minute, HTML with a plain-text part, `List-Unsubscribe` and one-click unsubscribe (RFC 8058). The unsubscribe page asks for a confirmation, so link scanners don't unsubscribe anyone.
- **Subscribers.** List, removal, CSV import (any column, consent required) and export, previews and test sends, WordPress personal data export and erasure. Look of the e-mails (logo, colours, fonts, footer) in the settings; filter `leiho_newsletter_item` for per-article colours.

## [1.1.1] — 2026-12-03

### Fixed

- **Emojis pasted from an email.** Gmail and Outlook show emojis as small images, and the text editor's plain-text paste dropped them. Pasting into a text field now keeps each emoji in place, still without the email's formatting.

## [1.1.0] — 2026-11-28

### Added

- **Menus in the content API.** The export carries the WordPress menus with their theme locations and links (front-end path for links to content). `content.menu()` and `content.menuTree()` in `leiho/content`.
- **Options pages in the content API.** ACF PRO, Secure Custom Fields and JetEngine options pages, by slug, with their fields shaped like any other field and typed by `npx leiho types`. `content.options()` in `leiho/content`.
- **Redirects.** When a published page moves (slug, parent or custom path), Leiho keeps the old path and the export lists `redirects`, old WordPress slugs included. `npx leiho redirects` writes them for Netlify, Cloudflare Pages, nginx, Apache or Vercel.
- **Cron health.** wp-admin and the Leiho home page warn when the WordPress cron has stopped running or a scheduled post missed its time, with the line to add to the host's cron.
- **Coolify build status.** Leiho reads the deployment status from Coolify (the token needs the read right) and shows Building, Live or Failed instead of an estimated time.
- **Alert when publishing fails.** Builds are followed in the background, even with no tab open. A failed or lost build sends a Slack or Telegram alert (setting on by default once a channel is set). New action `leiho_deploy_failed`.

### Changed

- **Simplified mode hides deployment errors.** Clients see that publishing failed and that the site still shows the previous version, not the service's technical message or build link.
- **More changes publish the site.** A category or tag in use renamed or deleted, the alt text, caption or title of an image in use, a menu or its locations, an options page, and the site name, tagline, icon or home page now publish the site like a content change. Before, a static front kept the old version.

## [1.0.3] — 2026-11-28

### Added

- **Dates in fields publish the site.** When a date or date-time field of a published entry passes (an event that ends, an offer that expires), Leiho publishes the site in that cron run, like a scheduled post. Works with ACF, ACF PRO, SCF, JetEngine and Leiho Collections, inside groups, repeaters and flexible content. A date without a time passes at midnight at the end of that day. Filters `leiho_rebuild_on_dates` and `leiho_rebuild_dates`.

### Changed

- **Real cron with WP-CLI.** The README now gives the `wp cron event run --due-now` crontab line, which needs no HTTP request and keeps working behind basic auth or a firewall.

## [1.0.2] — 2026-11-27

### Added

- **Forms.** Your front end's forms post to `POST /wp-json/leiho/v1/forms/{id}`. A new **Forms** screen sets, for each form, the required fields, the e-mail to your team and an optional confirmation to the visitor. Spam protection: browsers on allowed sites only, honeypot, minimum time, limits per IP, per form and per address, size limits, probable spam (too many links, WordPress's disallowed words) kept apart without e-mail, optional Cloudflare Turnstile, e-mails always in plain text.
- **Messages received.** Every form message is kept in WordPress, with whether its notification left. Covered by WordPress's personal data export and erasure tools.
- **E-mail sending.** SMTP for all WordPress e-mail (password encrypted, or `LEIHO_SMTP_PASSWORD`), sender name and address, a log of each e-mail with its result, counts and a 14-day chart, and a test e-mail. Failures show in wp-admin and can alert a Slack channel or a Telegram chat, at most once an hour, with no visitor data. Choose how many log lines to show and how long the log is kept (3 months by default, or until you clear it). Form messages are never deleted on their own.
- **Roles for forms.** Each profile can be allowed to see received messages, delete them, set up forms, and read the e-mail log.

### Changed

- **Scheduled posts go live on the site right away.** When WordPress publishes a scheduled entry, Leiho now deploys in that same cron run instead of waiting for the next one, which on a headless site could be hours away. The README explains how to give WordPress a real cron (DISABLE_WP_CRON and a call to wp-cron.php every few minutes).

## [1.0.1] — 2026-11-27

### Added

- **Reorder related items.** In a relationship field (ACF, ACF PRO, SCF, JetEngine posts, Leiho Collections references), drag a chip to change the order, with the mouse or a finger, or focus it and press Alt + arrow keys. The new position is announced to screen readers, and the order is saved as is, so the front end shows the items in that order.

### Fixed

- **ACF Post Object fields with multiple values** kept only the first post when saved from Leiho. They are now edited like a relationship: all values are kept, and they can be reordered.

## [1.0.0] — 2026-11-25

First stable release.

### Added

- **JetEngine fields.** The fields of JetEngine meta boxes and post types show up in the visual editor and in Collections, next to ACF fields, and every JetEngine field type is editable: text, textarea, WYSIWYG, number, media, gallery, switcher, date, time, date and time, select (single or multiple), radio, checkboxes, posts, color, icon (its class, as text), map (latitude and longitude, or an address) and repeaters, including repeaters saved as separate fields. Leiho saves them in JetEngine's own formats (repeater rows `item-0`, `item-1`…, media as an ID, a URL or both, dates as timestamps when the field asks for it, checkboxes as `value => true/false`) and rewrites the extra values JetEngine's form writes along (a map's hash and coordinates, the separate copies of a repeater), so listings, map listings, GraphQL and the REST API read them as before.
- **Roles.** A new **Roles** screen (administrators) sets what each WordPress role that edits content sees and does in Leiho: screens (visual editor, Collections, Media, Publishing), content types, putting the site online, AI tools, and a **simplified mode** with nothing technical on screen (no HTML code tab, no field type names, no build details; the WordPress dashboard opens Leiho). Three profiles to start from: **Content manager** (default for Editors), **Writer** (default for Authors, Contributors and other roles) and **No access**. The server enforces the rules (REST routes, AI tools, publishing), WordPress permissions still apply, and administrators always keep full access. A role plugin can grant a permission with the capability `leiho_<permission>`; filters `leiho_user_can` and `leiho_user_can_type`.
- **ACF checkboxes, radio buttons and button groups**, and multiple selects, are editable. They were shown read-only.

### Changed

- **Who puts the site online.** The **Publish** button now follows the role's permission on the Roles screen (on for Editors, off for Authors by default) instead of the `publish_pages` capability; the `leiho_deploy_capability` filter now defaults to `edit_posts`. Users who can't put the site online no longer see the button: **Save** becomes the main action.

### Fixed

- **ACF / SCF tabs, messages and accordions** no longer show in the editor panel as fields that "can't be edited here". They only lay out WordPress's own edit screen, so Leiho leaves them out, as the content API already did.
- **Authors in Collections** see their own entries, with the right count. The list asked for every entry, then hid the ones they can't edit, so it could look empty under a full total.
- In Collections, the status and language menus of the top bar no longer run over the save state when the bar is narrow: the entry title (already at the top of the panel) leaves the bar, and the save state is shortened, with the full text on hover.

## [1.0.0-rc.10] — 2026-11-25

### Added

- **Right-to-left languages.** When WordPress shows the admin in Hebrew, Arabic, Persian or another right-to-left language, Leiho's interface (app, visual editor, setup screens, login page) is mirrored: navigation on the right, panels, menus and switches reversed, and arrows, chevrons, back, undo and redo pointing the right way. The arrow keys follow the reading direction in tabs, the date picker and grids.
- **Text fields follow their content.** In any admin language, each paragraph of a text field, text area or rich text field takes the direction of its own text: Hebrew or Arabic content aligns right, English aligns left. URLs, paths, keys, branch names and code stay left to right.

### Fixed

- **Character counter.** In the editor's side panel, the text of a field with a character limit ran under the counter.

## [1.0.0-rc.9] — 2026-11-20

### Changed

- **"Add a gallery" sits next to "Add media"**, with the same look, instead of a "Photos" button in the text toolbar.

### Added

- **"Delete the gallery"** in the photo gallery window removes the gallery from the text (Ctrl+Z brings it back).

## [1.0.0-rc.8] — 2026-11-20

### Fixed

- **Login page: autofilled fields stay dark.** When the browser filled in the username or password, the field turned light as soon as it had focus (the focus ring replaced the shadow that hid the browser's background). It now stays dark, focus ring included.
- **Login page: the "Remember me" box is aligned.** WordPress's checkbox styles shifted the box and its check; the box and its check are now centred on the label.

## [1.0.0-rc.7] — 2026-11-20

### Added

- **Photo galleries, without layout settings.** Editors add several photos at once (in any order), drag them to reorder and remove them; the front end decides how the gallery looks.
  - **In the post body**: a **Photos** button in the content editor creates a gallery where the cursor is, and clicking a gallery opens its photos. Galleries are saved as WordPress's Gallery block (`core/gallery` with one `core/image` per photo), valid in the block editor; Gallery blocks made in the block editor are no longer locked in Leiho. A classic post that receives a gallery is saved as blocks.
  - **Gallery fields** (ACF / SCF, Leiho Collections): photos can be dragged to reorder, the media library opens with several photos selectable at once, and the preview rebuilds the gallery live (`field( page, 'photos', { gallery: true } )` → `data-leiho-apply="gallery"`: one child per image, cloned from the first). Before, the page was reloaded after saving.
  - **`leiho/gallery.css`**: an optional default rendering for both, an automatic grid of squares (one photo keeps its own shape), tuned with CSS variables.
- **Draft preview, even on a static site.** An entry that isn't on the site yet (draft, pending, scheduled, private) used to open on a "page not found": the editor now shows it in the page of the latest published entry of the same type, with the draft's values, and a banner says so. Pages only borrow a page with the same page template. Filter `leiho_preview_stand_in` to choose the page, or `null` to keep loading the draft's own address. Needs bridge 6 (an older bridge shows a notice and never edits the borrowed page).
- **The post body previews as the site will show it.** While editing `_content`, the preview receives the HTML WordPress will serve (blocks, galleries, shortcodes, embeds) instead of the editor's raw HTML (`POST /leiho/v1/render/{id}`, nothing saved). The body can be annotated on the page (`data-wp-field="_content"`) and is then edited from the visual editor too.

### Fixed

- **Saving the settings kept only public content types.** Internal types shown by the front end only (testimonials, partners: `show_ui` without `public`) were dropped from Leiho's content types each time the settings were saved. They are now offered in the settings, and a type already chosen is never removed silently.
- **"The site doesn't respond" on the first load of the preview.** The bridge announces itself once when it starts; if that message was missed, the editor waited until its timeout. The editor now asks again (`ping`) once the page has loaded, until the bridge answers.

### Bridge 6

- `ping` (announce again), `adopt` (show a draft in another entry's page) and live galleries. Update `leiho-bridge.js` on sites that copy it by hand.

## [1.0.0-rc.6] — 2026-11-09

### Fixed

- **Fallback images stay in the visual editor.** When an image field was empty, the bridge cleared the image the front end shows instead (`src` emptied, `srcset` removed, CSS background removed), so placeholder images of the template disappeared from the preview. An empty value now leaves the element as the front end rendered it; the image is only removed when the user clears the field during the edit.

## [1.0.0-rc.5] — 2026-11-09

### Added

- **Security tab.** The "WordPress as a back office" options move out of Settings into their own tab, next to new hardening options:
  - **Turn off the theme and plugin file editor** (same as `DISALLOW_FILE_EDIT`).
  - **Protect the login page**: login errors no longer say whether a username exists, and 5 failed attempts block that username from that address for 15 minutes. Behind a proxy such as Cloudflare, the `leiho_login_ip` filter gives the real visitor address.
  - **Turn comments off**: comments and pings closed, Comments menu hidden, comments API closed to visitors. Off by default, since a front end can use comments.
  - **Lock down WordPress** now also removes the `X-Pingback` header and returns a 404 for author pages (`?author=1`, `/author/…/`) to visitors, so login names can't be listed.
  - New installs get the file editor and login protection on. Sites that already have Leiho keep their current behaviour until an administrator changes these options.
  - Application passwords, used by AI agents, keep working.
- **Leiho Zero.** An empty theme shipped with Leiho, for a WordPress that only serves as a back office: no styles, no scripts, no templates, while featured images and menus keep working in wp-admin. One button in the Security tab installs and activates it, and another one restores the previous theme. Before switching, Leiho reads the active theme's code and lists what would stop working with it (`register_post_type`, `acf_add_local_field_group`, `register_nav_menus`…).
- **Login address.** In the Security tab, the login page can move to an address of your choice (for example `/my-office/`). `wp-login.php` and `wp-admin` then answer "not found" to visitors, and every login, logout, lost-password and e-mail link points to the new address. Right after saving, a window shows the address with a Copy button, the bookmark shortcut for your system (⌘ D or Ctrl + D), a button to drag to the bookmarks bar and a link to open the login page. The administrator also receives the address by e-mail. Locked out: `define( 'LEIHO_DEFAULT_LOGIN', true );` in `wp-config.php` brings the usual login page back. Off until an address is set. Not available on multisite.
- **Leiho login page.** Same look as leiho.dev (black background, lime dot field, Geist font). Each screen has its own title ("Log in to …", "Reset your password", "Choose a new password", "Check your inbox"), "Lost your password?" sits next to the password field, and the button spans the card. WordPress's extras are gone: language switcher, link back to the site, privacy policy link. The leiho.dev badge sits at the bottom of the page. The page now wins over another login branding (plugin, mu-plugin or theme) instead of mixing with it: turn the Leiho login page off in the Security tab to keep your own.
- **Texts follow the fields plugin in use.** Leiho tells ACF, ACF PRO and Secure Custom Fields apart and names the right one in the editor. The "Get started" prompt asks the agent to build the content model in that plugin or, when none is installed, in Leiho Collections, with the matching instructions.
- **Edit block-editor content in Leiho, and back in WordPress.** Content written with the WordPress block editor was read-only in Leiho. When it's made of common blocks (paragraphs, headings, lists, quotes, images, separators), Leiho now edits it and saves it back as blocks: unchanged blocks are kept as they were, settings included, and edited ones become native blocks the block editor opens without any warning. This works for posts, pages and every content type with a content field. Other blocks (tables, buttons, columns, plugin blocks) show as grey locked boxes inside the text ("Table block — edit it in WordPress") and come back untouched on save, while the rest stays editable. Deleting a box removes its block.
- **Hide content edited in Leiho from the WordPress menu** (Security tab, off by default). The content types edited in Leiho, Leiho collections included, leave the WordPress sidebar and the "New" menu. Their screens still open from a direct link.
- **Leiho favicon** in wp-admin, on the login page and at `/favicon.ico` while the site has no icon of its own (Settings → General → Site Icon).
- **Agents can change the new options** through `leiho/update-settings` (`headless_comments`, `headless_menus`, `security_file_edit`, `security_login`).

## [1.0.0-rc.4] — 2026-11-08

### Fixed

- **The visual editor opens collections whose pages get their address from a field.** A Leiho collection without a URL pattern was treated as having no pages on the site and always opened as a form, even when its entries got their path from the "Field holding the URL" setting or from their own address (typical after an ACF import). A collection now has pages when it has a URL pattern, when the field holding the URL is one of its fields, or when its entries carry their own address.

## [1.0.0-rc.3] — 2026-11-06

### Fixed

- **"Field holding the URL" works for content types served by Leiho Collections.** The path setting read the field from WordPress post meta only. Once a type is served by a Leiho collection (a collection of its own, or an ACF import switched to Leiho), the field lives in the collection's table: entries created afterwards got no path, and a path changed in Leiho kept its old value, so the preview, the headless redirect and the `path` of the content API didn't match the front end. Leiho now reads the collection's field when the type has one with that name (post meta otherwise), and finds an entry by that path the same way.

## [1.0.0-rc.2] — 2026-11-06

### Fixed

- **Text fields keep what you typed.** Text fields (Leiho Collections text and multiline text, ACF text and textarea edited with Leiho, link labels) went through WordPress's `sanitize_text_field()`, which changed legitimate values: a `<` on its own was saved as `&lt;` (so "< 1 000 UFC/L" showed as "&lt; 1 000 UFC/L" on the site), leading and trailing spaces were removed (words stuck together when a front end builds a sentence from several fields), double spaces were merged and sequences such as `%de` were dropped. Values are now stored exactly as typed and escaped when they are displayed. What is still removed: HTML tags (their text and the spaces around them stay: `a <b>x</b> b` gives `a x b`; a tag left open, such as `a <img src=x`, is removed up to the end of the value), invalid UTF-8 and control characters; a single-line text still turns line breaks into spaces. Use a *code* field to keep HTML as typed. Values saved before this fix keep their `&lt;`: save them again (or run the ACF import again) to correct them.
- **ACF import of such values reports no difference.** An ACF text such as "< 1 000 UFC/L" or " suite" now imports identically, so the import no longer stops in *needs review* because of them.
- **Changing a text field into rich text escapes `<` and `&`.** The converted value displays the same text instead of being refused; an existing `&lt;` is not escaped twice.
- **AI translations keep `<`** in text fields instead of writing `&lt;`, and search descriptions built from text fields keep `x<1` or `<3`.
- **`llms.txt` and Markdown responses** are sent with `X-Content-Type-Options: nosniff`, so a browser never reads them as HTML.
- **Publishing with Coolify rebuilds the site.** Coolify's webhook URL ends in `force=false`, and publishing content doesn't change the commit: Coolify reused the previous image and skipped the build, so published content never reached the site. Leiho now always asks for a fresh build.
- **ACF import never switches a content type to Leiho when values failed or differ.** An import that ends with a refused value or a value served differently used to switch the type to Leiho anyway, so the content API could serve emptied fields and the next build would publish empty pages. Such an import now stops in a *needs review* state: ACF keeps serving the type, the report (failures and differences) stays available in the import window, the REST status and `wp leiho acf-import run`, which now exits with an error. Once reviewed, either go back to ACF (fix the values, then import again) or switch anyway with *Switch to Leiho anyway*, `POST /collections/import-acf/accept` or `wp leiho acf-import accept <type>` (`run --accept` does it in one go).
- **ACF field groups attached to specific entries are part of the import.** A group shown on one entry only (location rule *Post is equal to …*) was ignored by the preview and the import. It is now listed (with its entries), and when such a group defines a field with the same name but a different shape than another group (a repeater here, a flexible content there), the preview names the field and refuses the import instead of losing values. `!=` rules don't attach a group to an entry.
- **Values over an ACF limit are found before the import.** ACF only checks limits (maximum rows, minimum rows, maximum length, number bounds, maximum items) in its own editor, so existing data can exceed them, and Leiho refused those values during the import. The preview now lists them with their entries, and the generated collection widens each limit to the existing values, so nothing is refused or lost; you can tighten them later in the collection settings.
- **Headless `robots.txt` keeps media crawlable.** With *noindex* on, `robots.txt` blocked everything, including the images a front end loads from `/wp-content/uploads/`. It now allows the uploads folder; WordPress pages stay out of search engines through `X-Robots-Tag`.

## [1.0.0-rc.1] — 2026-11-05

### Added

- **Languages for Leiho Collections**, without duplicating entries. Declare the site's languages once (Collections → *Languages*, or `"i18n": { "default": "en", "locales": ["en", "fr"] }` in `leiho.schema.json`); each root field is **translatable** (text, rich text, link, list, blocks and group by default) or **shared** by every language (prices, images, dates, references), with a switch in the field builder. The default language stays where it was; translations live in one `wp_leiho_l10n` table (entry, language, title, values). Translated entries get prefixed paths (`/fr/services/audit`), and the front falls back on the original for every field, row or sub-field not translated yet.
- **Edit in every language.** The visual editor and the entry form get a language switch with each language's state (not translated, partly translated, original changed): values, title and preview follow the language, empty fields show the original as a hint, and saving writes the translation only. The entry list shows a badge for the languages left to translate.
- **Translate with AI** (WordPress 7.0+): fills the texts not translated yet with the site's AI provider and the brand context, keeping HTML tags, product names and length limits; the result arrives as unsaved edits to review, never saved by itself.
- **Translation abilities for agents** (MCP): `leiho/list-translations` (state per entry), `leiho/get-translation` (original and translation by path), `leiho/update-translation` (on a published entry it only fills empty translations, as suggestions an editor reviews and saves in the editor: nothing reaches the site before; drafts are free) and `leiho/translate-entry` (site AI, optional save). `leiho/list-collections` gives each collection's languages and which fields are translatable.
- **Content API in a language**: `?locale=fr` on `/export`, `/content` and `/content/{id}` (or `/content?path=/fr/…`), with `locale` and `translations` (path in each language) on every translated item. `loadLeihoContent( { locale: 'fr' } )` keeps one snapshot per language, and the generated types describe both properties.
- **Search and AI, from the fields you have.** A collection says what its entries are (schema.org type: article, documentation, FAQ, product, event, service, person…) and which fields hold the description, image and questions (Collections → *Search and AI*, or `"seo"` in the schema). Every item of the content API then carries a `seo` block with its title, description, image, FAQ and JSON-LD nodes, in the language of the request. Without a description field, Leiho finds one (summary, intro…), then reads Yoast, Rank Math, SEOPress or All in One SEO, then the excerpt.
- **`llms.txt` and Markdown from WordPress**: `GET /wp-json/leiho/v1/llms.txt` (`?full=1` for every entry's text, `?locale=fr`) and `GET /wp-json/leiho/v1/markdown?path=…` (one entry as Markdown), for front ends rendered on request. `leiho/list-collections` tells agents which fields make the description and the FAQ.
- **`leiho/seo`** in the package: `leihoGraph()` builds a page's schema.org graph (site, organization, breadcrumbs and the item's nodes on the canonical address), `jsonLd()` makes it safe in a `<script>`, `seoMeta()` gives the description and Open Graph tags.
- **`leiho/ai-ready`** in the package: after a static build, every page as Markdown next to its HTML, `llms.txt` and `llms-full.txt` per language, and a `sitemap.xml` with `hreflang` alternates and dates. An Astro integration (`aiReady()`), a function (`buildAiFiles()`) and a command (`npx leiho ai-ready --site … --dir …`). No dependency added.
- **Code field** in Leiho Collections: multiline text kept exactly as typed (HTML tags included, where a text field strips them), shown in a fixed-width font with Tab support in the editor, served unchanged by the content API. For code samples and configuration shown on the page: render it as text, never as HTML. Only users who may publish unfiltered HTML (administrators, editors) can put HTML tags in it; authors, contributors and agents get `markup_not_allowed`.
- **More AI clients in the MCP guide.** The AI screen now gives a ready-to-copy configuration for Codex (`codex mcp add` command and `~/.codex/config.toml` block, shared by the CLI, IDE extension and app), VS Code with GitHub Copilot (`servers` format), Gemini CLI and Windsurf, besides Claude Desktop, Claude Code and Cursor, plus a generic one for any client that runs local MCP servers.

### Fixed

- Moving between Leiho's screens no longer flashes: the menu opens in its saved state before the page is painted (it used to start collapsed and slide open on every page), and supporting browsers cross-fade from one screen to the next with the menu standing still (off with reduced motion).
- Field type badges in Collections show the type's icon instead of two letters of its translated name.
- Translations: a row added to a list or flexible field of the original after it was translated can now be translated too (it failed with `row_not_found`).

### Security

- **Content API**: password-protected entries are no longer served to visitors (filter `leiho_content_include_protected` to serve them anyway), ACF *password* fields are never served, and an anonymous request can no longer make WordPress scan every post (unknown paths) or rebuild a whole export on each call (other languages, types and `llms.txt` are now cached even without a persistent object cache). `/content` returns at most 100 items per page.
- **Editor**: stored HTML is read in an inert document (the change history and the AI context could run an `onerror` handler in wp-admin). The bridge sanitizes rich text with an allowlist and only keeps http(s), mailto, tel and relative addresses; links clicked in the preview only open http(s) addresses. Local drafts are kept per user and site, for a week at most.
- **Agents (MCP)**: translations written by an agent on a published entry are suggestions, applied as edits to review when an editor opens that language, and served only once saved; `leiho/update-settings` no longer changes the site, preview, build hook or Coolify addresses or the GitHub repository (an administrator sets them in Settings), agent writes always go through `wp_kses_post` and never change the author or date, and translation and search lists only show entries the user can edit.
- **Data**: changing a field's type runs the new type's sanitizing (a code field can't become a script in rich text or a `javascript:` link); ACF sub-fields Leiho doesn't edit are filtered on save; `l10n` is reserved as a collection id; uninstalling also drops the translations table.
- **Publishing**: saving a draft no longer starts a build (only published content, or content leaving the site, does), and the minimum time between two builds is 15 seconds.
- **Outgoing requests**: the site, build hook and Coolify addresses can no longer point at private or local network addresses outside a local or development environment (filter `leiho_allow_private_urls`), build hooks and Coolify are called without following redirects, and the Coolify address must be https. The GitHub repository setting must look like `owner/name`.
- **Signed updates**: every release archive is signed (Ed25519, over the name, the version and the archive's SHA-256, so an old archive can't be republished as a newer version) by the release workflow, and Leiho checks the signature against the public key it ships before WordPress installs an update; an unsigned or altered archive is refused. Only archives from the official repository's GitHub releases are considered. The release workflow pins its actions by commit and its npm version.
- **Concurrent edits**: one save at a time per entry, with the revision checked under that lock (two people editing two rows of the same list no longer overwrite each other); the editor's save route requires the revision.
- **AI requests**: the per-user limit is counted under a lock (parallel requests no longer slip through) and a site-wide limit is added (120 per minute, filter `leiho_ai_site_rate_limit`).
- **Editing routes** only work on the content types Leiho edits (settings and Collections), and *Duplicate* only copies public meta, the featured image, the template and ACF field references (filter `leiho_duplicate_meta`), never the original's own address.
- **Secrets** are encrypted and authenticated with two separate keys derived from the WordPress salts; older secrets are read and re-encrypted on first use.
- **Pickers** (parent page, references) no longer list the titles of other authors' drafts or private entries, and a parent must be readable.
- **Change log**: entries are kept 180 days (filter `leiho_activity_retention_days`), anonymized when their user is deleted, and erased with WordPress's personal data eraser.

## [1.0.0-beta.13] — 2026-11-04

### Added

- **AI screen** (navigation, administrators): the AI provider's status with its setup link and privacy note, the brand context (moved from Settings, with export and import), the **context of every content type** Leiho edits — ACF types and pages included, not only Leiho collections — the recent AI actions from the change log, and the abilities offered to external agents. It has its own form: saving it changes nothing else.
- **`field()`, `block()` and `entry()`** in the `leiho` package (also `leiho/content` and `leiho/attrs`): they return the annotation attributes as an object to spread on an element — `<h1 {...field(page, 'hero_title')}>` writes `data-wp-post` and `data-wp-field`; options `html`, `refresh`, `style`; `block(page, 'sections', i, 'Label')` for flexible content rows. Pure functions, usable in server components and at build time. The onboarding, the agent prompts and the integration guide use them.
- **Get started is now an onboarding.** Pick your framework (Next.js, Astro, Nuxt, SvelteKit, React + Vite, or anything else), then either follow six steps with code written for it — allow the editor to display the site, install the bridge, read the content, annotate, test the connection — or copy one prompt for your coding agent (Claude Code, Cursor, Codex…), with the framework's snippets and the full integration guide, for an existing or a new site. Progress is tracked as checks pass.
- **AI agents over MCP.** The AI screen explains how to connect Claude Desktop, Claude Code or Cursor through the WordPress MCP Adapter, with this site's endpoint and username filled in, and example prompts.
- **New abilities for agents**: `leiho/search-entries`, `leiho/create-draft` (always a draft, validated like the editor) and `leiho/suggest-alt-text` (when the provider reads images; saves nothing).
- **Site administration by an agent** (administrators, filter `leiho_ai_admin_capability`): `leiho/get-diagnostics` (versions, settings, secrets as set / empty / unreadable only, frame headers, GitHub preflight, recent deployments, content API and AI status, and a list of problems with their fix), `leiho/update-settings` (same validation as the Settings screen, partial updates, `dry_run`, logged), `leiho/set-secret` (write-only) and `leiho/test-connection`. No ability publishes or deploys.
- **Live preview of the site's home page** on Leiho's home, rendered at desktop width and scaled to the card; clicking it opens the home page in the visual editor. Shown once the connection test has succeeded, so the site is known to allow being displayed in wp-admin.

### Fixed

- Content client: a snapshot that can't be written (read-only server, serverless rendering) no longer makes `loadLeihoContent` fail; the content is served and a warning is logged.
- Tags field: typing a tag that is already chosen and pressing Enter no longer removes it (removing is done with its ×); the typed text is cleared.
- Entry list: the sort menu (« Dernière modification ») is no longer cut; filter menus take the width of their label and wrap in a narrow column. In French, the sort is now « Modifiés récemment ».
- Field builder: a long collection name in the header wraps on two lines (full name on hover) instead of being cut.
- « Go back to ACF » says that WordPress's own fields (title, content, excerpt, slug, categories, tags) changed after the import are not undone.

## [1.0.0-beta.12] — 2026-11-04

### Changed

- **Okno is now Leiho** (Basque for *window*). Another headless CMS already used the name Okno. Plugin `leiho/leiho.php`, repository `pixelersagency/leiho`, npm package `leiho` (was `@pixelersagency/okno-bridge`), CLI `npx leiho`, REST namespace `leiho/v1`, attributes `data-leiho-*`, hooks `leiho_*`, classes `Leiho_*`, text domain `leiho`, new logo.

### Added

- **Migration from Okno.** Activated after Okno is deactivated, Leiho takes over Okno's options (values and autoload kept), tables, post and user meta, and re-encrypts its tokens; it runs once, before the headless defaults, so an Okno site is never treated as a fresh install. While Okno is active, Leiho waits and asks to deactivate it. A notice confirms the migration; deleting Okno afterwards leaves Leiho's data alone.
- **Compatibility with Okno until 2.0**: `okno/v1` REST routes, `X-Okno-Token`, `okno_*` filters and actions (deprecated notices under `WP_DEBUG`), public `Okno_*` classes, `wp okno`, `admin.php?page=okno…`, `okno.schema.json` files; in the editor, the bridge of Okno (`ns: 'okno'`); in the bridge, `data-okno-*` attributes, `initOknoBridge` and `OknoBridge`; in the content client, `loadOknoContent`, `OKNO_URL`, `OKNO_TOKEN` and the `.okno/` snapshot.

### Fixed

- On databases that cannot rename a table (the WordPress SQLite driver, used by Playground, accepts `ALTER TABLE … RENAME TO` without doing it), Okno's tables are kept under their name and found by Leiho, instead of being reported as renamed.

## [1.0.0-beta.11] — 2026-11-04

### Added

- **AI in Okno, through WordPress's AI client** (WordPress 7.0+): Okno uses `wp_ai_client_prompt()` and whatever provider the site configured in **Settings → Connectors**. It stores no API key and chooses no provider. Without WordPress 7.0, when `wp_supports_ai` is false, or when no configured provider can generate text, the AI tools are hidden; administrators get **Set up an AI provider** (Settings → Connectors) on the Collections AI button and in the settings.
- **Brand context** (Settings → *Brand context (AI)*, administrators): brand name, activity and offer, audience, tone of voice, words to prefer, words to avoid, **forbidden claims** (one per line, matched without case or accents at the start of a word — “certifié” also flags “certifiée”, “4 h” also flags “4h” and “4 heures”; `/pattern/i` for a regular expression), mandatory facts, language and up to three sample texts. **Export (JSON)** / **Import…**. The settings say which provider state applies (ready, not configured, unavailable) and what is sent to the provider.
- **Per-collection AI context**: purpose and readers, in the collection's *General* settings (saved on its own, apart from the schema). Sent with the brand context for entries of that type.
- **AI menu on text fields** — text, textarea and rich text, ACF and Okno collections, native title, excerpt and content — in the Collections form and the visual editor's panel, nested cells of lists and blocks included: **Generate…** (from a short instruction), **Rewrite**, **Shorten**, **Expand**, **Fix spelling and grammar**, **Change the tone…**, **Translate…**, and **Suggest a search title / description** on SEO-like fields (`seo_title`, `meta_description`… detected by name or label) and the excerpt, with the recommended length (60 / 155 characters, or the field's own limit). The prompt carries the brand context, the collection context, the entry's other fields as they are in the editor (unsaved changes included), the field's label, instructions, format (plain text, single line or not, or HTML for rich text) and maximum length.
- **Preview before anything changes**: the proposal opens with a word-level diff, a character count against the field's limit, the formatted result for rich text, and a warning that highlights forbidden claims and flags a text that's too long (accepting cuts it at the last word that fits). **Accept** / **Regenerate** / **Cancel**. Accepting writes into the field like typing: undo works, the preview updates, nothing is saved until you save.
- **Alternative text with AI** on image fields (saved on the image) and in Media's details panel, when the provider can read images; hidden otherwise.
- **New entry with AI** (sparkle button of a collection's entries): a brief, then a structured JSON answer matching the type's fields (text, rich text, choices, yes / no, numbers, lists, groups, blocks with `_layout`), checked against the schema (lengths, choices, layouts, row limits) and previewed field by field with forbidden claims highlighted, then **Create the draft** through the editor's save path.
- **Abilities API** (category `okno`), for external AI agents such as the MCP adapter: `okno/get-brand-context`, `okno/list-collections` (content types and their fields), `okno/get-entry`, `okno/update-entry-fields` (drafts and pending entries only, validated like the editor, revision check, never changes the status). Registered on WordPress 6.9+, with or without an AI provider.
- REST: `GET okno/v1/ai/status`, `POST ai/field`, `POST ai/alt`, `POST ai/entry`, `POST ai/entry/create`, `GET|POST ai/brand`, `GET|POST ai/collections/{type}` — nonce, capability (`okno_ai_capability`, default `edit_posts`) and rights on the content, bounded inputs, per-user rate limit (`okno_ai_rate_limit`, 20 requests a minute), generation timeout (`okno_ai_timeout`, 60 s). Provider errors (timeout, refused key, rate limit, token limit) are turned into readable messages.
- **Change log**: each AI action is a line of its own (who, which field, which action — never the prompt or the text), shown in the entry's history and on the home page. They don't count as content changes.

### Changed

- The « changes to publish » dot on the **Publish** button is dark instead of orange, so it no longer clashes with the lime button.
- Repeater rows (lists in lists) no longer stack a grey background per level: rows are outlined, nested rows get a left rule, and fields keep the same contrast at every depth.
- `Okno_Activity::lookup()` and `Okno_Rest::post_item()` / `can_create_type()` are public; `Okno_Field_Adapter::describe_type()` describes a content type's fields without an entry.

## [1.0.0-beta.10] — 2026-11-04

### Fixed

- Escape in a menu or a calendar opened inside an Okno dialog closes only the menu, not the dialog.
- Settings → Publishing: the radio button of each publishing mode card no longer covers the card's title.

### Changed

- **Dates and times are picked with Okno's own picker** instead of the browser's (date, date and time, time fields of ACF and Okno collections, and the publish date). The field shows the value in the site's language (« 11 août 2026, 21:56 »), with a calendar icon and a clear button when the field isn't required. The calendar follows the app's theme in light and dark: weeks start on the day set in Settings → General, today is marked, the selected day is lime, days of the neighbouring months are dimmed, days outside a field's minimum / maximum are disabled; the month title opens a month grid, then a year list; **Today** / **Now** and **Clear** actions. Date and time fields get an hour and a minutes menu (24 h or 12 h after the site's time format, the field's step for minutes) and **Done**. Keyboard: arrows move by day / week, Page Up / Page Down by month (with Shift: by year), Home / End to the start / end of the week, Enter picks, Escape closes and returns to the field. `dialog` / `grid` semantics, selected day and month changes announced. The native input stays in the page, hidden, with the same value formats (`YYYY-MM-DD`, `YYYY-MM-DDTHH:MM`, `HH:MM`): nothing changes in what is saved.
- `window.OknoUI.date( input )` enhances a date, date-time or time input; `OknoUI.autoSelects()` now also upgrades the date inputs it finds, including those added later. The site's language, first day of the week and clock are passed to the scripts as `window.OknoUIConfig`.
- **Add a field**: each field type now shows an icon.

## [1.0.0-beta.9] — 2026-11-04

### Added

- **Articles are fully editable in Collections.** The entry form shows WordPress's own fields for the types that support them: **Content** (WordPress's rich text editor with paragraph / headings, bold, italic, links, lists, quote, alignment and **Add media**, saved in the classic editor's format), **Excerpt** (with a character count), **URL slug** (with a preview of the full address), **categories, tags and every other public taxonomy** (chips with search; typing a new tag offers « Create “…” », the term is created on save — a new category needs the right to manage categories), **Author** (users who can write that type; needs `edit_others_posts`), **Publish date** (a future date schedules a published entry), and **Parent** / **Order** for hierarchical types. Pages get their content too. Everything goes through Okno's save path: one `wp_update_post()`, server-side sanitization (`wp_kses_post()` without `unfiltered_html`), per-field capability checks, conflict detection and the change log. These fields stay out of the visual editor's panel.
- **Content written with the block editor is protected**: the form shows a read-only preview and **Open in the WordPress editor**; the server refuses to overwrite it (`blocks_protected`). Other fields of the entry (excerpt, taxonomies, slug…) stay editable.
- REST: `POST /okno/v1/preferences` (`theme`: `light` | `dark`). Native save paths `_content`, `_excerpt`, `_slug`, `_date`, `_author`, `_parent`, `_menu_order`, `_tax_<taxonomy>` on `POST /okno/v1/save/{id}`.
- **Import from ACF into Okno Collections**, one content type at a time (Okno → Collections, **Import into Okno** on an ACF type, administrators). A preview lists the ACF field groups attached to the type, what each field becomes in Okno and what doesn't carry over (fields without an equivalent such as `page_link` or `taxonomy`, conditional logic, default values, media restrictions, location rules other than the content type, ACF Pro repeater options), with the number of entries, fields and stored values. The import creates the collection, then copies the entries in batches with a progress bar, through the editor's validation; refused values are listed with a link to the entry without stopping the import, and every entry is checked afterwards: the JSON Okno serves is compared field by field with what ACF served. An interrupted import resumes where it stopped.
- After the import the type is **served by Okno**: `/okno/v1/export`, `/content` and `/types` give the same JSON as before, and the visual editor's dotted paths keep working. Nothing is deleted from ACF (postmeta, field groups and post types stay); the ACF field groups no longer apply to the imported type, on Okno's side and on the classic edit screen.
- **Go back to ACF** in the settings of an imported collection: ACF serves its original values again and the Okno table of the collection is deleted. Values edited in Okno after the import are not written back to ACF (the dialog says so).
- Content types declared in ACF's **Post Types** screen stay registered (same labels, slug, archive, supports…) when ACF is deactivated after their import; types registered by the theme or a plugin keep their registration, Okno only owns their fields.
- REST: `GET /okno/v1/collections/import-acf`, `GET …/import-acf/preview`, `POST …/import-acf/run`, `GET …/import-acf/status`, `POST …/import-acf/rollback`. WP-CLI: `wp okno acf-import list|preview|run|rollback`. Filters `okno_acf_import_batch` and `okno_collections_save_revision`; actions `okno_acf_import_started`, `okno_acf_imported`, `okno_acf_import_rolled_back`.
- Clone fields: a seamless clone is imported as the fields it clones, a clone shown as a group becomes a group.
- Collections schema: `external` (a content type registered outside Okno, which only owns its fields) and `source: "acf"` (field and block names keep their ACF API name, camelCase and hyphens included).

### Changed

- **The app is at a comfortable scale on large screens**: 14 px body text (13 px secondary, 13 px labels, 16–20 px section titles), 36 px fields, selects and buttons, 38 px list rows and navigation links, a 48 px top bar, larger icons and spacing, and a 720 px form column, through new size tokens (`--okno-text-*`, `--okno-control*`, `--okno-row`, `--okno-bar`, `--okno-pane-*`, `--okno-form-width`) shared by every view and the visual editor's chrome. Panes are a little narrower on 1440 px screens so the entry keeps its room; the entries filters no longer cut « Tous les statuts ».
- **Menus instead of native selects** everywhere in the app (status filters, sorting, the entry's status, choice fields of forms, settings): a button and a list with a check mark on the current item, a coloured dot per status (published, scheduled, draft, pending review, private, trash), arrows / Home / End / Enter / Escape and type-ahead, `listbox` / `option` semantics, closing on outside click, placed inside the window. The native `<select>` stays in the page, hidden, for its value and for PHP forms.
- **Multiple choices are chips** with search (ACF relationship and taxonomy fields, multiple choices of Okno collections, WordPress taxonomies).
- **Checkboxes, radios and switches drawn by Okno** in light and dark: rounded square with a lime check, circle with a lime dot, radio cards (collection nature) with a clear selected state (border, tint, dot), switches for true / false fields, proper disabled states.
- **WordPress's media library, link dialog and rich text editor match Okno** inside the app: Okno surfaces and text in light and dark, lime primary button instead of WordPress blue, accent selection ring and check in the grid, themed tabs, drop zone and attachment details; the editor's toolbar, tabs and text area follow the theme.
- A whole number stored in a decimal `number` column is served as `5`, not `5.0`, like ACF and like numbers inside lists.
- Rich text of a collection imported from ACF is rendered like ACF renders it (paragraphs, typography, shortcodes, embeds) even once ACF is deactivated.
- An Okno collection imported from ACF can't be removed with `DELETE /okno/v1/collections/{id}`: go back to ACF instead.

### Fixed

- **No more light flash when switching views in dark mode** (and no dark flash in light mode). The theme is saved per user on the server (user meta, cookie as a fallback) and printed by PHP on `<html>`, the app shell and the visual editor before the first paint; a choice made before this version in the browser is picked up and saved once. Dark stays the default.
- **No more blue frame on click.** Buttons, links, navigation items and form controls only show a focus ring with the keyboard (`:focus-visible`), in Okno's accent ink; WordPress's `:focus` box-shadows (`#2271b1`) no longer leak into the app.
- **The media library no longer looks greyed out** when opened from the visual editor or Collections (« Replace » on a featured image, image / gallery / file fields): its backdrop was stacked above the window. Same fix for the link dialog and TinyMCE's windows and menus (paragraph / heading list).
- The **Visual editor** button of an entry keeps an accessible name when its label is hidden on narrow screens.

## [1.0.0-beta.8] — 2026-11-04

### Changed

- **Content and Collections are one view: Collections.** Types on the left, whatever their engine (WordPress pages and posts, ACF or theme post types, Okno collections and single pages), grouped and with their entry counts, plus **New collection** for administrators; the entries of the selected type in the middle (search, status filter, sort by last modified, date or title, create, duplicate, publish / back to draft, trash and restore); the selected entry edited in place on the right with the editor's form (same widgets, undo / redo, local drafts, conflict protection, history), its status, **Save**, and **Visual editor** / **View on the site** for entries that have a page. Leaving an entry with unsaved changes asks first. Deep links: `view=collections&type=<post_type>&id=<post_id>`. The **Fields** tab of an Okno collection opens the schema builder (administrators); ACF types say their fields are managed in ACF. Editors without `manage_options` get the view too, without the builder.
- The former `view=content` and `view=form` addresses redirect to Collections with their filters or their entry, and every link that pointed to them (change log, the editor's page list, **Edit with Okno** on the edit screen, home shortcuts) now opens the entry in Collections.
- REST: `GET /okno/v1/posts` also sorts by `orderby=date`.

### Fixed

- **Check again** (Dashboard → Updates) now clears Okno's cached release, so a version published in the last hours shows up right away instead of after the 6-hour cache.
- The home screen of the Okno app is centred instead of sticking to the left on wide screens.

## [1.0.0-beta.7] — 2026-11-04

### Added

- **Okno opens full screen and is the back office.** One wp-admin page (`admin.php?page=okno`) hides the WordPress menu, admin bar, footer and other plugins' notices (this page only; the admin bar isn't even rendered) and shows Okno's own navigation: Home, Visual editor, Content, Collections, Media, Publishing, Settings, plus **Back to WordPress** for administrators. The navigation collapses, works with the keyboard (arrows, Escape) and becomes a drawer below 782 px. The top bar carries the site name, a **Publish** button that shows when changes aren't published yet, the light / dark switch shared with the editor, and a user menu (profile, log out).
- **Content view**: every editable entry (pages, posts, ACF post types, collections) with search, filters by type and status (trash included), create, duplicate, publish / back to draft, trash and restore, and opening in the visual editor or in a form.
- **Entry form**: the editor's field panel without the preview, for content that has no page on the site (legal pages, testimonials, settings singletons). Same widgets, undo / redo, local drafts, conflict protection and change history as the visual editor. Collections without a URL open there from everywhere (Content, the editor's page list, the edit screen, the change log).
- **Collections builder** on top of the `okno/v1/collections` API: list of collections and single pages, create / edit (id, labels, kind, URL pattern, features), field editor with drag and drop and keyboard reordering, every one of the 19 field types and their options (choices, min / max, reference targets, nested sub-fields of lists and groups, block types of blocks fields), keys generated from the name and fixed once applied, review of the migration plan (`dry_run`) before applying, validation errors attached to the field concerned, archived columns with purge (typed confirmation), removal of a collection, import and export of `okno.schema.json`.
- **Media view**: the media library as a grid, with search, type filter, upload by button or drag and drop, and a details panel (alternative text, title, file URL, delete).
- **Status from the editor**: a status menu in the editor toolbar (draft, pending review, published, private) so content created in Okno can go live without wp-admin. Users who can't publish submit for review.
- Editors land in Okno after logging in (`login_redirect`, for users without `manage_options`, unless another destination was asked for). Setting **Editors → After logging in**, on by default.
- REST: `GET /okno/v1/posts` takes `type`, `status` and `orderby=modified` and returns `modified`; `POST /okno/v1/posts/{id}/status`, `POST /okno/v1/posts/{id}/restore`, `GET /okno/v1/deploy/state` (pending changes, active and last deployment).

### Changed

- Okno has a single menu entry. The former pages (`okno-start`, `okno-settings`, `okno-deploys`, `okno-editor`) still answer and redirect to their view, with their parameters.
- Changes are marked as pending even without automatic publishing (as long as a publishing mode is set), so the **Publish** button can show them; **Publish** clears the mark as before.
- Duplicating a collection entry copies its field values.
- The editor offers the featured image only for content types that support it (a collection without the *Featured image* feature no longer shows one), or when the content already has one.

## [1.0.0-beta.6] — 2026-11-04

### Added

- **Content API.** `GET /okno/v1/export` serves every published item of the Okno content types in one cached response with an `ETag` (an unchanged build gets a `304`); `/okno/v1/content` filters by type, path or slug; `/okno/v1/content/{id}` serves one item. Fields are keyed by name and shaped for a front end: images and files as `{ id, url, alt, width, height, sizes }`, relations as `{ id, type, slug, title, path }`, WYSIWYG as rendered HTML, flexible content rows with `_layout`. The cache is cleared on every content, field, term or settings change.
- **TypeScript types.** `GET /okno/v1/types` generates declarations of that JSON from the ACF field groups (flexible content as a discriminated union on `_layout`, fields of conditional groups optional, select choices as literal unions).
- **Content client** in the npm package: `@pixelersagency/okno-bridge/content` loads the export with retries, keeps a snapshot in `.okno/content.json` and falls back to it when WordPress doesn't answer. CLI: `npx okno types`, `npx okno pull`.
- **Restricted access** to the content API with a token (`X-Okno-Token` or `Authorization: Bearer`).
- **Automatic publishing** after each change, once edits stop for a configurable delay (changes made in wp-admin included). No server cron to set up: the Okno editor publishes when the delay runs out and right away when the tab is closed or hidden (`navigator.sendBeacon`), other wp-admin screens do the same after **Update** in the classic or block editor, the wp-admin Heartbeat publishes once the delay has passed while any admin tab is open, and WP-Cron stays as the safety net. A pending marker and an atomic lock make sure one batch of changes gives one deployment, whichever trigger fires first; **Publish** takes pending changes along. `POST /okno/v1/deploy/flush` publishes pending changes now (idempotent, accepts the REST nonce as `_wpnonce` for beacons). When the build service doesn't answer, pending changes are kept and retried up to five times instead of being dropped.
- **WordPress as a back office**: noindex for the CMS (header, `robots.txt`, no sitemap), redirection of public WordPress pages to the front end, XML-RPC off, `/wp/v2/users` closed to visitors. On by default for new installs; sites updating keep their behavior until the options are ticked.
- **Content cache** that uses what the site already has: with a persistent object cache (Redis, Memcached, LiteSpeed, W3 Total Cache…), the export, items, path lookups and types are cached in the object cache and invalidated in O(1) by switching generation; without one, the export keeps its non-autoloaded option. On by default, with a toggle, a status line and a *Clear the content cache* button in the settings.
- **HTTP caching** on every content endpoint: `ETag`, `Cache-Control: public, max-age=0, must-revalidate` (`private` in restricted mode, for logged-in users and for drafts), `304` on `If-None-Match`.
- **Page cache purge** when served content changes, once per request: LiteSpeed (by tag), WP Rocket, W3 Total Cache, WP Super Cache, SiteGround, WP Fastest Cache, Cloudflare, Breeze, Nginx Helper, plus the `okno_purge_caches` action and `okno_purge_urls` filter for anything else.
- `Okno_Content_Adapter_Interface` for adapters that feed the content API, and the `okno_content_item`, `okno_content_post_types`, `okno_content_html` filters and `okno_content_changed` action.
- **Okno Collections**: content types and fields defined in Okno, without ACF. Collections (many entries) and singletons (one entry, created by Okno) are registered as post types, so roles, drafts, trash, revisions, media and SEO plugins keep working; field values live in one table per collection (`wp_okno_<id>`) with typed, indexed columns for scalar fields and JSON for lists, blocks, groups and multiple values. 19 field types: text, rich text, number, boolean, date, date-time, select, slug, email, URL, color, image, file, gallery, link, reference, list, blocks, group.
- **Schema as code**: `okno.schema.json` export and import, validated with precise error paths (`fields.3.key`).
- **Safe migrations**: a stable `key` per field makes renames free; type changes copy and convert values into a new column; removed and retyped columns are archived, never dropped (purge is explicit); `dry_run` returns the plan. Works on MySQL 5.7+, MariaDB and the SQLite drop-in.
- **Field values in revisions**: each revision of an entry stores its fields, restoring it restores them, and a field-only change creates a revision.
- Administrator REST routes `/okno/v1/collections` (list, create, replace, delete, export, import, purge) and a PHP API (`Okno_Collections::import()`, `save_entry()`, `entry()`…).
- Collections are served by `/okno/v1/export`, `/content` and `/types` and edited in the visual editor with the same dotted paths as ACF fields. ACF keeps working alongside. Saving an entry or migrating the schema clears the content cache, purges page caches and queues automatic publishing, like any other content change.
- `okno_settings` filter on the effective settings, `okno_collection_post_type_args`, `okno_collections_capability` filters and `okno_collections_saved` action.

### Changed

- The field engine (describe, read, patch dotted paths, sanitize, shape for the front end) is now shared by the ACF and Collections adapters (`Okno_Field_Adapter`).

### Fixed

- A multiple select is read as a list of choices, and edited with a multi-select in the editor, instead of the string "Array".

## [1.0.0-beta.5] — 2026-09-25

### Fixed

- Update checks no longer send the site address to GitHub (the User-Agent only carries Okno's version).
- When GitHub doesn't answer (rate limit on shared hosting, outage), Okno keeps offering the last known release instead of hiding a pending update.
- WordPress compatibility is read from the release's `readme.txt` ("Tested up to", now 7.1) instead of a hardcoded value, so updates are no longer flagged as untested.
- Quotes in release notes render as quotes in "View details" instead of showing a literal `>`.

## [1.0.0-beta.4] — 2026-09-25

### Added

- Updates from GitHub releases. New versions show up in **Plugins** like any other plugin: one-click update, automatic updates, and a "View details" window with the release notes. Checked twice a day, cached, no token needed.
- `Update URI` header: WordPress no longer checks wordpress.org for Okno, so a different plugin with the same name can never be offered as an update.

### Fixed

- The plugin description in **Plugins** is translated again on French sites.

> Sites on 1.0.0-beta.3 or earlier need to install this version by hand once; later versions arrive on their own.

## [1.0.0-beta.3] — 2026-09-25

### Changed

- The interface is now in English, with a complete French translation shipped in `plugin/languages/`. Okno follows the language of the WordPress site (or of the user's profile).
- Every string goes through WordPress i18n (`__()` in PHP, `wp.i18n` in the editor), so Okno can be translated into any language. See CONTRIBUTING.md.
- The coding-agent guide (`docs/agent-instructions.md`) is in English; French sites get `agent-instructions.fr.md`.
- Dates and numbers in the editor follow the site locale.

### Bridge

- The bridge no longer sends French default labels: managed regions send their provider and auto-detected sections send their kind (`auto: 'header' | 'footer' | 'section'`), and the editor writes the label in the editor's language. Sites on an older bridge keep their French labels.

## [1.0.0-beta.2] — 2026-09-25

### Changed

- Nouvelle identité visuelle aux couleurs de Pixelers : accent vert citron `#C5FF3E` en remplissage (texte noir posé dessus) et nouveau token `--okno-accent-ink` (`#3D6B00` en clair) pour le texte, les icônes, les liens et le focus. Logo, éditeur, pages d'administration et contour de survol du bridge mis à jour.

## [1.0.0-beta.1] — 2026-09-25

First public release.

### Plugin

- Visual editor in wp-admin: live preview in an iframe, field panel, Pages / Structure / History tabs, light and dark themes.
- ACF support for content, media, relation and container fields, nested freely, with dotted paths (`cards.0.title`) for reading and writing.
- Flexible content composition: add, move, duplicate and remove blocks from the Structure tree.
- Create, duplicate and trash content from the editor; server-side search and pagination.
- Undo / redo, keyboard shortcuts, local drafts, deep links and an "Edit with Okno" admin bar entry.
- Conflict protection: saving over a newer version is refused (HTTP 409) and the editor offers to reload.
- Server-side validation of `required` and `maxlength`, with readable error messages next to each field.
- Change history with before / after values and author.
- Crop-ratio warnings for images and character counters for limited fields.
- New admin screens: Home, Get started (header check, bridge install, connection test, coding-agent prompts), Settings and Deployments.
- Publishing modes: live content (no publish step), build hook, GitHub Actions with live run status, GitHub commit, Coolify. GitHub settings are checked on save (repository, branch, workflow, token expiry).
- Secrets encrypted at rest. Clean uninstall of every option, transient, table and internal meta.

### Bridge

- Works with any front end; React entry point `@pixelersagency/okno-bridge/react` loads the bridge only inside the editor.
- Survives re-renders and client-side navigation: event delegation, `MutationObserver` re-scan, `pushState` / `popstate` tracking, idempotent initialisation (safe under React Strict Mode).
- Text updates write text nodes only, so React keeps ownership of the DOM.
- Managed regions (`data-okno-managed`) explain where to edit content Okno doesn't own.
- Explicit sections (`data-okno-section`, `data-okno-layout`) take precedence over auto-detected ones.

[1.1.0]: https://github.com/pixelersagency/leiho/releases/tag/v1.1.0
[1.0.3]: https://github.com/pixelersagency/leiho/releases/tag/v1.0.3
[1.0.2]: https://github.com/pixelersagency/leiho/releases/tag/v1.0.2
[1.0.1]: https://github.com/pixelersagency/leiho/releases/tag/v1.0.1
[1.0.0]: https://github.com/pixelersagency/leiho/releases/tag/v1.0.0
[1.0.0-rc.10]: https://github.com/pixelersagency/leiho/releases/tag/v1.0.0-rc.10
[1.0.0-rc.9]: https://github.com/pixelersagency/leiho/releases/tag/v1.0.0-rc.9
[1.0.0-rc.8]: https://github.com/pixelersagency/leiho/releases/tag/v1.0.0-rc.8
[1.0.0-rc.7]: https://github.com/pixelersagency/leiho/releases/tag/v1.0.0-rc.7
[1.0.0-rc.6]: https://github.com/pixelersagency/leiho/releases/tag/v1.0.0-rc.6
[1.0.0-rc.5]: https://github.com/pixelersagency/leiho/releases/tag/v1.0.0-rc.5
[1.0.0-rc.4]: https://github.com/pixelersagency/leiho/releases/tag/v1.0.0-rc.4
[1.0.0-rc.3]: https://github.com/pixelersagency/leiho/releases/tag/v1.0.0-rc.3
[1.0.0-rc.2]: https://github.com/pixelersagency/leiho/releases/tag/v1.0.0-rc.2
[1.0.0-rc.1]: https://github.com/pixelersagency/leiho/releases/tag/v1.0.0-rc.1
[1.0.0-beta.13]: https://github.com/pixelersagency/leiho/releases/tag/v1.0.0-beta.13
[1.0.0-beta.12]: https://github.com/pixelersagency/leiho/releases/tag/v1.0.0-beta.12
[1.0.0-beta.11]: https://github.com/pixelersagency/leiho/releases/tag/v1.0.0-beta.11
[1.0.0-beta.10]: https://github.com/pixelersagency/leiho/releases/tag/v1.0.0-beta.10
[1.0.0-beta.9]: https://github.com/pixelersagency/leiho/releases/tag/v1.0.0-beta.9
[1.0.0-beta.8]: https://github.com/pixelersagency/leiho/releases/tag/v1.0.0-beta.8
[1.0.0-beta.7]: https://github.com/pixelersagency/leiho/releases/tag/v1.0.0-beta.7
[1.0.0-beta.6]: https://github.com/pixelersagency/leiho/releases/tag/v1.0.0-beta.6
[1.0.0-beta.5]: https://github.com/pixelersagency/leiho/releases/tag/v1.0.0-beta.5
[1.0.0-beta.4]: https://github.com/pixelersagency/leiho/releases/tag/v1.0.0-beta.4
[1.0.0-beta.3]: https://github.com/pixelersagency/leiho/releases/tag/v1.0.0-beta.3
[1.0.0-beta.2]: https://github.com/pixelersagency/leiho/releases/tag/v1.0.0-beta.2
[1.0.0-beta.1]: https://github.com/pixelersagency/leiho/releases/tag/v1.0.0-beta.1
