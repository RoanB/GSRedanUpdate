# 02 — Public site

## Goal

`/` renders the GS Redan public site as the static design from
`../gsredanupdate` (the deployed site at https://gsredanupdate.buysse.io/),
looking exactly like it, with FR/NL/EN switchable.

## Performance pass, 2026-10-21 (Lighthouse mobile 93 → target 100)

[Decision 2026-10-21] The homepage scored 93/100 with four scored offenders:
render-blocking requests (860 ms), a short-cached asset set (179 KiB), image
delivery (68 KiB) and the network dependency tree, plus a wrong-MIME image
diagnostic. All are fixed by app-owned changes; no vendor package was
touched (lib/external/packages is the composer vendor-dir, edits there are
lost on update).

- **Inlined CSS.** `layout.public.twig` carries one `<style>` block with
  Bootstrap 5.3.3 (verbatim from jsDelivr, sourcemap comment stripped) plus
  the minified design css (csso over `media/css/styles.css`). The two
  render-blocking `<link rel=stylesheet>` (jsDelivr bootstrap, local
  `styles.css?v=`) are gone, as is every `<link rel=preconnect>`; there are
  no third parties left on the critical path. Regeneration procedure is
  written into the twig comment next to the block. **Guard:** minified css
  can form `{#` the moment an id selector follows an opening brace
  (`@media (min-width:992px){#mainNav…`), and twig treats `{#` as a
  comment opener that swallows everything to the next `#}` — it silently
  cut ~17 KB of css out of the render once. Inline-ready css always gets
  `{#` → `{ #` (a space after the brace; css parses identically).
- **Self-hosted fonts.** Baloo 2 and Nunito woff2 (latin + latin-ext only —
  FR/NL/EN never need devanagari/cyrillic/vietnamese) live in
  `app/front/media/font/`; the `@font-face` block points at them, the two
  latin files are preloaded, the `fonts.googleapis.com`/`fonts.gstatic.com`/
  `cdn.jsdelivr.net`/`unpkg.com` preconnects are gone.
- **AVIF with webp fallback.** Every public photo has an `.avif` sibling in
  `media/image/` (magick -quality 45 for the banners, 50 for content):
  the hero background via `image-set(url() type('image/avif'), url()
  type('image/webp'))` over a plain webp declaration, and each `<img>`
  wrapped in `<picture>` with an avif `<source>`. Preloads pair up per
  breakpoint with `type=` hints, so a browser downloads exactly one
  variant. The mobile LCP hero goes from a 104.6 KB webp portrait to a
  42.3 KB avif.
- **Local bootstrap JS.** The public layout's `bootstrap.bundle.min.js`
  moved from jsDelivr to `media/javascript/` (same bytes, `?v=` bumped)
  and it already was `defer`, so TBT stays 0; the last jsDelivr request is
  gone from the public pages.
- **App-owned media serving with real cache lifetimes.** `config/core.php`
  sets `detect_media' => false`, which makes
  `\Skeleton\Application\Web::run()` skip the framework's media detector
  (in the composer vendor dir: 30-minute `Expires`, no `max-age`,
  images as `application/octet-stream`; its whole pipeline is `private`,
  so there is nothing to subclass). `handler.php` now calls
  `Front_Media_Http::detect()` right after `Bootstrap::boot()` and before
  `Session::start()`: serving stays cookie-free, and a response that
  satisfies the request ends there. The class
  (`lib/base/Front/Media/Http.php`, Class_Name autoloaded from lib/base)
  reuses the framework's path resolution (application media_path, then
  the global asset paths for /tabler--core and /fullcalendar) and its
  byte-range serving, and changes three things: cache lifetimes per file
  type (`public, max-age=31536000, immutable` for css/js/fonts — every
  such URL is versioned; `public, max-age=2592000` for images, whose
  filenames are stable but not versioned — a swapped photo surfaces
  within a month), correct MIME types for webp/avif/woff/woff2/ttf/otf,
  and a refusal of request paths containing `..` (the framework's
  pathinfo resolution would follow dot segments out of the media
  folders; the extension whitelist limits it to viewable types, but the
  guard closes it outright). A known extension with no file on disk
  still goes through the app's media event (the generated /robots.txt
  family, `Seo_*::get_txt()`), and an unclaimed request returns false so
  handler.php continues to the normal routing/404 flow.
  `Application::detect()` is called first in handler.php (idempotent;
  the media lookup reads `Application::get()->media_path`), which is why
  the hook cannot live inside `event/Module.php::not_found()`: there the
  session is already open, and a missing file throw would escape the
  module-not-found catch.
- **Page weight.** With the css inlined the homepage document ships at
  ~47 KB brotli (was ~10 KB HTML + 2 blocking css requests ≈ 33 KB brotli
  cache-busting-less). The homepage zero render-blocking requests, one
  third party (Umami analytics, `defer`).

Not done (honest gaps, and why): *Reduce unused CSS* (31 KiB) still counts
unpurged Bootstrap selectors — purging grid/flex/dropdown/accordion-order
needs a safelist for the runtime-added classes (`collapsing`, `show`,
`:not(.collapsed)`…) and the inline `<style>` made it a diagnostics item
only, not a scored one; a purge pass remains the next step if wanted.
*phpinsights* is not installed in this project (absent from
composer.json), so lint passes could not run here.


**2026-10-19 — the blocks-based public page was replaced by the static
design, and the block system was removed entirely.** The public pages no
longer render anything from the database *except what the club edits in
Settings* (see "Settings-driven content" below — the same day's later
decision): the markup lives in the templates, the words in the po catalogs
(see 05), and the images in `media/image/`.
The same day the block feature was deleted outright: the `Block`,
`Block\Translation` and `Block\Picture` models, the `Masthead_Image`
component, the `Admin\Block` module with its three screens, the `_block/`
partials, `_default/hero_image.twig`, and the database tables (migration
`20261019_120000_drop_blocks`; `down()` recreates the empty schema, the
rows are gone). The admin dashboard and menu no longer mention cards.

## Pages and modules (`app/front/`)

One module per public page, each just setting `$this->template` in
`display()` — no data assignment, nothing dynamic:

| module | routes (`config/routes.php`) | template |
|---|---|---|
| `Module\Index`  | `/`, `/$language[en,fr,nl]`            | `index.twig`  |
| `Module\About`  | `/about`, `/$language[en,fr,nl]/about`  | `about.twig`  |
| `Module\Rallye` | `/rallye`, `/$language[en,fr,nl]/rallye`| `rallye.twig` |
| `Module\Legal`  | `/legal`, `/$language[en,fr,nl]/legal`  | `legal.twig`  |

The trailing-slash forms (`/about/`, the way the static site links) are
normalised by `handler.php` and the router strips trailing slashes, so both
work. `Module\Legal` deliberately shadows nothing: there is no `/legal` media
or admin path.

**2026-12-07 — why `/en` 301s to `/en/` in production.** The application
never redirects: `/en`, `/fr` and `/nl` all answer 200 directly under
`php -S`. The redirect on www.gsredan.be is **Apache `mod_dir`
(`DirectorySlash On`, the default)**: a request mapping to a *physical
directory* without a trailing slash gets a stock 301 before the
`.htaccess` rewrite can hand the URL to `handler.php`. Proof: every
physical docroot directory 301s the same way (`/app`, `/lib`, `/config`,
`/po`, `/store`, `/tmp`, and `/en`, `/nl`), while `/fr` answers 200 —
so the production FTP copy contains stray `en/` and `nl/` **directories
that are not in this repository** (stale leftovers of an earlier
deployment or a manual upload; nothing in git history). `DirectorySlash`
preserves the query string, so the redirect even survived cache-busting
probes. Impact is cosmetic (one extra cached 301 hop; `/en/` then serves
the app, and the home canonical points at `https://www.gsredan.be/`
regardless) plus the fr/en/nl inconsistency. Fix: delete the two stray
directories on the server (FTP/file manager — they are unreachable over
HTTP because everything rewrites to `handler.php`, but check their
content first). Deliberately **not** fixed with `DirectorySlash Off` in
`.htaccess`: that would change behaviour for every physical directory
and interacts badly with the static `/documentation/` passthrough rule.
**Resolved the same day:** the stray directories were deleted on the
production server (user action, FTP); verified afterwards — `/en`,
`/nl` and `/fr` all answer 200 directly on www.gsredan.be.

`event/Module.php` no longer builds `nav_items` from the blocks (the navbar
is part of `layout.public.twig`); it keeps assigning `settings` and the
masthead image, because the admin block preview still renders the `_block`
partials, which read them.

## Layout (`_default/layout.public.twig`)

The layout is the shared chrome of the four pages plus the three error
pages, ported from `../gsredanupdate`:

- **Head**: the inline Google Fonts `@font-face` block (verbatim: the
  static site inlines the subset CSS instead of linking `fonts.googleapis
  .com/css2`), the two font preloads, Bootstrap 5.3.3 CSS from jsDelivr and
  `/styles.css`. Per-page bits (canonical, Open Graph/Twitter, JSON-LD, LCP
  hero preloads) are the page templates' `page_head` block; title,
  description, robots and theme-color are blocks with the homepage's
  defaults.
- **Navbar**: the source markup with the source's four links (Accueil, Le
  club, Rallye 2027, Contact). The language dropdown and the mobile
  lang-pills are server-rendered `<a>` links to the language-prefixed mirror
  of the current path (`language_urls`, built from `REQUEST_URI` — logic kept
  from the previous layout), not the client-side buttons of the static site.
  `aria-current="page"` on the active page and the `navbar-solid` state on
  the two cream-hero pages (about, legal) are derived in the layout from the
  first path segment after an optional language prefix.
- **Footer**: inline in the layout (it is page chrome, not a block partial —
  the `_block/footer.twig` of the blocks design is no longer included). The
  `.current-year` span renders `{{ "now"|date("Y") }}` server-side, as before.
  One deliberate deviation from `../gsredanupdate`: the brand column carries
  two button links under the tagline — `Members` (btn-yellow, the primary
  accent) and `Admin` (btn-ghost-light, secondary) — the entries the old
  footer had as plain links. The static reference site has no members area,
  the skeleton one does. `/members` is routed language-prefixed (the Rewrite
  event emits `/nl/members` etc.), `/admin` is unprefixed by design.
- **Scripts**: Bootstrap 5.3.3 bundle from jsDelivr and `/main.js`. The
  static site's `i18n.js` is deliberately NOT ported — translations are
  server-side (po). `/bs5.js` (5.2.3) stays what the members/admin shells
  load; the public pages do not use it.

**The framework language-prefixes internal links.** The core `Rewrite` event
reverse-rewrites every root-relative `href`/`src`/`action` through the route
table, filling `$language` with the current session language: the
`/about/` links written in the templates go out as `/fr/about`,
`/nl/about#join`, etc. Only routable paths are rewritten — media URLs
(`/salle.webp`, `/styles.css`, ...) and `/#contact` (which resolves to no
module) pass through untouched. Do not hand-prefix hrefs in the templates;
the written form is the source site's.

## Settings-driven content (2026-10-19)

The contact addresses, the maps links, the social URLs, the mail
recipient, the footer entity line and the rally dates are read from the
`setting` key/value store (the same keys the old blocks design already
seeded; see 01). `event/Module.php::bootstrap()` assigns `settings` on
every page (`not_found()` too — the 404 renders socials); the templates
render them raw. Where a sentence used to embed an address (the rallye
venue lead), the prose is a trans string and the address lines below it
come from settings. The footer-legal line is
`{{ settings.footer_legal_entity }} · {{ 'Company number:'|trans }}
{{ settings.footer_company_number }}`.

**2026-10-20 footer contrast:** the footer body text and links sat at
85% cream over `--brown-deep`, which read dim next to the full-cream
brandline; both now use full `var(--cream)` (~15:1 on #2E2019, WCAG
AAA) and the legal row's dashed separator went from .25 to .4 opacity.
The full-cream link colour briefly painted the Members button's label
white-on-yellow (`.footer a` at 0,1,1 out-specifies `.btn-yellow` at
0,1,0 — the same trap the ghost button already documented): the fix is
a `.footer a.btn-yellow { color: var(--brown-dark); }` exception next
to the ghost one, restoring dark-on-yellow (~8.3:1). Social icons were
already high-contrast and stay untouched. `styles.css` cache-buster
bumped to `20261019e`.

**Every social link on the public site comes from the settings** —
footer, contact section, the rallye registration card, the 404 socials,
and the `sameAs` entries of the home JSON-LD. No instagram/facebook URL
is hardcoded in any template (grep-verified).

