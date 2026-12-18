# The privacy notice

> **Law cited here is listed with its source in [`legal-sources.md`](legal-sources.md).** Article numbers are named in the text; the link goes to the act, because EUR-Lex article anchors do not survive consolidation.


Canonical. Covers `/privacy` (`web/templates/pages/privacy.html.twig`) and its
text, one file per language: `web/translations/privacy.<locale>.yaml` (domain
`privacy`, all five locales).

**One file per language, outside the in-site translation system** (owner
2026-10-09). The notice is not part of the `messages` domain, so it cannot be
proposed, overlaid or marked in translate mode (translations.md §6.2). Every
change goes through git, so the history of `privacy.<locale>.yaml` is the
record of every change to the notice in that language, line by line, with its
date and reason; the page links the history of its own language's file
(`LegalPagesSourceTest`). The same file can be offered as a download later.

Related: [security-architecture.md](security-architecture.md) for the CSP host
list this page mirrors, [account-and-auth.md](account-and-auth.md) for deletion
and secret material, [media-storage-architecture.md](media-storage-architecture.md)
for storage and backups, [contact-and-support.md](contact-and-support.md) for the
legal identity block and the address the page points at.

## 1. Why this exists

The page is the public face of GDPR Article 13. A notice is only worth anything
if every sentence in it is checkable against the running system, so this
document records **where each claim comes from** and **what has to change with
it**. The failure mode is not a missing page; it is a page that was true in
August and is quietly false in November because a host was added to the CSP and
nobody thought of `/privacy`.

## 2. Source of truth for every claim

