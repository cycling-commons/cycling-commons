<!-- SPDX-License-Identifier: AGPL-3.0-only -->

# Scout app link: sign-in and the Scout inbox

**Status:** designed 2026-12-09, not built · **Audience:** contributors to
Cycling Commons, and the Scout phone app (Android first, iPhone later)

A rider signs in to Cycling Commons from the Scout phone app. The app then sends
the rider's tags and photos to a private **Scout inbox** on the website. The
rider finishes each one there with the review cards the site already has, and
sends it to the curators.

The app never sends the ride. It sends only what the browser review sends today
(moderation-and-contribution.md, Scout intake): a tag's place, its type, its
note, its photos, and for a surface stretch the line between its start and its
end. The rule of scout-bundle.md section 1, "the route is never uploaded",
holds for the app as well.

## 1. Who does what

| Step | Where |
|---|---|
| Record tags during a ride | Scout app |
| Set the end of a stretch with no END tap (section 5) | Scout app, one map screen |
| Thin a stretch line to at most 3000 points | Scout app |
| Send tags and photos to the inbox | Scout app |
| Pick the category, name, kind, surface | Website, `/scout/inbox` |
| Agree the photo licence | Website, once per account: on the app sign-in page, or in the Scout inbox |
| Send to the curators | Website |
| Curate | `/moderate`, unchanged |

The app holds no form rules. Category lists, kinds and required fields live on
the website only, so a change to a form never needs a new app release.

## 2. Discovery

`GET /.well-known/scout-upload.json`, JSON, `Cache-Control: public,
max-age=86400` and an `ETag`. Clients ignore fields they do not know.

```json
{
  "spec_version": 1,
  "name": "Cycling Commons",
  "terms_url": "https://cyclingcommons.org/terms",
  "privacy_url": "https://cyclingcommons.org/privacy",
  "contribution_license": "ODbL-1.0",
  "photo_license": "CC-BY-SA-4.0",
  "authorization_endpoint": "https://cyclingcommons.org/oauth/authorize",
  "token_endpoint": "https://cyclingcommons.org/oauth/token",
  "revocation_endpoint": "https://cyclingcommons.org/oauth/revoke",
  "userinfo_endpoint": "https://cyclingcommons.org/v1/me",
  "grant_types_supported": ["authorization_code", "refresh_token"],
  "code_challenge_methods_supported": ["S256"],
  "scopes_supported": ["tags:create", "photos:create", "traffic:create"],
  "drafts_endpoint": "https://cyclingcommons.org/v1/scout/drafts",
  "photo_upload_endpoint": "https://cyclingcommons.org/v1/photos",
  "traffic_endpoint": "https://cyclingcommons.org/v1/scout/traffic",
  "traffic_line_version": 2,
  "max_photo_bytes": 15728640,
  "max_photos_per_draft": 6,
  "max_segment_points": 3000
}
```

The host is the instance's own: `staging.cyclingcommons.org` on staging. The
file differs from the Scout repository's ATLAS-SERVER.md, which expects a FIT
upload: Cycling Commons accepts no ride file, so it names no `upload_endpoint`
and no `device_authorization_endpoint` (section 3.4).

## 3. Sign-in: OAuth 2.0

### 3.1 Grant

Authorization Code with PKCE (RFC 7636), public clients, no client secret.
`code_challenge_method` is `S256`; `plain` is refused. `state` is required. The
app opens `/oauth/authorize` in a Custom Tab (Android) or an
`ASWebAuthenticationSession` (iPhone). The rider signs in on the ordinary login
page, with its throttling and the two-factor step (account-and-auth.md sections
3 and 4). The authorize page then names the app and the scopes and asks once;
the answer is kept per account and client, so a later sign-in on the same
account asks nothing.

- **The photo licence on the same page.** When the app asks for
  `photos:create` and the rider has no current photo licence (photo-uploads.md
  section 3), the page shows the licence with its tick box above Allow: the same
  words, licence and rules links, and the same `consent_record` as the
  uploader's question. Ticked, Allow records it, so the app's first photo goes
  through. Not ticked, the sign-in still completes, and a photo answers
  `photo_consent_required` (section 4.3).
- **Form-action.** The page's Content-Security-Policy adds the client's
  redirect scheme to `form-action` (`'self' org.cyclingcommons.scout.staging:`),
  because the browser checks form-action on the redirect after Allow. Every
  other page keeps `form-action 'self'`.

### 3.2 Clients

Pre-issued, no dynamic registration. Each client has exactly its redirect URIs,
matched exactly.