**Rally year labels are dynamic too.** `event/Module.php::bootstrap()`
assigns `rally_year` (the year of `rally_start_date`; empty when unset —
the year then simply disappears from the labels). The templates render
it as a separate variable next to a trans'd word — `Rally {{ year }}`,
`The Rally {{ year }}`, `Edition {{ year }}`, the countdown label, the
contact topic and the JSON-LD event name — because the Tigron trans
pipeline has no placeholder form: the extractor throws on the block
form and chained `|trans|replace(...)` filters are not extracted
(msgids with `%year%` would never reach the catalog). The word order is
therefore fixed around one variable position, which works for all three
languages here. Where a prose sentence embedded the year ("train with
us before 2027", "(topic: Rally 2027)"), the year was dropped from the
sentence instead — the copy stays true in every edition year. The
countdown aria label is year-free for the same reason.

Changed msgids with it: the four address strings, the venue sentence, and
the combined footer-legal line dropped from the templates; `Company
number:` (with colon) is a separate msgid so French can carry the espace
before the colon.

Limitation resolved (2026-10-20): `footer_legal_entity` used to be one
value rendered in every language (the seed stored the French wording).
The templates now render it through the translator — `{{ settings.
footer_legal_entity|trans }}` — and the value stored in `setting` is the
English msgid `Non-profit organisation (ASBL)` (the string the legal page
already carries, so the catalog needs no extra entry; the msgid survives
`i18n:generate` for as long as `legal.twig` keeps that literal). The
stored value was swapped from the French seed by migration
`20261020_100000_footer_legal_entity_english`, which only rewrites the
exact seed string — an admin-customised value is never clobbered. An
admin who enters custom text should enter it in English; anything that
does not match a msgid renders verbatim in every language.

## Rally settings

Three keys, initially seeded by migration `20261019_130000_seed_rally_settings`
and converted to datetimes by `20261019_140000_rally_datetimes` (`1` /
`2027-09-10 12:00:00` / `2027-09-12 18:00:00`), editable in the admin's
Rally card:

- `rally_enabled` — the toggle, and it hides **everything** rally: when
  falsy, the site carries no rally traces at all — the layout links
  (navbar + footer), the home hero CTA, the teaser band, the countdown,
  the 404 button and the `rally` topic option in the contact form are
  all conditioned on it server-side, `/rallye/` redirects to the
  homepage (the page must not be a straggler behind hidden links), and
  `Seo_Sitemap` stops publishing `/rallye`.
- `rally_start_date` — a **datetime** (`Y-m-d H:i:s`), the countdown
  target, rendered as
  `data-countdown-target="{{ settings.rally_start_date|replace({' ': 'T'}) }}"`
  — no time is added by the template any more, the stored time is the
  target. No timezone offset in the attribute: the JS reads it as
  **local** wall time on that date, which for the Belgian audience
  equals the +02:00 target the static site hardcoded (the seed kept the
  12:00 midday the site had by then). `main.js` guards an unparsable
  target with `isNaN` and skips the box.
- `rally_end_date` — a datetime, stored and editable.
- **All rendered rally dates come from these settings** via
  `Date_Label::format_range()` (lib/component/Date/Label.php), assigned
  as `rally_date_label` in `event/Module.php::bootstrap()`: the home
  rally band and the rallye hero both render it and hide the date line
  when it is empty. Same month: every day of the span joined with " / "
  before the month and year ("10 / 11 / 12 septembre 2027" — the shape
  the static site hardcoded); single day: one date; wider spans (or a
  span over a week): "10 septembre 2027 – 12 octobre 2027". A start
  after the end is normalized (swapped). Month names live in
  `Date_Label::MONTHS` (no intl dependency — see below); the datetimes
  are read as Brussels wall time (`Calendar_Event::DISPLAY_TIMEZONE`),
  the same reading the countdown gives them.

### Date_Label and the openings formatter (no intl)

`Calendar_Event::format_opening_dates()` no longer uses
`IntlDateFormatter` (absent on some hosts this project runs on — the
CLI here has neither mysqli nor intl): month names come from
`Date_Label::get_month_names()`, and the method now returns an **array**
of labels, one per month group ("9 et 23 novembre" / "7 décembre"),
instead of a `<br>`-joined string. The old block was its only caller;
the contract change is free.

The admin card uses `datetime-local` inputs;
`Admin\Settings::normalize_rally_datetime()` converts the `T`-format
posts back to the `Y-m-d H:i:s` storage format (empty stays empty).

**2026-10-19 — save-the-date messaging.** The announcement is explicitly
a save-the-date while details are still being finalised, in three places:
the rallye hero carries a `Save the date` sticker (orange, first) next to
the smaller cream `Edition <year>` sticker and a line under the tagline
("The details are still being finalised — registration will open
later."); the home rally band adds a bold line right under the date
("Save the date — the details are still being finalised.", shown only
when a date is set — no date, nothing to save); the programme section
keeps its "Still provisional" warning and the registration card its
"Not open yet" sticker, which together already carried the
not-finalised message. New po strings: `Save the date`,
`Save the date — the details are still being finalised.` and
`The details are still being finalised — registration will open later.`
(FR `Réservez la date`…, NL `Houd de datum vrij`…). The JSON-LD
`eventStatus` stays `EventScheduled`: the event IS scheduled, the
save-the-date nuance is page copy, not structured data. **2026-10-19
follow-up:** the programme section states the reason too — under the
"Still provisional" info line it now explains *why* ("Why still
provisional? We are waiting for the permits and finishing the practical
details. The dates are set — save the date, the rest follows."), so the
save-the-date ask and the pending permits sit right next to the
provisional programme instead of only in the hero. **2026-10-19
follow-up — no image in the home teaser:** the rally band dropped its
`/rally.webp` media column (user call: the rally does not need an image
there); the band is now a single full-width text banner — sticker, title,
date, save-the-date line, pitch, CTA — and the dead `.rally-band-media`
CSS rules were removed (`styles.css` cache-buster bumped to
`20261019c`). `/rally.webp` itself stays: the rallye page still uses it
as `og:image`. The save-the-date band line had to be re-added along the
way: an intermediate editor save reverted the section to its pre-edit
shape and silently dropped it. **Placement (same
day, after seeing it rendered):** the clarification lives INSIDE the
right-hand value-card, as the paragraph under "The routes start on
Friday and end on Sunday." — the left column keeps only the short
"Still provisional" info line, so the card's empty space carries the
why instead of duplicating it next to the title.

**2026-12-07 — JSON-LD offers + performer.** The Event schema on rallye.twig
grew the two fields the validators flagged as missing:

- `performer`: the club as `SportsOrganization` (same entity as
  `organizer` — the routes are rigged and guided by the club itself, so
  naming anything else would be wrong).
- `offers`: an `Offer` with only the page `url`. **No `price` yet** — the
  price is not decided and the registration is not open (the page copy
  says so), and inventing `price: 0` would present a free event that is
  not (yet) one. Google keeps the page eligible for Event rich results
  with a warning about the missing recommended price; when the price is
  known, add `price` + `priceCurrency` (and `availability`) to the Offer
  in the same spot — a Twig comment in the JSON-LD marks the place.
  The Offer deliberately carries **no** `availability`: there is no
  schema.org value for "not yet on sale" and `InStock` would contradict
  the registration-not-open copy.
- Verified by rendering `/rallye` and `json.loads`-ing the emitted
  block: `performer` and `offers` are in, the document parses (a Twig
  comment inside JSON-LD is server-side and leaves only whitespace).

## Rally teaser + Reserve: two cards side by side (2026-10-19)

The rally teaser and the reserve panel share ONE section
(`section-paper pt-0`) as **two cards in a row** (`row g-4
justify-content-center align-items-stretch`):

- **Rally card** (only when `rally_enabled`): an `act-card` like the
  activity cards — image on top (`/rally.webp`, sticker "Every 3–4
  years" overlaid), body with the h3 title (id `rally-title`), the
  dynamic `rally_date_label`, the pitch and the "All the Rally details"
  button. The old full-width `rally-band` markup is gone.
- **Reserve card**: the camp-panel (green-soft, border + hard shadow)
  with id `reserve`, h2 `Reserve the hall` + the pitch + the
  `Reserve` CTA (`data-topic="reserve"`, label shortened from `Reserve your day` on 2026-10-20).

Both columns are `col-lg-6` with `h-100` cards, so the pair renders
equal-height side by side on desktop and stacks on mobile. With the
rally off, the reserve card centers alone (`justify-content-center`)
and takes the whole row.

## Reserve the hall (2026-10-19)

The reserve panel lives next to the rally card (see above). Its copy
started as a longer pitch (evening → day, "alone or with your group",
"everything is already rigged") and was trimmed by the club to the
essentials; the current wording is:

> Your club can reserve the training area for a day. Everything
> stays rigged between sessions, so you lose no time setting up — just
> bring your boots and your gear. And it is not
> expensive.

(fr "Votre club peut réserver l’espace d’entraînement pour une journée.
Tout reste équipé entre les séances : aucune installation à faire —
apportez juste vos bottines et votre matériel. Et ce n’est pas cher.")
— with a btn-yellow CTA (`Reserve`) pointing
at the contact form with `data-topic="reserve"` — main.js pre-selects
the new form topic. It sat between the activities and the rally at
first, which broke the paper-section run and read as a wedge.

**2026-10-20 — wording + parity with the rally card.** "Hall" became
"training area" everywhere (card title `Reserve the training area`, body
copy, contact-form option label, mail-subject label — FR
`l’espace d’entraînement`, NL `de trainingsruimte`), "something to
drink" dropped from the gear list, and "for a day of training" trimmed
to "for a day" so the renamed area does not read "training … training".
The card now matches the rally band's styling: plain `h2 m-0` title
(was `sec-title`, whose display size + yellow dots clashed next to the
rally title) and the same `btn-yellow` CTA (was the dark `btn-redan`);
the green camp-panel background and teal sticker stay as the card's
accent. The contact form gained its missing `<option value="reserve">`
(between Youth and Rally) — it had been lost with the index revert,
which is why `data-topic="reserve"` pre-selected nothing.

**2026-10-20 — sticker/h2 alignment across the two cards.** The h2
titles did not sit at the same height: the rally band starts its
content at `padding: 2.2rem` while the camp-panel used `1.8rem`, so
everything in the reserve card sat 0.4rem higher. `.camp-panel` padding
is now `2.2rem`, matching `.rally-band-body` (about.twig reuses
camp-panel standalone, where the slightly larger padding is harmless).
The sticker→title gap is `1rem` on both sides — the rally band gets it
from the flex `gap`, the reserve card from the sticker's bottom margin;
that margin was `sec-badge mb-2`, a conflict where `.sec-badge` (1rem)
happened to win the cascade over `.mb-2` (0.5rem) because styles.css
loads after bootstrap. `mb-2` is now `mb-3` (about.twig's camps panel
too) so both rules agree on 1rem and the spacing no longer depends on
stylesheet order. The rally band keeps its desktop `rotate(-.4deg)`
tilt, so a residual ±2px difference at the card edges is by design.

**2026-10-19 — placement, and the rebuild after the index revert.** An
editor save reverted index.twig to its last committed shape, which
dropped the reserve panel entirely (along with the rally band's
save-the-date line — both re-added). The panel is now a `camp-panel`
card **next to the rally band** in one shared `row g-4
align-items-stretch` (both `col-12 col-lg-6`, both `h-100`): no picture,
teal `Extra training` sticker, clock + calendar `camp-icons`, the
trimmed copy above, and the `Reserve` CTA. The card renders
**independently of `rally_enabled`** — renting the hall is not a rally
feature — so the section wrapper is no longer inside the rally if; the
rally column is, and the reserve column widens to `col-lg-12` when the
rally is switched off. `#reserve` stays the panel's anchor id. All
support pieces (Contact topic, mail branches, po strings, camp-panel
CSS) survived the revert untouched; only the index.twig markup was
rebuilt. **Same day — vertical rhythm:** both cards pin their CTA to
the bottom edge (`mt-auto` on the button wrapper — the reserve panel
also gained `d-flex flex-column`), so the stretch-matched heights fill
with the slack between text and button instead of a dead zone under it;
the two buttons now align horizontally. `pt-3` on the reserve wrapper
keeps a minimum gap when the cards stack on mobile.

**New contact topic `reserve`**: an option between Youth and Rally
(label `Reserve the training area` since 2026-10-20), added to
`Contact::TOPICS` so the server validation accepts it, and a branch in
the contact mail templates so the club sees the topic label as the
subject. The main.js
data-topic preselect needed no change.

**Two fixes found while testing the preselect (2026-10-19, later):**

- **The data-topic handler chose "select now" too eagerly.** It decided
  by "does the form exist on this page" — but a `/#contact` CTA on a
  `/fr` URL NAVIGATES (different path), and the reload wiped the
  selection it had just made. The handler now looks at the LINK: a pure
  anchor (`#contact`) selects right away; a full URL remembers the
  topic in sessionStorage and the restore applies it after the page
  load. The reserve CTA is a pure anchor (same page as the form).
- **The club's mail subject now carries the topic** (like the old
  mailto did): `[gsredan.be] Réserver le local` / `… Join the club` /
  `… Rally 2027` (visitor's language). The visitor's copy keeps
  `Your message to GS Redan`.

**Found while testing (same day): the Twig compiled-template cache
served stale templates on this dev box.** `auto_reload` compares file
mtimes, and on the gvfs/sftp mount source edits could read older than
the compiled copy — edits never reached the page. The intent was to
skip the cache in development, but the first attempt only skipped
*configuring* the directory in `Bootstrap` — `skeleton-template-twig`
always builds its Environment with a filesystem cache and falls back
to `sys_get_temp_dir()` when none is set. On the server that default
is `/tigron/var/tmp/`, which the web user cannot write to, so every
page failed with "Unable to write in the cache directory
(/tigron/var/tmp/72)" (2026-12-02). Fixed by making the choice
explicit in `Bootstrap`: `debug => true` sets
`Skeleton\Template\Twig\Config::$cache_path = false` (cache disabled
outright, development always compiles fresh), `debug => false` sets
`$cache_directory` to the application's own `tmp/twig/` (production
keeps the cache, inside the tree that must be writable anyway).

## Monday openings (calendar-fed)

The dates chip on the home "Odd Mondays" card is fetched from the
calendar, category **'Ouverture de la salle'**
(`Calendar_Category::get_opening_category()` →
`Calendar_Event::get_visible_upcoming_by_category(id, 24)` →
`format_opening_dates(...)`), the same feed the old monday_openings
block used. `Index::display()` assigns it as `openings` (an array of
labels, one per month group, chronological); the template renders one
date-chip per label and hides the whole dates block when there are no
upcoming events. The card's other texts (intro, fee, insurance warning,
door directions) stay translated static strings.

## Contact form: POST /contact (2026-10-19)

The mailto form became a server flow:

- **Endpoint** `App\Front\Module\Contact` at `/contact` and
  `/$language[en,fr,nl]/contact`, POST only — a GET redirects to
  `/#contact` so a stray link or a bot probing the path composes
  nothing.
- **Honeypot** — a `website` field, visually hidden (`d-none`,
  `tabindex="-1"`, not translated on purpose). A human never fills it.
  Filled → the same silent redirect as a success, **no mail**: the bot
  learns nothing. Mirrors the client rules otherwise.
- **Validation** — the client rules in `main.js` are mirrored
  server-side (name ≥ 2, RFC-ish e-mail regex, topic against
  `Contact::TOPICS`, message ≥ 10, consent required). A failed check
  sets the sticky `contact_error` and redirects.
- **Sending** — `Contact_Mail` (`lib/component/Contact/Mail.php`),
  modelled on `Password_Reset_Mail`, **two mails per submission**:
  the club's copy (recipient = the `contact_email` setting,
  **Reply-To the visitor**) and the visitor's copy (recipient = the
  visitor's address, Reply-To the club mailbox, subject "Your message
  to GS Redan", intro + closing varied by an assigned `copy` flag).
  The visible sender on both is the **noreply address from the config
  files** (`email_noreply` in config/core.php, overridable per
  environment in the gitignored environment.php; falls back to the
  `contact_email` setting when absent). The mails are written in the
  **visitor's session language**; the topic label is resolved in the
  mail template per key (`club/youth/rally/other`). Templates:
  `store/email/template/contact/{subject,html,text}.twig`. Transport
  and credentials come from the gitignored environment config, same as
  the reset mail.
- **Feedback** — the success alert on `/#contact` after the redirect
  (sticky `contact_sent`) is the visitor's on-page confirmation, next
  to the e-mail copy; a validation miss (`contact_error`) and a
  transport throw (`contact_failed`) render the red alert instead — the
  transport one says the failure is on the site's side and points at
  the socials. Both belong to that submission only and are forgotten on
  the next navigation. A transport failure is logged via
  `Util::log_request` before the redirect. The redirect target and the
  page's contact links are language-prefixed (`contact_url`,
  `Contact::redirect_url()` — see spec/05, "Contact links and redirects
  keep the language", 2026-12-03); a previously regressed bare
  `sticky_session.` read hid these alerts entirely (see the 2026-10-19
  sticky-read decision above).
- **Found while testing this (2026-10-19): the sticky reads were broken
  project-wide.** `add_environment('sticky_session', …)` lands the
  object inside the template's **`env`** global (`Twig::render()`
  merges it into the `env` array, next to `env.session`,
  `env.server`, …), so every template read a non-existent top-level
  `$context['sticky_session']` — always null, `is defined` always
  false. The admin "Saved" flashes never showed either. All reads are
  `env.sticky_session.<key>` now (17 fixes across 8 templates).
  **Regression found 2026-12-03:** the contact alerts in
  `index.twig` had been (re)written with the bare
  `sticky_session.contact_*` reads again, plus a leftover
  `<!-- DS: … -->` debug comment — with the effect that the
  "message sent" alert never rendered. Restored to
  `env.sticky_session.*` and the debug comment removed; this
  re-check belongs in any review of new sticky reads.
- **Anti-bot hardening after a false negative**: the honeypot field was
  named `website` — a browser-autofill token — and an autofilled
  honeypot silently swallowed a real submission with no message at
  all. It is now `cf_website` (no autofill token), and a **time trap**
  joined it: a hidden `form_ts` (server-rendered unix time); a POST
  under three seconds after render (or claiming a future time) is
  treated as a bot and answered with the same silent redirect.
- **Client JS** — `main.js` keeps the validation + the data-topic
  preselect; a valid form is simply allowed to post (no mailto, no
  mail-app hop).
- **Always land on the contact section (2026-12-03).** The
  POST/redirect cycle lands on `/#contact`, but the browser's own
  fragment scroll fires before the layout is final (fonts, hero media
  and the map below the form shift the page afterwards), so after a
  submission the viewport could end up anywhere and the freshly
  rendered alert was invisible. `main.js` now forces the scroll on
  every load that carries `#contact` **and** whenever a contact alert
  is rendered (that alert only exists right after a submission), in
  three passes (immediately, +400 ms, on `window load`) so late layout
  shifts are corrected too. A manual wheel/touch/key scroll cancels
  the later passes so the correction never fights the visitor, and
  `prefers-reduced-motion` gets instant jumps instead of smooth ones.
  The alert also receives focus (`tabindex="-1"`,
  `focus({ preventScroll: true })`) so assistive technology announces
  the result. Re-clicking the navbar's Contact link while already at
  `#contact` now re-scrolls via `scrollIntoView()` — with the hash
  unchanged the browser performs no scroll of its own. The change
  rides the `main.js` cache-buster bump `?v=20261019c` →
  `?v=20261203a` in `layout.public.twig`.
- **Same-document Contact clicks are intercepted (2026-12-03, bump
  `?v=20261203b`).** Follow-up finding: from `/en` (no trailing slash)
  the click reloaded the page (path `/en` → `/en/`), and a load-time
  fragment scroll is always an instant jump — the
  `scroll-behavior: smooth` on `html` only animates same-document
  fragment navigation, so `/en/` scrolled smoothly while `/en`
  "jumped". The unified click handler now intercepts the click when
  the link targets the same homepage document — paths equal after
  stripping trailing slashes, or the unprefixed homepage when the
  document language (`<html lang>`) matches the link's prefix — and
  answers it with `scrollIntoView()` plus `history.pushState()` of the
  link's href: no reload, smooth scroll, language-keeping URL, back
  button intact. Cross-page links (about → home, other pages) still
  navigate normally; modified clicks (Ctrl/Cmd/middle-click) are never
  intercepted. Verified in headless Firefox: both `/en/` and `/en`
  produce the same eased scroll ramp to the form with no reload.

The privacy and cookies copies on `/legal/` were rewritten at the same
time (the old text claimed the form "opens your mail app" and that
nothing leaves the browser): the mail goes through the club's server
and nothing is stored; the only cookie is the anonymous session one.

## Assets

**2026-12-03 — photo re-encode (about/index/rallye images).** The about page's
photos read as low-resolution; the cause was compression, not pixels:
`rally.webp` (650×488) was 10.8 KB and `rallye-3.webp` (800×534) 22 KB —
heavily over-compressed webp, mushy at 1:1. `salle.webp` and `tower.webp` had
their original JPGs (`salle.jpg` 92 KB, `tower.jpg` 75 KB) still in the tree,
so all six files (salle, tower, rally — webp + avif each) were re-encoded
**from the JPG sources** with ImageMagick (`-quality 85 -define
webp:method=6`) and `avifenc -q 60`: rally 10.8→17 KB, tower 32.8→50.8 KB,
salle 59.2→86 KB webp (avif follows the same ratio). Dimensions unchanged —
**no upscaling**: the club's source photos max out at 800 px
(`rallye-1/2/3.webp` have no JPG anywhere, their webp is the only source, so
they were left untouched). Pixel ceiling caveat: on a 2× display the media-row
image (~510 px column) needs ~1020 px, so `tower` stays somewhat soft on
retina — the real cure is higher-res source photos from the club. Because
media is cached 30 days (`Front_Media_Http` default lifetime), the replaced
images' URLs are bumped `?v=20261203` in every reference, og:image and
twitter:image included; `rallye-1/2/3` URLs stay unbumped since their bytes
did not change.

Flat media URLs (unchanged decision, see below): the static site's
`/assets/img/x.webp` paths are rewritten to `/x.webp` in both the templates
and the four `url()` references in `styles.css`. All images were copied from
`../gsredanupdate/assets/` (overwriting the previously committed webp set so
the pixels match the reference exactly); `img-fallback.svg` is new.
`/main.js` is the port of `../gsredanupdate/js/main.js` with the i18n.js
dependency removed: the strings it needs (navbar toggler close label, map
popup titles/addresses/Maps link) arrive as server-rendered `data-i18n-*`
attributes following the calendar-chips convention of 05; the countdown unit
labels, the form field labels and the topic names are read from the page DOM
itself, where the templates have already rendered them translated. The
`gsredan:lang` re-render event is gone — a language switch is a page load.

`scripts.js`, `lightbox.js` and `bs5.js` remain in `media/javascript/` for
the members/admin shells and the block preview.

## Templates (`app/front/template/`)

```text
_default/
	layout.public.twig      — shared chrome of the public pages (head,
	                          navbar, footer, scripts); skipped on error pages
	index.twig              — home page (hero, club, activities, rally band,
	                          contact + mailto form + Leaflet map)
	about.twig              — /about/ (page hero, values, weekly schedule,
	                          youth, camps, join CTA, FAQ)
	rallye.twig             — /rallye/ (photo hero, facts, event, audience,
	                          programme, registration, gallery, venue)
	legal.twig              — /legal/ (publisher, privacy, cookies, third
	                          parties, disclaimer)
 Block-era partials kept only for the admin preview:
_block/
	...                     — the blocks design partials, unchanged, no
	                          longer included by any public page
```

The old blocks-based rendering flow (visible blocks → `_block/{type}.twig`
includes) is gone from the public site — and, as of 2026-10-19, from the
codebase: the `_block/` partials, the admin block screens and their models
were deleted, and the `block`/`block_translation`/`block_picture` tables
dropped (see the 2026-10-19 note at the top). The sections about the cards
further down are historical.

## Picture serving (`/picture`, `App\Front\Module\Picture`)

*(unchanged — still used by the members area and the admin; the public pages
no longer call it)*

`app/front/module/Download.php` is the compat shim for the old `/download`
URLs: it redirects to `/members` and has no template. It never had a template
of its own to keep, though `template/download.twig` did sit around unused until
2026-09-28 (see 04).

## Picture serving (`/picture`, `App\Front\Module\Picture`)

Card images (activity hero images, gallery pictures, the masthead hero) are
stored as `\Skeleton\File\Picture\Picture` rows and streamed through
`/picture?id=<file_id>&size=<name>`. `size` names a registered resize
configuration (see Bootstrap: `1600x1200`, `1200x900`, `800x600`, `400x300`,
plus the tiny avatar sizes and the three hero sizes) — the resized copy is
generated on first hit and cached in `tmp/picture/<size>/<id>-<md5prefix8>`
(since 2026-09-23; before that the key was the id alone — see "Image
quality"), so uploads are effectively "auto-resize" without double storage.
Unknown ids 404; invalid sizes fall back to the
original. *(Fix 2026-09-17: "creation of resized images does not work" —
`build_resize` called `\Skeleton\File\Picture\Config::get()`, a method that
does not exist on that static class, so every request needing a resize died
with `Call to undefined method` and `tmp/picture/` stayed empty. The vendored
package is untouched; the call was removed — the cache root comes straight
from `Skeleton\File\Picture\Config::$tmp_path`, which Bootstrap already points
at `<root>/tmp/picture/`. No override existed to consult in the first place.)*

Assets: copy `../redan/assets/` into `app/front/media/` (`css/styles.css` and
theme JS merge with/next to `media/css/base.css`; images under
`media/image/`). Keep `?v=` cache-busting values.

**Decision — flat media URLs:** skeleton's `Media::detect()` finds
`app/front/media/{filetype}/{basename}` for a root-level request such as
`/rallye-1.webp`, so all asset URLs were rewritten from `/assets/img/rallye-1.webp`
to `/rallye-1.webp` (same for `/styles.css`, `/bs5.js`, `/scripts.js`). The
`/assets/img/...` form does **not** resolve through `Media`. The
`url(/assets/img/caving-banner*.webp)` references in `styles.css` were rewritten
the same way; they survive today as the fallback values of the
`--masthead-image-*` custom properties (see "Masthead hero image"). The Tabler
admin assets keep their `/tabler--core/dist/...` paths, which `Media` resolves
via the package asset path.

## Masthead hero image

**2026-10-01.** The hero photo is no longer the committed
`app/front/media/image/caving-banner*.webp` set: it is the image uploaded on
the masthead card (admin side in [03](03-admin.md)), served through `/picture`
like every other card image. The static banner stays in the repository as the
fallback, so a masthead without a photo — and the three error pages, which have
no masthead card at all — look exactly as before.

- **Responsive variants.** The masthead is the LCP element of every public
  page, so it keeps a four-tier picture set of the static banner it
  replaces: one URL per breakpoint, `640x320` (<640px), `1280x640`
  (640–1279px), `1920x960` (1280–1919px) and `2560x1280` (≥1920px). These are
  the exact dimensions of the static files, so replacing the photo does not
  change the pixel budget of the page. They are registered as separate resize
  configurations in `Bootstrap` (`Masthead_Image::SIZES`), not reused from the
  card sizes: `auto` mode fits inside the box, and a card size like
  `1600x1200` would deliver a 4:3 crop of a banner that has to cover a
  full-bleed 85vh hero.
- **The breakpoint boundaries are the variant widths, not Bootstrap's
  breakpoints — this is load-bearing, and it was wrong until 2026-10-01.**
  `.masthead` is `width: 100%` with `background-size: cover`, so it has to be
  handed at least one image pixel per viewport pixel or the browser stretches
  the photo, and the hero is the largest thing on the page. The ladder used to
  switch at 768 and 1920, which handed the 1280px variant to every viewport from
  1281 to 1919 — a 1366, 1440, 1512, 1536, 1600 or 1700px laptop, i.e. most
  desktops. Measured against the real stylesheet, every one of those was
  upscaled:

  | viewport | 1280px variant | upscale |
  |---|---|---|
  | 1366 | 1366 | 1.07x |
  | 1440 | 1440 | 1.13x |
  | 1536 | 1536 | 1.20x |
  | 1700 | 1700 | 1.33x |
  | 1919 | 1919 | 1.50x |

  Worst at the seam, because 1919px got the 1280px file and 1920px got the
  2560px one. Boundaries are now 640 / 1280 / 1920 — each the width of the
  variant it switches away from — and every viewport from 500 to 2560px
  measured clean. The `1920x960` step is new, so that a 1440px laptop gets a
  1920px image instead of paying for the full 2560 one; without it, aligning
  the boundaries would have jumped 1280 → 2560 (78 KB → 302 KB) for the most
  common viewport. The static `caving-banner-wide.webp` is a genuine
  downscale of the 2560 master (webp q80, 167 KB); it was generated to match
  the committed variants, verified by re-deriving `caving-banner-mid.webp` the
  same way and comparing (RMSE 1.2%). **The number 640/1280/1920 now appears in
  four places — `Bootstrap` config names, `Masthead_Image::SIZES`, the
  `styles.css` media queries and the `hero_image.twig` preloads. Change one
  and you have to change all four.** The preloads in particular are written as
  *closed* ranges, because an open-ended `media="(min-width: 640px)"` on four
  separate links would match three of them at once on a wide screen and
  download the whole ladder; verified 1-of-4 matching at every width.
- **`caving-banner-small.webp` (1280x640, 78 KB) is dead.** Only the stale
  minified `.masthead` rule near the top of `styles.css` still names it, and
  the theming block near the end overrides that. Left in place pending a
  decision — deleting it was not authorised.
- **`Masthead_Image` (lib/component) resolves the URLs, not the template.**
  One class builds the variant map and the absolute `og:image` URL, so the
  size names live in one place instead of being spelled out in three templates.
  It looks the card up with `Block::get_masthead()` (by type, not through the
  visible ordered list: hiding the hero is a visibility decision and must not
  detach its photo) and resolves the `Picture` the same way the Index module
  does for card images — a dangling `file_id` falls back to the static banner
  rather than painting a hero whose background 404s.
- **`event/Module.php` assigns `masthead_image` on every page**, not just the
  homepage: the members area and the error pages carry their own
  `<header class="masthead">` but the same photo. The 404 path assigns it too,
  because `not_found()` never reaches `bootstrap()`.
- **The photo travels as CSS custom properties**, set by
  `_default/hero_image.twig` into a `<style>` block:
  `--masthead-image-{small,medium,wide,large}`. The stylesheet reads them with
  the static banner as `var()` fallback, so the cascade needs no `!important`
  and a page without the properties simply paints the banner. An alternative —
  an inline `style` attribute on the `<header>` — was rejected: it would have
  to be repeated in the masthead partial *and* the three error templates.
- **`hero_image.twig` also carries the preloads**, replacing the three
  hardcoded `rel="preload"` links the layout used to emit. A preload whose
  media query does not match the one the stylesheet switches on is a wasted
  download, so the two have to be edited together.
- **The `|raw` filters on the `url()` values are load-bearing.** `<style>` is a
  raw text element: the HTML parser does not decode entities in it, so without
  `|raw` the `&amp;` of the `/picture?id=..&size=..` query string would reach
  CSS literally and every variant would 404. The `href` attributes of the
  preloads keep the escaped form, which is what an attribute value wants. The
  values are server-generated from a validated integer id, so there is nothing
  to inject.
- **`og:image` follows the hero**, as the absolute URL of the `2560x1280`
  variant (`Http_Base_Url::get()` + the path — a crawler resolving a share
  from another host cannot follow a site-relative one). It falls back to the
  static banner. Facebook does not need a registered image URL, and the
  `/picture` endpoint is public, so this costs nothing extra.
- **No `srcset`.** The hero is a CSS background, not an `<img>`, and `srcset`
  only applies to the latter. The three variants are what makes the responsive
  choice; the picture itself is served with `background-size: cover` and is
  cropped by the browser, so an upload does not have to match the banner's
  aspect ratio to look right.

## Sitemap and robots.txt (`/sitemap.xml`, `/robots.txt`)

**2026-09-29 — added.** Both are generated, not committed, so the hostname and
the sitemap URL live in one place (`Http_Base_Url`, the same helper the reset
mail uses) instead of being a string that drifts after a domain change. Both
are anonymous (`login_required = false`, a crawler has no session) and send
`Cache-Control: no-store`: a long cache would have to reason about the session
cookie PHP attaches to the response, and a crawler fetches these a few times a
month anyway.

### The sitemap

**2026-10-19:** the sitemap lists the four public pages (home, `/about`,
`/rallye`, `/legal`) in every routable language — 12 `<url>` entries, each
carrying the full hreflang set and an `x-default` pointing at the unprefixed
page. `<lastmod>` was dropped: the pages are static templates now, so no
database row tracks when they changed, and a made-up date is worse than none.
The page list is `Seo_Sitemap::get_pages()` (public since the llms.txt
addition of 2026-10-21, see below); adding a public page means adding it
there, giving it its link text in `Seo_Llm::PAGES`, and adding the route in
`app/front/config/routes.php`.

*(Historical, 2026-09-29 — the blocks-era reasoning, kept because the
hreflang argument still applies:)*

One `<url>` per language, not one per section. The public site is a single
page: the blocks are sections of the homepage (`#rallye`, `#salle`, ...). A
fragment is not a URL, so `/#rallye` is not listable and there is nothing else
to list — three entries (`/en`, `/fr`, `/nl`), each carrying the full hreflang
set, is the complete public site.

That is not a formality. Nothing on the page links to the French homepage *as
a page*: the switcher is a language selector and its links carry the session
language, so without a sitemap a crawler discovers only the one variant it
happened to request from its `Accept-Language` and never learns the other two
exist. The `x-default` alternate points at the unprefixed `/`.

- Only languages that are actually routable are listed. `Seo_Sitemap` parses
  the `$language[en,fr,nl]` restriction out of the `Index` route in
  `app/front/config/routes.php` and intersects it with `\Language::get_all()`.
  Hardcoding the three letters would publish a 404 the day a language is added
  to the route list, or silently drop one that was added to the database.
- `<lastmod>` is real: the newest `updated` among the visible blocks and the
  visible upcoming calendar events (the Monday-openings card renders events).
  Date only — the columns are local datetimes and the site publishes no
  timezone.
- `<changefreq>` and `<priority>` are omitted. Google has ignored both since
  2015, and a made-up crawl frequency is noise that looks like signal.

### robots.txt

Everything public is allowed; the private paths are disallowed. A `Disallow`
is not a lock: the admin, the members area and the CalDAV subscription are
protected by sessions and passwords, and robots.txt only keeps them out of the
index. The one thing it genuinely guards is the CalDAV token in the path,
which a crawler would otherwise be free to walk into.

- `/login` and `/members` are also routable with a language prefix
  (`/fr/login`, `/fr/members`). A robots.txt line matches a *path prefix*, so
  `Disallow: /login` does **not** cover `/fr/login`; the wildcard form
  (`Disallow: /*/login`) is what blocks every translation.
- `/admin`, `/caldav`, `/caldav-edit` and `/picture` are unprefixed by design
  (see `app/front/config/routes.php`), so they need no wildcard.

### Two framework behaviours made this non-obvious; do not "simplify" them away

1. `/sitemap.xml` cannot be a plain module path. `Module::resolve()` turns the
   URI into a classname segment by segment, and `Sitemap.xml` is not a
   classname. It is dispatched through a route with a constrained variable
   (`/$file[sitemap.xml]`) — the only way in for a path containing a dot.
2. `/robots.txt` cannot be a route at all. The media detector runs **before**
   the router (`Application\Web::run`) and claims every request whose
   extension it knows, and `txt` is a known extension (the `doc` filetype).
   With no `app/front/media/doc/robots.txt`, the core `Media` event throws
   `Media\Not\Found`, which `Application\Web` turns into a 404 before
   routing happens. `App\Front\Event\Media` therefore intercepts that miss
   and serves the generated text. A committed
   `app/front/media/doc/robots.txt` would be found by the detector first and
   win — the static file overrides the generated one, which is the obvious
   outcome.

### AI crawlers: the only AI-related setting in the project

There is no AI, LLM or machine-translation integration anywhere in the code;
translations are expected to come from a human/TAS/DeepL workflow (05-i18n.md).
The single knob is `Seo_Robots::BLOCKED_CRAWLERS`, **empty by default**.
Filling it emits one `User-agent: x` / `Disallow: /` group per entry.

The trade-off: a `Disallow` does not stop a bot from *reading* the page, it
decides whether the content may be used for training and whether the URL may
appear in an answer. Blocking the training crawlers (GPTBot, CCBot,
Google-Extended) while leaving the search engines and the on-demand fetchers
alone is a values decision, not a technical default.

**Decision 2026-09-29 — allow all crawlers.** Asked explicitly, the club chose
to leave `BLOCKED_CRAWLERS` empty. The public page is meant to be found, and a
club that wants caving documented in answers has no reason to hide from
assistants. This is the deliberate choice, not the untouched default: do not
fill the array in without asking again. Flipping it later is a one-line edit,
which is the point of keeping the knob visible in `Seo_Robots` rather than
hand-writing the groups into a static file.

### ai.txt, llms.txt and humans.txt (2026-10-21 — added)

Three more generated discovery documents joined /robots.txt and /sitemap.xml,
served by the same `App\Front\Event\Media` intercept — one component per
document (`Seo_Ai`, `Seo_Llm`, `Seo_Humans`, each with a `get_txt()`), in the
`Seo_Robots` / `Seo_Sitemap` pattern.

- **`/ai.txt` — the AI-usage statement.** The same 2026-09-29 allow-all
  decision, expressed on the AI side: where robots.txt decides whether a
  crawler may come, ai.txt declares what may be done with what it finds —
  `Training: allow`, `Scraping: allow`, `Indexing: allow`, `Caching: allow`,
  `Attribution: recommended`, plus a `Sitemap:` line pointing at the
  generated sitemap (added the same day, after a third-party
  ai.txt-generator — aiwebsitedetector.com, crawling the dev host — showed
  that real AI indexers read these files and expect the pointer; its output
  was otherwise a downgrade and carried a `disallowed` training default the
  club never chose). Format: the block-based key-value format of the
  IETF draft draft-car-ai-txt-wellknown (the successor of Spawning's 2023
  ai.txt proposal). Served at the draft's canonical location
  `/.well-known/ai.txt` **and** at the root `/ai.txt`.
- **`/llms.txt` — the llmstxt.org document.** An English prose summary of the
  club plus markdown links to the public pages. The page list is
  `Seo_Sitemap::get_pages()` (promoted private → public so the sitemap and
  this file cannot disagree), and the intro prose is conditioned on that list
  too: with `rally_enabled` off, the file carries **no rally traces at all**,
  the same rule as the site itself. The Rally entry is titled
  `Rally {year}` from `rally_start_date` and its description ends with the
  English `Date_Label::format_range()` label of the stored datetimes — a
  same-month span renders as "10 / 11 / 12 September 2027". Contact email and
  the Facebook/Instagram links come from the settings and are simply omitted
  when a setting is empty. Also served as `/llm.txt`: the file was originally
  asked for as "LLM.txt", and the alias keeps both spellings working — but
  `/llms.txt` (plural) is the standard filename, which is what tools fetch.
- **`/humans.txt` — the humanstxt.org credit file.** Publisher (the club),
  site build (Roan Buysse), the Grayscale / skeleton / open-source thanks and
  the SITE block. No "Last update" line: the pages are static templates, no
  row tracks when they changed, and a made-up date is worse than none — the
  same reasoning that keeps `<lastmod>` out of the sitemap. **Bilingual
  (FR first, EN kept) since 2026-10-21**, the only one of the four documents
  written for actual humans: its prose lines about the club exist in French
  and English, while the structure keys (the TEAM/THANKS/SITE markers), the
  technical SITE lines and the project names stay English — humanstxt
  convention, not translatable.
- **None of the machine documents are translated, and must not be.** The
  tokens of robots.txt and ai.txt (`Disallow:`, `Training: allow`,
  `Spec-Version:`) ARE the format; translating them breaks the parser, and
  the po/i18n machinery cannot apply anyway: all four documents are emitted
  by the Media event **before routing**, where no session language exists
  and a crawler carries none. llms.txt is deliberately English (models are
  multilingual; the translated pages themselves are what a model reads when
  it follows the links, discoverable through the sitemap's hreflang
  alternates). This was asked and settled on 2026-10-21: humans.txt is the
  one file where a language apart from English has an audience, and it took
  the bilingual form above.

Three behaviours of the lightened Media event to keep in mind:

1. **The path match is case-insensitive on purpose, for every document.** The
   media detector is basename-exact (`/AI.txt` searches
   `app/front/media/doc/AI.txt`), so an uppercase request falls through to
   the event, which lowercases the path before comparing — `/AI.txt` serves
   the same generated file as `/ai.txt`. HTTP paths are case-sensitive, but
   one document under every casing is friendlier than a 404 for a
   capitalised spelling. (The request that prompted ai.txt arrived as
   `/AI.txt`.)
2. **Still generated, not committed** — the robots.txt argument, here with
   one more reason per file: `Site-URL`/`Policy-URL` must be `Http_Base_Url`
   (dev serves `gsredanupdate.buysse.io`, production `www.gsredan.be`), the
   contact/social lines must follow the settings the club edits, and the
   rallye presence must follow `rally_enabled`. A committed
   `app/front/media/doc/<name>.txt` would be found by the detector **before**
   the event and win; the framework leaves that door open deliberately, so
   none of the four names (robots, ai, llms, humans) may ever be committed
   there.
3. **The headers are the robots.txt ones** (`text/plain; charset=utf-8`,
   `Cache-Control: no-store`), factored into one `serve_txt()` helper in the
   event — a generated document must never be cached against the session
   cookie PHP attaches to the response.

The three builders are pure string builders over `Setting::get_by_name()`,
`Http_Base_Url`, `Seo_Sitemap::get_pages()` and `Date_Label`; they were
checked with a stub harness (both rally variants) since the repo has no test
path yet (spec 06) and no runnable DB in the work environment.

## Keyword pass: spéléo + Belgium (2026-12-04)

**Goal (owner request):** searches and AI questions around *speleo / spéléo*
must land on GS Redan more easily, and "Belgium" had to appear in the
high-signal places. The club's French name already carries the word
(*Groupe Spéléo du Redan*) but the machine-read head elements did not use
the *searched* forms, and no title carried the country.

What changed, by surface:

- **Titles** (msgids renamed, so EN base + og/twitter follow): home
  `GS Redan, caving club in Brussels, training under the Basilica` →
  `GS Redan, caving club in Brussels, Belgium`; about
  `About us: GS Redan, caving in Brussels` → `… caving in Brussels,
  Belgium`. Per-language msgstr carry the native search token: FR
  `club de spéléo à Bruxelles, Belgique` (the exact short form *spéléo*,
  not *spéléologie*), NL `speleoclub in Brussel, België`. The dropped
  "training under the Basilica" phrase survives in the meta description,
  the hero tagline and the body copy, so no brand meaning is lost from
  the page.
- **Hero sticker**: `Caving club · Brussels` → `Caving club · Brussels,
  Belgium` (FR `Club de spéléo · Bruxelles, Belgique`, NL `Speleoclub ·
  Brussel, België`) — the one keyword-bearing element in the H1's
  neighbourhood, now with the country visible above the fold.
- **Meta descriptions** (msgids + FR msgstr): EN msgid became `… largest
  caving (spéléo) clubs: …` (both the og/`Join us!` variant and the
  JSON-LD one), so the EN page itself carries the token Belgian EN
  searchers actually type; FR msgstr `spéléologie` → `spéléo` and
  `grands` → `plus grands` (matching the English claim "largest").
  NL msgstr already said `speleoclubs van België` — untouched.
- **JSON-LD (index.twig)**: `alternateName` became an array (`GS Redan`,
  `club de spéléo à Bruxelles`, `speleoclub in Brussel`,
  `caving club in Brussels`) and a `keywords` property was added with
  every variant: `spéléo, spéléologie, speleo, speleology, caving,
  speleologie, speleoclub, club de spéléo, spéléo Bruxelles, spéléo
  Belgique, speleoclub België, caving Belgium, spéléo Brussel` — the
  ASCII `speleo` form is included on purpose (accent-insensitive
  matching is not guaranteed for every engine). The `name`
  (`Groupe Spéléo du Redan`) and `sport: Speleology` were already there.
- **ai.txt** (`Seo_Ai`): `Description:` gained the parenthetical
  `caving (spéléo) clubs` — the one line an AI indexer reads as the
  site's identity.
- **llms.txt** (`Seo_Llm`): a terminology sentence after the intro
  quote: *Caving is also known as spéléo or spéléologie (French),
  speleologie (Dutch) and speleology (English): GS Redan is a club de
  spéléo / speleoclub in Brussels, Belgium.* This is what lets an
  assistant match a "spéléo België / spéléo Belgique" question to the
  club without guessing synonyms.

Deliberately **not** done: no keyword stuffing into visible prose (the
body paragraphs keep *spéléologie* / *speleoclub* — natural variety is
stronger than repetition), no `<meta name="keywords">` (ignored by
Google since 2009), no change to the sitemap/robots (already correct),
and no new msgid than the five renamed. Procedure identical to the
2026-10-20/21 passes: rename the msgid line in place in all three
`.po` files so the msgstr stays attached, `msgfmt --check` passes
(431/431 translated in fr/nl, 0 in en, no duplicates), and
`tmp/twig/` + `tmp/languages/` were cleared (network-mount mtime caveat).

Off-site follow-ups the club still owns (not code): keep the Google
Business Profile listing in sync, and get club-directory / federation
(UBS, VVS, CAB) pages to link to gsredan.be with *club de spéléo* /
*speleoclub* anchor text — for a niche term like *spéléo Bruxelles*,
those links move ranking more than any on-page tweak.

## SERP study and the spéléologie pass (2026-12-04)

**Owner request:** be findable for *speleologie* as well; check Google
and Bing results for the term and copy what the outranking sites do.

**Findings (live SERPs for "spéléologie Belgique club", "spéléo
Bruxelles club", "speleoclub België Brussel", "gsredan.be"):**

- gsredan.be does **not appear** for any of the keyword queries. The
  only third-party presence found is the UBS news post about the
  Koekelberg openings (speleoubs.be) and the UBS directory itself:
  the club profile exists (*Groupe Spéléo du Redan (124), Parvis de la
  basilique, 1083 Bruxelles*) and the **Lieux de pratique** page lists
  *Basilique de Koekelberg — Contact : Groupe Spéléo du Redan*, so the
  venue→club entity link is already in place.
- What outranks us and why:
  1. **Federation/directory hubs** — speleoubs.be (club profiles with
     disciplines, history, addresses), sport.brussels (the Brussels
     sports directory: a *Caving* discipline page + per-club pages),
     speleovvs.be (NL), cwepss.org's partner list. These are the pages
     Google prefers for the city/country terms — **GS Redan is missing
     from sport.brussels entirely** (its Basilica facility IS listed;
     Equipe Spéléo de Bruxelles and three other clubs are listed as
     clubs) and from cwepss's club links (that page explicitly invites
     clubs to mail their URL).
  2. **Topical prose depth** — gsc-asbl.be ranks with a dedicated
     *Connaître la spéléologie* explainer (what it is, sport vs
     science, cave geography of Belgium); stalacs.be and spekul.be
     carry decade-spanning history/activity pages. The word
     *spéléologie* sits in their headings and body copy by the
     paragraph; on gsredan.be it appeared almost only inside the club's
     name.
  3. **The definitional long tail** — "qu'est-ce que la spéléologie",
     "où faire de la spéléo en Belgique" are answered by the
     outranking pages, not by us.
- Google's index still carries the pre-2026-12-04 strings (homepage
  cache dated 2012), so the keyword pass above will not show in SERPs
  until reindexed (Search Console: request indexing of `/`, `/fr`,
  `/nl`, `/en` and `/about` after deploy).

**What was done in code in response:**

- **Two new FAQ items** on `/about` (reordered: definitional first, ids
  renumbered faq1…faq6 — nothing links to the old #faq3/#faq5 anchors,
  grep-verified): *What is caving (spéléologie)?* — definition with the
  full term family (spéléologie / speleologie / speleology), sport +
  science framing, the hall as where it is taught — and *Where can you
  go caving in Belgium?* — the Ardennes' limestone band from Couvin to
  Liège, the classics named (Han-sur-Lesse, Hotton, Remouchamps), the
  Basilica hall for year-round rope training, other clubs' quarries
  and forts (Barchon, Farciennes). Facts cross-checked against
  gsc-asbl.be's explainer and the UBS lieux-de-pratique list. The four
  existing questions kept their copy; only faq4/faq6 got renumbered.

- **FAQPage JSON-LD** added to `about.twig`'s `page_head`, mirroring
  every visible Q&A through the same `{% trans %}` strings (one catalog
  entry per text, language follows the page render — the same pattern
  as the homepage JSON-LD). No straight quotes inside the strings, so
  Twig's html escaping cannot break the JSON (the ’ it leaves alone).
- **po**: four new msgids appended to all three catalogs by hand
  (fr/nl written, en empty); `msgfmt --check` passes 435/435/0. No
  `i18n:generate` run, so no blanking risk; `tmp/twig` +
  `tmp/languages` cleared.
- **Owner feedback, same day (2026-12-04):** the two new answers were
  reworded. The definition now leads with the sport ("above all a
  sport: moving through caves and potholes with ropes, technique and
  teamwork, helmet on… then take it to the real caves of the
  Ardennes")
  instead of the sport-science duality, and the Belgium answer names
  the club's actual sportive classics — **Chawresse, Trou d’Haquin,
  Trou de l’Église** (plus Han-sur-Lesse, Remouchamps kept) instead of
  the former Hotton-led list. Both msgids renamed by hand in the three
  catalogs (msgstr attached, fr/nl re-voiced); `msgfmt --check` still
  435/435/0; caches cleared again.
- **Owner refinement, same day:** the definition now mirrors the
  owner's own phrasing: "Caving … the way we practice it, is above all
  a sport, with a bit of science and geology on the side". Same rename
  procedure (msgid in place, all three catalogs), checks unchanged.
- **Same day, follow-up:** "Wallonia" replaced by "the Ardennes" in
  both FAQ answers (EN msgid renamed in the three catalogs, fr
  "dans les Ardennes" / "des Ardennes", nl "de Ardennen"), and the
  spec quotes above amended to the final wording. No Wallonia
  reference is left in the two answers (grep-verified).
- **Same day, fluency pass (owner: "reformat the FAQ with more fluent
  text"):** four answers re-voiced — the definition now opens with
  "The way we practice it, caving … is above all a sport: ropes,
  technique and teamwork … with a bit of science and geology along
  the way" (the term-family parenthetical stays for the keyword
  value); "try caving" adds that odd Mondays are open too but
  self-led; SRT says "moving up and down" instead of "moving along";
  and the Belgium answer dropped Han-sur-Lesse and Remouchamps
  (owner call) and folds the classics into a sentence ("Chawresse,
  Trou d'Haquin and Trou de l'Église are our classics") instead of a
  colon list. The beginners and Rally answers were already fluent and
  stayed. Same rename procedure, checks unchanged (435/435/0),
  caches cleared.
- **Same day, tone pass (owner: "make the FAQ more Flemish, and less
  cringe in all languages"):** three msgids reworded — the definition
  lost the dictionary-style gloss ("in French … in Dutch … in
  English") for a bare "(spéléologie, speleologie, speleology)" and
  the helmet clause; SRT's "the core of our trainings" became "the
  core of our training, especially for young cavers"; the Rally
  answer dropped the "Honestly:" tic for "…is not something you see
  every day". The NL answers were re-voiced Flemish: "om door grotten
  en schachten te geraken", "en daarna gaan we samen de echte
  grotten van de Ardennen in", "kom gerust eens langs op een
  dinsdagavond", "dan train je op eigen houtje", "2.000 meter touw op
  een basiliek maak je niet vaak mee". FR kept its existing voice
  (only the three reworded answers changed). One script bug during
  the rename wrote three bare fr msgstr lines without the
  `msgstr "` wrapper (caught by `msgfmt --check`, repaired the same
  session; final state passes 435/435/0).

**2026-12-04, whole-site fluency pass (owner: "improve fluency, make
the Dutch fluent Flemish, only touch the po files").** 35 msgstr
re-voiced by hand (13 fr, 22 nl), **no msgid changed** — the EN
source strings and every template stay untouched, so the next
`i18n:generate` run cannot blank anything. Both catalogs still pass
`msgfmt --check` 435/435/0; `tmp/twig` + `tmp/languages` cleared.

- **FR (13):** grammar and calques fixed — the openings warning lost
  its dangling "nous garantissant une assurance" ("c'est elle qui
  garantit votre assurance"); the footer tagline lost its double
  "situé" ("Club de spéléologie à Bruxelles, avec un local
  d'entraînement sous la Basilique"); "l'un des grands clubs" →
  "l'un des plus grands" (both body paragraphs, matching the meta
  descriptions and the EN claim); the youth paragraphs drop their
  "jeunes… Les jeunes" echo ("Ceux qui maîtrisent…"); the 500 page
  reads "le serveur a eu un pépin"; "Toggle navigation" (aria) is
  "Ouvrir ou fermer la navigation", not the calque "Basculer";
  "décompte jusqu'à cette date et heure"; the admin hints lost their
  telegraphic style ("Sert aussi de login…", "…pour envoyer un lien
  par mail", "Vous vous bloqueriez vous-même l'accès à l'admin").
  The deliberate *rope* borrowing in the rally text stays (2026-10-20
  decision) — only the sentence around it was smoothed.
- **NL (22):** Netherlands forms → Flemish ("Je kunt" → "Je kan",
  "Alleen raadplegen" → "Enkel raadplegen", "staat uit" → "staat af",
  "Ga met je muis over" → "Houd je muis boven"); calques re-voiced
  ("op de loop gegaan" → "er vandoor gegaan", "te goeder trouw
  gegeven" → "zo goed mogelijk meegegeven", "Hou je vast" → "Hou je
  maar vast", "we beloven het" → "echt waar", "Er is nog tijd" →
  "Geen nood"); natural collocations restored ("een kijkje komen
  nemen" twice, "kom gerust een keertje meedoen", "voor je omhoog
  gaat", "op eigen houtje" — making the odd-Monday wording
  consistent with the FAQ). Deliberately left: the established
  borrowings (save the date, login, mail, footer, masthead, ICS,
  CalDAV — the 2026-10-20 rule), the "Home" nav label (consistent
  with the navbar's own design), proper-noun strings, and
  button/label strings that were already idiomatic.

## Self-referencing canonicals and og:url (2026-12-07)

**Found while answering "is the trailing slash in the canonical an
issue?" — three findings, one real bug.** The four public templates
hardcoded one unprefixed canonical/og:url each (`/`, `/about/`,
`/rallye/`, `/legal/`). Consequences:

1. The root slash on the homepage canonical is correct and stays
   (the root's canonical form is conventionally `…/`).
2. Subpage slash: the canonicals said `/about/` while the sitemap
   publishes `/about` (`Seo_Sitemap::get_page_url()` rtrims it) and
   handler.php normalizes both in place, so both serve 200. Minor
   inconsistency, now aligned (subpages canonicalize without the
   slash, the root keeps its — exactly Seo_Sitemap's URL shapes).
3. The real bug: the hardcoded unprefixed canonical was emitted by
   **every language variant** — `/fr/about`, `/nl/about`, `/en/about`
   and `/about` all claimed to be duplicates of the unprefixed page.
   That contradicts the sitemap, which publishes those URLs as
   distinct language variants tied together with hreflang (Google:
   a conflicting canonical usually wins over hreflang and the
   alternates get dropped). Net risk: the NL/EN pages never get
   indexed as separate documents, silently nullifying the NL/EN
   title/keyword work of 2026-12-04.

**Decision — canonical (and og:url) are now self-referencing per
request:**

- Every page template sets `canonical_page` at its top level (its
  path with no slashes; `''` on the homepage): index `''`, about
  `about`, rallye `rallye`, legal `legal`. Twig executes top-level
  `set` in an extending template before the parent's blocks run, so
  the value reaches `page_head`.
- The layout computes `canonical_url` right before
  `{% block page_head %}` from `REQUEST_URI` (query string split
  off, like the existing `request_segments` code): the first segment
  is a language prefix iff it is in the `languages` list, and the
  result is `https://www.gsredan.be/` + [`prefix/`] + [page] — with
  the two root forms special-cased by construction (unprefixed home
  → `https://www.gsredan.be/`, prefixed home → `…/fr` etc.).
  `og:url` prints the same value; `canonical_url` is also what keeps
  og:url and canonical from ever drifting apart.
- The unprefixed page canonicalizes to itself (crawler sees the
  default session language, French — the sitemap's x-default target),
  prefixed pages canonicalize to themselves: every sitemap URL now
  has its own canonical, so hreflang is no longer contradicted.
- `languages` is guarded with `is defined` (the error pages render
  this head and their handler assigns no language list — without the
  guard every 404 would fatal), and `canonical_page` is checked with
  `is defined` (error templates set none) — consistent with the
  codebase's defensive reads.
- Verified with a standalone Twig harness (`/tmp/opencode/
  twig_canonical_test.php` — ArrayLoader + stub trans tag/filter,
  no database): eight URL shapes (`/`, `/fr`, `/nl/`, `/about/`,
  `/nl/about`, `/en/about?page=2` — query correctly ignored —
  `/fr/rallye/`, `/legal`) all produce the intended canonical and
  og:url, and error404.twig renders with zero canonical tags and no
  exception. The harness stubs `{% trans %}` and `|trans`, which is
  why it can run without the skeleton i18n extension.

Deliberately unchanged: the hardcoded absolute base
(`https://www.gsredan.be`) in the head bits (the templates' existing
pattern, and production is the only host crawlers see), the JSON-LD
`url` (it identifies the organisation's homepage, not the page), and
the sitemap (it was already correct — the tags moved to it, not the
reverse). tmp caches cleared after deploy.

**Deliberately not done:** no new page clone of gsc's explainer (the
FAQ covers the definitional queries without a thin page), no keyword
insertion into the creative H2s (brand voice stays), no H1 change (the
hero h1 "GS Redan" + sticker + tagline already read as a keyword unit;
breaking the design's typographic h1 for SEO copy was declined).

**The off-site to-do list that follows from the SERP study (owner, in
order of expected impact):**

1. **sport.brussels club listing** — the highest-value gap: the
   directory ranks for the exact Brussels queries, lists caving as a
   discipline, and already lists our venue. Register via the
   "Management tool" on sport.brussels.
2. **UBS profile completeness** — verify the club-124 profile on
   speleoubs.be carries the gsredan.be URL and the rally/training info
   (some club profiles link Site web + Facebook).
3. **CWEPSS partner list** — mail them the URL (their page invites it).
4. **Search Console re-indexing** after deploy (see above).
5. Optional: a Wikidata item for the club (ASBL number 0474.156.883)
   feeds knowledge panels and AI grounding.

## Rendering flow

**Superseded 2026-10-19:** the public pages render straight from templates —
no DB reads. `App\Front\Module\Index::display()` (and the About/Rallye/Legal
modules) only set `$this->template`; the strings are trans-tagged in the
templates and served from the po catalogs. The flow below describes the
blocks-based homepage this replaced.

`App\Front\Module\Index` (public, `login_required = false`):

1. Load `\Block::get_visible_ordered()`.
2. For each block get the `Block_Translation` for `$_SESSION['language']`,
   falling back to FR when missing.
3. `Template::get()` and assign `blocks` (with translations) + `settings`.
4. `index.twig` loops and includes `_block/{type}.twig`; a hidden block would
   never be in the list, and `display/edit` URLs must not leak content.

## Blocks and placeholders

Block bodies come from the DB (seeded from `../redan` HTML), but dynamic values
are **not** part of the seeded HTML — the template partials render them from
`Setting`:

- mailto links → `settings.contact_email`
- addresses + maps links → `settings.address_*_…`
- social links → `settings.social_*`
- footer company number → `settings.footer_company_number`
- year placeholders `.current-year` → Twig `now`, trans-tagged footer label.

When extracting the seed content from the three HTML files, strip those links
from the HTML so the admin setting takes over. Everything else (formulas,
styling classes like `accent-strong`, `rallye-badge`) stays inside `body` HTML.

## Menu

**Superseded 2026-10-19:** the navbar is part of `layout.public.twig` with
the static design's four links (Accueil, Le club, Rallye 2027, Contact) —
not built from block anchors any more. `nav_items` is gone. The
drag & drop ordering below only affects the admin's own blocks screen.

The navbar (`layout.public.twig`) shows one `<li>` per visible block whose
`anchor` is non-empty **and** whose translated `title` is non-empty, ordered by
`sort_order` — drag & drop in the admin automatically changes both page order
and menu order. The language-selector dropdown (FR/NL/EN) stays part of the
layout, not a block.

**Decision (deviation from the original text):** the menu condition is
`anchor AND title`, not anchor alone. The static `../redan` navbar omits "Le
Club" even though the club section has `id="about"`, because its label is empty
in the source. Requiring a non-empty title reproduces that: `club` keeps
`anchor='about'` (the `#about` deep link still works) but has an empty `title`,
so it is not rendered in the menu. Only `rallye`, `salle`, `training` and
`contact` carry menu titles. Consequence: an admin can show/hide a menu entry
purely by setting or clearing the per-language title, without touching the
anchor. *(Deviation 2026-09-17: the contact card edit screen no longer has any
inputs, so its title/anchor can no longer be changed per-card — `contact` keeps
its seeded anchor and title, and its menu entry is switched with the visibility
toggle on the Cards list. See 03-admin.md.)*

`nav_items` is built in `app/front/event/Module.php::bootstrap()` (not in the
Index module) so the same menu is available on every public page, including the
404 page (`not_found()`), which does not run the normal bootstrap.

**Decision:** `not_found()` sets its status with `http_response_code(404)`, not
with `Skeleton\Core\Http\Status::code_404()`. The framework helper echoes the
status line into the response body in every variant; the non-exiting variant
only suppresses the `exit`, so `code_404('module', false)` prepended the literal
text `404 Not Found (module)` to the rendered `error404.twig`. The status line
never reached the user anyway (browsers show their own `Not Found` wording), so
nothing useful is lost by setting the code directly. Consequence: any future
error page that renders a template must do the same, and the `code_xxx()` helper
is only safe where the echoed body is actually wanted (the CalDAV endpoints in
`app/front/module/Caldav.php` deliberately follow the echo with their own
protocol body).

**Decision:** `not_found()` outputs the page with `Template::display()`, not
`Template::render()`. `render()` returns the rendered HTML as a string,
`display()` echoes it — that is the pair `Skeleton\Application\Web\Module::
handle_request()` uses for every normal page. Calling `render()` and dropping the
return value produced a `404` with `content-length: 0`: the status was right and
the template never reached the client. Consequence: `not_found()` is the only
place in the app that is not a `Module`, so it has no `$this->template` to hand
to `handle_request()` and must call `display()` itself. Any future event that
sends a page instead of protocol output follows the same rule.

## Public page: the descent ramp

Four decisions landed here on 2026-10-01, in order, and only the last is live.
They are recorded in sequence because the reasoning that killed the earlier ones
is the thing most likely to get them re-introduced.

1. **"Add the gradient from the error page to the blocks page … one single
   gradient for the whole page."** → `body.public-page` painted the error pages'
   pale limestone ramp, and the club band, contact band and footer were made
   light to match.
2. **"I want a gradient from very dark green almost black down to practically
   white, before the footer."** → darkened. First attempt anchored the descent to
   the club band only, which the user rejected: *the gradient should be over the
   whole page*.
3. **"This is too much — I want the page very light green after 40% of the page,
   and white by 80%."** → percentages: dark hold to 25%, pale at 40%, white at 80%.
4. **"The cutoff can be a lot more sudden, maybe 20% or 30% — I just want the
   initial full screen mostly dark."** → `100vh` hold, easing out over 35vh.
5. **"I don't like [that] — a hard cutoff on vh to the light colour is better?"**
   → the live shape: two stops at the same `100vh`, so the transition is a single
   pixel line.

**Why the eased version could not be rescued by tightening it.** Any gradient that
travels from `#0a1206` (L 0.005) to `#e7f1dc` (L 0.851) must pass through the mid
tones, and the mid point of those two is a desaturated grey-green — measured at
`#50594a` → `#737c6c` → `#969f8e` down the old band. That grey is the mud in the
screenshot: not rock, not daylight, and unmistakably a rendering artefact. Making
the run shorter does not help, it only concentrates the same grey into a narrower
stripe. Duplicating the stop at `100vh` removes it *by construction* — nothing
between the two stops is ever painted, so the grey cannot appear.

**Live: `body.public-page`**

```css
background-color: var(--redan-page);
background-image: linear-gradient(180deg,
	var(--redan-cave-deep) 0, var(--redan-cave-deep) 100vh,
	var(--redan-moss-pale) 100vh, var(--redan-page) 300vh);
```

Verified from rendered pixels at 1280×900: gutter is `#0a1206` at y=986 and
`#e8f1dd` at y=987 — a one-pixel edge, L 0.005 → 0.853. Sweeping every gutter
pixel from the top of the page to y=4300 finds **zero** in the muddy
L 0.05–0.45 range: all 170 mid-tone samples fall at y=64..402, inside the hero
photo. After the cut, the climb from moss-pale to page white is safe because both
are already light — interpolating between two pale colours only ever yields a pale
colour, however long the run.

**The cut cannot be trusted with text, so it isn't given any.** `100vh` moves with
the viewport; the club band's white text ends at a fixed pixel set by
admin-editable copy. Measured, that collides: at **390×667 the last paragraph line
hung 43px below the cut** — white text on `#e7f1dc`, invisible — and 1024×640
cleared by only 3px. No `vh` value fixes it. So `.about-section` now paints its
own `--redan-cave-deep` plate rather than borrowing the ramp:

```css
.about-section {
	background-color: var(--redan-cave-deep);
}
```

This is visually free. The ramp's first stop is that same colour and held dark
past the band at every size measured, so the band was already sitting on
cave-deep — it now guarantees it instead of hoping to. The hero's overlay also
sinks to `--redan-cave-deep` at its bottom stop, so pixel-sampling across y=565
gives `#0a1206` on both sides: photo, band and ramp meet with no seam. A
consequence worth knowing: the visible edge lands on the band's bottom (987)
rather than on the moving `100vh` line, because the band paints over it — which
is both sturdier and reads better, since the dark now ends exactly where the club
intro ends.

**The rule this settles**: text never rides on the raw ramp. The club band owns a
dark plate, `.featured-text` and the contact cards own white ones, and the
`bg-black` activity halves always did. What is left on the bare gradient is
padding, section margins and the gutters between cards — nowhere a glyph can go
wrong.

**The arithmetic that rules out the obvious alternative.** No single ink can read
at both ends of a full-height dark→white ramp: clearing the dark end needs
relative luminance ≥ 0.198, clearing the light end needs ≤ 0.169. The ranges do
not overlap. So text must not sit on the ramp — which is why `.featured-text`
now paints an opaque card:

```css
.projects-section .featured-text {
	background-color: var(--bs-white);
	border-radius: var(--bs-border-radius);
	box-shadow: var(--redan-shadow);
	padding: 2rem;
	flex: 1;
	display: flex;
	flex-direction: column;
	justify-content: center;
}
```

Applies to `activities_light` and `monday_openings` — the only cards whose text
had no surface of its own. Two details that are easy to get wrong and are covered
under "The card's specificity trap" below: the selector **must** carry the
`.projects-section` prefix, and the radius is `--bs-border-radius` (0.375rem, the
photo's) rather than `--redan-radius` (1rem).

The card is squared with its photo on two axes, and both are needed:

- `.projects-section .row:has(> div > .featured-text) { align-items: flex-start !important }` —
  the row's own `align-items-center` utility centres each column against the
  tallest, so a text-heavy card stuck out **83px above and 82px below** its photo.
  `!important` is required because the utility is itself `!important`.
- `.projects-section .row > div:has(> .featured-text) { align-self: stretch; display: flex }` —
  the column rises to the row's height, and `display: flex` is what makes the card
  actually fill it: flex items stretch on the cross axis by default, which in a
  row-direction container is vertical. `align-self: stretch` **alone does nothing
  visible** — the first version of this rule shipped exactly that mistake, and the
  card stayed 433px inside a 465px column.

Measured at 1280×900: both cards now have a **0px top delta**; the short-text card
(`#salle`) also has a 0px bottom delta, so it is an exact rectangle beside its
photo, and the long-text card (`#rallye`) runs 154px below the photo instead of
overflowing both ends. Text sits top-aligned inside the stretched card (insets
32px above, 64px below), which keeps copy level with the top of the photo rather
than floating in the middle of it.

**Widening the text column was measured and cannot deliver a straight line.** The
instinct is to give the text more width so it wraps less and fits the photo, but a
raster photo's height *is* its width divided by its aspect — moving columns from
photo to text shrinks the photo at the same time as the card grows. Sweeping the
live page (card height needed vs photo height):

| split (photo / text) | xl, 1280px | lg, 1100px |
|---|---|---|
| 8 / 4 (current) | 574 vs 464 | 726 vs 384 |
| 7 / 5 | 472 vs 406 | 573 vs 336 |
| 6 / 6 | 424 vs 348 | 471 vs 288 |

The card is too tall at every ratio, and at `lg` it is roughly 3× worse. The
overhang is a property of the Rally copy (~250 words), not of the grid. **The only
fixes that make both edges straight are shortening that body text, or stretching
the photo to the card's height with `object-fit: cover`** — which crops the dome
about 24%, and was declined. So the long card hangs below, which is what a text
column is supposed to do.

**Ink on the light end.** Body text is the vendored `--bs-body-color` (#212529,
14.46:1 on the page white) and needs nothing. Accent-coloured text, buttons and
rules were retargeted onto the lamp scale — see "The accent is the warm yellow of
a lamp", which supersedes the earlier green figures in this section.

**The hero joins the ramp without a seam.** All four authored `.masthead` overlay
rules now sink to `var(--redan-cave-deep)` instead of `#000` at their bottom
stop, so the photo's base and the ramp's first stop are the same colour.

### The accent is the warm yellow of a lamp

**Decision — 2026-10-01 ("I want the warm yellow of a lamp as accent color").**
The palette already shipped a lamp scale (`--redan-lamp-600/500/400/200`) the
theme had never used. The accent was retargeted onto it, split across two ends
because one yellow cannot do both jobs:

| token | value | white card | cave-deep | role |
|---|---|---|---|---|
| `--redan-accent` | #b45309 (lamp-600) | **5.02:1** | 3.79:1 | links, buttons, rules, icons, focus ring, `.error-code` |
| `--redan-accent-light` | #f0b429 (lamp-400) | 1.86:1 | **10.22:1** | glow on dark only: club `h2` fill, club-band links |
| `--redan-lamp-700` | #7c2d12 | 9.37:1 | 2.03:1 | hover/active, so the state moves against the rest colour |

The deep end carries text and is slightly *better* than what it replaced (the
green was 4.99:1 on white, the amber is 5.02:1). The bright end is 1.86:1 on
white, which is why one "lamp yellow" token was never an option. `--bs-primary`,
`--bs-primary-rgb`, `--bs-link-color` and `--bs-link-hover-color` are retargeted
in the same authored `:root`, because `.btn-primary` and every bare `<a>` read
those rather than `--redan-accent`.

**Four vendored rules had the green baked in** and would have lagged the retheme.
Re-declared in the authored part — line 13 is a hand-minified sheet shared with
the members and admin shells and is not edited by hand:

- `a:focus-visible { outline: 2px solid var(--redan-accent-light) }`. The swap
  moved that token from #9ab03e (2.43:1 on white) to #f0b429 (1.86:1), making an
  already-weak ring weaker. A focus indicator wants 3:1; on the deep amber it is
  5.02:1 on a white card and 3.60:1 on a black card half, so one value clears
  every surface a link can sit on. This is the one spot where the retheme fixed a
  pre-existing failure instead of creating one.
- The navbar-shrink active pill and the dropdown hover, literally
  `rgba(77,124,15,.12)`. Restated **inside the same `@media (min-width: 992px)`**
  the originals live in: hoisting them out would give the mobile navbar a pill it
  has never had — a layout change disguised as a colour one. The `.12` alpha is
  kept rather than borrowing the 7% `--redan-tint` used for static plates.
- `#mainNav.navbar-shrink .nav-link:active { color: #467370 }`, a teal leftover
  from the pre-theming sheet.
- `.contact-section .social a`, previously set to the green ink tokens: the 2rem
  card icons immediately above it read `--redan-accent` and had already gone
  amber, so leaving the socials green put two accent colours in one section.

`--redan-tint` moved with the accent to `rgba(180,83,9,.07)`; `.error-art` and
the social plates read it. Two `--redan-ink-*` tokens became unused and were
deleted rather than left as dead declarations.

### The card's specificity trap

`.featured-text` first got `padding: 2rem` from a bare single-class rule. That
**loses** to the vendored `@media (min-width: 992px) { .projects-section
.featured-text { padding: 0 0 0 2rem } }` — 0-2-0 against 0-1-0 — so the card
quietly kept zero top and bottom padding and text ran flush against the rounded
corner. Caught by measuring the inset of the card's first line from its own top
edge: it read `0`, then `32` once the selector became `.projects-section
.featured-text`. That inset is the check if the padding ever breaks again.

The card matches its photo deliberately: radius `6px` against the photo's `6px`
(`--bs-border-radius`, not the `--redan-radius` 1rem the site uses on `.card`
elements — two radii side by side read as a mistake, not a system), and the pair is
squared by the two rules documented above (`align-items: flex-start` on the row,
`align-self: stretch` + `display: flex` on the column). Measured at 1280×900: both
light cards have a **0px top delta**; the short-text card `#salle` is an exact
465/465 rectangle, and the long-text card `#rallye` runs 154px below its photo
instead of overflowing both ends as it did before. *(Amended 2026-10-02: the four
corners on the photo↔card seam are now squared at lg and up — see "junction
corners" in the decisions list; the match of radii applies to the outer corners
only.)*

### What the ramp did NOT touch

- **The footer is the user's own markup decision and stays untouched**:
  `bg-black text-white` in `_block/footer.twig`. Both are `!important`
  utilities, so the plate and the white ink come from the markup and no CSS rule
  overrides them. An earlier attempt to recolour the footer to cave-deep was a
  misreading of a request that was never made and was reverted; do not re-apply.
- **The error pages keep their pale `--redan-limestone` ramp.** They are one
  screen of light with no photo. They were briefly given the dark descent —
  another change nobody asked for — and reverted.
- **The activity cards keep their own `bg-black` / `bg-white` halves** and white
  `.project-text h3`: card content on a card background, which the page ramp
  never reaches.

**Latent, not fixed, not live:** `.projects-section .project-text h3` is
unconditionally `color: #fff`, and `activities_pair_light.twig` puts
`.project-text` inside a `bg-white` half — white heading on a white card. No
pair-light card exists on the live page (verified: zero `bg-white` in the
rendered HTML), so nothing is broken today, but it will show the moment one is
created.

**Unexercised risk:** `.announcement-section` has no background of its own, so
its admin HTML would sit directly on the ramp. Placed in the dark zone, its
near-black inherited text becomes unreadable. It is not currently on the
homepage. Give it an opaque surface like `.featured-text` before using it.

### Process traps worth keeping

**Cache-buster ordering.** `styles.css` was published at `?v=20261001n`, then
edited again in the same session; Chromium kept serving the cached `n` bytes, so
a correct fix looked broken — CDP's own matched-rules query reported the new
selector absent. **Bump the `?v=` after the final content change, not before.**

**A test can be silently wrong.** The first CDP contrast audit parsed the ramp
stops from `getComputedStyle(body).backgroundImage` with a regex written inside a
JS template literal. `\(` collapses to `(` there, the pattern never matched, and
the audit fell back to a hardcoded two-stop ramp — reporting a real failure
(1.37:1) that did not exist and, worse, passing everything else against a
background the page never paints. Every "0 failures" claim before that was
worthless. Fixed by using backslash-free patterns and making the audit **abort
rather than guess** when it cannot parse the ramp, and by having it print the
stops it parsed. Where possible the checks were then re-grounded in pixels:
screenshot the page, sample the left gutter, and confirm 40% renders #e7f1dc and
80% renders #f7f8f4.

### Verification

Current state, with the working audit (backslash-free parsing, aborts on failure,
reports its parsed stops) and pixel sampling:

- **0 WCAG AA failures** of 23 text elements on the homepage at 1280×900,
  1280×700, 1024×640, 1920×1080, 768×1024, 390×844, 390×667 and 320×568; **0 of
  7** on the error page at 1280×900 and 390×844. The short-viewport cases
  (1024×640, 390×667) are the ones the `100vh` cut used to fail before the club
  band owned its own plate.
- Gutter pixels confirm the hard cut: `#0a1206` (L 0.005) at y=986 → `#e8f1dd`
  (L 0.853) at y=987, and **zero** samples anywhere between the top of the page
  and y=4300 land in the muddy L 0.05–0.45 range. The hero→band join at y=565 is
  `#0a1206` on both sides, so photo, band and ramp meet without a seam.
- Club band white text on its own cave-deep plate: 19.06:1, independent of
  viewport height and of how long the admin's copy is.
- Error page: masthead still paints limestone, ASCII grid 0 glyphs misaligned,
  console art still fires, footer still pinned to the viewport bottom, no nav.
- Status codes unchanged: `/`, `/en`, `/fr`, `/nl`, `/login`, `/members`,
  `/sitemap.xml`, `/robots.txt` → 200, `/admin` → 302, missing paths → 404.




## Error pages: no photo, light background

**Superseded 2026-10-19 by the static-design port** — the error pages now
render the `error-hero` design of `../gsredanupdate/404.html` (dark brown
hero, `error-code` in lamp yellow, sticker, error-card, three buttons), with
no navbar and no footer, exactly like the source 404. The 403/500 keep the
same design with their own wording; like before, no code path renders them
yet. The pale limestone gradient, the ASCII art in `_default/error_art.twig`
and the solid-navbar forcing below are history (the art file is still there,
unused). `not_found()` itself is unchanged in what it does: status 404 via
`http_response_code`, language handling, and the `error_page` flag that now
suppresses navbar + footer in `layout.public.twig`.

*(Historical design notes, kept for the reasoning they contain:)*

**Decision:** the 404/403/500 pages show no cave photo *and* sit on a light
background — a pale limestone gradient (`#f7f8f4` → `#e6ecdc`), with dark ink.
*(Amended 2026-10-01: "the one light page on an otherwise dark site" was true
again by the end of the day — the homepage gained a dark→light descent ramp, but
the error pages deliberately **keep** their pale limestone and were never given
the descent. What is distinctive here now is the "no photo" half. See "Public
page: the descent ramp".)* The `.masthead` class
paints `var(--masthead-image-{small,medium,large}, <static caving banner>)` in
three breakpoint steps, so keeping the class alone would have put the club's own
hero shot behind a "your page is missing" message — a real advertising image
attached to a dead end. The templates therefore keep `masthead` for its
geometry (padding, `min-height`, vertical centring, the `id="main-content"`
skip-link target) and add `error-masthead`, which overrides `background-image`
*and* `background-color` (the latter matters: `.masthead` declares `background`
as a shorthand carrying `#000`, which a longhand override does not reset). Two
classes beat the single `.masthead` selector, so the override wins even though
those rules sit later in `styles.css`.

Ink follows the background: `.error-message` uses `--redan-cave-900` (15.6:1),
`.error-code` uses `--redan-accent` (4.7:1, and it is 8rem so it only needs
3:1), and the art is `--redan-cave-800` on a 6% accent tint (~10:1). The
templates lost their `text-white` on the message so the stylesheet owns the
colour instead of Bootstrap's `!important` utility fighting it.

**Decision:** the light page forces the navbar into its solid state. The navbar's
default is a transparent bar with *white* text, meant to sit on the dark
masthead photo, so on a pale page it would be white on near-white.
`scripts.js` only toggles `.navbar-shrink` on `scrollY`, so at the top of the
page it never applies. The fix is `body.error-page #mainNav` in CSS, pinned to
the look the navbar normally gets on scroll (translucent white plate, black
text). Adding `.navbar-shrink` to the markup was rejected: `scripts.js` strips
that class again on `DOMContentLoaded`, so it would have needed a guard in the
script as well. The link padding is pinned too, because `.navbar-shrink` changes
it and a mid-scroll reflow is exactly the jump to avoid.

`not_found()` therefore does *not* call `assign_masthead_image()`, and assigns a
single `error_page` flag instead. It drives both the hero suppression and the
`<body class="error-page">` in `layout.public.twig`. The flag also stops
`_default/hero_image.twig` from emitting its `<link rel="preload">` block: both
of its branches would otherwise fetch a banner the page never paints, so a 404
would still pay for three hero images. The og:image meta tag keeps its static
fallback, which is harmless — it is a link for a crawler to follow, not an image
the browser loads. The footer needs nothing: it carries `bg-black` on the element
itself, so it stays dark under a light page.

**Decision:** the fun element is ASCII art, in the shared partial
`_default/error_art.twig` — a cave passage with stalactites, a drip, a stick
figure standing in the water and a stalagmite, drawn by the user and pasted in
verbatim. One file for all three templates so the joke is identical everywhere,
and the status code is *not* baked into the art (it is shared with the 403 and
the 500), each template rendering its own as the bouncing `.error-code`. Cave
puns were the alternative; ASCII was chosen over an inline SVG cave illustration
because it needs no drawing skill and no extra request. The art is
`aria-hidden` — it is decoration, and the status plus the message carry the
meaning for a screen reader. Spaces only, never tabs: a tab renders at the
font's tab width rather than 8 and shears the walls apart.

The pasted drawing carries its own three-line commentary under a blank line
("NOTE: This is a cave. Yes, really."). It stays inside the `<pre>` rather than
becoming a wrapping paragraph, because the user composed it as one block and the
monospace is part of the joke — but see the width note below, because it is what
sets the font size. The block is **60 columns** at its widest (that last NOTE
line), not the 36 the stylesheet comment used to claim; the trailing whitespace
in the paste was stripped, which changes no glyph and only makes the next edit's
diff honest.

**Decision:** the same drawing is printed to the devtools console.
`scripts.js` — the one script the public layout loads — reads it back out of the
`.error-art` element with `textContent` rather than keeping a second copy of the
ASCII in the JS. One source of truth: change the drawing in the partial and the
console follows. That also means the console art cannot drift out of sync with
the page, which a duplicated string would. The guard is implicit — `.error-art`
only exists on the error pages, so nothing is logged elsewhere.

**Decision:** the footer sticks to the bottom of the viewport. `body.error-page`
becomes a flex column with `min-height: 100vh` so the masthead absorbs the
leftover height.

*(Amended 2026-10-01: this decision also gave `body.public-page` a
`background-color: #000` so leftover height read as black rather than white. That
black is gone: `body.public-page` now paints the descent ramp and its
`background-color` is `--redan-page`, a fallback for a browser that cannot paint
the image. The error pages are the exception — they keep the pale
`--redan-limestone`, so they never show a dark top. See "Public page: the descent
ramp".)*

The flex column is scoped to the error pages **on purpose**. `index.twig`'s
content block emits one `<section>` per card run as *siblings*, so making `body`
a flex container would turn them into flex items: the margin collapsing the
section spacing relies on would stop happening, and they would pick up the
default `flex-shrink`, which risks compressing homepage cards that were tuned by
eye. The homepage is far longer than any viewport so it never needed the sticky
footer. If a short public page ever does, wrap the content block in a single
element first, then widen the selector.

**Decision:** `.error-content { min-width: 0 }` on the error pages' content
wrapper, and a font-size ladder on `.error-art` rather than one fixed size.
Measured in headless Chromium: a flex item's automatic minimum size is its
min-content width, and `white-space: pre` makes that the width of the widest
line, so the item refused to shrink, the art's own `max-width: 100%` resolved
against the oversized item instead of against the space really available, and
**33px of the cave — the start of the ceiling and the "this guy" label — hung off
the left edge of a 390px screen with nothing clipping it.** The reset lets
`overflow-x: auto` on the art scroll the drawing instead of losing it.

The ladder is 0.55rem / 0.7rem / 0.8rem at 0 / 480px / 576px, sized so 60
columns plus padding fit the container. The measured character width of
`--bs-font-monospace` is ~0.636em, not the 0.6em assumed, so a 390px phone
still scrolls the art by ~12px at 0.55rem. That is deliberate: the alternative is
0.53rem to make it fit exactly, and legibility of the joke is worth more than
12px of scroll. If the NOTE ever moves out of the `<pre>` into a wrapping
paragraph, the widest line becomes the 51-column ceiling and every step can grow
by about a fifth.

The three error templates also lost a redundant nested `div`: the content sat in
three stacked flex wrappers where two do the same job, and flattening it means
one `min-width: 0` target instead of two.

**Decision:** `scripts.js` got a `?v=` cache-buster it never had
(`?v=20261001a`, in `layout.public.twig`). Every other public asset carries one
(`styles.css`, `lightbox.js`) — without it a browser holding a cached copy never
picks up the console art.

**Decision:** `.error-art { text-align: left }`. This is load-bearing, not
cosmetic, and it was a real bug rather than a missing nicety. The drawing is one
grid — every line's leading spaces place its glyphs at fixed columns — but
`.text-center` on the wrapper sets `text-align: center`, which **inherits into
the `<pre>` and centres each line independently**. Measured over CDP: the
ceiling landed 4.6 columns right of the floor, and the stick figure's head
(`O/`, 46 columns) sat 18 columns left of its own torso (`/|`, 9 columns). Every
line was individually correct in the HTML and the drawing was still torn apart.
After the fix all 19 non-empty lines share one left edge, and reconstructing the
art from the *measured* glyph positions reproduces the source exactly — 0 lines
with a glyph in the wrong column, at both 390px and 1280px. Centring the box is
the wrapper's job (`d-flex justify-content-center` plus the art's own
`margin: 0 auto`); the text inside must stay left.

**Decision:** the error pages have **no menu**. `layout.public.twig` skips the
whole `<nav>` when `error_page` is set. A 404 that offers the full navigation
reads as a working page, and every link on it is a second way to get it wrong.
The skip link stays — it is the one keyboard affordance that must still reach the
content, and the error masthead still carries `id="main-content"` for it.
Verified: 0 `nav-link` elements on the 404, 5 on the homepage, and no uncaught
JS exception either way (`scripts.js` already guards a missing `#mainNav`).

That removed the reason the `body.error-page #mainNav` block existed (pinning
the bar to its scrolled, solid state because the light page could not carry the
default white-on-photo bar), so **the whole block was deleted** rather than left
as dead CSS. `html { scroll-padding-top }` stays: it is a global anchor offset
for the pages that do have a fixed navbar, and an error page has no anchors.

It also left the masthead's navbar allowance behind. `.masthead` is
`padding: 7rem 0 5rem` below 992px and `height: calc(85vh - 12.5rem)` above it —
all of it reserved for the fixed bar. On a phone that became **112px of empty
gradient above the drawing**, so `.masthead.error-masthead` now overrides the
mobile padding to a symmetric `2rem` (measured: 32px of dead space, and the page
stopped scrolling — 918px → 900px, exactly the viewport). The desktop height is
deliberately untouched: at ≥992px the padding is already 0 and the height only
acts as the flex base that `flex-grow` expands to reach the footer, which still
lands exactly on the bottom edge at 1280×900.

`error403.twig` and `error500.twig` are styled identically but still **have no
code path that renders them** — nothing in the app raises a 403 or a 500 through
the web layer, so they remain templates only. All three are now proved to render
by driving them through Twig directly with stubbed globals, since the live site
can only ever show the 404.

**Known gap:** the 404 page honours the session language and `?language=xx`, but
not the *path* prefix (`/en/does-not-exist` renders in the session language).
`$language[en,fr,nl]` is only turned into `$_GET['language']` by a matching
route, and a missing page matches no route — `I18n::detect_language()` then sees
no prefix and falls back to the session. Fixing it means reading the first path
segment inside `not_found()`; not done, as the page is correct apart from the
wording.

## Anchors

`anchor` is the HTML id the section gets (`#rallye`, `#salle`, ...) and stays
unique. The admin can edit it; defaults match the current ids so existing
external links keep working.

## Language selection

- `$_SESSION['language']`, default `fr`.
- Language switcher posts `/lang/switch` with the requested language.
- Language persistence: session only (no cookie) — keep it simple.
- 2026-09-23: URLs are also dispatchable with a language prefix
  (`/fr/...`, `/nl/...`, `/en/...`); the prefix behaves like the
  `?language=xx` switch. Details in spec/05-i18n.md section 3.

## Preview

After the transplant the public site must visually match `../redan` 1:1 before
any admin work continues.

**2026-09-17 layout parity audit** (device: diff of rendered `/` against
https://redan.buysse.io/). Differences found and fixed:

- The site previously emitted **two** `projects-section` blocks (one for the
  activities cards, a second because `gallery` fell out of the wrap).
  Decision: all image-bearing card types share one wrapped section.
  **2026-09-17 cards rework:** `section_types` = `['activities_light',
  'activities_dark', 'activities_pair_light', 'activities_pair_dark',
  'gallery', 'monday_openings']`; `index.twig` opens/closes the
  `projects-section` around every consecutive run of these types.
- **2026-09-17 cards rework** — the original featured/project layouts are now
  separate card *types* (see [01](01-data-model.md)); the rendering notes
  below stay true per type:
  - `activities_light`: `row gx-0 mb-4 mb-lg-5 align-items-center` with
    `featured-text` (photo column + white text column as in rallye/salle);
  - `activities_dark`: the black `project` markup (`row gx-0
    justify-content-center`, img `col-lg-6`, black box `bg-black …project
    rounded-*` corners); the **parity** of the card within the consecutive
    dark run determines top vs bottom corners (`top-start/top-end` for the
    first, `bottom-start/bottom-end` for the second, matching
    training/youth). Parity is counted in the Index module.
  - the pair cards render as one `activities-pair` welded card (no wrapper
    rows outside it); both images (`file_id`, `file_id_2`) and both texts
    (pair marker) render top/bottom like ../redan training/youth.
  - `image_side` mirrors the photo column of light cards
    (`order-lg-first/last`); dark and pair corners are parity-driven.
- Gallery card: **no text rendered**, free amount of pictures (rows of
  three), click opens the lightbox (vanilla overlay, arrows wrap, Esc
  closes, full-quality copy served from `/picture?size=1600x1200`).

**Decision — 2026-09-23 ("make the image on the homepage a lightbox"):**
the lightbox lives in its own `app/front/media/javascript/lightbox.js`
(=`init_gallery_lightbox`, extracted from `base.js`) and is loaded with
`<script defer>` from `layout.public.twig` (`?v=20260923a`) and from the
admin preview iframe (`admin/block_preview.twig`), which renders the same
`_block/gallery.twig` fragment. The lightbox CSS (`styles.css`,
`.gallery-lightbox*`) and the anchor markup were already shipped, but the
init JS only ran in the admin/members shells — `base.js` is loaded by
`layout.base.twig`, `layout.members.twig` and `layout.login.twig` only, so
on the public site a picture click just navigated to the raw 1600×1200
image. **Discrepancy flagged:** the previous spec wording said the lightbox
lived in `base.js` while implying it worked publicly; it did not. Admin
pages still get no lightbox (they render the pictures as a drag table, not
lightbox anchors), and `base.js` lost the (now redundant) function.
- Card `<img>` tags carry the `width`/`height` attributes of the original
  picture (from the `picture` table) so no layout shift happens, and
  `loading="lazy"` everywhere except the first image-bearing card in the
  page flow (that one stays eager for LCP).
- **2026-09-23 — whitespace under the Monday openings card.** The
  projects-section separates cards with `.row + .row { margin-top: 11rem }`,
  but the `#salle` row is followed by the `activities-pair` wrapper (not a
  plain row), so the only gap below the openings card collapsed to its
  small `mb-4/mb-lg-5` margin. Fix in `styles.css`:
  `.projects-section #salle + .row, .projects-section #salle +
  .activities-pair { margin-top: 11rem; }` — the added margin-top merges
  with the card's own bottom margin (CSS collapse, no doubling), giving the
  salle card the same breathing room as its siblings. Selector stays tied
  to the `salle` anchor, like the existing `#rallye + .row` rule.
  Cache-buster: `styles.css` bumped `?v=20260917b` → `?v=20260923a`.
- **2026-09-28 — mobile corner classes (the `rounded-sm-*` rule).** The
  hand-minified Bootstrap in `styles.css` ships the directional corner
  utilities **gated behind `@media (min-width:992px)`**:
  `rounded-top-start/end` and `rounded-bottom-start/end` do nothing below
  992px. The only corner utilities active below 992px are `rounded-sm-top`
  (both top corners) and `rounded-sm-bottom` (both bottom corners) —
  despite the `sm` name they mean *below lg*. **Rule: every directional
  corner class on a card half must be paired with its `rounded-sm-*`
  companion**, exactly like `../redan/index.html` lines 202-225:
  photo 1 `rounded-top-end rounded-sm-top`, black box 1
  `rounded-top-start rounded-sm-bottom`, photo 2
  `rounded-bottom-start rounded-sm-top`, black box 2
  `rounded-bottom-end rounded-sm-bottom`. Above 992px the directional
  classes weld the two rows into one card (only the four outer corners
  rounded); below 992px the `rounded-sm-*` classes make each half a
  self-contained rounded card. `activities_pair_dark.twig` had lost three
  of the four companions and had `rounded-sm-top` on the wrong element
  (black box 2), so below 992px the card had square outer corners and a
  stray notch mid-card; fixed to match the reference.
- **Corollary — `overflow-hidden` and `shadow` are not in the stylesheet.**
  The `activities-pair` wrapper carries `rounded overflow-hidden shadow`,
  but neither utility existed in the minified `styles.css` at the time of the
  original note. As of **2026-10-01** the missing utility classes are added
  where needed (the text utilities and `object-fit-cover`, `bg-white`; the
  `d-block` case is handled on `.gallery-lightbox`). `overflow-hidden` and
  `shadow` are still not defined globally: Bootstrap 5 provides them, but this
  hand-minified sheet does not ship them. In practice the per-half corner
  classes do the visible cornering and the wrapper's background is absent, so
  clipping by `overflow-hidden` is not strictly needed for the current design;
  all visible cornering comes from the per-half classes above. Do not rely on
  the wrapper for corners.
- **2026-10-02 — junction corners on the light cards (photo + `.featured-text`).**
  The user asked for "these corners gone on home — when 2 cards touch each
  other": the `#salle`/`#rallye` photo and its white text card share both ends
  (the lg stretch rules above), so the four radii meeting on their seam let the
  page ramp show through as notches. Decision: pure CSS in the existing
  `@media (min-width: 992px)` geometry block — no template change — squaring
  only the junction corners (photo right + card left, or the mirror when
  `image_side == 'right'`) so the pair reads as one welded card and the two
  outer ends keep their 6px round. The seam side is read from the same
  `order-lg-last` / `order-lg-first` classes the template already emits for
  `image_side`, so a side flip in the admin needs no CSS change. The vendored
  `.rounded` on the photo is `!important`; the match uses `!important` longhands
  at the `:has()`-selector specificity the geometry block already uses. Below
  lg nothing is touched: the columns stack with the photo's `mb-3` gap, they
  never touch, and all corners round.
- **2026-09-17 follow-up ("layout is no longer the same"):** the first pair
  implementation added an outer `activities-pair` wrapper that changed the
  section structure. Root cause + rules (superseded by the cards rework
  above, kept for history):
  - the projects-section is assembled from single blocks (the pair grouping
    via `group_pair` and `render_items` was removed in the cards rework: a
    pair card is now ONE block and renders directly);
  - the **pair renders with no extra wrapper element**: like ../redan, the
    two rows weld visually through the corner classes only (top row =
    photo right with `rounded-top-end`, black box top-left; bottom row =
    photo left with `mt-4` scaling, black box bottom-right). The gap
    closing lives in the row classes (`mb-5 mb-lg-0` on the second);
  - `project_layout` cornering ignores `image_side` for the project rows:
    the parity decides sides (even = photo right, odd = photo left),
    matching the original markup exactly.
- The language switcher in the navbar was rebuilt to mirror ../redan 1:1
  (`<button id="language-selector" class="dropdown-toggle nav-link
  dropdown">` + `dropdown-menu` with `<a class="dropdown-item">` anchors
  and the mobile `<span><a class="" ...>` trio). Links use the
  `?language=xx` query string; `app/front/event/Module.php` consumes the
  GET parameter into `$_SESSION['language']` (both the regular bootstrap
  and `not_found()`).

## Favicons

- Every layout fragment ships the same set: `rel="icon" href="/favicon.ico"`,
  `rel="icon" type="image/jpeg" href="/favicon.jpg"`, and
  `rel="apple-touch-icon" href="/favicon.jpg"` (with `?v=` cache-bust, see
  below).
- The `favicon.ico` and `favicon.jpg` files live in `app/front/media/image/`
  and are served by `Media::detect()` at the root (`/favicon.ico`).
- Layouts included: `layout.public.twig`, `layout.base.twig` (admin),
  `layout.login.twig` and `layout.members.twig` (members gate + tabs).
- **2026-09-18: regenerated `favicon.ico`.** The old `.ico` was a single
  75x75, RGB-all-black frame (alpha-only silhouette) — invisible-ish on
  dark tabs and a non-standard size. Rebuilt from `favicon.jpg` (colour
  badge, white corners flood-filled transparent, square 148x148 canvas) as
  a 4-frame ICO (16/32/48/64). favicon.jpg itself unchanged. Favicon links
  carry `?v=20260918a` for cache busting; `Http\Handler` strips the query
  string (`parse_url`) before `Media::detect()`, so query-param URLs
  resolve fine. Browsers cache favicons aggressively — the `?v=` bump is
  what actually makes a changed icon show up.

## Image quality

**Root cause of "horrible quality":** `Picture::show()` re-encodes every
resized image with `Manipulation::output()`'s default `quality = -1`; for
webp that collapses to quality 9 (scratchy blocks), for png to compression 9.
Decision: the file-picture package is not modified; the `/picture` module
implements its own serving logic instead:

- If the resize target is **larger than** the original, stream the original
  file directly (no re-encode, no quality loss, no cache file).
- If the target is smaller, resize with `\Skeleton\File\Picture\Manipulation`
  and output explicit `quality = 85` in `image/webp` (or `image/jpeg` for
  non-webp sources), cached in `tmp/picture/<size>/<id>-<md5prefix8>`.
- Bad caches from the quality bug are wiped (`tmp/picture/*`) after the
  change so existing re-encodes are rebuilt.
- 2026-09-23: the cache key was `<id>` only. After the seed migration
  recreated the file rows (2026-09-18), an id got reused for a different
  image and `tmp/picture/160x160/8` still held the previous file's
  derivative, so the admin gallery table showed the wrong thumbnail while
  the homepage pictures looked fine (they use freshly generated sizes).
  Decision: the cached copy now includes an 8-char md5 prefix of the
  source, e.g. `160x160/8-a7c7205d` — a reused id can no longer serve a
  stale derivative, and a cache wipe is only needed for format changes.
  (The old-style files were wiped; the cache is disposable.)

## Theme (2026-10-01)

`styles.css` follows the shared caving palette documented in `00-overview.md`:
`--bs-primary`/`--redan-accent` `#6F8227` → `#4d7c0f`, `--bs-yellow` warmed to
`#f0b429`, `--bs-warning` to `#e0a32e`.

## Dark mode + theme toggle (2026-12-02)

The site now has a colour theme with three states — **auto** (follows the OS
`prefers-color-scheme`, live), light and dark — switchable from a floating
segmented control fixed bottom-right, on every page of every area (public,
admin, members, login). One mechanism for both design systems: the attribute
`data-bs-theme` on `<html>` (`light`/`dark`), which Bootstrap 5.3 (public
site, inlined) and Tabler 1.4 (admin chrome) both theme from natively.

- **Storage.** The choice lives in `localStorage` under `gsredan-theme`
  (`auto|light|dark`, default `auto`), shared across areas because public and
  admin are one origin. Storage access is try/caught (private mode falls back
  to auto for the page view).
- **No-FOUC.** A small inline script in every layout `<head>` reads the
  choice and sets `data-bs-theme` before first paint (layout.public,
  layout.base, layout.members, layout.login — same script, one comment).
- **The toggle** (`media/javascript/theme.js`, new, shared) is injected by
  the script rather than living in the layouts: it is useless without
  JavaScript anyway (no-JS visitors keep the auto theme), and one copy
  serves both design systems without a second stylesheet to keep in sync.
  Its styles are self-contained (brown pill, yellow active) and injected
  with the markup. Visible labels are server-translated: the extractor does
  not scan JS, so each layout renders them onto `<html>` as
  `data-theme-auto/-light/-dark/-title` attributes; theme.js reads them back
  (English fallbacks). The control is a `role="radiogroup"` of three
  buttons with `aria-pressed`/`aria-checked`. *Amended 2026-12-07: the
  always-visible bottom-right widget is gone — see the entry below.*
- **Public dark palette.** The design is token-driven, so dark is a token
  swap under `[data-bs-theme="dark"]` (section 15 of `media/css/styles.css`):
  `--cream` → warm dark `#1e1712`, `--paper` → `#2a211a`, `--ink` →
  `#f2e9dc`, `--brown` → light `#c9b8a6`, `--border-ink` → light border,
  shadows → black, plus `color-scheme: dark` and Bootstrap's body
  color/bg/link pinned to the tokens (Bootstrap's own dark greys would
  otherwise paint over the warm brown). Only "on light background" colours
  flip: yellow accents, brown text **on** yellow (chips, table headers,
  active pills) and the photo heroes stay as they are. `--cream` doubles as
  page background *and* light text on dark sections (hero, footer,
  error-hero, ghost buttons), so every text usage gets the light ink
  explicitly in dark mode. Two specificity traps were guarded with `:not()`:
  the solid-navbar link colour would have flattened the yellow
  hover/current states, and the mobile language pills' active state.
  `.mark`/`.stat-v` get dark text back on their yellow highlight band.
- **Pipeline caveat.** The dark rules exist twice: readable in
  `styles.css` (section 15) and minified-appended to the inline `<style>`
  in `layout.public.twig`, hand-written (the csso regeneration has not been
  run; the twig `{#` guard was checked). Both carry a keep-in-sync comment;
  the next regeneration must merge section 15 into the inline block and
  drop the appendix.
- **Tabler area dark** (`base.css` additions): Tabler themes natively, so
  only the colours hardcoded towards a light page needed dark overrides —
  the sticky members footer (was translucent white), fullcalendar grid
  borders/day numbers/weekend tint (amber today-highlight and the inline
  category chip colours already work on dark).
- **meta theme-color** follows the theme: `#FFC233` light / `#1E1712` dark,
  synced by theme.js on load and on every change.
- **Verification (headless Chromium, 2026-12-02):** fresh visit resolves
  auto → light with Auto pressed; a stored `dark` applies before paint with
  Dark pressed and the meta colour flipped; clicking Dark on a light page
  flips the attribute, pressed state and meta colour in place, and the next
  navigation re-applies dark from storage; the Tabler login renders the
  native dark chrome with French labels (Clair/Sombre); no console errors.
- **Second pass, same day (live pages driven over CDP, contrast probe on
  every text node):** the first token pass still left four unreadable
  groups, all "colour that assumes a light page": light ink on the yellow
  surfaces (dates card, `section-yellow`, rally `status-card`), light ink
  on the light-green camp panel, dark `sticker-cream` text on its own dark
  background, and the dark footer `:not(:hover)` override flattening the
  yellow "Members" button label. Fixes: yellow surfaces keep
  `--brown-dark` text (chips and warning boxes on them go back to the
  light ink, `fact-chip` included), `.camp-panel` text goes
  `--brown-dark`, `.sticker-cream` goes `--ink`, the footer link override
  is `:not(:hover):not(.btn-yellow)`, and `.mark`/`.stat-v` become full
  yellow chips in dark (the half-height band left the glyph tops and
  bottoms on the dark paper). After the pass, all twelve reachable pages
  (`/`, `/about/`, `/rallye/`, `/legal/` in FR/NL/EN, members gate,
  members calendar gate, login, 404, 500) probe **0 low-contrast text
  nodes**; full-page screenshots of the home, about and rally pages and a
  static admin-chrome replica confirm the layout holds. The Tabler
  `.page-header .page-title` keeps the dark brand green on light and gets
  the bright moss accent in dark (`base.css`). Cache-busters bumped again
  to `20261202b` (the `20261202a` assets had already been served as
  immutable).

**Theme switch relocated into the footers (2026-12-07).** The floating
segmented control fixed to the bottom-right of every page was too present:
the user asked for auto-only or a discreet changer, and chose the footer.
What changed:

- The dark theme itself, the storage, the no-FOUC head script, the live
  `prefers-color-scheme` following and the meta theme-color sync are all
  untouched; only the widget moved and shrank.
- theme.js no longer appends to `<body>` at a fixed position. It looks for
  a `<span data-theme-mount>` placeholder the layout renders inside its
  footer, and fills that. No placeholder (error pages, the pages that hide
  the public footer) means no control at all — the theme
  then simply stays on auto, which is the default anyway. Layouts decide
  where the switcher sits; theme.js only fills it.
  Amended the same day: the login layout got a footer too (see 03-admin.md),
  so its placeholder is filled as well — every Tabler area now shows the
  switcher in the footer.
- The control is icon-only and deliberately quiet: three small muted
  icons (sun / contrast circle / moon) that inherit the footer's colour
  and only vary opacity (0.4 idle → 1.0 active, 0.7 hover). The old
  self-contained brown-pill palette is gone; `color: inherit` makes it
  read as part of whichever design system renders the footer (Tabler
  chrome on admin/members, the dark public footer). The translated labels
  moved from visible text to `title`/`aria-label` tooltips, so the
  `data-theme-*` attributes and the four msgids stay in use.
- Placement per layout: admin (`layout.base`) and members
  (`layout.members`) get the placeholder as a `list-inline` item next to
  the copyright/language line of the footer bar; the public site gets it
  inline after "Dug, knotted and coded in Brussels." in the
  `.footer-legal` row. `d-print-none` on the Tabler footers keeps it out
  of print; nothing to do for the public footer (the legal row is already
  print-free).
- Cache-busters bumped to `20261207a` in all four layouts (the previous
  assets were already served as immutable).

Two notes for whoever re-tunes this next:

- **The green was duplicated in three forms.** Thirteen `#6f8227` literals plus
  two `rgba(111,130,39,.12)` tints (the same olive as `rgb()`, which a hex
  grep does not catch) plus the `--redan-accent` variable itself. All now read
  `var(--redan-accent)`. Change the variable, not the rules.
- **The `#mainNav` block is inside `@media (min-width: 992px)`.** Any check of
  the shrunk navbar has to run at desktop width or the rules are inert and the
  active-link colour reads as unset.

`--bs-link-hover-color` (`#50817e`) and `--bs-primary-rgb`
(`100, 161, 157`) were both teal leftovers, inconsistent with the green around
them — links went teal on hover. Corrected. `theme-color` moved from
`#000000` to cave green.

## Block items (2026-10-01)

The public index is assembled from `_block/*.twig` templates by `index.twig`:
`section_types` (`activities_light`, `activities_dark`, both `activities_pair_*`,
`gallery`, `monday_openings`) get wrapped in a shared
`<section class="projects-section bg-light">`; the rest render standalone.
Every block therefore reaches the theme either through that wrapper or through
its own section class (`masthead`, `about-section` for `club`, `contact-section`,
`announcement-section`, `footer`).

Checking every block template's classes against the vendored sheet turned up
classes the markup asks for that the minified Bootstrap does not contain — the
utility set was cut to what the old static site used, and the block templates
were written against the full framework. They were inert, not errors, so
nothing looked broken, just subtly wrong. Fixed in `styles.css` rather than in
the templates, so the markup keeps stating intent as plain Bootstrap classes:

| class | blocks | what it did before |
|---|---|---|
| `object-fit-cover` | both pair cards | halves are `w-100 h-100`, so the photo was **stretched** to row height, not cropped |
| `bg-white` | `activities_pair_light` | text halves inherited `bg-light`; the welded card had no white against the photos |
| `d-block` | `gallery` | anchor stayed `inline`, so `overflow: hidden` + `border-radius` on `.gallery-lightbox` clipped nothing and the hover zoom had no box to grow inside |
| `btn` / `btn-primary` / `btn-lg` | the three error pages | "Back to the homepage" rendered as a bare underlined green link — no background, no padding, inline |

`d-block` is handled on `.gallery-lightbox` itself rather than as a bare
`.d-block` utility: a global `display: block !important` would hit every
element that ever picks the class, which is wider than the one call site.

**`text-lg-left` / `text-lg-right` are deliberately left inert** (reverted
2026-10-01, at the user's request). The activity and openings templates carry
them, and they are absent from the minified sheet, so the text stays
`text-center` at every breakpoint — which is the design as it stands, matching
`../redan`. Adding the utilities at `@media (min-width: 992px)` was tried and
removed: it left/right-aligned every activity card against its photo from lg
up, which is a layout change beyond the scope of a colour theme. Do not
re-add without an explicit request.

Two contrast fixes on the blocks, both measured on the rendered page:

- **Footer links** (`_block/footer.twig`, `link-secondary text-white-50`) —
  neither utility exists, so they fell through to the global `a` rule and
  painted cave-500 on the black footer: **4.21:1, a fail**. Repointed at
  `moss-400`, **8.65:1**. The class names stay; the colour is set by
  `.footer-links a`. *(Superseded 2026-10-01, twice over: the footer was briefly
  made light, then the user put `bg-black text-white` back in the markup as a
  deliberate choice. Both classes are `!important` utilities, so the footer's
  plate and ink now come from the markup and **no colour rule for footer links
  survives in `styles.css`** — any such rule would lose to `text-white` and sit
  in the file doing nothing. See "Public page: the descent ramp".)*
- **Contact card muted text** — `.text-black-50` is `rgba(0,0,0,.5)` on a white
  card, which resolves to `#808080`: **3.12:1** for the small address and email
  text it is used for. Overridden to 70% body colour (`#646669`,
  **5.76:1**) on `.contact-section` only, `!important` because `.text-black-50`
  is itself `!important`.

The **announcement band** was the one block with no themed rule at all — a bare
light strip between the black masthead and the black club section, reading as an
unstyled gap. It now gets a green hairline top and bottom. Deliberately no
background of its own: the body is admin-editable HTML that may carry its own
styling.

Cache-buster: `styles.css` bumped `?v=20261001e` → `?v=20261001f` in
`layout.public.twig` and `admin/block_preview.twig`.

Cache-buster: `styles.css` bumped `?v=20261001f` → `?v=20261001g` in
`layout.public.twig` and `admin/block_preview.twig` for the error pages
(`.masthead.error-masthead`, `.error-art`). Both templates carry the value, so
the admin card preview stays in step with the public layout.

Cache-buster: `styles.css` bumped `?v=20261001g` → `?v=20261001h` for the light
error background and the `body.error-page #mainNav` overrides. `error-page` is
only ever set by `not_found()`, so no other page picks the rules up — verified
the homepage carries no `error-page` class and still emits its three hero
preloads.

Cache-buster: `styles.css` bumped `?v=20261001h` → `?v=20261001i` for the sticky
footer (`body.public-page` / `body.error-page`).

Cache-buster: `styles.css` bumped `?v=20261001i` → `?v=20261001j` for
`.error-content { min-width: 0 }` and the `.error-art` font ladder — the fix for
33px of the drawing hanging off the left edge of a phone screen.

Cache-buster: `styles.css` bumped `?v=20261001j` → `?v=20261001k` for
`.error-art { text-align: left }` — the fix for the drawing being torn apart by
inherited per-line centring.

Cache-buster: `styles.css` bumped `?v=20261001k` → `?v=20261001l` for dropping
the navbar allowance from `.masthead.error-masthead` on mobile.

Cache-buster: `scripts.js` got `?v=20261001a`, its first; see the error pages
section for why.

Cache-buster: `styles.css` `?v=20261001l` → `?v=20261001m` (masthead hero
variants), then `n` → `?v=20261001aa` across the public-page gradient work. The
letters are not each worth an entry — what matters is that **`n` through `z` were
all burned by one mistake**: the buster was moved *before* the last content edit
repeatedly, which is the ordering trap recorded under "Process traps worth
keeping". Live value at the end of this pass: `?v=20261001aa`, covering the
limestone ramp, the dark descent, its `vh` retiming, the hard cut at `100vh`, the
club band's own plate, the `.featured-text` card and its specificity fix, and the
lamp accent retarget.

## Block image resolution (2026-10-01)

The block card images now request `size=1600x1200` instead of `1200x900`
(8 call sites across `activities_dark` ×2, `activities_light`, both
`activities_pair_*` ×2 each, and `monday_openings`). No new resize
configuration was needed: `1600x1200` was already registered in
`lib/base/Bootstrap.php` and is also what the gallery lightbox asks for, so
the block cards share the existing `tmp/picture/1600x1200/` cache instead of
growing a new one.

The cap was chosen by measuring the rendered width of each slot against the
real `styles.css` at real viewport widths, not by guessing:

| block | column | ≥1400px | ≥1200px | 992–1199px | 2x DPR needs |
|---|---|---|---|---|---|
| `activities_light`, `monday_openings` | `col-xl-8 col-lg-7` | 816 | 696 | 504 | **1632** |
| `activities_dark`, both `activities_pair_*` | `col-lg-6` | 612 | 522 | 432 | **1224** |
| `gallery` thumbnail | `col-lg-4` | 392 | 332 | 272 | 784 |

`1200x900` fell short of 2x for both card shapes. The gallery thumbnail was
left at `800x600`, which already clears its 784px requirement — raising it
would have cost bytes for nothing. The pair cards need more than the table
suggests: they are `w-100 h-100 object-fit-cover`, so cropping means only part
of the source is shown and the effective source width needed is higher.

**This is a retina-only gain, and it is not free.** Measured on
`8-img_0261.jpg` (5472x3072) re-encoded at the module's own webp quality 85:
1200x674 is 211 KB, 1600x898 is 371 KB, so **+76% bytes for +33% linear
resolution**. At 1x DPR the old 1200px version already exceeded the widest
816px slot, so there the new size is pure waste.

**The real ceiling is the source file, not the request.** When the requested
size is at or above the original, `Picture::needs_resize()` returns false and
`Manipulation::calculate_size()` never upscales — the original is streamed
as-is. All five seeded block images are already at or below 1200px
(`rallye-main` 1200x800, `salle`/`rallye-1`/`rallye-2`/`rallye-3` 800x534,
`rally` 650x488, `tower` 800x613), so **the bump changes nothing visible for
them**. Only admin-uploaded originals (the 2500x1667 to 5760x3840 photos) gain
anything. Empirical confirmation: there is no `tmp/picture/1200x900/`
directory on disk even though eight templates request it — every block request
has been streaming the original. Sharper seeded images require replacing the
source files with the club's own originals; no code change can add pixels.

Not done, deliberately: `srcset` with 800/1200/1600 candidates and a
breakpoint `sizes` ladder per column shape would buy the same retina
sharpness without the 1x byte penalty, but it puts a long measured `sizes`
attribute in five templates to serve images that gain nothing either way while
the sources stay 800px. Reconsider once real photos are uploaded.

## Masthead hero resolution (2026-10-01)

The hero was the one image on the site that was upscaled by the browser on most
viewports, because its breakpoint ladder did not line up with the widths of the
variants it served. Fixed as described under "Masthead hero image" above: the
boundaries are now 640 / 1280 / 1920 (the variant widths) instead of 768 / 1920
(Bootstrap's), and a genuine `1920x960` step was added in between.

- `app/front/media/css/styles.css` — the four `.masthead` `background-image`
  steps and the comment above them.
- `lib/base/Bootstrap.php` — registered the `1920x960` resize configuration.
- `lib/component/Masthead/Image.php` — `SIZES` gained `'wide' => '1920x960'`;
  `large` is unchanged so `og:image` still points at `2560x1280`.
- `app/front/template/_default/hero_image.twig` — fourth preload
  (`caving-banner-wide.webp` / `masthead_image.wide`), the
  `--masthead-image-wide` custom property, and all four media queries turned
  into closed ranges.
- `app/front/media/image/caving-banner-wide.webp` — new static file, 1920x960
  webp q80, 167 KB, a real downscale of the 2560px master. It resolves with no
  manifest: `Http\Media::get_path()` builds the path from the application's
  `media_path` + `image/` and only checks the extension against a list that
  already includes `webp`.
- Cache-buster: `styles.css` bumped `?v=20261001l` → `?v=20261001m` in
  `layout.public.twig` and `admin/block_preview.twig`. The new image file has
  no version query — the other three banners have none either, and they are
  served with an ETag.

Verified with the real `styles.css` at 500/640/768/1024/1280/1366/1440/1512/
1536/1600/1700/1919/1920/2560px: every viewport now gets a variant at least as
wide as itself, against 1.07x–1.50x of upscaling before, and exactly one of the
four preload queries matches at every width.

## Mobile hero crop, about photo strip, yellow mobile menu (2026-10-21)

Three defects from a mobile pass on the skeleton port (the hero ladder and
photo strip described above under "Masthead hero resolution" belong to the
previous `gsredanupdate` iteration; the port moved the preloads into
`index.twig` and the ladder into `styles.css` `/* 5. Hero */`).

**Hero: dedicated portrait crop for phones.** Below 768px the hero used
`caving-banner-tiny.webp` (640x320, landscape) as a `background-size: cover`
fill for a ~390x750 CSS px portrait hero: ~2.2x upscale at 1x DPR, ~4.5x at
2x — visibly pixelated. No landscape variant can fix this: even `-mid`
(1280x640) would still upscale ~2.3x at 2x DPR because the hero is taller
than the source. Added `app/front/media/image/caving-banner-portrait.webp`
(720x1280 webp q82, ~102 KB), cropped from the 2560x1280 master at
`-crop 720x1280+840+0` — full height, centred on the dome (x≈1200). Worst
remaining case is ~1.2x at 2x DPR (source height 1280 vs ~1500 physical
pixels); acceptable. `caving-banner-tiny.webp` is now unreferenced but kept
on disk (deleting files needs a human call). The `<head>` preload in
`index.twig` for `(max-width: 767.98px)` was swapped to the same file so LCP
preload and CSS stay in sync.

**About photo strip: the sliver bug.** `.photo-strip img` set `width: 100%`
and `aspect-ratio: 4 / 3` but never `height`, so the HTML `height="534"`
attributes survived as presentational hints and fixed the height;
`aspect-ratio` only applies when a dimension is `auto`. Every strip image
rendered ~column-width x 534px — narrow portrait slivers showing mostly sky
(the `rally.webp` one was all sky). Second defect, pure layout: the columns
were `col-4` at every width, three ~110px-wide photos on a phone. Now
`col-12 col-md-4`: stacked full-width on phones, three-across from md up.

On desktop the sliver look turned out to be *wanted* — the tall
cover-cropped photos are the design, and the first fix (a blanket
`height: auto`) changed the md+ rendering to short 4:3 crops. Amended
after review: `height: auto` lives in a `@media (max-width: 767.98px)`
block only, so phones get the 4/3 crop while md+ keeps the original
attribute-fixed heights (534/488px) pixel-for-pixel. Any author `height`
beats the presentational hint, so the auto cannot be applied unscoped —
it would win on desktop too.

**Mobile menu: always a yellow panel.** The collapse panel had no
background of its own, so below lg the open menu drew its links straight
over the hero photo (and over the cream `navbar-solid` bar state on
about/legal). Under 991.98px the panel is now always a yellow card
(`--yellow`, ink border, hard shadow, rounded, margin-top) on every page
and scroll state. Link colours swap inside it: default brown-dark on
yellow; hover/focus a paper pill (the desktop hover is yellow text —
invisible on yellow); `aria-current` a brown-dark pill with yellow text;
the active language pill likewise brown-dark on yellow. Desktop (>=992px)
is untouched.

- `app/front/media/image/caving-banner-portrait.webp` — new static file,
  served from `media/image/` like the other banners, no manifest needed.
- `app/front/media/css/styles.css` — mobile-menu block (after the toggler
  rules), `.hero` phone image, `.photo-strip img` `height: auto`
  (phone breakpoint only).
- `app/front/template/index.twig` — phone preload → portrait file.
- `app/front/template/about.twig` — `col-4` → `col-12 col-md-4` x3.
- Cache-buster: `styles.css` `?v=20261020a` → `?v=20261021b` in
  `layout.public.twig` (the only stylesheet consumer).

## Hero ladder: the wide tier the port dropped (2026-12-02)

**2026-10-21 noted that the hero ladder and preloads "moved" from the
`gsredanupdate` iteration into this repo. The move was lossy: the ladder in
`styles.css` `/* 5. Hero */` came over as three tiers (portrait <768, mid
768–1919, full ≥1920) and lost the `1920x960` wide step that the 2026-10-01
"Masthead hero resolution" fix had added. The `caving-banner-wide.webp` file
was copied but nothing referenced it.** Consequence: every viewport from 1280
to 1919 px — 1366, 1440, 1512, 1536, 1600, 1700, i.e. most laptops — had the
1280x640 mid file stretched by `background-size: cover` by up to 1.5x, exactly
the defect the old iteration had fixed. The 2026-10-01 section above describes
the old iteration's `/picture`-based masthead (`Masthead_Image`, `hero_image.twig`),
which does not exist in this port; the ladder's real homes here are three:

1. `app/front/media/css/styles.css` — the authored ladder in `/* 5. Hero */`;
2. `app/front/template/_default/layout.public.twig` — the minified inline
   `<style>` twin of that ladder (the stylesheet is inlined, so every edit
   must be applied to both, by hand in the minified form);
3. `app/front/template/index.twig` — the `<link rel="preload">` set.

**The fix: boundaries now 768 / 1280 / 1920, each the width of the variant it
switches away from** (the same load-bearing rule as 2026-10-01, one tier
shifted because this port's first rung is the portrait crop, not `tiny`):
portrait 720x1280 (<768px), mid 1280x640 (768–1279.98px), wide 1920x960
(1280–1919.98px), full 2560x1280 (≥1920px). The mid and wide media queries are
closed ranges, and the mid *preload* — which was still the open-ended
`(min-width: 768px)` the spec warned about, downloading mid alongside full at
≥1920 — was closed with it. Exactly one tier's preload pair matches at every
width again, and only the supported type within it.

- `app/front/media/image/caving-banner-wide.avif` — new file, 1920x960, 74 KB,
  derived from the 2560px master (`magick caving-banner.webp -resize 1920x960
  -quality 45`, the banner quality the assets section above fixes); the wide
  webp (167 KB, q80) was already on disk from the old iteration.
- `styles.css` — wide tier inserted between mid and full; ladder comment
  rewritten to name all four tiers and the boundary rule.
- `layout.public.twig` — same insertion in the minified twin, csso spacing
  (`)and (`).
- `index.twig` — mid preloads closed to `1279.98px`, wide preloads added for
  `1280px–1919.98px` (avif + webp, `fetchpriority="high"` like the rest).
- No cache-buster: the stylesheet is inlined, so the template change itself
  busts the cache; the banner files are served with ETags and carry no `?v=`,
  like the other banners.
- Superseded same day: the DPR handling this bullet deferred is done — see
  "Hero retina pass" below.
- Verified by re-reading the ladder at 767/768/1279/1280/1919/1920: 767 →
  portrait, 768–1279 → mid, 1280–1919 → wide, ≥1920 → full; one preload pair
  per width.

### Hero retina pass (same day, 2026-12-02)

The deferred DPR work is now done — "the res should be increased for multiple
screen sizes". The 2560px master already contained every 2x rung the ladder
needed, so no new image files were required, only descriptors:

- **`image-set` resolution descriptors.** The mid and wide tiers gained
  `1x`/`2x` candidates: 768–1279.98px serves `mid` at 1x and `full` (2560x1280)
  at 2x — which covers a 2x screen up to exactly 1280 CSS px; 1280–1919.98px
  serves `wide` at 1x and `full` at 2x (1.0–1.5x soft upscale at device level,
  against 1.33–2x if wide had been reused). The `≥1920` and `<768` tiers keep
  a single file because `full` is already both their 1x and 2x (no 3840px
  source exists) and the portrait crop is height-capped by the master's 1280px
  either way. `image-set` picks the smallest candidate ≥ the device
  resolution, so DPR 1.25/1.5 Windows laptops also land on 2x — intended: a
  125%-scaled screen paints the hero at real density, at ~133 KB AVIF instead
  of ~35 KB.
- **Preloads follow the pick.** Each mid and wide preload pair was split by
  `(max-resolution: 1dppx)` (→ the 1x file) and `(min-resolution: 1.01dppx)`
  (→ the 2x file), so the browser preloads the file it will actually paint —
  the resolution-detection gap that made this combination "impossible" in the
  old iteration does not exist, standard `min/max-resolution` does the job.
  Portrait and `≥1920` preloads are DPR-unsplit, matching their single-file
  tiers. Twelve preload links in total; exactly one matches per (width, DPR,
  supported-type).
- **Files touched:** `styles.css` (descriptors + comment), the minified twin
  in `layout.public.twig` (csso-adjacent `1x`/`2x` after the `type()` string),
  `index.twig` (preload split + comment). No cache-buster needed: the
  stylesheet is inlined, the banner files are ETag-served without `?v=`.

### The rally banner gets the master it was missing (2026-12-02)

The rallye page hero (`.page-hero-photo`, rallye.twig only) served
`rallye-main.webp`/`.avif` — exactly **1200x800** — as a single file at every
viewport width, no ladder and no DPR handling. This is what "1200x800 being
shown" meant on the user's side. The blocker recorded earlier the same day —
no larger source anywhere — was lifted when the user supplied the original:
**`IMG_3708(1).jpg`, 5760x3840** (verified the same photo: downscaled to
1200x800 it matches the committed webp at RMSE 2.0%). It is committed as
`app/front/media/image/rallye-main.jpg`, following the `rally.jpg` /
`salle.jpg` / `tower.jpg` original-in-`media/image` precedent, so future
derivations do not depend on a Downloads folder.

**The ladder** (same shape as the home hero: boundaries at the width of the
variant they switch away from, `1x`/`2x` descriptors, one file painted per
width + DPR + type). All new files derived from the master, webp q80 / avif
q45, the banner quality the assets section fixes:

| tier | file | size | serves |
|---|---|---|---|
| phone | `rallye-main-portrait` | 720x1280 | <768px, 1x and 2x |
| base | `rallye-main` | 1200x800 | 768–1199.98px 1x |
| | `rallye-main-1600` | 1600x1067 | 1200–1599.98px 1x |
| | `rallye-main-1920` | 1920x1280 | 1600–1919.98px 1x |
| | `rallye-main-2400` | 2400x1600 | ≥1920px 1x |
| 2x rung | `rallye-main-3200` | 3199x2133 | 2x for every tier ≥768px |

`rallye-main-3200` covers 2x exactly up to a 1600px CSS viewport and caps at
1.2x beyond (a 3840px rung would cost ~4x the bytes for the last 20% of
sharpness; the caving ladder caps at its master the same way). The 3200 width
rounds to 3199 because 5760x3840 is exactly 3:2 and 2133x1.5 is not an
integer — the name is the class, not the exact pixel count.

- **Phone portrait crop.** The rallye hero is `min-height: 38rem` below
  576px (~390x608 CSS px), so no landscape rung is sharp there — the 3:2
  source tops out at 800px of height against a 1216px 2x hero. Same defect
  and same fix as the home hero's portrait: full-height crop centred on the
  dome, `-crop 2160x3840+648+0` → 720x1280 (dome centre ≈ x1728 of 5760;
  amend the offset by eye if a future re-crop wants it). One file covers 1x
  and 2x, so the phone tier carries no resolution descriptors, like the caving
  portrait tier. A transient 800x533 landscape phone rung was generated and
  then removed — unused files don't stay in the tree.
- **`styles.css` + minified twin.** `.page-hero-photo` gained the five-tier
  ladder; comment documents tiers, the 2x mapping and the crop geometry.
- **`rallye.twig` preloads.** The two unconditional links became eighteen:
  portrait pair for <768px, then per-tier pairs split by
  `(max-resolution: 1dppx)` / `(min-resolution: 1.01dppx)`, boundaries
  768/1200/1600/1920, mirroring the CSS exactly. The comment says so and names
  the boundaries, so CSS and preloads are edited together.
- **`og:image` and JSON-LD stay at `rallye-main.webp` (1200x800).** Crawlers
  do not need LCP-grade resolution, the URL is already registered in shares,
  and the in-page gallery `<picture>` reuses the same files unchanged — one
  URL, two consumers, as before.
- Derivation commands (from `rallye-main.jpg`, the 5760x3840 master):
  `magick rallye-main.jpg -resize WxH -quality 80 rallye-main-W.webp` and the
  same with `-quality 45` for the avif; portrait per the crop above.
- No cache-buster: inline stylesheet change busts itself; banner files are
  ETag-served without `?v=`.
