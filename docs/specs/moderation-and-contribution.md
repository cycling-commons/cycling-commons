<!-- SPDX-License-Identifier: AGPL-3.0-only -->

# Moderation & Contribution

> **Law cited here is listed with its source in [`legal-sources.md`](legal-sources.md).** Article numbers are named in the text; the link goes to the act, because EUR-Lex article anchors do not survive consolidation.


**Status:** canonical reference · **Audience:** contributors to Cycling Commons

This document owns the contribution intake and moderation machinery for catalog
items: the `/improve` wizard, the `SubmissionDraft` validation boundary, the
`submission` / `change_history` persistence contract, apply-on-approve
semantics, the moderation surfaces and their gating, the user-messages feedback
system (M1–M12), retention and Trash, moderator area scoping, the utility
confirmation loop, and country-interest/curator-application signup. Sibling
documents own the surrounding contracts:

- [edit-items/README.md](edit-items/README.md) — per-type edit contracts, media
  & consent rules, the lifecycle/votability funnel, verification threshold (X).
- [osm-data-architecture.md](osm-data-architecture.md) — materialize-on-edit
  (osm-data-architecture.md §6) and how the pipeline here becomes the boundary
  crossing for OSM-backed items.
- [route-domain.md](route-domain.md) — the R carve-out: route proposals,
  corrections and votes never enter the item pipeline; `/improve` refuses
  `type=R`. Route moderation reuses only the shared systems defined here
  (messages, Trash, retention, moderator areas).
- [catalog-data-model.md](catalog-data-model.md) — the `item` table, states,
  identity and serving.
- [account-and-auth.md](account-and-auth.md) — `ROLE_CURATOR`, mandatory 2FA
  for elevated roles, admin desk patterns.
- [security-architecture.md](security-architecture.md) — stateless CSRF,
  escaping rules, sanitizer.
- [translations.md](translations.md) — in-site non-English proposals; the
  curator desk is unscoped. The YAML catalogues and locale routing stay in
  [dev-environment.md](dev-environment.md) §7.

---

## 1. The `/improve` contribution wizard

**Way in from the home page.** Every catalog card on the home page links to
`/contribute#type-<item-type slug>` (`#type-quality-rides` for routes), and
each card on the `/contribute` hub carries that id, so the rider lands on the
card they clicked; `:target` marks it with an orange ring that pulses twice.
The cards for the types whose confirmations age
(`ItemType::confirmationAges()`, §10.1a, through `cc_type_ages()`) show three
dots, green, orange and red for fresh, ageing and stale, and one line above
the cards explains them.

**One card on both pages.** The home page's field guide and the `/contribute`
hub draw the same cards (`partials/_catalog_card.html.twig`,
`styles/catalog-cards.css`): the same group headings, the category's drawn
icon beside its title, the dots, the same title and line (`home.cat_card_*`)
and the dots' legend above. On the hub each card ends in what it adds
("Add a point →") and opens the add form. General facilities holds two forms,
so its hub card is no link and carries two: "Add a water or food stop →"
(`water-food`) and "Add a toilet →" (`public-toilets`). The hub adds the
climb vote card, a "Suggest a category" card per group as on the home page,
and the translation card under The atlas.

`/improve` is a single-column 4-step wizard (`web/templates/contribute/improve.html.twig`,
`web/assets/contribute/improve.js`) for adding and editing items: **1 Locate →
2 Details → 3 Photos → 4 Review & submit**. Step 2 renders the type's
*Fix-details* + *Add-missing* registry fields (`App\Form\ImproveType` over
`CatalogFormRegistry`); step 3's media/consent contract is owned by
[edit-items/README.md](edit-items/README.md).

### 1.1 Entry-point matrix

The map drawer builds these URLs (`web/assets/map/drawer.js`) and `improve.js`
interprets them — a real cross-file contract:

| From (drawer) | Link params | Step 1 (LOCATE) behaviour |
|---|---|---|
| "+ add" on an empty field | `item`, `type`, `field=<key>` | **Skipped** — wizard starts on step 2, step-1 stepper chip hidden, the matching field scrolled to and focused |
| "✎ Edit this item" | `item`, `type`, `name`, `lat`, `lng` | **Compact confirm-map** (point types only): view-only reassurance, Next enabled without interaction, expandable via "◎ Change location", which sits in the nav row beside Next on step 1 (owner 2026-10-08) |
| "◎ Fix location" | as edit + `fix=location` | **Expanded editor** directly — pin pre-placed and repositionable, search visible |
| "Add a new place" | `mode=add` | Full locate editor (pin / two-tap segment per `LocationMode`) |

**mode=add server side.** `ContributeController::addPlace()` renders the wizard
(`ImproveType` `add_mode: true` — which injects a **required name** into the
details pane, since several field sets carry none) for every type except R
(/propose-route), climbs (N) included (`/add-climb` is a 301 to
`/improve?type=climbs&mode=add`; [edit-items/N-climbs.md](edit-items/N-climbs.md)).
`CatalogContributionService::submitAdd()` persists it as a NewItem submission
(§3.3), with the two drawn endpoints of a segment-located type stored as the
`segment` attribute (added to `AttributeVocabulary` `EXTRAS['A']`), and for a
climb with the drawn `route`/`grad`/`steep` merged through
`ClimbGeometry::fromPayload()` and the profile measured by `deriveClimbProfile()`
(the foot of the route is the pin when the form sent none). A stale
deep link carrying junk `item` + `mode=add` degrades to the add wizard, not
the explainer (ImproveTest::testDeepLinkWithItemAndModeReturns200).
Covered end-to-end by `AddPlaceFlowTest`.

**?ref= arm — materialize-on-edit (same wizard).** The coverage
drawer's edit link for an uncurated OSM POI opens
`/improve?ref=<node|way/id>&type=<slug>`: the add wizard with the POI's name
prefilled and location given; submit is the `'add'` intake with `_osm_ref`
threaded through (re-read from the query string, never a form field), which
mints the item carrying the ref (osm-data-architecture.md §6). An
already-SERVED ref 302s to the bound item edit; a Submitted twin is rejected
at intake (`already_materialized`); unknown/malformed refs degrade to the
explainer. Covered by `MaterializeFlowTest`.

The mode gate in `improve.js`:
`LOCATE = (ADD || hasCoords || RELOCATE || (IS_CLIMB && item has a route)) ? locationMode : 'off'`,
where `RELOCATE` is `fix=location`, `hasCoords` means valid `lat`+`lng` params,
and a climb with a stored line always gets its map, because the line is the item.

- **`field=<key>` contract:** the key is guarded to an alphabetic token and
  matched against both `improve[details][<key>]` and `improve[extras][<key>]`
  (registry fields are nested under the `details`/`extras` sub-forms). Unknown
  key: no-op, wizard simply starts at step 2.
- **Compact confirm-map:** pan/zoom allowed, pin **not** repositionable until
  explicitly expanded; once expanded it stays expanded for the session. Sizing
  is CSS state on `#wmap` (improve template inline styles): full map
  `clamp(420px,74vh,720px)`, `#wmap.confirm` `clamp(280px,40vh,420px)`.
- **"◎" is the shared location glyph** in the drawer and the wizard — unicode,
  not emoji (Chrome emoji rendering precedent). The drawer's "Fix location"
  label is localized via the `CC_I18N` drawer bundle (`D.fixLocation`), like
  every other drawer string.
- The "Fix location" link renders only when the item has coordinates *and* a
  real DB id (same guard as the edit link).

### 1.2 Gating and search

- **Where the form's map opens.** A link that names a spot (`?lat=&lng=&z=`,
  the item's own place) opens there. Otherwise the map opens on the region or
  country the rider last looked at on the map, read in the browser from the
  map's stored scope (`cc-scope`) and never sent; on My area, or with nothing
  stored, on the rider's base location at zoom 11; with neither, on Spa
  (`5.86, 50.49`, zoom 12). Example: a rider who last looked at
  `region:noord-holland` opens Contribute → Road surface on Noord-Holland. The
  page brings each region's camera box and the rider's own base location
  (`form_map_start()`, `FormMapStartExtension`, as `window.CC_FORM_START`)
  only when the link names no spot; `form-start.js` (`window.Cc.formStart`)
  picks the start. A country opens on the box round its regions.
- **Step 1 gates on the location** (`refreshGate()` in `improve.js`): Next is
  disabled until `WZ.loc` is set (a pin placed for a point, both endpoints
  placed for a segment, or the location known from the entry point), and,
  where a curator is asked the OSM question (§1.6), until it is answered.
  Steps 2 and 3 are not gated; step 4's Next becomes "Submit for review →" and
  stays disabled while nothing has changed (below). Any step's Next waits while
  a photo is still uploading.
- **Place search is keyless Photon** (`photon.komoot.io`, called client-side
  from `improve.js`), debounced **320 ms**. Mandatory offline fallback: on
  fetch failure the results dropdown shows "Search unavailable — tap the map
  instead" and map-tap keeps working — the geocoder is never load-bearing.
- **A pasted coordinate pair short-circuits the geocoder.** The map's
  right-click popup copies a spot as `lat, lng`, so the search box has to read
  that back: `web/assets/contribute/coords.js` (`window.Cc.parseLatLng`, shared
  with the map's own search box, map-and-search.md §7.4) parses
  `lat, lng`, `50.4920°N 5.8600°E`, `N50.49 E5.86`
  and `geo:`/`@` prefixes, and the query never reaches Photon. The pair is
  shown as a result row before anything moves, so the rider sees what was read
  out of the paste. Selecting it flies there **and drops the pin** — the
  coordinates *are* the location, and re-tapping the map would throw away the
  precision the rider just supplied. A climb is the exception: there the paste
  is a fly-to only, because one pair cannot say whether it is foot or summit.
- **Picking a geocoder result drops the pin too** (owner 2026-09-10). The
  camera and the pin are two different things, and every change test in the
  wizard reads the pin: `nothingChanged()` compares `WZ.loc` against the item's
  own position, and the server compares `improve[lat]`/`improve[lng]` against
  the row's geometry. A result that only flew the camera would leave the rider
  told "Nothing has changed yet" on step 4, so both routes into the search box
  end at the same `placeAt()`. `improve[place]` carries the name of the
  place the rider picked, and is a label the server never diffs; only the pin
  counts as a location change. The climb exception above still holds, and holds
  for the same reason: `placeAt` is null on that branch.

- **A nudge is a move** (owner 2026-09-10). "A move" is a change of more than
  `MOVED_EPS`, **1e-7 degrees, about a centimetre**, and the same number lives
  on both sides: `pinMoved()` in `improve.js` gates Submit, `pinMoved()` in
  `CatalogContributionService` decides whether the change set gets a `location`
  entry. Two thresholds that drift apart would give a rider an enabled Submit
  and a 422.

  The threshold is this small because riders correct a pin zoomed in: at z19 a
  4 px drag travels 0.36 m, so a metre-sized threshold would refuse exactly
  the deliberate small correction the wizard exists for.

  `FORMAT_DECIMALS` is 7 for the same reason and must stay in step with
  `MOVED_EPS`: the recorded string **is** the geometry an approval applies
  (`ModerationService::applyEdit`), so a move too small to survive the
  recording is not a move, and a curator must never approve a point identical
  to the one it replaces.

- **Reset puts an existing place's pin back at its saved spot** (owner
  2026-09-15). On an edit of a point place (not an add), Reset moves the pin
  back to the item's own position (`CC_ITEM`), not to a suggested `?lat=`, and
  never leaves the map empty. The move is one Undo step, so Undo returns the
  pin to where it was dragged. The form and the pin-photos warning
  (photo-uploads.md §5g) follow the pin both ways. An add still clears the pin.

- **A pin released off the map still ends its drag** (owner 2026-09-10). A
  MapLibre `Marker` ends a drag on the MAP's own `mouseup`, which the map fires
  only from its canvas-container listener. `.navrow`, the Back/Next bar, is
  `position:sticky; bottom:0` over a map taller than the viewport, so a pin
  dragged downwards is released **on that bar** and the map never sees it. The
  drag then never ends: `dragend` does not fire, `syncLoc()` never runs, the
  hidden fields still hold the old point, step 4 says "Nothing has changed yet"
  with Submit greyed out, and the marker keeps the `pointer-events: none` its
  own drag handler set, so it is dead to a second attempt. A release over the
  drawer, the header or outside the window has the same shape.
  `endDragOffMap()` in `improve.js` forwards a release that started on the map
  into the canvas container, so MapLibre runs its own `_onUp` and the marker
  restores itself and fires `dragend` on the one path the wizard already
  listens on. It never re-derives the coordinate itself: two ways to end a drag
  would be two ways to disagree.

- **A coordinate pair is never silently swapped.** `5.86, 50.49` is refused,
  not read as lng-first: guessing would drop the pin in another country while
  looking authoritative. Out-of-range values, a third number, trailing text and
  decimal commas are all refused the same way, and the query falls through to
  the geocoder.
- **The client's "nothing changed" gate covers geometry that is not a pin.**
  `pinMoved()` compares lat/lng for a point; the server merges
  `ClimbGeometry::fromPayload()` into the change diff, so the client gate also
  diffs the `route`, `steep`, `steepPoint` and `segment` hidden fields
  (`geomSnapshot()` in `improve.js`) against a snapshot taken once the editor
  has hydrated (`mountClimbEditor` writes the stored shape synchronously at
  mount and never re-snaps or re-profiles on its own, so anything different
  afterwards is the rider's doing).
- **An edit that changes nothing is refused.** `[] === $changes` with no photo,
  no photo link and an unmoved pin (`MOVED_EPS` tolerance, above, because the
  wizard posts the item's own coordinates straight back) is not a contribution: it costs a
  curator a queue row to read, tells the rider's dashboard a suggestion is
  pending, and applies nothing on approve. `CatalogContributionService` rejects
  it with `contribute.error.nothing_changed`; the wizard disables Submit on the
  review step and says the same sentence there, because a prefilled form walks
  straight to Submit and this is easy to do by accident.
- **The review shows the photos already on the place**, server-rendered and
  read-only, under their own heading. They are not part of the submission, but
  omitting them made the review read as "this place has no photos" two steps
  after the rider had been shown them.
- **The review card is a summary, not a control.** The site-wide `.card`
  (atlas.css) lifts and shadows on hover because it is clickable everywhere
  else; the wizard switches that off explicitly (`transition:none`,
  `:hover{transform:none}`). Overriding only the background and border left
  the whole review sliding under the pointer.
- **The lifecycle block is ONE paragraph.** It says what happens next and what
  this type means for the rider (votable, or confirmed-not-voted) in a single
  sentence per type, `improve.lifecycle.funnel_votable` /
  `funnel_utility`. It never says "after a few of them agree": one counted
  confirmation promotes a dot to a full pin (map-and-search.md §12).
- **Every string the wizard renders itself is translated**, through
  `window.CC_IMPROVE_I18N` (`improve.step1.*`, `improve.step3.link_*`,
  `improve.review.*`, `improve.nav.submit`) — the readouts, the toasts, the
  climb states, the search notes, the review card and the photo-link source
  notes. The strings are text and are set with `textContent`; the wizard
  builds no markup at all (security-architecture.md §4.3). A missing key
  renders empty rather than printing its own name at a rider, and
  `tools/check-translations.sh` is what stops one going missing.
- The Back/Next bar is a sticky bottom row (`.navrow`, `position: sticky`) so
  the confirm control stays reachable under a tall map.

**A rider's needs-info answer is desk work, not personal mail** (owner
2026-08-03). The reply is *addressed* to the deciding curator: that address is
a lookup key, because `SubmissionQueue`'s LATERAL join reads the row to render
"Rider replied" on the queue card and in the map drawer. It is excluded from
`listFor()`, `unreadCount()` and `markAllRead()`, so it never appears in the
inbox a rider uses for their own contributions and never inflates the account
chip's badge. The rider still sees their own answer in their own thread: the
exclusion is skipped when the reader is the sender.

On the desk, a replied submission shows an **Answered** tag on its queue card,
beside the type tag, so a curator can spot it while scanning; the reply itself
is further down the card. The reply also flips the submission back to
`pending`, so it is back in the queue it left.

**The reply follows the submission into the history.** A decided submission
leaves the queue, so `history()` carries the same LATERAL join and the settled
row renders the reply.

**A settled row says what was decided, and opens it.** It renders the same
labelled change rows the queue card does, from one `labelledChanges()` helper
both share so the two cannot drift. The title links to **`/map?item=<id>`**, a deep link
resolved by DB id (`resolveLocalFeatureById`, covering CATALOG features and the
OSM pools); a settled submission is not in the pending payload, so
`?pending=<id>` cannot open it. Only **approved** rows link: a rejected item is
not on the map, and a link that lands nowhere is worse than no link.

**The record is its own page under the submissions desk, and both desks page
and search** (2026-08-03, owner; chips 2026-08-26). `/moderate/submissions/history`
carries the settled submissions; `/moderate/submissions` stays about what is still to
do. Queue and History chips on both pages switch between them, the same
pattern as the translations desk — History is not a top-level moderation
tab. Both take **25 rows a page** (`SubmissionQueue::PER_PAGE`)
and a **search** by title, submitter or submission number.

- The page query and its count share one WHERE builder per desk
  (`openFilters()`, `settledFilters()`), so a pager can never disagree with the
  rows it is paging.
- Search is `ILIKE` with the wildcards **in the bound value**, and `%`, `_` and
  `\` in what the curator typed are escaped — a `%` in the box matches a literal
  percent rather than silently matching everything.
- **The search finds a person only by what the card shows for them**
  (`SubmissionQueue::searchFilter()`, 2026-09-30). A submitter is matched by
  display name only when their profile is public, and by their `rider#`
  pseudonym always ([account-and-auth.md](account-and-auth.md) §9 "The rider
  pseudonym"): a private rider's card shows the pseudonym, so matching their
  real name would tell a curator which pseudonym the name belongs to. On
  History the deciding curator is matched by display name too, as the card
  names them (`DeskRider::colleague()`).
- **`#k7m2x9qa` or `k7m2x9qa`, in any case, is the submission with that code**
  (`submission.code`, below); an all-digit code also matches that running id.
  **`SUB-12`, `sub12` or `#12` is submission 12**. Both match nothing else;
  the desk's own scope and status still apply. An open one is on
  `/moderate/submissions`, a decided one on History, and a held, withdrawn or
  out-of-area one on neither. A bare number stays a title search ("Route 66").
  A code or number the desk does not hold, when the other desk does, gets one
  line under the empty list instead of nothing: "#k7m2x9qa has been decided, so
  it is on History. Open it there", or the same for an open one typed on
  History (`SubmissionQueue::locate()`). A held, withdrawn or out-of-area one
  still gets no line.
- Trash audit rows are merged into the history only on **page one of an
  unfiltered, unsearched** view. They come from a different table with no shared
  cursor, so interleaving them across pages would drop or repeat rows as the
  pager moved; and being content-free by design they have no title to match, so
  under a search they would surface as unexplained hits.
- The pager is plain links carrying the active filters, so a filtered page can
  be bookmarked and sent to a colleague, and a decision redirect comes back to
  the same view.
- **Both desks carry the same filter row** (country, region, type, category,
  search), built from the same markup, with the search field and pager styled once in
  the shell's stylesheet (`assets/styles/page/account/_shell_styles.css`), so
  neither desk renders an unstyled browser default beside a designed one.
- The history's country/region option lists describe the **settled** set, not
  the open queue (`statusTuple()`): a country with no open work can still have
  a record worth reading.
- **Category** (`?letter=`, owner 2026-09-30) is the kind of place, the same
  list the rider's `/account/contributions` chips offer: every
  `ItemType::placeKinds()` entry (all catalog types except routes, which have
  their own desk), in declaration order, labelled by `ItemType::labelKey()`.
  It filters on `submission.letter` with a bound parameter. Unlike the rider's
  chips, which show only kinds the rider has, the select lists **every** kind
  whether or not the desk holds one, so the control reads the same on every
  visit. A value that is not a place kind (`R`, an unknown letter, a slug) is
  ignored and the list stays whole (`ItemType::placeKindFromLetter()`), the
  same way an unknown `hstatus` is. The map's pending layer takes none of these
  filters.

**The regions desk filters by country** (2026-08-03, owner). Options come from
the regions the curator can see, built **before** the filter narrows them — a
list that shrank to the picked country would be a one-way door — and the row is
rendered only when there is more than one country to choose between.

**The settled row folds out to the whole exchange** (2026-08-03, owner's
choice of two proposals). Every needs-info question and every rider reply,
oldest first, behind a disclosure on the history row — the row stays one line
because most submissions never had a conversation. This is the only surface
that carries it: the queue card and the settled row show just the latest reply,
`change_history` records what was *applied* rather than what was *asked*, and
the reply is not personal mail. One query per page (`threadsFor()`), not
one per row.

The owner's other proposal — grouping the desk history by item — was **not**
built because it largely exists: `change_history` is already served per item at
`/map/item/{id}/history` and rendered as "Recent changes" in the map drawer,
which the history row's `?item=` link opens in one click.

**The account chip's open count says where it points** (2026-08-03,
owner asked twice what the number referred to; 2026-08-26 the total grew).
The bulb on the avatar is the sum of unread messages, open submissions
in the curator's area, and open translation proposals — `0` for any
queue the visitor cannot see. Each contributing row inside the menu
repeats its own count, from the same `{% set %}`s, so the two can never
disagree: the bulb says something is waiting, the row says where.

**The tab strip scrolls sideways or not at all.** The tabs sit in
`.dtabs-strip` inside `.dtabs`, so the More dropdown beside the strip is not
inside a clipping box. `.dtabs-strip` sets `overflow-x:auto` for the horizontal tab list, which makes the other axis
compute to `auto` as well (CSS overflow), so one pixel of vertical overflow
would grow a scrollbar track beside the tabs. `overflow-y:hidden` pins it, and
the strip then clips whatever reaches below its edge. So the active tab's
orange underline is an inset `box-shadow` inside the tab's own box, never a
border pulled over the bar's edge. A pulled border was cut off on the
personal bar and cut to one pixel on the moderation bar (owner-reported
2026-09-19). Both bars share these rules (`account/_shell_styles.html.twig`),
with `.3rem` between tabs and `.85rem` of side padding in each.

**`hidden` must actually hide.** An author rule that sets `display` beats the
UA's `[hidden]{display:none}` (author styles win over UA styles regardless of
specificity), so an element whose display comes from a class would ignore the
attribute. One rule, `#wiz [hidden]{display:none}` in
`assets/styles/page/contribute/improve.css`, makes every `hidden` in the wizard
hold; `#wzChange` ("Change location") depends on it, since improve.js keeps it
hidden for climbs (the three-point editor is directly editable) and for
non-confirm edits.

**No "Fix location" on a climb, and no "Where is it?" on an existing item**
(2026-08-03, owner):

- The drawer's **Fix location** action is what unlocks a *point* item's pin: a
  point opens its edit form on a compact, view-only confirm map, and
  `fix=location` is the thing that expands it. **Letter N has no such gate** —
  the three-point editor is live the moment the form opens, foot, summit and
  steepest all draggable. Both links therefore landed on an identical page, and
  a second door into one room reads as a second room. Gated to `'N' !==
  layer.letter` in `drawer.js`.
- **"Where is it?" only asks a question nobody has answered yet.** An existing
  item's location was settled when it was created, so an edit's step 1 heading
  is *"Check the location"* over the already-written "This location is already
  set — check it looks right, or change it." Add mode keeps the original
  question. improve.js's confirm-help swap writes the sentence the server
  already rendered.

**Placing a climb is explained before it is attempted, and it is undoable**
(2026-08-03, owner request). A climb is not a dropped pin: three points in
order, with the road between the first two snapped for you, and nothing on
screen would ever suggest that a *third* tap marks the steepest ramp. Step 1
therefore carries a four-line how-to for letter N — tap foot then summit, tap
again for the steepest ramp (optional), drag any marker to correct it, and Undo
takes back the last thing you did.

**A hand-placed steepest marker stays where it is while the route changes**
(owner 2026-08-03). Dragging or re-tapping the marker sets `steep.manual`;
extending the climb then relocates nothing the rider placed, and only the
numbers around it change. An automatic marker is re-derived from every new
profile, because the line decides where the steepest ramp is
([edit-items/N-climbs.md](edit-items/N-climbs.md)).

**Its percentage is read at its own position, never off the display bars.**
How steep a ramp is, is a property of the ROAD, so a figure that moves when
the rider moves the other end is a measurement artefact. The display bars are
bins over the *whole* climb (`BIN_LADDER`, at most `MAX_BARS` 25, in
`App\Elevation\ClimbProfiler`), so a longer climb widens every bin and averages
a short ramp flat. A hand-placed marker's % is therefore the server's sustained
window of up to 250 m (`MAX_WINDOW_M`) centred on it (`sustainedAtSteep`,
returned by `window.Cc.profileFromRoute()` on every profile), the same
measurement as the maximum. A bar lookup keyed on cumulative distance is the
fallback for a drag before the first profile resolves.

The one case that moves a hand-placed marker is the route no longer passing
it: shorten the climb past the steepest ramp and it would otherwise float
beside a road that is no longer part of the climb. Then it is re-derived,
because a marker stranded off the climb is wrong however it got there. "Still
on the climb" is nearest-route-vertex within **100 m** (`STEEP_ON_ROUTE_KM` in
`climb-editor.js`); the snap through our Valhalla returns roughly 40 m vertex
spacing, so a marker on the road sits well inside it while one left behind by
a shortened route is hundreds of metres out.

A failed or timed-out elevation fetch does not delete the marker: the position
is a fact about the climb, and only the % needs a gradient to refresh.

`mountClimbEditor` keeps a snapshot stack (25 deep) and exposes `undo()` /
`canUndo()`:

- Every act snapshots first: a map click, a marker drag (on **dragstart** — by
  dragend the marker has already moved, and a mis-drag is precisely what Undo
  is for), and **Reset**, which is the most expensive mistake on the editor.
- Snapshots are values, and restoring rebuilds every marker from state, so an
  undone drag cannot strand a stale pin. Route and gradient arrays are copied
  because the snap and elevation resolves mutate them in place, and an undo
  invalidates anything in flight — a late resolve must not paint the gradient
  of a route that no longer exists.
- The control is revealed by `onHistory` only once there is something to take
  back: a permanently dead button teaches nothing.

### 1.2b What is already mapped here, on the locate step

**The wizard's map shows the places of this kind already around the pin**, so
somebody about to add one can see they are about to add it twice. Fetched from
`/map/coverage/nearby` on every map move, filtered to the letter being added,
and it carries both halves of the atlas: rows we hold (`curated: true`, drawn
in trail green) and OpenStreetMap records we have not taken in (pale). The
distinction is the useful one for the question being asked, because adding on
top of one of ours is a duplicate while adding beside the other is often the
whole point.

Each entry carries its position as `ll: [lat, lng]`
(`CoverageRepository::entry()`), and the overlay reads it in that order.

**Below zoom 11 it says so** rather than going quiet. An empty map reads as
"nothing is mapped here", which is the opposite of the truth and exactly the
wrong thing to tell somebody about to add a place; the note (`known_zoom`) says
to zoom in. Above it the note counts what is in view and how many are already ours.
Climbs are exempt: a climb is a line, and a dot beside it answers nothing.

### 1.3 Segment carrier

Segment-located types (road surface, `LocationMode::Segment`) POST their drawn
endpoints through a **hidden `segment` field** added by `ImproveType`: the
wizard writes `{"a":[lng,lat],"b":[lng,lat]}` JSON when both taps are placed
and clears it on reset/incomplete. The value lands in `Submission::payload`.
The drawn endpoints must never live only in JS memory, or a submit loses them.

### 1.4 Edit binding and refusals

`ContributeController::improve()` binds the edit flow to a real item:

- The `item` query param must be a digit string resolving to an item in an
  editable state; a slug, missing id, or unknown id falls through to the
  **unbound explainer** (`improve.unbound_*` keys, CTA to the map) — never a
  fake default editor.
- A `type`/letter mismatch between the param and the resolved item also falls
  through to the explainer (editing the wrong item is worse than editing none).
- **`type=R` is always refused** (route/item id-collision guard): route ids
  live in `recommended_route`, a separate sequence from `item`, so resolving a
  R id against the item table would bind an unrelated item. Riders interact
  with routes via the community loop ([route-domain.md](route-domain.md)).
- **The explainer says WHY when the link named a target** (owner 2026-09-16).
  "Pick a place to improve" is no answer to a rider who picked one.
  `renderUnbound($reason)` takes one of three:
  `route` ("Routes are not edited here", `improve.unbound_route_*`) for a
  `type=R` link, `missing` ("That place could not be opened",
  `improve.unbound_missing_*`) for a link that named an `item` or a `ref` this
  rider cannot open (gone, not served, not theirs, wrong type for the id), and
  none for a bare `/improve`, where "pick a place" IS the answer. The reason
  is on the section as `data-reason` so a test can assert which one ran. The
  map draws no "＋ add" link for a route field (map-and-search.md §6.2).
- The form is prefilled with the item's current `name` + attribute values;
  was → now is computed server-side at submit (§3.2), never trusted from the
  client.

### 1.5 The receipt offers the way forward, not only the way back (2026-08-31)

The receipt prints a real submission id, and Contributions
(`/account/contributions`) is the page that tracks it: where a rider answers a
curator's question and sees the decision. So the receipt carries two buttons.

Two buttons, and the order is the argument: Contributions is the forward action
and carries the weight, back to the map is the way back and stays quiet. They
wrap rather than squeeze, because two full-width buttons on a phone read better
than two half-width ones with a label broken across lines.

The improve receipt only. The vote receipt is a different flow for a deferred
feature, and giving it the same treatment would be guessing at where a vote
should send somebody.

### 1.6 A curator's own edit is applied at once (2026-09-06)

Owner: "If I change anything on an item when I have curator rights I should not
have to approve it." Deliberately NOT a new mechanic: `CatalogContributionService::applyIfCurator()` runs
`ModerationService::decide(approve)` on the edit it just filed, as the same
person, so the item change, the `change_history` rows, the OSM re-check on a
move and the area check are exactly the ones the desk button would have made.
Outside the curator's assigned areas the edit queues like anyone's
(`OutOfScopeException`). The receipt then reads "Change applied" instead of
"Suggestion submitted" (`ContributionReceipt::$applied`,
`improve.receipt.applied_*`).

