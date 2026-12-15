// SPDX-License-Identifier: AGPL-3.0-only
/* Uncurated OSM coverage from PMTiles (docs/specs/coverage-provider.md §4–§6).
   Gated on COVERAGE_ON: a coverage entry in CC_TILES plus a loaded pmtiles lib.
   Absent either, every export is a no-op. */
import { map, flyToPin } from './map-init.js';
import { showTip, hideTip } from './sheet.js';
import { layerByKey, active, mode, LETTER_KEY, KEY_LETTER } from './catalog.js';
import { liftScopeForHit } from './scope-ui.js';
import { mintKindIcons, miniIcon, iconMinZoom, SERVICE_GLYPH, serviceIconId, coverageIconId, kindImageId, covIconSizes, SIZE_ZOOMS, DISC_SIZES, DROP_SIZES, witnessCutoff, KIND_ICONS, PLACE_LETTER, PLACE_KIND_LABELS, kindOfLabel } from './icons.js';
import { updateCounts, applyStaysAccessFilter, liftInfoLayersAboveRoutes, bikeFriendlyOn, activeAccess, ALL_ACCESS } from './render.js';
import { stayCoverageShown } from './filters.js';
import { openDrawer, renderDrawerBody, osmDrawer, waterDrawer, revealPinAt, planPlace } from './drawer.js';
import { offerToRide } from './util.js';
import { isPicking } from './picking.js';
import { osmLayers } from './osm-pools.js';
import { viewDirection, OSM_REF, bikeAccess, ferryFacts, tileTypeLabel, coverageSourceLayers, cyclistLabels, stationParking } from './osm-tags.js';
import { familyConfigured, mountInView, sourceIdFor, ccOfSourceLayer, NO_VALIDATE } from './tile-sources.js';

// Coverage tiles (docs/specs/coverage-provider.md §6). [rail key, lowercase letter]
// must stay in step with catalog.js LETTER_KEY (covKeysTest.cjs).
export const COVERAGE_KEYS=[['water','b'],['toilets','c'],['services','d'],['transit','f'],['shelter','g'],['stays','o'],['scenic','p'],['history','q']];
// Per-country source-layers (docs/specs/coverage-provider.md §4): `<letter>_<cc>`, unstamped in `zz`.
export const COVERAGE_CCS = (Array.isArray(window.CC_COVERAGE_COUNTRIES) && window.CC_COVERAGE_COUNTRIES.length)
  ? window.CC_COVERAGE_COUNTRIES.map(c=>c.toLowerCase()).concat(['zz'])
  : [null];   // [null] = single unsplit '<letter>' layer (tiles predate the per-country split)
export const COVERAGE_ON = familyConfigured('coverage', 'points') && typeof pmtiles!=='undefined';
/* The archive floor: build_pmtiles --minimum-zoom 6 (pipeline/coverage/tiles.py). */
export const COVERAGE_MIN_ZOOM = 6;
/* Below iconMinZoom() (icons.js) a category is its haze; our own pins show at
   every zoom. Each haze holds until its own icons start and fades under them
   over HEAT_FADE, so the map is never empty. */
const HEAT_FADE=0.75;
/* The haze's opacity where a category's icons start: still there, so the map is never empty, but thin. */
const HEAT_AT_ICONS=0.15;
export const COV_SRC={
  services:'OpenStreetMap (shop=bicycle / amenity=bicycle_repair_station / compressed_air)',
  scenic:'OpenStreetMap (tourism=viewpoint / waterway=waterfall, rapids / natural=cliff, cave_entrance, arch, rock, stone)',
  history:'OpenStreetMap (historic=castle/fort/ruins/monument/memorial/…)',
  stays:'OpenStreetMap (tourism=camp_site/hostel/guest_house/chalet/hotel/…)',
  shelter:'OpenStreetMap (shelter_type=picnic/weather/field/…)',
  transit:'OpenStreetMap (railway=station / railway=halt / amenity=ferry_terminal / route=ferry)',
  toilets:'OpenStreetMap (amenity=toilets)'
};
// Curated-ref dedupe (docs/specs/coverage-provider.md §6).
export const covDedupeFilter=()=>['!',['in',['get','ref'],['literal', Array.from(window.CC_CURATED_REFS||[])]]];
/* Coverage scope filter (docs/specs/map-and-search.md §4.5): inverse of the
   leak-safe rule for served data — a prop-less feature RENDERS (weekly tiles
   lag region stamping). A cc-bearing rid-less row HIDES under a region scope.
   Delegates to CCScope.coverageTileFilter; null = Everywhere. */
