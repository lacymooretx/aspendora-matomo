# Claude Run Log

Low-level execution log. High-level phase status: `app-build-progress.md`.

## 2026-07-26 — Wave 5: Identity + GHL sync

**Goal:** deterministic visitor identification + GoHighLevel enrichment/push-back.

- [x] **Recon** — Read repo (hub.php, bundle.js, AspendoraSearchKeywords as the
  plugin template), GHL API docs at `~/code/apis/highlevel-api/endpoints.md`
  (base `https://services.leadconnectorhq.com`, `Version: 2021-07-28` header,
  PIT auth; upsert/get/add-tags documented, search body NOT documented → used
  upsert as lookup).
- [x] **Plugin** — Created `plugins/AspendoraIdentity/`:
  - `plugin.json`, `AspendoraIdentity.php` (install: `aspendora_identity` table,
    PK (idsite, user_id); env helpers for hot-page regexp + hot-score threshold)
  - `GhlClient.php` (curl, no SDK; upsertContactByEmail / getContact / addTags)
  - `Sync.php` (aggregate log_visit by user_id over 365d → upsert identities;
    flag high-intent via log_link_visit_action REGEXP over 30d; score 0–100;
    enrich ≤100 identities/run against GHL, re-check weekly; push
    `website-hot-lead` tag once per identity at score ≥ threshold)
  - `Tasks.php` (hourly), `Commands/SyncIdentities.php`
    (`aspendora-identity:sync`), `API.php` + `Reports/GetKnownVisitors.php`
    (Known Visitors under Visitors menu), `lang/en.json`
- [x] **bundle.js** — Added identity section: `asp_c` URL param → `ghl:<id>`,
  localStorage `asp_uid` persistence, email capture on any form submit
  (capture-phase listener, first valid email input), `setUserId` + single
  `ping` when identity newly learned. Wired into `init()`.
- [x] **Docs** — `docs/secrets-required.md` (GHL PIT token + location id, GSC,
  REC key), `docs/app-build-progress.md` (waves 1–5 + deploy steps).
- [x] **Verify** — `php -l` on all 7 plugin PHP files via `docker run php:8.2-cli`
  (no PHP on host): no syntax errors. `node --check bundle.js`: passes. Both
  JSON files parse. Self-review caught + fixed one bug: hourly re-aggregation
  overwrote GHL-enriched emails with NULL for `ghl:` identities
  (`email = COALESCE(VALUES(email), email)` in Sync.php).

**Next:** await user approval of Wave 5 (phase gate), then deploy steps in
app-build-progress.md; Wave 6 = reverse-IP company reports + alerts.

## 2026-07-26 — Wave 5 deploy (approved)

- [x] Committed Wave 5 (f587e1d), pushed to origin/aspendora.
- [x] Added `ASPENDORA_GHL_*` / `ASPENDORA_IDENTITY_*` env passthrough to
  `~/code/vultr-proxmox/services/aspendora-matomo/docker-compose.prod.yml`,
  scp'd to docker-apps.
- [x] Deployed per service README: rsync src → build `aspendora/matomo:local` →
  `up -d --force-recreate --renew-anon-volumes matomo-web`. Activated
  AspendoraIdentity.
- [x] **Bug found in prod:** first sync failed with mixed-collation error —
  MariaDB 11 creates Matomo tables as `utf8mb4_uca1400_ai_ci`; our table was
  `utf8mb4_general_ci` and the sync joins on user_id. Fix: install() now
  inherits log_visit's collation from information_schema; live table converted
  via `ALTER TABLE … CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_uca1400_ai_ci`.
- [x] **Verified end-to-end:** sync clean (only expected "GHL credentials not
  set" warning); identity table has 1 row (existing form-32 userId), score 20;
  `AspendoraIdentity.getKnownVisitors` API returns it over HTTPS.
- **User actions pending (not blocking):**
  1. Generate GHL Private Integration token (Settings → Integrations → Private
     Integrations, scopes contacts.readonly + contacts.write) and add
     `ASPENDORA_GHL_TOKEN` + `ASPENDORA_GHL_LOCATION_ID` to
     docker-apps:/opt/services/aspendora-matomo/.env, then
     `docker compose … up -d matomo-web` to pick up env.
  2. Decorate GHL email-template links with `?asp_c={{contact.id}}`.

## 2026-07-26 — Wave 6: Companies + alerts

- [x] Built `plugins/AspendoraCompanies` (8 files): OrgPrefix VisitDimension
  (log_visit column `aspendora_org_prefix`, tracking-time /24 capture, no I/O),
  Resolver (rDNS + optional IPinfo, ISP/hosting keyword blocklist, 200/run cap),
  Alerts (daily digest email via Piwik\Mail to ASPENDORA_ALERT_EMAIL — hot leads
  from AspendoraIdentity [class_exists-guarded] + non-ISP company visits last
  24h), Tasks (daily), API + GetCompanies report (Visitors → Companies),
  `aspendora-companies:resolve [--send-digest]`, lang. Collation-inherit
  pattern reused from the Wave 5 fix.
- [x] Verified locally: php -l clean on all 8; prefixForIp edge cases
  (private → null, invalid → null, IPv4 → /24, IPv6 → /48) pass in php:8.2-cli;
  `addNoValueOption` + VisitDimension auto-migration confirmed in core.
- [x] Compose: added ASPENDORA_IPINFO_TOKEN / ASPENDORA_ALERT_EMAIL passthrough.
- [x] Deployed: rsync → build → recreate (renew-anon-volumes) → activate.
  **Gotcha learned:** VisitDimension columns are NOT added by plugin:activate —
  required `./console core:update --yes` (added `aspendora_org_prefix` to
  log_visit). Resolver then runs clean; prefixes populate for new visits only.
- [x] Smoke tested: Companies API returns [] (expected pre-traffic), report
  metadata lists both "Known Visitors" and "Companies". Host .env got
  ASPENDORA_ALERT_EMAIL=lacy@aspendora.com.
- [x] IT Glue: appended Wave 5–6 section to "Aspendora Analytics & CRM Stack —
  Matomo + EspoCRM Runbook" (doc 24419246, org Aspendora Technologies LLC).

## 2026-07-26 — Wave 7: Offline conversions, Funnels, A/B testing

- [x] **AspendoraAdExport → 1.1.0**: WonOpportunities importer (GHL
  /opportunities/search, status=won, paginated ≤20 pages; identity match =
  contact email OR ghl:<id> against log_visit.user_id; most recent AdClick
  event ≤ won time within 90d), `aspendora_offline_conversions` table
  (collation-inherit; created via Updates/1.1.0.php since the plugin is
  already installed), sales-export APIs (Google/Microsoft CSV with revenue),
  daily task + `aspendora-adexport:import-won`. PIT needs
  opportunities.readonly added (secrets-required.md updated).
- [x] **AspendoraFunnels**: env-defined (ASPENDORA_FUNNELS JSON) ordered-step
  funnels over PathLoader sequences; Behaviour → Funnels.
- [x] **AspendoraExperiments** + bundle.js initExperiments(): persistent
  variant assignment, html class, Experiment event; report with per-variant
  conversion rate + two-proportion z significance; conversions = goals +
  AspendoraAttribution event categories.
- [x] **Verify (local)**: php -l clean on all three plugins;
  funnel-matcher harness → [3,2,1] as expected; z-test math checked (1.98 for
  10/100 vs 20/100); node --check bundle.js OK.
- [x] Deployed. **Bug found in prod:** Matomo update classes must live in the
  PLUGIN ROOT namespace (`Piwik\Plugins\AspendoraAdExport\Updates_1_1_0`), not
  an `Updates` sub-namespace — core:update threw "class not found". Fixed
  (c54de15), rebuilt, `core:update --yes` then created
  `matomo_aspendora_offline_conversions`.
- [x] Smoke tested over HTTPS: Funnels returns live data (10 visits at step 1,
  0 at contact step — default funnel), Experiments [] (none configured on
  pages yet), sales export [] (GHL token pending), both reports in metadata.

## 2026-07-26 — Wave 8: JS error tracking + AI insights digest

- [x] **AspendoraCrash**: bundle.js initErrors() (onerror + unhandledrejection,
  ≤10/page) → hub.php 'err' branch (2000/day cap) →
  `matomo_aspendora_js_errors`; Behaviour → JS Errors report; daily 60d prune.
- [x] **AspendoraInsights**: StatsCollector (internal Request::processRequest
  across all Aspendora + core reports, WoW), ClaudeClient (claude-opus-5, raw
  curl per repo convention — noted deviation from the claude-api skill's
  SDK preference to keep composer untouched for upstream merges; no thinking
  param [on by default], stop_reason refusal check, `fallbacks: "default"` +
  `server-side-fallback-2026-07-01` beta), Digest (per-site HTML narrative,
  branded white-label email via Piwik\Mail), weekly task +
  `aspendora-insights:send`. claude-api skill loaded before writing per
  its trigger rules.
- [x] Verify (local): php -l clean (hub.php + both plugins), node --check OK.
- [x] Deployed. **Blocker found + fixed in prod:** Piwik Mail falls back to
  PHP mail() and the container has no MTA → "Could not instantiate mail
  function" (this also silently affected the Wave 6 alert digest, which had
  never had content to send). Fix (a5c56b7): new
  AspendoraInsights\Mailer — SMTP2GO HTTP API (POST /v3/email/send, key from
  ASPENDORA_SMTP2GO_API_KEY, sender analytics@aspendora.com overridable via
  ASPENDORA_MAIL_FROM) with Piwik Mail fallback; digest + Wave 6 alerts both
  use it. Host .env got ASPENDORA_ANTHROPIC_KEY (from local ANTHROPIC_API_KEY)
  and ASPENDORA_SMTP2GO_API_KEY (from local SMTP2GO_API_KEY).