**A NEW place too: the wizard asks the identity question** (owner
2026-09-12). Approving a new place needs the OSM answer first
(catalog-data-model.md §5b), so for a curator the wizard asks it on the locate
step: `OsmLinker::nearby()` candidates
for the point, served curator-only by `ContributeController::osmNearby()`,
plus "Not in OpenStreetMap" as the last choice. A candidate this atlas
already holds is not offered as a refusal: it carries that row's id from
`OsmLinker::claimedBy()` and becomes a link to the entry, "Use the existing
entry", because somebody about to add a place that is already here wants the
place and not a grey box (owner 2026-09-12). **Answering is required**: the
locate step's Next stays shut until it is, which is why the question carries
no "you may skip this" line. One line says what the list is, same kind
of place and within `OsmLinker::LOOSE_M` of the pin, with the radius passed
from the constant so the sentence cannot drift from the query (owner
2026-09-12: a paragraph of explanation went, but "already linked to another
entry" without the scope reads as a rule about nothing in particular).

The known-places note from §1.2b is suppressed wherever this question is
asked. That note counts whatever is in the map view; this counts a fixed
250 m around the pin. Two different numbers about the same worry, on one
screen, is one too many. The answer rides in the `osmAnswer` form
field, `ContributeController::addPlace()` hands it to the service as
`_osm_answer` (the plain add arm; the from-OSM arm never asks), and
`CatalogContributionService::answerOsmIfCurator()` records it
before `applyIfCurator()` runs, with the desk's own exclusivity guard: a
taken ref is not recorded and the place queues, where a human sees the clash.
Unanswered, the place queues, so the question is an opening and never a
barrier. A place taken from an OSM node answered it by
construction and needs none of this.

**A rider is never asked** (§5b). The block, the script and the endpoint are
all behind `ROLE_CURATOR`, and an `osmAnswer` sent by a rider is ignored by
the service rather than trusted.

The promise matches the result (owner 2026-09-07: the admin's own name edit
went live at once, but the wizard had said "Submit for review"). On an EDIT
by a user who reaches `ROLE_CURATOR`, the wizard's button reads "Apply
change" (`improve.nav.submit_applies`) and the lifecycle box reads
`improve.lifecycle.heading_curator` / `funnel_curator`, which also says an
edit outside their areas still queues. `improve.html.twig` sets
`self_applies` once at the top. On a curator's ADD the answer is not known
when the page renders, so both lifecycle blocks ship and
`assets/contribute/osm-answer.js` shows whichever the answer makes true.
Pinned by `CuratorWizardCopyTest`.

**Optional "Mark it confirmed"** (owner 2026-09-07: "the Eiffel Tower will be
there without a French rider confirming it, but a fountain the moderator
remembers from a holiday tour may be out of date"). On that same applying
edit, and only on a row that offers the `exists` stance, the last step shows
one tick box, OFF by default: "I know this place is there now. Mark it
confirmed." (`improve.review.confirm_now`, form field `confirmNow`, never
part of the change set). The box is not offered once the curator's own
drawer confirmation is already on the row (owner 2026-09-10: a box that asks
what you already did is noise). Ticked, `CatalogContributionService::confirmNow()`
records the SAME drawer confirmation the "Still here?" button writes
(`ItemConfirmationService::record()`, source `drawer`), so the curator's tick
verifies the row exactly as their click would; the receipt then reads
`improve.receipt.applied_confirmed_body` (`ContributionReceipt::$confirmed`).
The self-apply also runs when the edit MERGES into the curator's own open
submission on that place (§7.3b), so a curator never finds their own words in
the queue (`testACuratorsEditAppliesEvenWhenItMergesIntoAnOpenSuggestion`). The box is
ignored on an edit that queues, so a rider cannot tick past the review.
Pinned by `CatalogContributionServiceTest::testACuratorsEditCanAlsoConfirmThePlace`
and its two siblings.

The tick alone is a contribution: a curator who changes no value and ticks the
box can press "Apply change" (`improve.js` `confirmTicked()`), and the server
records the confirmation with no edit filed. On a live place the receipt reads
`improve.receipt.confirmed_body` and shows no reference. A rider's tick alone
is still "nothing changed". Pinned by
`testACuratorsTickAloneConfirmsALivePlace` and
`testARidersTickAloneIsStillNothingChanged`.

**A rider's waiting new place, reviewed by a curator.** Opened from the queue's
✎ (`sub=<id>`), the place is still `submitted`, so nothing a curator does here
puts it on the map. The lifecycle box reads `improve.lifecycle.funnel_review`
instead of the curator funnel (`reviewing_waiting`). A changed value is an
edit applied to the waiting place in the curator's area, and the rider's
submission still waits; the receipt reads `improve.receipt.waiting_*` with a
link to the decision on the map (`ContributionReceipt::$waitingOn`). A tick is
kept on the waiting place without verifying it, and approval verifies it
(`ItemConfirmationService::verifyIfVouched()`, run by
`ModerationService::approveNew()`): a curator's confirmation, or enough
riders', counts from the approval. A waiting road that is added to the road it
lies on carries its confirmations to that road
(`ItemConfirmationService::carryVouches()`, edit-items/A-road-surface.md, "A
road on a stretch we hold adds to it"). The map card then reads "You already confirmed
this place" (`d_also_confirmed`, from `ItemConfirmationService::vouchedAmong()`
per viewing curator, `confirmedByMe`) instead of offering "Also confirm"
again. Pinned by
`testACuratorCorrectsARidersWaitingRoadBeforeDecidingIt`,
`testACuratorsTickOnAWaitingRoadVerifiesItWhenItIsApproved` and
`CuratorWizardCopyTest::testACuratorReviewingAWaitingPlaceIsToldItStillWaits`.

**A curator's own new place, too (owner 2026-09-10: "I do not have to approve
my own actions").** The same `applyIfCurator()` runs on a curator's NEW place
at intake, under the same rule the desk button obeys: approval needs the OSM
question answered (catalog-data-model.md §5b). A place taken from an OSM node
(`/improve?ref=node/...`) has answered it by construction and applies at once;
the wizard then reads "Apply change" and offers the same "Mark it confirmed"
box, whose tick records the same drawer confirmation and verifies the row on
the curator's word. A place from a bare pin applies once the curator answers
the locate step's OSM question (above); left unanswered it queues, the receipt
says "submitted", not "applied", and the box is ignored. Section 6.3 still
holds for riders: a submitter's own form answer never counts. Pinned by
`testACuratorsNewPlaceFromAnOsmNodeIsAppliedAtOnce`,
`testACuratorsNewPlaceIsAppliedWhenTheyAnswerNotInOsm`,
`testACuratorsNewPlaceIsAppliedWhenTheyLinkAnOsmObject`,
`testACuratorsNewPlaceCanAlsoBeMarkedConfirmed`,
`testACuratorsNewPlaceStillQueuesWithNoOsmAnswer` and
`testACuratorsNewPlaceWithoutAnOsmAnswerStillQueues`.

**What still queues is for another curator (owner decision, 2026-09-30).**
The owner kept this behaviour as policy: own edits inside the area, and own
new places with the OSM question answered, apply at once; work outside the
area and new places without an OSM answer queue. A curator does not decide
their own queued submission, or one by somebody close to them. That is a
rulebook rule (RB-DONT-04), not a code guard: `ModerationService::decide()`
does not compare the curator with the submitter. Only the Translations desk
refuses self-review in code (`App\Translation\Exception\SelfReviewException`).

## 2. Intake boundary: `SubmissionDraft`, validate twice

One envelope DTO, not eleven: `App\Contribution\SubmissionDraft` carries
`ItemType $type`, `title`, `lat`/`lng`, `array $attributes` (registry-keyed),
`?int $itemId`, `?string $note`. Per-letter field shape stays registry data
(`CatalogFormRegistry`), not classes. Constraints on the DTO:

- `title`: `NotBlank`, `Length(max: 200)`,
  `NoSuspiciousCharacters(locales: [en, fr, nl, de, es])`, plus a
  `Regex(/\p{Cf}/u, match: false)` that closes the lone-zero-width-character
  gap ICU's spoof checker leaves open (the same guard is centralized in
  `CatalogFieldConstraints` for registry text fields).
- `lat`/`lng`: `Range(±90 / ±180)`; `note`: `Length(max: 2000)`.
- Class-level `#[ValidAttributes]` validates the attribute map against
  `AttributeVocabulary` — the same vocabulary the importer enforces, so intake
  and import can never diverge.

**Validate twice, define once:** forms validate on submit (UX);
`CatalogContributionService::submitDraft()` re-validates the DTO via
`ValidatorInterface`. The service-side pass is the only validation a future
JSON API path would get, so nothing may rely on form-only checks.

**Rate limiting** (thresholds are config, not literals — TDD asserts against
these keys):

| Limiter | Policy | Current value | Where |
|---|---|---|---|
| `contribution_submit` | sliding window, per user | 20 / hour | `web/config/packages/rate_limiter.yaml` |
| `contribution_submit_curator` | sliding window, per curator or admin, instead of the above | 300 / hour | same file |
| `route_propose` / `route_suggest` / `ride_check` | own limiters | full inventory: [security-architecture.md](security-architecture.md) | same file; contract owned by [route-domain.md](route-domain.md) |

A 429 surfaces as a translated message that names the limit and the time to
try again (`contribute.error.rate_limited_hour`, `LimitReached`,
[security-architecture.md](security-architecture.md) §7). Note
an ordering asymmetry that is deliberate per channel: item intake consumes a
limiter token **before** validating the draft
(`CatalogContributionService::submitDraft()`), while the route-suggest channel
runs its cheap validation before consuming quota (a 422 must not cost a token
there — expensive GPX work still consumes first; see
[route-domain.md](route-domain.md)).

Geometry and jurisdiction are resolved **at submit**: `SpatialResolver`
derives `country_code` + `region_id` with the same parameterised spatial
containment logic as import. For edits on non-point items, a representative
point (first coordinate of the item's geometry) anchors the submission pin.

**What intake does not accept: votes.** `CatalogContributionService::submit()`
routes exactly two kinds: `'add'` becomes a new-item submission, `'improve'`
an edit submission. Every other kind falls to a `default` arm that persists
nothing and returns a `ContributionReceipt` with `persisted: false`. Nothing
sends a vote there: the season ballot (`/vote`, `App\Controller\BallotController`)
writes `season_vote` through `App\Vote\BallotService` and makes no submission
and no curator task (route-domain.md §8c, §8d).

**The Routes desk carries a non-queue section.** Below its two queues it
lists the active routes of the curator's regions, one group per region, so
a curator reaches a live route
without finding it on the map (route-domain.md §5.2). It is a curator surface
like the rest of the desk, scoped by `ModerationScope`, and it decides
nothing: the rows are links into the route's own desk form.

**The rider's reply is not submissions-only.** `messages_reply` also answers a
curator's message on the `correction` channel, while that route correction is
still `pending`, delivering it to the curator who wrote it and flipping no
status (a correction has no needs-info state). The Routes desk card shows the
latest rider answer and an **Answered** tag from the same `user_message`
LATERAL join the submissions desk uses (route-domain.md §7.1).

## 3. Submission persistence

### 3.1 `submission` (entity `App\Catalog\Entity\Submission`)

| column | type | notes |
|---|---|---|
| `id` | bigint identity | the running number: links, the admin log and the command line name it `SUB-<id>`, the public API `submission_id` |
| `code` | varchar(8) UNIQUE NOT NULL | what people read and quote, shown `#k7m2x9qa` (`App\Moderation\SubmissionRef`): eight random Crockford base32 characters in the rider handle's alphabet (no i, l, o, u), so it says nothing about how many came before. The `submission_code` BEFORE INSERT trigger draws it through `submission_new_code()`, so a raw SQL insert gets one too and a clash draws again (`Version20261022040000`). Receipts, messages, statements of reasons, the rider's list and the curator room use it |
| `type` | varchar(8), enum `SubmissionType` | `new` \| `edit` \| `hazard` \| `photo` \| `text`; queue renders all five, intake produces `new`/`edit` and `text` (§3.1b) |
| `letter` | varchar(1) | effective range A–G, N–Q (R bypasses this table: a rider asks for a route change through `route_suggestion`, route-domain.md §7.1); `''` for `text`, which has no catalog kind |
| `item_id` | bigint NULL | set for `edit` at submit; set for `new` when the item row is created in the same transaction; NULL for `text` |
| `user_id` | bigint NULL | submitter, deliberately **no FK** (`0` is the system actor). Account deletion sets it to NULL, so the row survives as anonymous data (account-and-auth.md §6.3, `CatalogDeletionHook`) |
| `api_app_id` / `external_author_ref` / `external_author_name` | bigint / varchar(64) / varchar(80), NULL | a contribution from a registered partner app (public-api.md §8): the app, its opaque reference for its author, the name the author chose to share. Such a row has `user_id` NULL (CHECK `submission_one_origin`) and always a reference (CHECK `submission_app_author`); the desk names it "Sam (Example Rides)" (`DeskRider::ofApp()`), and a decision messages nobody |
| `status` | varchar(12), enum `SubmissionStatus` | `pending` \| `approved` \| `rejected` \| `needs_info` \| `withdrawn` (§3.4) \| `trashed` (§6) |
| `title` | varchar(200) | queue/drawer display |
| `geom` | geometry(Geometry, 4326) | pending-pin location — always a Point in practice |
| `country_code` / `region_id` | varchar(2) / bigint NULL | resolved at submit (§2) |
| `changes` | jsonb | `{field: {"was": …, "now": …}}` (§3.2) |
| `payload` | jsonb | raw validated form data, durable record of what was submitted (includes the segment carrier, climb geometry, non-registry form fields) |
| `decision_note` / `decided_by` / `decided_at` | text/bigint/timestamp, NULL | decision columns live **on the row** — the submission row is the institutional audit record; no separate decision table. `admin_action_log` stays reserved for admin-on-user actions |
| `created_at` | timestamp | |

Indexes on `status`, `country_code`, `region_id`, `item_id`, `user_id`, plus
a GIST index on `geom` (`idx_submission_geom`).

### 3.1b Town and region texts: anyone proposes, a curator of the region approves (2026-09-30)

Owner 2026-09-30: "Town texts and region texts: everybody should be able to
edit them, every signed-in user. The curator for that region gives the
approval. We need to make clear to users they can edit those texts." Two
texts are in scope: a town card's text in one language
([map-and-search.md](map-and-search.md) §6.5) and a region page's about text
(lead) in one locale.

**One way to moderate.** A proposal is an ordinary submission of type `text`
in the one queue: the same reject / needs-info decision on the map drawer,
the same message thread, the same withdraw (§3.4), the same History desk and
the same retention (§8). No second moderation surface exists. Approve is the one
difference: it happens on the text's ✎ form, where the curator decides the
Wikipedia credit (below, "The Wikipedia credit"); the drawer's Approve on a
`text` submission opens that form.

**The form.** The town card (`places.js`, the line is drawn by
`assets/map/town-text.js`) opens one small form for its text
(`PlaceTextController`, route `town_text` `/town/{osmType}/{osmId}/text`,
ROLE_USER; a visitor is sent to sign in and comes back to it). A region's
two texts and its figures share one page in three steps, the region editor
(§3.1g); `region_text` `/regions/{slug}/text` opens it at the geography
step, and what follows about the town form holds for that step. A text's credit line ends in two ringed icons, the
same on the card and on the region page (owner 2026-10-01: "attribution
style report and edit must look the same"): a "!" labelled "Report this
text", to the one report door ([content-reports.md](content-reports.md);
target `town` on the card, `region` on the page), and a pencil labelled
"Edit this text" ("Sign in to edit this text" for a visitor on the card),
which opens the form. One markup and one stylesheet draw them: the Twig
partial `partials/_text_credit_actions.html.twig` on the region page and
`textCreditActionsHtml()` in `town-text.js` on the card give the same
`<span class="tc-acts">` with `a.ring-ico.ring-ico--report` and
`a.ring-ico.ring-ico--edit` (`tests/js/text-credit-actions.test.mjs` renders
the partial and compares it with the script's output byte for byte), and
`styles/text-credit.css`, loaded on every site page by
`partials/_head.html.twig` and on the map page, holds the credit line's type
(`.tc-line`: small mono capitals, its text links underlined) and the one
definition of the ringed icon (`.ring-ico`, also the "!" leading every
"Report this ..." link on the map and the site). The icons are never
underlined; the credit line's text links (Wikipedia, the credit, the
licence) are. A card or page
with no text has no credit line, so it carries one plain link instead: "Write
a text for this town" ("Sign in to write a text for this town" for a
visitor) or "Write a text for this region". There is no sentence beside
either (owner 2026-10-01). A language select defaulting to the page language,
offering only the languages this deployment serves, by their own names
(`App\Routing\Languages`, dev-environment.md §7 i18n; a send naming any
other language is refused with `place_text.error.lang`, "Pick one of the
languages in the list.", 422, nothing filed); above the box, the
text readers see now in that language as a read-only quote labelled "Current
text" ("There is no text in this language yet." where there is none;
switching the language swaps it); the box itself starts empty and keeps what
the rider typed, with a polite live count "x of 1200" under it (the server
enforces the limit either way); at most 1,200 characters folded to one
paragraph; an optional
note for the curator (the card body, `payload.details.note`), and, where
there is an article to adapt (for a town: the card's fetched article in that
language; for a region: the article in that locale or English), a required
fieldset "Where your text comes from" with two radios and no default,
"Based on the default Wikipedia text" and "I wrote my own text" (owner
2026-10-01: "Required one of the 2. Same for the regions."; `name=derived`,
values `adapted` / `own`). The language select shows it for a language with
an article and hides and disables it for one without, so its required radios
never block the send. On the region editor a language whose geography text
was written here starts with the answer it was approved with ticked
(`data-sources`, 2026-10-25), so an edit is not asked again; switching the
language ticks that language's answer until the writer ticks one. A send without an answer where there is an article is
refused (`place_text.error.source_required`, "Say where your text comes
from: adapted from the Wikipedia article, or your own text.", 422, nothing
filed, the words and the answer kept in the form). The answer is the
writer's claim only, shown to the approving curator as a hint. Save (`place_text.submit`) and Cancel sit side by side as a primary and a
secondary button of one height (`.btn-p`, `.btn-g`); below them, in small
print, the licence line says the text is published under CC BY-SA 4.0 and
credited to the writer by public name, else rider handle; no tick box, as for
place edits (moderation-and-contribution.md §1).

**A region's geography text links its sources** (2026-10-24), as the
history text does (§3.1c): `[the words that describe it](https://address)`
links those words, and every link rule of §3.1c holds for it
(`PlaceText::links()` names the two region targets). The 1,200 characters
are what a reader sees (a link counts its words,
`RegionStory::readableLength()`), under a cap of 3,000 stored
(`RegionLead::RAW_MAX`, the box's `maxlength`); link words name the source
(`generic_anchor`); only https links (`http_link`); every link is checked
live as it appears and again on a send; a problem link needs the writer's
tick and the approving curator's (`_links.writer`, `_links.approved`, the
drawer's Approve refused as for a history text). The geography tick is its
own (`text_links_confirmed`), apart from the history text's
(`links_confirmed`), and a send refused for want of it opens the geography
step with that tick asked. The geography step and a geography text's
correction form carry the same link editor as the history text
(`contribute/_linked_text_editor.html.twig`; every id starts with the
box's, `pt-text-*` and `pt-story-*`, so two editors share the region
editor). The text keeps its paragraphs as the history text does
(2026-10-25): each line break starts one, stored joined by a blank line
(`RegionStory::normaliseText()`), and a paragraph break counts as the two
characters it is stored as. Its "How to write it" adds the link and italics
steps of §3.1c (`contribute/_link_howto_items.html.twig`) after "At most
1,200 characters. Start each paragraph on a new line. Link addresses do not
count." A town card's text stays one paragraph. The region page shows a
local lead's links as it shows the history text's (`RegionLead::resolve()`
gives `parts`, drawn by `pages/_story_parts.html.twig`); a harvested
Wikipedia lead links nothing. The Regions desk (`moderate_regions_about`)
holds a curator's lead to the same caps and link rules; it has no tick, so
a changed lead with a problem link is not saved
(`moderate_regions.about.flash_links`, naming the addresses), and the
curator writes it in the region editor, where they can confirm it. A town
card's text links nothing.

**The row.** `type = text`, `letter = ''`, `item_id` NULL, `title` = the
town's or region's name, `changes = {"text:<lang>": {was, now}}` (`was` is
the text readers saw at proposal time), `payload = {target: town|region, ref:
"node/123" | "<region id>", lang, text, derived, details: {note}}`
(`derived` is the writer's claim until approval, then the curator's
decision; approval adds `_credit`, below). An unchanged text is sent back
(for a town, the words alone decide: the claim by itself changes nothing a
reader sees); a second proposal for the same text and
language while the first is open amends it (§7.3b). Proposals spend the
`contribution_submit` limiter.

**Which curators see it.** A region text is filed in that region. A town text
is filed in the region the town lies in: `town_place` keeps one point per
OpenStreetMap ref, read by the server from OpenStreetMap
(`TownPlaceRepository::locate()` through `OsmElementApi::point()`: a node is
its own point, a way the mean of its nodes, a relation its `admin_centre` or
`label` node, else the mean of its nodes). It is never taken from a request:
the card endpoint and the text form carry no point, because a point a client
could name would let anyone file a town in any region, or in none, and let a
curator place a town inside their own area to write it unreviewed (security
audit 2026-10-04). The lookup happens the first time a text needs the point,
and only for a town whose card somebody opened (that read already spent the
third-party budget, map-and-search.md §6.5); until then, or while
OpenStreetMap does not answer, the town has no known place and the form says
so (`place_text.error.no_location`). A row with `from_osm` false holds a point
a reader's map sent (`Version20261004140000`): it is not trusted and is
replaced at its next use.
`SpatialResolver` puts the point in a region (smallest wins), and area scope
(moderation-and-contribution.md §9) does the rest. A town outside every
region files with a NULL region, which every curator's desk shows
(moderation-and-contribution.md §9.2) and which is no curator's own area (see
**Curators.** below). The pending pin is the town's point or the region's point
on surface.

**Approve writes** through the same stores the curators' pens use
(`PlaceTextWriter`): a town text becomes the card's local text for that
language (`TownSummaryRepository::overrideText()`: row local from then on,
`edited_by` = the writer, `approved_by` = the approving curator,
`submission_id`, `derived` = the curator's credit decision, true only where
the row has an article); a region text becomes that locale's lead in
`region.context_curated` (`{text, derived, userId, approvedBy, submissionId,
at}`, the other locales untouched; the adaptation claim stands only where an
article exists). Reject, needs-info and withdraw leave the text readers see
as it was. The submission row keeps who proposed, who decided and was/now,
as for every submission.