export function covScopeFilter(){
  return window.CCScope && window.CCScope.coverageTileFilter ? window.CCScope.coverageTileFilter() : null;
}
export function covBaseFilter(){
  const f=['all', covDedupeFilter()]; const sc=covScopeFilter(); if(sc) f.push(sc); return f;
}
// Icon filter (docs/specs/coverage-provider.md §4): scope + dedupe + optional extra.
// `!has point_count` is a no-op — tippecanoe no longer emits clustered features.
export function covIconFilter(extra){
  const f=covBaseFilter(); f.push(['!',['has','point_count']]); if(extra) f.push(extra); return f;
}
// Heat filter: scope only. Density is not a clickable feature.
export function covHeatFilter(){
  return covScopeFilter() || null;
}
export function updateCoverageScopeFilter(){
  if(!COVERAGE_ON) return;
  /* One icon filter and one heat filter for the whole grid: both read the
     active scope and the curated-ref list, never the layer they land on.
     MapLibre clones what it is given, so one object can serve every layer.
     Filters go in unvalidated (tile-sources.js NO_VALIDATE). Stays icons add
     the access facet: applyStaysAccessFilter sets every mounted stays layer. */
  const icon = covIconFilter(), heat = covHeatFilter();
  applyStaysAccessFilter();
  COVERAGE_KEYS.forEach(([key])=>{
    COVERAGE_CCS.forEach(cc=>{
      const id = cc ? key+'-'+cc+'-cov' : key+'-cov';
      if(key!=='stays' && map.getLayer(id)) map.setFilter(id, icon, NO_VALIDATE);
      const heatId = cc ? key+'-'+cc+'-heat' : key+'-heat';
      if(map.getLayer(heatId)) map.setFilter(heatId, heat, NO_VALIDATE);
    });
  });
}
// myArea with an empty derived region set (docs/specs/map-and-search.md §4.5): skip unscoped fetches.
export function covScopeIsZero(){
  const p=window.CCScope && window.CCScope.coverageParams();
  return !!(p && Array.isArray(p.rids) && !p.rids.length);
}
// Active-scope rids/cc as a query fragment (docs/specs/map-and-search.md §4.5); '' for Everywhere.
export function covScopeQuery(){
  if(!window.CCScope) return '';
  const p=window.CCScope.coverageParams(), parts=[];
  if(p.rids && p.rids.length) parts.push('rids='+p.rids.join(','));
  if(p.cc) parts.push('cc='+encodeURIComponent(p.cc));
  return parts.join('&');
}
// Community tier (docs/specs/map-and-search.md §12): C/D/G/H/M in both modes
// (dimmed in Curated); E/I/J stay Everything-only.
export const COV_UTILITY=new Set(['B','C','D','F','G']);
/* Whether a key's coverage layers draw in the current mode. Coverage stays
   out of Confirmed: that mode means someone checked this. */
function covKeyShown(key){
  const utility=COV_UTILITY.has(KEY_LETTER[key]);
  return active.has(key) && (mode()==='all' || (utility && mode()==='curated'));
}
export function syncCoverageLayers(){
  if(!COVERAGE_ON) return;
  COVERAGE_KEYS.forEach(([key])=>{
    const utility=COV_UTILITY.has(KEY_LETTER[key]);
    const show=covKeyShown(key);
    const dim=(mode()==='curated' && utility)?0.55:1;
    COVERAGE_CCS.forEach(cc=>{
      const id = cc ? key+'-'+cc+'-cov' : key+'-cov'; if(!map.getLayer(id)) return;
      map.setLayoutProperty(id,'visibility', show?'visible':'none');
      map.setPaintProperty(id,'icon-opacity', dim);
      const heatId = cc ? key+'-'+cc+'-heat' : key+'-heat';
      if(map.getLayer(heatId)) map.setLayoutProperty(heatId,'visibility', show?'visible':'none');
    });
  });
}
const iconLayerKey=new Map();
/* The selected-POI overlay. Every coverage layer goes under it, whenever its
   country mounts, so they all sit where addCoverage() ran. */
const COV_SEL_LAYER='cov-sel-icon';
/* The coverage icon under the pointer: the top-most hit across every mounted
   icon layer, or null. */
function covHit(e, pad){
  const layers=[...iconLayerKey.keys()].filter(id=>map.getLayer(id));
  if(!layers.length) return null;
  // A right-click searches a few pixels round the pointer (owner 2026-10-16): the tip of a drop is narrow, and a
  // click on it fell through to the coordinates popup.
  const at=pad ? [[e.point.x-pad, e.point.y-pad], [e.point.x+pad, e.point.y+pad]] : e.point;
  const hits=map.queryRenderedFeatures(at, {layers});
  return hits.length ? hits[0] : null;
}
/* One handler set for every icon layer of every country, bound once. It acts
   on the first hit only, so overlapping icons from two countries open one
   drawer, and one hit-test serves each mousemove. */