| `client_id` | Instance | Redirect URI |
|---|---|---|
| `scout-android` | prod | `org.cyclingcommons.scout://oauth/callback` |
| `scout-android-staging` | staging | `org.cyclingcommons.scout.staging://oauth/callback` |
| `scout-ios` | prod | `org.cyclingcommons.scout://oauth/callback` |
| `scout-ios-staging` | staging | `org.cyclingcommons.scout.staging://oauth/callback` |

The iPhone app shares the Android app's redirect scheme, so one phone never holds
both. A fork of the app gets its own `client_id`, never these.

### 3.3 Scopes and tokens

| Scope | Allows |
|---|---|
| `tags:create` | `POST /v1/scout/drafts` |
| `photos:create` | `POST /v1/photos` |
| `traffic:create` | `POST /v1/scout/traffic`, the radar traffic lines of a ride (traffic-measurements.md section 12.1) |

No scope reads, changes or sends a draft. Only the website does that, with the
rider signed in.

- **Access token:** 1 hour, `Authorization: Bearer <token>`. Behind an HTTP
  password (staging), `Authorization` carries the password, so the app sends
  the token as `X-Scout-Token: <token>` instead. `Authorization: Bearer` wins
  when both are present. `/oauth/token`, `/oauth/revoke` and the discovery
  file take no token header, so they need nothing extra.
- **Refresh token:** 30 days, rotated on every use. A refresh token used a
  second time revokes every token of that sign-in.
- **Stored as hashes only.** A token is shown once to the app and never stored
  in clear.
- **Revoked** by `POST /oauth/revoke` (RFC 7009), by the rider in Settings,
  Security, Scout apps (one row per sign-in: app, first sign-in date, last use date,
  Sign out), on a password change, on a password reset, and on account removal.
- **The stored Allow** (`oauth_consent`) lets a later sign-in of the same app
  skip the Allow page. Sign out in Settings deletes it for that app, and a
  password change or reset deletes it for every app, so the next sign-in
  shows the Allow page (and the photo licence box) again. The app's own sign
  out (`POST /oauth/revoke`) keeps it.
- `GET /v1/me` answers `{"id": "u_<opaque>", "display_name": "<displayName>"}`.
  No address: the app does not need it.

### 3.4 Not offered

- **Device code (RFC 8628).** It serves head units, which upload FIT files.
  Cycling Commons takes no FIT file, so it has no use yet.
- **Dynamic registration (RFC 7591).**

## 4. The app API

All under the site's own host, stateless, JSON answers. Every call sends
`Scout-Client: <platform>/<version>`, for example `android/1.0.0`, which is
logged with the draft or photo id and the account, never with any content.

### 4.1 `POST /v1/photos`

Scope `photos:create`. `multipart/form-data`, one photo per request. This is the
upload of photo-uploads.md section 3 with a token in place of a session and a
CSRF token: the same consent gate, size limit, type sniff, quarantine, scan and
daily limit (`media_upload`, 30 a day per rider).

| Field | Rule |
|---|---|
| `photo` | Required. JPEG, PNG, WebP or HEIC, at most 15 MB. |
| `lat`, `lon` | Required, decimal degrees: the tag's place, or for a photo-only draft the photo's own place. A photo without a place is refused (`missing_location`), as on the site. |
| `bearing_deg` | Optional, 0 to 360, the camera direction. Stored as `media_upload.bearing_deg` (whole degrees, 360 folds to 0), shown as an arrow on the inbox photo and as "Facing west" on the photo page, and in the data export. |
| `accuracy_m` | Optional. |

The photo's EXIF coordinates are destroyed at the photo check: the photo
keeps only its distance to the `lat`/`lon` sent (photo-uploads.md section 3).
A scenic view shows a rider photo only within reach of its pin
(PhotoValidator), so a photo-only draft keeps that distance too: a photo whose
EXIF puts it at the draft's spot counts as taken there.

`Idempotency-Key: <lowercase hex SHA-256 of the photo bytes>` is required.
Answer `202 Accepted`:

```json
{"id": "6f1c0e9a-…", "status": "pending_scan"}
```

A photo no draft names within 7 days is an orphan and is deleted
(`MediaDisposalService::ORPHAN_DAYS`, photo-uploads.md section 6). A photo a
draft names (`media_upload.scout_draft_id`) waits with the draft instead.

### 4.2 `POST /v1/scout/drafts`

Scope `tags:create`. `application/json`, one draft per request, at most 128 KB.
`Idempotency-Key: <lowercase hex SHA-256 of the body>` is required.

A tag:

```json
{
  "tag": "closure",
  "detail": 3,
  "lat": 50.8467,
  "lon": 4.3525,
  "at": "2026-09-12T14:46:33Z",
  "note": "Bridge closed, works",
  "photo_ids": ["6f1c0e9a-…"]
}
```