**The Wikipedia credit: the approving curator decides it (owner 2026-10-01:
"moderator should decide when approving if the wikimedia attribution/link is
still needed. Required field.").** Every approved text stores whether it is
based on the Wikipedia article: `town_summary.derived` for a town
(migration `Version20261001120000`, which set it true on the local rows that
existed, where the row has an article: the credit they showed, the
licence-safe reading) and the `derived` of the locale's `context_curated`
entry for a region. Where the text's language has an article to credit
(`PlaceTextWriter::hasSource()`), approving it takes the curator's explicit
choice, with no default: on the correction form a required fieldset
"Wikipedia credit" with two radios, "Keep the Wikipedia credit: the text is
based on the Wikipedia article" and "Drop the Wikipedia credit: the text is
written fresh", the hint "Approve needs this choice. Keep the credit while
the text still uses the article's words or facts as its base. Drop it only
when the text is written fresh.", and the writer's claim under it ('The
writer says: "Based on the default Wikipedia text".' or 'The writer
says: "I wrote my own text".'), when they made one. The writer's own radios
are not on this form: the curator's choice is the decision. Save correction carries `formnovalidate`: it needs no
choice. `PlaceTextProposals::approve()` refuses a missing choice
(`place_text.error.credit_required`, 422, nothing kept). Where there is no
article there is no question and the text is approved as the writer's own
(`derived = false`). The decision is recorded in the approval's transaction
on the payload: `derived` becomes the decision and `_credit = {by, at,
claim}` records who decided, when, and what the writer had claimed.

No other path approves such a text without it. `ModerationService::decide()`
refuses `approve` on a `text` submission whose language has an article and
whose payload carries no `_credit` (`PlaceTextWriter::creditUndecided()`,
`TextCreditUndecidedException`); `ModerateController::decide` answers the map
with 422 `{error: "text_credit_undecided", form: "/moderate/text/{id}"}` and
the desk with the flash "Approve this text on its form (✎): you choose there
whether the Wikipedia credit stays.". The drawer's Approve on a `text`
submission is a link to `/moderate/text/{id}` in a new tab (title "Approve on
the text's form, where you choose whether the Wikipedia credit stays");
reject and needs-info stay on the map. The queue card has no decision
buttons (decisions are made on the map, moderation-and-contribution.md
§5.2), and there is no bulk
approve. A curator's own text applied at once inside their area
(`applyIfCurator`) records their own answer on the form as the decision, the
same way.
The curators' direct pens decide it themselves: the Regions desk's per-locale
tick and, on `/moderate/town/{osmType}/{osmId}`, the same tick per language where
the row has an article (checked while the box starts from the fetched
article, else as stored). Rulebook RB-TOWN-07.

**Credit.** A text written by someone other than the curator who approved it
names the writer. On the card (`townCredit()`, `townCitesWiki()` in
`town-text.js`; the endpoint carries `derived`): kept, the Wikipedia link
and "Edited by {name}, after Wikipedia CC BY-SA 4.0"; dropped, or with no
article, no Wikipedia link and "Written by {name}, CC BY-SA 4.0". On the
region page: kept, "Adapted from Wikipedia by {name}:" with the article's
link and "· CC BY-SA 4.0"; dropped, "Written by {name}, CC BY-SA 4.0" with
no article link ("Written by this region's curators, CC BY-SA 4.0" for a
curator's own text), CC BY-SA 4.0 linked to the licence as on every variant
(owner 2026-10-01). The credit names the writer
only, never the approving curator (owner 2026-10-01: drop "approved by our
curators"); who approved stays on the row (`approved_by`, `approvedBy`). The name is the public display name, else the `rider#`
handle (`DeskRider::of()`). A curator's own text keeps "our curators".

**Curators.** A curator's own proposal inside their area applies at once
(moderation-and-contribution.md §1.6: the proposal is filed and approved in
the same request); outside it, it queues like a rider's. The direct pens stay
for a curator's own area: the Regions desk about page (unchanged language
entries keep their writer's credit on save) and `/moderate/town/{osmType}/{osmId}`,
which is limited to towns whose point lies inside the curator's areas. Both
ask `ModerationScopeProvider::coversRegion()`, which is `allowsRegion()` minus
one case: a NULL region. Work with no region is on every curator's desk, so
any curator may decide it, but it is in no curator's own area, so only a
global curator writes it unreviewed. A curator outside the town's region, a
limited curator for a town in no region, and a limited curator for a town
whose point cannot be read yet (fail-closed) are sent to the proposal form
with a note saying why.

**A curator corrects a waiting text before deciding it (owner 2026-10-01:
"I should be able to edit it. Typos etc.").** The Text card carries the ✎
(and its title links to the same place), as a place edit's does:
`/moderate/text/{id}` (`moderate_text`, `PlaceTextController::correct()`),
opened in a new tab like the place form. It is the proposal form in
correction mode: the text readers see now in the proposal's language,
read-only, as "Current text"; the box prefilled with the rider's proposed
text, with the same "x of 1200" count; the language select fixed (disabled)
to the proposal's language; the rider's note read-only as "The rider's note"
in place of the note field (nothing when they left none); where an article
exists, the "Wikipedia credit" choice with the writer's claim as its hint
(above); an optional "Note to the writer" box (up to 2000 characters, the
limit of the map's decision form); the buttons Approve, "Save correction"
and Cancel (back to the queue); no licence line, since the lead says the
text stays credited to the rider. Save correction
(`PlaceTextProposals::correct()`, CSRF `moderate-text`) **amends the rider's
submission in place and applies nothing**: `payload.text` and the `now` side
of `changes` carry the corrected words, `was` stays what readers saw when the
rider sent it, the writer (`user_id`), status (pending or needs-info), note
and thread are unchanged, and `payload._corrected = {by: <curator id>, at,
from: <the rider's words>}` records the correction (the writer's
adaptation claim stays theirs; the credit is decided at approval); `from` keeps the rider's first words however often the text is
corrected. The page then returns to the queue with "Correction saved. The
suggestion still waits for your decision.", and the card shows the
corrected text in its diff and a "Corrected" tag (`moderate.corrected`,
`SubmissionQueue` row key `corrected`). The rider is told nothing at that
point, and the note box is not sent. Approve (`PlaceTextProposals::approve()`,
`do=approve`, owner 2026-10-01: "approve a region or town text inside the
edit form, including the optional response to the writer") does both in one
transaction: when the box differs from the proposal it first records the
correction as Save correction does, then records the credit decision
(`_credit`), then makes the ordinary approve decision (`ModerationService::decide()`), with the note as the
decision note, so the writer gets the usual approval message with the note
in it. A text left as the rider sent it is approved as it is, with no
`_corrected`. A refused approval (a note over the limit, or no credit
choice where one is needed, 422) keeps no correction and no decision. The page returns to the queue with "Approved.
The text is live, and the writer gets your approval in their messages."
Approving writes the text credited to the rider as
writer and the curator as approver (`PlaceTextWriter`, unchanged),
`submission_id` pointing at the row that keeps the correction record. A later revision by the rider (§7.3b) replaces
the payload, and with it `_corrected`: the words are theirs again.
Refusals: a curator whose areas do not cover the submission gets 403 on
both the page and the save; a missing or non-text submission, or one on
legal hold, is 404; a decided or withdrawn one sends the curator back to the
queue with "This suggestion is no longer waiting for a decision, so it cannot
be corrected." (checked again under a row lock on save); the rider's own text
sent back unchanged is refused ("This is the text as the rider sent it...",
422), and so is a correction that equals what readers see now.

This differs from the place ✎ on purpose. There, the wizard shows the live
place (plus the curator's own open change), and saving files the curator's
OWN edit, applied at once inside their area (§1.6) and credited to the
curator in `change_history`, while the rider's submission waits untouched
for its decision. A text is one whole value: a curator's own text applied
beside the rider's waiting one would be overwritten by the rider's typo the
moment it was approved, and would take the credit from the rider for a
one-letter fix. So a text correction amends the proposal, and the decision
is its own step: Approve on the same form, or any decision on the map.

Pinned by `PlaceTextProposalTest`, `TownControllerTest`,
`RegionsPagesTest::testDetailPageWithoutContextInvitesAText`,
`DeskSeenTest::testTheTextCardsEditLinkOpensTheSubmission`,
`tests/js/town-text.test.mjs` and `tests/js/text-credit-actions.test.mjs`.

### 3.1c A region's history, nature and culture text (2026-10-20)

A region page has a second text beside the geographic lead of §3.1b: what
the region is about in its historical, natural and cultural context, citing
the sources of its facts in place ([map-and-search.md](map-and-search.md)
§4.5, "History, nature and culture"). Anyone signed in writes, edits or
translates it; a curator of the region approves it. It is the third target
of the same `text` submission (`payload.target = story`), so everything in
§3.1b holds: the one queue, filed in the region, the same decision, thread,
withdraw, History desk and retention, a curator's own text applied at once
inside their area, a rider's second send amending their open one, the
curator's correction form (`moderate_text`) and the rate limit. Its row icon
on the desk is an open book (`PlaceText::ICONS`).

**Which text is which.** The lead of §3.1b is the region's geography text
(where it lies, its landscape and neighbours; its area, population and ride
character are its figures, §3.1g); this one is its history, nature and
culture. Each has its own step on the region editor (§3.1g), opened by a
line that says what belongs in it and in which step the rest goes
(`region_edit.step_*_p`); on the curator's correction form a note asks
them to check, before approving, that the text keeps to its purpose
(`place_text.purpose_*_correct`). The desk labels
a lead's change "Geography (NL)", a history text's "History, nature and
culture (NL)", a town card's "Text (NL)". The wiki page
[Writing region texts](../../wiki/region-texts.md) is the writers' guide:
what goes in each text, a geography template, the three paragraphs of a
history text, the link rules and a worked example for Drenthe, with links
to the region editor's three steps.

**What differs from the lead.**

- **Storage.** `region.story` (JSONB), one entry per locale: `{text,
  userId, approvedBy, submissionId, at}` (`App\Catalog\RegionStory`).
- **Paragraphs.** The text keeps its paragraphs: each line break starts one,
  whitespace inside a paragraph folds to one space, stored joined by a blank
  line. At most 2,500 characters a reader sees (`RegionStory::MAX`,
  `readableLength()`): a link counts its words, not its brackets or its
  address, and the blank line between paragraphs counts as two. What is
  stored, addresses included, is capped at 6,000 (`RAW_MAX`, the box's
  `maxlength`). The form's live count is of what a reader sees. Over the
  limit: `place_text.error.too_long` with `%max%` 2,500.
- **Citations in place, no list of sources.** The text cites a source where
  it uses it: `[the words that describe it](https://address)` links those
  words, so a reader and a search engine see what the link is about. There
  is no separate list of sources under the text. Only `https` addresses
  link, and only words link; a bare address stays plain text. A link
  written with `http://` is refused (`place_text.error.http_link`, "Link
  only https addresses. Change these: ...", naming them,
  `RegionStory::insecureLinks()`, 422, nothing filed), on a send, a
  correction and an approval alike; the page never links one. A
  translation carries the citations along with the words.
- **A local word in italics (2026-10-25).** Words in stars, `*keileem*`,
  read in italics (`<em>`), in this text and in the geography text alike
  (`RegionStory::EMPHASIS`). The stars hug the words, so "5 * 3 * 2" stays as
  written, and they count as nothing towards the limit. The form's "How to
  write it" shows the markup and how it reads (`place_text.howto_italic`).
- **Link words say what the source is.** A link whose words are only
  "source", "link", "here", "click here" and the like, in any of the five
  languages (`RegionStory::GENERIC_ANCHORS`), is refused
  (`place_text.error.generic_anchor`, "A link says only "source", "link" or
  "here". Link the words that say what the page is about instead.", 422,
  nothing filed).
- **Which sites.** The form hint asks writers to link only the source
  itself: a government body, an archive, or a heritage or nature
  organisation, and no blogs, shops or pages full of ads. The approving
  curator holds that line; the server does not judge a domain's standing.
- **Every link is checked, and an unclear one is confirmed by hand, never
  refused** (owner 2026-10-20: an outage must not block a text).
  `App\Contribution\StoryLinkCheck` asks two things of each address in the
  text: the website gate of [website-liveness.md](website-liveness.md) §2
  (a site there, not `dead`, not `parked` for sale) and Google Safe Browsing
  ([catalog-data-model.md](catalog-data-model.md) §7) through `LinkSafety`:
  an answer is kept in `link_verdict` by url, shared with every text and
  place linking the same page, and reused while the terms allow (a match at
  most 30 minutes, a clean answer 10). A link is plainly fine when the site
  is `live` and Safe Browsing says `safe`; anything else (`dead`, `parked`,
  `unsafe`, or a check that could not answer) is a problem link.
  - The writer: a send with problem links and no tick is sent back
    (`place_text.error.links_unconfirmed`, naming the addresses, 422,
    nothing filed). With the tick, "I opened the links that are not marked
    "Checked: OK" myself, and they lead to the right pages." (`links_confirmed`),
    it is filed, and the tick is kept: `payload._links.writer = {by, at,
    problems: {url: dead|parked|unsafe|unknown}}`.
  - The curator: approving needs a tick of their own on the text's form
    (`_links.approved`, same shape). The drawer's Approve on such a text is
    refused (`TextLinksUnconfirmedException`, `text_links_unconfirmed`, "Approve
    this text on its form (✎): confirm there that you opened the links that
    are not marked OK."), as for an undecided Wikipedia credit. A link that
    became a problem after the tick is not covered. A curator's own text
    applied at once counts their send's tick as the approval's. Revoking the
    approval drops `_links.approved`.
  - A curator confirms a link once. An address a curator ticked on a text
    that is approved now (`_links.approved`), with the problem it has now,
    needs no new tick from anyone, in any language (`StoryLinkCheck::open()`):
    a confirmation of `whc.unesco.org/en/list/818` as "could not check" on
    the English text covers it on the Dutch one. The send and the approval
    still keep it, listed under `earlier` in the confirmation. An unsafe
    link is ticked every time, and so is one whose problem changed (dead
    then, parked now). A tick on a text still waiting, rejected or taken
    back confirms nothing for later texts.
  - The desk card and drawer still show Safe Browsing's "unsafe" or "could
    not check" flag on the links.
- **The same check, live in the form.** As links appear in the box, pasted
  or typed, the editor posts the addresses it has not asked about to
  `story_link_check` (`POST /regions/links/check`, signed in, the form's
  own token `story-link-check`, at most 20 https addresses a time, the
  `link_check` limit of 60 an hour per writer) and gets
  `PlaceTextProposals::checkLinks()`'s verdicts: `{site, safety, refused, confirmed}`
  (`confirmed`: a curator confirmed it before, shown "Checked: OK by a
  curator", and the tick does not ask for it)
  per address. "Links in this text" shows each link's state: "Checking...",
  "Checked: OK", "No website answers", "Domain for sale or unused", "Google
  warns about it", "Could not check", or "Check limit reached, the send
  checks it"; a refused address is also tinted red in the box. When a link
  is not "Checked: OK", the tick appears under the list (and the server
  shows it after a send came back for it). The send checks again either way.
- **The links on the page** open in a new tab (`target="_blank"
  rel="noopener noreferrer"`) and carry no `nofollow` or `ugc`: a curator
  approved every one as an editorial citation, so search engines may follow
  them.
- **No Wikipedia question.** The text is its writers' own; there is no
  article to adapt or credit, so neither the writer's "Where your text comes
  from" nor the curator's "Wikipedia credit" is asked, and Approve on the
  drawer needs no form.
- **The form**: the region editor's third step (§3.1g; route
  `region_story`, `/regions/{slug}/story`, opens the editor there,
  ROLE_USER). The box (`story`) starts from the current text in the chosen language, because the
  text is several paragraphs long and an edit changes what is there. For a
  language without a text, the box is empty and the text of another
  language (English first, then the others in order) shows above it,
  captioned "To translate from ({language})". Switching the language swaps
  the box only while the rider has not changed it
  (`assets/contribute/place-text.js`). A send equal to the current text is
  refused (`place_text.error.unchanged`); on the region editor a box left as
  it was, or emptied, sends no history text at all.
- **The link editor** (the same script, on the form and on the curator's
  correction form, and on the geography step, §3.1b; hidden without script,
  where the box is a plain box).
  "Link the selected words" above the box: select words, press it, give a
  full `https` address, and the words become `[words](address)`. A link
  typed with `http://` gets a red address and "Only https addresses" in
  the list, is never sent to the check, and needs no tick, since a tick
  cannot let it through. In the
  box, a tint behind each link's words and a quieter one behind its
  address, red behind words the server refuses (the page gets
  `RegionStory::GENERIC_ANCHORS` as `data-generic`). The tints are drawn on
  a layer under the transparent textarea; the text itself stays the
  textarea's own. Under the box, "Links in this text (n)": each link's words
  and where they go, with a warning on a refused one.
- **How to write it.** In place of the one-line hint, numbered steps
  (`aside.pt-howto`): the whole text and its limit, a paragraph per line,
  cite in place (an example in the page's language, in the box's own tints,
  then how the page reads it: `place_text.howto_ex_words` and
  `howto_ex_url`, the Defence Line of Amsterdam, UNESCO list 759, and in
  Dutch the Stelling van Amsterdam's own documentation centre), link words
  that name the subject, and which sites. A column right of the form from 1,140 px,
  its top level with the language select, outside the form's 760 px so the
  box keeps its width; under the box below that.
- **`changes`.** `story:<lang>`, labelled on the desk "History, nature and
  culture (NL)".
- **Account deletion** nulls `userId` and `approvedBy` in `region.story` as
  in `context_curated`; the words stay.

Pinned by `RegionStoryProposalTest`, `tests/Catalog/RegionStoryTest.php` and
`AccountErasureTest`.

### 3.1d The language a contribution is written in (2026-10-20)

Every submission carries the language it is written in, `submission.lang`
(two letters, `Version20261020040000`), so a curator knows what they are
reading and a text can later be translated from it. When none is given it is
English (owner 2026-10-20).

- **A town or region text:** the language the writer chose on its form.
- **The site's forms** (add, improve, Scout): the language of the page the
  rider sent it from (`CatalogContributionService::langOf()`), English when
  there is no page.
- **A partner app:** its `lang`
  ([public-api.md](public-api.md) §8), English when absent.
- Only a language the build carries (`en fr nl de es`); anything else is
  English. Submissions from before the column are English, texts keep the
  language they named.

The queue card, the History desk and the map drawer show it as a small tag
beside the type ("NL", title "Written in NL"), English included. A town or
region text's change line no longer starts with its `story:nl:` key: the tag
says the language.

### 3.1e A translation knows its original (2026-10-20)

A town card's text, a region's geography text and its history text each
live once per language. A text may be a translation of another language's
text, and then it says so, keeps which version of the original it was made
from, and its translator is told when that original changes (owner
2026-10-20). The original can be any language. `App\Contribution\TextLineage`.

- **The form asks.** "Original or translation" (`based_on`) offers
  "Original: the base text every translation starts from" and, as
  "Translation of: {language}", every served language that holds a local
  text, one a person wrote here (a town row with
  `edited_at`, a region entry); a fetched Wikipedia paragraph is no
  original. The text's own language is never offered (`place-text.js`
  hides it). On the region editor (§3.1g) both text steps always ask it
  and list every other served language: one without a local text shows
  as "Translation of: Français (no text yet)", disabled, so the writer sees
  why it cannot be picked. The town form asks it only when there is an original to pick.
  Picking an original shows its text above the box, captioned "To
  translate from ({language})". On the history step, the language shown to
  translate from is chosen already. While a translation is picked, the form does not
  show "Where your text comes from" (hidden and disabled), nor the current
  text when it is only the Wikipedia text (no text written here in that
  language). A translation takes its original's Wikipedia credit: `derived`
  is the original's at the send (`PlaceTextProposals::isTranslation()`), so
  neither the writer nor the approving curator is asked (no credit fieldset
  on the correction form, `creditUndecided()` false, Approve on the drawer). Not on a curator's correction form: the
  writer said it. A
  language with no local text, or the text's own, is refused
  (`place_text.error.based_on`, "Pick a language that has a text to
  translate from, or "Original".", 422, nothing filed), checked
  before the send costs a rate-limit credit.
- **What is kept.** The proposal carries `payload._basedOn = {lang, at,
  sub}`: the original's language, the moment it was written and the
  submission that wrote it (two changes in one second differ by it). On
  approval it goes with the text: a region entry's `basedOn`, a town row's
  `based_on_lang`, `based_on_at` and `based_on_submission`
  (`Version20261020050000`). A text written without it, or by the curators'
  own pens on the Regions desk and the town page, keeps none. A revoke puts
  the earlier entry back with its own `basedOn`.
- **Outdated.** A translation is out of date when its original's `at` or
  submission is no longer the one it was made from, or the original is
  gone (`TextLineage::outdated()`, `RegionStory::lineage()`).
- **Readers.** Under a region text that translates another: "Translated
  from the {language} original." and, when out of date, "The original has
  changed since." (`.rg-translated`, the language named in the reader's
  language). The town card does not show it yet.
- **Translators are told.** When a text is approved in a language, every
  local text that translates that language has its writer sent
  `text_original_changed` ("An original you translated changed", in
  Contributions): "The {from} text of '{title}' that you translated into
  {to} has changed. Your translation may need the same change: update your
  translation", the link to their own form in their language. Not the
  writer of the change, not an account that is gone.
- **The desk.** The language tag reads "NL ← EN" on a translation's card,
  titled "Written in NL, translated from EN".

Pinned by `TextLineageTest`.

### 3.1f A text's public list of changes (2026-10-22)

Every town text, region geography text and region history text written
here has a public list of its changes, per language.

- **The store.** `text_version` (migration `Version20261022050000`): one row
  per write, with the words (`text`, null when the local text went and the
  page shows the fetched one again), `derived`, the writer (`user_id`) and
  the approving curator (`approved_by`), both foreign keys to `users` with
  `ON DELETE SET NULL`, the `submission_id` when there is one, the `cause`
  and the moment. `App\Contribution\TextVersions::record()` writes it on
  every path that writes a text: an approval (`PlaceTextWriter::apply()`,
  a rider's suggestion or a curator's own text applied at once, `approval`),
  the town desk and the Regions desk's geography page (`desk`, an emptied
  language too), and a revoke (`PlaceTextWriter::revert()`, `revoke`). The
  migration fills it from every approved Text submission and every local
  text written on a desk without one.
- **The page.** `/regions/{slug}/text/history`,
  `/regions/{slug}/story/history` and `/town/{osmType}/{osmId}/text/history`,
  each `?lang=` (a served language, else the page's), public
  (`TextHistoryController`, `pages/text_history.html.twig`). The heading
  names the text, the place and the language in the reader's language
  ("History, nature and culture of Noord-Holland (Dutch)"). Newest first,
  each version shows the day it went live, never the time (`cc_date`), and
  who wrote it, named the way the credit line names them: a rider by their
  public name, else their rider# handle, a deleted account as a removed
  rider, and a text a curator wrote themselves "By this region's curators"
  ("By our curators" for a town). Against the version before it, a version
  shows only the words it changed, struck and new, with a few words around
  them (`TranslationDiff::around()`); the first version shows its whole
  text. A revoke reads "An approval was taken back: the text from before it
  is back." and a text that went "The text written here was taken away: the
  page shows the Wikipedia text again." Names are read when the page is,
  so withdrawing consent or deleting the account takes the name off at once,
  as on the credit line.
- **The way in.** A third ringed icon, "↺" ("Changes to this text"), ends
  the credit line after "!" and "✎" (`partials/_text_credit_actions.html.twig`,
  `townActionsHtml()` on the town card), on a text written here: a region's
  local geography text (`region.context.curated`, in the language it is
  shown in), every history text, and a town text the card marks `edited`.
  A fetched Wikipedia text has no list.

Pinned by `RegionStoryProposalTest`, `RegionAboutTextTest`,
`ModerateTownControllerTest` and `tests/js/text-credit-actions.test.mjs`.

### 3.1g A region's figures (2026-10-23)

The top of a region page shows the land before what the Commons holds
there: its area, its population with the year it was counted, and its ride
character, flat, hilly or mountainous ([map-and-search.md](map-and-search.md)
§4.5). Anyone signed in proposes them on the region editor's first step; a
curator of the region approves them. They are the fourth
target of the same `text` submission (`payload.target = facts`), so the one
queue, the region's curators, the decision, thread, withdraw, History desk,
retention, revoke and rate limit of §3.1b all hold. Its row icon is a
mountain profile (`PlaceText::ICONS`).

- **Storage.** `region.facts` (JSONB, migration `Version20261023010000`),
  one entry per figure set: `area {value, submissionId, at}` in whole km²,
  `population {value, year, source?, submissionId, at}` (`source` an https
  link the person named, at most 500 characters), `ride {value, ...}` with
  value `flat`, `hilly` or `mountainous` (`App\Catalog\RegionFacts`). No
  user id is stored: the submission names its writer. `region.area_km2`
  stays the area measured from the boundary, because lookups pick the
  smallest region holding a point by it; the page shows a stated area over
  it, and the measured one while none is stated, on the region page and on
  `/regions` alike.
- **The fetched population.** `region.facts_harvest` (JSONB, migration
  `Version20261023020000`) holds figures fetched at build time, in a column
  of their own so an import never touches what a person set: today the
  population, `{value, year, qid}`, from Wikidata (CC0;
  [data-source-register.md](data-source-register.md), region boundaries).
  `tools/wikimedia/region_population.py` matches each region by its ISO
  code, takes the latest dated count among the best-ranked `P1082`
  statements (a count without `P585` is skipped), and writes the
  reviewable `tools/wikimedia/out/region-population.json`;
  `app:regions:import-population` loads it (every entry checked before any
  is written; `--prune` drops the count of a region no longer named). A
  person's population shows over the fetched one, and a revoke of theirs
  brings the fetched one back. The figures step names the source beside
  the fields, "Source: Wikidata Q772", linking the item, while the count
  shown is the fetched one. Some counts are old (Irish counties: 2011): the
  year shows on the page, and a person sets a newer one.
- **The region editor** (`contribute/region_edit.html.twig`, route
  `region_edit` `/regions/{slug}/edit`, ROLE_USER): one page, one form,
  three steps. 1 "Figures", 2 "Geography" (§3.1b), 3 "History, nature and
  culture" (§3.1c). With script the steps are tabs (`place-text.js`): one
  shows at a time, arrow keys move between the tabs, and "Next: ..." moves
  on; without it the three follow one another under their headings. The
  note, Save and the licence sit outside the steps, so one send may change
  one part or all three. The language select ("Language of the texts")
  sits under the tabs and shows on the two text steps only: the figures
  have no language (`data-step-for`).
  Under the tabs, the open step's lead, in larger type above its first
  field ("Where the region lies, its landscape and neighbours. History,
  nature and culture go in step 3."). Each step has a column beside its
  fields from 1,140 px (under them below that): first "The full guide,
  with an example: Writing region texts", linking the wiki page's part
  about that step, then how to fill it in or write it
  (`wiki.cyclingcommons.org/region-texts/`, a new tab, so the form keeps
  what was written). `region_edit` opens at the figures, `region_text` at
  the geography, `region_story` at the history, `?step=` at any; the hidden `step` field
  keeps the open step, so a send that comes back opens where it left. A
  field the browser finds invalid in a hidden step brings its step
  forward. The hero's figures end in a ringed pencil, "Edit these figures",
  to `region_edit`.
- **The figures step.** "Area in km²" (with the measured area beside the
  field, "Measured from the region's boundary: 2,680 km²."), "Population" and
  "Counted in" side by side, "Source of the population (https link)" under
  them (`facts[source]`, at most 22 rem wide; it starts from the source a
  person's count names, empty under a fetched one, whose Wikidata item is
  named beside the fields), and "Ride character" as three radios. A new
  source on the same count is a change too; an emptied one changes nothing. Each
  field starts from the figure as it stands. A field left as it is, or
  emptied, changes nothing: a figure is changed, never removed, and an area
  equal to the measured one changes nothing while none is stated. Numbers
  are whole, as digits or grouped by threes ("494,000", "494.000",
  "494 000"). The geography box is not required: it starts empty, and an
  empty one sends no geography text. "Where your text comes from" is
  required only while it holds a text (`place-text.js`; the server asks it
  of a text only). A send that changes no part:
  `region_edit.error.nothing`, "Change a figure or one of the texts before
  you send.", 422.
- **One send, every part checked first.** The figures
  (`factChanges()`), then the geography text (`checkRegion()`), then the
  history text (`checkStory()`), links included for both texts are each checked as their
  own proposal would be; a refused part files nothing at all, and the page
  opens at that part's step with the error. Then each changed part is filed
  as its own submission, in step order, decided apart from the others.
  What was filed lists each part with its reference and "live now" or
  "waiting for a curator", under "Sent for review" (or "Changes live" when
  all applied at once). A save from the figures or the geography step
  opens the next step (a redirect to `region_edit` with `step` and `lang`),
  with that list above the form (flash `region_saved`), so the writer goes
  on without opening the editor again; a save from the history step, the
  last, shows the list on a page of its own. Should the rate limit stop a later part, the filed parts
  are listed and the rest is named as not sent.
- **Checks** (`PlaceTextProposals::factChanges()`, before anything is
  filed): an area from 1 to 20,000,000 (`facts_area`), a population from 0
  to 2,000,000,000 (`facts_population`) given with a year from 1900 to the
  current year (`facts_year`), never one without the other (`facts_pair`,
  a source alone too), a source only as an https link (`facts_source`,
  `RegionFacts::isSource()`),
  and one of the three ride characters (`facts_ride`), each
  `place_text.error.*`, 422, the figures kept as written.
- **Its own proposal.** `payload = {target: facts, ref: <region id>, slug,
  lang, facts: {area?, population?: {value, year, source?}, ride?}, details: {note}}`;
  the curator's change list shows a population's source after the count
  ("5,957,493 (2024) · https://..."), so it can be opened before approving;
  `lang` is the editor's language, the one the note is written in. `changes`
  holds one pair per figure under `fact:area`, `fact:population`,
  `fact:ride`, which the desk shows as "Area 2,633 km²", "Population
  494,000 (2024)", "Ride character Hilly", in that order. A rider's second
  send while the first waits amends it whatever the language, and a figure
  the second send does not name stays as the first set it.
- **Approval.** No Wikipedia question and no form: the drawer's Approve
  decides it, and the desk card has no ✎. A curator's own figures inside
  their area apply at once. `RegionFactsWriter::apply()` writes each figure
  with the submission's id and keeps what stood before on the payload
  (`_before.facts`); a revoke puts that back, or refuses
  (`moderate.revoke.error.changed_since`) once a later proposal set one of
  its figures. The approval message links the region page.

Pinned by `RegionFactsTest`.

### 3.2 The `changes` contract

- Computed **at submit against the item's then-current values**; only fields
  whose proposed value differs are recorded — unchanged fields never appear.
- Empties (`''`/`null`/`[]`) are normalised to `null`, so clearing a prefilled
  field is recorded as a removal (`was → null`), while an always-empty field
  records no phantom change.
- The `name` pseudo-field compares against `Item::name`
  (`Item::NAME_FIELD`), not the attribute map.
- For `new` submissions, `changes` is the proposed field set as
  `{field: {was: null, now: …}}`.

### 3.3 New-item intake

`new` intake creates the `item` row (state `submitted`, source `user`,
`source_ref` = `sub:<submission-id>`) and the submission **in one
transaction**. `submitted` and `rejected` items are excluded from the public
catalog payload (serving contract:
[catalog-data-model.md](catalog-data-model.md) §4, §9); `submitted` items feed
only the curator pending layer (§6).

### 3.3b The submitter keeps their hands on a pending item

Two owner rules from the same review: "while an item is waiting for review I
should be able to edit it", and the pending pin must be visible to its maker.
The improve wizard binds a `Submitted`-state item for its SUBMITTER too
(not just curators): ownership is any submission of theirs on that item id,
nothing is exposed that is not their own data, and the edit lands as one more
submission on the same queue. And `/map` serves a rider their OWN
pending/needs-info rows (`SubmissionQueue::ownPendingForMap()`, scoped by
user - their rows are theirs wherever they are) as the same pending layer -
WITHOUT `CC_IS_CURATOR`, which is set by the CONTROLLER only where the
2FA policy was applied (a setup-pending curator holds the role, not the
capability), so a rider's pending card is a preview: badge, proposed change,
shape switch, conversation - never decide controls. The /account/contributions rows link
Map (pending deep-link) and Edit for every item-bound row, and carry the
region + country stamps as words (town-level waits on the gazetteer item).
Pinned by `MapCuratorInjectionTest` (own rows only, no chrome flag, no
capability before 2FA) and `MyContributionsTest`.

### 3.4 Withdraw: the rider's own exit

A rider may take back their own submission while it is `pending` or
`needs_info` (owner 2026-08-16): a Withdraw chip on the /account/contributions
contributions row, POST + per-row CSRF to `profile_withdraw`, handled by
`ModerationService::withdraw()`. It reuses the REJECT mechanics on purpose -
same row lock, a `new`-item's minted row goes to state `rejected` (off the
map, OSM ref stays claimed for a possible revive, exactly like a rejection),
pending photos are rejected (their files go on the rejected-photo window,
photo-uploads.md §6) - but it is NOT a
decision: only the submitter may do it (`NotTheSubmitterException`), there is
no scope check, no outcome message to the person who did it themselves, and
`withdrawn` never counts in the admin moderation-activity view (which filters
approved/rejected). `decided_by` records the rider and `decided_at` the
moment; like a rejected row, a withdrawn one stays on /account/contributions as
long as the account, and goes with it (§8). A race with a curator ends in a flash and the real
outcome, never a half-withdrawal (`AlreadyDecidedException` under the lock).
A submission under legal hold (photo-uploads.md §6d) cannot be withdrawn: no
button, and the service throws the same `AlreadyDecidedException`, so the
rider sees the decided flash and nothing about a hold.
Pinned by `WithdrawSubmissionTest`.

## 4. Apply-on-approve and change history

`App\Moderation\ModerationService::decide()` is **the only write path for
decisions** — one transaction with a pessimistic row lock (two curators racing
on the same submission: the second sees the decided status and gets
`AlreadyDecidedException`). A refusal by one of its checks (out of the
curator's areas, already decided, an open OSM question, an undecided
Wikipedia credit, unconfirmed links: `App\Moderation\DecisionRefusal`) comes
before anything changes, so the transaction rolls back and the EntityManager
stays open for the rest of the request: a curator's own add outside their
areas stays queued, its receipt renders, and the request can still write.
Any other error closes the EntityManager, as `wrapInTransaction()` does.
Semantics per decision:

- **approve, `new`** → `item.state` flips `submitted → unverified`; one
  `change_history` row (`field: state`).
- **approve, `edit`** → each `changes` field is applied to
  `item.attributes` (or `Item::name`); a `now` of `null` **removes** the
  attribute; one history row per actually-applied field; `item.updated_at`
  bumps. **History never lies:** the history row's `old_value` is the item's
  *actual current value at apply time*, never the submitter's possibly-stale
  `was` snapshot; a field whose current value already equals `now` is skipped
  entirely. An edit whose target item has vanished fails loudly (transaction
  rolls back) rather than silently approving with no effect.
- **reject** → `submission.status = rejected`; for `new` submissions the item
  row flips to `rejected` but is **kept** (never served; §8 has no timer for
  it). Rejecting an `edit` never touches the item.
- **needs_info** → mutates nothing on the item; the submission leaves the map
  layer but stays on the queue (§5.5). **The note is mandatory for this
  decision and only this one**: the note IS the question. Sent blank, the
  rider is told "a curator needs more information" with nothing to answer,
  while the submission disappears from the map until they answer — so an
  accidental empty needs-info takes the item off the map and leaves nobody a
  way to put it back. `ModerationService::decide()` refuses it with
  `MissingQuestionException`; `/moderate/decide` maps that to JSON 422
  `{"error":"needs_info_note_required"}` (distinct from
  `undecidable_submission`: the submission is still pending and still
  decidable), and the drawer blocks the click client-side, marks the note box
  and focuses it.

Every decision also fills `decision_note`/`decided_by`/`decided_at` and writes
the submitter's outcome message inside the same transaction (§7.2). Decisions
require `ROLE_CURATOR` (access-control rule `^(/[a-z]{2})?/moderate` →
`ROLE_CURATOR` in `web/config/packages/security.yaml`, locale-prefixed) and
pass the moderator area guard (§9).

### 4.1 `change_history` (entity `App\Catalog\Entity\ChangeHistory`)

| column | type |
|---|---|
| `id` | bigint identity |
| `item_id` | bigint |
| `submission_id` | bigint NULL (NULL for a change no submission carried: a verification by confirmation, a closure expiry) |
| `field` | varchar(80) — attribute key, `name`, or `state` |
| `old_value` / `new_value` | jsonb NULL |
| `changed_by` | bigint: the submitter whose edit was applied, credited instead of the approving curator (`ModerationService::history()`); the rider or curator whose confirmation verified the item; `0` (`ChangeHistory::SYSTEM_ACTOR`) for a change nobody made, such as a closure expiry |
| `changed_at` | timestamp |

**Append-only invariant:** no UPDATE or DELETE code path exists for this table
(tested invariant — a suite check, not just convention). No FK points *into*
it and `changed_at` is always set, so it is time-partitionable from day one.
It is the durable record behind the `[edit]` provenance tag, the drawer's
was → now diff and public history panel (`ChangeHistoryView`), and the
"last edited" freshness line. Routes have their own `route_change_history`
([route-domain.md](route-domain.md)); the two never mix.

## 5. Moderation surfaces

### 5.0 `/moderate`, where a curator starts (2026-09-19)

One read-only page with every desk's open count
(`App\Controller\ModerateDashboardController`, route `moderate_dashboard`,
`ROLE_CURATOR`). It is the first tab on the moderation bar and the first link
in the account chip's moderation group. The submissions queue is
`/moderate/submissions` (route `moderate_submissions`), its history
`/moderate/submissions/history`.

A `/moderate` link with a query string is a queue link with filters (in a
sent email or a bookmark), so it redirects (301) to `/moderate/submissions`
with the same query. `/moderate/history` redirects the same way
(`App\Controller\MovedAccountPathsController`).

| Block | Content | Scope |
|---|---|---|
| Legal deadlines | Takedowns, Reports. A tile with open work has a red edge. | Unscoped, like their tabs |
| Desks | Submissions, Routes (proposals + suggestions), Data, Bugs, Translations, Room (unread) | Submissions, Routes, Data: the curator's area (§9). The rest: everywhere. |
| Curator room | The 3 newest non-pinned posts the reader can see, from `CuratorRoom::board()` | As the room (§13.6) |
| Your last decisions | The 5 newest rows of `SubmissionQueue::history()` decided by this curator, with a link to `/moderate/submissions/history?handled=mine` | The curator's area |

Each tile links to its desk. A zero shows a green check mark, named "Clear"
for a screen reader. The page is compact: a
tile is one line tall (count left, desk name right), the deadline lead shows
only when a clock has work, and the room and decisions blocks sit side by side
from 900px wide, with their "open" links in the section heading. The tile
partial and the page styles are shared with the rider dashboard
(account-and-auth.md §8): `account/_dashboard_tile.html.twig`,
`account/_dashboard_styles.html.twig`.

Example: a curator for Flanders with 4 pending submissions and 1 open report
sees "4" on the Submissions tile and a red "1" on the Reports tile.

The page decides nothing and marks nothing read. It lists the newest room
posts, and each one still counts on the Room badge (§13.7) until the curator
opens it in the room. A room post this curator has not opened carries the
unseen bar (§5.2f); the decisions list is settled work and never does.

**The moderation bar's badges are the same on every desk** (2026-09-30,
owner: "also the Data menu does that"). Every count comes from
`App\Twig\ModerationChromeExtension`, never from the page's controller:
`pending_submission_count()`, `pending_route_count()` (proposals plus open
corrections) and `open_data_count()` count the curator's areas (§9);
`pending_takedown_count()`, `open_report_count()`, `open_bug_count()` and
`pending_translation_count()` count everything; `curator_room_unread()` is
§13.7. Each is read once per request (the tab strip and the account chip ask
for the same numbers) and forgotten between requests (`ResetInterface`), so no
desk can show a badge another desk lacks. These are open-work counts: they go down when the work is decided, never because a page
was visited. The More menu's button carries the sum of the badges inside it
(today only Data queues there), so waiting data findings show without opening
the menu.

### 5.1 Decisions live off the queue lists

A curator must see the item in place before deciding:

- **Item submissions are decided ONLY in the map drawer** — the queue row
  links "View on map" → `/map?pending=<id>`, which flies to and selects the
  pending pin; approve/needs-info/reject live in the drawer's moderate block.
- **Route proposals are decided ONLY on their detail page**
  (`/moderate/routes/{id}` — [route-domain.md](route-domain.md)).
- The queue list pages render **no decision forms**
  (`ModerateController::renderQueue()`); `POST /moderate/decide` remains the
  single decision endpoint, content-negotiated: JSON for the drawer's AJAX
  POST (`X-Requested-With` / `Accept: application/json`), redirect-after-POST
  preserving the curator's active `country`/`region`/`type`/`letter` filters
  for the HTML path.

### 5.2 `/moderate/submissions`: filterable world overview

The queue (`App\Moderation\SubmissionQueue`) lists `pending` + `needs_info`
submissions, filterable by country / region / type / category (`letter`) via
query params. Filters
are **presentational**; the authorization boundary is moderator-area scoping
(§9), applied to rows, counts, and filter dropdown options alike. The row
shape returned by `SubmissionQueue` is a deliberate shared view-model consumed
by both `moderate/index.html.twig` and `map.js` (as `CC_PENDING` JSON):
`{id, itemId, type, letter, country, region, title, lat, lng, who, when,
body, was, now, riderReply, priorRejection}` — `who` is the stable pseudonym
`RiderPseudonym::handle()` (`rider#` and the account's stored eight
characters, [account-and-auth.md](account-and-auth.md) §9 "The rider
pseudonym"), or null for an account that no longer exists, which the desk
and `map.js` write as "a removed rider", `was`/`now` are the server-joined
diff strings. Contributor identity is never exposed to curators beyond the
pseudonym.

**`priorRejection`: the decision this curator may be about to reverse.** A
rejected place is **revived, not twinned**, when somebody proposes it again
(`CatalogContributionService::submitDraft()`: the unique key spans
`(source, source_ref, letter)` and counts rejected rows), so the earlier report
and its rejection hang off the same item id. So that a curator never reverses a
verdict they do not know exists, `SubmissionQueue` reads the **newest**
`rejected` submission per item id in one query
(`priorRejections()`, `DISTINCT ON (item_id)`, `decided_at DESC NULLS LAST,
id DESC`) and travels `{when, note}` — an ISO timestamp formatted at render
time by the reader's own date preference (`cc_date` on the desk,
`window.ccDate` in the drawer), and the previous curator's own words. `null`
for the ordinary case. It renders on **both** surfaces, because the desk is
where a curator triages and the drawer is where the decision is actually
made (§5.1): `.q-prior-reject` on the card and `.cc-mod-prior` directly under
the pending badge. It stays visible in list density, unlike body/diff/photos
— it changes what the decision *is*, not the context it is made in.

**One chip on every page (owner 2026-09-19).** A chip (a filter, a view
toggle, a tab row of choices, a checkbox choice) has one size and one look on
public, account and moderation pages alike, defined once in
`assets/styles/atlas.css`: `.chip` and `.lchip` are the same rule,
`.chip-check` is a checkbox wearing it, `.lfilter` and `.chip-list` lay a row
out. 30px tall, mono .7rem uppercase, a 1px outline; selected is ink, whether
the page marks it with `.on`, `aria-pressed`, `aria-current` or a checked box;
a count inside is `<b>` or `.n`. `.chip--static` is a label with the shape
and none of the behaviour (a public profile's bike types). A page may lay
chips out but never restyle one; the landing hero only recolours its labels
for the dark photograph. The map keeps its own colours in `map.css`
(selected stays trail orange, since ink disappears on its dark chrome) at the
same size. Example: Globe/List on `/regions`, Still open/Fixed on
`/known-issues` and the kind chips on `/moderate/data` are the same 30px chip.

**One list system for every shell page (owner 2026-08-25).** The record card
below, the page head (eyebrow · title · count or lead), the container
(`.dbody`, 1120px, `id="main"`), the filter bar (`.mod-bar` holding
`.mod-filters` selects + Apply and/or a `.lfilter` row of `.lchip` chips), the
status pill (`.q-pill--ok|pend|conf|rej|ret|danger`), the quoted note
(`.q-note`, `--answer`, `--prior`), the was → now diff (`.q-diff` holding a `<dl>` of labelled rows from
`partials/_change_row.html.twig`, on the desk, in History and on the rider
pages, foldable as `details.q-diff`),
the density switch (`account/_density.html.twig`) and the pager are defined
**once**, in `account/_shell_styles.html.twig`, which links
`assets/styles/page/moderate/_card_styles.css` and the shell's own
stylesheet. Every list page draws from there: the
submissions desk, History, Routes, Takedowns, Translations, Data, Regions, and on the rider
side `/account/contributions` (contributions, route proposals, curator applications, votes)
and `/account/messages`. A page's own stylesheet keeps only what is truly its own
(the data desk's side-by-side pair, the takedown photo size). A rider reading
their own contribution and a curator deciding it are looking at one card, on
the one orange button system. The empty state is left-aligned prose on every
page (`.empty-state`).
`tests/js/shell-list-system.test.cjs` pins it: no shell page may define a
shared rule locally, use the public `.wrap`, or render a row that is not a
`.q-item`.

**Category icons have one home (owner 2026-08-25: "use the same as in the
map, and make sure these are the only ones in the system").**
`ItemType::svgPath()` is the drawn path for every type (one colour,
`currentColor`) and `ItemType::icon()` the glyph kept as the text fallback;
`ItemType::iconSet()` packs both by letter. The map page injects that set as `window.CC_TYPE_ICONS`
(`MapController`), and `catalog.js` (`TYPE_ICON`, `TYPE_SVG`) and `icons.js`
read it; server pages render it through `cc_type_icons()` in
`partials/_type_icon.html.twig`, which every record row (contributions,
votes, History) opens with. Never an emoji literal in a template or a module,
and never a second set. A Text submission has no letter: its row shows the
town or the region icon instead (`PlaceText::ICONS`, through
`cc_text_icons()` in the same partial, owner 2026-10-01), from the queue
row's `textTarget`, and its tag reads Edit, not Text: a proposal always
replaces a text readers already see, the Wikipedia text by default (owner
2026-10-01). The rider's own contributions list follows the same rule: a
text row carries the town or region icon and the Edit tag. The Type filter
keeps its Text option. A record row (`.q-rec`: a rider's contribution,
route proposal, curator application, vote or confirmation, and its twin on
History) shows: icon · photo (when the submission carries one) · type tag
(new / edit) · title · kind, with the status pill in the top-right corner.
Under the heading sits the meta line (region · country · `#code`, or rider ·
curator · `#code` on History), closed by the date (`.q-age`, never cut), and
the decision time on its own line once a curator decided. The actions (Map ↗ ·
Edit · Show details · Withdraw) sit at the bottom right, level with the last
meta line: Map is a link, Edit, Show details and Withdraw are small squarish
buttons of one size (`.q-btn`, `.withdraw-btn`); Show details carries a
chevron that turns while its panel is open, and the panel drops under the
whole row. On a
phone the links move under the meta line, left-aligned. In list density on a
wide screen the row folds to one line: heading, meta, links, pill. The photo
is a 26 px square after the icon, no taller than the heading line, so a photo
never makes the row higher (owner 2026-10-01); it opens the full size;
History is that same row with its everyone/mine and approved/rejected chips
on top (trashed rows join the unfiltered first page only). The words under a
card (the change, the rider's note, a reply, a curator's note) take the
card's full width.

**Queue item layout (2026-08-02, owner).** The desk is a queue worked dozens
at a time, so the row is sized for that:

- **One action row of icon buttons** (`.q-acts`), sharing the card's **top
  block** with the heading (`.q-top`): an ordinary submission is two lines
  tall, near enough the list view that the default card costs nothing to scan,
  and a card only grows when it carries something a curator must look at: a
  photo, an edit diff, the rider's words, a reply. The five buttons are icons
  (◎ review on the map, ✎ edit the form (a place edit's wizard, or a town or
  region text's correction form, §3.1b), ✉ message the rider, ⚑ escalate, 🗑
  trash), the word kept as the tooltip and the accessible name: five worded
  buttons repeated per row read as a wall on the list view (owner). Icon
  buttons are 2rem squares with the glyph centred, and wear a lighter
  outline than a worded button (1 px, 4 px corners, the orange at half
  strength); the hover fill marks the one in use. A new place also carries the OSM
  identity chip in its meta line (open / linked / not in OSM,
  [catalog-data-model.md](catalog-data-model.md) §5b). On the map, a
  brand-new submission opens in its final form: `MapController` attaches the
  item's would-be feature (`CatalogProvider::featureForItem(id, anyState: true)`,
  the one place the served-state gate is bypassed, curators only) as
  `preview`, and the drawer renders it with the live-item renderers (rows,
  gradient strip, length) under "This item, as proposed" instead of the raw
  field dump; a climb's after-line is coloured by its bars. The buttons keep
  their order, **Escalate before Trash** (photo-uploads.md §6d), so a curator
  reaching for "destroy this" because it is illegal meets the right verb first.
- **Both destructive verbs open with WHEN to use them** (`.q-act-when`). A
  button label cannot carry the difference between "this edit is wrong" and
  "this content is criminal", and the two mistakes are not symmetrical: Trash
  on a merely-wrong contribution takes it out of sight and deletes it for good
  30 days later (§6), and Escalate on spam spends an administrator's
  attention. Escalate also closes with a ticked acknowledgement (`.q-act-ack`,
  native `required`) and needs a reason, re-checked server-side, because an
  escalation alerts an administrator and nobody can undo it. Trash has no tick
  and no typed confirmation (owner 2026-08-12): opening its panel and pressing
  Trash inside it are already two deliberate acts, and the warning does the
  work.
- **No rulebook link in the decision panels** (owner 2026-08-03). A
  world-readable page describing how moderators decide what to destroy is a
  social-engineering aid: it tells anyone which words get a submission trashed
  and which get it escalated. The rulebook is a **moderators-only page**
  (`moderate_rulebook`, in the moderation bar's More menu), and the trash and
  escalate panels on the submissions queue, routes queue and routes detail
  carry no link to it.
- **The rulebook is the page, and there is no PDF** (2026-09-30, owner). The
  rules live in `templates/moderate/rulebook.html.twig` and in git, and nothing
  else carries them: the page has no download link, there is no
  `/moderate/rulebook.pdf` route (the path answers 404) and no
  `CC_RULEBOOK_PDF_PATH` setting. A copy kept beside the page is a second
  rulebook that drifts from the first. Anyone who wants paper prints the page
  (below). `RulebookPageTest::testThereIsNoPdf` pins it: no `.pdf` link, no
  `moderate_rulebook_pdf` route, 404 on the old path.
- **The rulebook is in six tabs** (2026-09-30, owner), so a curator opens the
  part they need instead of scrolling one long page. The lead stays above the
  tabs; the nineteen sections sit in six panels grouped the way a curator
  works:

  | Tab (`data-tab`) | Sections |
  |---|---|
  | Start (`start`) | `dashboard`, `verbs`, `do`, `dont`, `deep-rules` |
  | Places and data (`places`) | `before-approve`, `data`, `regions`, `town-text`, `providers`, `markers` |
  | Routes (`routes`) | `routes` |
  | Photos and reports (`photos`) | `takedowns`, `reports`, `privacy` |
  | Bugs and translations (`desks`) | `bugs`, `translations` |
  | Your account (`account`) | `account`, `workload-view` |

  Start holds what every decision needs (the dashboard, the five verbs, do and
  don't) and the note that the specs outrank the page. Photos and reports are
  the two desks with a legal clock, next to the privacy rules they lean on.
  The markup is the settings Profile/Security pattern: a `role="tablist"` of
  `role="tab"` buttons (`rbt-<key>`, `aria-controls`, `aria-selected`, roving
  `tabindex`) and `role="tabpanel"` panels (`rbp-<key>`, `aria-labelledby`).
  Labels are translated (`moderate.rulebook.tab_*`); the rules are not.
  The page uses the full desk width like the other desks, so the six tabs fit
  on one line; only the lead keeps the desk lead's 88ch measure.
  `js/rulebook-tabs.js` does the switching: ArrowLeft/ArrowRight/Home/End, a
  click rewrites the address to `?tab=<key>` (the bare path for Start), and a
  `#hash` naming a section or a panel opens the panel holding it and scrolls
  to it, on load and on every `hashchange`. The hash wins over `?tab=`, so
  `/moderate/rulebook#takedowns` (the takedowns desk's link) and the in-page
  `#reports` link keep landing. Every section keeps its id and every rule its
  `data-rule` id. **Without the script** the tab list stays `hidden` and every
  panel shows, one after the other. **In print** the tab list goes and every
  panel prints in page order, whichever tab is open. `RulebookPageTest` pins
  the roles, the panel of every section, each `data-rule` id rendered exactly
  once and every in-page link landing in a panel;
  `tests/js/rulebook-tabs.test.cjs` pins the hash and `?tab=` choice.
- **The rulebook prints as a document** (2026-08-25, owner). The template
  carries a `@media print` sheet so paper (or "save as PDF") is the page
  itself: the shell (brand bar, desk tabs, chip, footer, skip link) and the
  rulebook's own tab list are hidden, every tab panel prints, a print-only
  masthead shows `brand/logo-nav-light.svg` (the dark-bar `logo-nav.svg`
  paints most of the wordmark in paper colour, invisible on paper), the
  curators-only badge text and the print date. Colours are forced
  (`print-color-adjust: exact`) so paper, clay and ink survive. The body's
  paper-grain overlay (`body::after` in `atlas.css`) is hidden in print
  because a fixed noise texture rasterises every page into a full-bleed
  bitmap (13 MB for four pages; 230 KB without it). Two more print facts
  (owner 2026-08-26):
  - **Paper to the edge of every sheet.** Chrome paints `@page` margins white
    whatever the canvas colour, so the page margin is 0 and the body is wrapped
    in `table.rb-sheet`, whose empty `thead`/`tfoot` rows repeat on every
    printed page and supply the 16 mm top and bottom gaps; the side gaps are
    cell padding. On screen the wrapper is plain blocks and the gap rows are
    hidden.
  - **A printed copy carries no links.** Chrome turns every printed `<a href>`
    into a PDF link annotation, and a relative one makes Acrobat ask to
    "connect to" whichever host the file was opened from. Every in-body anchor
    (the curator room, the in-page `#reports` link) is screen-only
    (`.rb-screen`), with a plain `span.rb-print` twin for print, and the logo
    is embedded as an image, so a saved PDF references nothing on the site.
- **The rulebook covers every desk, and quotes no number** (owner
  2026-08-25). The page has a section per desk (the OSM question and approve-and-confirm before
  approval; Routes with edit-before-publish, the region cap, retire and located
  corrections; Data with its two questions and dismiss-is-final; Regions with
  the map default and the about-text attribution tick; takedowns with the
  categories, the one-month reply clock, decline-is-final-per-category and the
  flood banner) plus account rules (mandatory 2FA, hard scope refusals, the
  unsafe-link marks). Every "ask" points at the **curator room**, the in-desk
  board at `/moderate/room` (§13), linked by `path('moderate_room')`.
  The rulebook names mechanisms, never settings' values, so it cannot rot
  when an administrator changes a threshold.
- **The four triggers never leave their line.** The server renders three
  `<details>`; a nonce script upgrades each into a real disclosure — a
  `<button aria-expanded aria-controls>` that stays in the row, with its panel
  moved to a `.q-panels` host below the card, one open at a time. This is an
  *enhancement*, not the markup, because a moderator without JS must still be
  able to message, escalate and trash; without it the native `<details>` opens
  inline and the trigger drops to the next line (`.q-act[open]`), which is the
  only cost of having no JS. `display:contents` on `<details>` is **not** an
  alternative: Chrome then renders the panel while it is closed. Each panel
  carries an explicit hook (`.q-act--message` / `.q-act--escalate` /
  `.q-act--trash`, copied onto the upgraded button), so neither tests nor CSS
  depend on sibling order.
- The long sentence ("This is illegal content, escalate it") is the escalate
  panel's own heading (`.q-act-head`), read at the moment it applies; the
  button says **Escalate**.
- **Header on one line**: type tag, title and age share a row, with the
  submitter and **where it is, in words** beneath — the region and country the
  row already carried, with the exact coordinates on hover. Three
  decimals of latitude are not something a curator can picture, and the map is
  one click away in the same row for the case where the exact spot is the
  question. A nearby-town label would need a gazetteer we do not hold
  server-side (town names come from Photon, in the browser); pulling
  `place=city/town/village` into the coverage extract is the way in if it is
  ever wanted.
- **The submitter's chosen name, when they chose one.** Every desk names a
  rider through `App\Moderation\DeskRider`: a rider who has made their profile
  public and has a display name is shown by that name (with their
  `/riders/{uuid}` as the link target), and everyone else stays
  `rider#<pseudonym>` with no link. A rider whose account no longer exists is
  "a removed rider", never linked
  ([account-and-auth.md](account-and-auth.md) §9). Wherever a desk shows the name, a public one is
  a link to that profile (the list follows the naming rule below). A rider who
  deliberately went public expects to see their name (owner 2026-08-12).
- **Thumbnails in the row, in both lists.** A photo is the fastest thing to
  judge, so the row shows it without a trip to the map. `pendingPhotos()` takes a `settled`
  flag: the open queue lists photos still awaiting a verdict, the history lists
  the **approved** ones — those objects are live and are what the row is a
  record of, while rejected media is deleted on expiry
  ([photo-uploads.md](photo-uploads.md) §6) and would leave a broken thumbnail
  on an audit trail.
- **Cancel actually cancels.** The desk replaces each `<details>` with a button
  and moves its panel into `.q-panels`, so the cancel handler closes on
  `.q-act-panel`, which is true in both the enhanced and the JS-less shape.
- **The history shows each Trash as a content-free line**, rebuilt from the
  audit log. The entry comes from `admin_action_log`
  (`trash_submission`) and shows **only** the reference, the type, who trashed
  it and when, never the title. It is the permanent record of the action and
  outlives the purge. The row itself, with its content, waits on the Trash
  page (§6) for its 30 days. The line is unscoped (the audit carries no region,
  and a content-free row leaks nothing) and it is hidden when an
  approved/rejected status filter is active, since a trashed row is neither.
- **Trash takes the message thread out of view and keeps it**.
  Every `user_message` row with `channel = 'submission'` and `ref_id` = the
  submission id gets `trashed_at` in the same transaction
  (`MessageService::trashThread()`), so neither inbox lists it, counts it as
  unread, mails it or lets anyone answer it. A thread on another channel that
  carries the same number (a route, a correction) is a different subject and
  stays in view. Restore clears `trashed_at` (`restoreThread()`), read state
  untouched; the purge deletes the thread (`deleteThread()`). A submission
  under legal hold cannot be trashed at all. Pinned by
  `TrashTest::testTrashSubmissionHidesItsMessageThreadFromBothInboxesAndKeepsIt`.
- **Density switch** (`cards` ↔ `list`, remembered in `localStorage` per
  browser, never in the URL — it is a view preference, not a filter). List
  folds every row to a single line and hides body, diff, photos and rider
  reply. That is safe precisely because **decisions are not made here** (§5.1):
  everything hidden is review context the map drawer shows again. The switch
  is revealed by script, so a JS-less curator keeps the full-context cards.

**The routes desk uses the shared card.** A curator moves between
`/moderate/submissions`, `/moderate/routes` and `/moderate/takedowns` in one
sitting, so the card must not change shape under them, and one desk must not
learn something the others do not.

- **The card system is one file, not a copy.**
  `assets/styles/page/moderate/_card_styles.css` holds the `.q-*` CSS and
  `moderate/_card_script.html.twig` the two progressive enhancements; every
  desk gets both, so no desk falls behind the others.
- **The disclosure script is driven off `.q-acts`, not off the card.** A desk
  may put an action row somewhere that is not a queue row — a route proposal's
  DETAIL page has exactly one, belonging to the page — so the script finds every
  action row and hangs its panel host after it. The panel id falls back to the
  row's index when no `[data-item-id]` ancestor exists.
- **The density switch folds every `.q-list` on the page.** The routes desk has
  two sections (proposals and corrections) and a curator switching density means
  the desk, not one section of it.
- **Route corrections are one partial** (`moderate_routes/_correction_item.html.twig`),
  shared by the overview and a route's own page, carrying Message and Trash, so
  one route correction never shows as two different cards.
- **Trash on the routes desk carries the WHEN copy**, like the submissions
  desk. **Escalate is deliberately absent**: a route proposal is a GPX and a
  note, and the escalation path exists for uploaded imagery
  ([photo-uploads.md](photo-uploads.md) §6d).
- `tests/Messaging/CuratorMessageTest` reads its CSRF token from
  `.q-act--message`. Per-panel hooks, not sibling order, so a desk gaining
  another action does not move it.

### 5.3 Curator payload gating on `/map`

`/map` stays public. `MapController::map()` emits the pending payload
(`window.CC_PENDING`, `window.CC_IS_CURATOR`, `window.CC_MOD_TOKEN`) **only**
when *both* hold:

1. `is_granted('ROLE_CURATOR')`, and
2. mandatory 2FA is complete — `!TwoFactorPolicy::requiresSetup($user)`. `/map`
   is on the 2FA-setup enforcer's bypass list (public, cacheable), so without
   this second gate a setup-pending curator would receive un-vetted submission
   data before finishing 2FA.

For anyone else the page source contains **zero** pending data — gating is by
absence, backed by the decision endpoint's own `ROLE_CURATOR` firewall rule.
The `?pending=<id>` deep link silently no-ops for non-curators.

### 5.4 Drawer decision UX

- `window.CC_MOD_TOKEN = csrf_token('submit')` — `submit` is the app-wide
  form token id ([security-architecture.md](security-architecture.md)), so
  the drawer POSTs the same token the queue form family uses; CSRF is never
  disabled. The drawer rejects if the token is somehow absent (fail loudly,
  not a confusing 4xx).
- One **note** may accompany ANY decision, including approve;
  approve-with-empty-note is the fast path. Needs-info requires it (the
  question), and so does **reject**: the note is the facts of the rider's
  statement of reasons ([content-reports.md](content-reports.md) §7). A reject
  without one answers 422 `reject_note_required` with the translated reason in
  `message`, which the drawer shows and puts the focus on the note. Note
  length: `Length(max: 2000)` on `ModerationDecisionType`.
- Keyboard: **A**/**R** *arm* the decision (ring on the button, focus moves to
  the note); **Enter** in the note sends it. Never instant-submit. Mouse
  clicks submit immediately.
- Pending pins are red-bordered teardrops (`#D92D20`, ⏳ icon) with a
  curator-only legend entry, on by default; tooltip = type · submitter
  pseudonym · age. The colour is deliberately outside the votability palette —
  pending items are not on the trust axis (moderation is the pre-public
  spam/abuse/duplicate gate, per the funnel in
  [edit-items/README.md](edit-items/README.md)).
- All submission-derived strings are HTML-escaped client-side in the drawer
  (first user-authored content rendered to other users).
- **Photos ride this same decision** ([photo-uploads.md §5](photo-uploads.md)).
  A submission's pending photos render in the drawer's moderation panel with
  the facts harvested from each file — capture month, and how far the shot was
  taken from the pin — each with a keep/drop tick that defaults to *keep*.
  The unticked ids travel as one more field on the SAME decide POST; there is
  no second endpoint and no second mechanism. Approving approves every photo
  except the unticked ones; rejecting rejects all of them with no per-photo
  escape; needs-info leaves them pending, because the rider is still being
  asked. The `/moderate/submissions` list shows the same thumbs as review context, and
  keeps routing the decision to the map.
- **The OSM question is asked here too** (owner 2026-09-21). A new place is
  not admitted until somebody has said which OSM object it is, or that there
  is none ([catalog-data-model.md §5b](catalog-data-model.md)). The queue card
  carries that chip, and since the decision is made in the drawer, the drawer
  asks it too: `SubmissionQueue::rows()` puts the question
  on every pending row (`osm: {state, ref, candidates}`, `null` when there is
  none: edits, and every rider-facing payload from `ownPendingForMap()`), and
  the drawer draws it above the note for a `new` submission
  (`assets/map/osm-question.js`): the stored candidates, then "Not in OSM"
  last. One click posts to the same `/moderate/osm-answer` the card uses,
  XHR, with `window.CC_OSM_TOKEN` (`csrf_token('moderate-osm-answer')`,
  emitted in the curator block beside `CC_MOD_TOKEN`); the endpoint answers
  JSON (`{state, ref}`, or a 422 with `bad_ref` / `ref_taken`), the answered
  chip replaces the question in place, and Approve goes through. The decide
  POST's own 422 codes (`osm_unanswered`, `needs_info_note_required`) reach
  the toast as their message, and
  `osm_unanswered` highlights the question block.

**Approving keeps the curator on the item** (owner 2026-08-03). The `decide`
response's `item` is used to update the map in place *and* reopen the drawer on
the applied result, so the curator sees what they just applied without a reload:

- **Pool letters** come back as a GeoJSON `feature`. `addCuratedFeature()`
  **replaces** a feature whose id is already present.
- **N · climbs** come back as the `climb` object map.js consumes, rebuilt
  through the same mapper the bulk payload uses (`climbFromRow`), so the
  live-updated climb cannot drift from the served one.
- **A · segments and R · routes** send nothing and close the drawer on a
  toast: a segment's geometry and the route domain are not worth
  half-supporting on this path.

**A pending card must name the change and show what it changes** (owner
2026-08-03):

- The proposed-change block is gated on `now`, and the queue card's diff
  lists every changed field, so a field with **no previous value** (the
  whole "+ add a missing field" funnel, the commonest contribution there is)
  still shows its change; the struck-out value appears only when there is
  something to strike out.
- Even with the change shown, `shade: Exposed` means nothing on its own. An
  edit's card carries **the target item's own rows** ("This item today"),
  read from the catalogue the map has already loaded and rendered with the
  drawer's own row renderer (`recRowsHtml`, extracted for exactly this — a
  second renderer is how an escaping rule gets forgotten in one of them).
  Edits only: a `new` submission has no prior item, and its values *are* the
  proposed change. Resolved at drawer-open time, not when `CC_PENDING` is
  built — that runs before catalog-load has populated the layers.

### 5.5 Map layer vs queue visibility

`SubmissionQueue::pendingForMap()` serves **strictly `pending`** rows —
needs-info pins are hidden from the map until the rider answers (§7.3), while
the queue list shows both `pending` and `needs_info`.

### 6.3 The submitter's own answer — `item_confirmation.source`

A rider adding a water point answers "Potable?" on the improve form. Asking
them the same question again the first time they open the place they just
added reads as though the answer went nowhere — so on approval it is carried
across as their stance (`ModerationService::carryOwnAnswer()`), and the drawer
shows it back as *"You answered: Potable — when you added this place"* instead
of putting the question.

It is recorded as **`source = 'form'`**, and form-sourced rows do not count:

- not in the public tally (`ItemConfirmationService::snapshot()`,
  `CoverageRepository`) — "2 riders confirmed" must mean two riders confirmed
  it, not one rider plus the person making the claim;
- not towards the verification threshold (`ItemConfirmationService::verifyIfEarned()`,
  §10), which is the load-bearing half. Counting a submitter's own answer
  would let them supply one of the confirmations their own contribution needs,
  with one stranger's tap then enough to verify it.

Answering in the drawer later **promotes** the row to `drawer` (the submitter
has now confirmed it as a rider, and it starts counting); a form answer never
demotes a real confirmation. "Unknown" is not a claim either
way and carries nothing, so the map still asks. Only new-item submissions carry
an answer across — an edit that sets `potable` on somebody else's item is left
to the ordinary drawer confirmation.

Owner decision, 2026-08-02: recorded but not counted, over counting it fully.

**An approval puts the item on the map straight away.** The decision response
carries the approved item as the catalog's own GeoJSON feature
(`CatalogProvider::featureForItem()`, the same per-row mapping the bulk payload
uses, so a live-inserted feature can never drift from the served one), and the
drawer inserts it into the pool it belongs to (`addCuratedFeature()`,
idempotent by item id); the map's pools are built once, at boot, so without
this the place would appear nowhere until a reload. It joins as a **community** pin (dashed, `v` absent):
approved is not confirmed, and only a rider's confirmation flips that. A climb
comes back as a climb (`climb`), and an A road stretch as a CC_SURFACE segment
(`segment`, the same builder as the bulk payload, `surfaceSegment()`): the desk
writes it into `CC_SURFACE.segments` and redraws the surface layer
(`window.__ccApplySurface`), so the approved road takes the place of the pending
line at once. R routes send no item and need a reload. The response also
carries the OSM refs the item claims (`refs`, the `ClaimedOsmRefs` rule for
that one item): the desk adds them to `CC_CURATED_REFS` and applies the tile
filters again, so OpenStreetMap's own line or pin under the approved place goes
at once, as after a reload. A new road added to the road it lies on
sends that road (`ModerationService::placeOf()`).

**The decision buttons are delegated, not bound per element.** The drawer body
is re-rendered often (the async "Recent changes" fetch alone rewrites it after
open), and a per-element listener does not survive that: the buttons would come
back looking identical and do nothing, with no request, toast or error.
`community.js` delegates every community button off `document`, the
`.cc-mod-btn` decision buttons included, and hands the click to
`submitModeration()`.

**A note for whoever tests this.** Playwright's `page.click()` dispatches no
events at all against this drawer in the dev browser (SwiftShader, no GPU): a
document-level capture listener sees nothing, while `element.click()` works
normally. Any probe that concludes "the button does nothing" from
`page.click()` alone is measuring the harness.

### 5.2a Geometry is summarised, never dumped

A raw climb payload (two hundred coordinate pairs, the gradient array, the
marker JSON) decides nothing. The one question a curator has about a redrawn
climb is whether it got longer and where it ends now, so the card answers
that.

`App\Contribution\ChangeValue` formats a changed value for a human, and both
diff paths use it: `SubmissionQueue::diffStrings()` (desk cards, the map
drawer's pending card, the history) and `SubmissionChangeSummary` (the rider's
own contributions and messages). Geometry becomes:

| field | reads as |
|---|---|
| `route` | `2.5 km · foot 50.4832, 5.7039 → summit 50.4860, 5.6927 · 101 points` |
| `grad` | `11 samples · -2% to 16%` |
| `steep` | `~20% at 50.4908, 5.7058` (plus *(placed by hand)* when manual) |

The length is a real great-circle measurement of the polyline, not a point
count, so `2.0 km → 2.5 km` states the actual change. A negative low end on
`grad` is information rather than noise: it means the extension descends.

Everything else is untouched — a word stays a word, a multi-select joins with
commas. Malformed geometry degrades to something printable rather than throwing,
because a broken payload must not take the whole queue card down with it.

### 5.2b Before/after for a proposed shape

Text (§5.2a) makes the card readable, not *reviewable*: `summit 50.4860,
5.6927` says nothing about whether the summit moved somewhere sensible (owner:
"a human can't handle this data, we need to see it on the map").

A pending card for a climb carries a **Shape on the map · Before | After**
switch, and the map draws whichever side is selected:

- **After** — solid, in the violet the change history uses for a new value. It
  is the default, because the curator is there to judge the proposal.
- **Before** — muted grey and dashed, the shape the item has today.

A road stretch draws its sides as the surface layer will (§5.2c).

Both sides travel in the pending payload (`SubmissionQueue::shapeSides()`, keyed
`shape`) rather than being read from the loaded catalog: a brand-new climb has
no current feature to compare against, and a changed `route` with an unchanged
`grad` would otherwise be coloured from the wrong profile. The switch is
rendered only for the sides that exist — a new climb gets no dead "Before".

Opening the drawer fits the map to the drawn side, because a summit moved a
kilometre can otherwise land off screen, and an overlay nobody can see is not a
review.

**A switch, not both lines at once** (owner's call, stated twice). The two
shapes usually share most of their length and diverge near one end, so drawn
together they overlap into a single thick smear precisely where the difference
is. Flipping one line in place makes the change read as movement.

Implementation notes worth keeping: the overlay owns its own source and layers
(`cc-pending-shape*`) and clears them before every draw, so switching sides can
never leave a second line behind; **all layers are removed before the shared
source**, because removing a source still in use by a sibling layer throws, and
a throw there leaves the old side on screen while the switch says otherwise. The
switch is delegated off `document` like every other card control (§5.2).

### 5.2c A road stretch draws as the map will draw it

The Before of a new stretch draws nothing of ours (`nothing: true` on the
side, route kept so the map can frame it): WE held nothing for that way, and
the map's own surface layer under it shows the road as OpenStreetMap has it,
with its red "Surface not recorded" dots where OSM records no surface. The
switch still offers Before, so the curator compares that with the After.

Each drawn side of a stretch carries its surface class (`cls`,
`SurfaceVocabulary::tileClassFor()`) and smoothness (`sm`, `very_bad` style),
read from the change, else from the place (a new place holds what it
proposes). `pending-shape.js` draws it as the map draws every road (`render.js`
`SURFACE_W`, map-and-search.md "Our roads look like OpenStreetMap's"): the
class colour and the quality dots over it, fully opaque, on a soft dark edge
that keeps the reviewed road apart from the roads around it. A climb keeps its
gradient colours (§5.2b). Pinned by
`NewItemShowsItsValuesTest::testANewPlaceOnItsOwnOsmWayGetsTheChipAndNoBox`.

Opening a road stretch's card turns the map's Surfaces switch on when it is
off, through the switch itself (`#ovSurface`): OpenStreetMap's road lines and
our own roads go on together, so the road around the stretch shows, and the
road approved next draws over OSM's line at once.

A new road on the stretch of a road we hold is that road's change: both sides
draw the road's own line, Before with its values and After with the new road's
added, and the rows are only what the new road brings (edit-items/A-road-surface.md,
"A road on a stretch we hold adds to it").

### 5.2d What OSM said, so a curator can see what changed

A rider can turn an asphalt road into a gravel one. Usually they are right,
having ridden it; when they are not, the desk is the only place anybody would
notice. `was` is what OUR catalogue held, which for a new item is nothing, so
without a baseline changing what OSM already said would read the same as
describing a road nobody had touched.

The map draws the tile and prints the OSM values in the drawer, and carries
them on the edit link
(`osm_surface`, `osm_highway`), `ContributeController::osmBaseline()` maps them
through the form's own vocabularies, and `CatalogContributionService::newItemChanges()`
records them as the side the rider changed FROM. The desk needs no new UI: the
card already draws `was → now`, so a contradiction reads as
**SURFACE Asphalt → Gravel**, which is the trigger to look twice.

Only surface and road type: they are the two with server-side OSM mappings
(`SurfaceVocabulary::fromTileClass()`, `RoadType::fromHighway()`). Smoothness is
mapped client-side only, so there is nothing here to map it with, and a guessed
baseline is worse than none. An OSM value the form cannot express is left out.

Safe on this path specifically, because `approveNew()` applies nothing from the
change map: `was` here is a display fact and nothing reads it as state. On an
edit `was` keeps its meaning, which `applyEdit()` compares against. Showing
the OSM value even when the rider AGREES with it would need its own field
rather than more weight on `was`; it is not built.

### 5.2e A new item is reviewed as itself, not as a diff

There is nothing to diff a new item against, so the item **is** the proposal: it
waits in state `submitted` holding exactly what the rider asked for. The desk
therefore builds a NEW submission's rows from the item's own attributes rather
than from its `changes` map (`SubmissionQueue::changeRows()`), with `was` null
throughout, because everything is proposed from nothing.

That is also what makes the card survive a revision. A revision is diffed
against the item, and the item already carries the earlier round, so the second
round records nothing for those fields. `mergeChanges()` (§7.3b) keeps them in
the map, and reading the item also shows older submissions whose rows were
filed without it, without rewriting them.

Shape fields stay out either way. A stretch or a line is reviewed on the map
(§5.2a, §5.2b) and never as text, whichever side the rows are built from.

### 5.2f The unseen bar: one mark for a row not opened yet (2026-09-30)

Owner, 2026-09-30: "An item now counts as seen. Please add a mark to every
item in lists that a user has not seen: a vertical bar in front of the row."

**One mark, everywhere.** A list row whose item its reader has not opened
carries the class `is-unseen`: a 4px bar in the brand orange (`--trail`) at
the row's left edge, defined once in `page/account/_shell_styles.css` (the
stylesheet every account and desk page loads) and once in `map.css` for the
map's own lists. Its words, "Not opened yet" (`room.unread`), sit in the row's
heading as `.unseen-note`, visually hidden, from
`templates/partials/_unseen.html.twig`, so a screen reader hears the state and
nobody depends on the colour alone. It is the only unread treatment: the
rider's messages (§7.5a) and the room's posts (§13.7) use it too. Counters are
untouched by it: desk badges count open work (§5.0), the messages and room
counts what is unread.

**Open work only** (owner, 2026-09-30: "If the item got processed it should
be removed from everybody's still-to-view list"). The bar marks work that is
still waiting and that the reader has not opened. Once the item is dealt with
(decided, answered, closed, resolved, dismissed, withdrawn, a route gone live or
retired) nobody sees the bar on it again, on any list: History, the answered
takedowns, the translations history, a desk's "All" filter, the dashboard.
Waiting work, per kind: a submission `pending` or `needs_info`; a route
proposal in state `submitted`; a correction `pending`; a report `open` or
`in_progress`; a bug in `BugStatus::open()`; a translation proposal `pending` or
`needs_info`; a stale translation, for as long as it is stale; a Data finding
`open`; a removal request still on the Takedowns desk. This rule lives in one
place, `DeskSeen::unseenAmong()` (what `cc_unseen()` asks, one query per list):
it returns only ids that are waiting AND not opened by the reader. Every list
asks it the same way; no template decides.

**Per reader, and only by opening.** Loading a list never marks anything, and
one curator opening an item leaves it unopened for every other curator, until
the item is dealt with.

**Waiting again means unopened again.** An item that becomes waiting work after
it was dealt with carries the bar for every curator once more, including those
who opened it the first time: `DeskSeen::forget()` deletes its
`moderation_seen` rows. One kind does this today: a content report whose author
answers an upheld copyright claim (content-reports.md §7).
Messages and room posts keep their own read state (`user_message.read_at`,
`curator_post_read`). Every desk item is recorded in one table:

`moderation_seen(user_id, subject_type, subject_id, seen_at)`, primary key
`(user_id, subject_type, subject_id)`, `user_id` a foreign key to `users` with
`ON DELETE CASCADE`. `subject_id` is text, since reports and photos are named
by a UUID (`App\Moderation\SeenSubject` says what each type's id holds).
`App\Moderation\DeskSeen` is the one reader and writer.

**What counts as opening, per desk.** `App\EventSubscriber\DeskOpenedSubscriber`
holds the table below and records an opening after the page or the decision
went through (a 2xx or a redirect); a refused, out-of-area or missing item stays
unopened. The map drawer posts instead: `POST /moderate/seen` (`moderate_seen`,
curators only, CSRF id `moderate-seen`, the token on the map as
`window.CC_SEEN_TOKEN`), body `type` and `id`, answering JSON `{seen}`; it takes
only `submission` and `catalog_finding`, the two kinds the drawer opens
(`assets/map/desk-seen.js`, once per item per page).

| Desk list | `subject_type` | Opened when |
|---|---|---|
| Submissions queue | `submission` | the map drawer opens the pending submission; the edit form loads from the card's title or ✎ link (`/improve?…&sub=<id>`, or a Text card's `/moderate/text/<id>`); it is decided |
| Routes: proposals (a live route never carries the bar) | `route` | its desk page (`moderate_routes_detail`, also its edit form) loads; it is decided |
| Routes: corrections | `route_suggestion` | its route's desk page loads (it lists the route's open corrections in full); it is resolved |
| Reports | `content_report` | its page loads; it is decided |
| Bugs | `bug_report` | its page loads; it is decided |
| Translations: queue | `translation_proposal` | its page loads (and its decision, posted there) |
| Translations: stale | `translation_stale`, id `<locale>:<entry id>:<English version>` | the key's form loads in that locale while it is stale; a new English wording is a new stale row, unopened again |
| Data | `catalog_finding` | it is opened on the map (`?finding=<id>`); it is answered on the desk |
| Takedowns: open requests | `takedown`, id the photo's UUID | the whole request is on the card and there is no page to open, so it keeps the bar until it is answered or escalated, which takes it off for everyone |
| Room, and the dashboard's room list | `curator_post_read` (§13.7) | the post is opened on the board, or through its submission link |
| Messages (rider) | `user_message.read_at` (§7.5a) | the message is opened, or through its own link |

The contact inbox is off (contact-and-support.md §8) and carries no bar.
Curator applications are an admin page, not a desk list.

**Live, without a reload.** A desk row's ways in carry `data-opens`; following
one (a click or a middle click) makes `assets/js/open-to-read.js` take the row's
bar off at once, so the tab left behind, or the list reached again with Back,
shows it opened. The page it leads to records the opening; nothing is posted
from the list. A message or a room post loses its bar when it is opened in
place (§7.5a, §13.7).

**On the map.** The curator's pending payload carries `unseen` per submission,
and a search result for a pending submission not opened yet carries the same
bar and words. Opening it in the drawer clears the flag for the page and posts
the opening.

**Deploy.** Migration `Version20260930210000` creates the table empty, with no
backfill: every item still waiting arrives unopened for every curator, and
settled work needs no rows, since it never carries the bar.

## 7. Messages: the moderation feedback system (M1-M12)

### 7.0 What the M-codes mean

`M1` to `M12` are the twelve decisions that define this system. Code comments
and the section headings below cite them by number, so this table is what
those citations resolve to.

| Code | Decision | Where |
|---|---|---|
| M1 | One `UserMessage` entity carries all moderation feedback. It is the recipient's inbox copy, **not** the institutional audit trail: that stays on `Submission.decisionNote`/`decidedBy`/`decidedAt` and `route_change_history`. | §7.1 |
| M2 | Every decision on every channel writes a message inside the decision's own transaction, so the pair is atomic and duplicate-proof. | §7.2 |
| M3 | Riders read their messages on the Messages page (`/account/messages`, route `messages`) in the account shell ([account-and-auth.md](account-and-auth.md) §8). | §7.3, §7.5a |
| M4 | Unread bulb on the shared account chip, server-rendered once per page load. No polling. | §7.5 |
| M5 | The map page carries the account chip too, so the bulb reaches the biggest logged-in surface. | §7.5 |
| M6 | The rider's reply to a needs-info request, which flips the submission back to `pending`. | §7.3 |
| M6a | Curator to rider messaging (`curator_message`). | §7.4 |
| M7 | Email as a delivery channel on top of messages. | §7.8 |
| M8 | Retention and garbage collection. | §8 |
| M9 | Trash, the curators' bin. | §6 |
| M10 | `user_message.user_id` carries a real user FK: messages are correspondence *to* a person, not contributed content. | §7.6 |
| M11 | Message and note bodies have an explicit length cap (`MessageService::BODY_TEXT_MAX_LENGTH`, 2000) and are HTML-escaped on every render. | §7.2, §7.4 |
| M12 | Account lock/ban is **not** part of this system. Trash handles the content; the account is the admin desk's job (suspension and removal for a breach, [account-and-auth.md](account-and-auth.md) §6.8). | §7.8 |

### 7.1 `UserMessage` (entity `App\Messaging\Entity\UserMessage`): M1

Columns: `user_id` (recipient), `kind` (enum `UserMessageKind`), `sender`
(`system` \| `curator` \| `rider`), `sender_id` (NULL for system), `channel`
(`submission`, `route`, `correction`, and the other senders' own: `curator_app`,
`areas`, `media`, `translation`, `bug`, and `statement` for a statement of
reasons sent on its own), `ref_id`, `ref_label` (the human
receipt, e.g. `#k7m2x9qa` or a route name; a message sent before
2026-10-22 keeps the `SUB-42` it was sent with), `body_key` + `body_params`
(translation key + params for system messages), `body_text` (curator note or
free-form body, verbatim), `media_id`, `trashed_at` (§6), `created_at`,
`read_at`.

**Inbox, not audit:** the message is the recipient's inbox copy. The
institutional record of who decided what and why stays on the submission row's
decision columns (§3.1) and `route_change_history`. Riders appear to curators
as their desk name (§5.2, `DeskRider`).

Kinds are the cases of `UserMessageKind`; §7.9 shelves them.

### 7.2 Every decision writes a message, in-transaction: M2

`MessageService::sendSystem()` **persists without flushing** and is called
from inside the decision's transaction (`ModerationService::refusable()`), so the message commits
atomically with the status flip; the already-decided guards make the pair
duplicate-proof (at most one message per outcome). If the recipient's account
is already gone (`recipientExists()`), `sendSystem()` returns `null` rather
than violating the FK: the decision itself is never lost.

System bodies render via translation keys (`messages.body.<kind>`) in the
*viewer's* locale; the curator's note, when present, rides along in
`body_text` and renders verbatim (escaped). Body cap:
`MessageService::BODY_TEXT_MAX_LENGTH`, **2000** characters, shared by notes,
curator messages and replies (M11).

**A decision that restricts what the rider added carries its statement of
reasons** (DSA Article 17, [content-reports.md](content-reports.md) §7): a
rejection of a submission, a route proposal or a translation, a retired route,
a photo removed or hidden on a report, a refused file. The statement is stored
on the same row, under the `_statement` body param
(`StatementOfReasons::PARAM`; never a placeholder in the line), and
`sendSystem(..., $statement)` puts it there. A decision with no message of its
own (Trash as abuse, a retired place, photos left out of an approval, an upheld
report) sends one of kind `statement_of_reasons` on channel `statement`
(`MessageService::sendStatement()`, `ref_id` the row it is about, `ref_label`
its reference). The messages page shows the statement under the body line,
with the curator's note inside it rather than beside it; the email is the
statement (§7.8). A rejection's note is therefore required, as a needs-info
question is.

### 7.3 Needs-info reply loop: M6

- The Messages page renders a reply form on a `submission_needs_info` message
  whose submission is still `needs_info` and still has a live deciding curator.
- `POST /account/messages/{id}/reply` (`messages_reply`, CSRF `message-reply`,
  recipient-ownership checked) writes a `rider_reply` message **to the
  deciding curator** (`decided_by`) and flips the submission `NeedsInfo →
  Pending` in the same transaction, re-entering the queue. Stale cases
  (already re-decided, curator account gone) flash `messages.reply_too_late`.
  The reply is desk work, not personal mail (§1.2): it never shows in an inbox
  but the rider's own.
- **A question and its answer are one card.** The messages page folds the
  reader's own reply into the card holding the question it answers
  (`MessagesController::answersToQuestions()`, paired by submission and order
  so a second ask-and-answer round stays straight). The card links its subject
  to `/account/contributions#sub-<id>` and shows the reply form only while the
  question is unanswered and the submission is still `needs_info`.
- **Both ends of the conversation are visible to the rider.**
  `MessageService::listFor()` matches `user_id = :id OR sender_id = :id`, so
  the messages page is a thread rather than an inbox: sent rows carry no reply
  form and are never counted unread. Each row carries `id="msg-<id>"` as an
  anchor.
- The rider's **contributions list** (`/account/contributions`) shows the same
  exchange the curator's desk shows: the curator's question, the rider's own
  last reply, and, while the status is `needs_info`, an "answer the curator"
  link to `/account/messages#msg-<id>`. `ProfileController::threadsFor()` is
  the one query behind it.

### 7.3a A rider can see WHAT they contributed (owner 2026-08-03)

"Your contribution Côte de la Redoute was approved" is the same text for every
edit to that climb, so a rider who fixed the gradient on Monday and the surface
on Tuesday could not tell which one a curator acted on. Both rider-facing
surfaces render the change, as the same was → now shape the desk's `.q-diff`
uses:

- **`/account/contributions` contributions list**: under every row that changed something.
- **`/account/messages`**: inside the decision card, headed "What you changed", **folded
  by default** behind a small "Show details" link (a native `<details>`, no
  script). The card says what happened; the diff is there for the rider who
  wants to check it, not pushed at everyone (owner 2026-08-25). The unread
  card is outlined, with no thicker left edge (same decision).
  **Not** on a needs-info card: there the curator's question is the point, and
  a diff above the reply box pushes it down the page.

**Field names are the form's labels, not the storage keys**, for the rider
and the curator alike.
`App\Contribution\SubmissionChangeSummary` resolves them through
`CatalogFormRegistry` and translates them into the reader's language: a
rider reads "Road quality" (NL "Wegkwaliteit"), never `sq`. The desk and
History build the same rows from the stored changes (`rowsFor()`), without
the shape fields the map shows (`route`, `grad`, `lineGrad`, `steep`,
`steepPoint`, `segment`, `location`); one row per field, the old value struck
and the new one beside it, where the desk once printed `seasonal: Year-round`.
A desk card shows the first three rows and folds the rest behind a "Show 9
more" button at the top right of the change box, beside the first row, so
the button costs no line and stays on the right with the card's other
controls (`moderate/_change_list.html.twig`); a fold starts at five rows,
because hiding a single row saves nothing. The card script
applies the fold, so without JS every row shows. A key the
registry no longer carries keeps the key rather than vanishing: showing
`hairpinsOld` is honest, showing nothing would hide part of what somebody
submitted. Multi-selects join with commas, because
`["Step-free","Handbike-friendly"]` is not an answer anyone gave.

The struck-out half appears only when there was a previous value — adding a
missing field is the commonest contribution there is and has nothing to strike
out. That is the same gate the desk's card uses (§5.4).

**A long text shows only what changed.** When the old and the new value both
have 12 words or more, the row (`diff`) shows the changed words, struck and
new, with up to 6 unchanged words on each side and "…" where the rest is
left out (`TranslationDiff::words()` then `around()`, rendered by
`partials/_change_row.html.twig` on every surface). Adding a second full stop
to a town or region text shows "… heuvels midden in een zee van
~~landbouwgrond.~~ landbouwgrond..", not the whole text twice. The diff
compares only the words between the shared start and the shared end, so a
long text with one change costs little.

**Each row names its submission and leads back to its form.** The row's place
line ends with the submission's code (`Flevoland · NL · #rvqfgyx1`), so a
rider can name it when they write to us. The row's date carries the time too,
in the rider's own time format, and a decided row adds a line with when it
was approved or rejected ("Approved on 22 Oct 2026, 15:17"). Both are short
(`cc_datetime(short: true)`): a Long date preference writes the month short
on these rows; a numeric preference stays as set. The curators' cards end
their rider line with the same code (`rider#53w25a9f · by Admin · #jh4pr1ky`). A text contribution has no item, so
instead of Map and Edit it has one Edit link to the form it was written on
(`PlaceText::formRoute()`): the town text with the town's name, or the
region's geography or history text, in the text's language.

**The messages lookup is scoped by `user_id`.** A message is addressed to its
recipient, so its `refId` should already be theirs — but this reads
contribution content out of the database on the strength of an id carried by a
row, and "should already be" is not an access rule.

### 7.3b A rider revises their submission — they do not file a second one

Owner decision, 2026-08-04: **"he needs to update his update."**

A rider asked a question about their proposal has to be able to go back, see
what they proposed, change it, and send the same submission again. Filing
another one would leave the desk holding two competing proposals for one item
with nothing to say which supersedes which, and the curator's question attached
to the abandoned one.

- **The wizard opens on the rider's own proposal.** `/improve?item=…` overlays
  the `now` side of their undecided submission's `changes` onto the form
  defaults (`ContributeController`), so the fields show what they suggested,
  not what the item currently says; otherwise re-submitting would re-propose
  the item's own values.
- **Submitting amends, and amending ADDS.** `CatalogContributionService::improve()`
  looks for the rider's own undecided submission on that item
  (`openSubmissionFor()`: status `pending` or `needs_info`) and updates its
  `changes` and `payload` in place. The new round is **merged into** the
  existing `changes`, never substituted for it
  (`CatalogContributionService::mergeChanges()`), because the second round is
  diffed against the ITEM and the item already holds the first round's values
  while the submission is still pending; replacing would leave the curator
  reviewing only whatever the rider touched last (owner 2026-08-31). `was` keeps the value from the round that first touched the
  field, since that is what the item held before the submission began; `now` is
  always the newest. **The reference is unchanged**, so the
  message thread the rider and curator have already exchanged still names the
  thing they are discussing.
- **A revision of a NEW submission is written to the ITEM.** For a new item the
  item is the proposal (§5.2e), and `ModerationService::approveNew()` only flips
  its state because there is by design nothing to apply; a revision recorded
  only in `changes` would be dropped on approval (owner 2026-08-31). The amend
  writes the revised attributes, and the geometry when the revision carries a
  stretch, straight onto the item. Only while the item is still `submitted`,
  which is exactly the window in which it belongs to this one undecided
  submission; an edit to a live item goes through `changes` and the curator.
- **It returns to `pending`**, and the previous round's `decision_note` /
  `decided_at` / `decided_by` are cleared — a stale "we need more information"
  sitting on a freshly revised submission reads as a new complaint.
- **`was` still diffs against the ITEM**, never against the previous proposal.
  A curator must see what approving would actually change.
- **A decided submission is never amended.** Approved or rejected is history; a
  further change to that item is a new contribution, which is what it is.

Both halves are pinned by `ImproveBindingTest` — the amend, and the refusal to
amend anything already decided.

### 7.3c The form says a change is already waiting

With a review backlog two riders can propose the same correction to the same
item without either knowing. It costs the second rider their time and a curator
a second reading of the same change.

**Submission path only.** On the `/improve` form for that item, before ten
minutes go into it. NEVER near the confirm buttons: confirming is the path
where duplication is the POINT, and the visible tally there exists to invite
the second and third rider. The two look alike from outside, which is why this
is written down.

**Existence and age, never who and never what.** `CatalogContributionService::otherPendingSince()`
returns one timestamp or null. The content is unreviewed and stays unpublished,
and the age is the only part a rider needs in order to decide whether to
bother. Pinned by a test that fails if the author's name, their address or the
proposed value reaches the page.

**Warn, never block.** The form underneath still works: a second rider may have
something genuinely different to say, and a hazard often deserves re-reporting.

**Two sentences, never merged.** A rider's own waiting change is amended by
what they send next (§7.3b), so they are told that; somebody else's is a second
review of possibly the same thing, so they are told that instead. One generic
sentence would read as a lie to whichever rider got the wrong one, which is why
`otherPendingSince()` excludes the reader's own row rather than the caller
filtering afterwards.

**Open, and the owner's call**: whether to show a count ("2 waiting") rather
than only that one exists. Built without the count, which is the half both
answers agree on. The privacy question behind it is the same one: revealing
that a specific item has activity is thin, but in a small region it plus a
public contributor wall narrows who.

### 7.4 Curator → rider messages — M6a

`POST /moderate/message` (`ModerateMessageController`, `ROLE_CURATOR`
firewall, CSRF `moderate-message`) is the one endpoint for a free-form desk
message on any channel; a `channel` discriminator (`submission` / `route` /
`correction`) selects the referenced row and the **recipient is always
resolved server-side** from it, never trusted from the request. The target's
region must be in the curator's moderation scope (§9). Redirect-back trusts
only the Referer's *path*, and only when it points into `/moderate` (open
redirect guard). Imported routes (no proposer) and dangling author ids resolve
to "no recipient".

**A message on a change runs both ways.** While the submission is `pending` or
`needs_info`, the Messages page shows a reply form on a curator's message about
it. `POST /account/messages/{id}/reply` writes a `rider_reply` to the curator
who sent the message and moves no status; only the answer to a needs-info
question returns the change to `pending` (§7.3).

**The desk shows the conversation.** The open queue card and the History card
show every curator question, curator message and rider answer on the
submission, oldest first (`SubmissionQueue::threadsFor()`,
`moderate/_thread.html.twig`). While the rider spoke last, the open queue card
shows a blue "New reply" tag in its head and on that answer, a dot on its ✉
button, and the conversation unfolded. A curator's next message there clears
it.
With the card script, the ✉ form opens under the last message of the
conversation (`.q-panels--msg`), so a reply follows what it answers.

**The rider sees one card per conversation.** On the Messages page, the
curator questions and curator messages on one submission show as one card,
headed with the submission's title. Its messages run oldest first, marked
"Curator" or "You", with one reply form at the bottom
(`MessageService::conversationsFor()`). Only the newest message of the
conversation counts in the list, the filter counts and the unread bulb; opening
the card marks the older ones read too.

### 7.5 Unread bulb — M4/M5

Server-rendered per page load by a Twig extension (one COUNT query) inside the
shared `_account_chip.html.twig` partial — **no polling**, consistent with the
no-fetch header architecture. The map rail carries the chip, so the bulb
reaches the largest logged-in surface.

### 7.5a Paging, and read state that means something

Every unbounded list on the account side pages through
`App\Pagination\Pager::of()` and renders `partials/_pager.html.twig`, the
same partial and the same arithmetic the moderation desks use, with its keys
in the top-level `pager.*` group.

- **Messages**: 20 per page (`MessageService::PER_PAGE`).
- **Contributions**: 20 per page, place submissions and route proposals in
  one list, newest first, under one `?page=` pager. The controller pages the
  union of both in SQL (`ProfileController::contributionsPage()`), so a route
  proposed after a page of places is the first card, not a card under the
  places' pager ([account-and-auth.md](account-and-auth.md)).

Two consequences worth stating, because both are places a naive pager gets it
wrong:

1. **A question and its answer never split across a page.**
   `MessageService::listFor()` returns thread HEADS only (the reader's own
   needs-info replies excluded), and `repliesBySender()` re-attaches the
   replies for the questions on that page. Paging the flat list would sooner or
   later put a reply at the foot of one page and its question at the top of the
   next, where each reads as an orphan.
2. **Only what is opened is marked read** (2026-09-30, owner: "an item
   should be opened, only then can we tag it as seen, and the counter goes
   down by 1"). Loading `/account/messages`, any page of it, any shelf,
   marks nothing. A message counts as read when its reader opens it:
   - **on the messages page**: an unread received message renders closed,
     its content inside a `<details class="msg-open">` whose summary reads
     "Open message". Opening it makes `assets/js/open-to-read.js` post once
     to `POST /account/messages/{id}/read` (`messages_read`, CSRF id
     `message-read`, the token on the list as `data-read-token`), which
     answers JSON `{read, unread}`: whether this took it off the count, and
     the count now. The page then unwraps the message, swaps its marker to
     read, and lowers every counter of its kind by one (the account chip's
     bulb and Messages count, the Unread chip). A message not addressed to
     the reader, or gone, answers 404; a bad token 403. A link to
     `/account/messages#msg-<id>` (the contributions page's "answer the
     curator") opens that message on arrival.
   - **through its own link**: the message's links carry `msg=<id>`: the map
     link of an approved place, town text or route (`/map?item=…&msg=<id>`,
     `/map?town=…&msg=<id>`, `/map?route=…&msg=<id>`,
     moderation-and-contribution.md §7.7) and, for a needs-info question about a place,
     its edit form (`/improve?item=…&type=…&msg=<id>`, "Open it in the edit
     form"). Arriving at `map` or `improve` with `msg` marks that one
     message read (`App\EventSubscriber\OpenedByLinkSubscriber`), and only
     when it is addressed to the signed-in reader; any other id is ignored.
   Each message opened lowers the unread count by exactly one; opening it
   again changes nothing. `MessageService::markOpened()` is the write for one
   message; `markRead($userId, $ids)` remains for callers that name what they
   mean.
   - **all at once, on purpose**: while anything is unread, the shelves end in
     "Mark all as read" (`form.msg-readall`, `POST /account/messages/read-all`,
     `messages_read_all`, CSRF id `message-read-all`). It marks every message
     addressed to the reader read (`MessageService::markAllRead()`; their own
     sent messages are never unread), says "All your messages are marked as
     read.", and comes back to the shelf the reader was on, without the Unread
     switch, which would now show nothing. Loading a page still marks nothing.

Unread is also *visible*, not just counted: an unread row carries the unseen
bar (§5.2f), the one mark every list uses for an item its reader has not
opened, with "Not opened yet" for a screen reader, and stays closed until
opened; opening it takes the bar off. A read received message carries a double
tick in its header, with "Read" as its accessible name. A message the reader
**sent** carries no marker at all; it was never unread to them. Without the
script the message still opens and stays unread until its link is followed.

### 7.5b Every unbounded list pages

§7.5a covers the account side. **Every other list in the application that grows
without bound pages** too, through the same
`Pager::of()` and the same partial, so "page 3 of 12 · 240 in total" means one
thing everywhere and an out-of-range `?page=` lands on the last page rather
than on nothing.

| Surface | Rows/page | Constant |
|---|---|---|
| Messages | 20 | `MessageService::PER_PAGE` |
| Contributions, places and route proposals together (`/account/contributions`) | 20 | `ProfileController::PER_PAGE` |
| Submission queue · decided history | 25 | `SubmissionQueue::PER_PAGE` |
| Routes desk — proposals · corrections | 25 each | `RouteQueue::PER_PAGE` |
| Takedown desk | 25 | `MediaTakedownService::PER_PAGE` |
| Withheld-photo recovery (admin) | 25 | `MediaTakedownService::PER_PAGE` |
| Legal holds — photos · submissions (admin) | 25 each | `MediaEscalationService::PER_PAGE`, `ModerationService::HELD_PER_PAGE` |
| Curator applications (admin) | 15 | `CuratorApplicationService::PER_PAGE` |
| Contributors wall (public) | 60 | `ContributorWallProvider::PER_PAGE` |

Five rules that a page size alone does not give:

1. **Every list and its count read one shared WHERE.** `RouteQueue`,
   `MediaTakedownService`, `ContributorWallProvider` and `SubmissionQueue` each
   hold a private predicate (or source builder) that the page query and the
   count query both use. A pager whose count
   comes from a second, hand-kept copy of the filter drifts the day either one
   is edited.

2. **A desk badge is not a pager count.** `RouteQueue::total()` and
   `pendingSuggestionCount()` deliberately ignore the region filter — a
   curator who has narrowed to one region should still see how much work the
   whole scope holds, so the pagers read `pendingCount()` /
   `pendingSuggestionsCount()`, which DO follow the filter. Both numbers
   are correct and they are different numbers.

3. **A badge never builds cards to count them.** The takedown badge rides the
   shared shell on every moderation page, so it is
   `MediaTakedownService::pendingCount()`, one SQL count, never a hydration of
   every pending upload.

4. **The Regions desk does not page; it groups.** It lists every region the
   curator can see, narrowed by the country filter, grouped **continent →
   country → region** by the SQL sort in
   `ModerateRegionsController::visibleRegions()` (continent name, nulls last,
   country name, then `area_km2 DESC`), with the nesting assembled from the
   already-ordered rows. Continent and country come from the World reference
   bundle, LEFT JOINed: a region whose country is missing from it groups at
   the end rather than disappearing off a moderation surface. Within a country
   the order is area-descending; region *labels* are translated, so sorting by
   them would mean sorting in PHP.

   **Each country is a collapsed `<details>`** (owner 2026-08-14), so a long
   list of countries does not push everything several screens down. It opens
   when the country filter has narrowed to it, or when it is the only country
   on the desk, the two cases where a shut group would make the desk look
   empty. The `<summary>` carries `N of M ready`, so a
   closed group still answers *is there anything to do here*; a collapse that
   hides the number you came for is not a saving.

   The three mode buttons follow the **map's own order**, Best of · Confirmed
   · Everything (`map/index.html.twig`), so a curator setting a region's
   default meets the rungs in the order the map presents them, which is also
   the order their gates unlock in.

5. **The contributors wall filters on the server.** A client-side filter over
   a paged wall would answer "no such rider" about riders who are merely on
   page 4, so the name search and country select are query parameters (`?q=`, `?country=`) applied in SQL
   across the whole wall, the pager carries them, and the ILIKE escapes `%`
   and `_` so a rider called "100%" searches for themselves. The country
   options still come from the *unfiltered* wall, so narrowing never collapses
   the select to the one country already chosen.

Section counts show the pager's **total**, never the page's length: a "12" over
a section holding 25 of 40 is a lie about how much work is waiting.

Admin pages take `templates/admin/_pager.html.twig` instead of the shared
partial — same arithmetic, same parameters, Bootstrap's pagination classes,
because EasyAdmin pages never load the account shell's CSS that styles the
other one. Its box (`.cc-admin-pager`) is styled in
`assets/styles/admin/admin.css`, which every admin page loads; the fill and
line are mixed from the text colour, so the box reads in the light and the
dark theme.

### 7.6 The FK exception — M10

`user_message.user_id` carries a real user FK, `ON DELETE SET NULL`
(`Version20261001210000`): messages are correspondence *to* the person, not contributed
catalog content. Every account-deletion path runs the deletion hooks
(`UserDeletionService::purge()`), and `ContributionDeletionHook` deletes the
rider's messages there, except a held submission's thread, which the
`SET NULL` keeps (§8). A practical consequence is that decision-path test
fixtures must persist real users: fabricated ids violate the FK the moment a
decision writes a message.

### 7.7 Map links per kind

Messages link to their subject only when it is public. A
`submission_approved` message links to where the submission landed, read from
the submission row (`App\Messaging\ApprovedSubmissionLinks`, only the
reader's own approved submissions), never from the message's `ref_label`,
which is the `#code` receipt and names nothing the map can find:

- a submission with an item behind it: that item, "View it on the map"
  (`/map?item=<itemId>`);
- a town text (moderation-and-contribution.md §3.1b): the town's card, "View it on the map"
  (`/map?town=<osm ref>&ll=<lat>,<lng>&name=<title>`, map-and-search.md §8),
  located by the submission's own point;
- a region text: the region's page, "View the region page"
  (`messages.view_region_page`, `/regions/<slug>`), by the region's current
  slug while it is operational. The region page is not a `msg` target, so
  this link carries no `msg`: the rider has opened the message to see it;
- anything else (an approval with no item and no text target): no link,
  rather than one that opens nothing.

`route_approved` and `correction_done` → `/map?route=<refId>`. Rejected /
retired kinds carry no map link (subject not publicly visible). A needs-info question about a place
links to that place's edit form instead (`/improve?item=<itemId>&type=<letter>`,
the reader's own submission with an item behind it, never a route). Every map
and edit-form link carries `&msg=<id>`, so following it opens the message
(moderation-and-contribution.md §7.5a).

### 7.8 Out of scope here

**M7 email delivery.** The dashboard is the record; email is the delivery
channel on top of it, rendered per `User.locale`, so the needs-info loop, the
one exchange in the system that is *waiting* on somebody, reaches the rider
without them logging back in to look.

- A message that carries a statement of reasons is emailed as the statement
  itself (`StatementOfReasonsMailer`, `emails/statement_of_reasons.html.twig`),
  from the support sender with `Reply-To` the published address, because its
  redress line is "reply to this email" ([content-reports.md](content-reports.md) §7).
- `MessageMailer` renders from the **same** `messages.kind_*` / `messages.body.*`
  keys the dashboard uses, in the **recipient's** locale — not the locale of the
  curator who made the decision. One wording, so an email cannot drift from the
  page describing the same decision.
- Every mail ends with **why it came**, in words that fit what the rider did
  (`MessageMailer::whyKey()`): a contribution (`messages.email_why`, the
  default), a bug report (`email_why_bug`), a curator application and its
  decision, which runs on channel `curator_app` (`email_why_curator_app`), an
  areas change (`email_why_areas`), a country request (`email_why_country`), a
  roadmap follow or proposal (`email_why_roadmap_follow`,
  `email_why_roadmap_proposal`). A new message kind that is not about a
  contribution needs its own line; `MessageMailTest::testEveryMailSaysWhyItCameInWordsThatFit`
  lists them. A country code is never printed as a reference.
- The place or route name in a body line is italic between single quotes
  (`'<em>%title%</em>'`, `'<em>%name%</em>'` in all five locales); every param
  value is HTML-escaped before substitution (`UserMessage::getBodyParamsHtml()`)
  and both the inbox and the email render the line through `|rich`, so a name
  always shows as text and never as markup.
- The mail is a **pointer, not a copy**: headline, body line, the curator's own
  note, and a link. Never the photo, and never anything the dashboard would not
  show that same person. The note travels because on a needs-info the note *is*
  the question.
- **Sends are queued, not immediate.** `sendSystem()` runs inside the moderation
  decision's transaction, so mailing there would announce decisions that can
  still roll back and would hold row locks across an SMTP round trip.
  `MessageOutbox` collects them and `MessageMailSubscriber` flushes on
  `kernel.terminate` / `console.terminate`, after the response and after the
  commit, and on the messenger worker after every message it handled or
  failed (`WorkerMessageHandledEvent`, `WorkerMessageFailedEvent`): the worker
  runs for an hour, and a decision made in a handler (a refused upload, its
  statement of reasons) must not wait for it to exit. The mailer **re-reads
  the row** before sending, so a rolled-back decision sends nothing.
- **`RiderReply` is deliberately silent.** It is addressed to the deciding
  curator, who has a desk that already shows it; mailing every reply turns a
  queue into an inbox.
- A transport failure is logged and dropped. The row is the record.

Message emails do not go through Messenger: the terminate subscriber is the
delivery mechanism, and the `async` transport (`config/packages/messenger.yaml`)
carries no message mail. Moving them onto it would mean the subscriber
dispatches rather than sends; the outbox and the re-read stay useful either
way.

Not built: a per-user email preference. These are transactional messages about
a person's own contributions, so there is nothing to unsubscribe from without
also opting out of being asked questions — but if one is ever wanted, it belongs
on `User` beside `locale`.

The **M8 scheduled GC runner** is `app:moderation:gc` (§8); the repository
schedules nothing itself, and operations.md §1 carries the timer units. **M12
account lock/ban** is explicitly *not* part of this system: Trash handles the
content, the account is the admin desk's job
([account-and-auth.md](account-and-auth.md)).

### 7.9 Shelves: the inbox's three categories and its unread switch

`App\Messaging\MessageCategory` sorts the inbox onto three shelves, and the
split is by **who started it**, not by which subsystem wrote the row — because
that is the question a reader is actually asking when they reach for a filter.

| Shelf | Means | Kinds |
|---|---|---|
| **Contributions** | an answer to something the rider offered or asked for | submission approved/rejected/needs-info, route approved/rejected/retired, correction done/dismissed, **and** takedown granted/declined |
| **Notices** | something the platform did that the rider did not start | photo removed on report, hidden pending review, restored after review, a statement of reasons sent on its own |
| **General** | a person wrote to them, or the project answered them outside a contribution | curator message, bug outcome, curator application received, moderation areas changed, a country they asked for went live |

The takedown split is the case worth stating: a rider who *asked* for their own
photo to come down is being answered, so that files under Contributions; a
photo hidden because a stranger reported it is a notice. Same subsystem, two
shelves, because the reader's relationship to the two events is not the same —
and notices are precisely the ones nobody should have to dig for.

`RiderReply` is on no shelf by design: it is the rider's own answer to a
needs-info question, addressed to the deciding curator so the desk can find it,
and `listFor()` excludes it from the inbox.
`MessageCategory::allFiledKinds()` exists so `MessageFilterTest` can assert the
shelves cover the enum minus that one — a new kind nobody filed would be
invisible under every filter but "All", which is the sort of bug that surfaces
only when a rider says they were never told something.

**Unread is a switch, not a fourth shelf.** It composes with whichever shelf is
open, because "unread notices" is a real thing to want. It is recipient-only,
matching `unreadCount()`: a message the reader WROTE was never unread to them,
so it must not surface their own sent half.

The chips carry counts from one round trip (`countsFor()`, a single grouped
query) because "Notices 0" is the answer and a click to discover it is a click
wasted. Per-category totals count the same set the unfiltered list shows, sent
half included, or the chips would not add up to "All".

They are plain links, not a form: each shelf is a place the reader can bookmark
and the back button then means what they expect. An unknown `?cat=` shows
everything rather than erroring — it is a bookmark to a renamed shelf, not an
attack. A filter that hid everything says so, and does not read as an empty
inbox.

### 5.6 Revoking an approval (2026-10-20)

A curator takes back an approval that was a mistake. What the approval
changed is undone and the submission waits in the queue again, where a
curator decides it as any other: approve, reject or ask. The rider is told
why. `App\Moderation\ApprovalRevoker::revoke()`.

- **Who.** A curator whose areas cover the submission, the same people who
  may approve it (`OutOfScopeException` otherwise). Only an approved
  submission, not one in Trash or under legal hold
  (`moderate.revoke.error.not_approved`, `moderate.revoke.error.held`).
- **Where.** The History desk: each approved row carries "Revoke approval",
  a panel with a required reason (at most 2,000 characters), posted to
  `moderate_revoke` (`POST /moderate/revoke/{id}`, CSRF `moderate-revoke`),
  back to the History desk with "Approval revoked. SUB-n is back in the
  queue." or the refusal. Without a reason: `moderate.revoke.error.reason_required`.
- **What is undone.** What the approval recorded:
  - every `change_history` row carrying its submission id since its last
    revoke goes back to its `old_value`: a place's fields and name, its pin
    (and its OSM candidates are recomputed there), its OSM link, a photo
    description, its gallery (`photos`), a new place's `state` (back to
    `submitted`, off the map) and the places it retired (back to their
    state). A climb's point follows its line again.
  - its photos, approved or left out, wait for a decision again
    (`MediaUpload::reopen()`, `MediaAction::Reopened`); their bytes stay
    public while they wait, as before any decision. A photo whose objects
    are gone stays as it is.
  - a new water place's own potability answer from the form is removed.
  - a town card text, a region lead or a region history text goes back to
    the entry it replaced, writer and credit included: the approval keeps
    that entry on the submission (`payload._before`). An approval from
    before this was kept puts back the words readers saw when the rider
    sent theirs (`changes.was`) as a text of nobody's, or removes the entry
    when there were none.
  - a text's Wikipedia credit decision (`_credit`) is dropped; the writer's
    own answer stands until the next approval decides it again.
- **Nothing newer is overwritten.** The revoke is refused, naming the
  values (`moderate.revoke.error.changed_since`, "Not revoked: these values
  were changed after the approval: ..."), when anything the approval wrote
  changed since: a later history row on the same place and field, a value
  that no longer reads as the approval left it, a place that is gone, or a
  text written over. A later approval that was itself revoked is no change.
  The curator changes the values by hand, or revokes the later change first.
- **The record.** The undo is written as `change_history` rows of its own,
  `old_value` and `new_value` swapped, credited to the curator, under the
  same submission. The submission keeps `payload._revoked[]`: `{by, at,
  reason, approvedBy, approvedAt, historyUpTo}`; `historyUpTo` closes the
  revoked approval, so its rows and undo rows are told apart from the next
  approval's. Status `pending`, the decision fields cleared. The queue card
  and the map drawer show "Approval withdrawn · {when} · {reason}". The
  admin log gets `submission_revoked`, `SUB-n · type=...`, content-free.
- **The rider** gets `submission_revoked` ("Approval withdrawn", in
  Contributions) with the reason, unless they revoked their own. Deleting
  an account nulls its id in `_revoked[]` and in a kept `_before` entry.

Pinned by `ApprovalRevokeTest`.

### 5.7 `/moderate/countries`: which countries have the base content (2026-12-15)

One row per country in the `country` table, open to every curator, read
only (`ModerateCountriesController`, `App\Onboarding\CountryCoverage`). The
row shows the country's status (planned, seeded, live) and six columns:

| Column | Source | Gap when |
|---|---|---|
| Map places | `SUM(coverage_count.n)`; the date is the newest `ok` `load` step in `coverage_run_step` for the country's extract or a part of it | 0 |
| Road surfaces | `coverage_way_surface_country.ways` and `loaded_at` | no row or 0 ways |
| Elevation | `country.elevation_has_dem` and `elevation_checked_at`, written by `app:country:check-elevation`: true when the instance gave heights, false when it gave none ("no heights"); an unreachable instance writes nothing. `--all` checks every seeded and live country, one line each | not true: "no heights", or "not checked" when nothing is recorded; the open row prints the command |
| Bikes on train | `TrainBikeRules::forCountry()`, linked to the company page | never: a country without passenger trains has no rule to miss |
| About and geography | the region page's first text: per language the Wikipedia `extract` in `region.context`, replaced by the local text in `region.context_curated` where one exists (`RegionLead`) | fewer than the shown regions |
| History, nature and culture | regions whose `region.story` has a `text` in any language | fewer than the shown regions |

The dates under the counts are numbers, as on every staff page
([account-and-auth.md §9](account-and-auth.md)): 15-12-2026 for a reader who
chose 15 December 2026.

The two text columns count shown regions (`pending` false), as "4 of 13". A
country with no shown region has a gap in both. Each text also says where it
came from: `wikipedia` (the harvested About text), `written` (a local text
with a `userId`), `adapted` (a local text marked `derived`: carried over from
Wikipedia) or `generated` (a local text with no person). Under each
count the row says how many regions have each origin, counting a region once
under its weightiest: written, then adapted, then generated, then Wikipedia
(`CountryCoverage::originCounts()`). Opening a row lists every region,
pending ones marked "not shown yet", with each language a text exists in and
its origin, or "missing". "Only countries with a gap" (`?gaps=1`) keeps
the rows with at least one gap (`CountryCoverage::gaps()`). Rows sort by the
country's name in the page's language. A table the pipeline has not made yet
reads as empty, never as an error.

## 6. Trash, the curators' bin (2026-10-01)

Owner, 2026-10-01: "The message thread about a contribution a curator moves to
Trash: keep these a while including the trashed item." Thirty days.

**What Trash does.** A curator trashes a submission (any status, never one
under legal hold), a route correction (any status) or a route proposal (only
while submitted or rejected). The row is not copied anywhere: it stays where
it is and records the move.

| Table | Marked by | Kept for a restore |
|---|---|---|
| `submission` | `status = 'trashed'`, `trashed_at`, `trashed_by` | `trashed_from`, the status it had |
| `route_suggestion` | `status = 'trashed'`, `trashed_at`, `trashed_by` | `trashed_from` |
| `recommended_route` | `state = 'trashed'` (`ItemState::Trashed`), `trashed_at`, `trashed_by` | `trashed_from`, submitted or rejected |
| `item` of a NEW-place submission, while still `submitted` | `state = 'trashed'` | restored to `submitted` |
| `user_message` of the row's thread (channel `submission`, `correction` or `route`) | `trashed_at` | cleared on restore |

Photos are not touched in the bin: a pending photo stays pending and
unpublished. The content-free audit line (`TrashActions::Trash*`) is written on
every Trash, ending `ground=spam` or `ground=abuse`. `Version20261001210000`
adds the columns.

**Every Trash names its ground**: spam or abuse (`StatementGround::forTrash()`),
a required radio in each Trash form (`moderate/_trash_ground.html.twig`, on the
queue card, a route correction and a route proposal), checked again by
`ModerationService::trashFacts()`. Abuse also needs the facts, in a box the
rider reads. The ground is not stored on the row; the audit line carries it.

**Hidden everywhere but the Trash list.** A trashed row is on no queue, no
History page, no map layer (curator or public), no rider page but one (the
account dashboard, the messages page, the unread badge), not in the curator
room's submission search or card links, not in an applicant's evidence count,
and a report about it reads as gone. Two exceptions, both the rider's own:
the rider's Contributions list keeps the row, greyed and tagged **Removed**
(`account.sub_status_trashed`, `account.route_state_trashed`), with no map,
edit or conversation link (owner 2026-10-01: a rider whose real contribution
was trashed by mistake sees what happened and can ask); and the GDPR data
export: it is everything we hold about
them (Art. 15), so a trashed row and its thread are in it, marked `trashed`
(`trashed_at` on messages), until the purge deletes them. Positive
status lists (`pending`, `needs_info`, `approved`, ...) leave it out by
themselves; the queries that listed every status filter `<> 'trashed'`. No
one can write to it: decide, withdraw, revise, escalate, the OSM answer, the
proposer's edit page and the Routes desk's edit refuse it; a curator cannot
message about it and the rider cannot reply on its thread; a photo of it that
finishes scanning sends no message. A rider re-adding an OSM place whose item
is in the bin revives that item, as for a rejected one, instead of failing on
the unique `source_ref`.

**What the rider is sent.** Trash as **spam** sends nothing, no message and no
email: DSA Article 17(2) does not apply to deceptive high-volume commercial
content, and a statement would tell a spammer what got caught. Trash as
**abuse** sends a statement of reasons with the curator's facts
([content-reports.md](content-reports.md) §7), as a `statement_of_reasons`
message on the `statement` channel, so it is not hidden with the thread and
not purged with the row; it goes when the account goes. A restore sends
nothing either way. On their Contributions list the row turns grey with the
Removed tag, its thread leaves their messages page, and after a restore both
come back as they were; after the purge the row is gone from the list too.

**The Trash page** (`/moderate/trash`, `ModerateTrashController`, chip beside
Queue and History on both desks) lists the bin in the reader's areas
(`ModerationScope`), newest first and paged: kind, title, the rider, who
trashed it and when, the status it had, what it changed, the photo count, the
thread, and the day it is deleted for good. **Restore** (POST
`/moderate/trash/restore`, CSRF `moderate-restore`) is for a curator of the
area or an admin, and puts back exactly the status, the pin and the thread
(`ModerationService::restoreSubmission()`, `RouteModerationService::
restoreSuggestion()` / `::restoreProposal()`), audited content-free
(`TrashActions::Restore*`).

**The purge.** `TrashBin::purgeExpired()` deletes what has been in the bin more
than `TrashBin::TRASH_DAYS` (30, a constant) days, one transaction per row,
deleting the photos
(`MediaDisposalService::purgeForSubmission()` / `purgeForRoute()`), for a new
place its still-trashed item, the thread (`MessageService::deleteThread()`,
for every kind), then the row; audited content-free with no actor
(`TrashActions::Purge*`). A row under legal hold is never purged. It runs
through the two runners §8 lists.

## 8. Retention and garbage collection

Owner, 2026-10-01: "Keep internal messages as long as the users are in the
system. When they are out for 2 years we automatically delete their account,
or they clear their accounts themselves."

**No timer on settled work.** A rejected or withdrawn submission, a dismissed
correction, a rejected route and every message about any of them stay as long
as the rider's account exists. Nothing sweeps them by age.

**Account deletion takes them** (`App\Moderation\ContributionDeletionHook`, a
`UserDeletionHookInterface`, so it runs on every path through
`UserDeletionService::purge()`: the rider's own deletion, the admin's Remove
account, `app:user:purge` and the 24-month dormancy sweep, account-and-auth.md
§6.3 and §6.5):

| What | On account deletion |
|---|---|
| Their rejected and withdrawn submissions, also while in Trash | deleted, with their threads |
| Their dismissed route corrections, also while in Trash | deleted, with their threads |
| Every message addressed to them, and every reply they wrote to a curator, on any channel | deleted |
| Their approved submissions and applied corrections | kept, credited to nobody (the catalog rows never pointed at the account) |
| Their pending and needs-info submissions | kept for a curator to decide, without the thread |
| Their rejected route proposals | kept (rejected-route GC is still open, §15), without the thread |
| Their photos | `MediaDeletionHook`: what was never approved is purged, approved credit anonymised (photo-uploads.md §6) |
| Their season votes | `SeasonVoteDeletionHook`: the closed lists they voted in are stored first, then every vote row is deleted (route-domain.md §8d) |
| A submission under legal hold | kept, with its whole thread and photos |

`user_message.user_id` is `ON DELETE SET NULL` (`Version20261001210000`,
§7.6): the hook deletes the rider's messages itself, so the only rows that ever reach the `SET NULL` are those of a held
submission's thread, which keep their place addressed to nobody.

**What runs on a clock here** is the Trash purge (§6). Two runners:

1. **Opportunistic** on the moderation desk renders (`/moderate/submissions`,
   `/moderate/routes`, `/moderate/trash`): `TrashBin::sweepOpportunistically()`,
   fire-and-forget, cache-throttled to once an hour (`moderation_trash_purge_last`),
   never throws.
2. **`app:moderation:gc`**: the idempotent console entry point for the worker
   host's daily timer (operations.md).

`moderation.retention_months` (system-configuration.md §2) times none of
this. Its one reader is `MediaDisposalService::collectRejected()`:
a rejected photo's files are deleted that many months after the decision, run
by `app:media:gc` (photo-uploads.md §6).

Still open (§15): rejected `recommended_route` rows, and never-answered
`needs_info` submissions, which wait for ever unless the account goes.

## 9. Moderator areas — region/country scoping

### 9.1 Model

`moderator_area` (entity `App\Moderation\Entity\ModeratorArea`): `user_id`
(FK → `users`, ON DELETE CASCADE) plus **exactly one of** `region_id`
(FK → `region`, ON DELETE CASCADE) or `country_code` (VARCHAR(2), ISO 3166-1
alpha-2), enforced by the DB CHECK constraint
`(region_id IS NULL) <> (country_code IS NULL)` (migration
`Version20260714210000`); unique over `(user_id, region_id, country_code)` —
created `NULLS NOT DISTINCT`, without which PG would permit duplicate rows
through the NULL column.
A user's scope is the union of their rows. Rows are storable for any user but
inert without `ROLE_CURATOR`.

**Assigning them has two surfaces.** The user page's "Assign moderation areas"
action (`UserCrudController::moderator_areas()`) is the per-user picker (the
form `setModeratorAreas()` posts to), and `/admin/moderator-areas`
(`admin_moderator_areas_overview`, in the admin menu) is the overview: every
elevated account with the regions it covers and a link into that picker, so
"which regions have a curator?" is answered on one page. An empty
assignment renders as **Global (sees everything)**, never as "none": empty means
global, which is the opposite, and getting that backwards would misread the most
consequential row on the page.

**Neither surface may hydrate `Region` entities.** A `Region` carries its `geom`
polygon, hundreds of megabytes across the onboarded regions, which would
exhaust the 128 MB PHP memory limit to build a `<select>` that needs three
columns. Both select `id, name, country_code` through DBAL, grouped into
`optgroup`s by country. Raising `memory_limit` only moves the wall: every
onboarded country adds geometry, and this page is
[onboarding playbook](../../wiki/developers/data-ops/onboarding-a-country.md),
so it sits on the path of every new country.

### 9.2 Scope semantics

- **Unassigned = global**: a curator with zero rows moderates everything
  (rollout-safe, right for small teams). `ROLE_ADMIN` is always global
  regardless of rows. A 2026-08-25 security scan filed this as a fail-open
  default; it is a deliberate one, and it stays. Curators are appointed by hand
  through an audited admin action (§9.4), the appointment is the trust decision,
  and areas are a division of labour laid over it rather than the grant itself.
  Defaulting a new curator to moderating nothing would make every appointment a
  two-step act whose second step is easy to forget, and the failure mode of
  forgetting it is a silent one: a queue that looks empty. The appointment
  itself asks for the areas (§9.4), so "global" is never the result of a
  forgotten second step: it is a tick the admin sets on purpose. Revisit if curators
  ever stop being hand-appointed. The rule is about curators only: the admin
  user page shows "Not a curator" for an account without `ROLE_CURATOR` or
  `ROLE_ADMIN`, and "All areas" only for a curator or admin without rows
  (`UserAdminActionsTest::testARiderWhoIsNoCuratorHasNoModerationAreas`).
- **NULL-region items are in scope for every curator** — deliberate, so
  outside-all-regions submissions never fall through the cracks.
- The in-scope rule exists exactly twice, as verified twins:
  `ModerationScope::sqlFragment()` (parameterised SQL used by both queues;
  omitted entirely when global; empty lists bind impossible sentinels so the
  `IN ()` clauses stay valid; the table alias is allowlist-guarded because it
  is interpolated) and `ModerationScopeProvider::allowsRegion()` (the PHP
  write-guard predicate). Rule: `region_id IS NULL` OR `region_id ∈ regionIds`
  OR the region's `country_code ∈ countryCodes` (codes uppercased on both
  sides).
- `ModerationScopeProvider::coversRegion()` is the stricter question for a
  curator's own unreviewed words (a town or region text applied on sending,
  the town page's direct pen, moderation-and-contribution.md §3.1b): global,
  or a non-NULL region `allowsRegion()` admits. A NULL region is on every
  desk, and in nobody's own area.

### 9.3 Enforcement — filtering AND hard guards

Hidden queue rows are not a security boundary. Scoping applies to:

- **Reads**: `SubmissionQueue` (rows, `pendingForMap` / `CC_PENDING`, totals,
  badge counts, filter dropdowns) and `RouteQueue` likewise.
- **Writes (403 out of scope, `OutOfScopeException`)**: `/moderate/decide`,
  `/moderate/trash`, `/moderate/escalate-submission`, `/moderate/escalate`
  (the photo's region comes from its owning submission; an unclaimed upload has
  no region yet, and a null region is in scope for everyone as above), every
  route moderation write (approve/reject/retire/save, trash, correction
  done/dismiss), and `/moderate/message` (the referenced row's region). The
  route detail page itself 403s out of scope. The 403-reveals-existence
  trade-off is accepted as consistent, documented semantics.

  **The two escalation paths are guarded like the rest** (security scan
  2026-08-25). Escalation is the heaviest verb on the desk: it puts a row into
  legal hold, hides its photos and mails a human, and both endpoints take a
  bare id, so without the guard a region-limited curator could pull any
  submission on the platform out of its queue. Pinned by
  `App\Tests\Moderation\SubmissionEscalationTest`.
- **Visible scope**: the moderation shell label always shows the actor's scope
  — assigned area names via `ModerationScopeProvider::describe()`, or "All
  areas" (`account.mod_scope_all`).

### 9.4 Assignment

An audited support-desk action, not an EasyAdmin CRUD:
`UserAdminService::setModeratorAreas()` validates every region id and country
code against the reference tables, replaces the target's rows, and writes the
`moderator_areas` audit entry (resulting set as the note) in **one
transaction** — the same pattern as every other admin desk mutation
([account-and-auth.md](account-and-auth.md)).

**Appointing a curator asks for the areas first.** "Grant curator" on the
admin user page opens the same area picker, with one extra tick: "All areas".
The admin picks one or more regions or countries, or ticks All areas. Neither,
or both, grants nothing and shows an error (`admin.flash.areas_choose`).
`UserAdminService::grantCuratorWithAreas()` checks the areas first, then adds
`ROLE_CURATOR` and saves the areas in one transaction, with the
`grant_curator` and `moderator_areas` audit rows. It refuses an account that
is already a curator; that account changes areas with "Assign moderation
areas". So a new curator never moderates everywhere by accident in the time
between the grant and the areas. Pinned by the `testGrantCurator*` tests in
`UserAdminActionsTest` and `UserAdminServiceTest`. An approved curator
application (§11.5) still uses `grantCurator()`, because the application
already names its area.

## 10. Utility confirmations — potability & "still here?"

Utilities are **confirmed, never voted** — the complement of the votability
funnel in [edit-items/README.md](edit-items/README.md).

### 10.1 Stance model

`ItemType::confirmationStances()` (`web/src/Catalog/ItemType.php`) is the
source of truth:

| Type | Stances (`ConfirmationStance`) | `stanceKind` |
|---|---|---|
| B · Water & food | `potable` / `not_potable` | `potability` |
| B · Water & food, **authority row whose `potable` starts with "Yes"** (a register tap) | `exists` | `existence`. The register is the potability answer; asking a rider whether RIVM's tap is drinkable was the wrong question (owner 2026-09-06). `ItemConfirmationService::offeredFor()` is the one rule; the snapshot, the POST validation and `stanceKind` all read it. |
| C · Public toilets, D · Services, E · Hazards, F · Getting there, G · Shelter, N · Climbs, O · Where to sleep, P · Scenic views, Q · History & culture | `exists` | `existence` |
| A · Road surface | `exists` / `not_as_described` | `accuracy` ([edit-items/A-road-surface.md](edit-items/A-road-surface.md)) |
| R · Quality rides | none: routes have their own community loop ([route-domain.md](route-domain.md)) | - |

**Why the existence row is broad** (owner decision 2026-08-12). The test is
not "could this place vanish", which would exclude a castle and a mountain. A
confirmation is a rider saying *I was there and this is right*: that it exists,
that it is where we say, that it is what we call it. A climb can be wrong about all three, and an AI-generated photo of a viewpoint is
exactly what a second rider standing at the spot disproves. Everything a rider
can stand in front of is confirmable; voting (best-of) remains a separate,
additional funnel for the types that have it.

**Two ways to Verified, one destination.** `ItemConfirmationService::verifyIfEarned()`
promotes an item from Unverified to Verified and writes a `ChangeHistory` row
for the state change, on either of two grounds:

- **A curator's word settles it.** A single Drawer-sourced confirmation by a
  `ROLE_CURATOR`/`ROLE_ADMIN`. Three riders should not be needed to agree that
  a castle is a castle.
- **`map.item_verify_threshold` independent riders**, 2 by default
  (system-configuration.md §2). Repetition by strangers is the only real check
  this project has, since a photo can be generated and a place invented. It is
  deliberately lower than the route threshold of 3: "I rode this whole route"
  is a bigger claim than "this tap is here", and a region thin enough that
  three riders never meet at one fountain would keep a `?` on it forever. One
  row per rider is a database constraint, so a count of rows is a count of
  people.

Owner ruling 2026-09-09: "if the `?` mark is gone, it has verified state". The
map and the database agree on what verified means: `CatalogProvider`,
`PublicItemsProvider` and `CuratedReadiness` all read `state = 'verified'` and
nothing else (map-and-search.md §12).

**The curator's word is recorded, never inferred** (owner 2026-09-10:
"curator confirmed, as this is stronger"). `item_confirmation.by_curator` is
written at the moment of the answer, from the roles the confirmer held then, and
never comes back off: a rider promoted to curator strengthens their standing
answer on their next tap, and a demotion cannot rewrite who was standing there.
`Version20260910170000` adds the column and backfills it from the roles each
confirmer holds today, which is the only evidence the older rows left.

Readers use the recorded flag, never arithmetic over the threshold:

- the drawer reads `byCurator` off the snapshot and says "A curator
  confirmed", or "{n} confirmed, one a curator" once riders stand behind it too
  (`d_confirmed_curator`, `d_confirmed_curator_many`).
- in `ItemEvidenceResolver` a recorded answer settles `verifiedBy` outright;
  the count speaks only where no such row exists, which is what a pre-column row and an
  import-promoted row look like. The **rung** is unchanged either way, because
  rung 11 is a curator's word AND nothing else and `EvidenceRung` applies that
  test itself (data-provider-hierarchy.md §6.7.7).

**The rule does not read provenance.** An OpenStreetMap node, a national
register entry and a rider's own pin all start Unverified and all leave it the
same way: somebody stood there. `Version20260909210000` swept the rows that had
already collected the threshold so no rider's existing work was thrown away.

**It does not read type or region either. The threshold is one number, and it is
never scoped** (owner ruling 2026-09-09). `map.item_verify_threshold` is global:
not per item type, not per category, not per country, not per region. Per-region
scoping is the worse of the two, because it makes the same word mean different
things in different places, but neither is allowed. Three reasons, in the order
they cost.

1. **A shared dataset cannot afford two meanings of one word.** The whole value
   of publishing `verified` is that a consumer who has never met us can rank on
   it. If a Dutch tap earned it at 2 and a Spanish col at 4, nothing can compare
   the two, and the field stops carrying information at the exact moment
   somebody outside relies on it. That is the failure this project exists to
   fix, so it is not one to re-create in our own schema.

2. **It would split `verified` again, one layer down.** The 2026-09-09 ruling
   gave `verified` one derivation everywhere. A scoped threshold would move
   variation out of the queries and into the data, where it is harder to see: every row still reads
   `state = 'verified'`, but two rows holding it earned it under different bars,
   and no query can tell them apart.

3. **Every difference people will point at is real, and none of them is a
   threshold problem.** Each already has its own instrument, and reaching for
   the threshold instead answers a different question:

   - **Perishability.** A road closure goes stale in a week; a col does not.
     That is decay, and `web/src/Catalog/ConfirmationFreshness.php` carries it
     with a configurable `map.confirmation_stale_months`
     (system-configuration.md §2).
   - **Seasonality.** Dutch taps are shut off over winter; the same kind of tap
     in a warmer country runs all year. The place already answers that itself:
     B · Water carries a `seasonal` field with `Year-round`, `Summer only`,
     `Frost-shut in winter` and `Unknown`
     (`web/src/Catalog/CatalogFormRegistry.php`), and the confirmation window
     rolls rather than resetting on 1 January. A tap nobody can reach in
     January is not a tap two riders disagree about, so a cheaper Dutch bar
     would publish confidence where there is only an empty season, and it would
     do it in the one country whose register we already read.
   - **A region too thin for two riders to meet at one fountain.** That is a
     coverage problem, and the curator door above already answers it: one
     curator's word settles an item outright, precisely so a quiet region is not
     stuck behind a bar its population cannot clear.

   So a future change that appears to need a scoped threshold is a signal that
   the question belongs to decay, to a seasonal attribute, or to the curator
   door. Move it there rather than splitting this number.

**A confirmation outlives the row's custody.** A provider harvest may change an
item's attributes, its freshness and which tier keeps it
(data-provider-hierarchy.md §6.7.2), and it may never delete an
`item_confirmation` row. Custody moves both ways; evidence only accumulates. A
rider who confirmed a tap in May still confirmed it after a register publishes a
newer survey in September, the drawer says both (data-provider-hierarchy.md
§6.7.3), and the tally keeps counting the rider. Any harvest path that deletes
confirmations is a defect, not a cleanup.

`NotPotable` never promotes, and neither does `NotAsDescribed`: a warning is not
a vouching. Only `Potable` and `Exists` count towards the threshold
(`ConfirmationStance::vouching()`). Form-sourced answers never count at all,
because a submitter is not a witness to their own submission. The POST response
carries `verified: true` on the transition so the map can flip the "?" badge in
place (`markItemVerified()`), instead of leaving a rider looking at a payload
fetched before their own confirmation. The same promotion runs from the wizard
when a curator ticks "Mark it confirmed" on their own applied edit (§1.6,
`CatalogContributionService::confirmNow()`): one confirmation path, two
buttons.

`ItemType::isConfirmable()` = "has stances". One stance **per rider per item**
(`item_confirmation`, UNIQUE `(item_id, user_id)`, tally index
`(item_id, stance)`, and `(user_id, source)` for the season ballot's voter
check, route-domain.md §8d), **switchable**: flipping potable ↔ not-potable updates
the row and never double-counts (`ItemConfirmationService::record()` rejects
stances the item's type does not offer).

### 10.1a A confirmation goes off, and the map says so

An item confirmed half a year ago is not the same claim as one confirmed last
week (owner 2026-08-12). A
**stale item's pin gains an orange ring**, so a rider passing it can see,
without opening anything, that it is worth a look. **One confirmation resets
the clock** - the point is a nudge, not a chore.

**The failure this is designed against is not a wrong date.** It is that six
months after launch most of the map is orange, and an orange that
means "everything" means nothing. Three rules keep the signal narrow, and all
three live in `ConfirmationFreshness`:

1. **Never confirmed is not stale, it is UNVERIFIED.** An item nobody has
   stood next to already has its own state and its own signal (`v` absent in
   the payload, `stateUnverified` in the drawer). Ageing something that was
   never fresh would paint every harvested OSM row orange on day one.
2. **Only letters whose confirmations GO OFF**, a narrower predicate than
   §10.1's stance list: `ItemType::confirmationAges()`. Every
   place a rider can stand next to is *confirmable* - that is §10.1's point -
   but **a tap breaks, a shop shuts, a hazard clears; a viewpoint does not
   stop being a view.** So B, C, D, E, F, G, O and A age; N, P and Q never do.
   Reusing `confirmationStances()` here would age the whole map, because it
   covers nearly every letter (§10.1).
3. **`source <> 'form'`**, as everywhere else: a submitter answering their own
   improve form ([§6.3](#63-the-submitters-own-answer--item_confirmationsource))
   is not somebody having checked, and letting it reset the clock would let a
   contributor keep their own pin fresh for ever without anyone visiting.

**Three bands, one dial.** `map.confirmation_stale_months` sits on
/admin/system-config beside the other editorial dials (default 6), because six
months is a guess about how fast the built world changes and a guess belongs
where it can be revised rather than redeployed. The middle band is half the
window - a six-month dial reads fresh for three months, ageing for three, then
stale - so `ageing` needs no second dial to explain it. **Stale** gets the
orange ring; `ageing` is a state the drawer explains in words. A fourth band,
**`very_stale`**, starts at twice the window (over 12 months with the default
dial) and gets a thick red border in the ring's place, the red of "not
usable" (owner 2026-09-28: "the red border should be for very stale items,
longer than 12 months"). Still one dial: the red follows the orange. The
waiting-for-a-moderator pin is the red hourglass pin the pending layer draws,
never a border. The keys state the months from the dial itself
(`cc_stale_months()`), so a changed dial changes the key.

**The drawer's freshness line.** `CatalogProvider::feature()` emits
`f.freshness`, which `drawer.js` renders. The key is **absent** for every item
rules 1 and 2 exclude.

**The rider's half.** The ring is a passive colour; `/account/contributions` carries the half
a rider can act on - a short "worth a look near you" list, stale places inside
their own base-location radius, soonest-forgotten first. It is absent entirely
without a base location: there is no "near you" to answer, and a national list
of old taps is a chore, which is the thing this must never become. It applies
**the same three rules as the map** - two surfaces disagreeing about what stale
means would be worse than either being wrong - and cuts on a DATE
(`ConfirmationFreshness::staleBefore()`) rather than on a state computed per
row.

Related: `ClosureLifetime` is the same idea already built for one letter - a
closure retires itself, and a confirmation ages itself. Pinned by
`ConfirmationFreshnessTest`.

### 10.2 Endpoint contract (`ItemConfirmationController`)

- `GET /items/{id}/confirmations` — `PUBLIC_ACCESS` (explicit rule in
  `security.yaml`, for cacheability past the lazy 2FA firewall): public
  tallies keyed by the offered stances, `total`, `stanceKind`; the viewer's
  own `mine` stance and a CSRF token (**token id `item-confirm`**) only when
  authenticated.
- `POST /items/{id}/confirm` — requires `ROLE_USER` with a **clean 401**
  (never a login redirect) + CSRF (token id `item-confirm` — **not** in
  `stateless_token_ids`, so session-backed as built; the deviation and its
  resolution options are recorded in
  [security-architecture.md](security-architecture.md) §5.1/§8);
  unknown/unoffered stance → 422.
- Votable or unserved items **404** on both endpoints (served =
  `ItemState::SERVED`, serving contract:
  [catalog-data-model.md](catalog-data-model.md) §4, §9; mirrors the route
  community-loop API pattern).

### 10.3 Drawer surface

The generic vote CTA is gated to votable layers (`CC_VOTABLE`), the
confirmation panel to confirmable layers (`CC_CONFIRMABLE`) — both are layer
key sets in `community.js` mirroring `ItemType::isVotable()`/`isConfirmable()`. The
panel hydrates async on drawer-open; water shows both tallies, other utilities
a single confirm; anonymous viewers see the counts plus a "Log in to confirm"
prompt (counts public, recording gated).

### 10.4 Yes is not the only answer — condition reports

A confirmation says a place is right. Three more answers say it is not, and they
are **edits, not confirmations**: a claim about the place rather than a vote on
it, so they travel as ordinary submissions through the ordinary queue (owner
decision 2026-08-12).

| Button | Writes | Offered on |
|---|---|---|
| ⚠ Out of order | `condition = 'Out of order'` | B · water, C · toilets, D · services (`CC_BREAKABLE`) |
| ⌀ Closed | `condition = 'Closed'` | B, C, D, F, G, P, Q |
| ✕ Not there anymore | `condition = 'Not there anymore'` | B, C, D, F, G, P, Q |

`condition` is a registry field on those seven types (`CatalogFormRegistry::CONDITION`
for B, C and D, `CONDITION_NO_PARTS` without *Out of order* for F, G, P and Q),
so the tap and the edit form write the same key with the same vocabulary: a
rider who wants to say more opens the form and finds their own answer already
chosen. It carries **no default**: a default would make every
untouched edit form assert "as mapped" about a place its editor never looked at,
and turn a no-op edit into a change the intake is meant to refuse.

Two endpoints, one gesture (`App\Controller\OsmConfirmController`):

- `POST /osm/confirm` — for an OSM place we do not hold yet. See
  [osm-data-architecture.md](osm-data-architecture.md) §6: it fills the letter's
  own form from the coverage row and files it, so a one-word answer needs no
  form. "Still here" on a place we never held goes on the map at once, with no
  curator (osm-data-architecture.md §6).
- `POST /items/{id}/condition` — for a place already ours. Materialising does
  not freeze a place: a water point added as existing and potable can be shut
  off, break, or be taken out next season. Files an `improve` submission with
  the same `condition` change; a second identical report answers `409
  pending_review`, because the map is not a tally of how many riders watched the
  same tap break.

Both take the `item-confirm` CSRF token, which the map page carries in its
**signed-in-riders** block — its absence is the auth signal the drawer reads to
show "Log in to confirm" rather than a button that cannot work.

A place reported `Not there anymore` leaves the map without handing itself back
to OSM: `CatalogProvider::itemRows()` stops drawing the item while
`curatedRefs()` still claims its ref. Both halves, or the report changes nothing
(first) or is undone a second later by the reference layer (second).

### 10.5 A nameless place can still be reported

`submitImprove()` titles a submission with the item's name and the draft
requires one, but most coverage-materialised POIs have none, a drinking-water
node in OSM being nothing but tags. Callers that know a better word for the
place pass `_title_fallback` (the one-tap report passes the layer's own label);
failing that the type's own label titles it. The item is **not renamed** by it:
the title is what the queue displays and nothing else.

## 11. Curator applications — the two doors an empty map needs

Every country is empty at launch, so `/join/{cc}`
(`App\Controller\JoinCountryController`, `IS_AUTHENTICATED_FULLY`) is the one
page both signals funnel through: "I want it here" and "I'd curate it". One
route, two forms.

A country with no `region` rows offers only the demand form: there is nowhere
to anchor a submission and nothing to scope a curator to, and
`CuratorApplicationService` refuses an application for such a country whatever
the payload says.

A country that **is** onboarded offers both. Being on the Commons does not
mean every part of it is, and for the United States or France the part is the
only unit that decides anything (owner 2026-09-13: "Or region. f.e. USA we
have states at the region level"), so a rider can ask for an uncovered
state without volunteering to run it.

The posted `form` field names which branch runs. The CSRF token does not
narrow that choice: both ids are stateless (`config/packages/csrf.yaml`), so
one token satisfies either. That is sound only because both branches are
things the same signed-in rider may do on this page, so picking between them
wins nothing.

The map rail's one-line invite (`#emptyScopeInvite`,
`web/assets/map/panels.js`) links here with the country pre-filled whenever
the active scope's curated count is zero. That count is a faithful reduction
of `featureVisible()`'s curated branch (render.js): only features on
experiential layers (`l.key === 'experience'` or `l.exp`) with `f.cur` set
count; utility layers (B/C/D/E/F/G) never carry a `cur` flag and can neither
suppress nor trigger the invite, so a stray hazard report or an unverified
route upload never silently hides it. This holds independent of the rider's
own view-mode toggle, and is computed once per map load.

### 11.1 `CountryInterest` — the demand signal

Entity `App\Community\Entity\CountryInterest`, table `country_interest`:

| column | type | notes |
|---|---|---|
| `id` | bigint identity | |
| `user_id` | bigint NULL | no FK (house convention, moderation-and-contribution.md §3.1). Account deletion sets it to NULL and clears `note` and `willing_to_curate`, so the area still counts as asked for (`CommunityDeletionHook`, account-and-auth.md §6.3) |
| `country_code` | varchar(2) | ISO 3166-1 alpha-2 |
| `region_name` | varchar(120), default `''` | the area asked for; `''` is the whole country |
| `willing_to_curate` | boolean, default false | the contact list for onboarding |
| `note` | varchar(280), nullable | hardened per §11.3 |
| `created_at` / `updated_at` | timestamp | |
| `notified_at` | timestamp NULL | when the rider was told the country went live; set once |

`UNIQUE (user_id, country_code, region_name)`.
`CountryInterestService::record()` upserts: re-submitting for an area already
on file updates `willing_to_curate`/`note` and bumps `updated_at` rather than
creating a second row, so the count stays a count of people. One person asking
for two areas is two signals; asking for one area twice is one.

`region_name` is free text, hardened per §11.3 like the note. It is not a
foreign key to `region` because the whole point of the signal is somewhere the
Commons does **not** reach, so the row being asked for does not exist yet. It
is stored empty rather than null: empty means the country as a whole and is a
value the unique index can compare, where Postgres treats two nulls as
distinct and would let one person file the same country twice.

`CountryInterestService::regionCounts($cc)` aggregates the named areas of one
country, busiest first, excluding the `''` rows: those are already the country
total, and listing them as an area would count them twice.

**The support address gets an email** (`SupportMailer::notifyCountryRequest()`,
owner 2026-10-02), sent by `record()` after the flush, to the same recipients as
the contact form and bug reports ([contact-and-support.md](contact-and-support.md)
§7). It carries the country, the area or "the whole country", whether the rider
would curate, the country's running total (every `country_interest` row for that
code, this one included, as `/admin/country-requests` counts them), the rider's
display name and address (also on Reply-To), their note and a link to
`/admin/country-requests`. A failed send is logged and never reaches the rider:
their request is already committed.

The flood rule is **mail only when the request says something new**: a row that
did not exist, or a rider who now ticks "I would curate" where before they only
asked. Asking again for the same area, or changing the note, updates the row and
sends nothing. The form is signed-in only and the `country_interest` limiter
allows 10 posts per account per day, so one account can cause at most one mail
per distinct area it names, never the same one twice. No per-country throttle on
top: it would drop the second rider's request from the inbox, and the running
total in the next mail cannot say who that was.

**Telling the riders who asked (owner 2026-10-11).** Once a country is `live`,
its block on `/admin/country-requests` shows a button, "Tell the riders who
asked that Denmark is live (2)", counting riders, not requests
(`CountryInterestService::notifiable()`). Pressing it (a POST of `notify` with
the country code, CSRF token `country-requests`) runs
`CountryInterestService::notifyLive()`. A request counts when the rider still
has an account, has no `notified_at`, and was made **before** the country's
`live_at`. A request made after that asks for more inside a live country
(Ohio in the United States), which the country going live did not answer, so it
is left alone. Each rider gets **one** inbox message, kind `country_live` on
the General shelf (§7.9), channel `country_live`, however many of their rows
match. The message emails them like every inbox message, in their own
language, with the country named in that language (`join.message.country_live`).
It is a reply to their own request, like the curator receipt, so it does not
wait on the news opt-in. Its email says why it came ("because you asked us to
add this country or region", `messages.email_why_country`), not the
contribution line the other inbox mails carry, and prints no reference code. In the same transaction every matched row gets
`notified_at`, so a second press, or two at once, tells nobody twice. After
that, the table shows "Told it is live" with the date under "Last asked", and
the button is gone. Telling riders about a new area inside a live country is
not built.

Migration `Version20260913200000`; `notified_at` is `Version20261011150000`.

### 11.1a Which areas are offered: `App\World\CuratorScopes`

Both the typeahead on `/regions` and the scope picker on `/join/{cc}` offer
areas from `world_division`. Three lists are involved and the design rests on
keeping them apart:

- what the Commons has **onboarded**: `region` rows, with a curator model,
  a map and a moderation scope;
- what we hold a **boundary** for: `world_division`, which a request can be
  acted on from, because onboarding is promoting a row we already have;
- anything else, which nobody can act on automatically, and which is a
  different kind of request (owner 2026-09-13: "User can only ask via this form
  what we have. If they want something different we can't automate it").

The picker offers the middle list minus the first.

**`world_division`** (migrations `Version20260914010000`, `Version20260914020000`)
holds every division of Overture's `region` subtype for every country, onboarded
or not: 3,919 rows across 226 countries, 83 MB, from release 2026-08-19.0. It is
its own table rather than a status on `region`, because every query against
`region` means "a region the Commons runs", and a status column would make each
of them wrong until updated. Unique on `(country_code, subtype,
COALESCE(iso_code, name))`: the ISO code where there is one, because Malta has
two councils called Ir-Rabat and a name key merged them; the name only where
Overture ships no code, as it does for the uninhabited divisions.

Filled by two steps, both bounded in memory:

1. `pipeline/divisions/export_candidates.py` (`python -m divisions.export_candidates --out web/var/divisions`) writes one
   NDJSON file per country, one Feature per line, geometry simplified to 0.0005°
   (about 55 m; Belgium 1.96 MB → 150 KB). It reads each country's box first,
   without geometry, then queries one country at a time inside it, which lets
   DuckDB skip every block that cannot overlap; a query over the whole release
   with geometry in it exhausts memory. The box is built from
   the country's own divisions, not its `country` row, because 31 territories
   have divisions and no country row. Resumable: a country whose file exists is
   skipped, and each is written to a `.part` file and renamed when complete.
2. `bin/console app:divisions:import` reads those files line by line and upserts.
   It onboards nothing and deletes nothing.

**Excluded by ISO code, never by name.** `region` rows are named in English
("Bavaria", "Flanders") and the boundary data in the country's own language
("Bayern", "Vlaanderen"), so a name comparison would offer live regions again
as not yet on the Commons (a curator could apply for Bayern while Bavaria is
live). Divisions with no ISO code are left out for the same reason.

**Size is measured.** A country whose median division is under 500 km² offers
only itself:

| Country | Divisions | Median | Result |
|---|---:|---:|---|
| Slovenia | 212 municipalities | 65 km² | country only |
| Luxembourg | 12 cantons | 218 km² | country only |
| Switzerland | 26 cantons | 883 km² | offered |
| Netherlands | 12 provinces | 3,132 km² | offered |

The line reproduces by measurement the call `pipeline/divisions/config.py`
makes by hand for Slovenia and Luxembourg (owner 2026-09-14). The median, not the
mean, so one huge territory cannot make a country of small divisions look
curatable, nor one city canton the reverse. Among countries not onboarded, 33
fall under the line, North Macedonia (median 273 km²) and Montenegro (427 km²)
among them. Measured 2026-09-14 across onboarded countries, the picker offers
60 areas: the 49 United States and 11 Canadian divisions not yet onboarded.

An environment where the boundaries have not been loaded offers only countries,
which is the safe way for the list to be empty. A rider who wants an area that is
not offered is not blocked: the demand signal's area field is free text and
reaches the desk as typed.

**Both pickers work from the keyboard alone** (checked with Tab, Enter, the
arrows and Escape in a real browser, 2026-09-30):

- **`/regions`, the typeahead** (`assets/pages/regions-typeahead.js`). Its
  matches are plain links with no listbox roles, so Tab and Enter reach and
  follow them natively. Down arrow in the box moves to the first match, the
  arrows and Home/End move between matches, Up from the first match returns to
  the box, and Escape returns to the box from a match or clears the box when
  already there. A `role="status"` line, out of sight, gives a screen reader the
  count (`regions.hits_one`, `regions.hits_many`); no match shows
  `regions.hits_none` on screen and reads it out.
- **`/regions`, a country's region chip** (`assets/pages/regions-map.js`) is a
  `<button>` with `aria-expanded` and `aria-controls`; its panel follows it in
  the tab order. Escape on the chip or on a region inside the panel closes the
  panel and puts focus back on the chip. The globe is a pointer shortcut to the
  same chips and holds no tab stop of its own.
- **`/join/{cc}`, the scope picker** is the site's dropdown
  ([map-and-search.md §4.0](map-and-search.md#40-rail-drawer-corner)). The
  "Not on the Commons yet" `<optgroup>` is drawn as a labelled group, so its label
  is seen and read out with the areas under it.

### 11.2 `CuratorApplication` — the supply signal

Entity `App\Community\Entity\CuratorApplication`, table `curator_application`:

| column | type | notes |
|---|---|---|
| `id` | bigint identity | |
| `user_id` | bigint | no FK. Account deletion deletes the applicant's rows, any status (`CommunityDeletionHook`, account-and-auth.md §6.3) |
| `country_code` | varchar(2) | must already have `region` rows (`CuratorApplicationService::countryIsOnboarded()`) |
| `requested_region_id` | bigint, nullable | null = whole country; set = one division, validated to belong to `country_code` |
| `osm_username` | varchar(64), nullable | charset-checked before use (`OsmUserVerifier::isWellFormed()`) |
| `osm_verified_at` | timestamp, nullable | set only when the OSM lookup was *reachable* — null means unchecked or unreachable, never "checked and empty" |
| `osm_exists` | boolean, nullable — **tri-state** | null = never checked or OSM unreachable; true = handle found; false = checked and confirmed absent. Absence and unknown are deliberately two different values: collapsing them would let a fabricated handle render as verified on the review screen |
| `osm_changeset_count` | int, nullable | set only when `osm_exists = true` — a count is meaningless for a handle that doesn't exist |
| `about` | text | hardened per §11.3, cap 1200 chars — the only **required** form field |
| `social_url` | varchar(255), nullable | optional "where can we find you online" link. Scheme-less input gets `https://` prefixed (people paste `instagram.com/handle`); after that the scheme must be http(s) and the whole thing a `FILTER_VALIDATE_URL`-valid URL ≤ 255 chars, else `social_url_invalid`. The allow-listed scheme is the XSS boundary: the review screen renders it as a clickable `target="_blank" rel="noopener noreferrer nofollow"` link. Reviewer-only, never public |
| `status` | varchar(12), enum `CuratorApplicationStatus` | `pending` / `approved` / `declined` / `withdrawn` (`withdrawn` has no UI path yet) |
| `decided_by` / `decided_at` / `decision_note` | bigint / timestamp / text, nullable | mirrors `Submission`'s decision columns (§3.1) |
| `created_at` | timestamp | |

Partial unique index `uniq_curator_application_pending (user_id, country_code)
WHERE status = 'pending'` is the concurrency guard for "one pending
application per person per country" — `CuratorApplicationService::hasPending()`
is the friendly pre-check (a clean error before a flush); the index is the
invariant that holds under a race, since Doctrine's ORM mapping cannot express
a partial index.

**Evidence lives in the submission table, not on this row.**
`CuratorApplicationService::evidenceFor()` counts the applicant's submissions
by `user_id` + `country_code` **at review time** (`total`, `approved`
`WHERE status = 'approved'`), so the review screen always reflects current
standing — filing more submissions between applying and being reviewed changes
what the reviewer sees. Nothing is copied or snapshotted onto
`CuratorApplication` at submit. The form's `join.evidence_hint` copy
deliberately does NOT state this mechanic: telling applicants their map edits
"speak for them" reads as a contribution prerequisite, and applying needs no
prior contribution. The copy leads with "you don't need to have added anything
before applying", invites motivation and prior experience (the
`join.about_label` question), and only mentions that existing contributions
are gladly looked at.

**The sending is acknowledged, not just the deciding.** Submitting sends the
applicant a dashboard message (`UserMessageKind::CuratorApplicationReceived`,
`join.message.received`), which `MessageMailer` then delivers to their inbox
with a link back to it, as approve and decline do (owner 2026-08-14): a
volunteer has just handed over their name and their reasons, and review is a
human step with no promised time on it. Three details that are easy to get
wrong:

- It gets **its own kind**, not `CuratorMessage`: the email subject is derived
  from the kind, and "Message from a curator" is not what an automatic receipt
  is. A new kind must also be shelved in `MessageCategory::kinds()` or it
  appears on no dashboard shelf.
- The message needs an **explicit flush**. The decision paths get one free from
  their `wrapInTransaction`; here the application's own flush has already
  happened, so without it the row is persisted and never written, and the
  mailer has nothing to deliver.
- All three messages interpolate `%scope%` — the **requested region's name**
  when there is one, else the country's — resolved by
  `CuratorApplicationService::scopeLabel()`, never the raw `country_code`: a
  rider who volunteered for North Holland is told about North Holland, not
  "NL".

**The support address gets an email too** (`SupportMailer::notifyCuratorApplication()`,
owner 2026-10-02). `submit()` sends it last, once the application and the
applicant's receipt are both flushed, to the same recipients as the contact form
and bug reports ([contact-and-support.md](contact-and-support.md) §7). Subject
`[Cycling Commons] Curator application: <country>`, with the requested region
or area in front when there is one. It carries the requested scope, the
applicant's display name and address (also on Reply-To), their public profile
link or "None", the OSM handle with its check, the social link (printed, not
linked), when it arrived, the `about` text, and a link to
`/admin/curator-applications`. A failed send is logged and never reaches the
applicant. No flood rule beyond the existing ones: one pending application per
person per country, and the `curator_application` limiter (3 a day).

**The applications desk is a list that opens.** It lists **every**
application, decided ones included, newest first
(`CuratorApplicationService::recent()`), one row each carrying the name, the scope and an
**Open / Accepted / Declined** pill, with the detail behind a `<details>`
disclosure (keyboard- and screen-reader-native, survives the CSP without a
script, and opened by find-in-page). A decided row shows the record - status,
when, the note - instead of the controls, because `approve()` guards on
`Pending` and offering buttons that can only error is worse than offering none.

**Two buttons fill the note; nothing sends until a decision is pressed.** The
note is a textarea, not a single line, because the approval carries a welcome
and the rulebook link. The templates are **English literals in the template, not
catalogue keys**: a translated default resolves in the *reviewer's* locale, so a
Dutch reviewer would post Dutch to a Spanish rider and call it localisation. The
reviewer edits freely before sending, and line breaks survive - the note is
plain text where it is typed, converted only at render (`nl2br` in the email,
`white-space: pre-line` on the messages page).

**A change of areas is told to the person it happens to.** A moderator's scope
decides what they can see and act on, so a silent change means finding out by
noticing a desk has gone quiet, or that somewhere new has appeared in it with no
explanation (owner 2026-08-14). `UserAdminService::setModeratorAreas()` compares
a sorted fingerprint of the areas before and after, and on a real change sends
`UserMessageKind::ModeratorAreasChanged` — a dashboard row that `MessageMailer`
then delivers by email, so one send covers both surfaces. Re-saving the same set
(or the same set in another order) says nothing. Sent AFTER the transaction: the
notice is not part of the assignment, and a mail-layer problem must never roll
back a scope change an admin has already made.

The message names the areas in **words**, resolved at send time, and an empty
assignment reads *everywhere* rather than "nothing" — empty means global, which
is the opposite. It is **English in every catalogue**, like the curator
decision templates: internal communication with moderators has one working
language, and a translated string would resolve in the *admin's* locale at the
moment of saving, so a Dutch admin would write a Dutch word into a message an
English or Spanish moderator then reads.

**`?by=<user id>` filters both desks** - the open queue and the settled
history - so "what has this person sent, and what of theirs is still waiting"
is answerable from one link. The queue says when it is filtered and offers a
way back to everyone; a desk silently showing four items when the real queue
holds twenty-four would be worse than no filter at all.

**Every history row names the item's TYPE.** The title alone hides what a row
is about: "Schellinkhouterdijk" says nothing, while an unnamed item reads
"Water & food" and was clear for free - so the type was visible only on the
rows that did not need it. `SubmissionQueue::history()` resolves it from
`submission.letter` via `ItemType::fromLetter()`, and the template omits it
when it would merely repeat the title.

**The desk links to the person's record.** The evidence line answers *how many*
submissions they have had approved; `?by=<user id>` on `/moderate/submissions/history`
answers *which ones*, which is the question a reviewer actually has in front of
an application. Filtered on `submission.user_id` by id, never by display
name, because display names are not unique. Trash rows are suppressed under this
filter for the same reason they are suppressed under a title search: the
`trash_submission` audit is content-free by design (§6) and records no
submitter, so merging it in would put strangers' trashed rows under "see their
submissions" while somebody is deciding whether to trust that person. The link
sits in the opened body, not on the name in the summary - a link inside
`<summary>` fights the disclosure for the same click.

**A pending application replaces the form.** `/join/{cc}` reads
`pendingApplication()` on every render, not off the success flash, and shows
the state instead of the form. It renders **`join.message.received` itself** —
the same key the email carries — rather than page-specific copy saying the same
thing: two wordings for one fact is how a page and an inbox start disagreeing,
and stacked under a heading that had already said it, the screen told the rider
three times that their application had arrived. For the same reason the success
flash is suppressed while that block shows (drained either way, so it cannot
reappear later). That answers the rider who returns
tomorrow as well as the one who just pressed the button: a second pending
application is refused anyway, so handing somebody a form that cannot be sent
is a worse answer than telling them theirs is already in.

**Applicant-facing status.** The profile dashboard's
Contributions pane closes with a **Curator applications** section
(`ProfileController`, [account-and-auth.md](account-and-auth.md) dashboard
section): the user's own applications with status pills
(pending/approved/declined/withdrawn), requested scope (region label or
"whole country") and the reviewer's `decision_note`; when none exist, a door
to the regions directory. Combined with the login target-path continuity
([account-and-auth.md](account-and-auth.md) §2 — an anonymous `/join/{cc}`
visit survives the register→verify→login detour), "where did my application
go?" always has an answer: either the form was reached and the profile shows
the row, or it never was and the profile shows the door.

### 11.3 Free-text hardening — `PublicNoteFilter`

Both `CountryInterest.note` (cap `PublicNoteFilter::MAX_NOTE` = 280) and
`CuratorApplication.about` (cap `MAX_ABOUT` = 1200) pass through
`App\Community\PublicNoteFilter::clean()` before storage. Neither field is
ever rendered on a public page — reviewer-only, escaped on render.
`clean()`, in order:

1. Unicode-normalises (NFC) so composed/decomposed duplicates cannot evade
   uniqueness.
2. Strips zero-width and bidirectional-override characters — the legacy
   embedding/override block (`\x{202A}`–`\x{202E}`) and the modern isolate
   controls (`\x{2066}`–`\x{2069}`), closing the Trojan-Source spoofing class.
3. Collapses whitespace runs and trims.
4. Rejects (`InvalidNoteException`) any remaining control character.
5. Rejects links: `scheme://…`, `mailto:` only when followed by an
   `@`-payload, `tel:` only when followed by `+`/digits, bare `www.`, and bare
   `domain.tld` — narrow enough that ordinary prose like "News:local closed"
   or "word:word" survives, because the pattern requires the shape of an
   actual link, not just a colon.
6. Rejects a length overflow **after** cleaning, not before — so a note that
   was invisible characters only is correctly judged empty/too-short by what
   survives, not by its raw length.

### 11.4 Review surface — `/admin/curator-applications`

A purpose-built `#[AdminRoute]` page
(`Admin\DashboardController::curatorApplications()`,
`admin/curator_applications.html.twig`), `ROLE_ADMIN`, following the
system-configuration.md precedent rather than an EasyAdmin CRUD: the reviewer
needs a person, their track record, their OSM standing and their words side by
side for one judgement, not sortable rows.

Per pending application: display name/email, email-verified badge, account
age, the evidence counts (§11.2), the requested scope (region name or "whole
country"), the OSM line (unverified / `<n> changesets` when found / "not found
on OSM" when `osm_exists === false` — the tri-state rendered faithfully, so a
fabricated handle never shows as verified), and the `about` text (escaped).
One decision form per row: `approve` or `decline`, an optional note, CSRF
token id `curator-applications` (session-backed — [security-architecture.md](security-architecture.md)
§5.3).

### 11.5 Approve/decline lifecycle

`CuratorApplicationService::approve()`/`decline()` are the only write paths,
each gated by an `assertPending()` guard — a `\DomainException` on an
already-decided application. The same check runs twice: the service enforces
it regardless of caller, and the controller checks status before dispatching
too, so a stale second tab or a double-submit flashes
`admin.curator.already_decided` rather than reprocessing.

`approve()` is **one transaction, all or nothing**
(`EntityManagerInterface::wrapInTransaction()`):

1. `UserAdminService::grantCurator()` — adds `ROLE_CURATOR`, and writes its
   own `grant_curator` audit row. Double audit granularity is intended: the
   role grant and the application decision are two separately meaningful
   audit facts, not one collapsed into the other.
2. A `ModeratorArea` is persisted via the ORM (not raw SQL), scoped to
   `requested_region_id` when set, or to `country_code` when the request was
   for the whole country — matching `ModeratorArea`'s CHECK constraint of
   exactly one of the two (§9.1). Flushed **inside** the still-open
   transaction, not deferred to commit, so a `uniq_moderator_area` collision —
   a second approval racing this one — rolls back the role grant with it,
   rather than leaving the applicant holding `ROLE_CURATOR` with the
   application stuck `pending` forever.
3. The application flips to `approved`, stamping `decided_by`/`decided_at`/
   `decision_note`.
4. An `AdminActionLogger` row (`curator_application.approve`).
5. A `join.message.approved` system message.

`decline()` is transactional over steps 3–5 only (no role/area writes):
status flip, an `AdminActionLogger` row (`curator_application.decline`), and a
`join.message.declined` message.

Both messages go through `MessageService::sendSystem()` inside the
transaction — the house pattern also used by `ModerationService::decide()`
(§7.2) — on **channel `curator_app`**: the natural `curator_application` name
overflows `user_message.channel`'s `varchar(12)`, so the abbreviated form is
the value actually stored.

**Approval scopes rather than promotes**: a Dutch applicant's `ModeratorArea`
is the Netherlands, never global curator. Granting stays admin-only
([account-and-auth.md](account-and-auth.md) §6.1), designed to extend to
trusted moderators later, not built.

## 12. Specified, pending implementation

- **M12 account lock/ban** — separate admin-desk work; recorded, unbuilt.
- **Hazard intake UI** — `SubmissionType::Hazard` is queue-renderable but has
  no intake flow; `ModerationService` refuses to approve it until an apply path
  exists.
- **Pending route proposals on the curator map** — routes are decided on the
  detail page only (§5.1); serving them onto the map like item submissions is
  an accepted follow-up.

## Scout intake — a ride reviewed at home, one tag at a time

`/scout/review` (`MapController`), `ScoutIntakeController`,
`web/assets/map/scout-review.js`.

**FIT is the format.** Scout's own reader is vendored verbatim at
`web/assets/lib/scout-fit.js` (MIT, same owner as this project), copied between
the source file's own `===PARSER-START===` / `===PARSER-END===` markers —
markers that exist precisely because Scout's node harness extracts the same
span. Keeping it byte-identical makes a re-sync a copy rather than a merge, so
two implementations of a binary format cannot drift into disagreeing about
somebody's ride. Do not edit it here; fix it in Scout and re-copy.

What that buys over GPX is everything structured: the tag type, its sub-type
(which resupply, which surface), the moment it was dropped, Scout's own undo
rule for a double-tapped tile, and the surface stretches a start/END pair
describes. A surface tag therefore arrives carrying the OSM value the rider
chose on the device, and `SurfaceVocabulary::fromOsmValue()` turns it into the
declarable label so nobody picks the same thing twice. **FIT is the only format read**, and deliberately so: no Scout app writes GPX
(owner, 2026-08-12), so a GPX reader would be a path no real ride can take, and
`<wpt>` names carry no sub-type and no surface value. Anything that is not `.fit` is
named as such rather than attempted and failed deep inside a binary parser.

**The ride never reaches the server.** It is read in the rider's own browser
with `FileReader`, drawn from memory, and what crosses the network is a single
tag the rider has approved. There is no upload, no server-side draft, nothing to
expire and nothing to delete. That is a property of the code, not a policy:
`ScoutIntakeController` **refuses** a payload carrying `track`, `polyline`,
`records`, `coordinates`, `gpx`, `fit` and the rest with a 422, rather than
ignoring the extra field (`TRACK_KEYS`): ignoring is how a trace starts
arriving and nobody notices for a year. `ScoutIntakeTest` covers several of
those keys.

The one deliberate exception is **`segment`** (surface stretches, below): the
rider-approved excerpt of ridden line between a surface stretch's two taps —
the same line they would draw in the map wizard, coordinates only (no
timestamps), accepted only for letter A and only when the rider presses send on
that stretch's card. The stretch is road data the rider chose to publish; the
timings stay movement data and never leave the browser.

**Surface stretches are A submissions** (owner 2026-08-18). A
surface tag is a *transition*: a start type opens a stretch, END (or the next
transition, or the end of the ride) closes it. The review panel turns each
pair into its own card and its own line on the map, drawn in the **same
palette the map's surface legend uses** (`render.js` `SURFACE_STYLE` via
`scout-segments.js` `DEVICE_CLASS`) — a gravel stretch draws ochre in review
because it will draw ochre on the map once approved. Points and stretches
share ONE chronological numbering (a stretch sits at its start tap), and a
stretch wears its number on BOTH ends — a green circle where it starts, a red
one where it ends (owner, 2026-08-18) — so "4" on the map reads as "stretch 4
runs from here to here" and matches card 4 in the list. Both circles **drag,
along the ride only** (owner, same day): a tap is where the thumb reached the
bars, not always where the surface changed, so dragging an end snaps it to
the nearest track point and re-cuts the line from the ride (`sliceTrack`) —
start can never pass end, and a sent stretch locks. Deliberately the opposite
of point pins (which drag free): a stretch endpoint IS a place on the ridden
road. The card is titled
"Surface" and is fixed to A (a stretch cannot be re-filed onto a point letter,
and a surface *transition* never shows as a point card); its surface dropdown is the A form's own
vocabulary, preselected from the device's OSM value, and an explicit choice
outranks the device at intake. Each choice in it shows the line colour it draws on the map, on
the map's cream casing (the map page's own dropdown, `select-box.js`,
with a `decorate` hook for the line). Changing it recolours the
stretch on the map at once (owner 2026-09-18), through `SurfaceVocabulary::TO_TILE_CLASS` handed to the
page as `CC_SURFACE_CLASS`, so the line always shows what will be sent. Sending posts the ordinary tag wire plus
`segment` = `{a, b, line}` in `[lng, lat]` pairs, cut from the ride strictly
between the taps (`scout-segments.js` `cutTrack`, tap points win the
endpoints, at most `MAX_SEGMENT_POINTS` 3000 points) and re-validated by the
same `CatalogContributionService::decodeSegment` the map wizard uses (endpoint
drift at most `MAX_SNAP_DRIFT_M`, 1 km). A stretch closed by the next type tap ends there. A stretch
with **no END tap and no later type tap** runs to the ride's end, and that is
rarely true, so **it cannot be sent until the rider decides** (owner,
2026-09-18): its card says "No END tap", its send button is off, and "Send
the rest" skips it and says how many it skipped. The rider fixes it in one of
three ways: **Set the end on the map** (the next click on the ride sets the
end; `scout-segments.js` `endIndexFor` snaps it to the nearest ride sample
and refuses a click at or before the green start; the instruction and any
refusal show in a bar on the map with a Stop button, not in the panel; the
click opens no drawer,
because `picking.js` `claimMapClicks` holds the map), dragging the red end
circle, or **It runs to the end** (the ride end was right). Only a stretch
whose end is in doubt offers Set the end: no END tap, or a no-type tap inside
its line (owner 2026-09-18). A tapped end is trusted; its red circle still
drags along the ride. The raw OSM value (`surface=gravel`) is kept **verbatim in
the submission payload** beside the declarable label, because this data is
meant to be fit to hand back to OSM one day (owner, 2026-08-18) and the OSM
spelling is the OSM-side fact. A surface tap with no stretch is still refused
as an A point (`segment_required`), and a point letter carrying a `segment`
is refused outright. Tests: `ScoutIntakeTest` (stretch → A submission with
segment + surface, choice outranks device, refusals both ways) and
`tests/js/scout-segments.test.mjs` (cutting, endpoints, cap, no timestamps).

**It runs on the real map**, not a stripped editor map (owner, 2026-08-12): a
rider fixing a tag needs to see what is already mapped around it — the water
point twenty metres away that makes theirs a duplicate, the surface line they
are about to contradict. That judgement is the task.

**Tags are red until they are resolved.** Red is the one colour the map does not
use for a place, so a rider scanning a ride can find what still needs them; a
sent tag turns green. Scout markers draw **above every map pin** (owner,
2026-09-18): tag pins and stretch ends on top, vehicle passes just below them,
catalogue pins under both, so a mapped place never hides a tag the rider must
resolve. Dragging a tag is **free** (owner 2026-08-18): the ride is where the
rider *was*, not where the thing *is*; a castle tagged from the road stands
beside it. The rider reviewing their own ride is the
authority on where it belongs.

**One tag, one request, one decision.** No batch verb: a ride is thirty separate
judgements by the rider, and a bulk call makes partial failure unreportable
("nine of thirty went in — which nine?"). And one tag, ONE submission: the
in-flight/sent guard lives on the entry itself, not the button (owner
2026-08-18) — the server mints a fresh submission for every POST, so *Send the
rest* racing a still-in-flight single send would otherwise post a duplicate a
curator has to reject. Every tag becomes an ordinary
submission in the ordinary queue, and nothing about the moderation side changes
— *one way to moderate* binds here too.

**Provenance is `scout`**, its own `ItemSource`. It says HOW a contribution
arrived and deliberately not that anything was checked: the server never saw the
ride file and cannot verify a thing about it. A Scout tag is worth exactly one
ordinary submission, and a Scout ride-claim exactly one *I rode this*.

**The tag vocabulary is stated once.** `App\Scout\ScoutTag::LETTERS` maps each
of Scout's six tag types to the catalog letters it defaults to, best first;
`ScoutTag::offerFor()` puts those first and then the rest of `REFILE_LETTERS`
(B, D, E, G, P, Q), and the endpoint accepts exactly what `ScoutTag::allows()`
says: any refile letter for a point tag, and A only for a surface stretch. So
the panel can never present a choice the server refuses. `resupply` defaults
to water or a bike service. `other` is the exception (owner 2026-08-18):
it carries no category on the device and asks for none in review — its card is
a free-text description only, and the intake auto-files it as an **E notice**
with `hazardType: Other`, the curator's read of the text being the filing
decision. An empty description refuses to send: "Other" as a name tells the
curator nothing. A **bare surface tap** (the device's type picker closed
before the rider chose: "surface, here", no type, no stretch) gets **no card
and is never sent** (owner 2026-08-18: "if it times out just hide it"): it
cannot become an A point. It is **a grey `?` pin on the ride**, drawn above the
red pins so a tag never covers it, and counted in the panel's fact lines with
a "Show on the map" link that flies there (owner 2026-09-18). The line
counts only taps still inside an unsent stretch, drops by one as each is
used, and vanishes with the last; the "Send all" warning about stretches
with no end shrinks and vanishes the same way. The pin exists because a
timed-out picker is often a lost END: the rider tapped to close a stretch and the picker closed
first. The pin sits on the ride by its time (`trackIndexAt`), so a ride that
crosses itself still puts it on the right pass. A stretch with a grey pin
inside it says so on its card and offers **End it at the ?**; a click on the
pin opens that card, and in end-pick mode sets the end there. Counted, never silent: a rider who counts thirteen taps and sees
twelve cards deserves the difference named.

**A phone app sends a bundle, not a bare FIT** (owner 2026-09-18). The
review page opens a `.fit` from a bike computer, or a `.zip` a Scout phone app
exported: the ride plus the notes and photos taken at each tag, linked by the
tag's FIT timestamp. It is unpacked in the browser, the notes fill the name
fields and the photos sit on their cards until that card is sent. The format
is its own spec: [scout-bundle.md](scout-bundle.md).

**The review screen shows everything at once.** Rows are open, not
collapsed: a rider came to check that thirteen tags are the right thirteen
things, and hiding that behind thirteen clicks defeats the screen. Each row
carries its letter and one compact control row — the name field with a camera
and a send icon button at its right (owner 2026-08-18; the words live in the
buttons' title/aria-label, and the send icon walks send → sending → sent as a
plane, a dimmed plane, a check); **Send the rest** clears whatever is still
outstanding, in order. It reads **Send all** until the first tag has gone
(owner 2026-09-18), and is off once everything is sent.

- **A tag can be waved away** (owner 2026-08-18): a ✕ on each card removes
  it from THIS review — card, pin(s), and a stretch's line — and nothing
  else. Nothing is sent and nothing is deleted anywhere: the tag lives in the
  rider's own ride file, so opening the file again brings it back. Dismissed
  tags leave the counts and the close-confirm's "unsent" number. Cards are
  addressed by their ride-order number (`data-n`), never by list position —
  dismissals and interleaved stretch cards make positions lie, which is also
  why *Send the rest* walks the shared order.
- **Dragging a pin needs no save.** The position updates the moment the drag
  ends and travels with that tag's own Approve — there is no separate commit,
  and no state that can be left behind. Dragging is free (see above).
- **An unnamed spot is still sendable.** A blank name becomes the tag's own kind
  ("Scenery", "Surface · gravel") rather than blocking the send or writing
  "Untitled" — the type already says more than a placeholder can, and the rider
  can type over it.
- **Photos attach per tag, several per spot.** That is the point for a camera
  that writes no GPS: the tag knows where it was even when the picture does not.
  One uploader for the panel, not one per row — `media-upload.js` owns the
  licence consent gate, and consent must fail closed in a single place
  ([photo-uploads.md](photo-uploads.md)); every id not yet attributed belongs to
  the row that asked last, which is how one queue serves many spots. Each chip
  is stamped with its tag's number, because a filename says nothing about which
  of thirty places it belongs to. Ids travel as `mediaIds` — a **JSON array**,
  the shape `MediaClaimService` parses — and are claimed in the same transaction
  as the facts. The panel's queue cap is 30 (a whole ride); the per-submission
  cap is unchanged.
- **The sub-menu decides the letter and fills the fields.** Scout's second tap
  is the half that says what the rider meant, and it does not always land where
  the tag type alone would put it. **One pick, one home** (owner 2026-09-07):
  every SCENERY pick lands on exactly one letter. VIEW, NATURE and NICE ROAD
  (detail 7, a "Scenic road" on P) are P; HISTORY, CULTURE and ARCHITECT are
  Q; UNKNOWN offers P then Q. The `/scout` tag table lists all seven picks.
  Its choice lines are orange, `--clay` (`#964526`): 4.56:1 on the table's
  `--paper-deep`, so they pass WCAG AA (4.5:1). The small grey labels on the
  paper pages use `#595c4d`: 4.73:1 on `--paper-deep` and 5.53:1 on
  `--paper`.
  **A kind for every place** (owner 2026-10-07,
  [osm-data-architecture.md §5a](osm-data-architecture.md)): a P or Q tag is
  not sent without its kind (`kind_required`). VIEW is one kind, so it arrives
  as P · viewpoint, and ROAD is one kind too, so it arrives as P · road (Scenic
  road). The other picks name several kinds, and the review card
  asks the rider, who was there: a "What kind of place is it?" list with the
  pick's kinds first (`ScoutTag::DETAIL_KINDS`; NATURE offers natural feature
  first, for a beautiful stretch such as a forest or a valley, then scenic road,
  waterfall, rapids, cliff, cave entrance, rock arch, rock, boulder and peak),
  then the rest of the letter's.
  The list follows the letter when the rider re-files the tag. "Send the rest"
  skips a tag with no kind and says how many. NOTICE · POTHOLES arrives
  as E with `hazardType` already answered; CLOSURE · WEEKS as E with
  `closedFor`, which is what lets the map retire it by itself.
  `ScoutTag::DETAIL_LETTERS`, `DETAIL_FIELDS` and `DETAIL_KINDS` own the
  tables and the panel reads them from the server (`window.CC_SCOUT_KINDS`),
  so it cannot offer a letter or a kind the endpoint refuses.
  A sub-menu answer never follows a tag the rider re-filed onto another letter
  (the field would not exist there): `ScoutIntakeController` fills the fields
  only when the letter is the pick's first offer. Pinned by
  `ScoutIntakeTest::testEveryScenerySubmenuPickHasOneHomeAndItsKindsExistThere`
  and `testABroadSceneryPickNeedsTheKindTheRiderSaw`.
  The panel sends the pick as `detail` on every point tag; without it the
  server fills nothing. The submission keeps the raw pick as `scoutPick`
  (`{tag, detail}`): the Type is a reading of the pick, the pick is the fact.
  The page also carries `window.CC_SCOUT_ANSWERS` (tag
  type → pick → the filled value in the rider's language), so the card head
  reads "3 · Notice · Potholes" and an unnamed tag falls back to that name.
  Pinned by `web/tests/js/scout-review.test.cjs` and
  `ScoutReviewPageTest::testTheReviewPageNamesWhatEachSubMenuAnswerFills`.
- **`hazardType` carries Potholes, Junction / crossing and Bad corner**,
  because the device offers them, so a notice tapped on the bars is not
  flattened to "Other".
- **The panel closes, and closing ends the review** (owner 2026-08-12). The card
  covers the top-left corner of the map, which is exactly where a tag often is.
  A ✕ in its own corner — sticky, so it does not scroll away behind a long list
  — hides the card *and* clears the ride: the route line, the numbered pins and
  the overtake markers all go, and the file input is reset so the same ride can
  be opened again; nothing is left in the corner. Nothing is stranded by it:
  the tags live in the **rider's own ride file**, which we never had a copy of,
  so opening it again another day brings back everything not yet sent — and the
  confirm dialog says so, naming how many are outstanding. Reading a new ride
  clears first, so two rides can never be drawn over each other.
- **The Scout mark is a fixed small square beside the title** (owner
  2026-08-18), with no lead paragraph: the panel shows what it does, and the
  privacy promise lives on `/scout` where a first-time rider actually reads
  it.
- **The `/scout` page shows this review screen in its hero** (owner
  2026-09-18): a real screenshot, `brand-src/import-a-scout-ride.webp`,
  served as four widths (480, 960, 1440, 1900 px) from
  `assets/scout/review/` through `srcset`, in a neutral CSS browser frame
  (address bar with a lock, a thin scrollbar, no window buttons). A click
  opens it large in a native `<dialog>` (`assets/js/shot-zoom.js`).
  Under the three steps sit **four drawn devices** (`_scout_devices.html.twig`,
  inline SVG, no maker's wordmark), the released apps first and side by side:
  Garmin Edge (the real app screen, cut
  from the Connect IQ store screenshot, `assets/scout/garmin-screen.webp`),
  Android (the real app's home screen, shown whole,
  `assets/scout/android-screen.webp`), Hammerhead Karoo (the "gravel stretch
  open" screen from the Scout for Karoo manual,
  `assets/scout/karoo-screen.svg`) and iPhone (a drawn
  stand-in, `assets/scout/android-screen.svg`), each
  captioned with its status: "Available now" in green (`#256B2A`), the Karoo's
  "Join as tester" in orange (`#A34F00`), both clearing 4.5:1 on the paper.
  The Garmin, Android and Karoo drawings link where their chips do (the store
  pages and the Karoo manual); on the homepage, where the badge under each
  drawing carries the link, the drawing's link stays out of the tab order. The
  one not out yet (iPhone) is greyed; its caption keeps full contrast.
  Android links the Google Play listing in the page's language
  (`play.google.com/store/apps/details?id=org.cyclingcommons.scout&hl=<locale>`,
  `partials/_scout_links.html.twig`). The hero's platform chips list the same
  four in the same order: the Garmin and Google Play badges next to each
  other, then the Karoo and iPhone chips. The Karoo app is a
  beta for testers (owner 2026-10-12): its chip reads "Join as tester" and
  links the Scout for Karoo manual on the wiki (`wiki/scout-karoo.md`,
  `partials/_scout_links.html.twig`), never GitHub directly: the manual holds
  the Companion install links (stable and beta), which always reach the
  newest release. The chip is filled like the primary button (`--trail`
  background, ink text).
  Brand marks follow each owner's rules
  (owner 2026-09-18): Garmin's own "Available on the Connect IQ Store" badge
  (unaltered, `LicenseRef-Garmin-Connect-IQ-Badge`) replaces the Garmin chip
  and links the live store page in the page's language (`en-US`,
  `fr-FR`, `nl-NL`, `de-DE` or `es-ES`); Google's own "Get it on Google
  Play" badge (unaltered, in the page's language with English as the
  fallback, `assets/scout/google-play-badge-<locale>.png`,
  `LicenseRef-Google-Play-Badge`, credited on `/credits` with Google's
  trademark line) replaces the Android chip. A released app shows only its
  store badge, never an orange chip: the orange fill is for the Karoo beta
  alone. Hammerhead and Apple marks need their owners' permission, so those
  chips stay text. A store badge appears only once the app is live in that
  store. The homepage keeps two, small and
  decorative. A "Get it at:" label sits over the chips, and under them an
  "Add a Scout ride" button opens `/scout/review`. The map's Scout tool shows
  the same label and link to everyone, with no locked state or login text: a
  guest passes through login and comes back to the review.
  A section after the tag table says the radar also feeds per-road traffic
  summaries from the same review ([traffic-measurements.md](traffic-measurements.md)).
  Under its text a drawing (`partials/_scout_traffic_figure.html.twig`) reads
  as one road from left to right: the radar cone behind the rider with the
  cars in it, one road piece with its length and a tally of passes, and a
  few roads in the map's quiet, moderate and busy colours. The drawing has
  no words and is hidden from screen readers; three captions under it carry
  the meaning. The last says the bands hold per time of day, on workdays and
  at weekends, and shows the band key.
- **The category dropdown is opaque.** A translucent control would mix with the
  system white behind the native popup, so both the closed control and its
  `option`s state their own colours.

**The cars that passed you land on the map** (owner 2026-08-12), in the
review's traffic step ([traffic-measurements.md](traffic-measurements.md) §3.1),
which shows the cars and the matched road pieces while the tag step shows only
the tags. "15 vehicles
passed you on this ride" was true and impossible to act on; a radar reading only
means something as a place — this corner, that bridge. Every counted pass is a
small car marker at its own coordinates, carrying **ground speed** (the closing
speed plus the rider's own), because that is what the car was doing rather than
the difference between it and the rider.

- No tooltip. Closing speed and nearest range are the radar's working, not the
  fact a rider wants off a map — and hover does not exist on the bike computer
  the reading came from.
- A pass with no usable speed shows **`?`** rather than disappearing: it still
  happened, at a place the rider can point at. The unit goes with the number —
  "? km/h" reads like a measurement that failed to render, and this one was
  never taken.
- Passes with no GPS fix cannot be placed and are **counted in the panel**, so a
  rider who sees nine cars under a line reading fifteen is told why.
- Speed follows the rider's **distance** preference
  ([account-and-auth.md](account-and-auth.md) §9); there is deliberately no
  separate speed setting.
- What the rider may send from it, and how it is stored, is
  [traffic-measurements.md](traffic-measurements.md).

**Curator-facing naming follows the rider's own choice** (owner 2026-08-12). The desk
is pseudonymous by default — a decision should turn on the contribution, not on
who sent it — but `public_profile` is an explicit opt-in that already puts a
name on the contributors wall and on `/riders/{uuid}`, so hiding it from the one
person who has to read the work was inconsistent rather than protective. A
private account still shows `rider#<pseudonym>`, which is where the protection
matters. Public change history is unchanged.

One class decides it for every desk (`App\Moderation\DeskRider`), and one
partial writes it (`templates/moderate/_rider_name.html.twig`): a public name is
a link to `/riders/{uuid}` in the desks' link style (`.desk-rider`, clay,
underlined, in `assets/styles/page/moderate/_card_styles.css`); a pseudonym is plain text. A
name inside a translated sentence ("by %who%") goes through
`moderate/_rider_in_text.html.twig`, which splits the sentence at a marker so the
name can still be a link and the rest stays escaped. Where it applies (owner
decision 2026-09-15):

- **Riders** (`DeskRider::of()`, `ofUser()`): the submitter on a submissions
  queue card (`SubmissionQueue` `who` + `whoUuid`) and on a History card; the
  submitter on the map drawer's pending card for curators ("Submitted by",
  `deskRiderHtml()` in `util.js`, the same markup); the proposer on the Routes
  desk's queue card and review page and the rider on a route correction card
  (route-domain.md §5); the submitter and reviewer on the translations desk's
  history and detail pages; the author of reported content on a content report
  (and in its "tell the author" line).
- **Fellow curators** (`DeskRider::colleague()`, `colleagueUser()`): curators
  are named to each other on the desks (the rulebook says a curator's name is on
  their decisions), so the display name shows whatever the profile setting, and
  links to the profile only when it is public. This covers "by" on a History
  card (decisions and Trash entries), the author and the direct-message
  recipient in the curator room, who decided a content report, and the deciding
  curator on the takedown desk's handling record (owner 2026-09-16, option 1).
  A curator is told: the public-profile switch in their settings carries a line
  saying other curators see their display name on the desks whatever it says,
  and that their public profile on the site follows the switch like every
  rider's (`settings.toggle_public_curator`, shown only with ROLE_CURATOR).

Not rider identities, and left as they are: the contact inbox's sender name
(free text typed into the form) and account number; a copyright claimant's name
(free text); the bug desk (a reporter is "answerable" or "anonymous", never
named); the photo-withheld list's reporter (a salted hash); and the admin pages
that name accounts with their email for administration (moderator areas
overview, country requests, dashboard, escalated photos and submissions, user
pages). Curator applications already link the applicant's profile.

**A curator can open a pending item in the wizard.** `/improve?item=` binds only
publicly-served states for everyone else (and the submitter's own, §3.3b), so
the pending drawer's "Edit this item" link resolves for a curator. A curator is
already reading that submission on the desk, so nothing is exposed that they
cannot see, and a typo need not go back to the rider as a needs-info.

### A curator's confirmation verifies the item (owner 2026-08-12)

Repetition by strangers is the only real check this project has (a photo can be
generated, a place invented), which is why §10.1 counts independent riders. It
is the wrong instrument for a castle. Some entries a curator settles by looking
(a listed monument, a station, a fountain in a town square), and making them
wait for riders to pass by is ceremony rather than verification. So a curator's
own confirmation moves the item from `unverified` to `verified` in one press,
recorded in the item's change history as an act of theirs rather than happening
quietly (§10.1, "Two ways to Verified").

**Not a new moderation mechanic**, deliberately: it is the same confirm control
every rider uses, weighted by who pressed it. Nothing queues, nothing is
approved, and a curator who is wrong is corrected like anything else. Three
guards, each of which would otherwise be a quiet way to launder a claim:

- a `form`-sourced answer never verifies, even from a curator — a submitter is
  not a witness to their own submission;
- a **warning** never verifies (`not_potable` says the water is bad, not that the
  entry is good);
- an already-verified item is not re-promoted, so the history carries one row.

### Confirming covers votable places, and reaches OSM places (owner 2026-08-12)

**A place a rider can stand in front of can be confirmed**, not only utilities.
A viewpoint gets built out, a monument fenced off, a gîte closed, and the rider
standing there is the only person who knows. So `ScenicViews`, `HistoryCulture`,
`WhereToSleep` and `Climbs` offer the `Exists` stance and are **both votable and
confirmable** (§10.1): voting ranks a region's best, confirming says the place
is there and right, and a letter can want both. `CC_CONFIRMABLE` in
`community.js` mirrors `ItemType::isConfirmable()`.

**An OSM place can be confirmed too, through the door that already exists.**
Confirmation is keyed on an item, and an OSM pool point is not one, so the
drawer offers *Confirm it's here* (`d_confirm_here`), which is the same bridge the surface tiles use: the improve wizard,
prefilled, opening on the details because agreeing includes agreeing with where
it is. Submitting mints our item carrying the OSM ref, and from then on the
ordinary one-tap panel applies. No second confirmation store keyed on a ref, and
no new moderation mechanic.

### A moved pin is a change

A move travels as `Item::LOCATION_FIELD` ('location'), a pseudo-field like
`name`: it is not an attribute, because the position lives in `geom`, but an
edit has to be able to carry it. It appears in the desk diff as a coordinate
pair, is applied by `ModerationService::applyEdit` on approve, and lands in the
item's change history like any other field. The submission itself is filed **at
the proposed point**, not the current one — the desk pins submissions on a map,
and a curator judging a move has to see where it is being moved TO.

Moving nothing is nothing: an edit whose pin has not moved, with no other
change, is refused (§1.2).

**And it is DRAWN, not printed.** "52.62142, 5.13569 → 52.62117, 5.13448" tells
a curator that something moved and nothing about whether it moved to the right
place (owner 2026-08-12), so `location` joins the shape fields: it leaves the
textual diff entirely and feeds the same before/after switch a redrawn climb
uses. Two rings on the map — dashed grey for where it was, violet for where it
is proposed — with the map framed on the pair, because a curator flipping
between two off-screen points learns nothing. A ring rather than a pin so the
item's own marker stays visible underneath: the comparison is the question.

**The desk's confirmation gates** (owner 2026-08-12). Trash asks for no typed
word and no tick box, on either desk (§5.2): opening the panel and pressing
Trash inside it are already two deliberate acts, and a word typed fifty times
is a reflex rather than a check. What protects the row is a valid CSRF token, a
POST, and the curator role. Escalation keeps its tick box, because it alerts an
administrator and cannot be undone by anyone. Both panels carry a Cancel,
because a panel that says "nothing can delete it afterwards" is not one to feel
trapped in.

### What a Scout ride carries, and where each part goes

| From the ride | What happens |
|---|---|
| **A surface tap on its own** | Never an A point: a point would mint Point geometry, which `CatalogProvider::surfaceSegments()` skips by design. The endpoint refuses it (`segment_required`); a bare tap is the grey `?` pin above. |
| **Start/END stretch pairing** | Paired by the vendored parser (`buildSurfaceSegments`) and sent as an A submission with its `segment` (surface stretches, above). |
| **Overtake counts** | Shown to the rider in the review's second step, and sent only when the rider sends a traffic summary: per road piece, distance, passes and car speeds with a coarse time key, never the ride. Stored encrypted, shown to curators only once disclosure rules pass ([traffic-measurements.md](traffic-measurements.md)). |
| **Tags with no GPS fix** | Counted and named in the panel, never dropped silently. |
| **An unterminated stretch** | The parser closes it at the ride's end and flags it; the card says "No END tap" and it is not sent until the rider decides (above). |
| **A stray END with no start** | Ignored by the parser, as on the device. |
| **The observation date** | Sent as `observedAt` and kept as a date in the submission's raw payload, which the moderator reads; not a first-class attribute. Kept only when it is a date the rider can have been there (`ClosureExpiryService::observedDate()`): an ISO date that is a real calendar day, at most `OBSERVED_MAX_AGE_DAYS` (366) before the upload and at most `OBSERVED_FUTURE_SKEW_HOURS` (24) after it. A device with no clock fix reports the FIT epoch, 1989-12-31; that date, one in a year to come, or a day like 2026-02-30 is dropped and the tag still goes, with the upload as its date. A closure's clock reads a stored date the same way, never later than the row's creation, so a bad payload falls back to the upload and never stops the sweep. |

Everything else (NOTICE, CLOSURE, SCENERY, RESUPPLY, OTHER, with or without a
sub-menu value) goes through the ordinary intake, with the sub-menu deciding
the letter offered first and filling the fields it answers.

**Open:** making the observation date a first-class attribute is a registry
change of its own. Approving every tag by hand is the right default for a
stranger and the wrong one for a rider with two hundred approved submissions
behind them; contributor standing is not built.

## 13. The curator room, the in-desk board

Owner decisions 2026-08-26 (the room) and 2026-09-19 (pictures, the
submission search).

### 13.1 Why it exists

The rulebook (§5) tells curators to ask before acting, and forbids taking
pending content anywhere outside the moderation desk. Both sentences need a
place to point at. An external chat link (an environment variable naming a
Signal/Matrix/Discord room) was considered and **rejected by the owner** on
2026-08-26, for exactly the reason the rulebook gives: a chat app is outside
the desk, and unapproved material would be pasted into it as screenshots.
Do not re-propose it.

The room is that place: an in-desk board at `/moderate/room`, readable and
writable by curators only, sharing the desk's session, its 2FA gate and its
CSP. Nothing leaves the application.

### 13.2 What it is not

Named here so the next reader does not build them by accident: no push, no
email, no threads, no replies-to-a-reply, no reactions, no presence, no typing
indicators. The desk already has a notification channel for riders (§7), and
the room deliberately does not reuse it for curators. A room that emails is a
room people answer from their phone, and the rulebook's whole point is that
this conversation stays at the desk.

Pictures and JavaScript are allowed (owner 2026-09-19): **pictures** (§13.3,
`curator_post_image`: a curator asking about a sign or a gate needs to show it,
and a picture kept in the database and served to curators only has not left
the desk) and **JavaScript** (§13.9: the composer's submission search and its
uploader are scripts, over a plain form that still works without them).

### 13.3 Model: a board, not an inbox

The room does **not** reuse `user_message` (§7). That table is a per-recipient
inbox row, `user_id` plus `read_at`, one row per person. A post addressed to
every curator would be one row per curator, a pinned post would have to be
edited in each copy, and the room's counts would collide with the inbox's
unread bulb. The room stores one row per post instead.

`curator_post`:

| column | type | meaning |
| --- | --- | --- |
| `id` | bigint | |
| `author_id` | bigint, null | who wrote it. `ON DELETE SET NULL`, so the room's record of a decision survives the author's account and renders as a former curator. |
| `category` | varchar(32), null | a `CuratorRoomCategory` value, or `null` for the root. |
| `recipient_id` | bigint, null | `null` means addressed to every curator. Non-null makes it a direct message. `ON DELETE CASCADE`: a direct message to a deleted account has no second reader. |
| `pin` | varchar(8) | `none`, `category` or `room`. See §13.5. |
| `title` | varchar(120) | one line, 1 to 120 characters, the card's heading (owner 2026-09-19). A caller that gives none gets the body's first line; the composer requires one. |
| `body` | text | trimmed, 1 to 2000 characters, the same bound `MessageService` applies to a curator note. |
| `about_submission_id` | bigint, null | optional link to the queue card the post is about. `ON DELETE SET NULL`. |
| `created_at` | timestamptz | |
| `edited_at` | timestamptz, null | set when the author rewrites the body. |

Indexes: `(pin, created_at DESC)` for the board read, `(recipient_id,
created_at DESC)` for the Direct view and the badge.

`curator_post_read` (migration `Version20260930200000`): `user_id` and
`post_id` (together the primary key, both `ON DELETE CASCADE`), `read_at`. One
row per curator per post they have opened (§13.7); loading the board marks
nothing.

`curator_post_image`: a picture on a post, kept **in the
database** and served to curators only, the way a bug report's screenshot is
(contact-and-support.md §6). The web host holds the upload's raw bytes as
`pending` and queues `CheckPicture`; the worker scans them and draws them
again (`ScreenshotStore::render()`, WebP at most 2000 px on the long side and
`CuratorPostImage::MAX_BYTES`, 3 MB), and only that drawing, `ready`, is ever
served. A pending picture shows on the board as "Picture being checked", a
refused one as "Picture not kept" with the reason.

| column | type | meaning |
| --- | --- | --- |
| `id` | bigint | |
| `post_id` | bigint, null | the post. `ON DELETE CASCADE`. NULL while the picture is uploaded and not yet posted. |
| `uploader_id` | bigint, null | who uploaded it; only they may attach it to a post. `ON DELETE SET NULL`. |
| `position` | smallint | order on the post, at most `CuratorPost::MAX_IMAGES` (4). |
| `mime_type`, `bytes`, `byte_size`, `width`, `height`, `created_at` | | as `bug_screenshot`. |
| `state`, `refusal` | varchar | `pending`, `ready` or `refused`, and the refusal's translation key; as `bug_screenshot` (contact-and-support.md §6). |

A picture uploads **before** its post exists, so the composer can show the
bytes' own progress; the post claims it by id. A picture uploaded and never
posted is swept by `app:media:gc` after a day
(`CuratorRoom::collectUnclaimedImages()`). Without the script, the composer's
file input posts with the form and the files are held at post time and
checked on the worker; both paths end in the same rows.

`about_submission_id` is checked against `submission` before the write: the
column is a foreign key, and an id nobody typed correctly must come back as a
sentence, not as a 500. A submission under legal hold answers as unknown
(photo-uploads.md §6d); a post that already links one keeps the link through
an edit, and shows it without its title.

### 13.4 Categories, a fixed list in code

`App\Messaging\CuratorRoomCategory`, a backed enum with translated labels, in
the shape of `MessageCategory` (§7.9). Curators do not create categories: a
group this size does not need an admin screen, a merge story or an
empty-category rule.

| value | label key | for |
| --- | --- | --- |
| `general` | `room.cat.general` | anything that does not fit below |
| `ask` | `room.cat.ask` | asking before acting, the rulebook's own case |
| `escalations` | `room.cat.escalations` | hard cases and their aftermath, including the rulebook's line about what sits with you afterwards |
| `rules` | `room.cat.rules` | how the rules are read, and where they are unclear |
| `tools` | `room.cat.tools` | the desk misbehaving, which is a bug to report and not a rule to bend |

Two views are **not** categories and have no stored value: **All** (every post
the reader may see) and **Direct** (posts where the reader is sender or
recipient). A post whose `category` is `null` belongs to the root: it appears
in All, and when pinned to the room it appears at the top of every category.

### 13.5 Pinning

`pin` has three values:

- `none`: an ordinary post, ordered by `created_at DESC`.
- `category`: pinned to the top of its own category view only.
- `room`: pinned to the top of every view, category views included.

A post can be pinned as it is written (the composer's Pin field) or later.
Pinning is the author's, or an administrator's, from the post's edit page;
the board itself carries no pin control (owner 2026-09-19). A group trusted
to destroy a contribution is trusted to pin a note about it, but the person
who wrote the note decides how far it reaches. A direct
message cannot be pinned: the form refuses it, and the server refuses it again.

### 13.6 Visibility

Three rules, enforced in the query and again before any write:

1. Every curator sees every post whose `recipient_id` is null.
2. A post with a `recipient_id` is visible to its author and its recipient, and
   to nobody else, administrators included. It is a private note between two
   curators, and the room does not pretend otherwise.
3. `ROLE_USER` gets 403, anonymous gets the login redirect. The controller
   carries `#[IsGranted('ROLE_CURATOR')]` like the rest of `ModerateController`.

**The room is not region-scoped, and that is a decision, not an oversight.**
Every other moderation query filters by `ModerationScope` (§9), and the
region-scoping rule is that each new region query filters or says why it does
not. The room does not filter, because the rulebook's "if an item is out of
reach, ask the room" only works if the room reaches past the asker's area. A
room per area would silence exactly the question it exists to answer.
`curator_post` therefore holds no region column at all, so there is nothing a
later query could accidentally filter on.

**The submission search is scoped.** It is not a post: it lists
queue cards, their titles and statuses, so it follows the queue's rule and
narrows by the reader's `ModerationScope` (§9.2), and it never lists a card
under legal hold. The room still reaches past the asker's area: a card out of
reach is linked by typing its number, and the post carrying it is read by
every curator.

### 13.7 The badge

The Room tab on the moderation bar carries the count of posts the reader has
not **opened** (2026-09-30): no `curator_post_read` row for them, excluding the
reader's own posts, and excluding directed posts not addressed to them. It
counts among the posts the board's All view lists (every room pin, then the
newest `CuratorRoom::PER_PAGE` others), so every post it holds is one the
curator can open and take off it. A curator made a curator after the switch
starts with those posts unread.

Loading the room, any view of it, marks nothing. A post is read when the
curator opens it:
- **on the board**: an unread post carries the unseen bar (§5.2f), with "Not
  opened yet" in its heading for a screen reader, and its body, pictures and
  submission link sit closed in a `<details class="rm-open">` ("Open post").
  Opening it makes `assets/js/open-to-read.js` post once to
  `POST /moderate/room/{id}/read` (§13.8), then unwrap the post, take its bar
  off and lower the Room tab by one.
  A link to `/moderate/room#post-<id>` opens that post on arrival.
- **through its submission link**: the link carries `post=<id>`
  (`/moderate/submissions?q=%23k7m2x9qa&post=<id>`, or History), and arriving there
  marks that post read (`App\EventSubscriber\OpenedByLinkSubscriber`), only
  when the curator may see it.
Each post opened lowers the count by exactly one; opening it again, or opening
your own post, changes nothing. The dashboard's Room tile (§5.0) shows the
same count and marks nothing, even though it lists the newest posts.

### 13.8 Routes

All on `ModerateRoomController`, locale-prefixed and `ROLE_CURATOR` like the
other desks.

| method | path | name | does |
| --- | --- | --- | --- |
| GET | `/moderate/room` | `moderate_room` | the board. `?c=<category>` filters, `?c=direct` shows the reader's direct messages. An unknown `c` falls back to All rather than 404ing. |
| POST | `/moderate/room/post` | `moderate_room_post` | write a post: body, category, optional recipient, optional submission id. CSRF-protected. |
| POST | `/moderate/room/pin` | `moderate_room_pin` | set a post's `pin`. CSRF-protected. |
| POST | `/moderate/room/{id}/read` | `moderate_room_read` | the curator opened this post (§13.7). JSON `{read, unread}`: whether it came off the count, and the count now. 404 for a post that is gone or a direct post between two others; 403 for a bad token (`moderate-room-read`). |
| GET | `/moderate/room/{id}/edit` | `moderate_room_edit` | the composer again, prefilled, for **your own** post, or any post as `ROLE_ADMIN`; 404 for anyone else's. |
| POST | `/moderate/room/{id}/edit` | `moderate_room_edit_save` | save every field: body, category, recipient, submission, pin, pictures added or removed (`drop[]`). Stamps `edited_at` only when something differs. CSRF-protected. |
| POST | `/moderate/room/delete` | `moderate_room_delete` | delete **your own** post, or any as `ROLE_ADMIN`; the form lives on the edit page. A hard delete with no tombstone: this is a staffroom note, not a moderation record, and §8's record-keeping principle covers decisions, not conversation. |
| GET | `/moderate/room/image/{id}` | `moderate_room_image` | one picture, from the database, `private, no-store`, inline. §13.6 applies: a picture on a direct post answers 404 to anyone but its two people; an unposted picture answers only its uploader. |
| POST | `/moderate/room/upload` | `moderate_room_upload` | one picture from the composer's uploader, JSON `{id, width, height, bytes, url}` (201) or `{error}` (422). CSRF-protected (`moderate-room-upload`). |
| POST | `/moderate/room/upload/{id}/remove` | `moderate_room_upload_remove` | take back a picture uploaded and not yet posted. |
| GET | `/moderate/room/submissions?q=` | `moderate_room_submissions` | the composer's search: up to 8 submissions whose id, title or region matches, pending first, as JSON `{id, title, type, status, region, country}`. Scoped like the queue, never a held card (§13.6). |

Every form POST redirects back to the room with the active category preserved,
matching `ModerateController`'s existing redirect discipline.

### 13.9 Surface

`templates/moderate/room.html.twig`, inside the account shell with
`active = 'moderate_room'`. `_shell_chrome.html.twig` lists `moderate_room` in
its `in_moderation` list and draws a Room tab carrying the §13.7 badge.

Category chips across the top, pinned posts in their own block, then the list
newest first, then the composer. **Plain forms first**, so the strict CSP has
nothing to allow and a curator whose script tag never loaded can still ask
their question; `assets/js/room.js` (a file, never inline) adds two things on
top (owner 2026-09-19):

- **About submission is a search**, not a number box. Type a number, the start
  of a code (`#k7m`), a word of the title or a region name; the list under the
  box shows `#code · title · region · type · status`, arrows and Enter pick, the pick shows as a chip
  with an ×. The picked id travels in a hidden `about`; without the script, a
  number typed into the same box (`about_q`, `123` or `SUB-123`) is read as
  the id. Owner: "linking a number by hand will go wrong".
- **Pictures are a drop zone** with real progress: each file uploads the
  moment it is chosen, dropped, or pasted into the post, its bar showing the
  bytes on the wire and then "Checking…" while the server draws it again;
  a finished upload shows its size, a refused one its reason, and × takes it
  back. At most four. The ids travel in a hidden `images`. Without the script
  the plain file input posts with the form.

The board only lists (owner 2026-09-19): a **New post** button at the right
of the filter chips opens the composer on its own page, `/moderate/room/new`
(`moderate_room_new`, `room_new.html.twig`); a refused post returns there
with its words. The composer is one partial, `_room_form.html.twig`, used by
that page for a new post and by `room_edit.html.twig` for an existing one;
the pin's labels say "in its category" and "in every view", because there
is one room and "to the room" named nothing; the card is
`_room_post.html.twig`; the styles both pages share are
`_room_styles.html.twig` (owner 2026-09-19: form, list and detail kept
apart). Every field a post has is on the form, pin included, so nothing set
at posting is out of reach afterwards. A card shows **Posted <date>** always
and **Edited <date>** only once something changed, then a small pencil for
whoever may change it: the author, or an administrator. **Every change
happens on the edit page**: words, category, recipient, submission, pin,
pictures, and deleting the post, which sits below the form, says what it
deletes, and asks first. The board carries no control that changes or
destroys anything.

A post shows its pictures as thumbnails; a click opens a lightbox (one
picture large, prev/next and arrow keys when the post has more, Esc or the
backdrop closes, focus returns to the thumbnail); without the script each
thumbnail is a plain link to the picture. The search's number match is a
prefix: "11" lists 11, 118 and 1103, the exact id first. The post shows
`about_submission_id` reading `#code · title`, as a link to the desk that
lists the card, searched by `#code` (`CuratorRoom` `about_desk`): the open
queue while it is pending or needs info, History once approved or rejected.
A held, withdrawn or removed submission is on no desk, so its label is plain
text. The reader's own scope still decides whether that card shows, so a link
to an item outside their area finds nothing at the target, as §9.3 requires. A post
refused for its picture or its submission number comes back with its words
still in the box.

### 13.10 The rulebook's link

`templates/moderate/rulebook.html.twig` links the room with
`path('moderate_room')` as a screen-only anchor (`.rb-screen`), with a plain
`span.rb-print` twin for print: a printed or saved copy carries no link
annotations (§5.2, "A printed copy carries no links").

## 14. Contributors and curators, the public explainer (owner 2026-09-08)

One page, two halves: `/contributors-and-curators` (`LocalizedPath::ROLES`,
`PageController::roles()`, `pages/roles.html.twig`, slug localised in all
five, on the sitemap and the public cache list). Owner: "a specific page
about what a contributor/moderator does"; option 1 chosen over two pages,
because riders rarely read both and one page cannot drift from itself. The
left half is the contributor (any rider with an account: adds, fixes,
confirms; a curator checks the edit before it goes on the map, owner 2026-09-08: "it shows on the map at once is not true, there is moderation"), the right half the curator
(a rider accepted for a region or a country, "the person who brings that
place to life"). The curator's list is what a curator can do, never must
(owner: "things a curator can do, not what they must do"; the line above it
says so: "as much or as little as suits you, none of it is a duty"), and it
leads with the living work and ends with the checking (owner: "now it is all
policing"): finds open data to
import there, knows the place and fills its gaps, makes the Commons known
locally (clubs, shops, tourist offices), welcomes new contributors; then
checks, confirms or declines with a note, and adds or fixes directly with
no wait for a check. The two buttons are the site's `.btn.btn-p`, orange
with ink text (owner: "orange buttons have black text unless they are in
the header"). One worked example
under both, with local names and a local place in each language (owner:
"depending on languages use local names"; Bath and England in English, Hoorn
and Noord-Holland in Dutch, Annecy in French, Freiburg in German, Girona in
Spanish), and
the line that every curator is also a contributor. Two roles only; "curator"
is the public word for what the code calls the moderator role. Linked from
the curator application's lede and from Get involved. The application's
story field asks for hints, not credentials (owner: "sounds too much like it
is needed"): where you ride, what you know about the place, what you have
mapped before. Pinned by `RolesPageTest`.

The application page (`/join/{cc}`) takes the site's full width with a 760px
reading column from the left; its intro is two columns, the words left and one
outlined `.btn.btn-g` to the roles page on the right. Get involved (`/join`)
carries no rider how-to: that story lives on the roles page, and Get involved
is "about all things needed beyond curators and contributors", opening on the
skills the project needs; its closing block is left-aligned like the rest. On `/regions` the curator link on each
country row is an icon (a person with a plus), quiet grey, orange on hover,
named by title and aria-label.

## 15. Open questions

- **Rejected route proposals on account deletion:** they stay (§8). Deleting
  them means deleting catalog rows whose `source_ref` provenance assumed
  permanence and orphaning their `route_change_history` rows; that needs an
  M9-style content-free snapshot or a tombstone first.
- **Never-answered `needs_info` rows** wait for ever while the account exists
  (auto-reject after N months?).
- **GDPR story for free-text bodies on no-FK user rows** (correction bodies
  specifically): anonymised-by-decoupling is the deliberate default (§3.1, §8),
  but whether authored *text* should join a deletion hook is unconfirmed.