let covHovered=false;
/* A coverage icon as a place for the ride: the record its drawer would show, built from the tile, read by planPlace(). */
function coveragePlace(f0){
  const key=iconLayerKey.get(f0.layer.id), layer=layerByKey[key]; if(!layer) return null;
  const c=f0.geometry.coordinates, ll={lng:c[0], lat:c[1]}, p=covProps(key, f0.properties, null);
  return planPlace(layer, key==='water' ? waterDrawer(p, ll) : osmDrawer(layer, p, ll, COV_SRC[key]));
}
function bindCoverageHandlers(){
  const leave=()=>{ if(!covHovered) return; covHovered=false; map.getCanvas().style.cursor=''; hideTip(); };
  // While a ride is planned, a right-click or a command-click puts the place in the ride, or takes it out (route-planner.md section 4.3).
  map.on('contextmenu', e=>{ const f0=covHit(e, 10); if(!f0) return;
    // Taken: the browser's menu stays shut and the coordinates popup is told (map-init.js), by a mark of our own,
    // because MapLibre cancels every right-click's default itself.
    if(offerToRide(coveragePlace(f0)) && e.originalEvent){ e.originalEvent.preventDefault(); e.originalEvent.ccTaken = true; } });
  map.on('click', e=>{ const f0=covHit(e); if(!f0) return;
    if(e.originalEvent && e.originalEvent.metaKey && offerToRide(coveragePlace(f0))) return;
    const tp=f0.properties, c=f0.geometry.coordinates;
    openCoverageDrawer(iconLayerKey.get(f0.layer.id), tp, {lng:c[0], lat:c[1]}); flyToPin([c[0],c[1]]); });
  map.on('mousemove', e=>{ const f0=covHit(e); if(!f0){ leave(); return; }
    if(!covHovered){ covHovered=true; map.getCanvas().style.cursor='pointer'; }
    const p=f0.properties, what=p.n||p.t||(layerByKey[iconLayerKey.get(f0.layer.id)]||{}).label||'Item';
    showTip(p.grp ? `${what} ×${p.grp}` : what, e.lngLat); });
  map.on('mouseout', leave);
}
// One icon+heat layer pair per (letter, country) against the source that serves cc. cc===null is the pre-split `<letter>` fallback.
function addCoverageLayers(cc, src){
  COVERAGE_KEYS.forEach(([key, letter])=>{
    const srcLayer = cc ? letter+'_'+cc : letter;
    const id = cc ? key+'-'+cc+'-cov' : key+'-cov';
    // Letter B: kind in the glyph (data-provider-hierarchy.md §6.3). The
    // tile says `food` for the shop/eatery half and `potable` as yes / no /
    // absent (tiles before 2026-09-04 said true / false; false reads as
    // unknown, since it covered both). The ids are minted by mintKindIcons.
    const isFood = ['match',['to-string',['get','food']],['true','1','yes'],true,false];
    const isPotable = ['match',['to-string',['get','potable']],['yes','true','1'],true,false];
    const isNotPotable = ['==',['to-string',['get','potable']],'no'];
    /* Axis 2 on the tile layer (data-provider-hierarchy.md §6.7): a point
       whose `cd` (OSM check_date) is on or after the shell's cutoff has a
       witness inside the window and draws the plain icon; every other
       point draws the "?" twin. The cutoff is a YYYY-MM-DD string and so
       is `cd`, so a string compare is a date compare. No cutoff from the
       shell keeps the badge on everything: fail closed. */
    const cutoff = witnessCutoff();
    const witnessed = cutoff ? ['>=',['to-string',['coalesce',['get','cd'],'']], cutoff] : false;
    const pick = (plain, badged) => ['case', witnessed, plain, badged];
    const kindPair = (kind, letter='B') => pick(kindImageId(letter,kind,false), kindImageId(letter,kind,true));
    const miniPair = (glyph, suffix) => pick(miniIcon(key, glyph, suffix, false), miniIcon(key, glyph, suffix, true));
    const servicePair = kind => pick(serviceIconId(kind, false), serviceIconId(kind, true));
    /* P and Q: one glyph per kind, the tile's `kind` (osm-data-architecture.md §5a). */
    const placeLetter = PLACE_LETTER[key];
    const placeKinds = placeLetter ? Object.keys(KIND_ICONS[placeLetter] || {}).flatMap(k => [k, kindPair(k, placeLetter)]) : [];
    const placeLabels = placeLetter ? Object.entries(PLACE_KIND_LABELS[placeLetter] || {}).flat() : [];
    const icon = key==='water'
      ? ['case', isFood,
          ['case', isPotable, kindPair('food_water'), kindPair('food')],
          ['case', isPotable, kindPair('tap'), isNotPotable, kindPair('no'), kindPair('unk')]]
      : key==='services'
        // One glyph per kind, the same list as our own pins (serviceIconId); no kind: the category's wrench.
        ? ['match',['get','kind'], ...Object.keys(SERVICE_GLYPH).flatMap(k => [k, servicePair(k)]), servicePair(null)]
        : placeKinds.length
          // The stamped kind, else the kind the tile's label names (a tile from before the stamp).
          ? ['match', placeLabels.length ? ['coalesce',['get','kind'],['match',['get','t'], ...placeLabels, '']] : ['get','kind'], ...placeKinds, miniPair()]
          : miniPair();
    const heatId = cc ? key+'-'+cc+'-heat' : key+'-heat';
    // addLayer rejects `filter: null`; omit the key (default = unfiltered).
    const heatSpec={id:heatId, type:'heatmap', source:src, 'source-layer':srcLayer,
      maxzoom: iconMinZoom(key)+HEAT_FADE,
      layout:{visibility:'none'},
      paint:{
        'heatmap-weight':0.6,
        // The z9 look is the reference. Zooming out packs four times the places into each spot of
        // the screen per step, so below z9 intensity and radius shrink to keep the haze as light;
        // above z9 it thins to a trace as the icons start (owner 2026-10-21).
        'heatmap-intensity':['interpolate',['linear'],['zoom'],6,0.3,8,0.6,9,1],
        'heatmap-radius':['interpolate',['linear'],['zoom'],6,12,8,18,9,22,12,24],
        'heatmap-opacity':['interpolate',['linear'],['zoom'],6,0.38,9,0.38,iconMinZoom(key),HEAT_AT_ICONS,iconMinZoom(key)+HEAT_FADE,0],   // thins to a trace as the icons start, then fades under them
        // A light lavender ramp (owner 2026-09-30: the deep purple hid the base map).
        'heatmap-color':['interpolate',['linear'],['heatmap-density'],
          0,'rgba(0,0,0,0)',
          0.25,'rgba(196,176,226,0.30)',
          0.6,'rgba(168,138,212,0.46)',
          1,'rgba(140,104,196,0.62)']}};
    { const hf=covHeatFilter(); if(hf) heatSpec.filter=hf; }
    map.addLayer(heatSpec, COV_SEL_LAYER);
    // Icons from iconMinZoom(key) (docs/specs/coverage-provider.md §4); below z11 the tiles are thinned.
    map.addLayer({id, type:'symbol', source:src, 'source-layer':srcLayer,
      minzoom: iconMinZoom(key),
      filter:covIconFilter(),   // dedupe + scope
      layout:{visibility:'none','icon-image':icon,'icon-allow-overlap':true,
        // One ramp per shape: the food discs size like every other disc.
        'icon-size': key==='water'
          ? ['interpolate',['linear'],['zoom'],
              SIZE_ZOOMS[0],['case',isFood,DISC_SIZES[0],DROP_SIZES[0]],
              SIZE_ZOOMS[1],['case',isFood,DISC_SIZES[1],DROP_SIZES[1]],
              SIZE_ZOOMS[2],['case',isFood,DISC_SIZES[2],DROP_SIZES[2]]]
          : ['interpolate',['linear'],['zoom'],SIZE_ZOOMS[0],DISC_SIZES[0],SIZE_ZOOMS[1],DISC_SIZES[1],SIZE_ZOOMS[2],DISC_SIZES[2]],
        // A folded group's size (coverage-provider.md §3 step 5): one pin stands
        // for five or more of a kind close together, and says how many.
        'text-field': ['case', ['has','grp'], ['to-string',['get','grp']], ''],
        'text-font': ['Noto Sans Bold'], 'text-size': 10, 'text-anchor': 'left', 'text-offset': [0.9, -0.8],
        'text-allow-overlap': true, 'text-ignore-placement': true, 'text-optional': true},
      paint:{'text-color':'#F3EBD8','text-halo-color':'#1F2A24','text-halo-width':1.4}}, COV_SEL_LAYER);
    iconLayerKey.set(id, key);
  });
}
let covMounted = false;
export function addCoverage(){
  if(!COVERAGE_ON || covMounted) return;
  covMounted = true;
  mintKindIcons();
  // Selected-POI overlay: tile minzoom hides the icon on zoom-out; the pulse would ring empty.
  if(!map.getSource('cov-sel')){
    map.addSource('cov-sel',{type:'geojson',data:{type:'FeatureCollection',features:[]}});
    map.addLayer({id:COV_SEL_LAYER,type:'symbol',source:'cov-sel',
      // One zoom interpolate (MapLibre forbids two); per-feature stops keep water vs rest ramps.
      layout:{'icon-image':['get','_icon'],'icon-allow-overlap':true,
        'icon-size':['interpolate',['linear'],['zoom'],
          SIZE_ZOOMS[0],['get','_s0'],SIZE_ZOOMS[1],['get','_s1'],SIZE_ZOOMS[2],['get','_s2']]}});
  }
  bindCoverageHandlers();
  const mount = () => mountInView(map, 'coverage', 'points', COVERAGE_MIN_ZOOM, (key, src) => {
    (key === '*' ? COVERAGE_CCS : [key]).forEach(cc => addCoverageLayers(cc, src));
    updateCoverageScopeFilter(); syncCoverageLayers();
    // A country mounted after the first render lands at the top: its haze goes back under the lines, its icons over them.
    liftInfoLayersAboveRoutes();
  });
  mount();
  map.on('moveend', mount);
}
export function covProps(key, tp, d){
  const p={ srcType:'osm' };
  if(tp.t) p.t=tp.t;
  if(tp.n) p.n=tp.n;
  const cc=(tp.cctok||'').replace(/\|/g,'');   // "|nl|" → NL; water verify links are per-country
  if(cc) p.cc=cc.toUpperCase();
  if(tp.ref) p.ref=tp.ref;
  if(tp.grp!=null && Number(tp.grp) > 1) p.grp=Number(tp.grp);   // the folded group this pin stands for
  if(key==='services' && tp.kind) p.serviceKind=tp.kind;
  if(PLACE_LETTER[key] && tp.kind) p.type=tp.kind;
  if(PLACE_LETTER[key] && !p.type && tp.t) p.type=kindOfLabel(PLACE_LETTER[key], tp.t) || undefined;
  // potable (docs/specs/coverage-provider.md §4): yes / no / absent, coerced
  // like the icon match. A pre-2026-09-04 tile's boolean `false` stays
  // undefined here: it covered both "tagged no" and "nobody said", and the
  // detail response below settles which.
  if(key==='water' && tp.potable!=null){
    const v=tp.potable;
    if(v===true || v==='true' || v===1 || v==='1' || v==='yes') p.osmPotable=true;
    else if(v==='no') p.osmPotable=false;
  }
  if(key==='water' && (tp.food===true || tp.food==='true' || tp.food===1 || tp.food==='1')) p.osmFood=true;
  if(d){
    if(d.name) p.n=d.name;
    if(key==='services' && d.kind) p.serviceKind=d.kind;
    if(PLACE_LETTER[key] && d.kind) p.type=d.kind;
    const tags=d.tags||{};
    // The deep-link and search paths build `tp` by hand ({ref, n, kind}), so
    // they carry no `potable` and the drawer used to fall back to "tagged
    // drinkable in OSM" for every water POI they opened, including ones
    // tagged drinking_water=no. Derive it from the tags the detail response
    // does carry, using the SAME rule the tile expression uses
    // (pipeline/coverage/tiles.py, osm-data-architecture.md §5): drinkable
    // unless OSM says otherwise. The pin and the panel have to agree, and the
    // pin is drawn from that rule.
    if(key==='water' && p.osmPotable===undefined && (tags.drinking_water!=null || tags.amenity!=null)){
      p.osmPotable = tags.drinking_water==='yes'
        || (tags.amenity==='drinking_water' && tags.drinking_water==null);
      // Whether OSM SAID it or we inferred it from `amenity=drinking_water`.
      // The pin is the same blue either way, and it should be: a mapped tap
      // with nothing said against it is worth riding to. The sentence must
      // not claim a tag that is not there, though.
      p.osmPotableTagged = tags.drinking_water!=null;
    }
    // What this pin IS, for the source line. Letter B is water AND food, so a
    // pin here is as likely to be a bakery as a tap and the line may not
    // assume either.
    if(key==='water'){
      if(tags.amenity) p.osmAmenity=tags.amenity;
      if(tags.shop) p.osmShop=tags.shop;
      // The same rule as the tile's `food` flag (pipeline/coverage/tiles.py).
      if(tags.shop!=null || ['cafe','fast_food','restaurant','bar','pub'].includes(tags.amenity)) p.osmFood=true;
    }
    const web=tags.website||tags['contact:website'];
    if(web) p.web=web;
    // coverage-provider.md §7 - the detail endpoint says only WHETHER a
    // Commons file is resolvable. The live state comes from the no-store
    // photo endpoint, which the drawer polls.
    if(d.photo) p.hasPhoto = 1;
    if(key==='scenic'){
      if(tags.ele!=null) p.ele=tags.ele;
      if(tags.height!=null) p.drop=tags.height;
      if(tags.direction!=null) p.viewDir=viewDirection(tags.direction);
    }
    if(key==='stays'){
      // Cyclist label: Bett+Bike, Accueil Vélo or bike_friend (coverage-provider.md §5).
      const labels=cyclistLabels(tags, new Date().getFullYear());
      if(labels.length) p.osmCyclist=labels;
    }
    if(key==='transit'){
      // Bikes on board: the dock's own tag, or the answer it inherited from the
      // ferry routes that end at it, which the drawer says it did
      // (coverage-provider.md §3, §5).
      const bikes=bikeAccess(tags);
      if(bikes){
        p.osmBikes=bikes.answer;
        if(bikes.routes){ p.osmBikesRoutes=bikes.routes; if(d.ferryRoute && d.ferryRoute.name) p.osmBikesRouteName=d.ferryRoute.name; }
      }
      // The bike parking the harvest counted round a station (coverage-provider.md §3).
      const parking=stationParking(tags);
      if(parking) p.osmParking=parking;
      // OSM says nothing about bikes on trains: the rail company's rule the server picked (coverage-provider.md §5).
      if(d.trainRule && d.trainRule.id) p.trainRule=d.trainRule;
      // A ferry route's own crossing facts, or those of the one route a dock
      // inherited from, shown as the route's.
      const own=ferryFacts(tags);
      const borrowed=!own && d.ferryRoute ? ferryFacts(d.ferryRoute.tags) : null;
      if(own){ p.ferry=own; if(!p.web && own.web) p.web=own.web; }
      else if(borrowed) p.ferry=Object.assign({borrowed:true}, borrowed);
    }
    if(key==='water' && tags.drinking_water==='no') p.osmPotable=false;   // hydrated tag wins over tile boolean
    if(d.curated){
      if(d.curated.itemId!=null) p.id=d.curated.itemId;
      Object.assign(p, d.curated.fields||{});
    }
  }
  return p;
}

