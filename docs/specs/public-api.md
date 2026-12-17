<!-- SPDX-License-Identifier: AGPL-3.0-only -->

# Public API: endpoint contract and integration guide

**Status:** canonical reference · **Audience:** contributors to Cycling Commons,
and third-party developers integrating the API · every REST endpoint of §2.2
answers, reads open and writes for registered partner apps (built 2026-10-12);
read keys, quotas and the keyed tiles stay *proposed* (§3, §9).

This document owns the **technical shape** of the public read API: the data we
serve, the two transports (data-only vector tiles and JSON/GeoJSON REST), the
auth and metering mechanics, versioning, attribution-in-responses, and a worked
consumer integration. It is the endpoint contract that
[api-strategy.md](api-strategy.md) and
[osm-data-architecture.md §7](osm-data-architecture.md) defer to.

It **consumes unchanged** and does not restate:

- **Licensing** (data ODbL/DbCL, media CC BY-SA, code AGPL-3.0-only):
  [osm-data-architecture.md §3](osm-data-architecture.md).
- **Reference-only vs. hydrated policy** and **access terms** (API-only,
  scraping prohibited): [osm-data-architecture.md §7](osm-data-architecture.md).
- **Pricing tiers and business posture** (self-serve, passive BD, what we charge
  for): [api-strategy.md §4–§5](api-strategy.md).
- **Account/Commons boundary** (what the API may never expose):
  [security-architecture.md](security-architecture.md),
  [account-and-auth.md](account-and-auth.md).

Write/contribution (routing third-party edits back through moderation) is
built for registered partner apps (§8): a contribution enters the same
review queue as one from the site's own form.

---

## 1. What we serve: the public data model

The API exposes the **Commons layer only**. The account layer, meaning email,
IP logs, password hashes and moderation internals, is **never** reachable
through any endpoint or tile ([api-strategy.md §8](api-strategy.md)). This
is enforced at the serialization boundary: public responses are built from
dedicated public DTOs that carry no personal data, not from internal entities.
The design adds a second layer at the database itself, a dedicated Postgres
role with no grant on any account table; that layer is specified but not built,
and the live endpoints read through the default connection
([public-api-personal-data-boundary.md](public-api-personal-data-boundary.md)
owns the full enforcement stack and records which parts are built).

| Product | Content | Category | Default response |
|---------|---------|----------|------------------|
| **Coverage POIs** | catalogue items B, C, D, F, G, O, P, Q ([osm-data-architecture.md §5](osm-data-architecture.md)) | 1 (community) + 2 (curated) | reference-only: `osm_ref` + our added fields |
| **Curated / own items** | our enrichment, verification state, provenance | 2 | full (it is ours) |
| **Routes** | the R route domain: geometry, surfaces, ratings ([route-domain.md](route-domain.md)) | 3 | full + GPX |
| **Climbs (N), Hazards (E)** | our own generated data | 3 | full |
| **Coverage polygons / regions** | administrative regions + coverage/adoption stats | ours | full |
| **Catalogue metadata** | letters A–M (practical) and N–Z (experiential), `serviceKind`, vocabularies, tiers | ours | full |

**Reference-only is the default** ([osm-data-architecture.md
§7](osm-data-architecture.md)): coverage responses return the `osm_ref`s we hold
coverage for plus our additions (category 2) and our own data (category 3) in
full. They do **not** republish OSM's tags or geometry as ours; a consumer
hydrates OSM detail from the `osm_ref` against OSM directly.

Because Cycling Commons is ODbL, an **optional hydrated response** is permitted
and offered as a developer convenience: `?hydrate=osm` merges our added fields
with the cached OSM subset we hold ([osm-data-architecture.md
§5](osm-data-architecture.md)). All OSM-derived responses, reference-only or
hydrated alike, carry `© OpenStreetMap contributors` (§5).

Curated and community records are **deduplicated by `osm_ref`** so a curated OSM
object appears once, as curated, and every feature is marked with its `tier`
(community vs. curated/verified) so consumers can rank and style accordingly
([osm-data-architecture.md §8](osm-data-architecture.md)).

**The trust envelope.** Every item feature carries six
fields beside `tier`, computed by the same `ItemEvidenceResolver` the map draws
from ([data-provider-hierarchy.md §6.7.7](data-provider-hierarchy.md)), so the
API and a pin can never disagree:

| Field | Kind | Meaning |
|---|---|---|
| `grade` | derived | `claimed`, `attested`, `minimum` or `high`, the coarse word from the evidence ladder |
| `custody` | raw | `gross`, `specialty` or `ours`: who keeps the record, never how good it is |
| `confirmations` | raw | how many riders stood here and vouched, one row per rider |
| `last_confirmed` | raw | the day of the newest rider confirmation, or null |
| `last_seen_upstream` | raw | the day the publisher's export last carried a provider row, or null for our own |
| `verified_by` | raw | `riders`, `curator` or null: the receipt behind a `curated` tier |

The grade is the interface and the receipt is what stops the grade being a lie.
A consumer that only wants to filter reads `grade`; a consumer that has to
defend a decision reads the count and the dates. The grade is derived and its
formula may move; the receipt fields are raw and never do, so a formula change
is visible to consumers instead of silently repainting their maps. The receipt
is a count and dates, never a person: the personal-data boundary holds
([public-api-personal-data-boundary.md](public-api-personal-data-boundary.md)).

## 2. How we serve it: two transports

The API is split by workload. Dense ambient map layers travel as **vector
tiles** (the only viable transport for millions of coverage points); precise,
low-volume lookups, meaning search, single-item detail, metadata and write,
travel as **REST**. The split mirrors the internal architecture (the
per-country PMTiles archives + `/map/coverage/*`), so the public API is largely a keyed, versioned,
contract-stable face over artifacts we already build, not a new subsystem.

### 2.1 Data-only vector tiles

Our tiles hold **data, never styling**. A tileset carries vector *features*,
point/line/polygon geometry plus attribute properties, and nothing about
colour, icon, width, or z-order. "How the map looks" lives in the consumer's
MapLibre style, which binds style layers to our source-layers and paints them
however it wants. This is what makes the tiles reusable across consumers with
different looks (§7).

**Artifacts.** The tile archives sit on the Cycling Commons tiles bucket
behind the nginx-fronted tiles host and are read by HTTP byte-range. They are
published per country under a versioned key `<family>/<cc>/<stamp>/<arm>.pmtiles`
([coverage-provider.md §4](coverage-provider.md)): coverage points as
`coverage/<cc>/<stamp>/points.pmtiles`, one source-layer per letter and
country (`{letter}_{cc}`), and recommended cycle routes as
`routes/<cc>/<stamp>/routes.pmtiles` (`routes_{cc}` lines, `knoop_{cc}`
nodes). The PoC serves both to external consumers unkeyed, discovered through
`/v1/map-config` (see the PoC note in §2.2), so a consumer never hardcodes a
URL that changes with every build; whether they stay unkeyed at v1 remains the
§9 decision. Browsers never read the storage bucket directly: every tile URL
points at the nginx-fronted tiles host, where caching and cross-origin headers
are controlled.