A surface stretch adds its line, `[lon, lat]` pairs from the start tap to the
end, 2 to 3000 points:

```json
{
  "tag": "surface",
  "detail": 6,
  "lat": 50.8467, "lon": 4.3525,
  "at": "2026-09-12T14:46:33Z",
  "segment": {"a": [4.3525, 50.8467], "b": [4.3611, 50.8502],
              "line": [[4.3525, 50.8467], [4.3540, 50.8471], [4.3611, 50.8502]]}
}
```

A photo-only draft has no `tag`, one or more `photo_ids`, and may carry
`title` and `description`:

```json
{
  "lat": 50.8467, "lon": 4.3525,
  "at": "2026-09-12T15:02:10Z",
  "title": "Old mill by the canal",
  "description": "Seen from the towpath, morning light",
  "photo_ids": ["9b2d…"]
}
```

| Field | Rule |
|---|---|
| `tag`, `detail` | The Scout pick, as `ScoutTag::TYPES` and its details. Absent for a photo-only draft. For `surface`, `detail` is required and names the surface: 1 asphalt, 2 concrete, 3 paving stones, 4 sett, 5 cobblestone, 6 gravel, 7 ground, 8 sand (`ScoutTag::SURFACE_OSM`). |
| `lat`, `lon` | Required. A stretch: its start point. |
| `at` | Optional, ISO 8601 UTC. Only its date is kept (section 6). |
| `note` | Optional, one line, at most 200 characters. Fills the card's name. |
| `title` | Optional, at most 120 characters. Photo-only drafts. |
| `description` | Optional, at most 300 characters. Photo-only drafts. Becomes the photo description (photo-uploads.md section 5e). |
| `segment` | Required for `surface`, refused on any other tag. Length is not limited; the point count is. |
| `photo_ids` | Optional, at most 6, each a photo this rider uploaded with `POST /v1/photos`. Required for a photo-only draft. |

The track keys `ScoutIntakeController::TRACK_KEYS` (`track`, `points`, `trkpt`,
`polyline`, `records`, `route`, `coordinates`, `gpx`, `fit`) are refused with
`422 track_not_accepted`, not ignored.

Answer `201 Created`:

```json
{"id": "0193b1c4-…", "status": "draft", "web_url": "https://cyclingcommons.org/scout/inbox#d-0193b1c4-…"}
```

### 4.3 Errors

Body: `{"error": "<code>", "message": "<plain text for the rider>"}`, in the
account's language.

| HTTP | `error` | Client does |
|---|---|---|
| 400 | `bad_request`, `bad_tag` | No retry. |
| 401 | `invalid_token`, also in `WWW-Authenticate: Bearer error="invalid_token"` | Refresh once, then sign in again. |
| 403 | `insufficient_scope` | No retry. |
| 403 | `photo_consent_required` | Open `url` (`/scout/inbox?consent=1`): it opens the photo licence question at once, and the inbox also shows a link to it while the rider has not agreed. Then send the same photo again with the same `Idempotency-Key`. |
| 409 | `duplicate` | Success: the body carries the first answer's fields. |
| 413 | `payload_too_large` | No retry. |
| 415 | `unsupported_media_type` | No retry. |
| 422 | `missing_location`, `segment_required`, `track_not_accepted`, `invalid_field` (with `field`), `unknown_photo` | No retry. |
| 429 | `rate_limited`, with `Retry-After` | Wait, then retry. |
| 503 | `in_progress`, with `Retry-After` | The same `Idempotency-Key` is still being handled: retry after the wait. |
| 5xx | | Back off and retry; keep the local copy. |

The same `Idempotency-Key` from the same rider always answers 409 with the first
result, for 14 days. A key still being handled after 5 minutes is taken
over by the next try. Different bytes are never merged, and nothing is matched by
place or time.

### 4.4 Limits

- `scout_draft` limiter: 300 drafts a day per rider.
- Photos: the site's own 30 a day (`media_upload`).
- No browser may call these routes: no CORS preflight is answered.

## 5. A stretch with no END tap

Only a stretch with no END tap and no later type tap needs the ride to set its
end (moderation-and-contribution.md, Scout intake). The website has no ride, so
the app settles it before it sends:

1. When a ride is saved with such a stretch, the app shows one map: the line
   from the stretch's start to the end of the ride, and asks where the surface
   ended.
2. The rider taps a point on that line, or says it ran to the end of the ride.
3. The app cuts the line from the start to that point, thins it to at most 3000
   points with both ends kept, and sends it as `segment`.

A stretch the rider leaves open is not sent. A tag of another type inside the
stretch ends it at that tag, as on the review page.

## 6. The inbox