let _covReq=0;
export function invalidateCoverageDrawer(){ _covReq++; }
export function openCoverageDrawer(key, tp, ll){
  if(isPicking()) return;   // docs/specs/route-domain.md §7: a picking click must not start a detail fetch
  const layer=layerByKey[key];
  const feat=p=>key==='water' ? waterDrawer(p, ll) : osmDrawer(layer, p, ll, COV_SRC[key]);
  openDrawer(layer, feat(covProps(key, tp, null)));
  showSelectedCoverageIcon(key, tp, ll);   // keep the icon visible after openDrawer's clear, incl. when the icon layer's minzoom hides it on zoom-out
  if(!tp.ref) return;
  const myReq=++_covReq;
  fetch('/map/coverage/poi/'+tp.ref, {headers:{'Accept':'application/json'}})
    .then(r=>r.ok?r.json():null)
    .catch(()=>null)   // detail is an enhancement — the tile props already opened the drawer
    .then(d=>{ if(!d || myReq!==_covReq || isPicking()) return;   // superseded by a newer drawer render, or a picking session started mid-flight
      if(!document.getElementById('drawer').classList.contains('open')) return;   // closed while in flight
      const p=covProps(key, tp, d);
      renderDrawerBody(layer, feat(p));
      // The detail response can settle a kind the tile could not (a
      // pre-tri-state tile's `false`, a food stop that also gives water).
      showSelectedCoverageIcon(key, p, ll); });
}
export function openCoverageByRef(ref, letter, ll, name, itemId){
  const key=LETTER_KEY[letter]; if(!key) return;
  flyToPin([ll[1],ll[0]]);
  if(itemId!=null){   // served item row: open that record, not the tile-derived path
    const pool=osmLayers[key];
    const f=pool && pool.data && pool.data.features.find(x=>x.properties && x.properties.id===itemId);
    if(f){
      const layer=layerByKey[key], lo={lng:ll[1], lat:ll[0]}, p=f.properties;
      openDrawer(layer, key==='water' ? waterDrawer(p, lo) : osmDrawer(layer, p, lo, COV_SRC[key]));
      const drawn = COVERAGE_CCS.some(cc=>{
        const id = cc ? key+'-'+cc+'-cov' : key+'-cov';
        return map.getLayer(id) && map.getLayoutProperty(id,'visibility')==='visible';
      });
      if(!drawn) revealPinAt(layer, ll);
      else showSelectedCoverageIcon(key, Object.assign({kind:p.serviceKind || p.type}, p), lo);   // the kind rules read the record's own fields
      return;
    }
  }
  const myReq=++_covReq;
  const paint=(d)=>{ if(myReq!==_covReq) return; paintCoverageDetail(key, ref, ll, name, d); };
  if(!OSM_REF.test(ref)){ paint(null); return; }   // non-OSM refs have no /map/coverage/poi
  fetch('/map/coverage/poi/'+ref, {headers:{'Accept':'application/json'}})
    .then(r=>r.ok?r.json():null)
    .catch(()=>null)
    .then(paint);
}
/* Drawer + pin for one coverage POI, from its detail response (`d`, null when
   the fetch failed or the ref is not an OSM one). Shared by the search path and
   the ?ref= deep link, which differ only in how they learn the letter and ll. */
