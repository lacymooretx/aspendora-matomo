# CRM email-link clicks in Matomo (AspendoraIdentity 1.2.0)

**Live since 2026-12-15 00:15 CST.** Rollback image `aspendora/matomo:pre-crmlinks-20261215-061358`.

**Why:** Lacy, 2026-12-14: "when someone clicks on a link from our crm, we need to be able to tie that back into our
analytics app along with the company name and other relevant info." The CRM side (link codes and the lookup) is
Phase 1 in `~/code/aspendora-crm-main/docs/analytics-link-identity.md`. This is Phase 2, the Matomo side.

## How it works
1. Every aspendora.com link in a CRM sequence email has `utm_source=crm` and `utm_term=<code>`. The code is the
   lead's or contact's random link code: `c` plus 10 of `a-z0-9`. Matomo keeps `utm_term` as the visit's
   **campaign keyword**. The CRM's own click job reads it from there, so nothing here strips or renames it.
2. **bundle.js** (consent-gated like all identity capture) turns the code into the user id `crm:<code>`, but only
   after a **human signal**: a pointer, key, touch, scroll or wheel event, 8 s with the page visible, or a second page
   in the same tab. The id is stored in `asp_uid` like any identity, so later visits on that device are
   stitched to the same person.
3. **Job** `aspendora-identity:crm-links` runs from host cron every 10 minutes (`deploy/cron/aspendora-crm-links`),
   with an hourly plugin task as a fallback. Each run looks at the last 3 days:
   - finds visits with a `crm:` user id, or a campaign visit whose keyword is a code;
   - classifies each one as **person / scanner / pending** (`CrmLinkCode::classify`, see below) and stores the
     verdict in `matomo_aspendora_crm_visit`;
   - looks up codes that have a person visit and are new or more than 24 h old, through the CRM entry point
     `AspLinkCodeLookup` (≤ 50 per call; header `X-Asp-Key` = env `ASPENDORA_ESPO_BRIDGE_KEY`). Results go to
     `matomo_aspendora_crm_link`, whitelisted fields only;
   - writes four **visit custom dimensions** on person visits: *CRM company*, *CRM industry*, *CRM lead
     status*, *CRM owner*. It clears them again if a visit stops qualifying, then invalidates the affected
     report days so the next archive run picks them up.
4. **Where you see it**
   - **Visitor log:** a "CRM email click" line with name (linked to the CRM record), title, company, industry,
     city, status, owner and sequence. Scanner visits show "CRM email link opened by a mail scanner".
   - **Visitor profile:** a "CRM contact" box.
   - **Visitors → Known Visitors:** CRM name, company, title, status and owner, with Source = "CRM email".
   - **Visitors → Companies:** the CRM company wins over the reverse-IP guess for that visit (Source = "CRM").
   - **Visitors → Custom Dimensions** reports, and **segments** `dimension1..4` ("CRM company" etc.).
   - **Live API** (`Live.getLastVisitsDetails`): `crmLinkQuality` (person/scanner/pending), `crmLinkReason`, and
     for person visits `crmLink` {name, company, title, industry, city, state, status, isClient, lifecycleStage,
     score, scoreBand, owner, brand, sequence, crmUrl}. The CRM can read the verdict here instead of keeping its
     own copy of the rule.

## Person or scanner
Mail security gateways open every link in an email **and run JavaScript**. On 2026-12-14 one code had 70 visits
from 61 networks in four hours, almost all AWS/GCP, 0 seconds and 1 page. Rules, in order (kept compatible with
the CRM's `MatomoClickService::classify()`, aspendora-crm-main 2e2cdfd5f3, plus the cloud-network rule):
1. More than 3 visits on one code within 10 minutes → scanner (burst), all of them.
2. Data-centre network (AWS, GCP, Azure, mail-security vendors…, from the resolved org or rDNS of the /24) → scanner.
3. `crm:` user id (bundle.js saw a human signal) → person.
4. ≥ 10 s on site, or ≥ 2 page views → person.
5. Not qualified yet and last action < 30 min ago → pending (rechecked next run).
6. Otherwise scanner. A real person who bounces at once is lost; that is the accepted cost.

Production dry run on 2026-12-14 data: 103 coded visits → 2 person (c2l1raf10or, cj9xsd9g6h0), 101 scanner,
identical to the CRM's verdicts.

## Privacy
- Stored from the CRM: name, company, title, industry, city, state, status, client flag, lifecycle stage, score,
  owner, brand, sequence and the CRM record URL. **No email address and no phone number**, by decision (Lacy,
  2026-12-14); `CrmLinkCode::sanitiseLookup()` whitelists fields even if the CRM ever sent more.
- A forwarded email clicked by someone else is credited to the original recipient (same rule as the CRM).
- Device-level identity (`crm:` user id) needs analytics consent, like every identity in bundle.js. The landing
  visit's campaign keyword is recorded by Matomo regardless of consent (as before), and the server-side job
  enriches that one visit.
- `matomo_aspendora_crm_visit` rows are pruned after 400 days. Matomo's GDPR tools do not know about the two
  tables: to forget a person, delete their code from both.

## Run / test
```bash
# on docker-apps
docker exec -u www-data aspendora-matomo-web ./console aspendora-identity:crm-links --dry-run   # classify only
docker exec -u www-data aspendora-matomo-web ./console aspendora-identity:crm-links -v          # real run, per visit
docker exec -u www-data aspendora-matomo-web ./console aspendora-identity:crm-links --days=30   # backfill
tail /var/log/aspendora-crm-links.log
```
Unit tests (pure rules): `plugins/AspendoraIdentity/tests/Unit/CrmLinkCodeTest.php`. The repo has no local PHP:
run them with `php:8.4-cli` and a PHPUnit phar, bootstrapping only `CrmLinkCode.php`.

**See a click:** open a CRM email link to aspendora.com on a test lead, scroll or wait 8 s (accept the cookie
banner if you want the device remembered). Within 10 minutes the visit shows in Visitors → Visits Log with the
"CRM email click" line, and in Known Visitors and Companies. Don't click real leads' links.

## Files
`plugins/AspendoraIdentity/`: `CrmLinkCode.php` (rules), `CrmLookupClient.php`, `CrmLinks.php` (job),
`Commands/SyncCrmLinks.php`, `VisitorDetails.php`, `ProfileSummary/CrmContact.php`, `templates/_visitorDetails.twig`,
`templates/_profileSummary.twig`, `Updates/1.2.0.php` (tables), `API.php` (Known Visitors);
`plugins/AspendoraCompanies/API.php` (CRM company wins); `bundle.js` (`initCrmLink`); `deploy/cron/aspendora-crm-links`.

Env: `ASPENDORA_ESPO_URL`, `ASPENDORA_ESPO_BRIDGE_KEY` (already on the container). `ASPENDORA_CRM_LOOKUP_URL`
optionally overrides the lookup base URL (staging stub).

## Rollback
- Code: retag the pre-deploy image (`aspendora/matomo:pre-crmlinks-<date>`) as `aspendora/matomo:local` and
  recreate `matomo-web` (`--force-recreate --renew-anon-volumes`). The 1.2.0 tables are harmless if left.
- Stop the job: `rm /etc/cron.d/aspendora-crm-links`.
- Hide the dimensions: Administration → Websites → Custom Dimensions → deactivate the four "CRM …" dimensions.
- Remove data: `DROP TABLE matomo_aspendora_crm_link, matomo_aspendora_crm_visit;` and
  `UPDATE matomo_log_visit SET custom_dimension_1..4 = NULL` for the four indexes (check the index of each first).