- [x] **Smoke tested end-to-end:** synthetic 'err' beacon → hub.php 204 → row
  in matomo_aspendora_js_errors (then removed); JS Errors report in metadata;
  `aspendora-insights:send` generated Claude narratives for both sites and
  DELIVERED the digest email to lacy@aspendora.com via SMTP2GO.

## 2026-07-26 — GHL credentials deployed (user: "you already have ghl creds")

- [x] Found existing PIT in ~/.secrets/.env: `GHL_API_KEY` (pit-…) +
  `GHL_LOCATION_ID` (primary Aspendora sub-account). Validated read-only
  before deploying: GET /opportunities/pipelines → 200 (opportunities scope);
  GET /contacts/<bogus-id> → 400 not 401/403 (contacts scope authorized).
- [x] Deployed to docker-apps host .env as ASPENDORA_GHL_TOKEN /
  ASPENDORA_GHL_LOCATION_ID; recreated matomo-web.
- [x] Verified live: identity sync enriched 1 identity (ghl_contact_id set,
  website-visitor tag pushed; contact has no name in CRM — expected);
  won-opp import clean (0 rows — no won opportunities in the location yet).
- **Remaining user actions:** only `?asp_c={{contact.id}}` decoration in GHL
  email templates + optional ipinfo.io token.

## 2026-08-14 — Fix: broken images across the UI (Morpheus icons never shipped)

**Goal:** the Visits-in-real-time widget (and every report with a browser / OS /
device / country / plugin icon) rendered broken-image placeholders.

- [x] **Diagnosed** — every icon URL 404s in prod:
  `curl https://analytics.aspendora.com/plugins/Morpheus/icons/dist/{browsers/CH,os/WIN,flags/us,devices/desktop,plugins/cookie}.png`
  → 404 ×5. `plugins/Morpheus/icons` is empty both in `/var/www/html` and in
  `/usr/src/matomo` inside `aspendora-matomo-web`.
- [x] **Root cause** — `plugins/Morpheus/icons` is a **git submodule**
  (matomo-org/matomo-icons). Our source tree is never
  `git submodule update --init`ed, so all 18 submodule paths are empty
  directories (`git submodule status` → all `-` prefixed). `deploy/Dockerfile`
  did `rm -rf /usr/src/matomo` and replaced the upstream tree with our
  checkout, so everything the 5.12.0 release tarball ships *from a submodule*
  was dropped: `plugins/Morpheus/icons` (5.3M — all UI icons),
  `plugins/TagManager` (6.6M) and `misc/log-analytics` (192K). The other 15
  submodules are optional plugins the official image doesn't ship either, so
  they were never a regression.
- [x] **Fix** — `deploy/Dockerfile`: `mv /usr/src/matomo /usr/src/matomo-upstream`
  instead of `rm -rf`, then after the source COPY restore any of those three
  bundled paths our checkout left empty from the upstream tree
  (`cp -a`, `chown www-data`), then drop the upstream copy. Idempotent: if a
  path is ever populated in the fork (submodule initialized, or vendored) the
  restore skips it. Base image is `matomo:5-apache` = 5.12.0, identical to the
  fork base — versions must stay in step.
- [x] **Files changed** — `deploy/Dockerfile`, `deploy/README.md`,
  `docs/claude-runlog.md`, `~/code/vultr-proxmox/services/aspendora-matomo/README.md`.
- [x] **Deployed** — rsync src → `docker build -t aspendora/matomo:local` →
  `up -d --force-recreate --renew-anon-volumes matomo-web` (documented flow).
  Verified in the image before recreating the container.
- [x] **Verified live** — pulled `Live.getLastVisitsDetails` (10 visits), walked
  every icon path the API returned (21 distinct: browsers, devices, flags, os,
  plugins) and curled each → **21/21 HTTP 200, 0 broken**. Matomo API 200,
  AspendoraIdentity/AspendoraCompanies APIs still 200, no errors in
  container logs. `plugins/Morpheus/icons/dist` = 11 entries, TagManager 40,
  misc/log-analytics 6.

**Note (not fixed, pre-existing):** `token_auth` is passed in the query string
for API calls, so it lands in the Apache access log. Prefer POSTing `token_auth`
in the request body for anything scripted.

**Next:** none required. TagManager files now ship but the plugin stays
DEACTIVATED (it was never in the DB); activate from Administration → Plugins
only if Tag Manager is actually wanted.

## 2026-08-14 — Wave 9: white-label rebrand (build + deploy)

Phase plan and verification table: `app-build-progress.md`. Execution notes and the
things that bit us:

- [x] **Brand source** — user pointed at `~/code/aspendora-existingwebsite` (the live
  WordPress/Bricks site) rather than the `aspendora-site` Next.js rebuild. Palette taken
  from actual usage frequency in `bricks-work/*.css`: `#2563eb` brand / `#1d4ed8` hover /
  `#0f172a`–`#0f1729` navy ink / slate 50–700 / `#22c55e` success / `#ef4444` error, font
  "Plus Jakarta Sans". Logo master found at 1800x894 in `~/code/controlr/.../logo-dark.png`
  (the `aspendora-site/public/brand` copies are 148px and 447px).
- [x] **Knockout logo** — the wordmark is black on transparent, so it is invisible on the
  navy top bar. Generated with ImageMagick `-fuzz 20% -fill "#F8FAFC" -opaque black`, which
  recolours the wordmark and leaves the crimson arc; verified visually before shipping.
  Favicon composed from the "A" glyph + the arc on navy (the 512px brand "favicon" is the
  whole wordmark squeezed into a square — illegible at 32px).