function paintCoverageDetail(key, ref, ll, name, d){
  const layer=layerByKey[key], lo={lng:ll[1], lat:ll[0]};
  const tp={ref, n:(d&&d.name)||name, kind:d&&d.kind};
  const feat=pp=>key==='water' ? waterDrawer(pp, lo) : osmDrawer(layer, pp, lo, COV_SRC[key]);
  const p=covProps(key, tp, d);
  openDrawer(layer, feat(p));
  /* No tile feature opened this drawer, so it has no `t` and the Type row fell
     back to the layer name ("Getting there" for a ferry). Once the tiles at the
     point are in, read the label off them and name the type the way a click on
     the icon does. The drawer that asked (`_covReq`, bumped by every drawer
     render) is the only one it may touch. */
  readTileType(key, ref, ll, _covReq, t=>{
    if(!document.getElementById('drawer').classList.contains('open')) return;
    renderDrawerBody(layer, feat(covProps(key, Object.assign({}, tp, {t}), d)));
  });
  // Layer off or Curated-hidden: one temporary pin rather than flipping map mode.
  const drawn = COVERAGE_CCS.some(cc=>{
    const id = cc ? key+'-'+cc+'-cov' : key+'-cov';
    return map.getLayer(id) && map.getLayoutProperty(id,'visibility')==='visible';
  });
  // `p` carries the kind facts the tile would have (osmFood, osmPotable), so
  // a deep-linked bakery draws the food glyph and not the unknown tap.
  if(!drawn) revealPinAt(layer, ll);
  else showSelectedCoverageIcon(key, Object.assign({kind:d&&d.kind}, p), lo);
}
/* The tile's `t` for one ref, handed to `onLabel` once (tileTypeLabel,
   osm-tags.js). Tiles are only fetched for a source a visible layer uses, and a
   point opened by ref often sits on a layer that is off or a mode that hides
   coverage, so a probe layer per candidate source-layer (a zero-radius circle,
   filtered to the ref) keeps the tiles at the point coming in; it draws
   nothing and goes when the lookup ends. The lookup waits for the source's own
   data events, never a timer, and ends on a hit, when a newer drawer render
   supersedes request `req`, or when the map settles with no hit. */
