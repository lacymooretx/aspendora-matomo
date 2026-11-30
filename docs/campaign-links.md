# Campaign links and QR codes

How we build trackable links (print, QR codes, email signatures) for www.aspendora.com (Matomo site 1).

## Business-card QR codes (2026-10-15)

Each person's card points to the free scan, tagged with their own name:

```
https://www.aspendora.com/free-security-check/?utm_campaign=business-card&utm_source=qr&utm_medium=print&utm_content=<person>
```

- **Use `utm_*`, not `mtm_*`.** The site forwards only `utm_*` (plus gclid/fbclid/msclkid) to the CRM intake (`window.__aspUtm` in the site layout → n8n `crm-lead-intake` → Lead `utmSource/utmMedium/utmCampaign/utmContent`). Matomo reads `utm_*` natively too, so one set of tags feeds both.
- Keep `utm_campaign=business-card` identical on every card so they roll up into one campaign.
- `utm_content` is the person: lowercase, no spaces (`lacy`, `john`).
- Generate: `qrencode -l M -m 4 -t SVG -o qr-business-card-<person>-scan.svg "<url>"` (SVG for print;
  add `-s 20 -t PNG` for a raster copy). Print at least ~0.8 in / 2 cm square with a white margin.
- the page has no redirect that strips the query (checked 2026-10-15).

Reports: Acquisition › Campaigns › `business-card` (content = person); Goals › "Free Security Check lead".

## Goal: Free Security Check lead (site 1, idgoal 1)

- Created 2026-10-15 via `Goals.addGoal`.
- Matches event name exactly `Free Security Check` (case-sensitive), once per visit.
- The event (`Lead form` / `submit` / `Free Security Check`) is fired by the website's scan script
  (`/_astro/index.astro_…js` on `/free-security-check/`) only after the CRM intake webhook accepts the lead.
  If the website renames the lead magnet, this goal stops matching. Update the pattern to the new name.
- Rollback: `Goals.deleteGoal&idSite=1&idGoal=1`.

## 2027 chamber-guide ads (2026-10-15)

Quarter-page horizontal ads in the Deer Park, La Porte-Bayshore and Pasadena chamber guides (Town Square Publications).
Art was sent to the publisher on 2026-10-15, so these links are **fixed**: don't "correct" them.

```
https://www.aspendora.com/free-security-check/?utm_source=print&utm_medium=qr&utm_campaign=chamber-<guide>-2027
```

- `<guide>` = `deerpark`, `laporte` or `pasadena`.
- **These ads don't follow the convention above.** Source and medium are swapped (`source=print, medium=qr`), and the
  guide is in the campaign name, not in `utm_content`.
- Each guide therefore shows as its own campaign: Acquisition › Campaigns › `chamber-deerpark-2027` / `chamber-laporte-2027`
  / `chamber-pasadena-2027`. To see them together, segment on campaign name starting with `chamber-`.
- **CRM normalises the pair (2026-10-15):** the website lead intake (n8n `Website Forms → EspoCRM Lead`, source
  `~/code/aspendora-website/n8n/crm-lead-intake.js`) rewrites `source=print + medium=qr` to `source=qr + medium=print`
  before saving the Lead. CRM leads from the ads therefore match the business cards. **Matomo still shows the raw
  swapped values**, because the normalisation happens only in the CRM intake.
- Future print pieces should use `utm_source=qr&utm_medium=print`, with the variant in `utm_content`.
- Art and build: `~/code/aspendora-website/marketing/print/chamber-guides-2027/`.

## CRM emails and the security report (2026-10-15)

Links from CRM-sent email back to the websites carry `utm_source=crm&utm_medium=email`:

| Source | utm_campaign | utm_content |
|---|---|---|
| Cyber Tip newsletter templates | `cyber-tip` | issue date (`2026-10-20`), `master` on the master template |
| Speed-to-Lead email | `speed-to-lead` | `new-website-lead` |
| Security report page "Book a 15-minute call" | `security-report` | `book-call` |

- **Automatic since 2026-10-15:** the CRM tags these links every time an email template is saved (hook `Hooks/EmailTemplate/UtmTags`, logic
  `Tools/Email/UtmTagger` in `~/code/aspendora-crm`). The tags come from the template name split on " — ": the first part is the
  campaign and a date (or the second part) is the content. Copy the Cyber Tip MASTER, rename it `Cyber Tip — <date> — <title>`, save,
  and its links switch from `utm_content=master` to the date. Links with someone else's `utm_source` are left alone.
- Only `href` links to aspendora.com and aspendoracompliance.com are tagged. Images and `{optOutUrl}` are left alone.
- The existing 11 templates were first tagged by a one-off script (backup: `/opt/services/backups/aspendora-crm-email-templates-pre-utm-20261015-203941.sql`). The hook keeps all templates tagged from now on.
- Report-page tagging is in code: `~/code/aspendora-crm` `ReportPage::withUtm`.
