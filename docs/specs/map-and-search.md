<!-- SPDX-License-Identifier: AGPL-3.0-only -->

# Map & Search

**Status:** canonical reference · **Audience:** contributors to Cycling Commons

This is the map/search presentation contract that
[osm-data-architecture.md](osm-data-architecture.md) §8 delegates to: how the
full Commons is surfaced on `/map` — the icon rail and its drawer, the
tooltip/drawer selection
model, layer rendering, search, deep links, ride-check, street-level imagery —
and which of those contracts are approved but not yet built. It consumes the
data model unchanged; it never defines data semantics.

**Ownership boundaries.** Schema/identity/serving of catalog data:
[catalog-data-model.md](catalog-data-model.md). Per-type edit contracts and the
lifecycle/votability funnel: [edit-items/README.md](edit-items/README.md).
Submission/moderation/confirmation machinery:
[moderation-and-contribution.md](moderation-and-contribution.md). The R route
domain (states, votes, rides, corrections, GPX endpoint):
[route-domain.md](route-domain.md). CSP/CSRF/sanitizer/limiters:
[security-architecture.md](security-architecture.md). The coverage pipeline that
serves OpenStreetMap reference data (tiles, coverage search and nearby):
[coverage-provider.md](coverage-provider.md).

Implementation surfaces: `web/assets/map/map.js` (all client behaviour),
`web/assets/map/catalog-load.js` (boot), `web/templates/map/index.html.twig`
(shell + injected globals), `App\Controller\MapController`,
`App\Controller\RideCheckController`, `App\Catalog\RideCheckService`,
`App\Catalog\CatalogSchemaProvider`.

---

## 1. Principles

1. **The map is the showcase; the Layers panel is the catalog index.** Its
   controls expose the full lettered taxonomy as individually toggleable layers
   with live counts. Search, the view mode (Best of / Confirmed / Everything), and the filter chips
   *compose* to define the visible feature set — that panel is a navigable index
   of the Commons, not a settings panel.
2. **Display toggle ≠ discoverability.** The view mode governs
   **ambient map density only**. Search and the town card are intent-driven
   surfaces and always reach the **full Commons**; "too much" is solved by
   ranking and collapsing (curated first, community tagged and capped), never
   by hiding. (Approved 2026-07-15; presentation details in §12, shipped via
   [coverage-provider.md](coverage-provider.md).)
3. **Omit unknowns.** A drawer record row renders only when the attribute has a
   real value — unknown fields are never rendered blank and never invented.
   The registry-driven empty-prompt rows (§6.2) are the one deliberate
   exception: they render *as invitations to contribute*, visually distinct
   from data rows, never as values.
4. **Honesty labels.** Anything derived, simulated, or illustrative says so on
   the surface where it appears: the ride heatmap and planner are labelled
   illustrative/faked (§11), route surface breakdowns carry an
   "estimate · N% of route mapped" method note, best-of is derived (never
   hand-set — funnel in
   [edit-items/README.md](edit-items/README.md#item-lifecycle-and-votability)).
5. **Never break on missing externals.** Every third-party dependency (basemap,
   Photon, Mapillary) degrades silently to a working map. The region boundary
   and the editor's road snapping are served by us (`RegionBoundaryProvider`,
   `RouteSnapper`), so neither is an external at all. Same for empty catalog
   pools: `catalog-load.js` boots `map.js` even
   when the catalog fetch fails.

## 2. Map shell and boot contract

- **Stack:** MapLibre GL JS **6.8.0**, vendored same-origin and undigested at
  `web/public/lib/maplibre-gl/6.8.0/` (three `.mjs` files plus the stylesheet;
  see [security-architecture.md §2.5](security-architecture.md) for why it sits
  outside AssetMapper and what nginx has to know about `.mjs`). OpenFreeMap
  `liberty` basemap style, attribution control
  `© OpenStreetMap contributors · ODbL`.
  Optional Esri World Imagery satellite base (hidden by default, `#baseSeg`
  Map/Satellite toggle, shown only when a key is configured; the key and its
  terms are recorded in [data-source-register.md](data-source-register.md)).
  The region boundary renders as a
  spotlight mask + solid outline; it is decorative — failure only logs. It
  comes from **our own** `/map/region/{slug}/boundary`
  (`RegionBoundaryProvider`, simplified and cacheable), not from Nominatim:
  that fetch was both an external dependency and a usage-policy problem at
  any real traffic.
- **Getting MapLibre onto the page.** v6 ships ES modules only, so there is no
  `maplibregl` global to load: one inline `<script type="module">` in the
  template imports the library and assigns `window.maplibregl`, which every map
  module reads. That module is deferred, so `catalog-load.js` (which builds the
  map instance while evaluating) is `type="module"` too, and runs after it. The
  head preloads both halves of the library (`maplibre-gl.mjs` and the
  `maplibre-gl-shared.mjs` it imports) with `modulepreload`, because the second
  is otherwise only discovered once the first has been parsed.
- **Our layers and sources skip MapLibre's per-call style check** (`map-init.js`,
  owner 2026-10-17). `Style.addLayer` and `Style.addSource` check a new layer or
  source against a serialized copy of the whole style, so n layers copy the
  style n times; a map preset switching the route and surface lines on adds
  about 300 layers, and opening the planner took 3 to 5 seconds in Firefox. The
  map instance's `addLayer` and `addSource` pass `validate: false`, MapLibre's
  own option for this; before the style exists they keep the checked path.
  Measured in Firefox: route lines on 806 to 53 ms, surface lines on 2,273 to
  198 ms. `map-fast-layers.test.cjs` pins the three MapLibre internals the
  wrapper relies on, so a MapLibre upgrade that changes them fails there.
- **Overzoom tiles are not cut** (`catalog-load.js`, `zoomLevelsToOverscale:
  undefined`). MapLibre 6 cuts a tile above a source's highest zoom out of the
  z14 tile and caches the cut with only the source layers visible at that
  moment. A category switched on between z15 and z16 then drew nothing until
  the camera moved: Hoorn station stayed hidden at z15.5 after "Getting there"
  was switched on. With the option off, MapLibre stretches the z14 tile, as
  MapLibre 5 did. `map-overzoom-off.test.cjs` pins the option and the MapLibre
  parts it relies on.
- **Every module of the map's static import graph is preloaded**, read from
  AssetMapper's import graph by `cc_module_graph('map/map.js')`
  (`App\Twig\ModuleGraphExtension`, owner 2026-10-11): the entry first, then
  each static import, nearest first, never a lazy `import()`. A browser does not
  walk an import graph for `modulepreload`, so each module left off is fetched a
  round trip later, once the module importing it has been read; the hand-kept
  list this replaced had drifted to 30 of the 76. In production the list is
  cached in the system cache, keyed by the compiled asset manifest, so a deploy
  with new files builds a new list; without a compiled manifest (development) it
  is walked on every request. `ModuleGraphExtensionTest` pins that the page
  preloads the whole graph, each module once.
- **The import map must come before every module script AND every
  `modulepreload`, and that is a hard constraint, not a preference.** A browser
  honours an import map only while no module load has been triggered yet. A
  `<script type="module">` triggers one. So does a
  `<link rel="modulepreload">`, which is why the whole preload block on this
  page sits below `importmap()` and not up in the preamble where a preload
  would normally go. Either one above it makes the map be discarded. On this page the map is the only thing that resolves the rewritten
  relative imports AssetMapper emits, so losing it means `/assets/map/i18n.js`
  and its siblings are fetched at paths that exist nowhere, 404 into
  `index.php`, and return HTML the browser refuses on MIME type: no map at all.
  Firefox does exactly this; Chromium survives the same page, so a green
  Chromium check is not evidence. The MapLibre boot module and its preloads
  therefore both sit **below** `importmap()`, beside `catalog-load.js` and the
  rest of the preload block. `tests/Smoke/ImportMapOrderTest.php` pins both
  orderings (module scripts and module preloads).
- **No WebGL2, no map.** v6 dropped WebGL1 and now **throws**
  `GPUInitializationError` from the `Map` constructor where v5 returned a map
  that silently never painted. `catalog-load.js` catches it, puts
  `map.gpu_unsupported` in the map area (`.map-gpu-error`) and does not inject
  `map.js`; the contribution wizard does the same in its own box and carries on
  without a map, so a browser with no GPU costs a rider the pin, not the
  contribution.
- **Boot sequence** (`catalog-load.js`): read `GET /map/catalog/stamps.json`
  (preloaded by the page) → fetch `GET /map/catalog/region/{rid}.json?v=<stamp>`
  for every region of the active scope, plus the regions a link points into
  (`window.CC_CATALOG_BOOT`), and splice each into an empty payload; nothing
  downloads the whole world (catalog-data-model.md §9.1) → expose the layers
  as the `window.CC_*` globals → apply the
  stays merge (PIVOT features tagged `src='pivot'` and appended once to the OSM
  stays pool — a deliberate merge driving the Tourisme-Wallonie attribution
  branch and a single dot-render path) → inject `map.js`
  (`window.CC_MAP_SRC`). `map.js` **execution** waits on the catalog; its
  **download** does not — the template preloads it so both requests are in
  flight together. Catalog-fetch failure still boots the map (empty pools).
  The page preloads `stamps.json`, and the loader asks for it with no extra
  header, because a preload only counts when the request matches it exactly.
  Pinned by `tests/Smoke/MapPageTest.php::testMapBootsFromCatalogEndpoint`
  and `tests/js/catalog-area-first.test.cjs`.
- **`_styleReady` rule:** `render()` no-ops until the map `load` event flips
  `_styleReady` — async responses (e.g. the initial best-of fetch) may resolve
  before the style loads, and `addSource`/`addLayer` throw on an unloaded
  style. The `load` handler runs `render()` itself and sees all state mutated
  so far.
- **Boot runs whether or not `load` is still coming** (`map.js`): the whole
  handler above is the named `bootMap()`, and `map.js` calls it at once when
  `map.isStyleLoaded()` already holds, otherwise binds it to `load`. `load`
  fires once and is never replayed, while `map.js` is injected only after the
  catalog fetch resolves; on a slow catalog (1.3 s against a 0.6 s style) that
  injection lands after the event, and a map that only listened would get no
  catalog pins, no coverage layers and no deep link at all.
- **Page-injected globals** (all nonce'd inline scripts in
  `templates/map/index.html.twig`):

| Global | Content | Audience |
|---|---|---|
| `CC_CATALOG_BOOT`, `CC_MAP_SRC` | the catalog regions a link needs beyond the scope + digested map.js URL | all |
| `CC_FIELD_SCHEMA` | per-type display-field schema, localized per request (§6.2) | all |
| `CC_I18N` | every string map.js renders itself (`MapController::mapI18n()`); English fallbacks stay inline in map.js so it works standalone | all |
| `CC_PREFS` | `{bikes:[], styles:[]}` value-lists; `[]/[]` for anonymous (§4.4) | all |
| `MAPILLARY_TOKEN` | from `%env(MAPILLARY_TOKEN)%` via `twig.yaml` (§10) | all |
| `CC_RIDECHECK` | `{url, token}` — ride-check endpoint + stateless CSRF token | `ROLE_USER` block only |
| `CC_MY_AREA` | `{lat, lng, place, radiusKm, regionIds, countryCodes}` (any field may be `null`/empty when no base location is set) plus `{url, token}` for `POST /map/my-area`: feeds `scope.js`'s `myArea` kind (§4.5) | `ROLE_USER` block only |
| `CC_IS_CURATOR`, `CC_PENDING`, `CC_MOD_TOKEN` | pending-submission layer + decision CSRF token | curators with completed 2FA only (`MapController::map()` gates on `TwoFactorPolicy::requiresSetup()`) |
| `CC_SEEN_TOKEN` | CSRF token for `POST /moderate/seen`: opening a pending submission in the drawer, or a Data finding with `?finding=`, records that this curator opened it, and each `CC_PENDING` row carries `unseen` so a search result for one not opened yet carries the unseen bar (moderation-and-contribution.md §5.2f, `assets/map/desk-seen.js`) | same curator block |

- **No preferences endpoint:** rider preferences and i18n ride the page render;
  only the catalog, history, best-of, community, confirmation, and ride-check
  data travel over fetch.
- **CSP:** `App\EventSubscriber\CspSubscriber` — `'unsafe-eval'` is added to
  `script-src` **only** on the `/map` route, solely because mapillary-js
  compiles filter expressions with `new Function()`; `connect-src` enumerates
  the map's external hosts — the host-by-feature table is owned by
  [security-architecture.md](security-architecture.md) §2.

## 3. Cacheable read endpoints

For every request the map page makes, in boot order and with who serves it,
see the wiki page `wiki/developers/map-page.md`, "The map page, request by request".

| Endpoint | Purpose | Caching |
|---|---|---|
| `GET /map/catalog/stamps.json` | one freshness stamp per region, so a browser knows which regions moved (catalog-data-model.md §9.1) | public, ETag, **no-cache** (always revalidated) |
| `GET /map/catalog/region/{rid}.json` | one region's rows in the payload's shapes; the map is built from these | public, ETag, max-age 86400, **URL-versioned by the stamp** |
| `GET /map/item/{id}/history` | per-item change log for the drawer's "Recent changes"; empty list (200) for never-edited items, never 404 | public, ETag, max-age 60 |
| `GET /map/best-of?season=&bike=` | ranked verified-route ids for the Curated facet (§4.2) | public, ETag, max-age 60 |

All four are exact-path `PUBLIC_ACCESS` in `security.yaml` (the scheb
lazy-firewall caching gotcha — see
[account-and-auth.md](account-and-auth.md) §5).

**The one personal exception.** When a provider takes custody of an item
back, the drawer tells the rider about their own confirmation
(data-provider-hierarchy.md §6.7.3). That sentence is user bound and a shared
cache cannot hold it, so it does not join the drawer body. It is a separate
fragment, `GET /items/{id}/mine` (`ItemConfirmationController::mine`), served
`private, no-store`, requested only for a signed-in rider (`loadMine()` in
`drawer.js`), memoised client-side per item id, and skipped entirely for
anonymous visitors, who hold no confirmations. The drawer body stays public and
cacheable.

That fragment is the **only** route that touches the session. A drawer-body
route that read the user in order to decide whether to render the line would
stop being cacheable and the split would buy nothing (page-caching.md §4). It
degrades too: if the fragment fails the drawer is still correct, only shorter.

**The map holds only the regions it shows** (catalog-data-model.md §9.1). `GET /map/catalog/stamps.json` is revalidated on every boot, and each
region of the active scope is fetched from
`GET /map/catalog/region/{rid}.json?v=<stamp>` and spliced into the payload in
hand: the region's rows out, the slice's rows in. A new scope fetches its own
regions; a moved stamp refetches that region only. The twelve Dutch provinces
are 154 kB gzipped. A rider whose submission is approved reloads into it,
rather than watching their contribution "disappear" until a cache expires.

**Nothing downloads the whole world.** "Search everywhere" asks
`/v1/search?q=` for our own items (§7.1), and a link points the loader at the
regions it needs (`CC_CATALOG_BOOT`): the region of an `?item=` or `?route=`,
every region holding a `?feature=` name, region `0` for a place no region
holds. Freshness is region-bound: a curator's decision in Wallonia moves only
Wallonia's stamp (owner 2026-09-16: "the token must be region bound").

An **already-open map tab hot-refreshes on tab return**: a
moderator's loop is approve-in-the-desk-tab → switch back to the open map, and
that tab asks for nothing on its own. catalog-load.js re-reads the stamps on
`visibilitychange`/`focus` (throttled) and pulls only the regions on screen
that moved; a change calls `window.__ccApplyCatalog` (registered by map.js):
`populateCatalogLayers()` re-maps climbs, routes, hazards and the surface
features from the new variables, `refreshPools()` (osm-pools.js) swaps every
pool's data, re-seeds its cluster source and drops the on-screen markers so
they are minted again from the new properties, the search index is rebuilt,
the tile dedupe filters re-apply, and `render()` runs, so a stand approved on
the desk gets its new icon and its new drawer in the open tab (owner: "it
should invalidate the old drawer and icon cache").

## 4. The shell: icon rail and drawer

An icon rail and a drawer that opens one section at a time (owner-approved
2026-08-20 from a clickable prototype): the map gets the room by default and a
rider asks for one section at a time.

### 4.0 Rail, drawer, corner

**The rail panel ships closed, unless the URL names one.** `/map?panel=<key>`
(`search`, `layers`, `tools` or `key`) opens that section on load; an unknown
key leaves the map closed. The home page hero's "Check your route (GPX)"
button links to `/map?panel=tools`, so the GPX ride check is one tap from the
front door instead of behind an unlabelled rail icon (owner 2026-09-25).
Arriving on `panel=tools` also cues the GPX button (`cueGpx()` in
`shell.js`): an orange arrow on the map just right of the drawer, level with
Choose GPX, and a pulse on the button itself. Both go away on the first click
of the button or when the panel closes. Where the drawer leaves no room beside
it (a phone), the pulse shows alone.

**Opening a place closes the rail panel** (`closeRailPanel()` in `shell.js`,
called by `showDrawer()` in `drawer.js`; owner 2026-09-16). The rider has
chosen: the panel would otherwise keep a third of the map, and a route framed
clear of the right-hand feature drawer would sit behind the panel instead.

`showDrawer()` is the ONE way the feature drawer opens, and every path goes
through it: a record (`openDrawer()`), a town or city card and a pasted
coordinate (`places.js` `renderPlaceCard()`), the ride summary (`ride-check.js`
`renderRideDrawer()`) and a curator duplicate (`duplicate-resolve.js`). It
closes the rail panel, opens `#drawer`, syncs `.map-wrap` so the top-right
toolbar steps aside, moves focus into the panel and resets the phone sheet to
half height. `showDrawer({fresh: true})` is a NEW record: it also unfolds the
drawer and scrolls it to its top. A re-render of the card already showing (a
town's nearby coverage landing a second later) passes nothing, so it can
neither scroll the rider back nor unfold what they folded.
`rail-shell.test.cjs` pins both halves: `showDrawer()` closes the panel, and no
map module opens `#drawer` behind its back.

- **The rail** is 48px on the left edge, at every screen width. Top: the brand
  mark. Then one icon per rider section, in this order: **Search & region**
  (magnifier), **Layers & filters** (layer stack), **Ride tools** (bicycle).
  A fourth, **Plan a ride**, is specified in
  [route-planner.md](route-planner.md) section 3 and pending.
  After a spring and a hairline: the **theme** sun/moon (§4.6), a **≡** button
  whose flyout carries the site nav and the language menu, and the **account
  avatar**, which keeps its unread bulb visible on the rail rather than hiding
  it inside the flyout. The active icon is trail orange with a 3px orange notch
  on the rail's edge; tooltips are mono uppercase, to the right of the button.
- **The drawer** is 320px, between the rail and the map, and shows **one**
  section at a time. The same icon again, the ✕ in its header, or Escape closes
  it. It ships **closed**: the map is the hero. `shell.js` owns all of this and
  exposes no global; no other module opens or closes a panel. Escape defers to
  anything nearer that owns the key - the search dropdown inside the drawer,
  and the feature drawer, lightbox and climb profile over the map. Because the
  drawer is a flex sibling of the canvas, `map.resize()` runs after the 180ms
  width transition (plus a timer, since `prefers-reduced-motion` fires no
  `transitionend`).
- **Three sections, and why they are three.**
  - **Search & region** is one panel because a region is where you search
    (owner: "search is in a region so those 2 must be combined"). The heading
    names the active scope, the results follow, the widen ladder is the last
    results row (§4.5), and the region grid and My area sit below them.
  - **Layers & filters** is one panel because view mode is a filter too (owner:
    "people will not understand why they are missing data"). Order: view mode,
    the layer list, MAP OVERLAYS, then FILTERS under mono sub-headers. FILTERS
    leads with the **Best-of season and bike** facets, not the View mode
    band: they narrow harder than any chip under them, and a rider looks for a
    bike control among the filters (2026-08-20). They stay hidden outside Best of, the only mode they change
    anything in. The heatmap's own season chips stay LAST in the block, as far
    from them as it allows: two controls called "season" must never sit side by
    side.

    Both are **multi-select chip rows**, not single-value dropdowns (owner
    2026-08-20: "no multiple select option as in my profile"). They open on
    the season we are in today and on EVERY bike the rider's profile carries
    (every bike when it carries none). They follow the rule of every chip row:
    a chip that is on is used, one that is off is not. Both are `.f-match`, so
    their widest state is every chip on and the pill's Show all ticks them all.
    `bestOfParam()` (`filters.js`) turns a row into the query: every chip on
    sends an empty list, which the server reads as the whole vocabulary
    (route-domain.md §8.1); some on send those; none on asks nothing and Best
    of shows no route. Example: seasons Summer only and every bike on asks
    `season=summer&bike=`; with no bike on, the subtitle reads "Best of ·
    Summer · No bike" and no route is drawn. The class and the rule are pinned
    by `rail-shell.test.cjs` and `best-of-chips.test.mjs`. Show all is also the
    one reset in this block that must reach the SERVER, because the ranking is
    computed there.

    **A filter only appears when its layer can be filtered** (owner 2026-08-20:
    "still find the filter too crowded"). Climb surface, traffic and effort
    describe climbs; stay accessibility describes stays. Each pair of header
    and chips lives in a `.fsub[data-layer]` wrapper, and
    `panels.js syncFilterGroups()` hides it whenever that layer is switched off
    or holds nothing in the current scope - the rule the legend and the overlay
    rows already follow. Gated on `total`, NEVER on `shown`: `shown` already
    has the chips applied, so a rider who filtered a layer down to nothing
    would watch the filter that did it disappear, with no way back.
- **The panels label, they do not lecture** (owner 2026-08-20: "no need for
  all those explanations. people know how filters work"). Sub-headers name the
  facet and stop. The one place that still explains itself is view mode, whose
  three words are product vocabulary rather than a filter mechanic.
  - **Ride tools** holds Check my ride, Scout, Add a climb, Propose a route
    and Contribute, in that order (§8.1).
    The low-zoom/curator-scope hint stays ON the map instead, beside the zoom
    controls - it has to be readable while a rider is zooming, and the drawer
    is closed by default. Beside, not above: stacked, it covered the z-level
    badge that shares MapLibre's bottom-left corner.
- **An overlay row says whether it is on.** The two MAP OVERLAYS rows carry
  the same right-hand state column every layer row uses for its `shown/total`.
  Without it a dimmed swatch beside a dimmed name with nothing on the right
  reads as disabled rather than off: in that list the number is what says a
  row is alive.
- **Filter transparency, always on the map.** When a chip filter narrows the
  catalog, a pill at the bottom of the map says so and offers a one-tap **Show
  all**, and the Layers icon wears an orange dot. The pill is folded into an
  orange **"!"** mark (owner 2026-10-15): hover or focus opens it, a click on
  the mark keeps it open, and the next click folds it back into the "!"
  (`#fpillMark`, `aria-expanded`; `filter-pill-mark.test.cjs`). It sits at
  the map's left edge above the zoom buttons, the compass and their zoom-level
  badge (13.2rem up; owner 2026-10-19: with the compass the column grew and at
  9.2rem the mark sat on the badge again), and just above the
  ride's profile strip while that is open, opening to the right (owner
  2026-10-15: centred, it covered the strip). The Plan icon wears the
  same dot while a stop of a ride is on the map
  ([route-planner.md](route-planner.md) section 3). The zoom hint and
  the curator picking bar sit 4.2rem up from the map's bottom edge
  (map.css), above the attribution strip, so no message prints across the
  credits. The bottom-right corner is a stack of two, bottom to top: the
  bug circle at 3.4rem ([contact-and-support.md](contact-and-support.md), the
  floating button) and the overlay key box at 6.65rem (`.legend`), shown
  only while the Road surface or Routes overlay is on, clear of the circle, and
  compact: rows 1.55rem apart, tight headings and buttons (owner 2026-10-15). The L key presses its
  fold button (the three stripes), except inside a text field or with Ctrl, Alt or the command key
  held; the button shows it, a small keyboard and a keycap "L" left of the stripes, hidden on a
  screen without a hover (a phone has no L to press; owner 2026-10-17). A place's drawer folds the
  key while it is open and opens it again when it closes, if the drawer was what folded it; the
  rider's own fold or unfold in between stays theirs (owner 2026-10-18: the key lay over the place's
  buttons). Open, that button sits in the
  top right and the first key shown (Road surface, else Routes) takes the row beside it, so the panel
  starts with its heading and no empty row; folded, the button is the whole panel again. Each key's heading (Road surface, Routes) starts with an eye, open while any of its rows
  shows and shut while none does: it switches all that key's rows off while any is on, else all on,
  by clicking the rows themselves (owner 2026-10-15). Both are visible whether or
  not the drawer is open, which is the point: a rider notices data is missing
  while looking at the MAP. The count is a real tally from the render pass
  (`render.js` `hiddenByFilters()`), incremented at the moment the chips - and
  only the chips - exclude a feature. Mode, scope and switched-off layers hide
  things too and are labelled loudly elsewhere; counting them here would make
  the pill noise on any scoped map. Where the narrowing happens inside the
  coverage tiles there is nothing to walk, so the pill says the map is narrowed
  rather than claiming a zero it has not verified. **Show all** reads the
  markup's own `.f-match` / `.f-optin` declaration, so a filter group added
  later resets without anybody editing the reset.
- **The bottom-left corner is the map's own controls** (`initMapControls`,
  map-init.js), bottom to top: zoom in and out with the **compass** under them,
  **Locate me**, and the live zoom badge. The same controls at every screen
  width. The compass (owner 2026-10-19: "can we add a compass when you click it
  the map always rotates North up") is MapLibre's own (`NavigationControl`,
  `showCompass:true, visualizePitch:false`): its needle shows where north is,
  and a click turns the map north up and keeps the tilt, so the 3D relief keeps
  its view; its label is "North up" in the page language
  (`NavigationControl.ResetBearing`). A **scale bar** (MapLibre's
  `ScaleControl`, at most 100 px wide) sits at bottom-right just above the
  attribution, in the rider's distance unit (`imperial` when the account
  shows miles, else `metric`), in the zoom badge's glass so it reads on every
  base map; it stays out of the zoom column, which ends just under the filter
  pill's mark. While the ride's profile strip is up, the map key stands above
  the scale bar and the attribution (route-planner.md section 4.5). The attribution box at
  bottom-right is capped at the map width minus 4.5rem
  (`.maplibregl-ctrl-bottom-right{max-width}`, map.css), so the long notice
  (OSM, DEM, imagery provider) wraps inside its own box and its last line, the
  one with the credits link, stops right of the zoom column instead of running
  under it. The corner also sits above the attribution
  (`.maplibregl-ctrl-bottom-left{z-index:3}`): on a narrow map the folded-open
  attribution can still meet the buttons, and the buttons win the tap.
- **Locate me** (owner decision 2026-09-15) is MapLibre's `GeolocateControl`
  with `trackUserLocation:false`. One tap asks the browser for permission the
  first time, reads the position once, flies there (zoom capped at 15) and
  leaves a blue dot with its accuracy circle; there is no continuous tracking.
  **The position never leaves the browser**: it goes from
  `navigator.geolocation` to the camera and the dot, and no request carries it
  (privacy-notice.md section 2 records the claim and the copy that makes it).
  The site allows geolocation for its own origin only
  (`Permissions-Policy: geolocation=(self)`, security-architecture.md §2.1).
  - **Where the dot lands.** With no feature drawer open, the middle of the
    map. With one open (and not folded), the same free part a clicked spot uses
    (`pinOffset()`, §6.1): left of the desktop drawer, or the middle of the half
    above the phone sheet. `locateOffset()` in util.js decides; the control
    reads it through a `padding` getter on `fitBoundsOptions`, because MapLibre
    copies those options at the moment it moves the camera. Padding, not
    `offset`: MapLibre's `fitBounds` applies an offset twice (once computing the
    camera, again in the `flyTo` it hands that camera to) and padding once
    (`offsetAsPadding()`).
  - **A lookup that does not work is said in words**, as a map toast
    (`locateErrorMessage()`): a refused permission (browser code 1, including a
    site blocked in settings) says the site is blocked and to allow it in the
    browser settings, then reload (`map.locate_denied`); an unavailable
    position or a timeout says it could not be found (`map.locate_failed`).
    After a refusal MapLibre greys the button with the title "Location not
    available".
  - **Labels** come through the map's `locale` option (`CC_I18N.mapUi`, set in
    catalog-load.js), under MapLibre's own keys:
    `GeolocateControl.FindMyLocation` (`map.locate_me`, "Show my location") and
    `GeolocateControl.LocationNotAvailable` (`map.locate_unavailable`).
- **The top-right corner is two glass icon buttons:** base map (a flyout with
  Map / Satellite; the flyout markup is a **sibling** of the button, never a
  child, because a nested `<button>` is un-nested by the browser) and
  street-level. With no Esri key the whole picker hides, not just the segment,
  so its button can never open an empty menu - and that decision reads the KEY
  (`satelliteConfigured()`, map-init.js), never `map.getLayer('satellite')`:
  the layer is added inside `map.on('load')` and the chrome is built before
  that fires, so the layer question would always answer "no". The Surfaces and
  Cycle-routes toggles are not in this corner: they are layers, and they live
  with the layers.
- **Zebra bands.** Every `.grp` in a panel is a full-bleed band, every second
  one on `rgb(var(--chrome-fg) / .05)`, with a 1px `rgb(var(--chrome-fg) / .14)`
  hairline between consecutive groups - so a long panel reads as stacked blocks
  rather than one column.
- **Phones (≤820px): the same behaviour, not a second layout** (owner
  2026-08-20). The rail stays where it is; the drawer stops taking layout room
  and slides OVER the map, capped at `min(320px, 85vw)` so the map is never
  fully covered. The street-level dock hides the drawer while it is up. There
  is no separate phone layout (no top bar, no filter bottom sheet): two
  layouts would mean two sets of rules to keep true. The FEATURE drawer has its
  own bottom sheet (§6.6).
- **Both themes by construction.** Every rule in the shell reads a `--chrome-*`
  token (§4.6); a test pins that the section hardcodes no brand literal and
  that chrome text never drops below alpha `.65`.
- **Element ids are load-bearing.** `#mode`, `#layers`, `#bestFacets`,
  `#scopeChips`, `#searchTitle`, `#search`, `#searchRes`,
  `#zoomHint`, `#baseSeg`, `#ovStreet`, `#ovSurface`, `#ovRoutes` and the chip
  group ids are bound by `panels.js`, `scope-ui.js`, `scope-header.js`,
  `search-ui.js`, `mapillary.js` and `render.js`. Renaming one breaks its
  module silently.
  `tests/js/rail-shell.test.cjs` pins each panel's ownership and that no id is
  rendered twice, which is the failure a markup move actually produces.
- **Not built:** there is no GeoJSON export control. The design sketch asked
  for one; nothing in the app exports GeoJSON, so it would have been a button
  that does nothing. Owner call 2026-08-20: leave it out until the export
  itself exists (the ODbL credit has to travel inside the file).