- [x] **No local PHP or Docker on this host** — the translation generator is run on
  docker-apps against the rsynced source: `docker run --rm -v /opt/services/aspendora-matomo/src:/src
  -w /src php:8.2-cli php plugins/AspendoraWhiteLabel/tools/rebrand-translations.php`, then
  `scp` the generated `lang/en.json` back. Same route used for `php -l`.
- [x] **Bug 1 (generator)** — first pass produced "Aspendora.org" and "Aspendora, formerly
  known as Aspendora". Fixed with a `(?!\.[a-z])` lookahead and a "formerly known as" skip.
- [x] **Bug 2 (generator)** — overrides for our own and vendored plugins (Aspendora*,
  LoginOIDC) are pointless: third-party plugins load *after* this one, so they overwrite the
  override. Those namespaces are now skipped and the two affected strings were rebranded at
  source instead.
- [x] **Bug 3 — the real one.** Overrides had no effect at all in the UI. Cause:
  `Plugin\Manager::getAllPluginsNames()` returns `readPluginsDirectory()` — a `_glob()`, i.e.
  **alphabetical** — and `JsonFileLoader` merges directories with `array_replace_recursive`,
  last wins. "AspendoraWhiteLabel" < "CoreAdminHome", so core reloaded its own strings on top
  of ours. Fixed with `TranslationLoader`, a DI decorator on
  `Piwik\Translation\Loader\LoaderInterface` (registered in the plugin's `config/config.php`)
  that moves this plugin's lang directory to the end of the list. Decorating the *outer*
  loader means the reorder happens before `LoaderCache`, so the merged result is still cached
  and under a cache key that reflects the new order. Verified: General settings went from
  14 "Matomo" to 0.
- [x] **Deploy gotcha (new, worth remembering)** — `--renew-anon-volumes` replaces the webroot
  but `tmp` is a **named** volume, so Matomo's merged CSS/JS assets survive the redeploy. A
  stylesheet-only change with no `plugin.json` version bump does not change the asset cache
  buster and simply does not appear. **Run `./console core:clear-caches` after every deploy**
  (added to the service runbook).
- [x] **Not a regression, investigated as one** — after deactivating ProfessionalServices the
  left menu lost Funnels/Forms/Media/A-B Tests/Heatmaps/Session Recordings/Custom Reports/
  Crashes. Those were ProfessionalServices *promos for Matomo's paid plugins*
  (`shouldShowPromoForPlugin`), not our features. Confirmed via `API.getReportMetadata` that
  all 17 Aspendora reports are still registered under Behaviour/Visitors/Acquisition.
- [x] **TagManager** — correcting the note in the icons-fix entry above: restoring the bundled
  files did NOT leave it deactivated in the UI sense; CorePluginsAdmin adds a permanent
  "Tag Manager" top-menu item pointing at `action=tagManagerTeaser` whenever the files are on
  disk. The plugin itself is genuinely deactivated (`plugin:deactivate` reports "already
  deactivated", it is absent from `config.ini.php`); only the teaser link was showing. The
  link is now hidden by the white-label CSS. To actually use Tag Manager:
  `./console plugin:activate TagManager` and drop the `#topmenu-corepluginsadmin` rule.

**Deploy sequence used (4 rebuild/recreate cycles as issues were found):** rsync → build →
`up -d --force-recreate --renew-anon-volumes matomo-web` → wait for webroot → `plugin:activate
AspendoraTheme` → `plugin:deactivate Tour ProfessionalServices Marketplace Feedback RssWidget`
→ `core:clear-caches`.

**Next:** phase gate — awaiting approval. Open items: PDF report interiors still use Matomo's
`ReportRenderer` colour constants; Tag Manager left off.

## 2026-08-14 — Wave 9b: correct the logo, adopt the brand repo, brand the PDF

**Trigger:** user flagged the logo as wrong and pointed at
`~/code/aspendora-branding/assets/logo/letterhead-logo-full-reverse-sourcefw_.png`, then asked
for the PDF to be branded and set to US Letter.

- [x] **The logo was wrong, and the way it was wrong mattered.** Wave 9 derived a header logo
  with ImageMagick (`-fuzz 20% -fill "#F8FAFC" -opaque black`), producing a white wordmark with
  the crimson arc still in place. `~/code/aspendora-branding/docs/logo-usage.md` forbids exactly
  that: *"Recolor the mark. The gradient is fixed"*, and there is already a proper **all-white
  reverse** lockup at 1800×894. Replaced with straight copies of the real files — no derivation:
  - `images/logo.png` ← `assets/logo/logo.webp` (447×180 full colour, native size, no upscale)
  - `images/logo-header.png` ← the reverse lockup, resized to 120px tall
  - `images/favicon.png` / `favicon-256.png` ← `assets/favicon/mark-icon-{32,512}-navy.png`
    (byte-identical for the 32px). My hand-made "A + arc" favicon also broke the lockup in a way
    the brand doesn't sanction — only *the peak* may stand alone, and only in square icon slots.
- [x] **Assimilated the brand repo** into `docs/branding.md` per the repo standard (source note +
  only what this fork depends on). Repointed the theme's palette at the canonical tokens: dark
  mode now uses the real navy family (`navy #0c1a36` page / `navy-deep #142850` card /
  `navy-hero #0f172a` borders) instead of the three values I had invented.
- [x] **Documented deviation:** brand minimum on-screen width for the full lockup is 120px;
  Matomo's top bar can't give it that much height with clear space, so it renders smaller
  (34px tall). Written down in `docs/branding.md` rather than left as a silent compromise.
- [x] **PDF reports — US Letter.** First attempt edited `PDF_PAGE_FORMAT` in
  `plugins/ScheduledReports/config/tcpdf_config.php` and had **no effect**: the bundled TCPDF
  declares `__construct($orientation='P', $unit='mm', $format='A4', …)` with *hardcoded*
  defaults and never reads that constant. Reverted that edit (left a note in place so nobody
  repeats it) and passed the format at construction in `core/ReportRenderer/Pdf.php` instead.
  Verified by reading `/MediaBox` out of the generated PDF: was `595.276 x 841.89` (A4), now
  `612 x 792` (US Letter). `MAX_ROW_COUNT` 28 → 26 for the 17.6mm shorter page.
- [x] **PDF/report palette** — `core/ReportRenderer.php` constants set to the brand's *document*
  spec (`~/code/aspendora-branding/templates/document.css`): burgundy `#660000` titles, ink body,
  ink table header with white bold uppercase text, slate-200 borders, slate-50 zebra. Core edit
  because Pdf.php reads the constants directly in its constructor — no event, no DI seam.
  Upstream values recorded in the comment for future merge conflicts. Also added
  `GRAPH_SERIES_COLORS` and passed it into `getStaticGraph`, since ImageGraph carries its own
  palette and never consults the UI theme.
- [x] **Print vs web split honoured:** `EmailStyles` seeds from those same constants, so the HTML
  email report inherits the table styling (deliberate), but
  `AspendoraTheme::configureEmailStyle` puts the title colour back to web ink — burgundy is a
  print-only convention per the brand's color doc.
- [x] **Verified** by generating a real report: created a temporary scheduled report
  (`period=never`, `emailMe=0` — no mail sent), rendered before/after PDFs to PNG and compared,
  then deleted the report (`ScheduledReports.getReports` → `[]`). Cover page carries the
  full-colour lockup; Country table (22 rows) fits Letter with no overflow; chart line is brand
  blue.

**Still open:** PDF body font is DejaVu Sans. TCPDF needs a converted TTF and the brand folder
ships woff2 only — fixing it means adding a Plus Jakarta Sans TTF to the repo and running
`TCPDF_FONTS::addTTFfont`. Noted in `docs/branding.md`.

## 2026-08-14 — Wave 9c: adopt the vector logo master (approved to proceed)

The brand repo gained a full SVG set (built from `letterhead-logo.ai`) between Wave 9b and this
step, closing the "no vector master" gap that `docs/branding.md` had recorded as open.

- [x] **SVG is now the UI logo.** `images/logo.svg` ← `assets/logo/svg/aspendora-logo-dark.svg`
  (white wordmark + gradient mark — the sanctioned file for navy grounds, per the backgrounds
  table). Restored the SVG-first branch in the `_logo.twig` override, which Wave 9 had removed
  only because no SVG existed at the time. `images/logo.png` ← `png/aspendora-logo-894.png`.
  `images/logo-header.png` regenerated from the same dark SVG with the brand's own
  `source/render-png.py` (macOS QuickLook + PIL alpha solve) — HTML email can't render SVG, and
  the PNG exports don't include the dark variant. A render, not a derivation.
- [x] **Logo now sized to the brand standard, and the earlier "known deviation" is gone.**
  48px tall × 119px wide: 48px is the brand header standard and, at the lockup's 2.4845:1 ratio,
  it lands exactly on the 120px minimum width below which *technologies* stops resolving. Both
  rules are met at that one size.
- [x] **Two CSS specificity traps, both silent.** Core caps the logo with
  `#root #logo img { max-height: 32px }` and `#loginPage #logo img { max-height: 32px }` — two
  IDs each. The first attempt used `#logo.brand-logo img` (one ID + class), lost, and rendered at
  32px with no error anywhere; only measuring `getBoundingClientRect()` in the browser caught it.
  Final selectors carry two IDs plus the class.
- [x] **Rejected:** raising the top bar 64px → 72px to buy the full 25% clear space.
  `.nav-wrapper` isn't a flex container in Morpheus and forcing it collapses the top-menu items
  onto the logo (verified in the browser before backing it out). 8px of clear space it is —
  nothing encroaches on it.
- [x] **Verified from the shipped CSS** (no injected test styles): logo is `logo.svg`, 48×119,
  aspect 2.4844, top bar unchanged at 64px; login page serves the same SVG with the branded title.
- [x] `docs/branding.md` updated: SVG file table, the sizing rationale, and the closed gap. The
  remaining upstream gaps are now the print-vs-web red drift and the forked *technologies*
  tracking — `assets/logo/source/red-options/` holds candidate resolutions; this repo follows the
  web red, which is what the SVG masters use.

**Still open:** PDF body font is DejaVu Sans. Needs a Plus Jakarta Sans **TTF** committed to the
repo and run through `TCPDF_FONTS::addTTFfont` — the brand folder ships no TTF/OTF and the
webfont this theme uses is woff2, which TCPDF can't read.

## 2026-08-14 — Wave 9d: Plus Jakarta Sans in PDF reports

Last open item from the phase gate. User approved fetching the TTF from Google Fonts.

- [x] **Fonts committed**: `PlusJakartaSans-{Regular,Bold}.ttf` (SIL OFL 1.1, ~129KB each) into
  `plugins/AspendoraTheme/fonts/` next to the existing woff2. Both weights are needed —
  `Pdf.php` calls `SetFont($this->reportFont, 'B')` for table headers.
- [x] **Converted at image build time**, not on first render: a `php -r` step in
  `deploy/Dockerfile` runs `TCPDF_FONTS::addTTFfont(..., "TrueTypeUnicode", "", 32, $out)` into
  `vendor/tecnickcom/tcpdf/fonts/`, and fails the build if the expected `.php` doesn't appear.
  Produces keys `plusjakartasans` / `plusjakartasansb`;
  `ReportRenderer::DEFAULT_REPORT_FONT_FAMILY` set to the former (was `dejavusans`).
- [x] **Gotcha:** the out path must end in `/`. TCPDF concatenates it straight onto the font
  name, so `/tmp/aspfonts` (no slash) wrote `/tmp/aspfontsplusjakartasans.php` — the call still
  returns the key, so it looks like it worked. Cost a round of head-scratching; noted in the
  Dockerfile and `docs/branding.md`.
- [x] **Verified on a generated report** (temporary `period=never` report, no mail, deleted
  after): `/BaseFont` entries are `PlusJakartaSans-Regular` and `AAAAAD+PlusJakartaSans-Bold`,
  MediaBox `612 x 792`. Rendered at 300dpi to confirm word spacing is correct — at 90dpi the
  spaces *look* collapsed, which is a rasteriser artifact, not the font.
- [x] `Pdf::setLocale()` only falls back to this font for latin locales; CJK/Arabic/Indic reports
  keep their bundled fonts. Left alone deliberately.

**Wave 9 open items are now closed.** Tag Manager remains deactivated by choice (one command to
enable, see the Wave 9 entry).

## 2026-08-14 — Tag Manager enabled and implemented (user: "turn it on and implement it")

Full write-up: `docs/tag-manager.md`. Execution notes:

- [x] **Recon first, and it changed the design.** The live site already runs an inline Matomo
  `_paq` snippet (via `wp-content/mu-plugins/aspendora-matomo-tracking.php`), `bundle.js`, the
  Meta Pixel and a Google tag. The mu-plugin header states the constraint that shaped everything
  else: content blockers block the `analytics.*` subdomain and `matomo.js`/`matomo.php` filenames,
  so tracking is served from `hub.aspendora.com` + `/js/`. Verified `hub.aspendora.com` serves the
  same Matomo webroot, so container files are first-party there too.
- [x] **Activated** TagManager; `core:update` reported nothing pending but the 6
  `matomo_tagmanager_*` tables were created by the plugin's own install.
- [x] **Caught before it shipped:** Matomo auto-generated a container for site 1 containing a
  **Matomo Analytics pageview tag**, and had already released it. Installing that as-is would have
  double-counted every visit against the inline snippet. Deleted the tag from the draft, then
  published. Verified the served container has `"tags":[]` and the live page has exactly one
  `trackPageView`.
- [x] **Containers:** site 1 `BHo9F6Wm` (renamed "aspendora.com — Web"), site 2 `BnFlas5j`
  (created; published; **snippet not installed on that site yet**). Both valid JS via
  `node --check`, both carry a Pageview trigger and a MatomoConfiguration variable ready for use.
- [x] **Site install:** mu-plugin bumped 1.2 → 1.3, container snippet added inside the existing
  `wp_head` hook so it inherits the same "don't track editors/previews" gate. Backed up the live
  file first (`.bak-20260814221341`), `php -l` clean locally and on the server, verified the
  rendered snippet and that `trackPageView` still appears exactly once.
- [x] **Design decision — the pageview stays inline, deliberately.** Not laziness: putting the
  core pageview behind the container would make primary analytics depend on one more blockable
  request, on a site specifically engineered to dodge blockers. The container owns marketing tags;
  the tracker owns analytics. Reasoning recorded in `docs/tag-manager.md` and in the mu-plugin.
- [x] **Trap found the hard way:** published container files are written to the **webroot**, which
  is an anonymous volume — the first redeploy after publishing 404'd both containers, silently
  (the page still renders). Fixed in `deploy/docker-entrypoint-aspendora.sh`: a backgrounded,
  best-effort `tagmanager:regenerate-released-containers` once the webroot is repopulated.
  Verified end-to-end — after a fresh `--renew-anon-volumes` redeploy the files reappeared 5s
  after container start with no manual step.
- [x] Removed the white-label CSS rule that hid `#topmenu-corepluginsadmin`. That rule existed to
  hide the *teaser* shown when TagManager is on disk but inactive; now activated, the same menu
  item is the real feature.

**Left alone deliberately:** Meta Pixel (`official-facebook-pixel`) and the Google tag
(Site Kit) still load from their WordPress plugins. Both do more than inject a snippet, so each
migration is its own verified change — see `docs/tag-manager.md`.

## 2026-09-27 ~15:20 CDT — GHL integration disabled (GHL decommissioned)
- All GHL sub-accounts were deleted on 2026-09-27, including primary location `EK9R8WiuBqQCdvZM2WQI`.
- On docker-apps `/opt/services/aspendora-matomo/.env`: removed `ASPENDORA_GHL_TOKEN` and `ASPENDORA_GHL_LOCATION_ID` (backup `.env.bak-pre-ghl-removal-20260927`), then recreated `matomo-web`.
- Verified: both vars are now empty in the container, `GhlClient::enabled()` is false, and `/matomo.js` returns 200. The EspoCRM half of AspendoraIdentity is unaffected.
- Rollback: restore the .env backup and run `docker compose -f docker-compose.prod.yml up -d --no-deps matomo-web` (pointless now that the location is gone).

## 2026-10-01 ~16:54 CDT — AspendoraSearchKeywords 1.1.0: Bing Webmaster import (code + test only, NOT deployed)
- **Goal:** extend the GSC-only plugin to also import Bing Webmaster keywords, pages, daily crawl stats and crawl issues.
- **Files:** `plugins/AspendoraSearchKeywords/` — new `BingClient.php`, `Commands/ImportBing.php`, `Updates/1.1.0.php`,
  `Reports/GetBingKeywords.php`, `GetBingPages.php`, `GetBingCrawlStats.php`, `GetBingCrawlIssues.php`; changed
  `AspendoraSearchKeywords.php` (4 new tables in idempotent install), `Importer.php` (`importBing()`; optional 3rd ctor arg),
  `Tasks.php` (GSC then Bing, each isolated in try/catch), `API.php` (5 new methods; GSC methods untouched),
  `plugin.json` (1.1.0), `lang/en.json` (GSC report label now "Search Keywords (Google)"). `docs/secrets-required.md` updated.
- **Tests (VM 301, scratch `/tmp/bing-test` + php:8.2-cli + throwaway mariadb:11 on a private network; all removed after):**
  php -l clean on all 13 files; live BingClient: QueryStats 364 rows, PageStats 289, CrawlStats 182, CrawlIssues 327;
  install x2 + Updates_1_1_0 OK; importBing x2 idempotent (same row counts); unverified site → logged error, other sites/datasets continue;
  API: month Sep-2026 = 33 keywords, single day = 0 rows (expected, weekly buckets), crawl week = 7 rows, issues = 327; uninstall drops all.
  Key passed via ssh stdin → `docker run -e` (never in argv, files or output).
- **Next:** deploy (image rebuild), set `ASPENDORA_BING_API_KEY` + `ASPENDORA_BING_SITE_MAP` in host .env, `./console core:update --yes`,
  `./console aspendora-bing:import`, then IT Glue runbook update.

## 2026-10-01 ~17:05 CDT: SEO monitoring deployed (AspendoraSiteAudit 1.0.0 + AspendoraSearchKeywords 1.1.0 Bing + Insights)
- Requested in the aspendora-website session (Lacy approved "yes": site audit + Bing in Matomo). Plan and phase record: ~/code/aspendora-website/docs/app-build-progress.md Phase 9.
- NEW plugins/AspendoraSiteAudit:
  - framework-free Crawler/Analyzer (same thresholds as the website's check-seo.mjs);
  - run/issue/page tables, keeping 26 runs per site;
  - API getIssueSummary/getIssues/getPages/getRuns and 4 reports under Behaviour › Site Audit;
  - `aspendora-audit:run`; the weekly task is a fallback with a 6-day skip and a 2 h lock.
- Agent tests on VM 301 (php:8.2-cli): lint, 23 seeded defects detected, live crawl, glue checks against a throwaway MariaDB.
- AspendoraInsights:
  - StatsCollector adds `bing_keywords` (range last14) and `site_audit` (latest summary);
  - the Digest prompt mentions both and must name new audit errors in "Do this next".
- Deploy (VM 301):
  - .env backup `.env.bak-pre-seo-20261001`; added BING_API_KEY (from Keeper BING_WEBMASTER_API_KEY, piped over ssh stdin), BING_SITE_MAP, AUDIT_SITE_MAP, AUDIT_MAX_PAGES=2000, AUDIT_ORPHAN_OK (the 10 campaign pages for site 1);
  - compose from vultr-proxmox; rsync without --delete (server-only bundle.js.bak-* files kept); build; recreate with renew-anon-volumes;
  - `core:update` (1.1.0 tables were already present: plugin updates run on first web hit); `plugin:activate AspendoraSiteAudit`; clear-caches.
- First runs:
  - Bing: site 1 364 keywords / 289 pages / 182 crawl days / 327 crawl issues; site 2 14 / 15 / 96 / 0.
  - Audit: site 1 144 URLs, 0/0/0 in 0.5 s; site 2 31 URLs, 18 errors (11 descriptions >160, 7 titles >60) + 1 warning (two H1s on /resources/compliance-checklist/).
- Fix after deploy: the raw API sorted the summary descending (warnings before errors). Set `defaultSortOrderDesc = false` on 3 reports, redeployed, verified.
- Cron: /etc/cron.d/aspendora-site-audit, Mon 11:15 UTC (06:15 CDT), log /var/log/aspendora-site-audit.log. The VM is UTC; CRON_TZ was removed.
- UI rendering could not be checked headlessly: Matomo refuses super-user tokens for widget/controller rendering. Data is verified via the API, and widgets are registered (API.getWidgetMetadata). Lacy to glance at Behaviour › Site Audit.
- Note: these docs commits also include the 2026-09-27 GHL-removal notes that were uncommitted from an earlier session.

## 2026-10-15 — Business-card QR link + scan goal

- **Goal:** trackable QR link for business cards pointing at the free scan; measure scan → lead conversions.
- **Done:**
  - Chose `/free-security-check/` over `/discoverycall/` (lower-commitment offer; form still captures email/company).
  - Built the per-person campaign URL scheme and generated Lacy's QR (SVG and PNG, qrencode, ECC M) in the session scratchpad.
  - Read the site's scan script and confirmed it fires `trackEvent('Lead form','submit','Free Security Check')` after CRM intake succeeds.
  - Created Matomo goal idgoal=1 on site 1 (event_name exact "Free Security Check"). Verified with `Goals.getGoals`.
- **Files:** `docs/campaign-links.md` (new), this runlog.
- **Not verified end to end:** no live conversion yet. A real test scan would also create a CRM lead.
- **Next:** generate QR files for other staff when names are provided.
- **Update (same day):** switched the card URL from `mtm_*` to `utm_*`. The site only forwards `utm_*` to the CRM, so `mtm_*` tags would never have reached the Lead's UTM fields. Regenerated the QR files and updated `docs/campaign-links.md` and Hudu KB 622.

## 2026-10-21 ~12:20 CDT — PHP 8.4.27 security rebuild (CVE-2026-109618/109619)
- matomo:5-apache was rebuilt with PHP 8.4.27, but it moved to Matomo 5.14.0; 5.12.0-apache is still on 8.4.26.
- deploy/Dockerfile: new `assets` stage FROM matomo:5.12.0-apache supplies the restored submodule paths (icons, TagManager, log-analytics), so they stay on the fork version. The runtime stays the floating matomo:5-apache, and its 5.14 code is discarded.
- Deployed: scp the Dockerfile only into /opt/services/aspendora-matomo/src (server source unchanged otherwise); tagged the rollback image aspendora/matomo:pre-php8427-20261021; build; `up -d --force-recreate --renew-anon-volumes matomo-web`.
- Verified: PHP 8.4.27 (header and CLI), core 5.12.0, 91 plugins activated, 6 tag-manager containers regenerated, / and matomo.js 200, icons 200, hub.php GET 405 (by design). The interim zz-cve ini went away with the recreate.
- Rollback: `docker tag aspendora/matomo:pre-php8427-20261021 aspendora/matomo:local` then recreate the same way.

## 2026-10-21 ~12:45–13:15 CDT — Upstream 5.12.0 → 5.14.0 merge, proven on isolated staging (NOT deployed)
Lacy approved the upgrade ("make sure it doesn't break our changes"). Branch `upgrade-5.14.0` (not merged, not pushed).

- [x] **Inventory (5.12.0..aspendora):** 21 `Aspendora*` plugins + vendored `LoginOIDC`; core edits `core/ReportRenderer.php`,
  `core/ReportRenderer/Pdf.php`, `plugins/ScheduledReports/config/tcpdf_config.php`; root `hub.php`, `bundle.js`; `deploy/*`;
  theme template overrides (Morpheus `layout.twig`, Login `loginLayout.twig`, ScheduledReports `unsubscribe.twig`,
  CoreHome `_logo`/`_favicon`/`_htmlEmailHeader`/`_htmlEmailFooter`).
- [x] **Repo was shallow** (boundary at 5.12.0), so no merge base existed: `git fetch --unshallow upstream 5.x-dev`.
  5.12.0 is not an ancestor of 5.14.0 (release-branch tags); merge base is e0663ee72c (2026-07-08). Harmless.
- [x] **Merge:** one conflict, `core/Version.php` → took 5.14.0. Verified the merged tree differs from 5.14.0 in exactly the same
  non-plugin files as aspendora differed from 5.12.0, with byte-identical hunks for all three core edits. Upstream's changes to
  ReportRenderer/Pdf are security hardening (basename on output path, nested-request streaming guard, SecurityHeaders, safe-URL
  check on PDF label links) and don't touch our constants.
- [x] **Template overrides:** only Morpheus `layout.twig` and Login `loginLayout.twig` changed upstream. Morpheus: new
  `pageFooter` block; our layout extends it, so nothing to port. Login: core 5.14 redesigned the sign-in page (two-column
  `.loginLayout`, logo on a light surface, "What's New" column, footer links under the form). Our override was re-based on it,
  keeping the unqualified `layout.twig` extend, a navy top bar with the white wordmark (it would vanish on the new light
  surface), logo → index.php, and **dropping the What's New column** (Matomo changelog + matomo.org links on a teal surface).
  No new core template extends `@Morpheus/layout.twig` by name.
- [x] **API compatibility:** all 81 `Piwik\…` classes our plugins/hub.php reference still exist; all hooked events still posted;
  only removed upstream PHP files are two feature flags we don't use. All plugin.json pins are `<6.0.0-b1` — no bumps.
  `php -l` on 130 files under PHP 8.4.27: clean.
- [x] **Rebrand regenerated** (`tools/rebrand-translations.php`, php:8.3-cli on docker-apps): 336 → 362 overrides, 26 new keys
  (AIProviders, compliance/policy strings, `Login_SignInIntro`), none removed or changed.
- [x] **Dockerfile:** assets stage `FROM matomo:5.14.0-apache` (same digest as today's `5-apache`); comments + deploy/README updated.
- [x] **Staging on docker-apps** `/opt/staging/matomo-514` (source via `git archive upgrade-5.14.0`), compose project
  `matomo514stg`: containers `matomo514stg-{db,web,proxy}`, volumes `matomo514stg_*`, network `matomo514stg_internal`
  (`internal: true` → zero egress, verified: DNS fails, TCP to 1.1.1.1 fails), image `aspendora/matomo:staging-514`, review port
  127.0.0.1:18514 via a socat sidecar only. DB seeded from a read-only `mariadb-dump --single-transaction` of prod at 18:06 UTC
  (13:06 CDT). Config = prod copy with DB host/password → staging, trusted hosts → staging, browser archiving off + enforced,
  `enable_internet_features=0`, `assume_secure_protocol=0`, `[mail]` smtp → 127.0.0.1:9 (undeliverable). No staging API keys.
- [x] **Gotcha:** first staging build rsync'd with `--exclude node_modules` — but Matomo *tracks* `node_modules/` in git, and the
  console died on a missing jquery-ui CSS. Rebuilt from `git archive`. Prod's rsync must not exclude node_modules.
- [x] **Gotcha:** the DB was migrated to 5.14.0 **automatically on container start** (the entrypoint's background
  `tagmanager:regenerate-released-containers` console call applies pending non-major updates); `core:update --yes` then said
  "already up to date". In prod the DB backup must be taken BEFORE the recreate.
- [x] **Verification (staging):** core 5.14.0; 85 plugins activated = prod's list minus MobileMessaging (deactivated only by
  `enable_internet_features=0`); new core plugin AIProviders not installed/activated on upgrade (stock behaviour, nothing depends
  on it); login title "Sign in - Aspendora Analytics", 0 visible "Matomo" (prod 5.12 had one leak, now covered), screenshot OK;
  icons/logo/favicon 200 and byte-identical to prod; vendor.js, bundle.js, both TM containers byte-identical; hub.php GET 405 as
  prod, unauthenticated POST 403; matomo.js/js/ 200, +41 bytes (upstream tracker change); matomo.php and /js/ hits recorded
  (log_visit 4517→4519) and visible in Live.getLastVisitsDetails; all 36 read APIs of 18 Aspendora plugins OK; every
  Aspendora console command runs (exit 1 only from expected "credentials not set" warnings); Insights StatsCollector returns
  data; TagManager regenerate OK; PDF report: PlusJakartaSans Regular + Bold, US Letter; HTML report branded, 0 "Matomo".
  No errors in container logs. Temporary staging-only token and test report created/deleted in staging DB only.
- **Behaviour changes to know:** new sign-in page layout; `url_query_parameter_to_exclude_from_url` now also strips
  `token_auth, token, gad_source, gad_campaignid, hsa_*` from tracked URLs (utm_*/mtm_* untouched); upstream security headers on
  data/report responses; AIProviders plugin present but inactive.
- **Next:** parent session reviews and deploys to prod (backup first). Then tear down staging.

## 2026-10-21 ~13:20 CDT — 5.14.0 deployed to production (Lacy: "upgrade but make sure it doesn't break our changes")
- Backup first, because updates run on container start: /opt/services/aspendora-matomo/backup-pre-514-202610211814.sql.gz (31 MB, dump complete), config.ini.php.bak-pre-514-202610211814, image aspendora/matomo:pre-514-20261021.
- Deployed the exact staging-tested image (`docker tag aspendora/matomo:staging-514 aspendora/matomo:local`), then `up -d --force-recreate --renew-anon-volumes matomo-web`.
- Verified: core 5.14.0, PHP 8.4.27, 86 plugins activated (same as before), `core:update` already up to date, caches cleared, 6 tag-manager containers, login title "Sign in - Aspendora Analytics", / matomo.js vendor.js icons 200, no fatal errors in logs.
- Branch aspendora fast-forwarded to upgrade-5.14.0; server src/ rsynced (node_modules included).
- Staging (/opt/staging/matomo-514, project matomo514stg) still up; tear down after review (commands in the entry above).
- Rollback: stop web, restore the dump, retag pre-514-20261021 as local, recreate (see the entry above).

## 2026-12-14 ~19:30 CST — CRM link clicks in Matomo, Phase 2 (request from the crm session; Lacy approved the plan there)
Request: tie CRM email-link clicks (utm_source=crm, utm_term=<code> /^c[a-z0-9]{10}$/) to company and details in Matomo.
Lookup: CRM entry point AspLinkCodeLookup (header X-Asp-Key = ASPENDORA_ESPO_BRIDGE_KEY). Must keep utm_term as the campaign keyword (CRM job reads it).

**Findings before design (read-only prod queries):**
- 103 site-1 visits carry a code (5 codes). Most are **email link scanners that run JS**: cdc6f623w4m = 70 visits / 61 networks
  in ~4 h, 67 of them 0 s / 1 action, AWS + GCP, repeating headless profiles. Only ~3 visits look human.
  → the CRM's MatomoClickService assumes scanners don't run JS (wrong); told the crm session.
- No custom dimensions configured; log_visit has 5 free visit slots. No campaign_* columns (keyword is in referer_keyword).
- No cron in the container; tasks run on web/tracking traffic. Host cron pattern: /etc/cron.d/aspendora-site-audit.
- bundle.js identity is consent-gated (fail-closed) — keep it that way.
- Note: prod has a backup-pre-php8428-20261120 dump, so a PHP 8.4.28 rebuild happened on 2026-11-20 that is not in this runlog.

**Plan (Phase 2):**
- [x] bundle.js: utm_source=crm + valid code → user id `crm:<code>` after consent AND a human signal (interaction / 2nd page / 8 s visible).
- [x] AspendoraIdentity 1.2.0: tables `aspendora_crm_link` (code → CRM details, no email/phone) and `aspendora_crm_visit` (idvisit → code, person|scanner, reason).
- [x] Job `aspendora-identity:crm-links` (host cron every 10 min + hourly task fallback): find coded visits (user_id crm:% or campaign keyword),
      classify person/scanner (cloud network via rDNS/org, engagement), batch lookup (≤50), write 4 visit custom dimensions
      (CRM company / industry / lead status / owner) on person visits only, invalidate affected report days.
- [x] Visitor log + profile: CRM name, company, title, industry, city, status, owner, sequence, CRM link.
- [x] Known Visitors: CRM details for crm: identities. Companies: CRM company wins over reverse-IP.
- [x] Tests (pure classifier/code parsing) + php -l + isolated staging run with a stubbed lookup; real lookup only with a fake code.
- [x] STOP for Lacy's deploy approval (CLAUDE.md §11/§12). Then deploy, docs, Hudu 194, reply to crm.

### 2026-12-15 ~00:10 CST — Phase 2 built and verified on staging (not deployed)
- [x] Code on branch `crm-link-clicks` (74d0f39059, d0498d8063 + docs commit). Files: see `docs/crm-link-clicks.md`.
- [x] The crm session confirmed scanners were being counted as clicks on its side (Ed DeCora 70, Will Thornton 29). It
      committed its own fix (aspendora-crm-main 2e2cdfd5f3, not deployed). Matomo's rule matches it plus a cloud-network rule.
- [x] Tests: unit 7/7, php -l, PSR-12 (phpcbf on 2 files), bundle.js headless 7/7.
- [x] Staging on docker-apps `/opt/staging/matomo-crm`, compose project `matomocrmstg` (containers matomocrmstg-{db,web,stub},
      volume matomocrmstg_db_data, network matomocrmstg_internal internal:true), image aspendora/matomo:staging-crm, seed =
      read-only dump of prod at 06:07 UTC (00:07 CST). Lookup = python stub (made-up people), so no real CRM data was fetched.
      Staging-only tokens/view user were created in the staging DB and the tokens deleted afterwards.
- [x] Bugs found on staging and fixed: Db::fetchCol (does not exist); Date::setTimezone (wrong direction for UTC→local).
- Commands: git archive → /opt/staging/matomo-crm/src; docker build; compose up; core:update; crm-links --dry-run / real;
  core:archive --force-date-range=2026-12-14; API checks via curl inside the container.
- Next: Lacy approval to deploy (backup, tag rollback image, merge to aspendora, rsync, build, recreate, install cron),
  then Hudu 194 + reply to crm. Tear down staging after the deploy.

### 2026-12-15 ~00:20 CST — Lacy approved the Phase 2 deploy ("yes")
- [x] Backup: /opt/services/aspendora-matomo/backup-pre-crmlinks-20261215-061358.sql.gz (dump complete),
      config.ini.php.bak-pre-crmlinks-20261215-061358, image aspendora/matomo:pre-crmlinks-20261215-061358.
- [x] Server src vs repo `aspendora`: only docs/claude-runlog.md differed (extras on the server are export-ignored test
      files and old bundle.js backups), so nothing deployed-only was overwritten. rsync without --delete.
- [x] aspendora fast-forwarded to crm-link-clicks (15787f062d) and pushed.
- [x] Built aspendora/matomo:local; `compose -f docker-compose.prod.yml up -d --force-recreate --renew-anon-volumes matomo-web`
      at 06:14:53 UTC (00:14 CST); webroot ready ~06:15:50 UTC.
- [x] Verified: AspendoraIdentity 1.2.0 auto-applied, both tables created, 86 plugins activated (unchanged), PHP 8.4.28,
      analytics / hub bundle.js (contains initCrmLink) / hub js 200, 12 TM container files, no PHP errors in logs.
- [x] First runs: dry run 103 coded → 2 person / 101 scanner; real run looked up 2 codes in the live CRM and tagged 2 visits
      (Scott Kammerer, KAP Project Services; Josh Cole, CRB Construction; both match the CRM's real clicks), invalidated
      2026-12-14; second run no-op. Live API / Companies return the CRM data. 4 custom dimensions created on site 1 (index 1-4).
- [x] Cron /etc/cron.d/aspendora-crm-links (*/10, log /var/log/aspendora-crm-links.log) installed from deploy/cron/.
- [x] Staging torn down (containers, volume, network, image aspendora/matomo:staging-crm, /opt/staging/matomo-crm).
- Rollback: `docker tag aspendora/matomo:pre-crmlinks-20261215-061358 aspendora/matomo:local`, recreate as above,
  `rm /etc/cron.d/aspendora-crm-links`, deactivate the 4 CRM custom dimensions. DB restore only if needed (the dump above).
- Note: rollback images from earlier deploys (pre-514, pre-php8427) are no longer in the image store.

### 2026-12-15 ~00:35 CST — Phase 3 (crm session) passed; test data removed
- crm session: test lead code cd6ukf7q2ow, real click + scroll + 2nd page → visit 6628 (22 s, 2 pv) → person (time on site),
  looked up, dimensions written, Live API and the CRM company report correct. UI screens (Visits Log, profile, Companies)
  not viewed by a session. Known Visitors untested end to end: no consent was given, so no crm: user id.
- Cleanup: crm session ran PrivacyManager.deleteDataSubjects (visit 6628). I deleted the matching rows from
  matomo_aspendora_crm_link (code cd6ukf7q2ow) and matomo_aspendora_crm_visit (idvisit 6628), 1 each, verified 0 left;
  2026-12-15 was already queued for re-archive. Tables now hold only the 2 real codes and 103 real visits.
- Checked: identity capture works on site 1 (238 sha256 user-id visits since 2026-08-26, latest 2026-12-14).

### 2026-12-15 ~00:50 CST: time-only person rule + Visit type (Lacy approved: "this work is approved")
Request relayed by the crm session from Lacy: (1) person = visit_total_time >= 10 s only; (2) a way to hide mail scanners in the Visits Log.
- [x] CrmLinkCode::classify(seconds, inBurst, sinceLast) time-only; isDataCentreBot(); tests 8/8 (42 assertions); PSR12 clean
- [x] CrmLinks: Visit type dimension ("Mail scanner" / "Data-centre bot", sites from ASPENDORA_VISIT_TYPE_SITES, default 1,2),
      stale-label clearing, pruneLinks() (CRM details only for codes with a person visit). bundle.js 8 s -> 10 s (bundle test 8/8)
- [x] Commit 89bab7fc5d. Staging (prod copy, isolated network): 103 scanner / 0 person, CRM dims and link rows cleared,
      labels written, rerun idempotent, segment filters 132 -> 21 and can be created. Staging torn down.
- [x] Prod: backup backup-pre-visittype-20261215-063415.sql.gz, image aspendora/matomo:pre-visittype-20261215-063415;
      rebuilt, recreated 06:34:30 UTC (00:34 CST); site/hub/bundle 200, bundle has 10000, 12 TM containers, 86 plugins, no errors.
- [x] Backfill --days=90: 603 visits labelled, 110 report days invalidated; site 1 = 470 bot + 103 scanner, site 2 = 30 bot;
      0 CRM person dims left; crm_link 0 rows; second run no-op. Visits 6527/6528/6485 now scanner, crmLink null.
- [x] Shared segments "People only (no mail scanners or bots)": site 1 id 1 (dimension5), site 2 id 2 (dimension1), all users.
Rollback: retag the pre-visittype image, delete segments 1 and 2, deactivate "Visit type".

### 2026-12-15 00:40 CST: IP anonymisation turned off (Lacy: "Full IP for everyone")
- Cause of 76.247.0.0-style IPs: Matomo PrivacyManager IP anonymiser on (default, mask 2 bytes). Not a capture bug.
- Lacy chose full IPs for everyone (asked; alternatives were mask 1 byte / full after consent / keep).
- Did: PrivacyManager.setAnonymizeIpSettings anonymizeIPEnable=0 (all other privacy options kept at their defaults:
  mask length 2, enrichment 0, userId/orderId/referrer/cookieless/randomize off); cache:clear. matomo.js unchanged.
- Verified: options table ipAnonymizerEnabled=0; visits from 00:40 CST on store full IPs (incl. Lacy's 76.247.x.x);
  earlier visits stay masked (not recoverable).
- Privacy policy left as is (Lacy, 2026-12-15: an IP is anonymous, since hundreds to thousands of people can share one
  behind a NAT gateway). No website change.
- Rollback: Administration > Privacy > Anonymize data > tick "Anonymize Visitors' IP addresses" (2 bytes).

### 2026-12-26 ~17:35 CST: health check of the CRM link-click job (read-only on production)
- Goal: confirm the 10-minute job is healthy, see whether any real person clicked, check Hudu 194.
- [x] Job: 1,687 runs since 2026-12-15 00:20 CST, matching the schedule; 0 error lines. Web and db containers up 11 days.
- [x] Clicks since the deploy: 89 coded visits, 20 codes, no confirmed lead click. 88 are tagged scanner, 1 person (6665).
  - 7097 (2026-12-26 15:57 CST, 9 s, consented, user id crm:chfzmh2hhoj) came from pfs.aspendora.com, our own network, so
    it is not counted as a lead. It is the first production visit with a crm: user id, so bundle.js identity works.
  - 6665 (2026-12-15 11:39 CST, 37 s, AWS) is a FALSE person. It was a burst scanner until 2026-12-18 11:40 CST.
- [x] **Bug found (not fixed), CrmLinks.php:** classifyVisits() only loads visits inside the 3-day window, so as a burst
      ages out its last visits stop looking like a burst; one with >= 10 s flips to person and the verdict then sticks.
      Also, writeDimensions() selects coded visits by visit_start but clears stale labels by visit_last_action_time, so
      a visit straddling the edge loses its "Mail scanner" label.
      Effect: 1 visit; its lead's CRM details are stored and looked up daily, and it shows in "People only".
      `--dry-run --days=30` classifies all 192 coded visits as scanner, including 6665.
- [x] Hudu 194 already covered Phase 2, the person rule, Visit type and full IPs; added this finding.
- [x] Ticked the stale Phase 2 plan boxes above (work was recorded as done in later entries).
- Next (needs Lacy's approval to deploy): load extra history for burst detection, use one window rule in
  writeDimensions(), add a test, deploy, then run `crm-links --days=30` once to repair 6665.

### 2026-12-26 ~17:45 CST: burst window-edge bug fixed and deployed (Lacy: "fix it, do all the things")
- [x] Fix (commit on fix-crm-burst-window, fast-forwarded into aspendora): CrmLinkCode::classifyWindow() + CONTEXT_SECONDS
      (one extra day of history for burst detection); writeDimensions() uses the same margin for coded visits.
- [x] Checks: unit 9/9 (43 assertions, new regression test), php -l, PSR-12. matomo-* agent skills are not installed here.
- [x] Staging (isolated prod copy, no egress): replayed the real burst at the window edge. Old image flipped 6665 to person
      and cleared its label; new image kept it scanner. --days=30 repaired the bad state; rerun changed nothing.
- [x] Prod: backup-pre-burstfix-20261226-233145.sql.gz, image aspendora/matomo:pre-burstfix-20261226-233145; rsync of the
      changed files only; built; recreated 17:32:00 CST, answering 17:32:04.
- [x] Repair `--days=30`: 1 visit re-tagged (6665 → Mail scanner), stored CRM details removed; 192 coded visits, 0 person.
- [x] Screens viewed in production: Visits Log, Known Visitors, Companies, People only segment. The person view ("CRM contact"
      box, matched Known Visitors row) can't be seen in production until a real person clicks; staging covered it on 12-15.
- [x] CRM: the lead behind 6665 was never credited (0 clicks, no task, no note). Its job judges each visit once.
- [x] Staging removed (containers, volume, network, images, /opt/staging/matomo-burst).
Rollback: retag the pre-burstfix image as aspendora/matomo:local and recreate matomo-web.

### 2026-12-26 ~17:50 CST: data-centre bots labelled within 10 minutes, unnamed networks by owner (Lacy: "do it")
- Why: networks were named once a day and 1,361 of 3,103 had no reverse DNS, so their bots stayed in People only.
- [x] AspendoraCompanies 1.1.0: NetworkOwner (Team Cymru DNS, prefix only), column asn_org, Resolver caps (100 owners / 90 s
      per run, recently seen networks first); AspendoraIdentity's 10-minute job calls it before labelling.
- [x] Checks: unit 4/4 + 9/9, php -l, PSR-12 (only Matomo's required Updates_1_1_0 class name). Staging copy: 111 visits newly
      labelled over 30 days, all under 10 s, none with a user id or conversion; repeat run changed nothing.
- [x] Prod: backup-pre-netowner-20261226-234838.sql.gz, image aspendora/matomo:pre-netowner-20261226-234838; the staging-tested
      image was deployed, recreated 17:48:39 CST, answering 17:48:42; `core:update --yes` applied 1.1.0.
- [x] Backfill: 700 owners, then --days=30 → 114 visits re-tagged. The other old networks drain at 100 per run; visits older
      than 30 days were not relabelled.
- Gotcha: plugin updates apply on the first web hit or `core:update`; before that the lookup logs an error and is skipped.
- [x] Staging removed.
Rollback: retag the pre-netowner image as aspendora/matomo:local and recreate matomo-web; the extra column is harmless.