function readTileType(key, ref, ll, req, onLabel){
  if(!COVERAGE_ON || !OSM_REF.test(String(ref ?? ''))) return;
  const letter=(COVERAGE_KEYS.find(([k])=>k===key)||[])[1]; if(!letter) return;
  const cc=window.CCScope && window.CCScope.countryAt ? window.CCScope.countryAt(+ll[0], +ll[1]) : null;
  const sourceLayers=coverageSourceLayers(letter, COVERAGE_CCS, cc);
  // Each source-layer's own archive (a country's, or the shared '*' one); only mounted sources can be queried.
  const srcOf = sl => sourceIdFor('coverage', 'points', ccOfSourceLayer(sl));
  const pairs = sourceLayers.map(sl => [sl, srcOf(sl)]).filter(([, s]) => s && map.getSource(s));
  if(!pairs.length) return;
  const refFilter=['==',['get','ref'],ref];
  const look=()=>{
    for(const [sourceLayer, src] of pairs){
      const t=tileTypeLabel(map.querySourceFeatures(src, {sourceLayer, filter:refFilter}), ref);
      if(t) return t;
    }
    return null;
  };
  const probeIds=pairs.map(([sl])=>'cov-ref-probe-'+sl);
  const end=()=>{
    map.off('sourcedata', onData); map.off('idle', onIdle);
    probeIds.forEach(id=>{ if(map.getLayer(id)) map.removeLayer(id); });
  };
  const attempt=()=>{
    if(req!==_covReq){ end(); return true; }
    const t=look(); if(!t) return false;
    end(); onLabel(t); return true;
  };
  const onData=e=>{ if(pairs.some(([, s]) => s === e.sourceId)) attempt(); };
  const onIdle=()=>{ if(!attempt()) end(); };
  if(attempt()) return;
  probeIds.forEach((id,i)=>{
    if(!map.getLayer(id)) map.addLayer({id, type:'circle', source:pairs[i][1], 'source-layer':pairs[i][0],
      filter:refFilter, paint:{'circle-radius':0, 'circle-opacity':0}});
  });
  map.on('sourcedata', onData);
  map.on('idle', onIdle);
}