`/scout/inbox`, signed in (`ROLE_USER`). One card per draft, newest ride day
first, built from the same card code as `/scout/review`
(`web/assets/map/scout-review.js`). The card's send runs the existing intake
(`ScoutIntakeController` for a tag, the photo path for a photo-only draft) with
`via` = `scout`, and deletes the draft. Remove deletes the draft and its
photos. A photo-only draft opens as a new place at its spot: the rider picks
what it shows (the category letter), and the title fills the name. Putting the
photo on a place that already exists is not built yet.

Each photo on a card has the site's photo description field (photo-uploads.md
section 5e, at most 300 characters): a 2-line box with the placeholder
"Describe this photo", filled with the draft's `description` and saved on change through `POST /media/photos/{id}/alt`. When a card is sent it
closes and the panel shows a green "Thank you!" box: "<name> went to the curators. It shows
on the map once a curator has checked it.", with a link to the rider's
contributions (`/account/contributions`), where a pending addition can still be
edited. A sent pin turns slate grey, not green: it still waits for a curator.
The same message shows after a send on `/scout/review`.

A click on a photo thumbnail on a card (an inbox photo or a phone photo from a
bundle) opens it at a readable size over the map (the `lg` rendition for an
inbox photo), with its description under it. Esc, the close button or a click
beside the photo closes it.

On the inbox map, a draft with a checked photo shows that photo as its pin: a
round preview with a white border, the card number in a small badge, and a red
arrow on the rim pointing the way the camera faced (`bearing_deg`). A draft
without a checked photo keeps the plain numbered pin.

On the public map, a place whose first shown photo has a camera direction (the
photo entry's `bearing`, written at approval from `bearing_deg`) is pinned by
that photo: the same round preview, with the border and the arrow in the
category colour and the usual state badges, but no number. Every other place
keeps its category icon. The public API does not serve `bearing`.

### 6.1 What is stored, and for how long

Table `scout_draft`: `id`, `user_id`, `tag`, `detail`, `lat`, `lng`,
`observed_on` (a date, never a time), `note`, `title`, `description`,
`segment` (stretches only), `photo_ids`, `client` (the `Scout-Client`
value), `created_at`. Idempotency keys sit in `api_idempotency` (rider, route,
key hash, stored answer), kept 14 days.

- **14 days.** A draft not sent within 14 days of `created_at` is deleted with
  its photos by a daily sweep. The card shows the days left.
- **The time of day is dropped** at intake: `at` becomes `observed_on`, checked
  by `ClosureExpiryService::observedDate()` like the browser's `observedAt`.
- **Account removal** deletes every draft and its photos at once, as for any
  unsent upload (account-and-auth.md section 6.3).
- **Data export** carries the rider's drafts.
- **Never used for anything else.** No statistics, no heatmap, no curator view.
  A curator sees a draft only after the rider sends it, as a submission.

This is a new kind of stored rider data, so it ships with the next privacy
notice version (privacy-notice.md section 7a): a line on the Scout inbox, what
a draft holds, and the 14 days.

## 7. Where the code goes

- OAuth server: our own, in `App\Scout\Link\` (`OAuthServer`, `OAuthClients`,
  `OAuthController`). Tokens are opaque random strings (`cca_` access, `ccr_`
  refresh), stored as SHA-256 only, in `oauth_code`, `oauth_grant` and
  `oauth_token`; the rider's yes per app sits in `oauth_consent`. No signing key
  exists, so no server holds one. Clients come from `OAuthClients::KNOWN`; the
  env value `CC_SCOUT_CLIENTS` turns them on per host.
- Firewall: the stateless `scout_api` firewall for `^/v1/(scout/|photos$|me$)`
  with `App\Security\ScoutTokenAuthenticator`; `/oauth/token`, `/oauth/revoke`
  and the discovery file sit outside every firewall. The partner-key routes of
  public-api.md section 8 keep their own check, and `PublicApiCorsSubscriber`
  answers no CORS on the Scout routes.
- `App\Scout\Inbox\ScoutInbox` for draft intake, the list, remove, sweep,
  export and erase; `ScoutAppController` for the app routes; the inbox page is
  `MapController` at `/scout/inbox` with the review cards in inbox mode
  (`web/assets/map/scout-inbox.js` turns drafts into cards).
- A password change signs every app out (`PasswordChangeSignsAppsOut`); account
  removal deletes sign-ins and drafts (`ScoutLinkDeletionHook`).
- `app:media:gc` also sweeps old drafts, old sign-ins and old idempotency keys.

## 8. Scout repository changes

The Scout repository's own docs describe a FIT-upload server. For Cycling
Commons they need: ATLAS-SERVER.md naming this instance as the drafts kind (no
FIT upload, scopes `tags:create photos:create`), and SHARING.md describing the
send list and the set-the-end screen of section 5.