**The tile schema is the contract.** For the keyed v1, each tileset publishes
a **TileJSON** (`minzoom`, `maxzoom`, `bounds`, `attribution`, and
`vector_layers` with each source-layer's `fields`). The TileJSON *is* the
stable interface a consumer's style binds to. *Proposed* v1 source-layers
(the PoC archives above carry the per-country layers `/v1/map-config` names
instead, and no region layer yet):

| Source-layer | Geometry | Key fields |
|--------------|----------|------------|
| `coverage_poi` | point | `letter`, `serviceKind`, `osm_ref`, `tier`, `name` |
| `coverage_region` | polygon | `region_id`, `name`, coverage/adoption stats |
| `routes` | line | `route_id`, `name`, `surface`, rating summary |

Field names and source-layer names are stable within a tile schema version
(§6). We also publish an **optional reference MapLibre style JSON**, our exact
look, that a consumer may adopt whole or override per layer. The style is a
convenience; it is never part of the data contract.

### 2.2 REST (JSON / GeoJSON)

All REST lives under a `/v1` prefix. Spatial collections are GeoJSON
`FeatureCollection`s; metadata is plain JSON. Endpoints re-expose existing
internal behaviour (`/map/coverage/*`, the catalog region slices, the
best-of results, the site's GPX) behind the public contract.

| Method | Endpoint | Purpose |
|--------|----------|---------|
| GET | `/v1/map-config` | the consumer bootstrap: per-country tile archives for routes and coverage (`tiles: {cc\|'*': {tiles, bounds, stamp}}`) + source-layer contract, route style groups, category table (letters A–M practical, N–Z experiential), attribution string. Add a country's source when its `bounds` meet your viewport; `*` is one archive for every country |
| GET | `/v1/catalog` | every letter: slug, name, geometry, its kinds, and every field of its form with the allowed values, `served` (in `/v1/items/{id}`) and `accepted` (by `/v1/contributions`) |
| GET | `/v1/search?bbox=&q=&letter=&tier=&routes=&hydrate=&limit=&cursor=` | search / browse items → GeoJSON `FeatureCollection` (reference-only) |
| GET | `/v1/items/{id}` (`?hydrate=osm`) | one item: the search properties, then `country`, `osm_ref`, `source`, `kind`, the served `attributes` and `photos` |
| GET | `/v1/coverage/counts?bbox=` | per-letter counts in a box of at most 2x2 degrees: `counts` (items `/v1/search` serves, `R` routes) and `coverage` (OpenStreetMap points no item stands for), never added together |
| GET | `/v1/regions` (`?country=&limit=&cursor=`) · `/v1/regions/{id}` | the regions /regions lists, by slug: the list drawn by the stored coarse outline, one region by its boundary simplified to 0.001 degrees, with its counts per letter |
| GET | `/v1/regions/{id}/best` | the region's current best-of list per votable category, from the closed ballot (§9 records the composition) |
| GET | `/v1/routes?bbox=&tier=&limit=&cursor=` · `/v1/routes/{id}` · `/v1/routes/{id}.gpx` | recommended routes with their whole line; one route adds ratings, surfaces, elevation, photos and the GPX link; the GPX is the site's |
| POST | `/v1/contributions` | write path for registered partner apps → the existing submission / moderation loop (§8) |
| GET | `/v1/contributions/{id}` | where one of the calling app's contributions stands |
| DELETE | `/v1/authors/{ref}` | the app relays an account deletion: the author's shared name is blanked (§8) |

**As built.** Every read is open (no key, `security: []` in the OpenAPI),
CORS `Access-Control-Allow-Origin: *` with `GET` only
(`PublicApiCorsSubscriber`), per-IP `public_api_read` limiter (120/min, own
pool), ETag + `public` caching with the explicit `^/v1/` PUBLIC_ACCESS entry
in security.yaml. Responses are gzip-compressed when the request carries
`Accept-Encoding: gzip` (nginx, `gzip_types` includes `application/json` and
`application/geo+json`, `Vary: Accept-Encoding`): `/v1/regions` goes from
122 KB to 38 KB, a Benelux `/v1/search` from 31 KB to 2 KB. The OpenAPI
description says so, with `--compressed` for curl. The conventions every endpoint shares (limiter, JSON
errors, cache headers, bbox, limit, cursor) live in one class,
`App\Api\V1\ApiResponder`. Controllers: `PublicApiController` (map-config,
catalog, search, items, counts), `RegionApiController`, `RouteApiController`
and `ContributionApiController`, all in `App\Controller\Api\V1`.

- **Search** (`PublicItemsProvider::search()`): `bbox` and/or `q` +
  optional `letter`, `tier`, `routes`, `hydrate`, `limit`, `cursor`. `bbox`
  spans at most 10x10 degrees and is required unless `q` is given; `q` is
  3 to 100 characters matched anywhere in the name, lower-cased and
  accent-folded (`PublicItemsProvider::foldSql()`, trigram indexes
  `item_name_fold_trgm_idx` and `recommended_route_name_fold_trgm_idx`;
  three letters because a trigram is three, and shorter words would read
  every row), names that start with it first. Every feature carries
  `region_id`, the region's public slug or null, and `kind`, the item's
  kind by the rule below (`PublicFields::kindOf()`), so a consumer draws
  the same icon for a search result as for its one-item answer. Recommended routes (letter
  R) join only when asked for, `routes=include` beside the items or
  `letter=R` alone, each as one point on the route with `distance_m` and
  `ascent_m` (`RouteFeature`). `letter` accepts any catalogue letter;
  absent letter = all letters. A browse without `q` pages by keyset: items
  by id, then routes by id; the cursor holds the last item id (`i`), or the
  last route id (`r`) once the items are done. A name search is one page of
  its best matches and refuses a cursor (`invalid_cursor`).
  `hydrate=osm` adds `osm` to item features only.
- **One item** (`PublicItemsProvider::item()`, `ItemDetail`): served by the
  same predicate as the bulk export (`BulkExportBuilder::servedItemSql()`),
  so a submitted, rejected, retired, untouched-OSM or gone row is a 404.
  `source` names the row as the export does (`cycling-commons`, `osm`,
  `wikidata` or a provider key). `attributes` are the fields of the
  letter's form whose value is picked from a list, measured, or the place's
  own `web` address (`App\Api\V1\PublicFields`, an allowlist); text a
  person wrote never leaves. `kind` is `serviceKind` (D) or `type` (O, G, P,
  Q); a row without a stored kind gives the one its type label `t` names, by
  the catalogue import's rule (`ServiceKind::fromLegacyLabel()`,
  `PlaceKind::fromLabel()`), else null. `photos` are the photos the map shows (`PhotoValidator::sift()`),
  each `{url, thumb, licence, credit, credit_url, source}` (§5).
- **`?hydrate=osm`** (`App\Api\V1\OsmSubsets`): `{ref, name, tags}` from
  `coverage_poi`, tags limited to `CoverageRepository::TAG_WHITELIST` minus
  `description` (prose a mapper wrote: the API carries no free text, OSM's
  included), null when we hold nothing for the ref.
- **Counts** (`PublicItemsProvider::counts()`): live SQL in the box, because
  the kept `coverage_count` table is per region, not per box; about half a
  second for 2x2 degrees over the Benelux on dev.
- **Regions** (`PublicRegionsProvider`): the regions `RegionDirectoryProvider`
  lists (a boundary, a country in `world_country`, the finest admin level
  of that country: `OperationalRegions`), seeded countries included, as on
  /regions. Paged by slug. Each feature carries the GeoJSON `bbox`
  (`region.bbox_*`; west above east across the antimeridian), `names` per
  language from `region.labels`, and `stats` (`items`, `verified`,
  `routes`); one region adds `items_by_letter` and `coverage_by_letter`
  (the kept `coverage_count`).
- **Best-of** (`BestOfResults::standings()`): for each votable letter (N, O,
  P, Q, R) the list of the region's current round from `SeasonResults`, the
  rows `/best` shows; a list below the ranking threshold has no entries
  (`ranked: false`), and while `community.voting_live` is off there are no
  lists at all, because `/best` then shows a preview with simulated tallies.
  Entries are `{id, letter, name, place, shared, points, on_map}`: never
  vote or voter counts.
- **Routes** (`PublicRoutesProvider`, `RouteLine`): served routes crossing
  the box, by id, pages of at most 100. List properties: `id`, `letter`,
  `name`, `tier`, `distance_m`, `ascent_m`, `region_id`, `difficulty`
  (`{score, label}`, `DifficultyVocabulary::canonical()`),
  `dominant_surface`, `season` (a stored single word is a list of one),
  `bike_types`. One route adds `ratings` (the curator's 1 to 5 marks),
  `surfaces`, `gradient_limited`, `best_direction`, `elevation`, `photos`
  and `gpx`. Never `proposed_by`, `trashed_by`, the rider's `note`, the
  `uploader` or the typed `start`. The GPX comes from `App\Catalog\RouteTrack`,
  the same lookup the site's `/routes/{id}.gpx` uses.

Responses are built through closed-property DTOs or fixed arrays: the DTO
half of the [personal-data boundary](public-api-personal-data-boundary.md)
is enforced, the dedicated Postgres role half stays deferred. The
consumer-facing explanation lives at `wiki/developers/api/`.

**Traffic.** `GET /v1/regions/{id}/traffic` serves the measured traffic
bands of a region's roads, open like every read, while the system setting
`traffic.public_api_live` is 1 (else 404); `/v1/map-config` carries the
road-piece tiles they join on (`roadpieces`). The Scout app sends traffic
lines to `POST /v1/scout/traffic`. traffic-measurements.md section 12 holds
both.

**Bulk use has its own channel.** A consumer that wants everything takes the
weekly bulk export instead of paging the API: GeoJSON files of every place
and route `/v1/search` serves, in the same property shape, with a manifest
of sources, licences and checksums, at `/developers/export`
([api-strategy.md §3.1](api-strategy.md) owns it).

**The map is a consumer of `/v1/search`.** The Commons map holds only the
regions on screen (catalog-data-model.md §9.1), so its "Search everywhere"
asks `/v1/search?q=` for our own items and loads the region a picked hit's
`region_id` names. A consumer and the map find the same places for the same
words.

**Conventions.** `bbox=minLon,minLat,maxLon,maxLat`. Collections paginate by
opaque `cursor` (not offset), capped by `limit`. Coordinates are WGS84
(EPSG:4326). Errors are JSON `{ error, message }` with conventional HTTP status
codes. Spatial collections are GeoJSON `FeatureCollection`s carrying three
foreign members: `licence`, `attribution`, and `next_cursor` (absent on the
last page). A hydrated response merges the cached OSM subset under each
feature's `properties.osm`.

### 2.3 Machine-readable contract

The normative machine-readable form of this REST surface is the design-first
OpenAPI 3.1 document at `web/public/api/openapi.yaml`, rendered as the
interactive reference at `/developers/api` (Redoc, self-hosted page,
English-only). The document is authored before the implementation, so endpoint-
or field-level changes land in both places, and
`tests/Smoke/ApiReferenceTest.php` pins the `/developers` teaser page to the
contract so they cannot drift.

**The page counts itself.** Its banner reads "N of M endpoints answer
today", with M the paths in the OpenAPI document and N the routes named
`api_v1_*` in the router (`App\Api\ApiSurface`, pinned by
`tests/Smoke/ApiSurfaceTest.php`). A sentence written by hand goes stale the
day an endpoint ships; a counted one updates itself. The same test refuses a
live endpoint the contract does not describe.

**A path nobody built answers in JSON, and says why.**
`App\Controller\Api\V1\PlannedApiController` catches every `/v1` path no
endpoint claims (route `api_planned`, priority -100, deliberately not
`api_v1_*` so the page's count stays honest). A method and path the OpenAPI
document describes (`ApiSurface::describes()`, `{id}` matching one segment)
answers **`501`** `{"error": "not_implemented"}`; anything else answers a JSON
**`404`** `{"error": "not_found"}`. Both carry `live` (the paths that answer
today, from the router), `reference` and `contract` (the `/developers/api`
page and `openapi.yaml`, on the main site from `DEFAULT_URI`, because the api
host serves `/v1` alone). A consumer can tell "planned" from "wrong URL"
without reading the site's HTML 404 page. Pinned by
`tests/Api/PlannedEndpointTest.php`. Since 2026-10-12 every path of the
contract answers, so the 501 is reached only by a path added to the
contract before its endpoint; `tests/Api/ContractTest.php` asks every
method and path of `openapi.yaml` and fails on one no endpoint answers, and
the other way round.

The reference is in `sitemap.xml`. Its content is English only
and its paths are localised in all five, so it is one entry with alternates
like any other page: the URL is per language even where the words are not.

The developer-facing plain-language explanation (the two transports, both PoC
endpoints with worked requests, and a full consumer walk-through) lives on the
wiki under `wiki/developers/api/` (published at
wiki.cyclingcommons.org/developers/api/). The wiki teaches; this spec and the
OpenAPI document remain the contract of record.

## 3. Auth and metering: two mechanisms

**As built (2026-10-12).** Reads need no key: per-IP limiting is the whole
of it (§2.2). Writes need a **partner key** (§8): `Authorization: Bearer
<key>`, never `?key=`, because a write key in a URL lands in access logs.
Keys start `ccp_`, are shown once and stored only as their SHA-256
(`api_app.key_hash`). The app registry is `App\Api\Partner\ApiApps`;
operators manage it with `app:api-app register|list|rotate|suspend|resume`
(operations.md). Everything below about read keys, quotas and keyed tiles
remains the *proposed* keyed v1.

The transport split forces two enforcement paths. A single issued key carries
both entitlements; how the key is checked differs by transport. Keys are
**self-serve**: a developer signs up in the Commons account shell and generates
a key without any sales contact ([api-strategy.md §5](api-strategy.md)).

- **REST.** App key in `Authorization: Bearer <key>` (or `?key=` for
  environments that cannot set headers). Metered per call at the application
  layer; responses carry `X-RateLimit-*` and monthly `X-Quota-*` headers. Quota
  ceilings map to the tiers in [api-strategy.md §4](api-strategy.md).
- **Tiles.** Key embedded in the tile URL (`.../{key}/coverage.pmtiles`) with a
  **referer allowlist** to deter key theft, metered as byte-range/tile requests
  at the **CDN edge**. A PMTiles byte-range cannot be gated in application code,
  so this is deliberately a separate, edge-enforced path, the established
  pattern for keyed tile products. Tile requests count toward the same monthly
  tier as a "requests" metric ([api-strategy.md §4](api-strategy.md)).

**Write** needs more than an app key (§8): a contribution must be attributable
to a Cycling Commons account for the moderation loop, so it requires a
user-scoped token, not just the consuming app's key.

The Scout phone app is not a partner app: it is the project's own app, and
its rider signs in to a Cycling Commons account with OAuth. Its routes and
tokens are in scout-app-link.md, not here.

## 4. Reference-only vs. hydrated: response detail

Restates nothing; points at the owning policy. The default is **reference-only**
for operational reasons (freshness, bandwidth, clean provenance), not a licence
constraint. The optional **hydrated** response (`?hydrate=osm`) is permitted
because we are ODbL and is offered as a convenience. The full rationale and the
constraint that OSM detail is otherwise obtained from OSM directly live in
[osm-data-architecture.md §7](osm-data-architecture.md).

## 5. Attribution in responses

Every OSM-derived tile and REST response carries `© OpenStreetMap contributors`;
Commons data carries `© Cycling Commons contributors (ODbL)`. Today the PoC
carries it in the body: `/v1/map-config` has an `attribution` string, and every
`/v1/search` collection carries `licence` and `attribution` foreign members.
For the keyed v1, attribution is delivered three ways so a consumer cannot
miss it:

- TileJSON `attribution` (MapLibre renders it in the map's attribution control).
- An `X-Attribution` response header on REST responses.
- A documented **required attribution string** consumers must display, published
  alongside this contract.

Photos are not ODbL: each carries its own licence (CC BY-SA in one of its
versions) and its creator. The string to reuse on `/developers` and `/licenses`
says so: "Photos © their creators, under the licence named with each photo"
(owner 2026-10-09). Photos reach the API on `/v1/items/{id}` and
`/v1/routes/{id}`, each with its licence and its credit
(`App\Api\V1\Dto\PhotoEntry`). A rider's photo is credited by link, never
by a name ([photo-uploads.md §1](photo-uploads.md), item 3c): `credit` is
null and `credit_url` is its `/photo/{uuid}` page, which names the
photographer as they chose at the moment it is read. A Wikimedia Commons
photo carries the author string, `creditUrl` and `source` Commons publishes.
Never the alt text or the distance from the pin.

Per [api-strategy.md §7](api-strategy.md) the reward for compliance is
visibility and goodwill; no attribution-policing machinery is built now, and
enforcement is reserved case-by-case.

## 6. Versioning & stability

- **REST** is versioned by the `/v1` path prefix. Additive changes (new
  endpoints, new optional fields) stay within `v1`. A breaking change ships as
  `/v2`, with `v1` kept through a deprecation window and `Sunset` headers on the
  deprecated routes.
- **Tiles** are versioned by the TileJSON `version` plus stable source-layer and
  field names (§2.1). A breaking schema change ships as a **new tileset URL**
  (e.g. a v2 artifact served alongside the v1 `coverage.pmtiles` through the
  deprecation window), so a consumer's bound style layers never break silently
  under them.

## 7. Consumer integration: a worked example

This is the keyed v1 flow. The PoC needs no key, and its tile URLs come from
`/v1/map-config` (§2.2); the wiki walk-through under `wiki/developers/api/`
shows the PoC version end to end.

A typical consumer runs MapLibre and already stacks a basemap, its own
administrative polygons, and its own points of interest on one map. Adding the
Cycling Commons layer is additive:

1. **Get an app key**, self-serve in the Commons account shell (§3).
2. **Add the data source** to the consumer's existing MapLibre style, beside its
   basemap and its own sources:

   ```js
   sources: {
     cc-coverage: { type: 'vector',
                    url: 'pmtiles://tiles.cyclingcommons.org/{key}/coverage.pmtiles' }
   }
   ```

   Read the TileJSON to discover source-layers and fields (§2.1).
3. **Add style layers** binding to `coverage_poi` / `coverage_region`. The
   consumer either authors its own look or imports the CC reference style and
   overrides per layer:

   ```js
   { id: 'cc-bike-services', source: 'cc-coverage', 'source-layer': 'coverage_poi',
     filter: ['==', ['get', 'letter'], 'D'],
     type: 'symbol', layout: { 'icon-image': 'app-bike-icon' } }
   ```
4. **Wire REST for interaction.** On map click or search, call
   `GET /v1/search` and `GET /v1/items/{id}` and render the result in the
   consumer's own drawer UI. The tiles draw the ambient layer, REST hydrates
   the detail.
5. **Show attribution.** Add the required Cycling Commons + OpenStreetMap
   attribution strings to the map's attribution control (§5).
6. **Contribute back** (registered partner apps). When a consumer's user adds
   or edits a spot that belongs in the Commons, `POST /v1/contributions`
   routes it into our moderation loop (§8).

## 8. Write / contribution API

The write path ("as frictionless as possible",
[api-strategy.md §6](api-strategy.md)) routes a third-party submission through
the **existing** contribution → moderation → retention machinery
([moderation-and-contribution.md](moderation-and-contribution.md)); it adds only
the API entry point, not a new lifecycle.

`POST /v1/contributions` accepts a submission for a catalogue item (a new item,
or an edit to an existing `osm_ref` / item id) and opens a submission exactly as
the in-app improve form does, subject to the same materialize-on-edit and
moderation rules ([osm-data-architecture.md §6](osm-data-architecture.md)).

**Decided, the write-auth model (owner, 2026-07-31): per-app key plus
app-scoped author reference.** The end user of a consuming app never needs a
Commons account; the app is the authenticated, accountable party. This extends
the account layer's identity model ([account-and-auth.md §9](account-and-auth.md),
where the stable opaque identifier *is* the identity and the display name is a
non-unique label) across the API boundary. Two alternatives were rejected:
OAuth user-delegation demands a Commons account we explicitly do not want to
require, and a single per-app pseudo-author has no per-author provenance,
which the app-scoped reference below provides.

- **The app authenticates.** Writes require a write-scoped key issued only to
  **registered partner apps** (an `api_app` registry: name, key hash, scopes,
  status) under a partner agreement covering consent enforcement,
  takedown/attribution-change relay, and moderation cooperation.
- **The author is an app-scoped reference.** Every contribution carries
  `author_ref`, an opaque, stable, per-user token the app generates (e.g. an
  HMAC of its internal user id). We cannot resolve it to a person and the app
  never sends us who it is; but it gives moderation continuity ("this
  author's 3rd contribution, 2 approved"), per-author rate limits, and
  per-author blocking without blocking the whole app.
- **The name is optional and non-unique.** `author_name` is a display string
  the end user chose to share, sanitized like any stranger-authored free text
  ([security-architecture.md §4](security-architecture.md)); absent, the
  contribution renders anonymous.
- **Consent travels with the call.** The app presents the same consent
  contract the site enforces (own work · CC BY-SA 4.0 for media
  ([photo-uploads.md §4](photo-uploads.md)); ODbL for data) and asserts it
  with the contract version in the request; the consent record is stored
  keyed to `api_app_id` + `author_ref`. The partner agreement is what makes
  that assertion binding.
- **Storage: a second origin, not a second lifecycle.** `submission`, media
  and consent rows gain `api_app_id` + `external_author_ref` +
  `external_author_name`; `user_id` is nullable and a CHECK keeps a row
  from ever naming both a Commons user and a partner app (owner
  2026-10-12: "never both"; a row with neither is a deleted rider's).
  Same queue, same
  retention, same materialize-on-edit rules; moderators see "via app X ·
  author #a1b2 (2 approved before)" plus the optional shared name. The
  external author fields sit behind the personal-data fence like the rest of
  the table ([public-api-personal-data-boundary.md
  §1.3](public-api-personal-data-boundary.md)).
- **Attribution resolves at render time, so it stays revocable**
  ([photo-uploads.md §5d](photo-uploads.md)): a user who deletes their
  account in the partner app has the app relay it; we blank the stored name
  and every already-downloaded copy of a file retroactively resolves
  anonymous, the same deletion promise Commons accounts get.
- **Abuse controls, outermost first:** per-app quotas → per-`author_ref`
  limiters → the moderation queue itself → key suspension as the big hammer.

### 8.1 As built (2026-10-12)

- **Registry.** `api_app` (migration `Version20261012010000`): name,
  contact address, `key_hash` (SHA-256, unique), `key_prefix` (`ccp_` and the
  first 4 characters after it, for the listing), `scopes` (`contributions:write`),
  `status` (`active`, `suspended`), `last_used_at`. DBAL only
  (`App\Api\Partner\ApiApps`), outside the ORM schema like `job_run`.
  Registered by an operator with `app:api-app register "<name>" <address>`;
  the key is printed once. There is no self-serve page: an app writes only
  under a partner agreement.
- **Request.** `{letter, item_id?, osm_ref?, lang?, name?, geometry?, fields?,
  author: {ref, name?}, licence: "ODbL-1.0"}`. `lang` is the language the
  name and fields are written in, one of `en fr nl de es`, English when
  absent (`invalid_lang` otherwise); the curator sees it on the card
  ([moderation-and-contribution.md](moderation-and-contribution.md) §3.1d).
  Checked by
  `App\Api\V1\ContributionRequest` before anything reaches the queue: a
  letter `/v1/catalog` marks `contributions` (B, C, D, E, F, G, O, P, Q:
  the places a pin locates; a road surface, a climb and a route keep their
  own editors on the site), the letter's `accepted` fields with the values
  its form allows, an http(s) address for a link, text no longer than the
  form's limit with control and invisible characters removed. An edit names
  a **served** item (an app cannot edit what it cannot read), or the same
  author's own new place still waiting for a curator, so the app can revise
  it or answer a "needs info" question, as a rider does on the site; it
  sends only what changes, and `null` clears a field. The body is at most
  32 KB.
- **Intake.** `CatalogContributionService::submitFromApp()` turns the
  request into the form's own payload and runs the site's `submitAdd()` /
  `submitImprove()`, with the submitter an `App\Contribution\ApiAuthor`
  instead of a `User`: the same validation, materialize-on-edit for an
  `osm_ref`, OSM-candidate refresh, and amend-not-twin for a second open
  edit by the same author (matched on app and reference). Never applied at
  once (nobody behind it is a curator), no media, no curator answers, no
  ticks: only the keys in `APP_KEYS` pass.
- **Storage.** `submission.api_app_id`, `external_author_ref`,
  `external_author_name`; `user_id` stays NULL, which the moderation code
  already reads as "nobody to message", so a decision sends no mail or
  in-app message. Two CHECKs: never a rider and an app on one row
  (`submission_one_origin`), and an app row always names its author
  (`submission_app_author`). The licence assertion is stored in the
  submission's `payload._consent`.
- **Desk.** The queue and the history name the author as
  `DeskRider::ofApp()`: "Sam (Example Rides)", or "#u-8f3a (Example Rides)"
  without a shared name. Public pages show such a contribution as anonymous
  (no rider row).
- **Status and erasure.** `GET /v1/contributions/{id}` answers the calling
  app's own rows only (`status`, `item_id`, `decided_at`,
  `decision_note`, private cache). `DELETE /v1/authors/{ref}` blanks the
  shared name on every row of that app and reference and answers 204 either
  way.
- **Limits.** `api_app_write` (600 an hour per app, own pool), then
  `contribution_submit` (20 an hour) per author, keyed on the app and a hash
  of the reference, as for a rider; Valhalla budgets the same way.
- **Browsers.** The write calls answer no cross-origin preflight
  (`PublicApiCorsSubscriber` allows GET only): a partner key belongs on a
  server.

**Differences from the design above, for the owner to confirm:**

- Consent is the request's `licence: "ODbL-1.0"` stored in the
  submission payload, not a `consent_record` row keyed to the app and
  author: `consent_record` is the photo consent, and photos do not travel
  through the API yet. Photo contributions need that record first.
- The desk queue and history name the author and the app but not yet
  "(2 approved before)"; the trash bin and the report resolver still name
  an app's row as a removed rider, because they read the rider alone.

## 9. Open decisions (pending owner)

- **Route tiles at v1** (§2.1): the per-country route archives exist and the
  PoC serves them unkeyed via `/v1/map-config`; the open question is whether
  v1 keys them.
- **Key/URL scheme for tiles** (§3): key path segment vs. signed URL, and the
  referer-allowlist policy.
- **Best-of response composition** (§2.2): built 2026-10-12 as one list per
  votable category (climbs, places to sleep, scenic views, history and
  culture, routes), the same closed rounds and places `/best` shows, no
  rows below the ranking threshold and nothing while voting is off. Built
  without the owner's word: confirm or change.
- Pricing numbers, billable-unit definition, and bulk-export reconciliation are
  **inherited from [api-strategy.md §10](api-strategy.md)** and not reopened
  here.

## 10. Relationship to other specs

This is the technical contract layer: it sits **beneath**
[api-strategy.md](api-strategy.md) (business and access posture) and **beside**
[osm-data-architecture.md §7](osm-data-architecture.md) (data-serving policy),
and consumes the licensing, reference-only policy, pricing tiers, and account
boundary from those documents unchanged. Endpoint- and tile-level facts (schemas,
routes, auth mechanics, versioning) are owned **here**; business rationale stays
in api-strategy.md and data policy stays in osm-data-architecture.md.