/* ?ref=node/462149319 deep link (docs/specs/map-and-search.md §8). Unlike
   ?feature=<name> this names one POI: thousands of scenic views are called
   "Viewpoint" and none of them could be shared. The detail endpoint is the only
   thing that knows the letter and the coordinates, so one fetch resolves the
   whole link, and the scope widens only once it has actually resolved. */
export function openCoverageByOsmRef(ref){
  if(!COVERAGE_ON || !OSM_REF.test(String(ref ?? ''))) return;
  const myReq=++_covReq;
  fetch('/map/coverage/poi/'+ref, {headers:{'Accept':'application/json'}})
    .then(r=>r.ok?r.json():null)
    .catch(()=>null)
    .then(d=>{
      if(myReq!==_covReq || !d || !Array.isArray(d.ll) || d.ll.length!==2) return;
      const key=LETTER_KEY[d.letter]; if(!key) return;
      liftScopeForHit(d.ll);   // a coverage POI carries no region id: the region is read off the point
      flyToPin([d.ll[1], d.ll[0]]);
      paintCoverageDetail(key, ref, d.ll, d.name, d);
    });
}
// ?feature= fallback (docs/specs/coverage-provider.md §6): one unscoped search lookup, then the scope lift.
export function openCoverageFeatureByName(name){
  if(!COVERAGE_ON) return;
  fetch('/map/coverage/search?q='+encodeURIComponent(name), {headers:{'Accept':'application/json'}})
    .then(r=>r.ok?r.json():null)
    .catch(()=>null)
    .then(d=>{
      const hits=((d&&d.results)||[]).filter(h=>h && h.n && LETTER_KEY[h.letter] && Array.isArray(h.ll));
      if(!hits.length) return;
      const hit=hits.find(h=>h.n.toLowerCase()===name.toLowerCase())||hits[0];
      liftScopeForHit(hit.ll);
      openCoverageByRef(hit.ref, hit.letter, hit.ll, hit.n, hit.itemId);
    });
}