- **Dropdowns are ours** (owner 2026-09-18, the whole site 2026-09-19).
  Every `<select>` on every page draws as a button plus a listbox from
  `assets/js/select-box.js` (loaded by `base.html.twig` and by the map page;
  `assets/map/select-box.js` is the modules' door to it) with
  `assets/styles/select-box.css`, not the browser's popup. The native select
  stays in the page, rendered but out of sight, and stays the truth: forms
  submit it, code reads and writes `.value` (the box repaints on a write),
  `change` fires on it (so `data-autosubmit` filters still submit), and the
  browser's own validation still runs on it: a `required` select left empty
  blocks the form and its message shows under the button. The button wears
  whatever the page gave its selects: at load, every stylesheet rule written
  for `select` is copied for `.cc-sel-btn`, so a context's look follows with
  no per-page CSS. The arrow is the one thing not taken over: the button
  draws its own (`::after`) and drops any background image, because the
  site's `select` rule draws the native arrow as one (atlas.css) and copying
  it would put two arrows on every dropdown. One watcher picks up selects added later; `data-native`
  opts one out, and `multiple` or `size` selects stay native. The list is
  `position: fixed` in the colours of the button it opened from, so no panel
  with overflow hidden cuts it off; a button with a clear background (a chip
  on a dark band) has light text for the band behind it, so its list falls
  back to the paper colours for both (2026-10-03: light text on the paper
  list read as an empty dropdown). A dropdown that filters or picks what a
  page shows is a chip, `select.sel-chip` in atlas.css (`--dark` on a dark
  band), the same pill as the filter chips beside it (owner 2026-10-03: "make
  all the dropdowns like chips"): the country on /best, the ballot's region
  and bike, rows per page, the contributors' country, and the curator desks'
  filters and sorts. Form fields keep the underline. Keyboard: arrows, Home/End, type-ahead,
  Enter/Space, Esc, Tab. The button keeps a focus ring even where the page's
  `select` rules remove the outline. Opening lands the button in view at once,
  since the page scrolls smoothly and a button just reached with Tab may still
  be moving. Moving through the options scrolls the list, never the page; a page
  scroll moves the open list with its button and closes it only once the button
  has left the window, and whenever the list closes, focus that was in it goes
  back to the button. An `<optgroup>` is drawn as a `role="group"` labelled by
  its heading. The Scout surface picker uses its `decorate` hook to add each
  class's line.

### 4.1 Layer toggles

Above everything in the panel sits the Presets group: the switches of 4.1
to 4.4 saved under a name, [map-presets.md](map-presets.md).

- The Layers panel lists the catalog layers (localized label + icon + colour), each
  individually toggleable, with a **`shown/total`** count that
  reflects the current mode and filters (`layerCounts()`). **Both parts are
  scope-aware:** `shown` applies mode/filters/scope, and `total` is scoped too —
  curated features gate on `inScope()` and coverage uses the server's per-scope
  count — so a region with no data for a letter reads `0/0`, never the global
  total (a region's list never shows another region's counts). `shown` is
  what the rider sees: a switched-off layer reads `0/<total>`, greyed, and
  our own pool pins count only when the chips let them through, the rule they
  are drawn by (`confShownCount()`, osm-pools.js). The coverage part narrows
  with the stays chips from the server's kept numbers (coverage-provider.md
  §11). The counts request carries `shape=2`, the shape of its answer, so a
  browser never reuses a cached answer (`max-age=3600`) without those numbers.
  Example: 150 Tourisme Wallonie stays and 18,804 OpenStreetMap stays in
  scope, Bike-friendly on, none labelled: `0/18955`. A
  select-all/deselect-all toggle sits above the list. **Default: all catalog
  layers on at load.** Layer labels come from the `item_type.*.label`
  translation keys via `CC_I18N.layers`, so the list can never drift from the
  improve form / drawer wording.
- **The layer list is grouped, and the grouping is the split riders already know**
  (2026-08-02): *Practical · full coverage* (the utilities), then *Emotional ·
  voted by riders* (the votable layers), then, for curators only, *Moderation*
  (the pending-review overlay, which is not a category). The two headings use
  the same vocabulary as the contribute hub's Practical/Emotional sections, so
  one split describes the catalogue everywhere. Membership comes from
  `layer.votable`, which mirrors `ItemType::isVotable()`. It is **not** `exp`:
  `exp` decides what Curated mode hides, and the two disagree on both road
  surface (utility, but filters to curated) and R (votable, but special-cased
  by key). Within a group, `CATALOG`'s own order carries through; that array's
  order stays the **draw** order (`render.js` walks it, so later entries stack
  above earlier ones) and must not be reshuffled for display reasons.
- **No catalog letter appears anywhere a rider reads a category** (2026-08-02
  owner decision). Letters are storage identifiers — `?type=`, coverage tiles,
  `coverage_poi.letter`, the public API — and they stay there. They are gone
  from the layer rows, the drawer type chip, search-result badges, the
  ride-check group badges, the contribute hub cards and the improve/propose
  eyebrows; each of those shows the category's **icon** on its colour swatch
  instead. Once the list is grouped and ordered for humans, letters beside it
  read as a broken sequence, which is what an identifier looks like when it is
  used as an ordinal.
- **A pin's position is `pinPoint()` (util.js), not `featurePoint()`.** They
  answer different questions: `featurePoint()` reads the stored anchor, the
  pin is drawn at the foot (`route[0]`). For a climb with a line the two agree,
  because its stored point is the foot (catalog-data-model.md §6a). The
  curator's pending-review pin, built from the submission's copy of the item
  anchor, uses the same helper, so "Review on the map" marks the climb's foot
  and not whatever sits at its summit. A `new` submission keeps its own point: there is no item yet, and that point is the only record of where
  the place is.
- **Layer stacking is decided in exactly one place**, `liftInfoLayersAboveRoutes()`
  (render.js). It moves each named layer to the top in turn, so the call order
  *is* the z-order, bottom to top: **route lines, road surfaces, climb lines,
  Mapillary, the planned ride's line (`plan-*`, route-planner.md section 3),
  the OpenStreetMap coverage icons (`*-cov`), the selected coverage icon**.
  The icons sit above every line (owner 2026-10-08): a route drawn over a
  place hid it. The planned ride sits above every other line and below the
  icons (owner 2026-10-15): it is the line the rider is drawing right now, and
  the icons are the stops they pick. Climbs sit above surfaces (owner 2026-08-03): underneath, an
  8 px surface line swallows the climb it describes. A climb is a named thing a rider came to look at; a surface
  segment is a property of the road beneath it, and the narrower climb line
  still leaves the surface colour visible on both sides. **Do not fix stacking
  at draw time**: this function runs at the end of every render *and* after
  every selection move, so a `moveLayer` in `drawClimbLine` is silently
  overridden a moment later.
- **The basemap's names sit over our lines.** A road surface, route or road-type
  line drawn over a road name made the name unreadable. `keepLinesUnderNames()`
  (render.js, rule in `names-order.js`) moves every line layer of ours that sits
  above the basemap's first name layer to just under it, in its own order, so the
  order above stands among the lines. The name layer is the basemap's first
  symbol after its last drawn layer (`waterway_line_label` in liberty); the
  one-way arrows among its roads do not count. Five kinds of line stay over the
  names: the planned ride (`plan-*`), the ride check's line (`ridecheck*`), the
  ride a curator reviews (`cc-scout-*`, which scout-review.js keeps on top), the
  region outline (`region-*`) and a lit stretch (`*-hl`, `*-sel`). Icons and
  fills are never moved, so every icon stays over the names. It runs at the end
  of `liftInfoLayersAboveRoutes()` and once a frame after any style change, as a
  layer mounted later lands on top; it moves a layer only when it is out of
  place, so the style change it causes finds nothing to move. The road
  editor's map (the contribute wizard) runs the same rule
  (`moveLinesUnderNamesOn()`, `window.CcLinesUnderNames`) after every style
  change, so its drawn line sits under the names too.
- **The ride heatmap (no letter) is deliberately NOT a catalog entry:** the generated layer
  list holds the lettered types only; the heatmap is a sub-header inside the FILTERS block with its own
  On/Off toggle and season chips (§11).
- Curators additionally receive a **⚑ Pending review** layer
  (`CC_PENDING`-driven, red pins) — moderation behaviour is owned by
  [moderation-and-contribution.md](moderation-and-contribution.md).

### 4.2 View mode: Best of · Confirmed · Everything

- `mode ∈ {curated, confirmed, all}` (button labels "Best of" / "Confirmed" /
  "Everything"). The wire token for the first stays `curated` — it has been the
  DOM contract since the HTML demo, and renaming a live contract to match a
  label is the tail wagging the dog.
- **Three rungs of human endorsement** (owner decision 2026-08-12). The map had
  two settings and a gap between them: the editor's best-of, or every import
  nobody has checked. Confirmed is the question most riders actually have —
  *show me what somebody has vouched for*.

  | Mode | Draws |
  |---|---|
  | Best of | the curated picks (`f.cur`) on experiential layers; utilities as before |
  | Confirmed | anything carrying `f.v` (a rider confirmation, or a curator's verification) **plus** `f.cur` — a true superset of Best of |
  | Everything | the whole catalog, including reference coverage |

  `f.v` is the server's own "somebody vouched" flag (`CatalogProvider`), the same
  one the drawer reads for its "?" badge, so a place cannot be confirmed in one
  and questioned in the other. **Reference coverage stays out of Confirmed**: it
  is OpenStreetMap as it stands, which by definition nobody here has vouched for,
  and a mode meaning "someone checked this" cannot carry the one layer where
  nobody has. Best of keeps showing utility coverage dimmed — finding water was
  never an editorial judgement.
- **A lifted mode is never the rider's mode.** A deep link (§8) and a ride-check
  row (§9) may lift the mode to show one place, always `persist:false`. A lift
  from a loaded ride is also undone: Clear puts back the mode from before the
  ride's first lift, unless the rider picked a mode themselves while the ride was
  loaded, in which case their pick stays (`createRideModeMemo()`,
  ride-places.js).
- **The subtitle under the scope name follows the mode** (`updateSubtitle` in
  `panels.js`): Best of reads "Best of · season · bikes", Confirmed reads
  "Confirmed · places somebody checked" (`map.sub_confirmed`), Everything reads
  "Everything · full catalog". A transient lift (§8, §9) updates it too.
- **It is called "Best of", not "Curated best-of"** (owner 2026-08-12): Confirmed
  is curated too — a curator verifying a place *is* curation — so putting the
  word on one rung claimed a difference that is not there.
- The first rung's axis is **votability**, not verification — see the funnel in
  [edit-items/README.md](edit-items/README.md#item-lifecycle-and-votability).
- **Experiential layers** (`layer.exp`: climbs, stays, scenic, history) filter
  to `f.cur` in Curated. The curated pool pins (`osm-pools.js` `poolVisible`,
  our own items clustered per layer) ask the same `modeShows()` as every other
  pin, so a verified place that nobody picked draws in Confirmed, not in Best
  of (owner 2026-09-15, Veteranenmonument); utility layers always draw their confirmed pins, and
  their unverified OSM dots draw only in Everything (this gate changes under
  §12). **R routes** honour a server-computed best-of: Curated mode fetches
  `GET /map/best-of` for the active *(season, bike)* facet (the `#boSeason` /
  `#boBike` chip rows, shown only in Curated, plus `&region=` for a named
  region or My area), flags the returned ids `cur`, and filters to them. Only votes in the latest round of each picked season count
  (route-domain.md §8d). Membership only: the server's rank order is latent
  until a ranked-list UI consumes it. Facet switches are race-guarded (`_bestOfReq`
  token); on fetch failure Curated shows no picks rather than a stale set.
- The facets open on today's season and on every bike the rider's profile
  carries (`CC_PREFS.bikes`); with none, every bike chip is on and the server
  ranks all bikes (§4.0). A row with no chip on asks nothing: Best of shows
  no route.

**NAMING: the mode is called "Best of" to riders, `curated` to the code.**
Riders never see the word *Curated* as a mode name in any locale: it is
**Best of** (en), **Best-of** (fr/nl/de), **Lo mejor** (es), from
`map.curated` / `moderate_regions.mode_curated`. The identifier stays
`curated` everywhere it is an identifier: the `default_map_mode` column value,
the `?mode=` parameter, the `data-m="curated"` attribute, the translation KEYS
and the readiness settings (`map.curated_default_*`). This spec says "Curated
mode" for the code path; that is the identifier, not the label.

Do not "fix" one to match the other in either direction, and beware two words
that look like the same rename and are not:
- **`regions.status_curated`, "Curated"** is a region's **stewardship**
  status, meaning *a curator looks after this region*. Nothing to do with the
  map mode.
- **"curated picks"** is content a curator marked, which is what the readiness
  gate counts. Also not the mode.

The label is the same on every surface that names the mode (the map, the
Regions desk, the region-status legend, the admin settings labels), in all five
languages.

- **Which mode the map OPENS in.** The global default is
  **Everything**, not Curated: Curated hides every non-curated experiential item,
  so on an under-curated region it would show a near-empty map behind a panel
  counting hundreds of places (the owner's "1488 where to sleep, 0/1488"). A region opens
  in Curated only once a moderator has flipped `region.curated_default`, and that
  toggle is **gated** on a readiness count — curated items on the experiential
  letters in a served state (`ItemState::servedSqlTuple()`: a retired,
  rejected or still-submitted row keeps its `cur` flag but is on no map, so it
  does not count) plus verified routes with a season vote, against
  `map.curated_default_threshold` — so it cannot be set prematurely. Utility
  letters do not count towards readiness: they render in both modes. The gate
  lives on the curator **Regions** desk (`/moderate/regions`), scoped like every
  other desk. Load-time precedence: the rider's saved `users.default_map_mode`
  (profile, NOT localStorage — shared devices) → an anonymous visitor's own
  localStorage choice → the active region's flag → Everything. Resolved once at
  load; a later scope change never re-resolves. `MapViewMode::Confirmed` joins
  the stored preference (`users.default_map_mode`) and the toggle's persistence
  endpoint; no migration — the column stores the enum's string value.
- **Confirmed looks thin until riders fill it, and that is honest.**
  Unlike the Curated trap
  above, an empty Confirmed is a true statement about the data rather than a
  filter hiding data that exists — and it is the one screen that gives a rider a
  reason to press Confirm. If it ever needs widening, the open alternative is
  "in the Commons" (our catalog items, confirmed or not), which shows something
  on day one but stops meaning *someone checked this*.
- **What `/regions` says about a region — two axes, never one.** The public
  directory answers two questions side by side, in two legend columns:

  - **How much it holds** — `onboarded` → `growing` (anything verified) →
    `established` (`curated_default`). The top rung belongs on this ladder
    because riders climb it: the desk only lets a moderator set the flag once
    the region passes the readiness count above, so it is earned rather than
    declared.
  - **Who looks after it** — `curated` with its own curator, `countrywide`
    when only a country-scoped moderator covers it, else nothing. An admin
    never counts (`App\Catalog\RegionCover`, 2026-10-25): an admin moderates
    every area with or without a row there, so their rows would make every
    country read as covered and hide the call for curators. The region page
    names no admin among its curators, and the rider's curating invitation
    (`ProfileController::curatingContext()`) reads the same rule. Moderation
    scopes still read every row.

  They are two axes because `curated_default` does not mean "a curator
  maintains this region", and one ladder would make true things unsayable in
  both directions: a busy region with nobody looking after it, and a curated
  region with nothing in it yet. Wallonia is the worked example: growing
  **and** curated.

  Country-scoped cover is reported as cover, not as nothing: one moderator for
  NL really does look after all twelve provinces. It is reported as *distinct*
  from local cover, because a region can have its own curators alongside the
  country's and somebody who rides there sees what a country-wide view never
  will. Same three-state model as the profile page's curating invitation
  ([account-and-auth.md](account-and-auth.md) §9).

  **On a region's own page the people come first, then their reach.** "Who
  looks after it" is a row of chips, not a sentence: a curator's name is a
  thing you click, so it is a chip linking to `/riders/{uuid}`, and each name
  carries its own **reach** chip beside it - *This region* or *Country-wide* -
  because reach is a property of the person, not of the region. A curator
  without a public profile is still shown, as an unlinked *A curator*: that
  somebody looks after this region is not theirs to withhold, only their name
  is. The sentence that survives is the one about what is **missing**, and it
  is shown only for a region short of its own curator; country-wide cover says
  the vacancy out loud ("a curator is covering the whole country, we are
  actively looking for regional curators"), because that state is where the
  page most needs a volunteer.

  **The way in points at the region, not merely at its country.** The CTA
  carries `?region=<slug>` to `/join/{cc}`, which preselects that row in the
  application's scope picker and titles the page *Help curate <region>*, so a
  rider who clicked under North Holland's name is not sent to a country page
  saying nobody curates the Netherlands (the country may have a curator; it is
  the *region* that is short of one). The slug is validated against the operational regions already fetched
  for that country, so a foreign or non-operational id falls back to the
  whole-country default rather than being trusted.

  **`/regions` has two views**, chips Globe then List, and a screen 900px or
  wider opens on the globe, a phone on the list (owner: "should open on the
  globe page if not mobile"; "a map version where you select the country on a
  world map"). The globe: `assets/pages/country-globe.js` (shared with `/coverage`'s globe view,
  [coverage-provider.md §9.1](coverage-provider.md)) loads the vendored MapLibre
  only when asked, closer on /regions (`data-zoom="2.8"`, so a small country is
  a target a pointer can hit), and draws one shape per country from `GET /regions/outlines.json`
  (`PageController::regionOutlines()`: PostGIS unions each country's stored
  `region.outline` rings, kept a day in the app cache keyed on the region
  table's last change; on the public cache list with an ETag). Countries, not
  regions (owner: "just the countries"); a click opens that country's tab in
  the list below. The basemap is made in the shared module
  `assets/pages/country-globe.js`, not fetched: one colour for the land, the
  sea, admin-2 borders, no names, no relief (owner: "more simple, rest of the
  world one colour"), from the same planet vector tiles, and the countries lie
  flat (owner: "revert to normal flatland"). The coverage globe shares the
  basemap. On `/coverage` the country card shows the reference-item total in
  ink, not grey, and the explanation of reference and catalog items sits below
  both views, so the globe is explained as the table is; a catalog item marked
  OSM is "copied from OpenStreetMap when someone changed it here" (owner
  2026-10-11). MapLibre's globe projection, framed close on Europe, or on
  a signed-in rider's base when they have one (owner: "turn the globe already
  to their home base"; the page is private for them, so nothing personal is
  cached); no zoom (no buttons, wheel or pinch; owner: "without a zoom
  option"); on the page's own paper with no frame; a spinner from the click
  until the first idle frame, so the flat map never shows first.
  The list: one grid per continent, three columns from 900px, and a tab strip
  (owner: "regions must open full width as some sort of tab"): the count chip
  under a country is the tab, its regions are one panel across the full row,
  placed by the script on the grid row under that country's, one country open
  at a time. The panel says whose it is twice, a notch under the open chip and
  the country's flag and name as its first line, and fades and slides in and
  out (none under prefers-reduced-motion). Inside, a grid of equal cards, each
  two lines, the name and the numbers on the first and the two tags on the
  second (owner: "a bit messy with all different sizes and alignments"; a
  four-column card squeezed the name out first); the numbers
  are one count, verified items and routes together as "N community items",
  and the area (owner: "just count different things into X community
  items"). With
  scripting off every panel shows in place. The key (the two-axis legend,
  maturity and stewardship) sits under the list, not above the globe (owner:
  "the explanations must go to the bottom"). The curator application link on
  each country row is an icon, a person with a plus, quiet grey and orange on
  hover, named by title and aria-label (owner: text there was "getting too
  much attention").

  **On a region's own page the three states are sentences, not glossary
  entries.** `/regions` is a directory and wants fragments a reader scans down
  a column; `/regions/{slug}` is about one place and wants a line that answers
  the question it is under. So the page has its own `regions.steward_line_*`
  copy rather than reusing the legend's `status_*_desc`, and the state itself
  is a **chip** ahead of it (`COUNTRY-WIDE`), not the sentence's first clause:
  as a clause it reads like a definition of a term the reader has not been
  given. The `countrywide` line says the vacancy out loud
  (`regions.steward_line_countrywide`).
  Curators are **named** where their profile is public
  (`RegionDirectoryProvider::curators`), behind a `Looked after by` label: a
  bare name trailing the sentence reads as part of it. Every state short of
  `curated` ends in the same invitation, linking to `join_country`.

  **An encyclopedic lead under the hero (owner 2026-08-14).** A region page with three verified items has little to say;
  a short Wikipedia lead gives it context. The licence weigh decided the
  shape: Wikidata descriptions were rejected (CC0 but one terse line),
  **images are skipped deliberately** (the silhouette already fills that
  role, and summary thumbnails carry per-file licences nothing verifies),
  and the text is the local Wikipedia's REST-summary `extract`, VERBATIM -
  an unedited excerpt keeps CC BY-SA 4.0 reuse simple: the page renders the
  attribution (article link + licence link) from the SAME stored entry as
  the text, and `/credits` carries the site-wide Wikipedia row.
  **Build time, never runtime**: `tools/wikimedia/region_context.py` matches
  regions to Wikidata by ISO 3166-2 (`P300`), follows sitelinks per locale,
  and writes the reviewable `tools/wikimedia/out/region-context.json`;
  `app:regions:import-context` loads it into `region.context` (JSONB,
  `Version20260816020000`) and refuses any extract arriving without its
  citation. Render falls back locale -> en -> no text (the section stays, with
  its invitation to write one).
  `RegionDirectoryProvider::region()` reads the column outside `BASE_SELECT`
  so the directory list never pays for text blobs. Pinned by
  `ImportRegionContextCommandTest` and `RegionsPagesTest`.

  **A curator can override that lead (owner 2026-08-16).** The
  harvest is a starting point, not the last word: a curator who knows the
  region should be able to replace it, or fill a language Wikipedia has no
  article in. The override lives in its OWN column, `region.context_curated`
  (JSONB, `Version20260816120000`), NOT inside `region.context` - the importer
  replaces `context` wholesale on every run, so an override kept there would
  live exactly until the next harvest. A second column is the same "store only
  our additions beside the upstream copy" shape the catalog uses for OSM, and
  it survives `app:regions:import-context` by construction rather than by a
  guard somebody has to remember (the `change_history` shield in `ItemUpsert`
  is the precedent it deliberately does not need).

  Shape per locale: `{text, derived, userId, approvedBy, submissionId, at}`:
  `userId` wrote it, `approvedBy` let it onto the page, `submissionId` is the
  approved proposal (NULL for the desk). **`derived` is the licence
  question and the reason this is not one text column.** A Wikipedia extract is
  CC BY-SA 4.0, so what the curator did to it decides what the page must say:
  an ADAPTED text keeps the citation (the licence follows a derivative) and
  the page adds `region.about_source_adapted`, which states the text was
  changed; an ORIGINAL text carries no Wikipedia credit at all and renders
  `region.about_source_curator` instead. Crediting a source for words that did
  not come from it is the worse of the two errors, so a `derived` claim is
  honoured only where there IS an article to adapt - the reader's locale, or
  English, since translating the English lead is itself a derivative work.
  Where neither exists the claim is dropped rather than pointed at nothing.

  `RegionLead::resolve()` owns the whole decision, and its order is not the
  obvious one: a curator lead in the READER's locale wins, but a Wikipedia
  article in the reader's locale beats a curator lead written in a language
  they may not read; English is the last resort on both sides in the same
  pairing. Emptying every box removes the override entirely (the column goes
  back to NULL and the harvest returns by itself), so undoing needs no
  re-import. Edited on its own page, `/moderate/regions/{slug}/about`, linked
  from each region card on the Regions desk ("Geography text", a square
  button stacked above "History, nature and culture text", which opens that
  text's form `/regions/{slug}/story?lang={desk language}`) and gated by moderator areas,
  re-checked on the POST like every other moderation write; the page has one
  slot per language this deployment serves (`App\Routing\Languages`,
  dev-environment.md §7 i18n) and quotes the harvested text per language so
  the curator judges against the real article. A text stored in a language
  that is not served stays as it is through a save, and a posted value for
  it is ignored. Leads are capped at 1,200 characters and an overlong one is
  refused, not truncated. A language the curator saves unchanged keeps its
  entry, and with it the credit of whoever wrote it. Pinned by
  `RegionAboutTextTest`.

  **Anyone signed in can suggest the lead (owner 2026-09-30).** The About
  section is on every region page, with a lead or without one. A lead's credit
  line (`.rg-about-attrib.tc-line`) ends in the town card's two ringed icons
  (`partials/_text_credit_actions.html.twig`,
  [moderation-and-contribution.md](moderation-and-contribution.md) §3.1b): a
  "!" labelled "Report this text" to `/report/region/{id}?from=` (the
  `region` report target, [content-reports.md](content-reports.md)) and a
  pencil labelled "Edit this text" to `/regions/{slug}/text`; with no lead
  there is no credit line, so one plain
  link stands instead, "Write a text for this region" (`.rg-about-write`).
  There is no sentence beside either (owner 2026-10-01). The link and the
  icons are the same for every reader so the page stays cacheable; a visitor
  signs in on the way. The proposal is a `text` submission filed in this
  region, approved by one of its curators, and written into that locale's
  entry of `context_curated` with the rider as `userId` and `derived` as the
  approving curator decided the Wikipedia credit
  ([moderation-and-contribution.md](moderation-and-contribution.md) §3.1b).
  A lead written by someone other than the curator who approved it names them:
  `region.about_source_adapted_by` ("Adapted from Wikipedia by {name}:") or
  `region.about_source_rider` ("Written by {name}," then the linked "CC BY-SA
  4.0", as every credit line on the page carries the licence, owner
  2026-10-01), the name being the public display name, else the `rider#`
  handle; a curator's own fresh text reads "Written by this region's
  curators, CC BY-SA 4.0". The credit names the writer,
  not the approving curator (owner 2026-10-01). Pinned by
  `PlaceTextProposalTest` and `RegionsPagesTest`.

  **Two texts, two purposes (2026-10-20).** The first text is the region's
  GEOGRAPHY, kicker "Geography": where it lies, its landscape and
  neighbours (`RegionLead`, the Wikipedia lead or a local one, §3.1b of
  [moderation-and-contribution.md](moderation-and-contribution.md)); with
  none, the link reads "Write about the geography of this region". The second
  is "History, nature and culture" (`RegionStory`, below). The Wikipedia
  harvest still takes the article's opening summary; a curator replaces it
  where it strays from geography.

  **A translation says so.** Under either text, when it translates another
  language's text: "Translated from the {language} original.", and "The
  original has changed since." when it has
  ([moderation-and-contribution.md](moderation-and-contribution.md) §3.1e).

  **The country leads to its regions.** The country name in the hero's
  kicker links to `/regions#country-XX`, which opens that country's regions
  on the list (`regions-map.js` reads the hash).

  **The shape as detailed as its drawing (2026-10-22).** The country outline with
  the region filled is drawn from `region.silhouette`. A region is drawn in
  its country's frame, so the country sets the scale: one drawing unit is the
  country's span over the 148 by 108 unit drawing box. Every part of the
  country and of each of its regions is simplified at 0.1 unit, the step the
  SVG path rounds to and finer than a pixel at the largest size (300 px wide),
  and a part is kept from 1.5 units across. A region's largest part always
  stays, and a region drawn under 3 units gets a ring (`mark`, Ceuta in Spain),
  so every region page marks its region. A country with land on both sides of
  the date line (the United States, New Zealand) is measured and drawn across
  it. `RegionSilhouetteFrameTest` pins these. The Netherlands keeps 1,024
  points and 9 rings, its Wadden islands among them, and Flevoland 73;
  Germany keeps 1,771 and France 2,088. Coordinates keep four decimals. It is
  kept current by `RegionDerivations::shapes()` and filled by
  `Version20261022030000`. The map's region registry and the globe keep the
  lighter `outline`.

  **The drawing leaves the big lakes out (2026-10-25).** Administrative areas
  count inland water as land: the Dutch provinces share the IJsselmeer and
  the Markermeer between them. The harvest keeps every lake of 20 km² or more
  (`coverage_water`, coverage-provider.md §3 step 4b), and the silhouette is
  drawn from `region_land(geom)`, the shape minus those lakes (the shape as
  it is without the table, without a lake, or when the cut fails). A lake on
  a shape's edge cuts the edge back to the shore; a lake inside it is a hole,
  kept from the same 1.5 units across as a part, and drawn by the even-odd
  fill. The pipeline draws every silhouette again after a harvest changed
  any lakes, through `region_silhouettes_refresh()` (last in `Version20261228010000`),
  whose body is `RegionDerivations::silhouetteSql()`; a change to that SQL
  ships a migration that defines the function again
  (`RegionSilhouetteLakesTest` fails until it does). Region geometry,
  membership and areas keep the water.

  **The other regions lead to their pages (2026-10-25).** The drawing also
  carries the country's other regions at the level its pages are
  (`OperationalRegions`), in the same frame (`RegionSilhouette::forRegion()`
  `others`, one query for the three shapes), between the outline and this
  region. Each has the land's fill and a border at three quarters of the
  outline's edge (`.rg-sib`); the outline then keeps its edge only
  (`.co-edge`), so a lake no region covers stays open. Under the pointer a
  region lights (a paper tint and edge, 0.12 s), names itself (an SVG
  `<title>`, its label in the page's language) and links to its own region
  page. The figure stays `aria-hidden` and the links are out of the tab
  order (`tabindex="-1"`): the country link in the kicker leads keyboards
  and screen readers to the same regions. Pinned by `RegionShapeLinksTest`.

  **Read more on a phone (2026-10-25).** Below 760 px the geography and the
  history text show three lines, fading out, and a "Read more" button
  (`region.read_more`) under them that shows the rest
  (`assets/region/read-more.js`, `data-read-more`). A text of three lines or
  fewer gets no button. A wider screen, and a page without the script, show
  the whole text: the script sets the clamp class, and only the phone rule in
  `region.css` clamps.

  **Layout (2026-10-20).** From 760 px wide the hero has two columns: the
  title, figures and buttons on the left, the country outline with the
  region filled on the right at up to 300 px wide (4:3), who looks after the
  region under it (2026-10-25). Narrower, the outline floats small beside
  the title, the kicker keeps only the flag and the country (its tier and
  cover words would wrap there), the figures clear it in two rows of three,
  and who looks after the region sits above the buttons. Under the hero, from 760 px (a tablet
  held upright, 2026-10-25): the About text and the History text on the
  left, "What riders find here" on the right as one list, 230 px wide, 300 px
  from 980 px; narrower, one column in that order. The back link and the report link run under both columns.

  **History, nature and culture (2026-10-20).** Under the About text, a
  second text (`#story`, kicker "History, nature and culture")
  says what the region is about in its historical, natural and cultural
  context, where the lead above stays geographic. It is never harvested:
  riders and curators write it through the same Text proposals
  ([moderation-and-contribution.md](moderation-and-contribution.md) §3.1c).
  The text is several paragraphs, one `<p>` per line as stored. The reader
  gets their own language, else English, else the first language that has a
  text (`App\Catalog\RegionStory::resolve()`); a text in another language
  carries a `lang` attribute and one line above it, between the heading and
  the text, "This text is in {language}. Nobody has translated it yet." with
  the link "Translate it" to `/regions/{slug}/story?lang={reader's language}`. The credit line is the
  lead's: "Written by {name}," or "Written by this region's curators," then
  the linked "CC BY-SA 4.0" and the two ringed icons, the pencil to
  `/regions/{slug}/story?lang={language shown}`. The text links its sources
  in place on the words that describe them (`[words](address)`,
  `pages/_story_parts.html.twig`); there is no separate list of sources.
  Every link opens in a new tab with `rel="noopener noreferrer"` and no
  `nofollow`: they are citations a curator approved
  ([moderation-and-contribution.md](moderation-and-contribution.md) §3.1c).
  A region with no text has one plain link, "Write about the history,
  nature and culture of this region". North Holland's English text, with
  its citations, came with migration
  `Version20261020010000`, as a system text (no writer, no approver). Pinned
  by `RegionStoryProposalTest` and `tests/Catalog/RegionStoryTest.php`.

  **The land first (2026-10-23).** Under the name, one row of the region's
  own figures: its area (`cc_km2`, a stated area over the one measured from
  the boundary), "Population (2024)" (a person's count, else the one
  fetched from Wikidata at build time) and "Ride character" (Flat, Hilly or
  Mountainous), each shown once it is set; the area always is while the
  boundary is known. The row ends in a ringed pencil, "Edit these figures",
  to the region editor, where they are proposed; a curator of the region
  approves them ([moderation-and-contribution.md](moderation-and-contribution.md)
  §3.1g). The geography text leaves them out.

  **An automatic text is about the region, and asks for a geography text
  (2026-10-23).** The Wikipedia lead is the article's opening summary, which
  is not always about geography: while it stands, its kicker reads "About
  {region}", and a "Geography" section of its own follows it, holding the
  same plain link as an empty history text, "Write about the geography of
  this region", to the region editor's geography step
  ([moderation-and-contribution.md](moderation-and-contribution.md) §3.1g).
  A text written here is the Geography section itself. While nobody has
  written either text, the page ends its texts with a quiet invitation
  under a thin rule: "Do you know {region}?", "This page was put together
  from open data. Make it an invitation to ride here: how the region
  rides, what riders see on the way, and the story its land tells.", and
  the plain link "Write about {region}". Pinned by `RegionFactsTest`.

  **Then the same three figures as `/coverage`**, in a second row, in the same
  order and under the same labels: reference items on file, verified items,
  routes. With only the last two, a region holding thousands of reference
  items would look like it held three, and a reader moving between the two
  pages would learn the vocabulary twice. The total
  is summed from the per-letter counts the by-kind block already fetches, not
  queried again, and is zero when the pipeline's `coverage_poi` is absent.

  **"What riders find here" reports two numbers per kind, never their sum.**
  `N in the Commons` counts the verified places we keep (`item.state =
  verified`: confirmed by riders or by a curator), whether a rider added
  them or they came from OpenStreetMap and someone improved them;
  `N on the map` is what OpenStreetMap knows is there and the coverage layer
  draws underneath. Showing only the first would tell a reader that a region
  holds 2 water points where the map draws 1,650. They are not added together:
  *checked* and *known about* is the distinction the whole Best of / Confirmed
  / Everything ladder rests on. The sentence defining the two terms marks them
  up as `<code>`, in the message rather than the template, because the terms
  are different words in each of the five locales; it renders through `|rich`,
  whose sanitiser allow-lists `<code>` and nothing that can carry script.

- **The hint under the switch describes the mode that is ON**, so a rider
  never has to find their own mode's sentence inside a description of the
  other two. The three strings ride on the
  element as `data-curated` / `data-confirmed` / `data-all`, keyed by the same
  values the buttons carry, and `panels.js` copies the matching one into the
  text: no client i18n plumbing and no second vocabulary to drift. Each sentence
  stands alone. Pinned by
  `view-mode-hint.test.cjs`.

### 4.2b Basemap labels follow the site language

The place names baked into the **basemap** — countries, states, cities, streets —
are the vector tiles', not ours, and OpenFreeMap's `liberty` style hardcodes
English on all twenty of its name layers:
`["coalesce", ["get","name_en"], ["get","name"]]`. So a German reader saw
*LOWER SAXONY* and *Cologne* on the map itself, while every label the app owns
(scope chip, header, search title) was already correct.

`localiseBasemapLabels()` (`web/assets/map/map-init.js`, called from the entry's
`map.on('load')`) rewrites those layers' `text-field` to prefer the reader's
language: `name:<loc>` → `name_<loc>` → `name` (the LOCAL name — falling back to
English would put a German reader back where they started) → `name:latin`. The
non-latin dual-script branch is preserved, with the language preference applied
to its latin half.

No tile change is needed: measured on the live source, `name:de` is present on
396 of 400 place features, `name:fr` on 387, `name:nl` on 380. Layers are
selected by *mentioning* `name`, not by matching the exact expression, so the
three road-shield layers (which read `ref`) are left alone and a future style
tweak is still caught. Guarded by a `map-smoke.js` checkpoint that asserts every
name layer asks for `name:<document lang>`.

### 4.2c 3D relief

A trial (owner 2026-10-17, "for now just see"). **3D relief** in Layers & filters, under the
map overlays (`#ovRelief`, `relief.js`), shades the slopes and raises the ground at twice its
true height, so flat land still shows its dikes and dunes, and tilts the map to 55° when it is
flat; switched off, the shading and the raised ground go and the map lies flat again. Tilting
is MapLibre's own: a right-drag, or Ctrl and drag on a Mac (the switch's hint says so).

**Hillshade** (owner 2026-10-19: "Add option for hillshading also in flat view"), the row above
it (`#ovHillshade`, `setHillshade()` in `relief.js`), shades the slopes on the flat map: the same
`hillshade` layer and tiles, no raised ground and no tilt. The two switches share that one
layer, which stays while either is on (`syncShade()`), so turning the 3D relief off keeps the
shading while Hillshade is on. Switching Hillshade on switches the 3D relief off, which lays
the map flat again (pitch 0) and shows its row as off (owner 2026-10-19: "when clicking
Hillshade deselect 3d terrain and undo the map tilt"). Its strength is `hillshade-exaggeration` 0.525 (`RELIEF.shading`),
half as strong again as the first 0.35 (owner 2026-10-19: "50% higher the strength of the
hillshade"). It is drawn over our lines, the routes, the route network and the surface lines
among them, so they are shaded with the ground, and under the planned ride, the pins and the
labels (owner 2026-10-19: "Can we draw the hillshade/3d relief over the routes when on"):
`shadeBeforeId()` in `relief-order.js` puts it right above our last line that is not the
planned ride's, and under the basemap's labels when no line of ours is drawn. After every style
change it finds its place again, once a frame and only when it is out of place. Both rows show only where the relief tiles are proxied.

- **Source.** The public Terrain Tiles (Mapzen's terrarium encoding, on Amazon's open-data
  store), z0 to 15. The browser asks our own `/tiles/relief/{z}/{x}/{y}.png`; nginx fetches the
  tile, keeps it 30 days (`proxy_cache relief`) and passes nothing of the rider on (no cookie,
  referer, language, browser name or forwarded address), so the store only ever sees our
  server and the privacy notice needs no line. Two `raster-dem` sources over the same tiles,
  one for the terrain and one for the `hillshade` layer, which sits under the basemap's labels.
- **Where it shows.** Only where nginx proxies `/tiles/relief/`: the switch is drawn when
  `RELIEF_TILES` is true (Twig global `relief_tiles`; off by default, on in the dev stack).
  Production needs the same nginx location before it is turned on.
- **Credits.** While it is on, the map's credits line names Terrain Tiles and links its row on
  `/credits` (`#credits-relief`), which carries every source's required credit line.
- Pinned by `tests/js/relief.test.cjs`.

### 4.3 Filter chips

Four chip groups and one opt-in chip, each backed by a real attribute. There is no Freshness
filter: no server path produces a freshness value, and a chip that filters
nothing is a promise the map cannot keep.

| Group | Backing field | Notes |
|---|---|---|
| Climb surface `#sqf` | `Climbs.sq` | lists **all five** registry values (see below) |
| Climb traffic `#trf` | `Climbs.tr` | |
| Climb effort `#effortf` | `Climbs.effort` | narrowing semantics keep a climb with no value honest |
| Stay accessibility `#accessf` | `WhereToSleep.accessibility` | **multi-select** (see below) |
| Stay Bike-friendly `#labelf` | `WhereToSleep.cyclistLabel`, `WhereToSleep.bikeStorage`, tile prop `cyl` | **one opt-in chip** (see below) |

- **`accessibility` is a multi-select** (`FieldKind::MultiSelect`, list<string>).
  A stay is routinely step-free *and* handbike-friendly, and a single select
  would force the rider to drop the rest, the very fact a rider who needs one
  of them is searching for. There is no `Unknown` value: nothing ticked means
  "not stated", and it cannot coexist with a real value.
  `attrMatch()` is array-aware and matches on **any** overlap: filtering for
  handbike-friendly returns every stay that is handbike-friendly, not only the
  ones that are *nothing else*. The coverage tile prop `acc` stays a single
  string (it is derived from OSM `wheelchair=yes` in
  `pipeline/coverage/tiles.py`), and the MapLibre `in` expression over it is
  unaffected.
- **Bike-friendly is one opt-in chip (`.f-optin`), not a group.** A rider
  cannot tell Bett+Bike from Accueil Vélo from a generic bike-friendly tag, so
  the filter asks one question. Off, nothing is hidden; on, a stay passes with
  any cyclist label, or with Secure bike storage `Yes — locked room` or
  `Yes — garage/shed` (`bikeFriendlyMatch()` in `assets/map/filters.js`). A
  rider who gave a stay a locked room for the bike has told us what a cyclist
  checks first, with no certificate. `On request` and `No` do not pass.
  Coverage stays match on `has cyl` (`applyStaysAccessFilter()` in
  `assets/map/render.js`), since OSM has no storage answer; pool stays match
  their stored `cyclistLabel` or the `cyl` of their tile, or their stored
  `bikeStorage`. It counts in the pill while it is on and Show all turns
  it off. The stays row in the layer list counts what
  the chip leaves: the coverage part comes from the kept stays numbers
  (coverage-provider.md §11), the pool part from the pins themselves. A map preset stores it as `bikeFriendly`
  ([map-presets.md](map-presets.md) section 1). The filter asks one question,
  but the details keep the scheme's own name: the drawer's Cyclist label row
  and the stay form always say Bett+Bike or Accueil Vélo, never only
  Bike-friendly.
- **The four chip groups share `attrMatch()`'s narrowing semantics.** With every chip
  on nothing is hidden, including items with no value; deselecting any option
  also hides valueless items, which cannot be confirmed to match. A chip set
  that lists fewer values than `CatalogFormRegistry` offers would make a climb
  with the missing value vanish with every chip lit, so adding a value to the
  registry means adding it to `ALL_SURF`/`ALL_TRAF` in `render.js` **and** to
  the chips in `map/index.html.twig`; the comment on those Sets says so.

- **A missing chip group means NO filter, never an empty selection.**
  `chipSet(id)` returns `null` when the container is absent and every reader
  treats that as pass-through. That makes removing a group from the template
  a safe, one-file edit rather than a way to empty a layer.
- The accessibility filter applies to the stays dot layer (`setFilter`), the
  clustered confirmed pins, and the legend counts alike.
- **Shown anyway: one place a ride row opened** (owner decision 2026-09-15).
  The chips are the rider's own and a ride row never changes them, but a row
  that opens a place the chips hide must not ring an empty spot. That one place
  is exempt while its drawer is up: `createShownAnyway()` (filters.js) holds at
  most one `letter:id` (`placeKey()`), and every renderer that applies a chip
  reads it: `featureVisible()` through `chipsPass()` (the preference prefilter
  on routes, the three climb facets) and the stays pool pin through
  `poolChipsPass()` (accessibility, osm-pools.js). Same drawing path as any
  other pin, no extra marker. Released when the drawer opens a different place
  or closes (`openDrawer` / `closeDrawer`), when the ride summary comes back, and
  on Clear. The exempted place is not counted in the pill's tally while it is
  drawn. Coverage tile icons need no exemption: a coverage point opened by ref
  keeps its icon through the `cov-sel` overlay, which no chip filters.
- **Road surface (A) is an OVERLAY, not a data layer.** The OSM skin hides
  itself wherever a catalog item exists for that way (`CC_CURATED_REFS`), so
  the skin and our segments are not independent: any rule that dropped our
  line while leaving the skin hidden would leave the road blank, with the
  basemap showing through.

  One control, the overlay switch, drives the skin and our items together so
  the pair can never be half on (`catalog.js` `overlay: true`, and
  `catalogUtility()` excludes overlays). And our items honour **neither the
  view-mode rungs nor the region scope**, because the skin honours neither: that
  agreement is the whole fix. Two absent gates rather than a second dedupe list,
  because a list computed on the client could only name the way each segment is
  filed under and never the ways it spans, trading a vanishing road for a
  doubled one. Pinned by `surface-is-an-overlay.test.cjs`.

  **Select-all reads the ROWS, not the catalogue** (`catalogRows()`). Walking
  every layer would switch the surface items on while the overlay switch still
  read Off, the half-on state the overlay exists to make impossible; it would
  also make the label lie, since an invisible row could never be "all on".

  The letter stays. `A` is still the catalog type, the API type, the
  contribution type and what the coverage page counts; only the map's control
  is an overlay.
- **A surface segment names who filed it.** `CatalogProvider::surfaceSegments()`
  carries `by`/`byName`/
  `byUuid` on the same terms as `mapRow()`: named only with a public profile,
  fail-closed to anonymous, never a leaked name. OSM remains the source of the
  LINE, which `srcType` and the provenance line under the name still say; it was
  never the source of the values.
- **No discipline or audience chips** (owner 2026-08-03). No server path tags
  an item with a riding style or an audience, so such chips would filter
  nothing. `RidingStyle` is the vocabulary a rider saves in their profile and
  the contract such chips would be built on, once the DATA carries style tags.
  Giving items a real audience attribute in `CatalogFormRegistry` is a
  vocabulary decision for the owner: riding STYLES and bike TYPES stay apart
  (`RidingStyle` vs `BikeType`).

### 4.3a The climb profile strip

The drawer's gradient strip, its distance axis, its caption and the full
profile are owned by [climb-elevation.md §6](climb-elevation.md). Two rules
the map relies on:

- **The caption's numbers are the item's stored figures** (`avgGradient`,
  `maxGradient`), not values recomputed from the bars, so the attribute rows
  and the caption never give the same drawer two different answers.
- **The map line uses `step`, not `interpolate`** (`drawClimbLine()` in
  `render.js`), so the climb line on the map has the same hard band edges the
  bars do: each sample IS a slice of the climb, not a point on it.

### 4.4 Preference prefilter

- Saved **bike types really filter the routes (R) layer** — routes are the only
  bike-tagged layer; nothing else is preference-filtered. Applies in **both**
  modes, composing with (never replacing) the mode/best-of filters.
- **Predicate (`prefMatch()`, `routeBikeMatch()` in `filters.js`, unknown ≠
  unsuitable):** a chip that is on is used, as in every chip row. Visible iff
  some bike chip is on and
  `!f.bikeTypes || f.bikeTypes.length === 0 || overlap(f.bikeTypes, chips on)`.
  Only a *declared* non-overlap hides a route while a chip is on; no chip on
  keeps no route.
- **No bike, no route:** turning the last chip off also turns the Recommended
  routes switch off (`initPrefBikes()` in `panels.js`), so the switch never
  reads On over an empty map. Whatever turns the switch on again (its row,
  Select all, a preset, a route opened from a link) with no chip on brings back
  the start set (`routeBikesFollowSwitch()` in `render.js`, run by every
  `render()`). Example: a rider with Road saved turns Road off, the only chip
  on; Recommended routes reads Off and no route is drawn. Turning Recommended
  routes on again turns Road on.
- **Never silent, never locked:** the group "Routes for your bikes"
  (`#prefBikes`) shows one chip per bike type (`ALL_BIKES` in `render.js`,
  the `BikeType` values), each `aria-pressed`. The rider's saved bikes
  (`CC_PREFS.bikes`) start on, every bike when none is saved
  (`startBikes()`), and every chip can be turned on or off: a rider with Road
  saved sees Road on and the seven others off, and turning Gravel on as well
  shows the routes for either bike plus the routes that declare no bike type.
  The row is `.f-match`. The chips that are on persist in `localStorage` key
  **`cc-route-bikes:<user id>`** (`ROUTE_BIKES_KEY` in `render.js`) as a JSON
  list (`readRouteBikes()`): nothing stored, or an empty list, means the start
  set, because the map opens with Recommended routes on. The older key
  `cc-pref-filter:<user id>` is read once when the new one is empty: there an
  empty list or `off` meant no filter, so it reads as every bike. The group
  counts once in the filter pill while some but not all chips are on, and Show
  all turns every chip on. A visitor sees the same chips, all on.

### 4.5 Region / My-area scope

This section owns region scoping: the Search & region panel's Region group
(a per-registry list of named regions and countries) and its `scope.js`
(`window.CCScope`) client model, with the scope kinds `region`, `country` and
`myArea`.

- **`myArea` scope kind.** A rider with a base location gets a **My-area**
  button, first entry in the Region group. Unlike `region`/`country`, its
  region set is *derived* (`BaseAreaResolver`, capped at 8) rather than
  curator-authored, so it can span more than one named region — the panel
  button itself carries no fixed boundary.
- **`myarea` token.** Serializes to the bare, literal string `'myarea'` in the
  URL and the `cc-scope` localStorage key — never coordinates. Deserializing
  `'myarea'` re-resolves the scope from its source of truth (below), so a
  shared/bookmarked `?scope=myarea` link always reflects the *opener's* area,
  not the sharer's.
- **Source of truth, logged-in vs anonymous.** Logged in: `window.CC_MY_AREA`
  (server-stored coarse point, a random spot up to 2.5 km from the one the rider picked, account-and-auth.md §2). Logged out: an anonymous circle
  `{lat, lng, radiusKm}` (2 decimals, ~1 km) in `localStorage['cc-my-area']`,
  written by the map-centre "Set my area" pin drop (cold-start chip, below) — never a
  device-location prompt. Anonymous region-set derivation is
  a registry-bbox ∩ circle-bbox intersection, nearest-centre-first, capped at
  8, computed client-side (no round trip).
- **Viewport/search framing uses the circle, not a region union.** `bbox()`
  and the Photon geocode params fit the myArea *circle*, not the union of its
  derived regions' boxes — a border rider's derived set can span two whole
  regions, and framing to their union would zoom out to both entire regions
  instead of the rider's actual area. The derived region set still governs
  **filtering** (best-of `region=<csv>`, coverage tile/search params); only
  the framing differs.
- **Rid-only, no country arm.** `coverageParams()`/`coverageTileFilter()` and
  the best-of region param never send a country code for a myArea scope
  (`countryCode` is always `null`): nothing resolves a circle to a country
  safely, so myArea stays region-id-only on those arms.
- **Empty derived set is "in scope: nothing", not "no scope."** When a myArea
  scope's derived region set is empty, `coverageParams()` returns `rids: []`
  (an empty array) rather than `null` — a distinct sentinel from Everywhere's
  `rids: null` — so `map.js`'s `fetchCoverageCounts()`/`runCoverageSearch()`
  skip the request instead of building an unscoped query that would silently
  fall back to GLOBAL results (the leak-safe-hide rule, extended to this
  client-side seam).
- **Widen ladder:** myArea → the single registry-known country among the
  derived `countryCodes` (exactly one such country, else nothing wider: an
  ambiguous/border myArea has no single "wider" country); region → its
  country. **A country is the top** (owner, 2026-09-06). Everywhere left
  the ladder, the rail and the deep links: drawing every item on Earth made
  the browser sluggish, and the one unscoped server call behind it took
  26.6 s (coverage-provider.md §11). `nextWider()` answers null at the top
  and `canWiden()` follows it.
- **Everywhere is a search reach, not a scope** (owner, 2026-09-06: "only
  everywhere in search"). The search box's last row reads "Search in {next
  rung} instead" while there is a rung, and "Search everywhere" at the top.
  That row widens THIS search only (`search-ui.js` `_worldwide`): the item
  index stops filtering on `inScope()`, the coverage lookup and Photon go
  unscoped, and the scope itself does not move. Picking a hit found that way
  lifts the scope to the hit's own region (the rule below), then opens it.
  Closing the search drops the reach. `CCScope.setEverywhere()` and the
  `everywhere` kind stay in the model for that use;
  `deserialize('everywhere')` returns null, so an old `?scope=everywhere` link
  or stored token falls through to the default.
- **A hit the scope does not draw lifts the scope to that hit's own region,
  and gives it back.** One rule for every way of reaching a place the rider's
  scope hides: a search hit, a deep link (§8), a town or city card, a row in
  the route drawer's lists (§6.3) or the ride check's (§9), and a curator
  duplicate finding. `liftScopeForHit(ll, rid)` in `scope-ui.js` is the one
  door; the decision itself is `hitScopeFor(current, target)` in
  `hit-scope.js`, a leaf with a Node test (`hit-scope.test.mjs`).
  - **The target's own REGION, never its country.** A region is the smallest
    area that draws the hit, and it keeps as much of the rider's own scope as
    reaching the place allows: a rider scoped to Friesland who opens the city
    card for Liège lands in Wallonia, not in all of Belgium (owner
    2026-09-16).
  - **The region id when the caller knows it** (an item index entry, a served
    feature: `rid`), because that is the region the row itself is stamped
    with; `CCScope.regionOfPoint()` off the point otherwise, since a coverage
    POI and a Photon town carry no `rid`. A target outside every onboarded
    region leaves the scope alone: there is nothing better to show it with.
  - **A route that crosses a region or country border takes every region
    its line passes through**, not only its own. A route row lives in one
    region (its `rid`, the region holding a point on its line), and a route
    whose line leaves that region also carries `rids`: every operational
    region the line touches, its own first (`CatalogProvider`, PostGIS
    `ST_Intersects` against the region outlines, catalog-data-model.md §9.1).
    `liftScopeForHit(ll, rids)` then lifts to that region set
    (`hitScopeForAll` in `hit-scope.js`), the same multi-region scope a loaded
    ride sets (§9), with the country code kept only when every region shares
    one. The header reads "Wallonia +2", and the places along the part of the
    route outside its own region show without the rider widening the scope by
    hand. Nothing moves when the
    rider's scope already holds every one of those regions. A route inside
    one region carries no `rids` and lifts exactly like any other hit.
  - **Nothing moves when the scope already draws it**: Everywhere, or a scope
    (region, country or myArea) whose region set already holds the target's.
  - **Never persisted** (`persist:false`, like the ride check's): neither
    `localStorage` nor `?scope=` changes, so a reload is still the rider's own
    scope. A pick in the search box is the one exception (below): the rider
    chose it.
  - **The rider's scope comes back when the rider drops what they went to see**
    (`restoreHitScope()`, called from `closeDrawer()`), unpersisted too. It
    follows the same life as a picked route (§6.3): opening another place over
    the hit keeps the lifted scope, because the rider is still looking at that
    region; the hand-closed drawer gives it back. A scope the rider picks
    themselves in the meantime, or one a loaded ride asks for, retires the
    memo: that scope is theirs, and nothing may put the old one back over it.
  - **A hit picked in the search box keeps its scope** (owner 2026-10-19:
    "When I close the Hoorn right drawer it goes back to Wallonia"). The rider
    went there to look, so the pick retires the memo (`keepHitScope()`,
    `scope-ui.js`): a place, a town or a typed point, and the drawer's close
    leaves the map where it is. The pick's scope is also stored as the
    rider's own (`CCScope.save()`: `localStorage` and `?scope=`, no change
    event, so the camera stays on the pick), as a region picked in the same
    panel is, and a reload keeps it (owner 2026-10-19: "Again I have searched
    for Hoorn and I am still in Wallonia", after the sign-in for marking
    roads reloaded the map). A deep link, a drawer row and a ride-check row lift for the
    drawer's life only, as above.
  - **The hit's own framing is the last word** (§8): the lift claims the
    camera for that scope change, so the map lands on the place and not on the
    region around it, and the scope does not draw until the framing has landed,
    so the flight is not eaten by the draw's freeze.
  - **The pick survives the draw**: a route selected while its line is still
    unscoped keeps its emphasis, because the selection is recorded by id and
    `render()` re-applies it (§6.2, `selectedRouteLayerId`).
  Rides crossing a border keep every crossed region in one region set
  (`ride-scope.js`), never Everywhere.
- **Cold-start chip:** a rider/anonymous visitor with no base location sees a
  dismissable "Set my area" chip driven from the current map centre
  (`map.set_my_area`); dismissal persists in localStorage
  (`cc-area-prompt-dismissed`). Setting it calls the myArea endpoint (logged
  in) or writes the anonymous circle (logged out), then activates the
  `myArea` scope immediately.
- **Pan-away nudge:** one chip (`.cc-area-nudge`, `scope-ui.js`
  `initAreaNudge()`), two arms, because the rider is asking the same question
  ("why is there nothing here?") from two kinds of scope. It never auto-widens;
  the rider taps. A dismissal lasts **until the scope changes**, which re-arms
  it (a dismissal answers "not for THIS scope", and a scope the rider never saw
  must not inherit it).
  - **myArea:** panning the map centre past **1.5× the radius** from the
    circle's centre surfaces "Outside your area" (`map.outside_area`) with a
    widen action to the **next** rung (`CCScope.widen()`).
  - **Named scope (region/country):** when the viewport bbox stops
    **intersecting** `CCScope.bbox()` at all, the chip reads
    `map.scope_miss` ("Only showing {area}") with a one-tap
    `map.scope_miss_go` ("Show {area}", filled with the label of the country
    under the map centre, `CCScope.countryAt()`) that calls
    `CCScope.setCountry()`; over open sea, or already in that country, the
    chip stays hidden.
    **The message names the filter, not the place** (owner 2026-08-15): the
    map is blank because the scope is drawing one region, not because the
    region the rider is looking at holds nothing. Say what the map is doing;
    that is both true and the thing the rider can act on.
    Intersection, **not** "is the centre outside": if the two boxes do not
    overlap then nothing in scope can be on screen, which is the condition the
    chip is answering; a centre test would fire with half the scope still
    visible and stay silent in a bbox corner with no data near it. Everywhere cannot miss, so it is excluded; myArea has
    its own arm above. Evaluated on `moveend` **and** once on `idle`, because a
    deep link can land outside the saved scope with no move ever happening.
    Antimeridian: the comparison is `CCScope.bboxOverlaps()`, never an inline
    test (§4.5a).

  *Why it exists:* coverage and catalog layers are scope-filtered, correctly and
  deliberately, so panning far outside the scope draws an empty map, and
  without the chip nothing names the cause; it reads as broken data.
- **Out-of-scope town opens lift the scope transiently:**
  town search is scope-exempt (a place is an explicit location choice), so
  opening a town whose coordinates fall **outside the current scope's bbox**
  lifts the scope to the town's own region through the one hit mechanism above
  (`liftScopeForHit`, `persist:false`: localStorage/URL keep the saved scope,
  which also comes back the moment the card is closed, unless the town was
  picked in the search box: that scope stays and is stored, as for any search
  pick). Without this, the
  scope-exempt town drawer would fill with nearby items while the scoped map
  rendered the same area empty, the worst case being a myArea scope with an
  **empty derived set** (base location outside every onboarded region), where
  the whole map is leak-safe-hidden. Bbox containment is the deliberate
  approximation: an inside-bbox town already renders its surroundings, so no
  widen is needed there. Applies to every scope kind, not just myArea.
- **Default precedence:** on load, `URL scope > myArea
  (if available) > localStorage`. My-area wins the default scope whenever a
  base location is set, overriding a stale localStorage scope — except an
  explicit shared URL scope, which always wins.
- **Country / multi-region scope dim mask.** A country scope greys the rest
  of the map, so a scope spanning more than one named region still has a
  visible boundary. `GET /map/scope/boundary` (`MapController`) takes the same
  scope params the coverage endpoints
  use (`rids` csv and/or `cc`) and returns a single GeoJSON Feature = the
  `ST_Union` of the matching `region.geom` rows (ETag + `max-age=3600`; 204
  when the scope resolves to no regions). For a **country** scope, `applyScope`
  fetches this union and draws the existing world-minus-shape dark mask +
  solid outline (the same `region-mask`/`region-line` layers a single-region
  spotlight already builds). A **single named region** keeps drawing its own
  boundary (`GET /map/region/{slug}/boundary`, unchanged). **My-area** keeps
  its own soft ~64-vertex circle (`line-blur`) rather than switching to the
  union mask: the deliberately fuzzy edge is itself the anti-border message.
  **Everywhere** clears the mask entirely (`setSpotlight(null)`); no mask ever
  draws for an empty scope.
- **Cross-border scope chips rank by adjacency.** The scope chips
  offered around a region (compass grid + linear list) include a *foreign*
  region ONLY when it shares a border with the active region — never by centroid
  distance. So a border region is offered its true cross-border neighbours
  (Groningen → Lower Saxony) while an interior region stays single-country
  (Utrecht stays all-Dutch), each by construction, not tuning. Adjacency is
  precomputed at catalog import into `region.adj` (`integer[]`, one
  `ST_Intersects` pass across all onboarded countries) and shipped inline in
  `CC_REGIONS`; `chipModel` (`scope-chips.js`) gates foreign chips on it.
- **…and are ORDERED by polygon-edge distance.** Within the pool
  adjacency has made eligible, regions sort by the distance from the anchor to
  the nearest point on the region itself — 0 when the anchor is inside it —
  rather than to its bbox centre. Centre distance misjudges anything large or
  oddly shaped: from Groningen, the region it borders (Lower Saxony, 26 km)
  would rank below one it does not (Bremen, 119 km). The geometry is a
  **ranking outline** precomputed at import into `region.outline` (`jsonb`,
  exterior rings simplified to 0.05°, flat `[lng,lat,…]`) and shipped inline in
  `CC_REGIONS`; real boundaries still come from
  `RegionBoundaryProvider`. Eligibility is still adjacency, so Utrecht stays
  all-Dutch. A region with no outline falls back to its bbox centre.
- **Map-click scope refinement.** A map click resolves to its region
  by a synchronous bbox candidate pass; when 2+ region bboxes overlap the point,
  `CCScope.regionOfPointPrecise` fetches those candidates' polygons
  (`/map/region/{slug}/boundary`, cached) and runs a pure point-in-polygon test,
  so the click lands in the region actually under it, not the nearest bbox
  centre. A single candidate never fetches (the common case stays instant);
  inside no candidate polygon it falls back to nearest-centre.
  Only a click on empty map scopes: a click on anything the map opens a card
  for is left alone. Every such layer is bound through `onLayerClick()`
  (`map-init.js`), which puts its id on `clickLayerIds()`, and the scope
  click skips those, the coverage pins and the corrections. An empty click
  inside what the map already draws does nothing either: a region of the
  scope's own (`regionIds`, for a single region, a country and My area alike).
  Only a click in a dimmed region outside the scope moves the scope there.
  Example: with My area on, a click on the OpenStreetMap road Koggeweg at zoom
  15 opens its card, a click in the meadow beside it does nothing, and the map
  stays at zoom 15 in My area both times; a click in a dimmed Overijssel
  switches to Overijssel. Pinned by `click-to-scope-layers.test.cjs`.
- **Three-tier region spotlight.** For a single named-region scope,
  the active region's border-neighbours (`region.adj`) render at a **middle** dim
  tone — lighter than the fully-outside world (`0.08` vs `0.15`, a warm dark `#2A2614`; owner 2026-10-19: "Make these areas a bit less gray", `MASK_COLOUR` in `spotlight.js`), darker than the
  clear active region — each **individually** outlined with a fainter line
  than the active region's. The outline is solid, in the shade's own tone
  (`BORDER_COLOUR`, 2 px at 0.55 for the active region, 1 px at 0.3 for a
  neighbour): never dashed, because a dash on this map says how good a
  surface is or that nobody recorded it, and never ochre, the gravel colour. Dark-mask holes come from the dissolved
  `ST_Union(active + adj)` (`/map/scope/boundary?rids=<active,adj>`, one clean
  blob so no two holes touch); the middle-tone fill + per-neighbour borders come
  from each neighbour's own `/map/region/{slug}/boundary`. Mask hole rings are
  forced clockwise (opposite the CCW world ring) so MapLibre never mis-classifies
  a same-wound hole as a solid dark wedge (an intermittent, zoom-out-only
  artifact otherwise). Country / My-area / Everywhere spotlights are unchanged.

  **`region.adj` must hold operational regions only** (catalog-data-model.md
  §2.4). The clear hole is punched through `active + adj`, so one non-scope id
  in that list is not a cosmetic error: a region's own level-2 country outline
  in it would clear the whole country and hide the neighbour tier.
  `ImportCatalogCommand::adjacencySql()` applies the operational predicate to
  **both** sides (a country outline gets an empty list, which is the truth
  about a row that is not a scope), and `RegionRegistryProvider` drops any adj
  id it is not itself shipping, so a stale row cannot reach the client
  either.

- **What a scope change costs, and what says so.** Picking a region is seconds
  of work, not a frame, so the map says it is busy. `scope-ui.js` answers
  `cc:scopechange` with `drawScope()`: it shows `#scopeBusy` ("Drawing {area}…",
  `map.scope_busy`, the drawer's `cc-d-spin` spinner), waits **two animation
  frames** so the browser has painted that line, and only then runs
  `renderScopeChips()` + `applyScope()`. The wait is the point: `applyScope`
  blocks the main thread, so a busy line shown without it would only ever exist
  inside the freeze. The line clears on the map's next `idle` (the new scope
  drawn, tiles in), with a 20 s cap so a source that never settles cannot leave
  it spinning, and a `_drawReq` race token so a rider who picks again mid-draw
  owns the map. It sits on the `.map-top` subtitle row rather than beside it:
  showing it hides no further map and moves no box.

  **Where the block goes.** MapLibre validates a filter against a
  serialisation of the **whole style**, so each `map.setFilter` costs several
  milliseconds whatever the filter says, and a scope change sets one per
  coverage key per mounted country source-layer
  (`updateCoverageScopeFilter()` in `coverage.js`). Those filters are built
  from fixed shapes and land on layers `addCoverage()` already validated, so
  they go in with `NO_VALIDATE` (`{validate: false}`, `tile-sources.js`,
  shared by the coverage, surface and routes filters) and one filter object
  serves the whole grid instead of one per layer, which keeps the `setFilter`
  cost flat whatever the number of mounted countries. What is left is
  `render()` rebuilding the dynamic line layers: `Map.addSource`/`Map.addLayer`
  take no options argument in MapLibre v6, so their validation cannot be
  skipped. With per-country tile mounting (coverage-provider.md §4, "Client:
  one source per country in view") `mountInView()` builds a country's coverage
  layers once its tile source comes into view, so a country panned into view
  later pays that `addLayer` cost when its layers land. Tile fetch and
  re-rasterisation past the block are MapLibre's.

#### 4.5a Boxes that cross the antimeridian

A scope box whose **west value is greater than its east value** crosses ±180°
and is read the long way round. That is the GeoJSON convention
(RFC 7946 §5.2), `RegionRegistryProvider` emits it, and `CCScope` is the only
thing allowed to interpret it.

It is not hypothetical. No single region we ship crosses the seam, but **New
Zealand's country scope is the union of seventeen regions** running from
Southland at 166.4°E to the Chatham Islands at 175.8°W. Taking the minimum west
and the maximum east of those would produce

    [-176.9, -47.3, 178.6, -34.4]     355.5° wide

a box containing every point on Earth, with nothing erroring: town search
would send Photon a worldwide box, the "you are looking outside your filter"
chip could never fire because the box always overlaps, and `regionOfPoint()`
would hand a rider in Belgium a New Zealand region, because a box that
contains everything also wins on centre distance. The same shape waits for the
United States the day Alaska is onboarded. The union reads

    [166.4, -47.3, -175.8, -34.4]     17.7° wide

**The rule: never compare a box by hand.** `b[0] <= lng && lng <= b[2]` is false
almost everywhere a crossing region actually is, and true everywhere else.
`CCScope` exposes the questions instead, and `scope-ui.js` and `places.js` ask
them rather than reaching into the array:

| Ask | For |
|---|---|
| `CCScope.bboxHasPoint(lng, lat)` | is this point in the active scope |
| `CCScope.bboxOverlaps([w,s,e,n])` | does this viewport meet the active scope |
| `CCScope.bbox()` | the scope box, which may cross |
| `CCScope.scopeCenter()` | a centre that lands inside its own box, not on the far meridian |

Two things fall out of it. **Photon is never handed a crossing box**: it reads
`minLon,minLat,maxLon,maxLat` and has no notion of going round the back, so the
bbox is dropped for a wrapping scope and `countrycode` carries the filter.
And **the union keeps a crossing crossing**: `bboxUnion()` compares the width
each way and takes the shorter, which is what turns those seventeen regions
into 17.7° instead of 355.5°.

On the server, the crossing is detected by a **raw longitude span wider than
180°**, not by comparing the shifted and unshifted spans. `ST_ShiftLongitude`
adds 360 to a negative longitude and the result cannot hold the original
mantissa, so every western-hemisphere region comes back about 1e-14 narrower,
and a comparison of the two spans would call Madrid and Asturias "crossing"
too. Only a box reaching from one edge of the seam to the other is wider than
180°.

That expression lives in the database, not in the query: `region.bbox_w`,
`bbox_s`, `bbox_e` and `bbox_n` are stored generated columns
(`Version20260928200000`), computed when a region's shape is written.
`RegionRegistryProvider::all()` reads them, so a page that lists regions never
reads every region's shape to compute its box (owner 2026-09-28, the `/best`
filters).

#### 4.5b Coverage notice: outside every live region

A small bar at the top-centre of the map canvas (`.cc-area-nudge
.cc-coverage-notice`, `#coverageNotice` in `templates/map/index.html.twig`),
telling the rider that Cycling Commons has nothing for where they are looking:
the OpenFreeMap basemap still draws, but every layer this project adds -
catalog items, OSM coverage points, road surfaces, cycle routes, climbs - does
not. It shares the pan-away nudge's pill and slot, and the two never show
together: this banner is evaluated first on every `moveend`, and the nudge
stands down for that tick when it is showing (`scope-ui.js`, `_covShown`) -
and equally while it cannot yet say whether it should show, waiting on the
outlines fetch below (`_covPending`). When that fetch settles, both
evaluations are re-run (the banner first, then the nudge), so the fetch
resolving never leaves the two visible together until the next `moveend`.

The decision is a pure state machine, `coverage-notice.js` `evaluateNotice(state,
{zoom, onboardedAt, nearOnboarded, searchHit}) -> {decision, state}`,
unit-tested under `node:test` with no import of the map or `CCScope`;
`scope-ui.js` resolves the onboarded-ness questions, holds `state` between
ticks, and renders the answer. State, not a one-shot decision, because
panning carries no geocoder: once an explicit hit has named a country,
further panning that never re-enters onboarded territory keeps naming that
same country (and keeps a dismissal), rather than losing the identity on the
very next `moveend`.

- **Covered.** A point is covered when it lies inside a live region's own
  outline (`CCScope.liveRegionAt`, the registry's simplified rings, each ring
  a part and never a hole), never only inside its bbox: California's bbox
  holds most of Nevada. A region with no usable outline counts by its bbox.
  `CCScope.countryAt` and `regionOfPoint` stay bbox-based for the chips and
  the nudge; the banner never uses them.
- **State.** `{country: {code, name} | null, area: {name} | null, dismissed: boolean}`.
  `initNoticeState()` is the blank excursion a fresh page starts with.
  `evaluateNotice` returns the next state alongside the decision;
  `dismissNotice(state)` is the close button's own transition.
- **Explicit selection.** Picking a search result names its own country
  (Photon's `properties.countrycode` / `properties.country`, already in the
  rider's language). `search-ui.js` hands that to
  `noteCoverageSearchHit(countrycode, country)` for a Photon town hit only - a
  catalogue row, a coverage hit or a pasted coordinate is either always inside
  an onboarded region or carries no country to check. The pending hit is
  consumed once, on the `moveend` the resulting fly lands on (it waits there
  while the shape files below load). The hit counts as covered when the
  landing point is covered, or lies within the coastal tolerance of a live
  region in a country with live regions (`CC_COVERAGE_COUNTRIES`): in a
  country the map partly covers, the country code alone says nothing, so a
  search for Salt Lake City shows the banner although the United States has
  live states. A hit that lands in a named area (below) names it. A valid
  uncovered hit always shows, replacing `state.country` and clearing any prior
  dismissal - a fresh explicit pick is a deliberate action, never read as
  "the same place I already closed this for", whether it repeats the last
  country or names a different one.
- **Panning.** On `moveend`, at zoom ≥ 7, when the point under the map centre
  resolves to no onboarded country (`CCScope.countryAt`) and is not near one
  (below), the banner shows - naming `state.country` when an explicit hit
  set one earlier in this same excursion, the generic "this area" text
  otherwise (a pan carries no geocoder, so it never *originates* a country
  name). Inside a country the map partly covers, the centre can lie in a
  named area (below): then the pan names that area and its country, keeps
  the excursion's dismissal, and renames as the centre crosses into the next
  area; leaving every named area for land without a name drops both the area
  and its country. Below zoom 7, or within the coastal tolerance, the banner is
  hidden for that tick only: `state` is left exactly as it was, because
  neither is "covered" - zooming back in, or panning back off the coast,
  resumes the same excursion rather than starting one over.
- **Coastal tolerance.** A centre within 0.1° (plain planar degrees, the
  pipeline's `BOUNDARY_SNAP_DEG` convention) of an onboarded country's
  outline counts as covered, so water off an onboarded coastline never
  flashes the banner. `isNearOutlines(lng, lat, features)`
  (`coverage-notice.js`) is a real point-to-polygon distance test - point-in-
  ring plus point-to-segment distance over every ring, `Polygon` and
  `MultiPolygon` both, minimum across every onboarded country - against
  `GET /regions/outlines.json` (`PageController::regionOutlines`: one Feature
  per onboarded country, the union of its operational regions' outlines).
  Tested at the centre's own longitude and at ±360° from it, so a centre
  near the antimeridian is measured against outline coordinates on whichever
  side of the seam they were stored on. `scope-ui.js` fetches the endpoint
  once, lazily, the first time the pan branch needs it (only when the centre
  resolves to no onboarded country at all - an explicit hit never needs it),
  and caches the parsed features for the page; until that fetch resolves,
  the pan branch shows nothing rather than guess, never a flash the fetch
  then contradicts, and the nudge stands down too (`_covPending`, above) so
  it cannot show in the gap either. A failed fetch fails closed: the pan
  branch never shows again for the rest of the page load (it is treated as
  "always near", the same hidden-and-state-untouched path zoom or a real
  coastal reading takes) rather than the opposite reading, "nothing is
  near", which would let the banner flash over an onboarded coastline on a
  network hiccup. It is not retried; an explicit hit never depended on it
  in the first place.
- **Named areas.** `GET /regions/uncovered.json`
  (`PageController::uncoveredAreas`, on the public cache list): one Feature
  per held boundary (`world_division`, subtype region) the map does not cover
  yet, in a country whose live regions sit below country level, with its
  country (`cc`), ISO code and name. An area whose ISO code a live region
  carries is left out; a pending region's area stays in, because the map
  does not show it yet. A country onboarded as one whole region has nothing
  uncovered, and a country with no live region is not in the file. Shapes
  are coarse: parts under 0.05 square degrees are dropped unless an area has
  no larger one, simplified at 0.03°, two decimals; about 90 KB compressed
  for the United States and Canada. `areaAt(lng, lat, features)`
  (`coverage-notice.js`) finds the area holding a point, at ±360° too.
  `scope-ui.js` fetches it together with `/regions/outlines.json`, once and
  lazily, through one `fetch()` call site; a failed areas fetch only loses
  the names. The point is tested in the browser: no point the rider looks at
  or clicks reaches the server. `UncoveredAreasTest` pins that no covered
  area, and no area of another country, is in the file.
- **Click.** A click on empty map (the click-to-scope handler, §4.5) outside
  every live region and outside the coastal tolerance does not scope to a
  region whose bbox merely holds the point. When the point lies in a named
  area, the banner names it at any zoom, as an explicit pick: shown even
  after a dismissal (`coverageClick()` in `scope-ui.js`). A click on
  uncovered land without a name does nothing.
- **Dismissal.** `dismissNotice()` sets `state.dismissed`, which survives
  every pan tick unchanged for as long as the excursion continues (the
  centre stays outside onboarded territory, whatever it is near or how far
  zoomed out) - "however long the pan stays outside coverage" is exactly the
  same excursion, and a dismissal is a decision about *that* excursion, not
  about one tick of it. It clears only when the centre resolves to an
  onboarded country again (a fresh `initNoticeState()`, so the *next*
  excursion starts un-dismissed and unnamed) or when a fresh explicit
  selection of a non-onboarded country arrives (above).
- **Text.** `map.coverage_notice_country` / `map.coverage_notice_area`, the
  button `map.coverage_notice_go_country` / `map.coverage_notice_go_area`.
  A named area reads `map.coverage_notice_division` ("We have no data for
  Utah yet."), the button `map.coverage_notice_go_division` ("Add Utah").
  Reached through `MapController::mapI18n`, all five locales.
- **Button target.** `JoinCountryController::index` (`join_country`, `CountryInterestService`) is where a
  rider records "we want the Commons here" and can offer to curate it - the
  right target, unlike `vote` (the season ballot ranks catalogue rows in the
  operational regions of countries already onboarded, not new ones). A named
  country links to `join_country` with its code, and a named area adds
  `?area=<name>`, which the page types into its area field for the rider
  and picks in its curator picker (`area_pick`, matched by name without
  regard to case), so a volunteer is offered that area, not the whole country; no country ("this area") links to the plain `join` page
  (`PageController::join`), which asks for no country at all. Both are
  localized paths (`LocalizedPath::JOIN` / `JOIN_COUNTRY`), generated
  server-side in the template: `join_country`'s needs a `cc` the template
  does not have yet, so it is generated with the placeholder `"CC"` (valid
  against the route's own `[A-Za-z]{2}` requirement) and `scope-ui.js`
  swaps in the real code (`goEl.dataset.joinCountry.replace('CC', cc)`)
  before showing the banner - never a JS-side slug table reconstructing the
  localized path by hand.

### 4.6 Chrome theme: dark and light

The map page's chrome (icon rail, drawer, legend, panels, popups) ships in two
themes. Dark is the default; light inverts the ground: paper (`--paper`) carries the chrome, ink (`--ink`)
carries the text, trail orange stays the accent. The basemap tiles are the
same in both themes: liberty is a light style already, so only the chrome
changes.

Mechanism, one attribute end to end:

- **Tokens.** `map.css` defines chrome tokens (`--chrome-bg`, `--chrome-fg`,
  `--chrome-fg-solid`, `--chrome-glass`, `--chrome-head`, plus lift/well/field
  grounds and deep-on-cream partners for every pale-on-dark accent) in
  `:root` with the dark values, and redefines them under
  `html[data-map-theme="light"]`. No chrome rule reads the brand literals
  directly; a rule that did would stay dark in light mode
  (pinned by `tests/js/map-theme.test.cjs`). The nav wordmark is the one
  asset swap: `brand/logo-nav-light.svg` (ink letterforms) replaces the
  cream-lettered `logo-nav.svg` via `content:url()` in light mode, because
  an image cannot follow CSS tokens. Constant surfaces stay constant
  by reading the brand tokens, not the chrome tokens: on-map badges
  (steepest/summit), toast, tooltip, scrims, the lightbox and the
  paper-panelled climb profile.
- **Contrast floor.** Chrome TEXT set from the fg token never drops below
  alpha `.65` - the lowest value that keeps AA's 4.5:1 on both grounds
  (a `.5` alpha measures ~4.4:1 dark and ~3.2:1 light). `color:` declarations
  only; borders and backgrounds are decorative, and off/disabled rows dim via
  `opacity`, which is a control state, not body copy. Scrollbar thumbs keep a
  `.55` floor (components need 3:1). Pinned by `tests/js/map-theme.test.cjs`.
- **Toggle.** The sun/moon button in the rail's bottom cluster
  (`assets/map/theme.js`) flips the attribute. Its glyph and label name the theme a press will GIVE
  you (`map.theme_to_light` / `map.theme_to_dark`).
- **Persistence.** Same profile-over-localStorage rule as the view mode
  (§4.2): a logged-in rider's choice POSTs to `/map/theme`
  (`MapThemeController`, stateless CSRF id `map-theme`, `users.map_theme`,
  `MapTheme` enum: `dark` | `light`) and follows them across devices; an
  anonymous visitor's choice stays in localStorage (`cc:mapTheme`). The
  choice is also editable on the settings page (`SettingsType::mapTheme`).
- **First paint.** The server renders the attribute into `<html>`
  (`data-map-theme`), so a rider's stored choice never flashes dark. For
  anonymous visitors the server always renders `dark` and a tiny inline head
  script promotes their localStorage choice before the stylesheets paint;
  the script is emitted only in the visitor branch, so a shared device's
  localStorage can never override a logged-in rider's profile value.

### 4.7 Map key

Every type draws its own one-colour icon (`ItemType::svgPath()` is never
null), never an emoji, which would paint in the platform font's colours
(owner: "no coloured icons"). Quality rides are a route winding across the
land, a ribbon, not a star (owner: "a slinger line"). The emoji glyph stays as
the text fallback only. The map rail's layer rows draw the same paths through
`layerGlyph()` in `assets/map/icons.js`. On `/map-key` the category
tiles draw their hairlines from each tile's own shadow, so an empty slot at
a row's end stays page-coloured, and the group headings sit at the site's
kicker size.

The marks stack four independent signals on one shape, and the key says so in
two places, sized to their audience:

- **The Key rail panel** (`data-panel="key"`, `#p-key`, title
  `map.rail_key`). It is an explainer and nothing in it is interactive: a
  row is read, never tapped. Anything that switches the map (the surface
  class rows, the route type rows, Road mode, the Gaps grid) lives in the
  overlay key box at the bottom-right corner, not here (owner 2026-09-21).
  The route type rows (national, regional and node network, mountain bike,
  and the numbered junctions) switch their type on and off as the surface
  rows do (owner 2026-10-15; `routes-tiles.js` `toggleRouteGroup()`); the
  Routes overlay row in Layers still turns the whole network off. The Road
  safety overlay (traffic-measurements.md section 10) has its own key box
  the same way: cycle path, cycle lane and shared road, each row switching
  its type (`road-safety.js` `toggleRoadType()`). The panel opens from the
  rail's Key button only; a corner button for it would read as that box's
  toggle, so the corner holds the bug circle and the box and nothing else. The
  rail button shows the panel's open state (`aria-expanded`). It carries the
  **whole key**, in the
  /map-key page's order (owner: "the map key in the map's drawer is not
  complete"): **How to read a pin** (the four axes, each as title, an example
  strip of real pins and the text, `.mkp-axis` / `.mkp-ex`), where a record
  comes from (the four grammar rows, data-provider-hierarchy.md §6.7), the
  **Kinds** generated from `cc_kind_icons()` (`.mk-kind`,
  `data-kind="<letter>:<kind>"`), the basemap marks, the **states** (the
  orange ring after the confirmation window, the red border after twice it,
  both stating their months from `cc_stale_months()`; the `!` and clock
  badges, `.mk-state-warn` / `.mk-state-hours`; cluster bubble; look-here
  ring), the **categories** (the fill colour per letter, practical and voted,
  `.mk-cat`), and the lines: road surface (the five classes plus "not
  recorded", on the map's cream casing from `SurfaceVocabulary::LINE_COLOUR`),
  **climbs** (gradient up and down, summit, steepest, rider's steepest) and
  **routes** (the rest, the selected one, national, regional, MTB, a junction
  number), and on `/scout/review` only, **Ride review (Scout)** (`#mk-scout`:
  the grey GPS track, the sent roads in blue, amber and purple for bike only, cycle lane and
  shared road, the red dashed part not sent, the passing car;
  traffic-measurements.md section 3.1). The map's legend box carries the same
  group (`#scoutKey`) while the review's step 2 is open.
  LIVE MARKS ONLY: the panel never shows a mark the map does not
  draw. The waiting-for-a-moderator row (the red hourglass pin) is
  moderation chrome, gated by `pending_is_curator` from the controller (never
  `is_granted()`: the 2FA policy lives in one place, account-and-auth.md §4).
  Swatches reuse the real `.cc-pin` / `.cc-cluster` / `.cc-highlight`
  classes, and the line, chip, junction and tile swatches come from
  `styles/key-swatches.css`, which the /map-key page links too; category
  colours and glyphs come from `cc_category_colours()` (the public API's
  `CategoryTable`) and the shared `partials/_key_macros.html.twig`, and the
  glyph colour on each fill from `cc_category_inks()` (`CategoryTable::inks()`,
  the map's own `txtOn()` rule, pinned by `CategoryInkTest`), so the two keys
  cannot drift from the map or from each other. Every icon in both keys sits on
  the same light paper tile (`#DED2B8`, `.mkp-sw` and `.mk-sw`,
  `key-swatch.test.cjs`), so a dark glyph reads as well as a white one. The panel still
  links to the full page, which adds the notes between the groups.
- **The `/map-key` page** (`PageController::mapKey`,
  `LocalizedPath::MAP_KEY`, `pages/map_key.html.twig`, `legend.*` strings,
  all five locales, slug localised per locale). The full story: the four
  axes, each as its title, then an example strip of the map's own pins in
  the order its text names them, then the text (shape = disc or teardrop;
  fill = category, four categories; border = who keeps the record plus the
  moderation and stale states, five pins; badge = "?", none, "!" and the
  clock), the four grammar rows, the kinds per category
  (generated from the registry, see below), state marks, per-place fact
  badges, the category table and every line paint. Every mark on the page is
  drawn by the map; nothing on it is planned, and `MapKeyTest` fails the
  build on a planned tag or on the words "paper dot". Both keys link
  `styles/pins.css`, the one definition of the pin, and never copy its rules.

**Roads a bike may not ride, faded** (owner 2026-10-17: "you will never
need them, only good to know they are there; it makes the map less busy").
`fadeHighways()` in `map-init.js`, called with the label rewrite when the
style is ready, draws every liberty motorway layer (roads, links, bridges,
tunnels and their casings) at 10 % opacity (`HIGHWAY_FADE`; 35 % at first, owner
2026-10-17: "still very much visible", then 20 %, owner 2026-10-18: "even more"); in every other
liberty road line layer (`transportation`) a road fades to 10 % where its
class is trunk or the tiles mark it `bicycle=no` or `bicycle=use_sidepath`
(ride the cycle path beside it), `NO_BIKE_FADE`. The OpenFreeMap tiles carry
`bicycle` from zoom 10: around Hoorn at zoom 12, 99 secondary roads say
`no` and 83 `use_sidepath` (measured 2026-10-17). A layer whose opacity is
already a zoom expression keeps it. A switch in the Layers panel's overlays,
"Fade roads bikes may not ride" (`#ovFadeRoads`, `map.fade_roads`), turns it
off and on (owner 2026-10-18): on unless the rider turned it off, kept in this
browser (`localStorage` `cc-fade-roads`, a display preference); off, each road
layer gets back the opacity it had before (`setHighwayFade()`). The cycle path
layer below stays either way; map presets do not hold this switch yet. It
runs again on every `styledata`, so a
reloaded style cannot bring the roads back; a layer already faded is skipped,
so the run fires no further style change. Shields and names stay.

**Cycle paths, drawn clearly** (owner 2026-10-18: with the road beside it
faded, the separate cycle path was lost; liberty draws a path as faint white
dashes). `addCycleways()` adds one line layer of ours, `cc-cycleways`, on the
basemap's own tiles under its first label layer: a `path` the tiles call a
`cycleway` or mark `bicycle=designated`, green (#2E7D5B), from zoom 12, a
little wider as the map zooms in. It is added again after a style change, and
Road mode hides it with the rest of the basemap.

**Moss greens** (owner 2026-10-19: "the green in our map needs to be a bit
warmer", then "Green must be deeper a bit more mossy", then "add a bit more
warmth to it"). Liberty's grass, wood and park fills turn towards yellow and
get darker and less saturated, hue about 98 to 72-75 (`WARM_GREENS`,
`warmGreens()` in `map-init.js`): grass `rgb(156,174,102)`, wood
`hsla(73,38%,52%,0.7)`, park `#ccd6a4`, each with liberty's own opacity. Set after every style change with the small roads
below, and only where the colour differs.

**The land takes a field's tone.** Liberty's land is a near-white cream,
`#f8f4f0`, and it paints no farmland; below zoom 12 the tiles leave most
fields out besides (east of Hoorn, grass and farmland cover 60% of a zoom 12
tile and 5% of a zoom 11 one). So wherever no green was drawn, the land read
as white patches between the meadows, the more so zoomed out. The land is
painted a light, fresh yellow-green, `#E5EBCF` (`LAND_TONE` in
`basemap-tone.js`), so a field and unmapped country read alike at every
zoom and a meadow a little greener; a greyer `#E2E3CF` read pale and dead
beside Komoot's. Towns are a light warm grey, nearly solid and at every zoom
(`TOWN_TONE`, liberty's `landuse_residential` with its own filter, from 90%
opacity at zoom 9 to 95% at 16, its zoom range opened past liberty's 12
with `setLayerZoomRange`): liberty's own fill is see-through (49% at zoom
12) and stops at 12. The greens, the land and the towns are one palette in
`map/basemap-tone.js`, for every map that draws liberty: the main map
(through `warmGreens()` in `map-init.js`) and the contribute wizard's map
(`toneBasemap()`, loaded by `contribute/improve.html.twig` and applied by
`improve.js` on load and after every style change). The country globe draws
its own plain style, land one colour, and needs neither. Road mode keeps its
own grey background: while it is on, the land tone is held
(`holdLandTone()`), so a style change does not paint the land back under the
surfaces.

**A calmer base under the ride.** The strong colours are kept for what a
rider reads: the ride, the cycle paths, the places, and the roads a bike may
not take.

- A road a bike may ride (secondary and tertiary, trunk and primary, and
  their links, on the ground, on bridges and in tunnels) is white with the
  small roads' grey edge `#bcb7ad` (`ROAD_TONE`, `ROAD_EDGE`), the bigger
  ones only wider: liberty's yellow on every road made the orange ride line
  read as one more road. The edge is darker zoomed out (`#8f8a80` at zoom 8,
  the light grey from 12), or a white road on the light land is lost at
  zoom 9 to 10.
- A road for cars only keeps liberty's yellow `#fea` with its orange edge
  `#e9ac77`: a trunk road, or one that says `bicycle=no` or `use_sidepath`
  (`CAR_ONLY`, the same test as `NO_BIKE_FADE`). The fade switch in the
  Layers panel still fades them; motorways keep liberty's own colour, faded.
- Ditches and small canals (`waterway_other`) are thinner, 0.4 px at zoom 13
  to 3 px at 20, and faint until zoom 13 (25% at 11, 55% at 13, 90% at 16),
  in liberty's own blue: east of Hoorn the polder read as a blue grid.
  Rivers keep liberty's colour; lakes and the sea are a little lighter,
  `#B0CAFF` against liberty's `rgb(158,189,255)`, still clearly blue
  rather than Komoot's grey-blue.
- More village names zoomed out: the tiles carry them (171 villages in a
  zoom 10 tile round Hoorn), but liberty set them in 10 to 12 px black and a
  label that would overlap another is dropped, so most never showed. Village
  names are 8.5 px at zoom 9 to 12 px at 13, dark grey `#333`, with a text
  padding of 1 (`LABEL_LAYOUT`, `LABEL_PAINT`, set by `setLayoutsOn()`);
  town names a touch smaller zoomed out (11.5 px at zoom 9), still above
  the villages.
- Road names readable over our lines, which sit under them (section 4.1):
  liberty sets them in mid grey and gives no halo colour, so its halo is
  see-through and grey text on a purple, blue or green line could not be
  read. The three road-name layers (`highway-name-path`, `-minor`, `-major`)
  are dark `#333`, a path's name a darker warm brown `hsl(30,20%,32%)`, with
  a solid white halo 1.6 px wide (`LABEL_PAINT`). The road editor's map gets
  the same through `toneBasemap()`.

- Zoomed out the tiles carry no road smaller than a secondary one: tertiary
  roads arrive at zoom 11, small roads at 12, ditches and streams at 12
  (measured in Flevoland). So the secondary and tertiary roads are drawn
  wider there, 0.8 px at zoom 8 and 1.4 px at 10 against liberty's half a
  pixel, with liberty's own widths close in.
- Railways show from zoom 8 (`cc-rail`, `addRailOn()`), a thin grey dashed
  line under liberty's own, which takes over at zoom 14; tunnels are left
  out. The tiles carry them from zoom 8, liberty drew none below 14.

`calmBasemapOn()` sets the greens, the towns, the roads, the railways, the
water and the place names; `toneBasemap()` adds the land. Road mode holds only the land,
and hides the railway with the rest of the basemap. The greens and the land are one palette in
`map/basemap-tone.js`, for every map that draws liberty: the main map
(through `warmGreens()` in `map-init.js`) and the contribute wizard's map
(`toneBasemap()`, loaded by `contribute/improve.html.twig` and applied by
`improve.js` on load and after every style change). The country globe draws
its own plain style, land one colour, and needs neither. Road mode keeps its
own grey background: while it is on, the land tone is held
(`holdLandTone()`), so a style change does not paint the land back under the
surfaces.

**Small roads seen from zoom 12** (owner 2026-10-18: "what I like about
OSM's cycle map is that you can see all roads at lower zoom levels, because
all roads are white"; tracks and service roads keep liberty's own drawing,
as the surfaces show them). The OpenFreeMap tiles carry the small roads
(`minor`) from zoom 12 (measured on a tile between Vielsalm and Petit-Thier:
28 km of small roads at zoom 12, none at 11), and liberty draws their white
only from zoom 13.5. `showSmallRoads()` in `map-init.js` sets liberty's two
small-road layers wider from zoom 12 (`SMALL_ROADS`: 1.2 px white in a
2.4 px edge at 12, 2 px in 3.4 px at 13), the edge a shade darker
(`SMALL_ROAD_EDGE`, #bcb7ad) so white reads on the light ground, its
opacity a zoom expression (0 at 11.5, 1 at 12): a plain number is what
`fadeHighways()` rewrites, and the two undid each other on every style
change, so the map restyled every frame and drew no tile (owner 2026-10-18:
"drawing Wallonia takes ages"; a test runs both twice). Below
zoom 12 the tile the map reads holds no small road; reading the zoom-12
tile there would need a source of smaller tiles, and MapLibre 6 refuses a
vector source of other than 512 px tiles (owner 2026-10-18 asked for 11.5;
it crashed the map). Forest tracks are in the tiles mostly from zoom 14
(13 km at 12, about 77 km over the same ground at 14) and stay liberty's.
Each property is set only when it differs, before the fade, on boot and
after every style change. Always on, with no switch (owner 2026-10-18).

**Basemap furniture.** The liberty style's four POI layers ask
the OpenFreeMap sprite for an image named after each point's OSM class, and
the sprite lacks most classes: one console warning per class, nothing drawn.
`App\Catalog\BasemapIcons::set()` is the one registry of the classes a rider
reads in passing (bollard, gate, bicycle_parking, cycle_barrier), each a
monochrome drawing with a paper halo in the 24-box. `map-init.js` answers
MapLibre's `styleimagemissing` event: a registry class is minted from its
paths at 18px, every other missing name gets one blank 1x1 image, so the
console stays quiet and the basemap draws exactly what it drew before plus
the four. Both keys list them under "From the basemap" through
`partials/_basemap_icon.html.twig`, generated from the same registry. They
are not catalogue items: no pin, no drawer, no confirmation, never on the
ladder. Making them items would put thousands of bollards on the evidence
ladder for nothing.

The one category-colour table on the website lives in this template and
mirrors `catalog.js`; a colour change lands in both in the same commit. The
glyphs come from `cc_type_icons()` (`ItemType::iconSet()`), THE icon set.
Line-legend strings reuse the on-map key's `map.legend_*` ids rather than
duplicating them.

**The pin grammar (owner 2026-09-04, data-provider-hierarchy.md §6.3a):
kind lives in the glyph, state is two shared badges, everything else is
drawer content.** `App\Catalog\KindIcons::set()` is the one definition of
every kind glyph; the map mints tile icons from it (`icons.js`), the DOM pins
draw it inline, and both keys render it through
`partials/_kind_icon.html.twig`, so a letter-B pin never shows the 💧 and
the keys cannot drift. Water & food kinds: drinking tap (blue drop), not for
drinking (barred drop), nothing said (unfilled drop), food stop (fork and
knife on the category disc), food stop with water (plus a small drop). Bike
services: shop, repair stand, pump. Scenic views and history & culture: one
glyph per kind (`placeKind()` in `icons.js` reads an item's `type` or a tile's
`kind`; the tile layer matches `kind`, [osm-data-architecture.md §5a](osm-data-architecture.md)),
and the drawer's Type row names the kind in the rider's language. A pin is
already the category disc, so it draws the glyph alone (`kindGlyphSvg()`), not
the kind's own disc, which would shrink the glyph to a dot. A round pin (a gross
provider's record, `.cc-pin.disc`) is 26 px, still smaller than our own 30 px
teardrop (owner 2026-10-08). The state badges sit top-left, opposite
the `?`: red `!` = not usable right now (`condition`
Out of order or Closed), ink clock = there, but not always (`seasonal`
Summer only or Frost-shut in winter). `waterKind()` and `stateOf()` in
`icons.js` are the two rules, shared by every renderer.

Tier semantics pinned here (ruled 2026-09-01, amended 2026-09-04 and
2026-09-09): grey FILL means nothing on water, because potability is in the
kind glyph. The border answers
custody and the badge answers evidence, one mark each
(data-provider-hierarchy.md §6.7): a register with a registry scope for the
letter draws dashed, one without draws as the small disc, and either loses
its `?` only when a witness is on record. Dashed borders are MONOCHROME
(ruled 2026-09-01: a coloured dash does not read on a busy basemap): ink dashes over a white halo, legible on any ground, light or
dark, without spending a colour. There is no keeper tier and no paper dot.

## 5. Layer rendering strategy

- **Point features (curated/confirmed)** render as **DOM markers**
  (`maplibregl.Marker` with a `.cc-pin` element), not canvas symbols — this is
  the accessibility contract: each pin gets `tabIndex=0`, `role="button"`, an
  `aria-label` of `name — headline`, Enter/Space activation, and focus shows
  the tooltip. Click handlers call `e.stopPropagation()` so the click never
  bleeds through to canvas layers underneath (which would open a second drawer
  and lose the history-fetch race).
- **Bulk-OSM pools** (services/scenic/history/stays/shelter/transit via the
  `OSM_BULK` table; water separately in `addWaterOsm()`) render as **canvas
  symbol layers** of small category discs minted at runtime
  (`miniIcon()`: category-colour disc + flat silhouette glyph — deliberately
  canvas-drawn because colour-emoji fonts can't be assumed installed). D · bike
  services picks a per-`serviceKind` glyph (`SERVICE_GLYPH` in `icons.js`, the
  kind glyph from the `KindIcons` registry, with the plain BMP symbols
  `⚙ / ⚒ / ⊕` only as a fallback; the kind contract lives in
  [osm-data-architecture.md](osm-data-architecture.md) §5). The tile match is
  built from `SERVICE_GLYPH` itself (`serviceIconId()`), the list the DOM pin
  reads, so a disc and a pin of one kind never draw two glyphs; no kind is the
  category's drawn wrench.
  **Confirmed** points (`p.c`) are excluded from the dot layers and promoted to
  clustered DOM icon pins (`setupConfClusters()`: count bubbles at low zoom,
  each for three places or more (`clusterMinPoints`), → leaf pins when spread; cluster/leaf reconciliation runs only on
  `moveend`/`idle`, never per animation frame). **While a ride check is
  loaded (§9) the places it lists never cluster:** `setListedPlaces()` hands
  the pools a set of `letter:id`, `splitPool()` (`ride-places.js`) keeps those
  features out of the clustered source, and `updateConfMarkers()` draws each
  through the same `confLeafPin()` leaf code, still judged by `poolVisible()`
  (scope and view mode) and the stays accessibility rule. Layer counts read
  the pool's own features, not the source, so they do not move. Clear hands
  back an empty set.
- **A · Road surface** renders **consolidated**: ONE GeoJSON source for all
  segments + one dark edge layer for sand (`surface-case`) + **one line layer per surface
  class** — MapLibre cannot data-drive `line-dasharray`, so dash/cap vary per
  class layer, not per feature. Style keys **primarily on `surface=`,
  secondarily on `smoothness=`** (avoiding CyclOSM's known bug that hides
  gravel under `smoothness=intermediate`). The palette is ONE table,
  `SurfaceVocabulary::LINE_COLOUR` (owner 2026-09-18): paved slate green `#577A71`,
  gravel ochre `#C8923A`, pavé light purple `#B89AD9`, dirt brown `#6E5849`,
  sand pale yellow `#E0C15A` over a thin dark edge `#8A6F22`
  (`SurfaceVocabulary::SAND_EDGE`, a `surfedge-` layer under the class: pale
  yellow alone is lost on the light map), rock light grey `#98A1AB`, and red
  `#D92D20` dashes for `unverified` (no
  surface tag, "needs a tag"; red means nothing else). The map lines read it
  through `CC_SURFACE_COLOURS` into `render.js` `SURFACE_STYLE`; the legend box,
  the Key panel's Road surface group and the `/map-key` page read it through
  `cc_surface_colours()`. `surface-classes.test.cjs` fails when a drawn class
  has no colour. Re-render is a single
  `setData`; click/hover listeners bind once per class layer and resolve the
  feature via `properties.idx`.
- **A · the OSM surface skin** is a *second* A layer and a different thing: the
  curated source above is our own items, this one is every surfaced way OSM
  knows, served from its own **vector-tile artifact with zero database rows**
  (`web/assets/map/surface-tiles.js`, off by default behind the ▰ Surfaces
  control). It is deliberately not in `coverage_poi`: that index is for points,
  and lines need neither SQL nor dedupe, which is what makes country-scale
  surface data cheap.

  **It is deliberately NOT scope-clipped, and it has a zoom floor instead**
  (owner 2026-08-20). Clipping it to the active region would be the wrong
  trade: a rider planning a Wallonia ride into Germany wants the German roads
  without re-scoping the map, and the skin is reference context, like the
  basemap. The real cost was weight. The artifact is built z8-13 with
  tippecanoe's `--no-tile-size-limit`, so a low-zoom tile carries every
  classified way under it: measured over Wallonia one tile is 1119 KB at z8,
  455 KB at z9, 93 KB at z10, 41 KB at z11. A screen is roughly sixteen tiles
  at any zoom, which made the default region view about 16 MB. The class
  layers therefore carry `CLASSIFIED_MIN_ZOOM = 10`, which stops MapLibre
  requesting the z8/z9 tiles at all, costs nothing legible (the layer's own
  paint is 0.6 px at half opacity at z8) and matches the existing division of
  labour: the gaps grid answers the planning-zoom question, roads answer the
  riding-zoom one.

  **Below the floor the CONTROL says so, not the map.** A control a rider just
  pressed must never leave the map unchanged and silent, and the answer has to
  appear where the press happened, not in the map's corner hint (owner
  2026-08-20: "nobody is gone see that"). Two channels, both at the control. The Surfaces row's state column takes a third
  value beside On and Off - "Zoom in", in the accent so it reads as a prompt
  rather than a count - and it follows the ZOOM as well as the press, so a
  rider who zooms out with the skin already on gets the same answer without
  touching anything. The press itself also raises a toast, once. The map's
  corner hint keeps out of it and keeps to the pending-review line.

  **The build carries the same floor** (`surface.minZoom: 10` in
  `pipeline/contract/coverage-contract.json`), so
  the z8/z9 tiles are not produced at all rather than produced and never
  fetched. A cross-language test pins the contract floor to the client's
  `CLASSIFIED_MIN_ZOOM`: a client floor above the build's would fetch nothing
  in the gap, and a build floor above the client's would have the client asking
  for tiles that do not exist, which fails silently. **The next republish
  applies it** - the artifact on the bucket is still the z8-13 one.

  `SURFACE_STYLE` is reused verbatim, so a tile line and a
  curated item of the same class are the same colour — ours simply draws on
  top. The class set is the pipeline's
  (`pipeline/contract/coverage-contract.json` `surface.classes`), one layer per
  class per country, filtered on `cls`. Contribution loop:
  [edit-items/A-road-surface.md](edit-items/A-road-surface.md).
- **The legend is the filter for it.** Each of the seven key rows is a button
  with `aria-pressed`; toggling one hides that class on *both* the curated and
  the tile layers, because a rider filtering to "gravel" means gravel, not
  gravel-from-one-source. Dash gaps in the key are **transparent**, not cream:
  neither layer draws a casing under its class lines, so a painted gap would
  make the key disagree with the map it explains.
- **Our roads look like OpenStreetMap's.** A rider does not need to tell whose
  road it is, so the curated layer draws with the tile layer's own values,
  shared from `render.js`: line width `SURFACE_W` (0.6 px at zoom 8 to 12 px at
  18), opacity `SURFACE_OPACITY`, no casing of its own, and sand's dark edge
  (`SURFACE_EDGE_W`). Pinned by `surface-width.test.cjs`.
- **Quality ticks** (owner shape, 2026-08-12): surface QUALITY has a
  visual channel of its own — short coloured dashes drawn over the class lines
  (`surfq-*` layers in `surface-tiles.js`), green → amber → red from the OSM
  `smoothness` the tiles ship as `sm`, z13+ only, and **only where smoothness
  is recorded** (the layer filters on `has sm` — no tick means nobody has
  said, the same honesty rule as the red dotted line). Pattern is a free
  channel: it stacks on the class colour instead of competing with it. The
  tone map's keys are the contract's `surface.quality.values` (all eight OSM
  values; the drawer collapses them to the form's five for display), pinned by
  `surface-quality.test.cjs`. The legend explains the ticks in one non-filter
  note row (`.skey-note`); hiding a class hides its ticks via the layer
  filter, not a legend row of their own. **Curated items get the same ticks**:
  the rider-recorded smoothness rides the consolidated A source as `sm` and
  draws as `surface-q` in `render.js` (five form values, same palette:
  `CURATED_SM_TONE`, kept in step with `SM_TONE` by hand because surface-tiles
  imports render). Every tick carries a cream casing tick underneath
  (`surface-q-case` on ours, `surfq-case-<cc>` on the skin, under the `surfq-`
  prefix so applyClassVisibility toggles and re-filters it with the ticks;
  dash scaled by the width ratio so the two patterns stay in step), because an
  excellent-green tick on the paved slate is invisible without it. The ticks
  are 3.5 px under a 5.5 px casing on both layers (`SM_DOT_W`, `SM_CASE_W`,
  `SM_DOT_DASH`, `SM_CASE_DASH`), and the curated dots answer a click and a
  hover as the line under them does. The curated dots show from zoom 9, where
  the curated lines start, growing to that size at zoom 13; the tile skin's
  ticks stay from zoom 13.
- **Class lines are SOLID; the dash channel belongs to quality**
  (owner 2026-08-14): once ticks stitched over the lines, gravel's own ochre
  dashes and an amber quality tick were two dash patterns fighting on one
  line — and "smooth gravel vs rough gravel" is exactly what the ticks
  exist to say. `SURFACE_STYLE` carries colour only for
  paved/gravel/pave/dirt/sand/rock (curated layer, tile skin and the legend
  swatches all read it); `unverified` keeps its red dash, because that dash
  IS its meaning and it never draws ticks.
- **The tile lines dedupe against curated refs**, the same rule as the
  coverage points: a way already answered as one of our A items is filtered
  out of the classified skin, the to-do arm and the quality ticks
  (`surfDedupeFilter`, re-applied on every toggle since the refs arrive with
  the catalog fetch), so a rider's approved stretch never keeps red "Surface
  not recorded" dashes under the curated line.
- **A tile-line click hands the wizard the WHOLE way**: vector tiles clip
  geometry at tile borders, so the clicked feature is only one tile's
  fragment, and pins built from it would cover part of the road (a boundary
  sliver, no line at all). `fullWayEnds`
  (surface-tiles.js) reassembles the way from every loaded tile via
  `querySourceFeatures` and takes the farthest-apart endpoint pair; the
  corridor click uses the same helper.
- **The curator ghost layer of gone places**: an item approved as "Not there
  anymore" is hidden from the public payload for good (its row and the
  reporter's submission mapping stay; its OSM ref stays claimed), so a place
  that comes back (a rebuilt tap) needs a way to be found and reactivated. `CatalogProvider::goneForMap()` hands
  curators these as `window.CC_GONE` (same curator-only channel as
  CC_PENDING, scoped like the pending queue); the map shows them as a
  "Removed places" moderation-group layer, off by default. Reactivation is
  the ordinary edit form — the drawer's edit link types itself per feature
  (`f.letter`) — setting the condition back, through the one moderation
  pipeline.
- **The cycle-route network layer** (`web/assets/map/routes-tiles.js`, behind
  the ⤳ Routes control, off by default) draws signed `route=bicycle`/`route=mtb`
  corridors plus knooppunt number badges from their own PMTiles artifact
  (`routes_<cc>` line layers + `knoop_<cc>` point layers —
  [coverage-provider.md](coverage-provider.md) §4). The benchmark is
  OpenCycleMap and the brief is **readable by default, detail on demand**:
  three visual families (national icn/ncn rose-red, regional rcn/lcn/other
  purple, the OpenCycleMap associations; blue reads as grey-green over polder
  fields), wide translucent corridor lines so the basemap road stays legible
  inside them, and number badges from z12 with symbol collision doing the
  culling, so junction numbers show at planning zoom. Clicking a corridor
  opens the surface drawer for that **way** — the layer exists to close the
  loop with the surface skin (a signed way with no recorded surface is exactly
  the road worth asking about), so the improve action is the ordinary
  `/improve?ref=way/NNN&type=road-surface` bridge, with both wizard pins
  pre-placed on the clicked stretch. Knooppunt badges open an info-only drawer
  (a junction number is not a road; there is no surface to offer a wizard
  for). Network styling keys and badge zoom are pinned to the contract by
  `routes-zooms.test.cjs`. It stacks above the surface skin (the corridor is
  the headline the toggle asks for) and below everything curated.
- **Road mode** (the toggle inside the legend, where it belongs: it is about
  reading these classes) drops the basemap to a flat light-grey and hides
  satellite and street-level with it, leaving only the surface lines. Turning it
  off restores whatever the style had, rather than forcing everything visible.
  **It is gated on the surface skin being on**: with the layer off it would strip
  the basemap to show nothing, and a rider landing on a blank page cannot tell
  whether the feature is broken or the layer is missing. The control disables
  with the layer and switches off with it.
- **There is no key for the BASE MAP's own road colours** (owner
  2026-08-15). The problem is not that the base palette is unexplained, it is
  that THREE road colour systems share one canvas (liberty's importance
  colours, the thin OSM surface skin, the thick curated lines; the curated
  casing is 8 px at every zoom over liberty's 2.5 px residential fill at z14,
  so ours buries theirs wherever we have data). The owner's direction,
  recorded in docs/TODO.md ("Surfaces view: blank the base map's roads"), is
  to hide liberty's road linework while the skin is on and offer a toggle to
  bring the full road system back; a key for the base palette only makes
  sense as part of that build.
- **`unverified` is labelled "Surface not recorded"**, not "unverified" — the
  class means OSM records no `surface` tag there, and riders are precisely who
  *verifies* things, so "unverified" would claim the opposite of what it means
  (owner 2026-08-12).
- **The "needs recording" arm is served**, and it is governed by
  **the legend row**, not by a control of its own. Every line in it is a road
  nobody has recorded a surface for — a road somebody could go and record — so
  it is the **contribution view**: "then people will know what to tag and extend
  the map knowledge" (owner). It is a class like the other six and behaves like
  one: ticking *Surface not recorded* shows it, unticking hides it.
  It happens to live in a **second artifact**, because a vector tile is fetched
  whole and folding these ways into the classified tiles would make every
  surface tile larger for every rider. That is a fact about storage, and a rider
  filtering the key should not have to know it — so the arm is *mounted lazily*,
  only when the skin is on and that row is ticked. Drawn thinner and fainter
  than the classified arm: it is a to-do list, not an answer.
- **It is not every untagged road, and the difference is editorial**
  (owner 2026-08-12). Every untagged road would cost as much as the entire
  classified skin (Belgium: 42 MB against 43). Measured against our own tagged
  data, a Belgian
  road somebody HAS tagged is unpaved 0.1 % of the time when it is `primary`,
  0.5 % `secondary`, 2.5 % `tertiary`, 0.0 % `cycleway` and 7.2 %
  `residential` — and mappers tag the surprising road first, so an *untagged*
  one of those is safer still. Drawing them as homework would ask riders to go
  and confirm asphalt. The arm carries only the classes where nobody can
  predict the answer: `track` (88 % unpaved when tagged), `path` (a coin flip)
  and rural `unclassified` lanes, which keeps the Benelux arm at **34.8 MB**
  (119 MB for every untagged road) and the prompt sharp. The set lives in
  the contract (`surface.todo.highways`), not in the client.
- **Below z11 the same question is answered by a grid, not by roads**.
  `surface-gaps.pmtiles` carries one square per ~6 km (a z12 tile)
  with the kilometres of unrecorded to-do network inside it, its share of that
  cell's network, and a road count: **0.6 MB for the Benelux against 34.8 MB of
  lines**. It is the *planning* half of "what still needs recording" — a rider
  choosing where to point a Scout ride needs to see which part of the map is
  dark, not 400,000 line geometries they cannot read at that zoom. Shading is
  the **share**, not the absolute kilometres, so a dense city cell does not
  out-shout the empty countryside that actually needs surveying.
  The build stops the grid at exactly the zoom the lines
  start (contract `gaps.maxZoom` == `todo.minZoom`, pinned on both sides by
  `web/tests/js/surface-zooms.test.cjs`). The client draws it **through z12**
  (`GAPS_MAX_ZOOM`, owner 2026-09-18) by stretching the z11 tiles, so squares
  and to-do lines overlap from z11 to z12; the `#skeyGaps` button hides above
  z12, where it would switch on nothing. **The grid is opt-in**
  (`#skeyGaps`, below Road mode in the legend, shown only while the skin is
  on, owner 2026-08-14): arriving with the skin, the squares would tint whole
  regions pink at planning zoom, and translucent red over blue water reads
  PURPLE, a colour with no legend row of its own. It is a contributor's
  question ("where is recording needed?"), not a rider's, so it waits behind
  a toggle whose label says what the squares mean. The *Surface not recorded*
  legend row still gates it too: that class off hides the unrecorded arm in
  every form, lines and squares alike.
  Clicking a square opens a drawer with the numbers and **no "improve this"
  bridge** — a square is 6 km of countryside, not a road, and the honest next
  step is to go and ride it rather than to invent an answer for a road you have
  not seen.
- **N · Climbs** with traced geometry draw a gradient-coloured line
  (`line-gradient` over `line-progress`, purple ramp `gradColor()`) plus a
  "steepest pitch" marker; the pin sits at the climb **foot** (first route
  vertex). The same purple ramp renders the 1–5 difficulty scale in the drawer
  (deliberately "climb-coloured").
- **R · Routes** draw in a **pre-blended lighter orange at full opacity**
  (`ROUTE_BASE_COLOR`) instead of a translucent line — translucent lines
  stacked where routes share a road read as random darker segments. The
  **selected** route gets full brand orange, a wider halo, and dims every
  sibling (`highlightRoute()`); selection survives `render()` rebuilds and is
  cleared on drawer close / non-route open.
  **The pick lasts until the rider drops it** (§6.3): opening any other place,
  including one tapped on the map, leaves the route picked; only the
  hand-closed drawer or another route takes it.
  **The pick is recorded before the line exists.** `openDrawer()` selects by
  index (`experience-<i>`, the feature's place in `layer.features`, which does
  not move when a scope hides some of them) whether or not that layer is
  drawn: `highlightRoute()` stores `selectedRouteLayerId` first, and
  `render()`'s tail re-applies the emphasis the moment the line is there. A
  route reached from OUTSIDE the rider's scope has no line yet at that
  instant, because the scope lift (§4.5) draws its region afterwards; guarding
  the selection on the drawn layer would leave the picked route at the same
  colour and width as every other.
- **Stacking rule** (bottom → top, §4.1): route lines, road-surface lines,
  climb lines, Mapillary coverage, the coverage icons, re-applied after any selection `moveLayer` so a
  highlighted route never buries the surface colours
  (`liftInfoLayersAboveRoutes()`).

### The pending layer is exempt from the region scope

A curator's pending layer is a **work queue**, not a view of a region. It is
already scoped server-side to their own moderation area
(`SubmissionQueue::pendingForMap` + `ModerationScope`), and running it through
the map's region gate as well would mean a curator whose map happened to be
scoped elsewhere reads "Pending review 0/0" and concludes there is nothing to
do (owner 2026-08-12). A desk's `?pending=` link changes no scope either: it
turns the pending layer on and opens the submission in whatever scope the
rider is in.

Two scopes for one question is one too many, and the server's is the one with
authority. `featureVisible()` returns true for `pendingLayer` before any gate,
and `layerCounts()` counts its whole set.

**And the map says so**, in the words of whoever is looking.
TWO audiences see this layer: a curator gets their moderation area's whole
queue, a rider gets their own undecided submissions and nothing else
(MapController). The on-map hint has a sentence for each, and the orange
**curator-mode border answers to `CC_IS_CURATOR`, never to the layer being on
screen**: a rider's own pending pins put the layer on screen too, and a plain
account never wears the border.

The cost of that exemption is that scoping the map to one region while a queue
sits in another looks exactly like a scope leak. Re-scoping the queue would
bring back "Pending review 0/0", so the on-map zoom hint names it
instead: *"Pins waiting for review ignore the region filter: they follow the
areas you moderate."* (`map.pending_follows_areas`), shown while the layer is
on, holds something, and the map is scoped narrower than Everywhere. Same slot
as the coverage zoom hints ([coverage-provider.md](coverage-provider.md)), and
it takes precedence over them - a rider who is also a curator is more likely to
be confused by pins in the wrong country than by an empty one.

**Either reader closes it once read.** Both sentences carry a ✕ in the note's
top-right corner, each under its own `App\Map\MapHint` name
(`pending_follows_areas` for a curator, `pending_yours_anywhere` for a rider),
so closing one never hides the other. Closing hides the note at once and
stores the name in
`users.closed_hints`, through `POST /map/hint/{hint}/close` (stateless CSRF id
`map-hint`; 401 signed out, 404 for a name that is not a `MapHint`, 204 once
stored). The page hands the list back as `window.CC_HINTS.closed`, so the note
stays closed on every device. If the account refuses the write (signed out, an
expired form), the note comes back, true to what the next page shows. Focus
goes to the map after closing, and the note is rebuilt only when its text or
its close changes, so keyboard focus on the button survives a zoom. No settings screen shows the list, and nothing
reopens a closed hint; the data export carries it with the other account
settings. The orange curator-mode ring stays: it says which mode the map is
in, the note only explains it.

**And the map wears it.** `#map` takes `.cc-curator-mode` under the same
condition, drawing an orange ring inset around the canvas: the hint explains the
pins, the ring says which mode you are in without reading anything (owner
2026-08-14). Inset `box-shadow`, never a real border - a border resizes the
canvas and makes MapLibre re-measure on every toggle.

### Pins on one spot fan out

Two places can share a point: Grimsel and Susten both start at Innertkirchen,
on exactly the same foot, so one pin hid the other and only the "?" badge
peeked out (owner 2026-10-01: "Now you can't easily see the start.
Confusing."). Pins on one spot fan out, every one visible and clickable at
once.

- **Which pins.** Every bottom-anchored place pin drawn as a DOM marker: the
  catalog pins `render()` draws (climbs and every other point layer, the
  pending and removed layers included), the pools' leaf pins
  (`updateConfMarkers()`), and the reveal pin (§12). Cluster bubbles, the
  summit flag, the steepness markers, the town pin and the coverage tiles'
  canvas icons are not pins and stay where they are. A pool keys its leaf pins
  by record and point, so two places of one pool on one point are two pins.
- **The rule.** Pins whose tips land within **12 px** of each other on screen,
  at the current zoom, are one spot. Grouping is greedy in key order
  (`letter:id`, numeric aware): each pin not yet taken gathers every free pin
  within 12 px of itself, and a group never chains on through its members.
  Neighbours come from a 12 px grid, never from comparing every pair. Only
  pins within 80 px of the visible map are laid out. A pin on its own is
  drawn as before.
- **The layout.** The seats ring the mean of the group's tips (the point
  itself when the pins share it). Up to eight sit evenly on one ring, radius
  `max(28 px, 40 px / (2 sin(π/n)))`, so neighbours are 40 px tip to tip;
  the ring is turned so no seat is straight below the point, where a pin's
  body would hide it. A pair sits left and right, 28 px out (Innertkirchen:
  two pins 56 px apart, tip to tip); three sit top, lower right, lower left.
  Nine to sixteen follow a spiral out from the top, clockwise, starting at
  40 px and growing 44 px a turn. A pile of more than sixteen stays as drawn:
  zooming in parts it. Seats go in key order, so a pin keeps its seat between
  renders; a pin `render()` redraws takes its last seat at once rather than
  spreading again.
- **The leader.** From each moved pin's tip to its own point: a 1 px ink line
  over a 3 px paper casing, and a 6 px ink dot with a paper ring on the point.
  It is a marker of its own at the point, slotted in just above the canvas,
  so every pin paints over it, and never a click target.
- **Motion.** A pin eases to its seat in 180 ms; under
  `prefers-reduced-motion: reduce` it moves at once.
- **When.** After every `render()` (filters, scope, view mode, layers), every
  pool update (`moveend`, `idle`), and every `moveend`. One pass per frame at
  most.
- **What stays the same.** A pin's lngLat never changes, only its pixel
  offset (`Marker.setOffset`): a click, `flyToPin`, a deep link (`?item=`),
  the region scope and the item index all answer the true point. The "!",
  clock and "?" badges ride on the pin, keyboard focus and tab order are
  unchanged, and the hover tooltip stands over the moved pin.
- **The halo and the hover ring land on the moved pin.** `highlightAt(ll,
  offset, key)` finds the fanned pin by its `letter:id` (or, with no key, by
  the point) and adds its offset, so a drawer open or a hovered list row rings
  the pin the rider means, with its leader showing where it really stands.
  When several fanned pins share the point and the caller names none, the
  ring sits on the point where the leaders meet. Each pass that moves a pin
  announces `cc:fanout`, and the halo follows (a zoom that parts a group
  takes the halo with its pin).

The geometry is pure (`web/assets/map/fan-out.js`, tested in
`web/tests/js/fan-out.test.mjs`); `pin-fan.js` applies it to the map.

## 6. Selection model: tooltip + drawer

### 6.1 Interaction contract

- **Hover / keyboard-focus** → lightweight tooltip (`name · headline`), hidden
  on map move. The tooltip is non-essential; the drawer is the source of truth.
- **Click / Enter** → the right-side detail drawer (bottom sheet ≤ 820 px,
  §6.6). Map stays visible and interactive. Dismissible via close button,
  Escape, and (mobile) scrim tap / flick. Focus moves into the panel on open
  (`preventScroll`, not onto the close button).
- **Selection halo + centring:** opening a point feature drops a pulsing halo
  at the feature's exact coordinates and calls `flyToPin()` — centre + zoom to
  ≥ 14 with an offset so the drawer doesn't cover the pin (`pinOffset()` in
  `util.js`): `[-200, 0]` beside the desktop drawer, and on a phone (the 820px
  layout flip) straight up into the middle of the half above the bottom sheet,
  which opens at half the screen.
  The halo offset is anchor-aware: `[0,-16]` for bottom-anchored teardrop pins
  (confirmed/curated/pending — the halo rings the icon, not the ground point;
  climbs use the foot vertex), `[0,0]` for centred canvas dots and lines.
  The ride planner's along-the-line list does the same: a row whose pin is
  drawn rings the pin body, a tile dot keeps the ring on the point (owner
  2026-10-15). The ring is 30 px with a 3 px solid orange line, a paper
  casing and a strong glow, so it reads on the light, dark and satellite maps.
  No DOM marker's own class sets a `position` on the map: MapLibre places
  each one with `position:absolute` and a transform, and a relative one sits
  in page flow below the markers added before it, so the hover ring on a town
  card drifted the town pin's 43 px south of its point (owner 2026-10-11,
  Ardennes Bike in Spa). Off the map (the Map key) the ring and the pin take
  `position:relative` through `:not(.maplibregl-marker)`. Pinned by
  `tests/js/marker-position.test.cjs`.
  Routes get the line highlight instead of a point halo. The halo persists
  while the drawer is open; `closeDrawer()` clears halo, route highlight, and
  any corrections overlay.
- **What changes with the zoom (owner 2026-10-08).** All in `icons.js`, set on
  the map container as the map zooms (`syncZoomStyles()`):
  - Our own teardrop pins grow from 62% at z11 (and wider) to full size (30px) at z14
    (`pinScale()`, `--pin-s`; the badges grow with them). A page without the
    map draws them full size.
  - A climb's summit icon and gradient chip show from z11 (`SUMMIT_MIN_ZOOM`,
    class `.cc-z-lt11`); zoomed out, the chips of every climb piled up. The
    summit icon is a drawn flag on a peak, 22 px, set up and to the right of
    the summit with a thin leader line to a dot on the exact point, so it
    covers neither the summit nor the end of the line (owner 2026-10-15), with
    the climb's name and the word in its tooltip and accessible name (owner 2026-10-15: "more of
    an icon flag on top of a mountain, so it takes up less space"; it was a
    dark pill with the word).
  - An OpenStreetMap place waits for its category's icon zoom
    (`iconMinZoom()`: water z11, the rest z12), on a tile and also when it is
    one of our pool rows drawn as a small disc pin (`poolDiscWaits()` in
    `updateConfMarkers()` and `poolPinDrawn()`). A place a list shows (a ride
    check, a route's places) always shows. A count bubble still counts such
    rows, and a bubble that holds one opens at least at its icon zoom, so the
    click never lands on an empty map.
  - The selection ring sits on the pin as it is drawn at this zoom: half the
    height of the pin on screen (`ringOffset()`, `pinElFor()`), following the
    pin as the map zooms. It goes on what the map draws, not on what the
    caller expected: a pin found by its record, or the one pin at the ring's
    point (`pinElAt()`), takes the ring on its body even where the caller
    expected a flat OpenStreetMap dot. A place just confirmed turns from that
    dot into our pin; the pin layout signals a pin drawn or removed
    (`cc:fanout`), and the ring moves onto the new pin (owner 2026-10-17).
  - The coverage icon layers are lifted over every line; Mapillary's `mly-cov`
    line is not one of them (`coverageIconLayerIds()`).
- **Coverage renders as a density heatmap at overview, individual icons from
  z11 (water) and z12 (the rest), no clustering, phantom-free at every zoom.**
  A coverage POI's icon is drawn by its tile `<key>-<cc>-cov` layer (`minzoom`
  `iconMinZoom(key)`); the tiles carry every point complete at z11–14, so the
  icons arrive complete (the layer counts stay the exact total). Below that, a
  `<key>-<cc>-heat` heatmap layer on the **same** source-layer (`maxzoom`
  `iconMinZoom(key)` + 0.75) draws the region's coverage as a smooth density
  surface, built from the tile's thinned z6–10 sample (`coverage-provider.md`
  §4), with the exact `/map/coverage/counts` carrying the precise "how
  much" alongside it. The heatmap holds full until the icons start and fades
  under them, so the map is never empty between the two; our own DOM pins show
  at every zoom (coverage-provider.md §4). The heat colour ramp runs to a deep green at max density (a pale top
  stop would punch white "holes" in a dense single-letter surface). Both are
  scope-filtered exactly per point (`covIconFilter()` for the icons,
  `covHeatFilter()`, scope only, no dedupe/accessibility narrow, for the heat).
  No clustering: a cluster bubble renders at its members' centroid, which can
  sit outside the scoped region, while a heatmap has no centroid to leak; only
  in-scope points contribute density, so a soft feather at the region edge is
  honest rather than a false marker. Tile contract:
  [coverage-provider.md](coverage-provider.md) §4.
- **Selected coverage POI stays visible on zoom-out:** a coverage POI's icon is
  drawn only by its tile `<key>-<cc>-cov` layer, which the z9 minzoom hides
  on zoom-out — so zooming out past z9 with a coverage POI selected would
  leave the halo ringing empty space (the heatmap conveys density, not the
  selected feature itself, so it doesn't fill that gap). A single-feature
  GeoJSON overlay (`cov-sel` source + `cov-sel-icon` layer) redraws the
  *selected* POI's icon on top, independent of the tile minzoom, so it stays
  visible at every zoom (the halo then rings it). `showSelectedCoverageIcon()`
  sets it on open (mirroring the tile icon-image + size ramps);
  `openDrawer()`/`closeDrawer()` clear it.

### 6.2 Registry-driven attribute rows

`CatalogFormRegistry` is the **single source of truth** for which per-type
attributes the drawer shows; map.js keeps no whitelist of its own.

- **Delivery:** `App\Catalog\CatalogSchemaProvider::all()` walks the registry,
  keeps `CatalogField::$display === true` fields in `fields`-then-`addFields`
  order, resolves labels through the translator once at serialize time, and is
  injected as `window.CC_FIELD_SCHEMA = {A: […], …, R: […]}` — **localized per
  request, deliberately kept OUT of the catalog slices** (they are
  locale-agnostic and HTTP-cached; never inflate the cached bulk payload with
  locale-varying data).
- **`display` flag semantics:** intake-only fields (the `name` title field,
  free-text `correction` textareas) are `display: false` and never render as
  drawer data rows; genuine note/"anything to add?" fields stay
  `display: true`.
- **Rendering (`schemaRows(letter, src, id, opts)`):** every declared field
  renders — **flat list, filled or empty, no collapsing** (maximum contribution
  invitation, an explicit product decision):
  - *value present* → a normal row; `multiselect` values render as chips;
    `url` kinds linkify through the same `safeHref`/`links` path as structural
    links (a plain row must never dedup away a linkified row).
  - *`rating` kind* → star glyphs. The kind is **registry-derived**
    (`CatalogSchemaProvider::renderKind()`: any select whose choices are
    exactly `['1'..'5']`), no hard-coded keys in map.js.
  - *unset, item has a real DB id* → a muted **"＋ add" prompt** linking
    `/improve?item=<id>&type=<letter>&field=<key>` (the edit-bridge;
    `field=` is honoured by the wizard as a scroll/focus hint — the wizard-side
    entry-point matrix is owned by
    [moderation-and-contribution.md](moderation-and-contribution.md)).
  - *`opts.fixed`* → an assumed default shown **as a value row** instead of an
    "add" prompt when unset (a stored value wins). Used for unmanned bike
    services (station/pump): the drawer states the implied
    "Opening hours · 24/7" read-only row rather than an add prompt — a stored
    value always wins, and the kind-aware form default (24/7 preselected,
    overridable) is owned by
    [edit-items/D-bike-services.md](edit-items/D-bike-services.md)
    (kind contract: [osm-data-architecture.md](osm-data-architecture.md) §5).
  - *`opts.skip`* → fields a builder renders structurally (e.g. routes'
    difficulty badge, water's structural type/potable rows) are excluded so
    they are never double-rendered.
- **Localized choice values:** each schema field may carry a
  `choices: {canonical stored value → localized label}` map. Stored values are
  **canonical English**; choices translate for display only. A merged
  `VALUE_TR` map serves values rendered outside `schemaRows` (headlines,
  difficulty badge, surface mix).
- **Structural/derived rows stay hand-authored** and are NOT registry
  attributes: Type, Town, Province, Listed, Source, status badges
  ("Proposed · ride it to verify"), the difficulty badge, routes' derived
  Surfaces breakdown (with its estimate method note). A **set** attribute row
  replaces a structural row of the same label (dedup-by-label); empty prompts
  never displace structural rows.
- **Accepted trade-offs:** the surface drawer's Surface/Smoothness rows carry
  no per-row `OSM` provenance tag (provenance shows only on the Source line);
  route `season` renders as chips.

### 6.3 Drawer anatomy

Header: type chip (letter + localized layer label, layer colour), feature name,
"▲ Best of" badge when `f.cur`. Body: photo (main image + thumbnail
strip, opening a slideshow lightbox with ‹ › buttons and ←/→ keys, per-photo
credit linking licence deed + source + author, N/M counter — media rules in
[edit-items/README.md](edit-items/README.md)). The main image sits in a 4:3
frame: a wide photo fills it, and a photo taller than it is wide (`is-tall`,
set by `drawer.js` once the image has loaded) is shown whole on a quiet ground
instead of being cropped, so a statue keeps its head (owner 2026-09-15); or, when the item has a DB id
and no photo, an **add-photo CTA** deep-linking the improve wizard on the
photo step, or, for a live recommended route, its photo form
`/propose-route?route=<id>` (route-domain.md §4.5; none for a route still
waiting for review). The link is `addPhotoHref()` in `assets/map/add-photo.js`. The photo
is only ever what the payload serves: an item's, a road surface's and a
recommended route's `photo` / `photos`, each put through
`PhotoValidator::sift()` on the server (photo-uploads.md §5h) and served from
our own photo store (photo-uploads.md §5f). The front end builds no photo URL
of its own and adds no stand-in: a route with no photo shows no photo; description;
difficulty scale; elevation profile (static SVG, §13.2 upgrades it); gradient
strip; the record rows (§6.2) with per-row method tags where present, a long
unbroken value such as a web address wrapping inside the drawer; freshness
block (state + last-confirmed) for safety/dynamic items; uploader line
(public profile link or "shared anonymously"); the **Source line** — the single
provenance surface, linkifying OpenStreetMap to the object's coordinate query
view and PIVOT to the Géoportail catalogue entry. `srcType` (the item's real
`ItemSource`) overrides the OSM-flavoured headline/source for rider-contributed
items served through bulk-OSM layers.

**Rider-contributed is a set, not a pair.** `isRiderSource()` (i18n.js) owns it:
`user`, `manual` and `scout`, and no drawer writes the test inline: a copy
that forgets `scout` (the provenance a tag dropped while riding carries) would
credit the per-layer OSM fallback on a place OSM has never heard of.
Harvested and derived rows (`osm`/`pivot`/`wikidata`/`auto`) keep their real citation.

**In the set is not the same as sharing the label.** `manual` is a row the
project seeded by hand (`SeedManualCatalogCommand`); it belongs in
`isRiderSource()` so it never falls back to an OSM citation, but it does not
borrow `user`'s label, which would claim a rider added it: `manual` has its
own label, `d_src_manual` "Hand-curated", in five locales. Seeded rows join to no
submission, so they carry no `by` key and never claim *shared anonymously*
either; nothing needs assigning to a curator account for the line to be
honest. `web/tests/js/source-labels.test.cjs` pins the whole chain: every
`ItemSource` case has its own `SOURCE_LABELS` entry, `manual` reads
`D.srcManual` and never `D.srcRider`, and the key exists in controller wiring
and all five locale files.

**The person IS the source; how it reached us is the line beneath.** The Source
line reads *Source · XanderK*, the name itself being the profile link, with the
provenance citation ("tagged while riding, with Scout") dropped to a quieter
line under it. Two lines would make two competing claims (*shared by X* above
*source: Scout*) when between them they answer one question: a rider added
this, and this is how it arrived. A row with nobody to name (anything
harvested) keeps the citation on the Source line itself; a rider without a public profile reads *Source · shared anonymously*.

**Who added it is a line of its own.** A point item has no creator column - the
person is on the submission that minted it - so `CatalogProvider::itemRows()`
joins the earliest `type='new'` submission (via the indexed
`submission.item_id`, never by parsing `source_ref`) and serves `by` / `byName`
/ `byUuid`. `public_profile` is the gate and it fails closed: a rider who has
not made their profile public still yields `by: 0`, so the drawer says *shared
anonymously* rather than nothing at all - the contribution is still a rider's,
and saying so without naming them is what the flag is for. Harvested rows join
to nothing and carry no key; OSM did not share anything with us. The profile
link is `/riders/{uuid}`, because display names are not unique. The bulk-OSM
drawer builders (`osmDrawer`, `waterDrawer`) construct their own
object, so they must copy these keys over explicitly, as they do `srcType`.

Both builders credit an authority row's publisher through the payload's
provider map (`providerOf`, `providerSource`; data-provider-hierarchy.md §7):
the headline's origin word, the Type row's method, a "Listed · Official
registry entry" row and the Source line. A register
row that has no name (RIVM names none) also shows its `town`, so a rider who
finds nothing there has a handle to report it by, beside the share link that
carries the CC-row's id. The Verify row ("cross-check with the regional
utility") is advice for an OSM tap nobody vouches for and is dropped on an
authority row: the register IS the utility's answer.

**Scout is a link.** The provenance label for `scout` ends in the product name,
and it points at `/scout`, the page that explains what it is. Gated on the
item's `srcType`, not on the word appearing in the citation string: a free-text
attribution that happens to contain "Scout" is not a reference to ours. All five
locales keep the brand name untranslated, so one pattern covers them.

**Share sits in the drawer header**, beside the type chip. It is the **icon
alone**: the share glyph means the same thing on every phone a rider owns, and
a word beside it would make a second chip competing with the type chip. Icon-only moves the label to `aria-label`
(and `title`), with the `<svg>` `aria-hidden` so the button announces once. Sharing is something a rider decides the moment
they recognise the place, and the source line is below the photo, the
description and every record row — a scroll away from the name being shared on
any drawer with content. It stays out of the footer action row, which is for
verbs that change data. It copies `?item=<id>`, then `?ref=<osm ref>` for a
coverage POI with no catalog id, and `?feature=<name>` only when neither id
exists. All three are read on load by map.js, which lifts the scope to
the target's own region first (§4.5) so the link opens for a recipient whose
saved scope is elsewhere, and hands the framing to the target itself (§8).

`?ref=` exists because the name is not an identifier. Most OSM scenic views
carry no `name` at all, so the drawer titles them by type and every one of them
is called "Viewpoint": `?feature=Viewpoint` would be a single link for
thousands of separate places, opening whichever the search returned first. The
ref is unique, it is already on the tile, and the guard that accepts
it (`osmRefUrl` / `OSM_REF` in `osm-tags.js`) is deliberately the same
`node|way` shape the detail route requires, so a link that can be shared is
always a link that opens again.

The **slug** exists because an id is unique and unreadable, and a shared link
is read before it is clicked. It is decoration only: `shareQuery` appends it,
the parsers throw it away, and nothing downstream ever sees it. So it cannot
drift out of date, and it cannot change which place opens.

Which name gets slugged is the one judgement call. `f.name` is not it: an OSM
point with no `name` tag is *titled* by its category, so slugging `f.name`
would mint `?ref=node/2348266912/viewpoint` and present our own word as the
mapper's. The drawers therefore set `shareName` only when `p.n` is present, and
`shareQuery` falls back to `f.name` only for a feature with a DB id, whose name
is its own. A name in a script the slug cannot carry (`東京`, `Δελφοί`) folds to
empty and the link is simply the bare id, never a row of hyphens.

Footer actions are per-type:

| Feature | Actions |
|---|---|
| Item with DB id (non-R) | `✎ Edit this item` (`/improve?item=&name=&type=&lat=&lng=`) + `◎ Fix location` (same query + `fix=location`, **only when coordinates are known**) |
| Votable types (`CC_VOTABLE = {climbs, stays, scenic, history}`) with a DB id, while `community.voting_live` | `▲ Vote for it for next season`, a link to the season ballot with the row picked (route-domain.md §8d) |
| Confirmable layers (`CC_CONFIRMABLE` in `community.js`: water, services, hazards, transit, shelter, toilets, scenic, history, stays, climbs, surface) with DB id | confirmation panel (potability / "still here?"), hydrated async; contract in [moderation-and-contribution.md](moderation-and-contribution.md) |
| R route | community panel (rode-it / a link to the season ballot / suggest-a-correction / `⤓ Download GPX` from `GET /routes/{id}.gpx`); contract in [route-domain.md](route-domain.md); riders never get an edit link |
| Pending submission (curators) | moderation card (approve / needs-info / reject, A/R arm-then-Enter keyboard flow) — [moderation-and-contribution.md](moderation-and-contribution.md) |

**Climbs on this route** (route drawer, owner decision 2026-09-15). Under the
route's attribute rows, a route with a DB id gets a section "Climbs on this
route" (`d_route_climbs_h`): every climb (letter N) the route really rides
(it climbs 30% of the line in one go and reaches its top part), in order along
the route, one row each reading `Name · km 112 · ▲ 8.7% avg`, the km being
where the ascent starts. The climbs near the route that it does not ride (it
crosses them, passes their foot, rides them only downhill, or turns off well
below the top) are not here: they are the climbs group of "Along this route"
below (owner 2026-09-30). The rule is the ride check's
(`RouteClimbService::climbsOn()`, route-domain.md §6.4). The km is the
distance along
the route in the rider's unit, whole units (`d_route_climb_at`, `{u} {n}`);
the gradient is the climb's average (`avgGradient`), its headline figure, the
one the climb drawer and hover line lead with. The list is fetched when the drawer opens from
`GET /map/route/{id}/climbs` (the rule and access are in
[route-domain.md](route-domain.md) §6.4), so the cached catalog payload does not
grow. While it is on its way the section shows the drawer's waiting line (the
spinner a Commons photo waits with, `.cc-d-spin` in a one-line
`.cc-d-list-wait`) reading "Looking for climbs on the route…"
(`d_route_climbs_wait`), so a long route whose preview answer is not cached
(about a second for a 248 km route) never looks frozen; the list replaces it, and
a route that rides no climb, or a failed fetch, removes it and shows no section. A route waiting for review (a `?route=` preview, §8) gets the list too,
for whoever may preview it. The rows use the one drawing path: nothing draws a
pin of its own. Click opens the climb through its item-index entry
(`entry.go()`), with the mode lift and "shown anyway" rule of a ride-check row
(§9, `openListedPlace()` in `listed-place.js`), after lifting the scope to the
climb's own region when the scope hides it (`liftScopeForHit`, §4.5); hover
rings the climb's pin at its foot with `highlightAt`. Code: `route-climbs.js` writes the
rows, `bindRouteClimbs()` in `listed-place.js` wires them, and
`hydrateRouteClimbs()` fetches and fills the slot. The ride check's "Climbs on
your ride" (§9) is the same renderer and binder.

**Along this route** (route drawer, owner decision 2026-09-15). Under the climbs,
a route with a DB id shows what is along it, the same lists the ride check
summary shows for an uploaded GPX (§9), run on the route's own
stored line: "In the Commons along the route" (`d_along_route_h`) with the
corridor under it ("Within 250 m of the route", `d_along_route_within`), places
grouped by layer with `km along · m off`, then "Open coverage along the route"
(`d_along_route_cov_h`) with the open-data note. km along is true metres
along the route's line, the same figure "Climbs on this route" gives a climb
foot at the same spot (route-domain.md §6.4). The corridor is the ride
check's default, 250 m (`RideCheckService::DEFAULT_RADIUS`); the route drawer
offers no radius choice. The commons list's climbs group (letter N, the climb
glyph and colour like every other group, in km order, folding after 2 rows
like the others) holds the climbs **near** the route that it does not ride:
km along is where the route comes closest to the climb line, m off the
distance between the two lines, and a row opens and rings the climb's pin at
its foot like any climb row. A climb the route rides is in "Climbs on this
route" above and never here, and a climb is listed by its line only, never
by its stored point (route-domain.md §6.4). No commons place: "Nothing in the Commons within 250 m of this route
yet." (`d_nothing_along_route`). The lists are fetched when the drawer opens
from `GET /map/route/{id}/along` (`RideCheckService::alongRoute()`, access as
for the climbs, route-domain.md §6.4). Until they arrive the section shows the
same waiting line, "Looking along the route…" (`d_along_route_wait`); the lists
replace it, and a failed fetch removes it and shows nothing. One
renderer and one binder serve both drawers: `along-list.js` writes the rows,
`bindAlongList()` in `listed-place.js` wires hover and click exactly as a ride
check row (§9), after lifting the scope to the place's own region
when the scope hides it (`liftScopeForHit`, §4.5). `hydrateRouteAlong()` fetches
and fills the slot.

**Long groups fold** (owner 2026-09-30, both drawers: the route drawer's two
lists and the ride check summary's). Each layer group, in the commons list and
in open coverage alike, shows its first 2 rows (`ALONG_VISIBLE`); the rest sit
folded behind a button, "Show 45 more" (`d_show_more`, `{n}` = the folded
rows), that unfolds them in place and then reads "Show fewer"
(`d_show_fewer`) to fold them again. A group folds only when at least 2 rows
would hide, so a group of 3 shows all 3. The group header keeps the full count
("Water & food · 47"). The button is a real `<button>` at the right end of the
group's header line (owner 2026-09-30), so it stays in one place whether the
group is open or folded, with `aria-expanded` and `aria-controls` naming the folded list; it keeps focus
while it toggles, and folding scrolls it back into view. The folded rows are in
the DOM from the start, so `bindAlongList()` gives them the same hover ring and
click as the visible ones. Code: `alongListHtml()` writes the fold,
`bindAlongMore()` in `along-list.js` wires the button, called from
`bindAlongList()`.

**A picked route stays picked until the rider drops it** (owner 2026-09-16:
"A selected route or a loaded gpx should always stay active also when a user
clicks on a spot in the map themselves. The drawers only close and drop route
focus when they close the drawer by hand with the X button"). Opening the route
drawer holds the route (`holdRoute()` in `drawer.js`). While it is held:

- the route stays drawn as the selected route (`highlightRoute`: full orange,
  the others dimmed), behind ANY drawer the rider opens next: a place, climb or
  coverage point from its own lists, and equally a pin, a coverage icon or a
  town the rider clicked on the map themselves. The map flies to that place and
  the route line stays on the map;
- its listed pool places are leaf pins, never folded into a count bubble
  (`setListedPlaces(keys, 'route')` in `osm-pools.js`, run when the list
  arrives, not when the drawer opens; the ride check lists under its own owner
  and a place either lists stays a leaf, `mergeListed()`). Only the pools whose
  listed places changed have their clustered source re-split
  (`listedLettersChanged()` in `ride-places.js`): each `setData` makes the map
  re-render, so the same set again, or letting go of a route whose list never
  arrived or listed nothing, touches no source;
- **every** drawer opened over it starts with a **‹ route name** button back to
  the route and its lists, whether the place came from one of its rows or from
  a tap on the map (`routeHoldReturn()` in `drawer.js`, from the held route's
  own name). The route's own drawer gets none: a record offers no step back to
  itself.
- a place opened from a ROW also carries a one-step hop (`setDrawerHop`, the
  hop carries the route id), which shows only while that very place is on
  screen, keyed by its `letter:id` or, for an open coverage point, `letter:ref`
  (`drawerPlaceKeys()`). The nearest step back wins: the hop, then the held
  route, then a loaded ride's "‹ Ride summary" (`pickDrawerReturn` in
  `ride-places.js`, §9).

Three things let the route go (`letRouteGo()`): **closing the drawer by hand**
(the ✕, the scrim, Escape, the phone sheet swiped away, all of which are
`closeDrawer()`), **picking another route**, and the ride summary taking the
map back. The highlight is cleared and the listed places cluster again
(`releaseRouteList()`), the way Clear releases a ride, and the same moment
gives the rider back a scope that was lifted to reach the route
(`restoreHitScope()`, §4.5). `keepsRouteHold()` in `ride-places.js` decides,
and it is asked about the route alone: it is given no list and no keys, so no
place can drop a route by not being on one of its rows. A new record opens
scrolled to its top, so the return button is in view.

**No id ⇒ no edit/add links**: the edit-bridge only ever binds to a real DB
item id — a name-slug guess is never a faithful target.

**No R ⇒ no add links either.** An empty registry row offers "＋ add" only for
letters `/improve` can bind (`IMPROVABLE_LETTER` in `drawer.js`
`schemaRows()`). R is not one: a route is a curated composition, not an atomic
map feature, and `/improve` refuses `type=R` outright (route ids and item ids
collide; [edit-items/R-quality-rides.md](edit-items/R-quality-rides.md),
"Editable: no, curator-only"). The same rule keeps "Edit this item" off a
route drawer and sends a route's photo prompt to `/propose-route`
(`add-photo.js`).

What a rider gets instead is the drawer's **correction box**: picking "A
detail is wrong" offers a field picker and that field's own value widget,
prefilled from the route, and sends a moderated correction rather than an edit
(route-domain.md §7.1). A curator of that route's region also gets a small
drawn edit icon linking to the route's form on the Routes desk, from
`CC_IS_CURATOR` / `CC_MOD_REGIONS` on the map page and never from the catalog
payload, which is publicly cached (catalog-data-model.md §9.1).

**Async hydration:** the drawer HTML lands synchronously; "Recent changes"
(`/map/item/{id}/history`), route community state, and confirmation counts are
fetched after, each race-guarded (a bumped request token drops stale
responses) and silent on fetch failure — enhancements never block the drawer.
Empty history renders nothing ("no changes yet" is silence, not a section).

**Closed by default** (owner 2026-09-30). The history shows as one "Show
changelog" link (`d_show_changelog`, a plain link in the drawer text colour, not a call to action, so no border; underlined on hover and focus; `data-hist-toggle`,
`aria-expanded`); pressing it opens the clamped list in place and the button
reads "Hide changelog" (`d_hide_changelog`). The full log opens from a "Full
log ↗" button (`d_changelog_all`, `data-hist-all`) at the end of the open list.
`web/tests/js/drawer-changelog.test.mjs` pins both.

**The full log.** In the drawer each change is clamped to two
lines, which is right there - one long description edit would otherwise push
everything below it off the screen - but clamped is not the same as
unavailable: a rider reading *"View from 'Zuiderdijk' left The Markermeer
and…"* cannot tell what was actually changed (owner-reported 2026-08-14). So
"Full log" opens a native `<dialog>` titled "Recent changes" with every change in full and nothing
clamped. Native, so Esc, focus trapping and the backdrop are the platform's
rather than ours; rebuilt on each open from the rows last rendered, so it costs
no second fetch and cannot show a stale log. It carries `margin:auto`
explicitly: a modal `<dialog>` is centred by that UA rule, and the `*{margin:0}`
reset at the top of `map.css` would take it away and pin the panel to the top
left.

Every change, in the dialog and in the drawer list alike, uses the **moderator
cards' from-to treatment** (`.cc-mod-was` / `.cc-mod-now`): the old value struck
through and quiet, the new one in the site orange. One vocabulary for "this
became that", wherever a reader meets it.

### 6.4 Drawer accessibility

- Empty-state styles meet **WCAG AA ≥ 4.5:1** on both chrome themes:
  `.cc-d-rec li.empty .k` and `.cc-d-add` both read the chrome token at
  `rgb(var(--chrome-fg) / .72)`, above the `.65` contrast floor (§4.6; values
  in `web/assets/styles/map.css`). Empty-vs-filled
  state is carried by **row content** (a value vs a "＋ add" link), never by
  dimmed contrast/colour alone.
- Interactive drawer links get `:focus-visible` rings
  (`2px solid var(--trail)`).
- **`◎` is the shared location glyph** (drawer Fix-location and the wizard's
  change-location button) — unicode, not emoji (Chrome emoji rendering is
  unreliable; same precedent as the SVG flags decision).
- Drawer structural strings localize via `CC_I18N.d` (the `map.d_*` keys); all
  lookups keep English fallbacks.

### 6.5 Town / place card

`openPlace(name, meta)` renders a place card in the same drawer: place type
chip (City ◉ / Town ◎), the town's own text (below: fetched per language by
its OpenStreetMap element, which a Photon hit and every `CITIES` town
carry as `meta.osm`; a pasted coordinate has none and shows no text), and
**"In the Commons nearby · ≤ 5 km"**: every indexed item within 5 km, grouped by letter,
nearest-first within each group. **A · road-surface segments are excluded**
(corridor data would flood the card). **The card lands on the town itself**
(owner 2026-09-21): `flyToPlace()` centres the town in the part of the map
the drawer leaves free (`pinOffset`, the same framing `flyToPin` gives a
catalogue pin) at `TOWN_ZOOM` = 14, fixed rather than "at least", and
**the site's own pin stands on the point**: `showTownPin()` drops the mark
from `assets/brand/logo-mark.svg` (the ink pin with the spoked wheel,
`assets/map/town-pin.js`, `.cc-town-pin`, the reveal pin's pulse under it) as
a bottom-anchored marker, cleared with the reveal pin when the drawer closes
or another one opens. It stands above every pin (owner 2026-09-28), as do the
hover halo and the reveal pin: `.cc-town-pin,.cc-highlight,.cc-pin.reveal`
carry `z-index:3` in map.css, where ordinary pins carry none and stack in the
order they were added; map popups sit above at `z-index:4`. A nearby row's
halo may sit a drag away from that framing. Hovering a row pulses an anchor-aware halo (`hlOff`, §6.1). A pulse over empty map
in Curated mode is intentional — it locates items whose dots the mode filter
hides. Route drawers link their towns (`Starts at` / `Towns on route`) to the
same card.

**What Wikipedia and Wikidata know, fetched on first open.** Owner
(2026-09-07): "the first time a town is shown in the drawer we see a spinner
and it fetches text and images from wiki", the way the coverage photo already
does, "and of course cycling related knowledge for that town". A Photon hit
carries the element ref Photon named
(`osm_type`+`osm_id`, `search-ui.js`), and a card opened from one shows a
spinner slot that polls `GET /map/town/{node|way|relation}/{id}?lang=&lat=&lng=`
(`TownController`, no-store, the coverage photo's poll and admission budgets).
The first reader claims a `town_summary` row for (ref, language) and queues
`ResolveTownSummary`; its handler makes four server-side, identified requests:

1. OpenStreetMap, the element's `wikidata` tag (`OsmElementApi`). No tag: an
   answered, empty row. Kept, so nobody asks twice.
2. Wikidata `wbgetentities`, the page titles in the reader's language and
   English (`CommonsApi::entities()`).
3. Wikipedia REST `page/summary`, the first paragraph, plain text, clipped at
   a sentence near 700 characters (`CommonsApi::pageSummary()`). The reader's
   Wikipedia wins when it has the page; English is the fallback;
   `page_lang` records which was served. Text is CC BY-SA 4.0 and the card
   says so beside the "Wikipedia ↗" link.
4. Two Wikidata claims, `wbgetclaims` each (`CommonsApi::townFacts()`, owner
   2026-09-08): inception (P571) and the newest dated population (P1082, by
   its point-in-time qualifier; a preferred-rank claim wins a tie; an undated
   count, or one older than `CommonsApi::POPULATION_MAX_AGE_YEARS` (25), is
   dropped). Shown as a two-line list above the paragraph, "Founded · c. 1200"
   and "Inhabitants · 565,039 (2024)", each line only when the sources have
   it; Antwerp has no inception anywhere. Precision travels with the
   year: century and decade precisions (7, 8) read "c.", finer ones read the
   year, and a negative year reads "BC" in the reader's language.
4a. **The inhabitants line falls back to Wikipedia's infobox**
   (`CommonsApi::infoboxPopulation()`), on the article the reader is already
   being shown, and only when Wikidata returned no count at all.

   **Why this shape** (measured 2026-09-12). A survey of 100
   OpenStreetMap places carrying a `wikidata` tag, ten per country across ten
   countries on five continents, stratified two cities / four towns / four
   villages:

   | source | all 100 | villages |
   |---|---|---|
   | Wikidata, as the card used it | 66% | 47% |
   | with Wikipedia filling the gap | **89%** | **82%** |
   | GeoNames instead of Wikipedia | 76% | 55% |

   Three findings decided the shape. First, **the 25-year gate is not the
   problem**: only 3 places in 100 were blocked by it, while 30 had no P1082
   at all, so the gate stays. Second, **GeoNames was rejected**: it barely
   moves villages, and it disagreed with Wikipedia on a third of the places
   where both had a number, its snapshot not being refreshed per
   municipality. Third, **Wikidata must keep winning when it has an answer**,
   because the two sources do not always count the same thing: Rwandan
   districts and their namesake towns appear under one name, 319,141 against
   82,797, and a fallback that could overrule the structured value would put a
   district's headcount on a village card.

   Eight of the hundred have no population in any source, half of them in
   Rwanda, where only 34 places in the whole country carry a Wikidata link,
   and some Dutch villages, whose articles have no infobox at all. National
   statistics offices would be the source that fills them.

   The read is section 0 of the rendered article, not the wikitext: de
   holds its number in a `Metadaten Einwohnerzahl` template and nl and ja pull
   theirs from Wikidata, so only the rendered table has the resolved figure in
   every language. Three shapes it must survive, each a trap for a naive
   reader: a label that stacks a count and a density over one cell
   (nl), `Kaufkraft je Einwohner` sitting above `Einwohner` (de), and a
   `Population (2021)` header whose number is on the `• Total` row beneath it
   (en). Failure costs the card its inhabitants line and nothing else.

4b. **The recommended routes that pass through the town** (`TownRoutes::near()`:
   "the Westfriese Omringdijk for Hoorn, the Great Divide for Banff"). Ours,
   not Wikidata's: the race list below says what
   happened here, this says what a rider can ride from here, and finding it
   needs geometry rather than a claim. Served rows within
   `TownRoutes::THROUGH_M` (1 km) of the town's OpenStreetMap node, nearest
   first, six at most, each linking to `/map?route=<id>`.

   Read fresh on every open, never cached into `town_summary`: that row is
   keyed by (ref, language) and settled once, which is right for a Wikipedia
   paragraph and wrong for a layer riders add to, where a route proposed today
   would wait behind a cache with no expiry. One index scan on a table of
   thousands. The radius is measured from the node at the town's centre, so it
   is loose enough to take in a bypass along the edge and tight enough to stop
   before the next village.

5. The Wikidata query service, once: every cycling race or route that starts
   (P1427), finishes (P1444) or passes (P2825) here, grouped by the race its
   editions are instances of and kept only when that race is a kind of cycling
   race, which is what drops the generic "plain stage" rows. An edition that
   is part of a bigger one (P361) groups under that one's race instead, when
   that is a stage race, a Grand Tour, a world championship or a national
   championship: the men's, women's and under-23 road races of the 2021
   Worlds are one line, counted as one edition, and a Tour de France stage
   reads "Tour de France, a stage starts here" (owner: "you can combine
   these, they are all the same year"). A season series such as the UCI World
   Tour is not such a parent, so a Tour of Flanders stays itself. Every discipline
   counts: the sport is any subclass of cycle sport (Q53121), so road, gravel,
   mountain bike, cyclo-cross, track and BMX all qualify (owner: "not only road
   cycling"). Signed cycling routes (Q102307360) and mountain biking routes
   (Q71716093) that name the place list as themselves, though few carry start
   or end points on Wikidata: the Great Divide has none, so Banff shows no
   route yet. An edition's year is its point in time (P585), or its start
   time (P580) when it has none, as a multi-day race often does; a race with
   no year at all reads "2 editions" and says nothing about "last" (owner
   2026-09-28, Den Helder). The card repeats what Wikidata says: its 2005
   Eneco Tour names Den Helder as start, where that edition started in
   Mechelen, so Den Helder reads 2 editions until Wikidata is corrected.
   Labels and links come from one more `wbgetentities` batch. The
   card shows up to eight, newest last edition first, as "Tour of Flanders,
   starts here, 21 editions, last 2025". This arm failing costs the town its
   list, not its paragraph; the query service is the slowest of the four
   (seconds for a big town, 45 s cap).

The photo is the P18 path every scenic POI takes (`ResolveWikidataImage`,
then Commons, then our own storage, never a hotlink): the handler claims the
QID when it has a continent, and the endpoint reports the photo's state beside
the text, so the paragraph shows as soon as it is there and the picture lands a
few seconds later through a second bounded poll (`watchJson` in
`commons-photo.js`, the generalised coverage-photo poll).

**Report it, and write over it (owner 2026-09-08: "there should be an
exclamation mark so people could report the text").** The card's credit line
ends in a small "!" that opens the one report door, `/report/town/node-59518`
(`ReportTarget::Town`, id = the element, never a language: the report is
about the town). It lands on the reports desk like every other kind, and the
desk's "open target" link goes to the curator's pen, `/moderate/town/{type}/{id}`
(`ModerateTownController`): one box per language this deployment serves
(`App\Routing\Languages`, dev-environment.md §7 i18n), the fetched paragraph
shown above it, save per language; a save for any other language is refused. Saving calls `TownSummaryRepository::overrideText()`:
the row becomes answered, `edited_by`/`edited_at` are set, and from then on it
is LOCAL, "we can't connect to online anymore": the fetch never claims an
answered row, and any future refresh sweep must skip `edited_at IS NOT NULL`.
The endpoint carries `edited: true` and `derived`, the box's "Based on the
default Wikipedia text" tick (offered where the row has an article,
checked while the box starts from it): adapted, the card's credit reads
"Edited by our curators, after Wikipedia CC BY-SA 4.0" (a rewrite of CC BY-SA
text keeps its attribution; the Wikipedia link stays); written fresh, "Written
by our curators, CC BY-SA 4.0" with no Wikipedia link. The pen is limited to towns inside the
curator's areas (where the town lies: `town_place`, read from OpenStreetMap,
moderation-and-contribution.md §3.1b); a curator of another region, or a
limited curator for a town in no region, gets the proposal form below. Pinned by `ModerateTownControllerTest`
and `PlaceTextProposalTest`.

**Anyone signed in can suggest the text (owner 2026-09-30).** The credit
line (`.cc-city-links.tc-line`) ends in the region page's two ringed icons
(`townActionsHtml()` in `town-text.js`, the markup of
`partials/_text_credit_actions.html.twig`, styled by `styles/text-credit.css`,
[moderation-and-contribution.md](moderation-and-contribution.md) §3.1b): the
"!" labelled "Report this text" to `/report/town/{type}-{id}?name&from`, and
a pencil labelled "Edit this text" to the proposal form
`/town/{type}/{id}/text?lang&name&lat&lng&from`. A card with no text has no
credit line, so it carries one plain link to the same form instead, "Write a
text for this town" (`townAddHtml()`, `.cc-town-add`); there is no sentence
beside either (owner 2026-10-01). A visitor, told apart by the riders'
confirm token the page carries, goes to `/login?_target_path=` that form:
the pencil is labelled "Sign in to edit this text", the link reads "Sign in
to write a text for this town". The form quotes the current text read-only and starts with an empty
box ([moderation-and-contribution.md](moderation-and-contribution.md) §3.1b). The proposal is a `text`
submission in the one queue, filed in the region the town lies in, approved by
a curator of that region, and on approval it becomes the local text for that
language exactly as the pen writes it
([moderation-and-contribution.md](moderation-and-contribution.md) §3.1b). The
endpoint then also carries `editedBy: {name}` when the writer is not the
approving curator. The approving curator decides whether the Wikipedia
credit stays (`derived`, [moderation-and-contribution.md](moderation-and-contribution.md)
§3.1b): kept, the Wikipedia link and "Edited by {name}, after Wikipedia CC
BY-SA 4.0"; dropped, no Wikipedia link and "Written by {name}, CC BY-SA 4.0"
(`townCitesWiki()` in `town-text.js`; a missing flag keeps the credit). The
credit names the writer, not the approving curator (owner 2026-10-01). A local text stands
without a Wikipedia page ("Written by ...", no Wikipedia link), so a town Wikipedia has
nothing on can still be written about. The endpoint never records where the
town lies: the reader's `lat`/`lng` place the routes near it and pick the
photo's bucket, nothing more. The point that decides a town text's region is
read from OpenStreetMap by the server (`town_place`,
moderation-and-contribution.md §3.1b), and the text form's link carries no
point either. Pinned by `tests/js/town-text.test.mjs` and `TownControllerTest`.

Every town takes this one path, the `CITIES` towns of the demo rides' town
links included, so every
town text can be reported and rewritten. Each `CITIES` entry is
`{t?, ll, osm}` and nothing else. `osm` is the place element a Photon search
for the town returns, checked on the OpenStreetMap API for its name and a
`wikidata` tag (the resolver's only way in). Where Photon's first hit has no
`wikidata`, the entry takes the element that does: Sankt Vith is the town
relation Photon returns for "Saint-Vith" (`relation/2433430`), Chevron its
village `place` node (`node/737588485`, the relation's `admin_centre`). `ll`
is the town's point. Pinned by
`tests/js/town-quick-picks.test.mjs`. No page,
no races, no photo are answers, recorded; only a source that did not reply
releases the claim so a later reader asks again. Pinned by
`ResolveTownSummaryHandlerTest`, `TownControllerTest`, and the `watchJson`
cases in `tests/js/commons-photo.test.mjs`.

### 6.6 Mobile snap sheet (≤ 820 px)

Three resting states: **peek** ≈ `7.5rem` (handle + title, map fully
interactive), **half** ≈ `50svh` (**every drawer-open path lands here**),
**full** = the sheet's natural height capped at `80svh` (`max-height` on
`.cc-drawer`; peek is the `--peek` custom property, half/full are the
`.open`/`.s-full` resting transforms — all in `web/assets/styles/map.css`).
Rules:

- Content scrolls **only at full** (`overflow: hidden` below); below full any
  vertical drag moves the sheet; at full a downward drag while
  `scrollTop === 0` grabs the sheet (scroll↔drag hand-off).
- Release snaps to the nearest state, velocity-weighted; a fast flick skips to
  the neighbouring state in its direction; a downward flick from peek — or
  dragging well past peek — dismisses. `touchcancel` re-settles on the last
  resting state. Drags start from the sheet's *actual rendered transform*
  (retracted-URL-bar-proof), and short drawers anchor at the bottom
  (`max(0px, …)` resting transforms).
- Scrim shows **only at full**; below full the map above the sheet stays
  interactive (tapping another item re-fills the drawer — accepted).
- The grab handle is a real `<button>` (localized `aria-label`): Enter/Space
  cycles half ↔ full; Escape closes.
- Desktop (> 820 px): side panel, none of this code engages. The map only
  `resize()`s at the 820 px layout flip.

## 7. Search

### 7.1 The unified item index

One deduplicated client-side **`ITEM_INDEX`** (built by `buildItemIndex()`,
`item-index.js`) covers every served catalog item of the regions the map holds
exactly once, across all pools: `CATALOG` features (curated
climbs/hazards/routes/pending) first, then PIVOT stays, then every pool of our
own items **including water** (whose dot layer registers outside `OSM_BULK`
and must be appended explicitly). OpenStreetMap reference points are not in
it: they are searched live through `/map/coverage/search` and listed near a
town through `/map/coverage/nearby` (coverage-provider.md). Both the search
dropdown and `nearbyItems()` consume the index. Dedup, two passes:

1. **letter + id** — the deliberate PIVOT→OSM stays concat means concat'd
   features share ids; first entry wins.
2. **cross-source physical doubles** — same letter + normalized name
   (diacritics-folded slug) within **100 m** keep the earlier entry; build
   order makes that curated/PIVOT over a raw OSM import.

**Unnamed POIs** (most water taps, many shelters) index under their type label,
flagged `unnamed`: listed and highlightable in place cards and ride-check rows,
**excluded from the text-search dropdown** (nothing to text-match), and
**exempt from the name-proximity dedup** (two real taps 80 m apart share the
fallback label).

Entries carry `hlOff` (halo anchor offset, §6.1) and a `go()` opener; pending
entries carry the submission id so a moderation decision drops them from both
the index and the dropdown.

The index covers the regions the map holds (catalog-data-model.md §9.1), and it
is rebuilt each time a region lands (`__ccApplyCatalog`). The dropdown takes its
list from the current index on every search (`searchIdx()` in `search-ui.js`),
so a region loaded by a new scope is searchable at once. With the reach on
Everywhere, our items beyond the regions held come from `/v1/search?q=` (the
public API, public-api.md §2.2): up to 30 hits, deduplicated against the index
and against the coverage search's own hits of our items (its curated arm names
the item as `itemId`; `search-dedupe.test.cjs`), each naming its region by slug.
A row's right column says where the place is when the search knows it (a
coverage hit's region), else its category: the group heading already names the
category, and five castles can share "Château Gaillard". A long name wraps to
two lines, and the full name and region are the row's tooltip. Returning to a
search box that still holds a query (after picking a hit, or after the panel
closed) runs it again, so the list comes back without retyping
(`search-rows.test.cjs`). A scenic or history row shows its kind's glyph (a
castle, not the category's temple front). A coverage hit that is our own item
(`itemId`, with its region id `rid`) opens that item, loading its region first,
never an OSM view of it with an extra icon over our pin. The OSM coverage discs
size by `DISC_SIZES` 0.6 / 1.05 / 1.37 at z11 / z13 / z18 (`SIZE_ZOOMS`;
the lowest stop where the icons start, so they are small zoomed out to a town
and its villages), the drops by `DROP_SIZES` 0.66 / 1.15 / 1.5. The DOM disc pin (`.cc-pin.disc`) is
drawn in the tile icon's own 24-box units at the same ramp: `discScale()` sets
`--disc-s` on the map container as the map zooms, and the disc, its glyph and
its "?" take the tile's sizes and positions in those units. One OSM point looks
the same in both renderers at every zoom (`marker-grammar.test.cjs`). A hit of any of our layers is kept, climbs (N)
and routes (R) as much as the pool kinds: its layer is found by letter in
`CATALOG` (`layerOfLetter()`), not in `LETTER_KEY`, which names only the
OpenStreetMap pools and dropped every worldwide climb (owner 2026-10-02,
Mortirolo). Picking one lifts the scope to that region,
loads it (`window.CCCatalog.ensureRegion()`) and opens the place, or the route,
from the rows it brought.

**The result list takes the panel's empty space, and no more** (owner
2026-09-28: "use the empty space", then "now it goes too far down"):
`.search-res` is 300 px high at most (map.css), and `fitResults()` in
`search-ui.js` adds whatever the drawer body leaves unused below its last
section, measured each time the list opens and on resize. A long answer fills
that space; the Region section below never leaves the screen for it; a short
answer takes only its own height.

**Routes are the rider's to add** (owner 2026-09-28). A "Routes" checkbox
sits above the "Everywhere" chip in the search head (`#searchRoutes`,
`map.search_routes`): a checkbox because it adds to the list, where the chip
moves the search. The two stack in `.search-chips` and the heading aligns to
the top beside them, so it keeps its width for the area name. Unticked until
ticked, the choice remembered in this browser (`localStorage`
`cc-search-routes`; blocked storage means unticked). Unticked, route rows leave
the results the map holds; ticked, they stay, and the worldwide lookup asks
`/v1/search?routes=include`. It never hides anything else. While it is ticked,
the example in the empty search box names routes too
(`map.search_placeholder_routes`: "A climb, town, viewpoint, route…").

**Where the search looks is one gate** (`search-gate.js` `searchGate(scope,
reach)`, owner 2026-10-11: a search in North Holland listed Spa, in Belgium,
with the reach off). Every source of rows asks it: the map's own items (by
region id), the Photon request and its answer (§7.2), the coverage search (the
scope's `rids`/`cc`, §4.5), the server's `/v1/search` (asked only with the
reach on) and the scope rows (inside the country on the map). The search box
has no list and no scope test of its own. With the reach off nothing outside
the scope is listed; with it on every source looks everywhere. Pinned by
`tests/js/search-gate.test.mjs`, which runs each source against North Holland
with a Belgian row.

### 7.2 Any-town place search — Photon policy

- **Photon (komoot), never Nominatim, for type-ahead**: Nominatim's usage
  policy forbids autocomplete. **And nothing else calls Nominatim either**:
  the region boundary is our own endpoint. Distributed browser calls could
  never honour a per-application rate cap; the only way to respect the policy
  at scale is to need it zero times. Photon's host is in the CSP
  `connect-src`; Nominatim's is not, because there is nothing to allow.
- Debounced (350 ms; the local index re-ranks at 150 ms, both `setTimeout`
  constants in `search-ui.js`), ≥ 3 chars, one in-flight request
  (stale ones aborted), bbox-biased to the region, filtered to place types
  (`place:city|town|village|hamlet|municipality`), capped at 6. Photon is
  the only source of town rows: the search keeps no fixed town list.
- **Names in the reader's language** (owner 2026-09-07). Photon takes `lang`, and speaks only `default`,
  `de`, `en` and `fr`; `util.js photonLang()` maps the page language to one
  of those, and every language Photon lacks (nl, es) gets `default`, the
  place's own `name` tag, which is "Antwerpen" for a Dutch reader and
  "Anvers" for a French one. The town card, its Wikipedia lookup and the
  drawer title all carry that name. Pinned by `tests/js/photon-lang.test.mjs`.
- **Failure mode: silent degradation** to the item index: no toast, no
  error state, no "place search unavailable" row (see Open questions).
- **Scoped to the active country.** Photon results filter to the scope's
  country (`CCScope.photonParams()`: `properties.countrycode` is the precise
  gate, the bbox the coarse pre-filter, dropped for a box that crosses the
  antimeridian, §4.5a) to kill cross-border near-spellings. With the search
  reach on Everywhere (§4.5) Photon goes unscoped.
- **The planner's start search** asks Photon for streets too
  (`layer=street` beside the town layers, [route-planner.md](route-planner.md)
  section 4.1): Photon indexes every named OpenStreetMap object, streets
  and addresses included; the map search keeps to towns by choice.

### 7.3 Dropdown presentation

Grouped and scrollable: **Places first** (Photon's towns),
then items grouped by catalog letter (A–G, N–R) with colour chips, **total cap 30**
(`CAP` in `search-ui.js` `runS()`). Prefix matches rank above substring matches. The
flat `sMatches` list preserves display order so keyboard navigation
(↓/↑/Enter/Escape, `role="combobox"`/`listbox`) is untouched by grouping.

**IME rule (hard-won):** `aria-expanded` is written **only on real open/close
transitions, never per keystroke** — mutating an attribute of the element being
IME-composed restarts composition on Android Chrome, re-anchoring the caret at
0 and reversing typed text ("spa" → "aps").

### 7.4 A pasted coordinate pair

Right-click on the map copies the spot as `52.367612, 5.239157`
(`initCoordPopup`, map-init.js). The search box reads that same text back, so
the two halves of one gesture meet: copy a point, paste it anywhere, get back
to it.

**Add here from the map.** For a signed-in rider the same popup lists every
place type under "Add here", in the Contribute page's order: road surface,
water and food, public toilets, bike services, hazards, getting there,
shelter, climbs, where to sleep, scenic views, history and culture. Each is a
plain link to that type's add form at the spot:
`/improve?type=road-surface&mode=add&lat=52.656464&lng=5.142613&z=15`. A
point type opens with its pin there, ready to drag; a road surface or a climb
opens with the map there, to tap. The zoom is the map's, and at least 14, so a
road can be tapped at once. The list comes with the page (`window.CC_ADD_HERE`,
the types' own labels, `addHereHtml()` in `assets/map/add-here.js`); a visitor
gets none, as the forms need an account. A right-click a place or a ride took
first shows no popup.

- **One parser, no second copy.** `web/assets/contribute/coords.js` registers
  `window.Cc.parseLatLng` / `formatLatLng`; the map page loads that same
  classic script (as it already does `contribute/media-upload.js`) and
  `search-ui.js` reads it off `window.Cc` at call time. Accepted forms are the
  wizard's (moderation-and-contribution.md, place-search bullet): `lat, lng`,
  space- or `;`-separated, `52.3676°N 5.2392°E`, `N52.3676 E5.2392`, and
  `geo:` / `@` prefixes. Latitude must be −90..90 and longitude −180..180.
- **The order written is the order read.** A bare pair is latitude first. A
  lat/lng swap is never guessed, because `5.239157, 52.367612` is a real point
  at sea and a wrong guess drops the rider in another country. Only a
  hemisphere letter may reorder the pair.
- **A pair never reaches the network.** `runPhoton()` and
  `runCoverageSearch()` return early on a parsed pair and abort whatever is
  still in flight, so a name lookup started one keystroke earlier cannot land
  its towns on top of the point.
- **Presentation.** One row in its own `Coordinates` group at the very top,
  above Scopes, labelled with the six-decimal normalized pair and
  "Go to this point" (`d_coordinates`, `d_go_to_point`). The row carries no
  community tier tag, and the widen / "Search everywhere" row is suppressed: a
  wider reach cannot add a hit to a point that is already exact.
- **The card says "Coordinates", not "Town".** `openPlace()` takes
  `meta.point`, which swaps the badge glyph and colour; the colour itself is
  `COORD_COLOR` in util.js, read by both the search row and the card so the two
  cannot drift apart.
- **Picking it is `openPlace()`**, the same opener a geocoded town uses: the
  camera flies there, the place card lists what the Commons holds nearby, and a
  point outside the current scope widens transiently (`persist:false`, §4.5).
  The rider named the coordinate, so it is never filtered away by scope.

Pinned by `tests/js/coord-search.test.cjs`.

## 8. Deep links

Handled in the map `load` handler; all query-param based (no hash state — §13.1
is the pending permalink contract).

**A link to a place taken from OpenStreetMap opens that point.** The region
data holds the rows the Commons added to; a row taken as it is from
OpenStreetMap is drawn as its OpenStreetMap point, so `?item=<id>` finds no
catalog row for it. The page then names the row's reference
(`MapController::itemLinkRef()`, `window.CC_ITEM_LINK_REF`, only for a served
`source = 'osm'` row with a `node/` or `way/` reference) and the map opens it
as a `?ref=` link would: drawer, pulsing halo, scope lifted to the point
(owner 2026-10-03).

**A link whose target is gone says so.** When `?item=`, `?pending=` or
`?route=` resolves to nothing on this map (the row was retired, merged, or the
link came from another environment where ids differ), the map shows the toast
"This place is no longer on the map." (`d_link_gone`) instead of silently
opening the rider's own area. Keeping ids stable across a provider refresh and
a fallback point in the link are open work (docs/TODO.md).

**The target's own framing is the last word, and the scope lifts to its region,
not to its country.** Every link below resolves its target first, then lifts the
scope when the rider's scope would not draw it (`liftScopeForHit`, §4.5: the
target's own region, transient, given back when the drawer closes), and only
then frames it: a point lands at its own zoom clear of the drawer (`flyToPin`
with `pinOffset`), a line or an area is framed with `drawerFitPadding`. The lift
**claims the camera** for that one scope change (`keepCameraForNextScope()`,
read as `applyScope`'s `keepCamera`), and claiming it means two things:

- **The scope does not fit to its own box.** A scope change repaints two frames
  late (`drawScope()` waits for two `requestAnimationFrame`s so the busy line
  can paint before the freeze), so its `fitBounds` would land AFTER the
  target's and show the whole region instead of the place in it.
- **The scope does not DRAW until that framing has landed** (`drawScope()`
  waits for the map's `moveend`, or `CAMERA_WAIT_MS` = 1400 ms for an opener
  that moves no camera at all). Drawing a scope holds the main thread for about
  a second; an ease started before that loses every frame it had, because the
  animation's clock runs on while nothing renders and the map draws only the
  final position (owner 2026-09-16: "it teleports"). The flight runs on the
  OLD scope's layers, which are cheap because they are
  the ones already drawn, and the busy line names the region being drawn while
  it flies.
- **A hop onto ground the map has never drawn is CUT, not panned**
  (`moveCamera()` in `map-init.js`, decision in `camera-hop.js`). A map
  animates over the tiles it has, and it only ever fetched the ones for
  viewports it has actually drawn, so a long first hop would slide for a
  second over the style's background colour. **No arc shape fixes that.** A
  flatter arc (`flyTo`'s `curve` / `minZoom`) keeps the camera at higher zooms,
  where the same 270 km corridor needs MORE tiles and none of those are cached
  either; zooming further out needs low-zoom tiles the session never fetched;
  prefetching the whole corridor first buys the pan at the price of seconds of
  nothing happening after a click. So the rule is to animate when there IS map
  under the move and to cut when there is not:
  - **near** (animate): the camera moves no further than the width of what is
    on screen, and the target does not zoom out to more than four times the
    ground now on screen (`hopIsNear`, thresholds `reach` 1 and `spread` 4).
  - **far** (cut): the canvas fades out over 180 ms, `jumpTo`, and fades back
    in on the first frame drawn where it landed (`CUT_DARK_MAX_MS` = 900 ms as
    the floor under a map that never paints). The fade hides the TRANSITION,
    never the loading: waiting for `idle` instead would mean seconds of dark
    on a first visit.
  - At a 1391 px map, Friesland to a route near Liège is a 269 km move against
    a 234 km viewport, so it cuts; Friesland to Groningen is 62 km and a pin
    in the town being read is under a kilometre, so both animate.
  - Every camera move the app makes goes through this door: `flyToPin()`,
    `fitMapTo()` (which asks `cameraForBounds` for the camera without moving,
    so the padding is already baked into centre and zoom) and `moveCamera()`
    itself. `prefers-reduced-motion` drops the fade, not the cut: the cut IS
    the reduced-motion answer.
- **The tiled overlays park for the flight** (`tile-park.js`, parked by
  `drawScope()` and put back when the camera lands). The coverage and surface
  archives carry most of the style's layers; flying into an area nobody has
  asked for yet would make the map fetch, parse and place every one of them
  for the new viewport while the ease runs. A source with no visible layer is
  asked for nothing, so the basemap and the catalogue lines already in memory
  carry the animation, and the overlays come back with the region. Visibility
  is the whole mechanism: `setLayoutProperty` is cheap, unlike `setFilter`,
  which revalidates the whole style each time (`NO_VALIDATE`, §4.5).

The ride check claims the camera the same way (§9).

| Param | Behaviour |
|---|---|
| `?feature=<name>` | exact-name match over `CATALOG` features: activates the layer if hidden, opens the drawer, flies to the pin. Falls back to one unscoped coverage search when the local index misses. Kept for links already in the wild; the site's own links to a catalog place name it by id (`?item=`): the contributions page, the messages page, the dashboard's "still there?" rows and the photo page. A name link cannot tell same-named places apart and opens nothing for an unnamed one, or for a submission whose title is not the item's name now. |
| `?ref=<osm ref>` | one coverage POI by its OSM id (`node/462149319`, `way/…`). Resolved by a single `/map/coverage/poi/{osmType}/{osmId}` call, which is the only thing that knows the letter and the coordinates; lifts the scope on its own hit, like `?feature=`, and flies to the point straight after. |
| `?item=<id>` | one catalog item by DB id: the desk's "what did I approve" link and the drawer's share link. Opens the drawer, flies to the pin. **Lifts the view mode** when the rider's own mode would not draw the target: to the lowest rung that does (Confirmed before Everything), for this visit only, never persisted, with a toast naming both modes (`liftModeFor`, panels.js; the rung rule is `modeShows` in filters.js, the same predicate `featureVisible` reads). `?feature=` and `?route=` lift the same way (owner 2026-08-25: a verified climb that is not a pick must not open as a halo over an empty Best of map). |
| `?pending=<id>` | curator deep link from the /moderate queue: activates the ⚑ layer, opens the submission drawer |
| `?route=<id>` | opens that R route **selected** (curator Routes desk link, a rider's proposals, the town card): lifts the scope to the route's own region (`rid`) when the scope does not draw it, and to **every region the route's line passes through** when it crosses a region or country border (`rids`, §4.5), so the places along the whole route are drawn (`liftScopeForHit`; `featureLL` in util.js reads a line's first point for a route with no region), lifts the view mode like `?item=` (above), opens the drawer, and frames the **whole route** clear of the drawer (`fitBounds` with `drawerFitPadding` and `pathBounds`, util.js: 400 px on the right on a desktop, the half-screen sheet on a phone; max zoom 14), then highlights it and shows the curator corrections overlay. The scope holds the camera for its own change, so the route's framing has the last word. **A route waiting for review** is not in the catalog payload: when the link names one, `MapController` puts that one route in the page as `window.CC_ROUTE_PREVIEW` (`CatalogProvider::submittedRoute`), for a curator whose moderation scope covers its region (the same 2FA-complete gate as the pending payload) and for the rider who proposed it, and for nobody else. It joins the routes layer for that visit with a "Status: waiting for review" row and no ride, vote, correction, download or report controls, because none of those endpoints take a route that is not live. The reveal pin (§12) stays as the fallback when the target is still not drawn. |
| `?town=<osm ref>&ll=<lat>,<lng>&name=<name>` | a town's card, exactly as the town search opens it (`openPlace(name, {ll, osm})`, places.js): the card with its about text (keyed by the OSM ref, §6.5), the nearby places, the site's town pin, and the camera at `TOWN_ZOOM`. A town is not a catalog feature, so nothing on the map knows where it is: `ll` places it. `townFromQuery()` (share-links.js) is the gate: the ref must be `node|way|relation/<1-16 digits>`, `ll` two plain decimals within ±90 / ±180, and `name` (trimmed, at most 200 characters) falls back to the ref; anything else opens nothing. The link stays out of the catalog lift above (`_dlHit`): `openPlace` lifts the scope to the town's own region itself when the rider's scope does not hold the point, the same transient lift as the search. The link an approved town text's message carries (moderation-and-contribution.md §7.7). |

**Both id params may carry a readable tail:** `?item=482/cote-de-wanne`, `?ref=node/462149319/roche-aux-faucons`. The id is everything before the first `/` after it (`idFromShare` / `refFromShare` in `share-links.js`); the slug is discarded on read. A renamed place, a hand-trimmed link and every bare-id link already sent out all open the same point. Slashes stay unencoded in the query value, because a `%2F` in the middle defeats the reason the slug is there.

The same lift applies to a ride-check row (§9), commons places and followed routes alike: opening a listed place the rider's mode hides lifts to the lowest rung that draws it, exactly as `?item=` does. Clear undoes a ride's lift (§4.2).

**A coverage point opened by ref names its type like a click does.** `?ref=`, a coverage search hit and a ride-check coverage row open the drawer from the detail response, which carries tags but not the tile's `t` label, so on its own the Type row would fall back to the layer name ("Getting there" for a ferry). `paintCoverageDetail()` (coverage.js) then reads `t` for that `ref` out of the coverage tiles (`readTileType()`, `tileTypeLabel()` in osm-tags.js) and re-renders the drawer body with it: "Ferry", "Train station". Tiles are only fetched for a source a visible layer uses, and the point's layer is often off or hidden by the mode, so the lookup adds a zero-radius, filtered circle layer per candidate source-layer (the point's country and `zz`, `coverageSourceLayers()`) until it ends. It waits for the source's `sourcedata` events, never a timer, and ends on a hit, when a newer drawer render supersedes it, or when the map goes idle with no hit (the rider moved on before the tile arrived; the drawer keeps the layer name).

### 8.1 "Add a climb here": the map is a starting point, not only a reader

Every letter has a bridge from the map into the contribution form: a surface
line has click-to-Edit, an item has "Edit this item", a coverage POI opens the
form with its ref and geometry seeded, and a new climb starts from the view the
rider is looking at (owner 2026-08-14: "how do we add a new climb via the map
as a normal user").

- **Where:** a `.grp.cc-addclimb` block in the Ride tools panel, under ride-check
  and Scout, inside the same `ROLE_USER` gate. The panel's order (owner
  2026-09-18): Check my ride, Scout (with the Scout mark, "Add a Scout ride",
  one link for everyone), Add a climb, Propose a route (its own item,
  `ROLE_USER`, locked when logged out), How safe did a road feel? (Mark a
  road, which turns on the road-safety mode; logged out it links to login
  and comes back to the map with the mode on; not on the ride review;
  [traffic-measurements.md](traffic-measurements.md) section 10), and
  Contribute last as the catch-all.
  A locked tool shows the same orange button as the others, linking to login,
  with no hint text under it (owner 2026-10-11). Its actions carry the map's
  button colour as an accent: orange outline, panel-coloured text, filled
  orange with ink text (5.5:1) on hover. Every tool's text sits above its
  button, so a rider reads what it does (and, for ride check, that the GPX is
  never stored) before pressing it. The target, `/improve`, is `ROLE_USER`, and
  a link that lands on a login wall is worse than no link; anonymous riders
  reach it through `/contribute`, which lists it.
- **Target:** `/improve?type=climbs&mode=add&lat=&lng=&z=`, the climb add arm
  of the one contribution form ([edit-items/N-climbs.md](edit-items/N-climbs.md)).
  `/add-climb?lat=&lng=&z=` answers with a **301** to the same target, so old
  links and bookmarks keep working.
- **What travels:** the **camera only**. `panels.js` `initAddClimbHere()`
  rewrites the href on every `move`, keeping the link's own query
  (`type`, `mode`) and setting `lat`/`lng`/`z`, coordinates rounded to
  5 decimals (about a metre). Rewritten on move rather than captured at load,
  because the rider pans while deciding.
- **What does NOT travel:** the foot pin. Seeding it from the map centre was
  the tempting version and it is wrong twice: one point cannot say which end of
  the climb it is, and a pin the rider did not place is a claim they did not
  make. This is the same rule the form's own paste-a-coordinate path
  follows.
- **Server side:** validation lives in the redirect.
  `ContributeController::addClimb()` (the `/add-climb` route) forwards `lat`,
  `lng` and `z` only when latitude/longitude are numeric and in range; junk
  drops both (a junk link degrades to the form's own default centre, never to
  a broken map), and zoom is **clamped** to 3..18 rather than rejected, because
  a bad zoom in an otherwise good link should not throw the coordinates away.
  `improve.js` honours `?lat=&lng=&z=` on its side (the same range check, `z`
  clamped to 3..18 again) and opens the map at that view.

## 9. Ride-check ("what's along my GPX?")

Anyone uploads a GPX and sees the catalog items inside a chosen corridor of
the track — no account needed. It is the one tool that answers a question
before a rider has any reason to trust us, so it is the wrong place to ask
for a sign-up first. **Read-only indication — the GPX is parsed in memory,
answered, and discarded; nothing is ever persisted**, and the UI carries a
persistent notice saying so (`ride_check.notice`, an explicit user
requirement).

- **Endpoint:** `POST /map/ride-check` (`RideCheckController::check()`).
  Open to anonymous callers; stateless CSRF token id `ride-check`
  (`config/packages/csrf.yaml`). Two sliding-window limiters, never sharing a
  budget: `ride_check` at 20/day keyed `user-<id>` when signed in, and
  `ride_check_anon` at 5/day keyed on a salted hash of the caller's address
  (`RideCheckController::anonKey()`) when not. The anonymous refusal names the
  limit, why it exists and that an account raises it — a bare 429 teaches the
  visitor nothing. Limits in the inventory:
  [security-architecture.md](security-architecture.md).
- **While the check runs** the ride panel's status line reads "Checking…"
  (`map.rc_checking`) beside the drawer's spinner (`.cc-d-spin`, the status
  line gets `is-busy`); the loaded line ("93.2 km · results · clear") or the
  error replaces both. The summary drawer opens only with the answer, which
  carries every list at once, so it has no waiting state of its own.
- **Validation** (`App\Catalog\RideCheckService`): radius ∈
  `ALLOWED_RADII = {100, 250, 500, 1000}` m, default `DEFAULT_RADIUS = 250`;
  raw track length within `MIN_RAW_M = 500` m … `MAX_RAW_M = 400 km` (the
  route-domain cap). GPX parsing reuses the route-intake `GpxParser` guards;
  geometry is simplified via `TrackProcessor::simplify()`. **Deliberately no
  privacy trim** — the track is shown only to its uploader and never stored;
  trimming would drop matches near the rider's real start/end.
- **Corridor query idiom (sub-second, where the naive form takes about a
  minute):**
  `WITH track AS MATERIALIZED (…GeomFromGeoJSON…), corridor AS MATERIALIZED (ST_Buffer(track::geography, :radius)::geometry)`
  probed with **`ST_Intersects(i.geom, corridor)`** — `ST_DWithin(::geography)`
  cannot use the GIST index, and an inlined track CTE re-parses the GeoJSON per
  row per `ST_*` call. The same corridor arms answer for a recommended route's
  own line in the route drawer (`RideCheckService::alongRoute()`, §6.3). Letters **B–G and O–Q only** (the SQL excludes A and N; R is absent
  because routes live in `recommended_route` and get their own overlap query).
  States gated by `ItemState::servedSqlTuple()`. Per match:
  `ST_Distance` (metres off-track) and
  `ST_LineLocatePoint(track, ST_ClosestPoint(…))`, a share of the track's
  length **in degrees**, turned into **true metres** along the track before it
  becomes km-along (`App\Catalog\LineMetres`: the track's segments with their
  geodesic lengths, a `width_bucket` binary search for the segment that holds
  the share, then that segment's start plus its share of the segment). `frac`
  is those metres over the track's geodesic length, the ordering key, and
  km-along is `frac` times the ride's own distance (`distanceKm`), so the last
  place on the ride never reads past its end. A share in degrees times the
  length in metres would be kilometres out on a long route that turns. Cap
  `MAX_PER_LETTER = 200` per letter with a `truncated` flag. A row's `ll` is
  the geometry's own point or first vertex.
- **Climbs (N) are listed by the route drawer's rule, not by the corridor**
  (`RouteClimbService::climbsAlong()`, route-domain.md §6.4). The climbs the
  ride **rides** are `climbs` in the answer, shown as their own section
  "Climbs on your ride" (`d_ride_climbs_h`) above the along lists, with the
  route drawer's "Climbs on this route" rows (`route-climbs.js`,
  `Name · km 112 · ▲ 8.7% avg`, km where the ascent starts): the track climbs
  at least 30% of the climb **line** within 40 m in one go, upward, from the
  foot or from partway up, and reaches its top part (within 2 km of the
  summit). The climbs **near** the ride that it does not ride (owner
  2026-09-30) are the N group of `groups`, the commons list's climbs group
  (`RideCheckService::withNearClimbs()`): any climb whose line comes within
  the radius the rider picked, the same radius as the corridor groups, and is
  not in the ridden set, so no climb is listed twice. A climb the ride passes
  at its foot, crosses, rides only downhill or leaves well below its top is
  near. The corridor query leaves letter N out, so a climb's stored point
  (the line's foot, catalog-data-model.md §6a) never lists it, and a climb
  without a line (fewer than two `attributes.route` pairs) is not listed. A
  climb row's `ll` is the climb's **foot** (the first `attributes.route`
  pair, `util.js pinPoint()`) in both lists, so hover rings and click opens
  the pin at the foot; `distM` is the metres between the climb line and the
  track. Km along is, for a ridden climb, where the ascent starts; for a near
  climb, the track's point closest to the climb line (the earliest pass, to
  the metre, when the line touches the track more than once). Both are true
  metres (LineMetres) on the same scale as every other row. The near climbs
  are in km order; the N group joins the corridor groups in letter order,
  with the same `MAX_PER_LETTER` cap, and folds after 2 rows like every
  group. The route drawer splits its climbs the same way, in its 250 m
  corridor (§6.3).
- **Coverage arm (open POIs along the ride)** — a parallel `coverage` result
  (`RideCheckService::corridorCoverage()`) runs the *same* MATERIALIZED
  corridor over `coverage_poi`, limited to utility letters
  `COVERAGE_LETTERS = {B, D, F, G}` (water, bike services, transport, shelter).
  **Minus every point a served item claims**, by the one claim rule the map's
  tile dedupe uses (`App\Catalog\ClaimedOsmRefs`, which
  `CatalogProvider::curatedRefs()` also reads): a served item claims a ref
  through its `source_ref` (an OSM-materialized row that is more than an
  untouched import), a way its segment spans, or its `osm_ref` (the OSM twin of
  an authority row, e.g. a registry tap). A place shows once, in the commons
  arm, never in both. `coverage_poi` and `item` are co-located on CC's own
  cluster, so the claim stays a local subquery.
- **The commons arm lists what the map payload serves:** besides the served
  states, `corridorGroups()` drops an untouched OSM import
  (`CoverageRetirement`, its point is the coverage tile's) and a row reported
  gone (`GoneRows`), the same exclusions as `CatalogProvider::itemRows()`. Same grouping/ordering/`MAX_PER_LETTER` shape as
  the curated arm (shared `groupByLetter()`). Coverage items additionally carry
  their `ref`: `id` there is a `coverage_poi` row id and no endpoint accepts one,
  so the `ref` is what lets a result row be opened at all
  (`/map/coverage/poi/{ref}`). The curated arm addresses items by id and carries
  no `ref`.
- **One drawing path** (owner decision 2026-09-15). `ride-check.js` draws
  only the track (`ridecheck`, `ridecheck-case`) and steers the normal map;
  every place it lists is drawn by the map's own renderers, under the map's
  own rules (scope, view mode, OSM-twin dedupe), and opened by the map's own
  click handlers.
  - **Commons rows.** A pool place is a leaf pin for as long as the ride is
    loaded (§5, `setListedPlaces()`), so none folds into a count bubble along
    the track. Hover rings the place's pin (`highlightAt` at the item-index
    entry's `ll`, which `item-index.js` sets with `pinPoint()`, so a climb
    rings at its foot), on the pin body
    (`[0,-16]`) only when a bottom-anchored pin is really drawn there
    (`listedPinDrawn()` in `listed-place.js`: `poolPinDrawn()` for pools,
    `featureVisible()` for other layers; `ringOffset()` in `ride-places.js`),
    otherwise on the exact point. Click
    lifts the view mode with the deep-link rule (§8, `liftModeFor` and
    `modeToShow`: the lowest rung that draws the place, this visit only, with
    the toast; nothing moves when the current mode already draws it), then
    opens the place through its index entry, which turns its layer on.
  - **Coverage rows.** A listed point is the normal coverage tile icon. Hover
    rings its exact spot. Click turns its layer on, lifts the view mode the
    same way (a coverage point carries no confirmation, so `modeShows` judges
    it as `{}`: Confirmed lifts to Everything, Best of and Everything already
    draw utility coverage), and opens it through `openCoverageByRef()`, whose
    `cov-sel` overlay keeps the icon drawn at every zoom. There is no ride
    overlay of icons: in a mode that hides coverage the rows are a list until
    one is opened.
  - **A place the rider's own filter chips hide is shown anyway** (owner
    decision 2026-09-15): that one place, drawn by its normal renderer, for as
    long as its drawer is up, with the toast "Shown anyway · your filter hides
    this place" (`d_toast_shown_anyway`). The chips do not change. When the mode
    lifts too, one toast carries both reasons ("Shown in Confirmed · Best of
    hides this place · your filter hides it too", `d_toast_filter_too`). The
    rule and its release are in §4.3 (`openListedPlace()` in listed-place.js,
    `showPlaceAnyway()` in render.js). Followed-route rows open the same way.
  - **Climbs on your ride** rows are written by `routeClimbsHtml()` and wired
    by `bindRouteClimbs()` in `listed-place.js`, the route drawer's "Climbs on
    this route" code: click opens the climb through its item-index entry with
    the mode lift and "shown anyway" rule of any row (each lift remembered for
    Clear), hover rings its foot.
  - In the drawer, coverage is a separate section under its own heading with a
    provenance note, so uncurated OSM never reads as a verified Commons pick.
    The summary's two lists are written by `along-list.js` and wired by
    `bindAlongList()` in `listed-place.js`, the same code as the route drawer's
    lists (§6.3), so a long group folds after 2 rows behind
    "Show N more" the same way.
  - A followed route opened from the summary holds its route like any route
    drawer (§6.3); "‹ Ride summary" lets it go, so the summary
    never sits over a highlighted route.
  - **Clear** removes the track, releases the listed set (the pools cluster
    every place again) and the place shown anyway, and restores the rider's
    view mode and scope. The mode goes back to the one from before the ride's
    first lift; a mode the rider picked while the ride was loaded stays
    (`createRideModeMemo()`, §4.2). Neither restore is persisted.
- **The ride sets the scope while it is loaded** (owner 2026-08-23) —
  `check()` also answers **`regions`**: every *operational* region the track
  intersects (`RideCheckService::crossedRegions()`, `OperationalRegions`
  predicate so level-2 country outlines never appear), ordered by where the
  track first enters each. `assets/map/ride-scope.js::rideScopeFor()` turns
  that list into a scope, and `ride-check.js` applies it **before** its own
  `fitBounds`, so the ride's framing still wins:
  - one or more regions in **one country** → a `region` scope holding **all**
    of them. §4.5's scope is a set of region ids, so a ride across three
    provinces keeps every kilometre inside the scope rather than picking a
    winner and leaving the last stretch unscoped.
  - regions in **two or more countries** → the same `region` scope holding
    every crossed region, with no single `countryCode`. A region scope is a set
    of ids and may span a border, so the ride stays whole without widening to
    Everywhere.
  - **no regions** (a ride outside every onboarded country) → the rider's scope
    is left exactly as it was; there is nothing better to move it to.

  **Never persisted** (`set(..., {persist:false})`): Clear puts the rider's own
  scope back, and a new session starts from theirs, not from a ride they once
  looked at. The move is **said out loud** — the scope header gains
  `· from your ride` (`map.rc_scope_from_ride`), and a multi-region scope reads
  `Vaucluse +2` rather than naming the first region as if it were the whole
  scope (`CCScope.label()`). One caveat carried knowingly: restoring through
  `set()` retires `isDefault()`, so a rider who had never chosen a scope is
  treated as having one after their first ride-check.
- **Route-overlap "follows" floor:**
  `max(ROUTE_MIN_OVERLAP_BASE_M = 300, 2·radius + 100)` m of shared length —
  a fixed 300 m fails at larger radii, where a mere perpendicular crossing
  yields ~2×radius of overlap inside the buffer.
- **UI:** track draws as a distinct dashed dark overlay with drawer-aware
  `fitBounds`, and that framing is the last word: `applyRideScope()` runs before
  it and claims the camera for its own scope change
  (`keepCameraForNextScope()`, §8), so the map lands on the ride rather than on
  the region set the ride asked for, and the region is drawn once the track is
  framed rather than in the middle of the flight. The summary opens through `showDrawer()`
  like every other drawer, so the Ride tools panel closes with it (§4.0); the
  drawer's own "✕ Clear ride" button, and the panel's status line when it is
  reopened, both still tear the ride down. Results render in the **standard
  right-hand drawer** (town-card
  styling: per-letter group headers, "name — km 23.4 · 80 m off" rows, followed
  routes with shared km, Clear button). **Closing the drawer keeps the track
  overlay**; the panel status shows "X km · results · clear" to re-open or tear
  down. While a ride is loaded, every place drawer (opened from a row or by
  clicking a pin or icon on the map) starts with a **‹ Ride summary** button
  that brings the summary back (`setDrawerReturn` in `drawer.js`, drawn by
  `renderDrawerBody`, `d_ride_summary`); Clear removes it (owner 2026-09-15).
  **A loaded ride stays loaded the same way a picked route stays picked**
  (§6.3): opening anything else, a pin the rider tapped included, leaves the
  track drawn, the along-the-ride lists standing and the summary one step back.
  Only **Clear** tears a ride down, from the drawer's own "✕ Clear ride" or the
  panel's status line; closing the drawer by hand drops the route focus and a
  lifted scope, never the ride.
  Radius change re-posts; a new file replaces the previous overlay.
  Ride-check owns the **`.cc-ride-*`** CSS namespace, apart from the
  route-community `.cc-rc-*`. Errors surface as translated inline
  messages.

## 10. Street-level imagery (Mapillary)

- **Token dormancy contract:** `MLY_ENABLED` only when `window.MAPILLARY_TOKEN`
  (injected from env `MAPILLARY_TOKEN` via `config/packages/twig.yaml`)
  matches `/^MLY\|/` and isn't the placeholder. Disabled ⇒ the `#ovStreet`
  control renders unavailable with an instructive hint and **zero Mapillary
  network calls fire**.
- **Coverage rendering:** Mapillary's public vector tiles — the `sequence`
  source-layer as lines and the `image` source-layer as dots, both in Mapillary
  green `#05CB63` (deliberately outside the earthy palette so it reads as
  imagery coverage, the Street-View-blue analogy). Hidden by default; inserted
  below pin markers, above ride/surface lines (§5 stacking).
- **Click → image:** the nearest rendered `image`-layer dot within a widening
  pixel search resolves the image id **straight from the tiles**: no Graph
  API on the click path (`mapillary.js` keeps a Graph-API bbox resolver as an
  unwired fallback). A "you-are-here" camera marker (`.cc-pin`, `#05CB63`)
  drops at the image location and tracks the viewer's `image` event.
- **Viewer:** official mapillary-js in a bottom dock, **lazy-injected on first
  open** from our own vendored copy (`assets/lib/mapillary-js-4.1.2.js` and
  `.css`, digested URLs in `window.CC_VENDOR`; double-injection guard) so the
  map never pays for it. The viewer runs in `RenderMode.Letterbox`: the dock
  height sets the scale, the whole photo shows, and black bars fill the spare
  width. The cover before play does the same (`background-size: contain` on
  `.mapillary-cover-background`). Dock slides up immediately with a loading state; ⤢ toggles
  fullscreen; ✕ closes and removes the marker. The dock owns the bottom edge on
  mobile (hides the filters peek).
- **The last click wins:** the dock remembers the image asked for last
  (`mlyWanted`). Its spinner stays up until that image is on screen: the
  viewer's `image` event for any other image changes nothing. A later click
  moves the open viewer (`moveTo`, after `viewer.resize()`, as the dock may
  have been closed in between); a move the viewer drops, while it is still
  busy with its first image or for any other reason, opens a fresh viewer on
  the image asked for, unless a newer click took over. Closing the dock
  forgets the image and stops a sequence that is playing (the sequence
  component's `stop()`), so it never plays on behind the map.
- **Resizable dock:** top-edge grip (`#mlyGrip`, `role="separator"`), pointer
  drag + ↑/↓ keys (24 px steps) when focused, double-click resets to the CSS
  default; height clamped **[160 px, 85 vh]**, persisted per browser in
  `localStorage` **`cc-mly-dock-h`**; every change calls `viewer.resize()` (the
  canvas measures itself only at mount). Fullscreen stashes/restores the inline
  height and disables the grip.
- **Error behaviour:**

| Condition | Behaviour |
|---|---|
| No / placeholder token | control unavailable + hint; zero network calls |
| Vector tiles fail | MapLibre logs; rest of the map unaffected |
| No image dot near the click | dock message "Zoom in and click a green dot…" (`map.mly_zoom`) |
| mapillary-js fails to load | dock closes; popup "Viewer failed to load." |

- **CSP companion:** `'unsafe-eval'` scoped to `/map` exists solely for
  mapillary-js (§2). It is vendored same-origin like every other library
  (security-architecture.md §2.5), so there is no CDN in the policy; the
  `'unsafe-eval'` grant is what remains, and it is scoped to the one page.

## 11. Ride heatmap (no letter) and the illustrative planner

**The heatmap is HIDDEN** (owner 2026-08-31), and there is no planner. The rest
of this section describes what is behind the comments, because putting the
heatmap back is uncommenting two blocks and nothing else.

- **Hidden until there are rides to draw (owner 2026-08-31).** With a handful of
  contributed routes a heatmap does not read as a thin feature, it reads as a
  wrong one: a few riders' habits drawn as if they were where people ride, which
  is a claim the data cannot support and the kind a rider would plan around. Two
  Twig comments, not deletions: the heading, the On/Off toggle (`#heattoggle`)
  and the season chips (`#season`) in `map/index.html.twig`, and the whole
  **derived** category on the contribute hub, heading included, because the
  heatmap was the only card in it and a heading over an empty grid reads as
  broken rather than as coming. The layer, the season facet and the scope
  filter all still work, and everything that reads those
  elements does so through `querySelectorAll` or a null check, so their absence
  is a no-op. Every string stays in all five catalogues. What it needs before it
  returns is in docs/TODO.md, and the first item is the hard one: somebody has
  to pick the number of routes that counts as enough, defensibly, because that
  threshold is partly a privacy question.
- The ride heatmap is a **derived overlay** (never a catalog entry, never editable,
  and it carries no catalogue letter — see the items table in
  [edit-items/README.md](edit-items/README.md)): its own
  panel with On/Off + season chips (All/Spring/Summer/Autumn/Winter), default
  **Off**. Season chips set a layer `filter` on the per-point season tag; a
  chip selected before the layer exists is honoured on first build.
- The heatmap source/layer is built **lazily on the first On** — thousands of
  points allocated at load for a default-off layer was pure startup cost.
- Heat data is derived at build time from sample GPX (downsampled ~1 point /
  110 m, served as the map's heat layer); raw `.gpx` files never ship. The
  real anonymized-ingest heatmap (map-match-then-discard, k-anonymity) is
  unbuilt; its privacy contract lives in the public wiki data catalog and gets
  its own spec when built.
- **A route planner on the map: reversed 2026-10-14.** The rule of
  2026-08-02 was "no route planner on the map": a planner that only picks the
  nearest sample loop is a control that looks like a planner and is not one.
  Riders asked for a planner, so one is specified in
  [route-planner.md](route-planner.md), and the old reason still binds it:
  the line comes from the routing engine or there is no planner. Starting it
  from the rider's position stays deferred; Locate me (§4.0) only centres the
  map. The frozen pre-Symfony demo at `atlas/demo/map.html` keeps its own
  faked planner, which is what a frozen snapshot is for.
- **Ride privacy:** route/heat fixture tracks have their first and last
  ~350–750 m trimmed (`trimEnds()`, **seeded by route id** so the trim is
  deterministic per route — located-correction fractions are stored relative
  to the trimmed path). The canonical end-trim rule for real route intake is
  owned by [route-domain.md](route-domain.md).

## 12. Community tier

**The marker grammar this tier is drawn with is specified in
data-provider-hierarchy.md §6.7** (owner ruling 2026-09-09, built
2026-09-10): the border answers custody (small disc for a gross provider,
dashed for a specialty provider, solid for ours) and the badge answers evidence
(`?` means nobody has stood here on record). The paper dot that marked verified
is removed there, because absence of the `?` already says it on every tier.

Approved 2026-07-15; implemented via
[coverage-provider.md](coverage-provider.md) (its §6 rebases these decisions
onto the tile/endpoint data source; the `verified` flag derives from real
canonical state: `CatalogProvider`'s `v:1` is `state = 'verified'` and nothing
else, never the simulated `c` attribute). **One definition of verified**, ruled
2026-09-09 ("we must draw 1 line else everything gets too confusing"): the map,
the public API (`PublicItemsProvider`) and the Best-of readiness gate
(`CuratedReadiness`) all read that one column, so a `?` disappearing from a pin
means the record itself was promoted and a curator sees the same thing a rider
does. How that state is
earned is `ItemConfirmationService`'s question, not this one, and is specified
in moderation-and-contribution.md §10. An authority row (a Tourisme Wallonie stay, a RIVM tap) wears the
dashed "?" community pin until a rider confirms it: the register's authority is
its rank (data-provider-hierarchy.md §4), not a dot, and the harvester writes
new rows `unverified` (its §5 rule 6; owner 2026-09-06). Pinned by
`CatalogProviderTest::testAuthorityRowsAreNotVerifiedByProvenanceAlone`.

**Three tiers, the pin legend's three, and the same three in every list**
(owner, 2026-09-06: "it is our community that confirms; it confirms OSM or
RIVM or PIVOT and at that moment it becomes our community"). "community" is a
row our community has CONFIRMED (`verified`), whatever put it there first;
"unconfirmed" is a row nobody here has checked yet (`verified === false`, a
rider's or a register's); "OSM" is the imported baseline the catalogue does
not hold. The legend's middle pin is therefore headed "Unconfirmed", not
"Community, unconfirmed". A provider is a source, not a tier: the record
panel names it. For that to hold, the item index carries UNNAMED items too
(name = the layer's label, `unnamed` set, off text search), so an unnamed
registry tap reaches the nearby list as itself, at its own position and with
its tier, not through its OpenStreetMap twin. Every leaf pin is a
bottom-anchored teardrop, confirmed or not, so the highlight offset is the
pin body's for both.

**An OpenStreetMap row is tagged OSM, never community** (owner, 2026-09-06:
"Bakkerij Otten is said to be community but it is OSM"). In the nearby list
and the search results, "community" is a rider's work not yet confirmed
(`verified === false`, or a rider source); a coverage row the catalogue does
not claim wears "OSM" instead. Both sit after the confirmed rows and share
the capped second tier, since both are the crowd's, but they are not the same
crowd. And a scope hit in the search stays inside the country on the map
unless the Everywhere reach is on: a search in the Netherlands does not
surface a French region.

**`state` never reaches a rider in our words.** The item history renders the
`state` field as **Status**, and its values as what they mean to a rider —
`submitted` → "waiting for review", `unverified` → "on the map, not confirmed
yet", `verified` → "confirmed by riders", `rejected` → "not accepted". The API
keeps the raw values; only the drawer translates them. A history row is a
record of what changed and stays historic: what is true *now* is the
confirmation panel above it, which counts live.

**Once a rider has answered, the confirmation panel is one line.** The heading
drops the question ("Drinking water · 2 riders confirmed", not "Is the water
drinkable?"), and the only control is **change my answer**. What they answered,
where they answered it, and the stance buttons all sit behind that toggle. A
rider who has already answered came to look at the place: their own answer
restated over two live buttons is noise on top of it, and reads as being asked
again.

**A name deep-link must resolve the CURATED item, never its OSM twin.**
`resolveLocalFeature()` searches three places, in order: `CATALOG[].features`,
the PIVOT stays collection, and the curated **pools** (`osmLayers[key].data`,
the letters served as feature collections). A fountain's features live in a
pool and never in `CATALOG[].features`; without the pools `/map?feature=<name>`
would fall through to `openCoverageFeatureByName()`, which opens the
tile-derived OpenStreetMap record without the rider's name, photos or
attributes. `openPoolFeature()` opens the same drawer the pin's own click
builds, so deep link, search hit and pin click all show one record.

**One counted confirmation is the whole threshold.** A single
`item_confirmation` row flips a community dot to a full pin — there is no
"three riders" rule for items (routes have one, `routes.ride_verify_threshold`;
items do not). Rider-facing copy must say what actually happens: the
contribute wizard's lifecycle paragraph says "the first rider who confirms it
is really there turns it into a full pin", and anything promising "a few of
them" would be a promise the code does not keep. `source = 'form'` rows are
excluded from the derivation — that is the submitter's own answer, and
counting it would let a rider verify their own contribution
(moderation-and-contribution.md §6.3).

- **1.** Search and the town card always read the full Commons; every index
  entry carries a `verified` flag; within each category verified/curated rows
  order first, then a tagged **community** subgroup. Town card: community
  subgroup capped (~3 rows) behind a "show all N …" expander; the same
  collapse ("+N more") is the mobile behaviour — one code path. Search rows
  get a dimmed `community` sub-tag; the 30-row cap stands.
- **2.** The map draws **unverified utility** items in BOTH modes: verified
  utilities keep the full type icon; unverified get a lighter **community
  marker** — a single CSS modifier (hollow / ~55 % opacity, same colour so the
  type still reads), no new icon set. Experiential layers stay best-of-only in
  Curated.
- **3.** Picking a non-drawn **experiential** item from search in Curated mode
  drops a single temporary **reveal pin** (community style + selection halo)
  and opens its drawer — never force-switches the map to Everything. Cleared on
  the next pick, drawer close, or mode change. **Deep links are the exception**
  (owner decision 2026-08-25): a shared or desk link is an explicit ask to see
  one place, so `?item=` / `?feature=` / `?route=` lift the mode to the lowest
  rung that draws it, transiently and with a toast (§8). A search pick inside a
  session keeps the reveal pin, because the rider chose the mode a moment ago.
- **4.** Photon results filter to the scope's country (§7.2).

## 13. Pending map enhancements — **Specified, pending implementation**

Approved 2026-06-26. The map has no hash-state code, and the climb profile
([climb-elevation.md §6](climb-elevation.md)) is not interactive.

### 13.1 Full-state permalink

- Hash grammar `#<zoom>/<lat>/<lng>&l=<letters>&m=<cur|all>&f=<slug>` —
  camera (zoom 2 dp, lat/lng 5 dp), active layers (`l=` sorted letters,
  **omitted only when all layers are active** so the common link stays short),
  mode (`m=` always written), open feature (`f=` omitted when no drawer).
- `history.replaceState` only — no back-button spam.
- Malformed hash / NaN camera / out-of-range zoom → ignore entirely, fall back
  to default, never throw on load. Unknown letters are skipped, valid ones
  kept; unknown `f=` still applies camera/layers. Applying state on load must
  not trigger a redundant write.
- Legacy `?feature=` keeps working (hash wins when both present and valid).

### 13.2 Interactive elevation

- For features with both an elevation array and a path: hover/scrub the
  profile drives a crosshair + `distance km · elevation m` readout + a map
  marker interpolated along the track by cumulative distance (a GeoJSON
  `elev-cursor` source + circle layer, not a DOM marker). **No camera movement
  on hover.**
- Keyboard: the chart is focusable; ←/→ step the samples with an `aria-live`
  announcement.
- Cleanup: crosshair and marker removed on `pointerleave`, feature switch, and
  drawer close — no orphaned cursor. Graceful degrade to chart-only when
  elevation exists without a path.

### 13.3 Per-item GPX export

- One-click GPX from the drawer that opens on a head unit, **with source
  attribution + the ODbL licence URL embedded in the GPX metadata**, and no
  button when the feature has no geometry (never an empty GPX). All text
  XML-escaped.
- **Shipped for routes** server-side (`GET /routes/{id}.gpx`,
  `App\Contribution\Gpx\GpxWriter` embeds the ODbL copyright block — see
  [route-domain.md](route-domain.md)). **Pending** for climbs (track) and POI
  waypoints (`<wpt>`).
- Bulk "export everything visible" is **explicitly rejected** — per-item only.

## 14. Basemap / geo-services stack (recorded direction)

Production stack choices recorded during the prototype and still steering the
app: MapLibre GL render; PMTiles-on-CDN basemap direction with OpenFreeMap as
the current keyless source; Copernicus GLO-30 / SRTM for elevation
(climb-provenance side owned by
[edit-items/N-climbs.md](edit-items/N-climbs.md)); **Photon** for type-ahead
place search, and **no Nominatim at all** (§7.2); **our own Valhalla**, via
`POST /contribute/route` → `RouteSnapper`, for the climb editor's draw preview
on `/improve`. No public routing server is in the CSP; the proxy answers in
OSRM's response shape, so the editor parses one shape.
The coverage tiles themselves are specified in
[coverage-provider.md](coverage-provider.md).

## 15. Open questions

- **"Place search unavailable" row:** the original town-search design called for a muted
  inline row when Photon degrades; the shipped code degrades fully silently
  (`runPhoton()` swallows all errors with no UI trace). Decide whether the row
  is still wanted or the silent behaviour is the contract.
- **Mapillary "No street-level imagery here."** (`map.mly_none`) is wired in
  `CC_I18N` but only reachable via the legacy Graph-API fallback, which no
  click path calls — dead-string cleanup vs re-wiring is undecided.
- **`?feature=` matches by exact name**, not id — two same-named features
  resolve to the last one scanned. Coverage POIs use `?ref=` and catalog items
  `?item=` (§8), which the share button prefers; `?feature=` stays for links
  already in the wild.
- **The fallback camera is a Wallonia box.** With no scope box (`CCScope.bbox()`
  null), `catalog-load.js` opens the map on fixed Wallonia `bounds`. Whether a
  worldwide default should replace it has no owner yet.
- **Instant town rows per country or region.** The search lists towns only
  from Photon, about 350 ms after typing. The owner's idea (2026-10-11): a top
  of the most searched towns for every country or region, listed at once and
  kept to the scope by the search gate (§7.1). Counting searches is a
  data-handling change, so it needs a new privacy notice version. Not built.