| Claim on the page | Where it is true | Breaks when |
|---|---|---|
| Processor list (Hetzner, Scaleway, Proton) | infra, plus `media-storage-architecture.md` 2 and 4 | a provider changes |
| Nothing but a licence stamp is written into a photo | `App\Media\XmpRights` | a name or any other field is ever added to the packet |
| A private profile shows no name at all | `PhotoPageController::attribution()` | attribution ever falls back to something other than `''` |
| Turning a profile off takes the name down at once | same, resolved per render; no controller sets `Cache-Control` | a photo page is ever given a shared cache |
| An account unused for 24 months is deleted, after warning emails that each name the date, and one sign-in keeps it (`privacy.retention_account`; terms `suspension_dormant`). The pages say "more than once" and give no schedule (owner 2026-10-10: every detail on the page is a promise to keep updated); the ladder is three emails, at 12, 22 and 23 months (`DormancyLadder::NOTICES`) | `App\Account\DormancySweep` and `DormancyLadder` (`app:accounts:dormancy --force`, a daily timer on the worker host; account-and-auth.md §6.5) | the ladder drops below two emails or stops naming the date, or the timer is not installed (then nothing is deleted for silence and the sentence overstates) |
| Messages about a rider's contributions kept while the account exists and deleted with it, with the rider's rejected and withdrawn contributions; approved ones stay without a name; a held one stays with its messages (`privacy.retention_messages`) | `App\Moderation\ContributionDeletionHook` on `UserDeletionService::purge()`; no sweep deletes them by age (moderation-and-contribution.md §8) | a time-based sweep is added back, or a deletion path skips the hooks |
| Statements of reasons are stored as messages, kept while the account exists and deleted with it, in the data export, and emailed; one about the account goes by email only (`privacy.retention_messages`, `privacy.rights_portability`, `privacy.why_legal`) | `App\Moderation\StatementOfReasons`, stored under the `_statement` body param of the decision's message or as a `statement_of_reasons` message on channel `statement` (`MessageService::sendSystem()`, `::sendStatement()`); no sweep touches that channel; `ContributionDeletionHook` deletes every message addressed to the rider; `DataExportService::messages()` exports `body_params`; `StatementOfReasonsMailer` emails each one; account decisions call the mailer alone (content-reports.md §7) | a statement is stored outside `user_message`, a sweep deletes the `statement` channel by age, the export drops `body_params`, or an account statement starts being stored |
| A suspension keeps its start, end, ground, facts as sent and the deciding administrator on the account until a later suspension replaces them or the account is deleted; the administrator link is cleared when that account is deleted; the export holds all but who decided; the admin log holds the account, the ground and the end, never the facts or the address (`privacy.retention_suspension`) | `User::suspend()`: `suspended_until`, `suspended_at`, `suspension_ground`, `suspension_facts`, `suspended_by` (FK `ON DELETE SET NULL`, `Version20261009050000`); `DataExportService::account()` selects the first four; `UserAdminService::suspend()` audit note `until <date> UTC · ground=<ground>` on the target row (account-and-auth.md §6.8) | a suspension column is added, the export gains `suspended_by` or loses a column, or the audit note gains the facts or an address |
| A removal for a breach reads the address before the purge and uses it once, after, for the statement; if that mail fails, the address is kept with the statement until an administrator sends it again or discards it, then both are deleted (`privacy.retention_account`) | `UserAdminService::removeAccountForBreach()` holds the address in a local variable through `UserDeletionService::purge()` and hands it to `StatementOfReasonsMailer::send()`; on failure `App\Moderation\UnsentStatements` stores it in `unsent_statement` (resend or discard on /admin/unsent-statements deletes the row); the audit note is `Removed account #<id> · ground=<ground>`; a transport failure logs the reference, the decision and the error, not the address | the address is written anywhere else (the audit log, a log line), or an unsent row outlives its resend or discard |
| Mail kept 24 months after a thread ends | policy, owner 2026-08-27 | the mailbox policy changes |
| Contact-form messages deleted 24 months after they were answered or closed (`privacy.retention_mail`) | `App\Support\ContactMessageRetention`, daily in `app:media:gc` (contact-and-support.md §4) | the sweep stops running, or its clock stops being `updated_at` on an answered or closed message |
| A bug reporter's address deleted 24 months after the outcome, kept while the bug is open (`privacy.retention_bugs`) | `App\Support\BugReporterEmailRetention`, daily in `app:media:gc` (contact-and-support.md §5) | the sweep stops running, or it touches an open report |
| Traffic summaries are sent only when the rider sends them from Scout's review. The page gives this as one short paragraph with the promises only (owner 2026-10-10: an optional study, no field-by-field detail on the page): measured values per road, a rough time, no GPS track, nothing near start or end, nothing that names the rider, anonymous totals only, and that a stretch tag sends its stretch of the ride. The full detail is this row. A line holds, per road piece: the way id and region, the direction, the label (cycle path, lane or road), the part of the day, the day type (workday or weekend), the quarter, a day group standing for at least four dates (never the date), distance, radar-on time, passes, `nearby` (cars beside a cycle path, instead of passes), the rider's average speed, car speed bins, and dedupe block codes (the page calls them "check values made from the ride"). Never the ride file, a GPS track, or anything within 500 m of its start or end, and no rider; lines wait encrypted until their road has enough rides, then join plain totals (`privacy.collect_contribute_traffic`, `privacy.banner_body`). The page gives the rule and examples, not the full list (owner 2026-10-10): the road piece and the direction, what was measured "such as" distance and passes, and time kept coarse, "a part of the day instead of the hour, and a group of dates instead of the date"; this row is the full list. The parts of the day are night, morning rush, day, evening rush and evening. Curators see one band per road, quiet, moderate or busy (traffic-measurements.md §4.4); the page says "a rough level per road, such as quiet or busy". The page promises to change first only when Scout sends a new kind of data, not for every new Scout feature | `assets/lib/traffic-ride.js` builds the lines in the browser; `TrafficLine` refuses track-shaped keys; `TrafficPool` seals each waiting line with AES-256-GCM (`TrafficCipher`) under a random id and releases a road's block whole, up to 1000 lines per release; `TrafficStore` keeps HMAC dedupe codes and the plain totals (traffic-measurements.md §3, §4) | a field carries a position, a date or a time finer than a part of the day, a line or total gains anything naming a rider, a new kind of data is sent (a new measurement of the same kind is covered by the examples; record it in this row), curators see numbers instead of a band, or lines skip the waiting room |
| A waiting line is deleted once it joins the totals; the totals hold no rider, so nothing in them is deleted with an account (`privacy.retention_traffic`) | `TrafficPool::releaseOne()`, `TrafficStore::addToTotal()` (traffic-measurements.md §4.3, §4.7); `TrafficAccountDeletionTest` | a table gains anything naming a rider |
| A felt-safety mark is sent only when a signed-in rider marks a road on the map. It holds the road (way id, label, region), the part of the day, the day type (workday, or weekend and public holiday), the quarter (this one or one of the three before) and safe or unsafe: never the hour, the date or anything naming the rider; the account limits how often and is not stored with the mark. Several roads may go with one answer (Ctrl+click): they arrive together, then each road waits on its own. Marks wait encrypted until enough riders marked the same road for the same time; then only curators see safe, mixed or unsafe (`privacy.collect_road_safety`, `privacy.banner_body`) | `assets/lib/road-safety.js` (`markPayload()`); `SafetyMark` refuses track-shaped and unknown keys; `SafetyPool` seals each mark with AES-256-GCM under the `safety-enc` key and a random id; `SafetyDisclosure` shows bands only (traffic-measurements.md §10) | a mark gains a position, a date or a time finer than a part of the day, a pool row or count gains anything naming a rider, or curators see counts instead of a band |
| A waiting mark is deleted once it joins the counts; the counts hold no rider, so nothing in them is deleted with an account (`privacy.retention_road_safety`) | `SafetyPool::releaseOne()`, `SafetyStore::addToTotals()` (traffic-measurements.md §10); `TrafficAccountDeletionTest` | a table gains anything naming a rider |
| A content reporter's or photo requester's address deleted 90 days after the decision, kept while open and under legal hold (`privacy.retention_reports`) | `App\Support\ReportContactRetention` and `MediaTakedownService::purgeExpiredContacts()`, daily in `app:media:gc` (content-reports.md §10) | either sweep stops running, or the 90 days change |
| DSA Art. 18 recipient: the competent law-enforcement or judicial authority of the country concerned, or of the Netherlands when that is unclear; what we give: the curator's description, the reference, the dates, where it appeared, and the poster's account id, display name, email address and sign-up date; the material only on request; legal basis GDPR Art. 6(1)(c). The DSA is named without a link, since every eur-lex link on the page must open a GDPR article (`privacy.share_authorities`, `privacy.why_legal`). The recipient, the fallback authority and the legal basis are on the page in full; what we give is a rule with examples ("such as what the curator saw, where it appeared, and the account details we hold for whoever posted it, for example the display name and email address"), and this row and operations.md §7 are the full list (owner 2026-10-10) | operations.md §7 ("Which authority", "What we send"); `MediaEscalationService`, `ModerationService::escalateSubmission()` hold the material; the notification itself is made by hand outside the application. Europol is not named: operations.md §7 lists no Europol channel and uses the Dutch police under Art. 18(2) | operations.md §7 changes what is sent or the fallback authority, or a channel that sends data automatically is built |
| The Art. 18 record (when, which authority, its reference, who recorded it) stays on the held photo or submission while that row exists; the material is kept until the authority lets it go; a content-free admin log line (reference and authority) has no end date; the recorder's id is cleared when that account is deleted (`privacy.retention_authorities`) | `AuthorityNotifications::recordPhoto()` / `::recordSubmission()`: `authority_notified_at`, `authority_notified_by_id`, `authority_name`, `authority_reference` on `media_upload` and `submission` (`Version20261009060000`), admin log actions `photo_authority_notified` / `submission_authority_notified`; `MediaDeletionHook` and `CatalogDeletionHook` null `authority_notified_by_id`; the hold blocks every deletion path (photo-uploads.md §6d, operations.md §7) | the record gains material, the admin log line gains anything but the reference and the authority, or a deletion path can reach a held row |
| The base location is stored as a random point "up to about 2.5 km" from the picked point, with the place name chosen with it and the regions and countries the radius reaches; it tailors only what the rider sees: the map view, the best-of page's and the ballot's default region (`privacy.collect_account_base`) | `App\Service\BaseLocationJitter` (uniform over a 2.5 km disc), applied by `BaseLocationService::apply()` to a new point only (a point equal to the stored one is kept, so a radius-only change does not move it again), then rounded to `User::BASE_COORD_DECIMALS` (2), which can add a few hundred metres: hence "about". `base_place`, `base_region_ids`, `base_country_codes`; read by `MapController`, `PageController` (best-of), `BallotController`, `ProfileController` (curating invitation) | the radius or the rounding changes, a save path writes the picked point without the shift, or the point is used for anything another rider sees |
| Scout tags are sent from the same ride review, each one an ordinary contribution; tags and traffic are both optional per ride. A tag sends its spot (draggable before sending), its name and details, any photos, and `observedAt`, the time it was set, of which the server keeps only the date; a stretch tag (letter A) also sends `segment`, the slice of the ride between the two ends the rider picked (`privacy.collect_contribute_traffic`, `privacy.banner_body`) | `assets/map/scout-review.js` (`sendTag()` body; `setStretchEnd()` and `sliceTrack()` for the slice), `ScoutIntakeController::tag()` (`ClosureExpiryService::observedDate()` keeps `Y-m-d`), scout-bundle.md | a step sends without the rider's action, the server keeps a finer time than the date, or a tag sends more of the ride than the picked stretch |
| The data export is limited, only against abuse; the page states no number, as public copy states no limits (owner 2026-10-10). The limit is 3 a day (`privacy.rights_portability`) | `rate_limiter.yaml` `data_export` (account-and-auth.md §11) | the limit is used for anything but stopping abuse |
| The export leaves out a reporter's own words on a report about the rider's photo, and the ground of such a report while a curator has not decided, and a curator's escalation note while the photo is held (`privacy.rights_portability`) | `DataExportService::withoutOthersWords()` (GDPR Art. 15(4) for the reporter's words; the pending ground and the hold note for the reason in content-reports.md §7); pinned by `DataExportTest` | the export starts carrying `takedown_reason` of a third-party report, or a pending report's or a held photo's note |
| Outside the EEA: Proton (Switzerland, adequacy decision) for the mailbox, Esri (United States) only when the satellite view is on, Mapillary images through Meta's worldwide network only when the street view is open; the server sends Esri nothing. Server-side calls that carry no personal data (Google Safe Browsing gets a link, GitHub a published bug's public text that names nobody) are not on the page: a privacy notice names recipients of personal data (owner 2026-10-10) (`privacy.transfers_body`, `privacy.browser_services_post`). The copy counts no services ("a handful", "each one named above") so it stays true when the list changes | processor table above; `security-architecture.md` 2.3; section 3 below | a server-side call to a host outside the EEA, a new processor outside it, or a new browser host outside it |
| Our server asks OpenStreetMap whether a curator applicant's username exists and how many edits it has (the username is optional; the page also says it may later let us send the rider's additions back to OpenStreetMap in their name, only with their permission, which no code does yet), so OpenStreetMap sees our server's address and that username, already public there (`privacy.h3_server_services`, `privacy.server_services_body`). The other server-side calls carry no personal data and are not on the page (owner 2026-10-10): Google Safe Browsing gets only a link, to warn curators (`App\Catalog\Links\SafeBrowsing`, off while `SAFE_BROWSING_KEY` is empty); GitHub gets a published bug's public title and text, which name nobody (rulebook RB-BUG-07, refused by `GitHubIssues::open()` when they hold the reporter's address or account name) | `App\Community\OsmUserVerifier`; `App\Catalog\Links\SafeBrowsing`; `App\Support\GitHubIssues` (two fields only) | a server-side call starts carrying personal data (then it goes on the page), or OpenStreetMap is asked for more |
| Use counters and coded addresses: signed in, counters key on the account; anonymous, most key on a keyed hash of the IP address; the content report form, the public API, coverage data, the bulk export downloads and the proof-of-work challenge key on the raw address; sign-in throttling is hashed by Symfony. Counters expire on their own, at the latest two days after the last hit (a sliding window lives up to two intervals; the longest interval is one day). A keyed IP hash is also stored with a content report (`content_report.reporter_key`), a photo report (`media_upload.takedown_reporter_hash`) and a bug report (`bug_report.ip_hash`), kept as long as the report; and with a contact message (`contact_message.ip_hash`), deleted with it within 24 months (`privacy.collect_auto_ratelimit`, `privacy.retention_ratelimit`). The page names examples, not the full list (owner 2026-10-10): raw-address counters "such as the ones on the report form, the public API and downloads of the bulk export", stored codes "with some things you send us, such as a report or a contact message", and the retention rule "as long as that does", with the report and the contact message as its two cases; this row is the full list | `App\Security\PseudonymousKey`, `FormGuard::key()`; raw `'ip-'.$ip` keys in `ContentReportController`, `PublicApiController`, `ThirdPartyBudget`, `FormChallengeController`; the nginx `limit_req` zone on the export files (next row); `rate_limiter.yaml`; Symfony `SlidingWindow::getExpirationTime()`; `ContactMessageRetention` | a limiter gains an interval longer than one day, or a stored hash outlives its row (a new raw-IP key or a new stored hash is covered by the examples; record it in this row) |
| The bulk export's downloads are counted against the address itself, by nginx on the web frontends, in nginx's memory only: the count is never written to Redis, a database or a file. The count itself runs down to nothing within the limit's own window (in dev, a burst of 30 refilled at one a minute: half an hour). nginx frees the entry, which holds the address and the time of its last request, when a later request to the export finds it run down (up to two entries per request), when the zone needs room, or on a restart; a reload keeps it. On a quiet export an emptied entry can therefore sit in memory longer than two days, unread and never written anywhere; the page says so: this counter is the exception to the two days, cleared when a later download needs its place or the server restarts (`privacy.retention_ratelimit`, 2026-10-10). The request lines nginx logs (the access log, and its error-log line when it refuses a request, which names the address) are server logs under `privacy.collect_auto_technical` and `privacy.retention_logs`. The page names the export among the raw-address counters and states no limit (`privacy.collect_auto_ratelimit`, `privacy.retention_ratelimit`). The export itself stores nothing about who downloads it, and the app never sees a file download | nginx `limit_req_zone $binary_remote_addr` on the location that serves `/data/export/<stamp>/<file>` from the bucket: `developers/docker/nginx/app.conf` in dev, the frontends' own nginx config in production; no PHP route serves the files (`BulkExportControllerTest::testTheAppHasNoRouteForASnapshotsFiles`) (api-strategy.md §3.1) | the count moves out of nginx's memory (to a shared store, a file or a log of ours), it keys on something more than the address, or downloads are logged against a person |
| Bug reports hold the text, steps, up to three screenshots, page address, browser string, viewport, build, locale, the account if signed in, an optional email address and a keyed IP hash; a curator may publish one on `/known-issues` and as a GitHub issue, carrying only a public title and text the curator writes (`privacy.collect_contribute_bugs`, `privacy.retention_bugs`). The page names what was written, the screenshots, "technical details that help us find the fault, such as the address of the page you were on and your browser", and the optional email address; this row is the full list | `App\Support\Entity\BugReport`, `GitHubIssues`, `templates/pages/known_issues.html.twig` (contact-and-support.md §5, §9) | a published issue carries anything from the private row |
| Curator applications hold country, region or area, the about text, an optional link and OSM username, and the OSM lookup's result (exists, changeset count); country requests hold the country, region name, willingness to curate and a note (`privacy.collect_contribute_curator`). The page says "what you fill in" with examples and names the OpenStreetMap lookup in full, because that data comes from elsewhere (GDPR Art. 14); this row is the full list | `App\Community\Entity\CuratorApplication`, `CountryInterest`, `OsmUserVerifier` (moderation-and-contribution.md §11) | the lookup sends more than the username or brings back more than existence and the edit count (a new form field is covered by "what you fill in"; record it in this row) |
| "I rode this" marks hold the route, the account, the bike type and the date; a route shows only the count (`privacy.collect_contribute_rode`) | `App\Catalog\Entity\RouteRide`, `RouteCommunityService` | a list of riders is shown anywhere |
| Settings: language, units, date and time format, map theme and mode, bike types and riding styles, closed hints, `age_confirmed_at`, `last_login_at` (the dormancy clock) (`privacy.collect_account_prefs`). A public profile shows the display name, country, join month, bike types, riding styles, contribution counts (places, edits, photos, checks, translations) and proposed routes (`privacy.collect_account_displayname`, `privacy.collect_contribute_profile`); there is no bio or links field. The page gives each as a rule with examples ("what you choose in your settings, such as ..."; a profile page "that shows things such as your country, your contribution counts and the routes you proposed") and names the two dates in full; this row is the full list (owner 2026-10-10) | `App\Entity\User`, `DataExportService::account()`, `templates/profile/public.html.twig` | a stored user field is added that is not a setting, or the public profile starts showing something that is not a profile detail (a new setting or profile detail is covered by the examples; record it in this row) |
| The mailing list (owner 2026-10-10: one name for every news list, including a later one for people without an account; the page says "for example with the setting in your account") has a cadence the rider chooses in settings; the notice names one choice as an example ("big news only") and states no frequency cap, because no code enforces one (`privacy.why_updates`). The choices are big news only and every update | `App\Account\UpdatesCadence` (the caps live in the consent wording `settings.updates_cadence_*`, not in a sender) | a sender is built that enforces the ceilings: then the notice may state them |
| Error reports come from the server only, hold no IP address and no user, and stay on our own machines, named in the Hetzner row of the processor table. They hold what an ordinary form or request sent (up to 10 KB), so a fault can be replayed locally and abuse read (owner 2026-10-10), with every secret field hidden; the forms with personal content send nothing of their body or query. The page states that rule and names examples (signing in, the account, messages), never the full list (owner 2026-10-10: every detail on the page is a promise to keep updated); the list is `SentryRequestScrubber::PERSONAL_ROUTES`. Deleted within 90 days (`privacy.collect_auto_errors`, `privacy.retention_logs`, `privacy.share_selfhosted`, `privacy.pr_hetzner_what`, `privacy.pr_hetzner_sees`) | `config/packages/sentry.yaml` (`send_default_pii: false`, `max_request_body_size: medium`, `before_send: SentryBeforeSend`), `App\Support\SentryRequestScrubber` (`PERSONAL_ROUTES`, the secret-name pattern, and every header that can carry the visitor's address: the SDK strips X-Forwarded-For and X-Real-IP, the scrubber `Forwarded`, the other `X-Forwarded-*`, `CF-Connecting-IP`, `True-Client-IP`, `X-Client-IP`, `X-Cluster-Client-IP`, `Client-IP`; and every header that carries a credential is masked: `Authorization`, `Cookie`, the `PHP-Auth-*` headers Symfony adds for the staging Basic login, `X-Scout-Token`, and any header named like a token, secret, key or password), `RemoveSentryLoginListenerPass`; function arguments stay out of stack traces (`zend.exception_ignore_args=On`, infra); GlitchTip runs on the worker host at Hetzner in Germany (owner 2026-10-07), its event retention set to at most 90 days (infra); no browser SDK. Pinned by `ErrorReportPrivacyTest`, `SentryRequestScrubberTest`, `SentryBeforeSendTest` | a browser SDK is added, the rule changes (a form with personal content that sends its body breaks it, so a new one joins `PERSONAL_ROUTES`), the GlitchTip retention exceeds 90 days, or GlitchTip moves to a hosted service |
| Every GDPR article link opens that article, in the reader's language, and is named with its law (GDPR, AVG, RGPD, DSGVO) | links point at `https://eur-lex.europa.eu/legal-content/<LANG>/TXT/HTML/?uri=CELEX:32016R0679#art_<n>`; the bare regulation URL opens at the recitals, whose numbers repeat the articles' (recital 32 is consent, Article 32 security). Pinned by `ContentPagesTest::testEveryGdprArticleLinkOpensThatArticle` | a link is added to the bare URL, or without its law's name |
| Browser-contacted services | `security-architecture.md` 2.3, `connect-src` + `img-src` | a CSP host is added |
| Cookie names and lifetimes | `config/packages/framework.yaml` (session), `config/packages/security.yaml` `remember_me.lifetime` | either is configured differently |
| Account deletion is immediate | `App\Service\UserDeletionService::confirmDeletion()` | a real grace period is ever built |
| On deletion, gone: account details, messages, season votes (closed rounds keep their totals), curator applications, and rejected or withdrawn contributions. A country request stays only as an anonymous count: the row keeps country, region and date, and loses the account, the note and the offer to curate. Kept without any link to the account: approved and pending contributions, item confirmations, "I rode this" marks (except marks on a route the rider proposed, which never counted toward its rider count, `RouteCommunityService`, and are deleted), change history, bug reports, translations, licence consents. Approved photos stay credited to an anonymous rider unless the profile is public and the rider chose to keep the name (`keep_media_credit`) (`privacy.rights_erase`, `privacy.retention_messages`, `privacy.retention_contributions`, `privacy.retention_bugs`; terms `suspension_p2`). `privacy.rights_erase` and terms `suspension_p2` name examples of what goes and what stays and point to the retention bullets, which name each kind with its period; this row is the full list (owner 2026-10-10) | the `UserDeletionHookInterface` hooks run by `UserDeletionService::purge()`: `ContributionDeletionHook`, `MediaDeletionHook` (`MediaDisposalService::anonymizeFor()`), `SeasonVoteDeletionHook`, `TranslationDeletionHook`, `CommunityDeletionHook` (deletes curator applications; sets `country_interest.user_id`, `note` to NULL and `willing_to_curate` to false), `CatalogDeletionHook` (confirmations, "I rode this" marks (`route_ride`: unlinked, or deleted on the rider's own route), change history, contributions, curator columns), `SupportDeletionHook` (bug reports; a contact message or a content report keeps the address it came from for its own clock, 24 months after the conversation ends or 90 days after the decision, `privacy.retention_account`, `privacy.retention_reports`; proved daily by `app:privacy:erasure-check`), `BlogDeletionHook`; pinned by `AccountErasureTest` (account-and-auth.md §6.3) | a table that references a user is added without a hook, or a hook's outcome changes |
| Licence consents for photos and translations are kept indefinitely; account deletion removes the account reference (`privacy.retention_consent`). The page says "something ..., such as a photo or a translation", so another kind joining the ledger is covered | `App\Media\ConsentService`, `App\Translation\TranslationConsentService` (one ledger, photo-uploads.md §4, translations.md §4); `MediaDeletionHook` clears `consent_record.user_id` | a consent record is kept on other terms than indefinitely, or keeps more of the rider than the account reference |
| Backups roll off in at most 90 days | infra (restic to Scaleway), owner-confirmed 2026-08-27 | the restic retention policy changes |
| Server logs kept at most 90 days | infra, `operations.md` 2a | any log path is ever allowed to outlive 90 days |
| Server logs, full IP addresses included, are deleted within 90 days (`privacy.retention_logs`); the shorter full-address window and the shortening method are not stated | infra, owner-confirmed 2026-09-20 and 2026-10-09; operations.md 2a | a log, full address included, can live longer than 90 days |
| An account deleted for dormancy stays in the backups until they rotate out, at most 90 days, the same as a deletion the rider asks for (`privacy.retention_account`) | `App\Account\DormancySweep` deletes through `UserDeletionService`; infra (restic retention) | the backup retention changes |
| Photon receives what the rider types in a place search and the page language, plus, from the map search, the bbox and country code of the selected scope (for a "Near ..." area, the circle's box round its centre rounded to 0.1°, so the home area never reaches Photon; `CCScope.photonParams()`), and from the ride planner's start search, the middle of the map rounded to 0.1° (about 10 km); from the map search, the ride planner's start search, the contribution wizard and the base location field in settings (`privacy.bs_photon_what`, `privacy.bs_photon_sees`). The page gives the rule, "wherever you look up a place by name", with the map search and the settings field as examples; this row is the full list of callers | `assets/map/search-ui.js` (`runPhoton()`, `CCScope.photonParams()`), `assets/contribute/improve.js` (`geocode()`), `assets/settings/base-location.js`, `assets/map/plan.js` (`searchStart()`) | a request carries more than the query, the language, the scope's box and the planner's 0.1° map middle, or Photon is called for anything but a place search by name |
| TOTP secret AES-256-GCM, key outside the DB | `App\Doctrine\EncryptedStringType`, `ENCRYPTION_SECRET` | see `account-and-auth.md` 4 |
| Backup codes are keyed hashes | `User::hashBackupCode()` | |
| HSTS | nginx, `operations.md` 4 ownership table | |
| Uploads scanned, quarantined, EXIF stripped, re-encoded | `ClamAvScanner`, the private bucket (`MEDIA_S3_PRIVATE_BUCKET`), `PhotoProcessor` on the worker | |
| 2FA compulsory for elevated roles | `App\Security\LoginSuccessHandler` | |
| Strict CSP | `security-architecture.md` 2 | |
| Locate me reads the position in the browser, only on a tap, and sends it nowhere (`privacy.banner_locate`, its own paragraph in the banner) | `map-init.js` `locateControl()`: MapLibre `GeolocateControl`, one `getCurrentPosition`, no tracking; the position feeds only the camera and the dot. The tiles for the area the camera lands on then load from the basemap hosts in section 3, as they do for any pan, which is why the copy says so. `Permissions-Policy: geolocation=(self)` (`security-architecture.md` 2.1) | any request, log line or stored preference ever carries the position, or tracking is switched on |
| Everything a rider types and sends is kept, linked to the account (`privacy.collect_contribute_items`). The page gives the rule, "if you typed it and sent it, we have it", with three examples (a place, a vote, a message to a curator), owner 2026-10-10. The full list: places, climbs, routes, corrections, votes, on-the-spot checks, region and town texts, translations, content and bug reports, messages to curators | the deletion hooks of `UserDeletionService::purge()` (row above) and `DataExportService` are the inventory | something a rider sends is kept without a link to the account while it exists, or is published with that link where the page says it is not |
| We hold a line a rider rode only when they send it on purpose (`privacy.banner_body`). The page names two examples, a proposed route and a Scout stretch tag; any flow that stores a drawn or ridden line must be one the rider sends on purpose (owner 2026-10-10) | `ProposeRouteController` and `RouteProposalService` (the proposed geometry), `assets/map/scout-review.js` (`segment`, the row on Scout tags above); the ride check keeps nothing (`RideCheckController`) | a line is stored without the rider sending it, or the ride check starts keeping any of the file |
| Self-hosted analytics receives the page and technical details, and the IP address, which it does not store (`privacy.cookies_body`). The page names examples (the referrer, the screen size, the browser type), owner 2026-10-10; the Umami tracker sends the page URL and title, the referrer, the screen size and the browser language, and derives browser, operating system, device and an approximate location (country, region, city) from the request | `assets/js/analytics.js` loads the Umami script from `analytics.bikecoders.life` (security-architecture.md §2.2); the instance and its settings are infra | the analytics starts storing the address, sets a cookie, gives a visitor a persistent identifier, or moves off our own machines |
| We run as much as we can ourselves (`privacy.share_selfhosted`). The page names examples (the map data, the route planning, the photo storage and the error reports), owner 2026-10-10; the full list: the catalogue and coverage data, routing and elevation (Valhalla, `/height`), photo storage, usage statistics (Umami) and error reports (GlitchTip), all on our own machines | the processor table and the browser-services table in section 3 | one of the examples moves to an outside service (then it gets a row in section 3 too) |

## 3. The two "who sees my data" tables

Split deliberately, because the two groups answer different questions and carry
different obligations.

**Processors we appoint** (`privacy.pr_*`). Companies acting on our
instructions under contract. Three rows, corrected by the owner 2026-08-27; the
copy says "the companies below", not a count:

| Who | Where | For |
|---|---|---|
| Hetzner Online GmbH | European Economic Area | Servers, database, photo storage, error reports. The servers are in Falkenstein, Germany, but the page names the EEA, as for Scaleway (owner 2026-10-07): the law asks whether data leaves the EEA, not for a town, and hosting may move inside the EEA without a new notice version |
| Scaleway SAS | European Economic Area | The email the site itself sends, and the nightly backups |
| Proton AG | Switzerland | The project mailbox: mail a person here reads and answers by hand |

Two things this table guards against:

- **The mailbox is a processor and is the easiest one to miss.** No code touches
  it, so it never appears in a grep of the repo, yet every person who writes to
  the address printed on the page has their message sitting in it.
- **Scaleway's row says "European Economic Area", not a city.** The exact
  Scaleway region is not yet confirmed. Both candidates are inside the EEA,
  which is the fact the law turns on, so the row is true as written.

Switzerland sits outside the EEA but under a European Commission adequacy
decision, which is why the Proton row needs no separate safeguard argument.

**Services the browser contacts directly** (`privacy.bs_*`). Not our
processors: the rider's browser fetches from them, so they see an IP address we
never send them. Four rows, and the list is **exactly** the third-party hosts
in the CSP, because nothing outside that policy can load at all:

| CSP host | Row |
|---|---|
| `tiles.openfreemap.org` | OpenFreeMap |
| `ibasemaps-api.arcgis.com` | Esri |
| `*.mapillary.com`, `*.fbcdn.net` | Mapillary (one row, Meta named in the cell) |
| `photon.komoot.io` | Photon |

Wikimedia Commons is not a row: a Commons photo is downloaded on the worker
and served from our own storage, so the CSP names no Wikimedia host and a
browser never contacts one (owner 2026-09-27). Esri is therefore the only row
outside the EEA, and `privacy.browser_services_post` names it alone.

`analytics.bikecoders.life` and `COVERAGE_CSP_HOST` are deliberately absent:
both are our own infrastructure, already covered by the analytics paragraph and
the processor table respectively.

**Services our server asks** (`privacy.h3_server_services`,
`privacy.server_services_body`). Not browser hosts, so not in the CSP: our
server calls them, and they see our server's address. Only OpenStreetMap is on
the page, because it is the only one that receives personal data (a username);
the others are listed here for completeness.

| Service | Called by | Sends |
|---|---|---|
| Google Safe Browsing (United States) | `App\Catalog\Links\SafeBrowsing`, only when `SAFE_BROWSING_KEY` is set | the link, nothing about who added it |
| GitHub (United States) | `App\Support\GitHubIssues`, when a curator publishes a bug | the public title and text the curator wrote |
| OpenStreetMap | `App\Community\OsmUserVerifier`, on a curator application | the username the applicant gave |

Whether `SAFE_BROWSING_KEY` is set in production is deployment config; the
page does not mention the check, since it carries no personal data.

**The drift rule.** Adding a third-party host to `security-architecture.md` 2.3
means adding a row here in the same change, in five locales. The CSP enumeration
is what makes this list complete by construction, and it is the only thing that
does.

## 4. The cookie table

Two rows, both read off a live response rather than off config:

| Cookie | Set by | Lifetime |
|---|---|---|
| `PHPSESSID` | `framework.session.name` is `%cc.session_cookie%`, PHP's default `PHPSESSID` in production (`services.yaml`) | browser session |
| `REMEMBERME` | `remember_me.name` is `%cc.remember_me_cookie%`, Symfony's default `REMEMBERME` in production | `security.yaml` `lifetime: 604800`, stated as 7 days |

The dev stack names them `CC_DEV_SESSION` and `CC_DEV_REMEMBERME` (`when@dev` in
`services.yaml`): a browser keeps cookies per host, not per port, so on
`localhost` another local app's `PHPSESSID` or `REMEMBERME` would replace ours
and sign the rider out. The dev names keep the words the page cache bypass
looks for (page-caching.md). Production uses the default names, so the
notice's cookie table stays true. `DevCookieNamesTest` pins both.

Two things the page says that are easy to get wrong:

- **When the session cookie appears.** Signing in sets it. Reading a public
  page sets no cookie at all, and that rests on two things together:
  `LocaleSubscriber` writes `_locale` only when `hasPreviousSession()` is true
  (`hasSession()` is true on every request once sessions are enabled, so it
  does not mean "this reader has one"), and the forms a signed-out reader can
  open use stateless CSRF token ids (`csrf.yaml` `stateless_token_ids`:
  `submit`, the default for Symfony forms, `authenticate` for sign-in,
  `bug_report` for the bug button on every page, and `content_report` and
  `contact_form` for `/report` and `/contact`).
  `ContactFormTest::testLookingAtTheFormStartsNoSession` pins the contact page.
  If either half is reverted, a first page view starts a session again.
- **`main_auth_profile_token`, `main_deauth_profile_token` and `sf_redirect`
  are the Symfony profiler's** (`SecurityDataCollector`), so they exist in dev
  and test only and must never be listed. Anyone verifying the page with curl
  against the dev stack will see them; that is not a finding.

Browser storage is disclosed alongside the table (`privacy.cookies_local_body`),
because the ePrivacy question is about storage on the reader's device and not
about the word "cookie". The copy names kinds, not keys, so a new preference
does not make it false:

- **localStorage:** display and map preferences (`assets/map/theme.js`,
  `scope.js` area, `catalog.js` and `panels.js` map mode and filters,
  `mapillary.js` dock height, `search-ui.js`, `pages/directory-view.js`,
  `templates/moderate/_card_script.html.twig`), and the anonymous home area
  (`scope.js` `LS_AREA_KEY`, set from `panels.js`, rounded to 2 decimals).
- **IndexedDB:** the unsent bug report draft with its screenshots
  (`assets/support/bug-fab.js`; its words fall back to localStorage).
- **sessionStorage:** editing state: translate mode (`assets/js/translate-mode.js`)
  and the surface stretch seed for the wizard (`surface-tiles.js`, `improve.js`).

None of it is read by the server; a draft reaches us only when it is sent. A
new kind of storage, or anything stored that is not a preference, a draft or
editing state, changes the copy.

No consent banner: both cookies are strictly necessary for a service the reader
asked for. This is stated on the page on purpose, so the absence reads as a
decision rather than an oversight.

Because a signed-out reader carries no session, the public pages can be held
by a shared cache: `PublicPageCacheSubscriber` marks the pages it lists public
only when nobody is signed in and no session exists (page-caching.md). The
photo page is not on that list, which the attribution row in section 2 relies
on.

## 5. Retention: deletion is immediate

**There is no grace period after account closure.**
`UserDeletionService::confirmDeletion()` verifies a code that expires after one
hour and then calls `erase()`, which runs `purge()` and removes the row in one
transaction. `deletionRequestedAt` is
the code's clock (`UserDeletionService::CODE_MINUTES`), not a countdown to
deletion. The dormancy sweep reads it only to leave an account alone while its
code still works; an abandoned request exempts nobody.

The page says so: deletion is immediate, and the only lag is the encrypted
nightly backups, which roll off in at most 90 days.

The same bullet states the dormancy rule (owner, 2026-10-01: "When they are out
for 2 years we automatically delete their account"): an account nobody has
signed into for 24 months is deleted the same way, after three emails, each
naming the date (`DormancySweep`, account-and-auth.md §6.5).

If a real grace period is ever built, this section and
`privacy.retention_account` change together, in five locales.

## 6. What the security section may claim

Article 32 is not on Article 13's mandatory list, and a notice that describes
what it holds without ever saying how it is guarded reads as though nothing is.

**Four sentences, not seven** (owner, 2026-08-27).
The question raised was a fair one: the source is public and anyone may read
it, so why restate the measures at all? Because "read the code" only serves
people who read PHP, and a rider reading a privacy notice does not. The answer
is a short plain section that says what is true, plus a line pointing at the
source for anyone who wants the real thing. The full Art. 32 list is
[security-architecture.md](security-architecture.md) 8 and that is canonical.

**Write the four broadly on purpose.** "Two-factor secrets and backup codes are
encrypted, with the key held outside the database" survives an algorithm change.
"AES-256-GCM" does not. Anything that pins a
version, a cipher or a product belongs in the spec, not on the page.

The closing sentence refuses to claim perfection and also says plainly what
does **not** exist: no certification and no penetration test. An honest absence
is worth more than a vague implication.

## 7. Breach, DPO, and previous versions

- **Breach.** 72 hours to the Autoriteit Persoonsgegevens (Art. 33), direct
  contact without delay where the risk to the person is high (Art. 34), and an
  internal register of every breach including the unreportable ones.
- **DPO.** None appointed, and none required (Art. 37). Saying so, and naming
  the address that handles requests instead, removes the question. If one is
  ever appointed, the page names them.
- **Previous versions.** The page links its own file history on branch `main`
  in the public repository, and carries its own numbered versions (below).

### 7a. Versions and telling riders (2026-10-07)

The owner's rule: the notice never changes without the riders being told, and
which version each account has seen is kept.

- **The versions.** `App\Legal\PrivacyNoticeVersions` lists every version,
  newest first: its number, its date and its changes (keys under
  `privacy.change.*`, in all five locales). `CURRENT` is the newest number. The
  page shows "Version 2 · 7 October 2026" at the top, in the reader's date
  format, and under "Changes to this policy" every version with its changes.
  A change line that ends "See what we collect and how long we keep it" links
  both parts to its own lines on the page (`#collect-<topic>` and
  `#retention-<topic>`, for example `#collect-scout-app`), and the line it
  lands on is marked. The changed bar links to the "Changes to this policy"
  heading (`#changes`). `assets/js/legal-anchor.js` measures the sticky top bar
  (`--nav-h`) so the line lands below it, and jumps again once the fonts have
  loaded, unless the reader scrolled already.
  Version 6 (18 December 2026, not significant) has one change,
  `privacy.change.v11_vote_reminder`: we may email a reminder about something
  the rider takes part in, such as a vote that closes soon (the first kind:
  [route-domain.md](route-domain.md) section 8d, "Reminder");
  `privacy.collect_account_email`. The copy names the purpose, not each mail,
  so a new kind of reminder needs no new version as long as it is about
  something the rider takes part in and carries its own stop link and switch
  in Settings. Not significant: each reminder is about the rider's own
  activity, with a stop link in every mail and a switch in Settings.
  Version 5 (17 December 2026, not significant) has one change,
  `privacy.change.v10_traffic_public`: the Scout app can send traffic
  summaries, as the ride review does, and once a road has enough of them we
  may show anyone its band (quiet, moderate or busy), never a number, a ride
  or a rider; `privacy.collect_contribute_traffic`,
  `privacy.collect_scout_app`, [traffic-measurements.md](traffic-measurements.md)
  section 12. Not significant: the totals hold no personal data (section 4.7
  there), and sending from the app is optional, per ride. The copy says "may
  show", because the public answer waits for the system setting
  `traffic.public_api_live`.
  Version 4 (9 December 2026, not significant) has one change,
  `privacy.change.v9_scout_app`: a rider may sign in to the Scout app, which
  sends tags (spot, type, note, day without time, and a surface stretch's
  line) and photos (with the camera direction when the app sends one) to the
  rider's Scout inbox; drafts wait 14 days, app
  sign-ins end on sign-out, password change, account deletion or 30 days
  unused; the app never sends the ride; `privacy.collect_scout_app`,
  `privacy.retention_scout_app`, [scout-app-link.md](scout-app-link.md)
  section 6.
  Version 3 (20 October 2026, not significant) is everything since the
  published version 2, shipped as one version (owner 2026-10-15: "combine
  all changes into version 3, online we are at version 2"). Its change keys,
  each a line under "Changes to this policy": `privacy.change.v3_kept_address`
  (a message sent or a report filed while signed in keeps its address for
  its own period also after the account is deleted, so we can still answer
  and tell a reporter the outcome; owner 2026-10-11); `privacy.change.v4_roadmap`
  (roadmap votes, follows and proposals, with what is kept, what becomes
  public after review and without a name, and for how long;
  `privacy.collect_contribute_roadmap`, `privacy.retention_roadmap`,
  roadmap-and-changelog.md section 8.8); `privacy.change.v5_rides` (the ride
  planner on the map: a ride stays in the rider's browser for seven days, with
  the roads routed for it in the browser's own database (route-planner.md
  section 6.0, owner 2026-10-18), and in the GPX they download, we keep no copy;
  the track of a GPX they open reaches our server only to be matched to the
  roads and is not kept (route-planner.md section 6.1, owner 2026-10-18), and its leg requests reach only
  our own routing engine; `privacy.collect_rides` and the sentence on the
  ride in `privacy.cookies_local_body`, [route-planner.md](route-planner.md)
  section 7); `privacy.change.v6_forecast`
  (the forecast service our server asks for a planned ride's date,
  Open-Meteo, which sees our server's address, one point rounded to about
  10 km and the date, nothing about the rider, cached three hours;
  `privacy.server_services_forecast`); `privacy.change.v7_presets` (the map
  presets a rider keeps: the name and the switches, linked to the account,
  nobody but the rider sees one, kept until deleted in Settings or with the
  account, in the export; `privacy.collect_map_presets`,
  `privacy.retention_map_presets`, [map-presets.md](map-presets.md) section
  6); `privacy.change.v8_road_safety` (felt-safety marks on the map: which
  road, the part of the day, the day type, the quarter and safe or unsafe
  are sent; the account limits how often and is not stored with the mark;
  marks wait, encrypted, until there are enough of the same road and time,
  then only curators see safe, mixed or unsafe; account deletion finds
  nothing to delete; `privacy.collect_road_safety`,
  `privacy.retention_road_safety` and a clause in `privacy.banner_body`,
  [traffic-measurements.md](traffic-measurements.md) section 10). Not
  significant: each is optional, new processing a rider chooses, or a
  clearer statement of what already happens; nothing changes for data
  already given. The key names keep the number of the change they were
  written for, which is not the version they ship in.
  Version 1 is the page as committed on 4 October 2026. Version 2 (7 October
  2026) adds traffic summaries and Scout tags, the stored time zone, the base
  location stored as a random point up to 2.5 km away instead of rounded to
  about 1 km, and corrects the pseudonym sentence (with the profile off,
  contributions show the fixed `rider#` pseudonym, which the old sentence
  called "no name at all"). It also rewrites jargon in plain words, names each
  service outside the EEA and what it sees, links every GDPR article, and
  discloses the server's error reports. Before publication it also gained
  (`privacy.change.v2_more`): what a Scout tag sends, bug reports, curator
  applications, "I rode this" marks, the other stored settings, where coded IP
  addresses are kept and for how long, the server-side checks (Safe Browsing,
  GitHub, OpenStreetMap), and what account deletion does to each kind of data.
  It then gained, before publication, the statements of reasons
  (`privacy.change.v2_statements`: kept with the messages, exported, emailed),
  what an administrator's suspension keeps and for how long, and the single
  use of the address after a removal for a breach (`v2_suspension`), and the
  DSA Art. 18 recipients, what they are given, the legal basis and the record
  (`v2_authorities`).
- **Who saw what.** `users.privacy_version_seen` holds the version an account
  last saw (null is none yet). A new account starts at `CURRENT`: it signed up
  under that text. Opening `/privacy` while signed in records `CURRENT`.
- **Telling riders.** While a signed-in rider's version is below `CURRENT`,
  every page (the base layout and the map) shows a bar: "Our privacy notice
  changed on 7 October 2026. Read what changed", linking to the change list.
  It goes once they open the notice. A visitor who is not signed in never sees
  it: their pages may sit in a shared cache.
- **The record.** The admin dashboard counts accounts per version seen, "none
  yet" included, and the data export carries `privacy_version_seen`.
- **Changing the notice.** A change to how data is handled adds a version to
  `PrivacyNoticeVersions` with its date and change lines, raises `CURRENT`, and
  ships with the copy change; a change that only fixes a typo does not.

## 8. Claims that read fine and are not true

The owner corrected each of these in a draft of the page. They are kept
because the same mistakes are easy to make again.

| Wrong | Right |
|---|---|
| "a display name ... it's all anyone else sees" | A private profile (the default) shows **no** name at all; a public one shows the name, country, join month and contribution counts |
| "photos or video you upload" | Images only. `MediaController::SNIFFED_TYPES` accepts JPEG, PNG, WebP, HEIC, HEIF and no video format |
| Location metadata "stripped" | Stripped **and** a licence packet written back: CC BY-SA 4.0 plus a link to the photo page. Never a name (`XmpRights`) |
| "public profile and media display" as one consent | Two different promises. Being named is consent and is withdrawable; publication runs on the licence and CC BY-SA 4.0 is **irrevocable** (photo-uploads.md 6b). Withdrawing consent removes the name, not the photo |
| "you have never seen a cookie banner here and never will" | "there is no cookie banner here", plus: if something ever needed one we would ask rather than assume. A promise about the future we might not keep is worth less than the fact |
| Local storage "never sent to our server" | True but incomplete. It now also says no other website can read it, because that is the reassurance a reader actually wants and the same-origin rule is why it holds |
| "We'll respond within one month" | "within one month at the latest", with the Art. 12(3) extension stated: up to three months for a genuinely complex request, and only if we say so inside the first month. A ceiling, not an average |
| Hetzner "Germany and Finland" | "European Economic Area"; the servers are in Falkenstein, Germany (section 3) |
| Mapillary implied to be outside the EEA | Meta Platforms Ireland Limited, in Ireland. Verified against Mapillary's own terms. The image bytes still come from Meta's worldwide network, and the page says so |

| Wrong | Right |
|---|---|
| "The climbs, places, fixes and votes you submit" | Also routes, on-the-spot checks, region descriptions, translations, reports, bug reports and messages. The old list named four of eleven things a rider actually sends |
| The `/account/settings` link shown to everyone | Only a link when signed in. `/account/settings` is behind the firewall, so it sent a signed-out reader to a login form for a page they were only being told about |
| Nothing about mail retention | Kept while the matter is open, deleted within **24 months** of it ending; legal threads until the matter finishes. Art. 13(2)(a) allows criteria where no fixed period is possible, and "while it is open" is the criterion |
| Silence about dormant accounts | Stated plainly: an account unused for 24 months is deleted, after three emails (section 5) |
| Nothing about what we host ourselves | A paragraph before the tables. The lists are short because routing, elevation, tiles, photos and analytics all run on our own machines |
| "Your ride file and its GPS track never leave your device" | The ride file never leaves; a traffic summary holds no track; but a stretch tag sends the slice of the ride the rider picked |
| Coded IP addresses "one day", in counters only | Counters expire within two days; some limiters key on the raw address; keyed hashes are also stored with content, photo and bug reports (as long as the report) and contact messages (up to 24 months) |
| "bio, links, which contributions to show" on the profile | No such fields. A public profile shows display name, country, join month, bike types, riding styles, counts and proposed routes |
| "Two services outside it" while describing three | "A handful of outside services ... each one named above": no count to go stale |
| A release-list frequency cap stated as fact | No sender enforces it; the notice names the choice only |
| Credits named "Copernicus DEM GLO-30" | "Copernicus WorldDEM-30", and Airbus's years run to 2018. The required notice in the paragraph was right; the summary line beside it was not, and the summary is what gets read |

**How fast does a name come down?** The photo **page** is immediate:
`PhotoPageController::attribution()` resolves the credit per render and returns
an empty one the moment `publicProfile` is false, and nothing in that path sets
a `Cache-Control` a shared cache could hold. The **map** carries a stored
credit string in each gallery entry, written at approval, so
`App\Media\RiderCreditSync` rewrites that store the moment the profile or the
display name changes, and our copy is correct at once. Two limits remain, and
the copy states both. A name change moves every region's catalog stamp
(catalog-data-model.md §9.1), so a map loaded after it shows the new name; a
map already open in somebody's browser shows the old one until it next checks
the stamps, on reload or when the tab comes back into view. The settings
page's "up to an hour" (`settings.toggle_public_delay`) is a safe bound for a
fresh load. And a page somebody else saved, or a search engine cached, is
beyond reach entirely.

There is nothing to purge in the image file itself: `XmpRights` never wrote a
name into it.

**The regulation is named per locale:** GDPR in
English, AVG in Dutch, DSGVO in German, RGPD in French and Spanish. A reader
searching for the name they know finds it.

## 9. Copy rules specific to this page

- **A rule with examples, the full list here** (owner 2026-10-10: "every detail
  is a promise; this is getting to be too big an administration, and possibly
  needless constant updates to the terms or privacy document"). Where the page
  would list forms, fields, routes, grounds, kinds, tables, limits or every case
  of something, it states the rule and one to three examples ("such as ...",
  "for example ..."), and the row in section 2 holds the full list and the code.
  The row says that the page gives the rule and examples. A change that the
  rule already covers then needs a row update, not a new notice version.
- **What stays exact on the page.** What GDPR Articles 13 and 14 require: the
  controller and contact, purposes, legal bases, categories of data, the
  recipients (every named processor and outside service, and what each one
  sees), transfers and their safeguards, every retention period with its number,
  the rights and how to use them, the complaint to the Autoriteit
  Persoonsgegevens, where data comes from when not from the rider, and automated
  decisions. Also the change rules, licence names, and every promise a reader
  relies on ("never", "only", "nothing within 500 m"). Those numbers carry a
  number: "a short grace period" and "a single essential cookie" are the kind
  of sentence this rule exists to stop. A limit that guards against abuse never
  carries one (the data export says "limited, only to stop abuse").
- Consequences first, the legal term after, per the project copy rule. "We tell
  you what happened and what to do" before "(Art. 34)".
- Abbreviations are spelled out on first use: DPO, CSRF, CSP, EEA, HSTS.
- No em-dashes. List items use the `<b>Label.</b> Text` form.

## 9a. Where machines are involved, and why it is not on this page

`/terms` 13 carries the AI disclosure, not `/privacy`, and the split is
deliberate: the machine translation processes **Wikipedia summaries**, not
anybody's personal data, so it is not a processor, not a transfer, and not a
legal basis. Putting it here would have implied all three.

**The whole inventory of AI and machine-learning use in the repository:**

| What | Where | Disclosed |
|---|---|---|
| MyMemory machine translation | `tools/wallonia/enrich.py`, harvest pipeline only | `/terms` 13, `/credits`, and an `auto-translated` label (`d_auto_translated`, in the reader's language) on every description it produced |
| Catalogue scanner | `App\Catalog\CatalogScanner` | `/terms` 13 and 12: it flags, a curator decides |

Nothing else. No chatbot, no generated text, no automated decision about a
person, no profiling. `/privacy`'s "Automated decisions" section says the last
two.

**Why MyMemory is not in the browser-services table.** It is called by the
pipeline, offline, before anything is published. A rider's browser never
contacts it, and it never sees a rider.

**The legal posture matches the accessibility statement.** The EU AI Act's
Article 50 transparency obligations apply from **2 August 2026** in the
Regulation as adopted (proposals to delay parts of the Act were made in 2025;
check the current text before relying on the date). Whether they reach a
machine-translated description of a water tap is genuinely arguable, and the
human-review carve-out in 50(4) may cover it. The page says what is true and
explicitly claims compliance with nothing, exactly as `/accessibility` refuses
to claim the European Accessibility Act.

## 10. Deploy prerequisites

A copy change is templates and translations: `app:translations:sync` runs on
deploy and puts new `privacy.*` keys on the community translation surface. The
version record of section 7a needs the `users.privacy_version_seen` column
(migration `Version20261006240000`).

One open item: the exact Scaleway region. It does not block, because the row
already says the thing the law turns on (section 3).