// Rail totals (docs/specs/coverage-provider.md §5): scoped /map/coverage/counts.
/* The answer's shape: a new value when it changes, so a browser never reuses a cached answer
   (max-age 3600) that lacks what the page now reads. 2: the `stays` numbers. */
const COUNTS_SHAPE=2;
let _covCounts=null, _covStays=null, _covCountReq=0;
export function coverageTotal(letter){ return (_covCounts && _covCounts[letter]) || 0; }
export function fetchCoverageCounts(){
  if(!COVERAGE_ON) return;
  ++_covCountReq;
  if(covScopeIsZero()){
    _covCounts=null; _covStays=null; updateCounts(); return;
  }
  const q=covScopeQuery(), myReq=_covCountReq;
  fetch('/map/coverage/counts?shape='+COUNTS_SHAPE+(q?('&'+q):''), {headers:{'Accept':'application/json'}})
    .then(r=>r.ok?r.json():null)
    .catch(()=>null)
    .then(d=>{ if(myReq===_covCountReq){ _covCounts=(d && d.counts) || null; _covStays=(d && d.stays) || null; updateCounts(); } });  // null on fail: blank beats a wrong-scope total
}
/* "Shown" = in-scope /counts, not viewport tiles (docs/specs/coverage-provider.md §5).
   Countries mount as the view reaches them, so while none of a key's layers
   exists (a world view) the count follows the mode rule the layers will get. */
export function covShownCount(key){
  if(!COVERAGE_ON) return 0;
  const ids = COVERAGE_CCS.map(cc=>cc ? key+'-'+cc+'-cov' : key+'-cov').filter(id=>map.getLayer(id));
  const mounted = ids.length > 0;
  if(!mounted) return covKeyShown(key) ? scopedTotal(key) : 0;
  const drawn = ids.some(id=>map.getLayoutProperty(id,'visibility')==='visible');
  if(!drawn) return 0;
  return scopedTotal(key);
}
/* A key's scoped /counts total, which the stays chips narrow for stays. */
function scopedTotal(key){ return key==='stays' ? staysShown() : coverageTotal(KEY_LETTER[key]); }
/* The stays count the stays chips leave (coverage-provider.md §11): Bike-friendly on, or
   Wheelchair-accessible switched off in Stay accessibility, narrow it as they narrow the tiles. */
function staysShown(){
  const wheelchairOut = !!activeAccess && activeAccess.size < ALL_ACCESS.size && !activeAccess.has('Wheelchair-accessible');
  return stayCoverageShown(coverageTotal('O'), _covStays, {bikeFriendly: bikeFriendlyOn, wheelchairOut});
}

export function showSelectedCoverageIcon(key, tp, ll){
  const src=map.getSource('cov-sel'); if(!src||!ll) return;
  const [s0,s1,s2]=covIconSizes(key,tp);
  src.setData({type:'FeatureCollection',features:[{type:'Feature',
    geometry:{type:'Point',coordinates:[ll.lng,ll.lat]},
    properties:{_icon:coverageIconId(key,tp), _s0:s0, _s1:s1, _s2:s2}}]});
}
export function clearSelectedCoverageIcon(){ const src=map.getSource('cov-sel'); if(src) src.setData({type:'FeatureCollection',features:[]}); }
