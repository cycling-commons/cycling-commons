# SPDX-License-Identifier: AGPL-3.0-only
"""Parse a tags-filtered PBF into PoiRow records (coverage-provider.md §3 step 3).

Nodes keep their location; ways are reduced to the mean of their node
coordinates (decision B1: nodes + ways as centroid — multipolygon relations are
a fast-follow). An object matching several letters yields one PoiRow per
letter, mirroring the coverage_poi UNIQUE(ref, letter) rule.

A ferry dock (`amenity=ferry_terminal` node) links the `route=ferry` ways whose
first or last node it is, and a dock with no `bicycle` tag of its own inherits
their bike answer, under the `cc:` keys of contract.ROUTE_INHERITED_TAG_KEYS
(coverage-provider.md §3).

A railway station or halt counts the bike parking within the contract's
`nearbyParking` distance under the `cc:` keys of contract.PARKING_TAG_KEYS
(coverage-provider.md §3).
"""

from __future__ import annotations

import dataclasses
import datetime
import math
import sys
from collections import Counter
from collections.abc import Iterator
from dataclasses import dataclass
from pathlib import Path

import osmium

from coverage.contract import DERIVED_TAG_PREFIX, Contract, NearbyParking

# OSM `bicycle` values in the order they win at a dock: a route that lets a bike
# on beats one that has you walk it, which beats one that says no. The words a
# rider reads for each live in web/assets/map/osm-tags.js (bikesOnBoard).
_BIKE_CLASS = {"yes": "allowed", "designated": "allowed", "permissive": "allowed",
               "dismount": "dismount", "no": "no"}


# Parking a rider cannot use is not counted at a station.
_NO_ACCESS = frozenset({"private", "no"})
# A bicycle_parking type that is a roof by its nature, as a building or shed is.
_COVERED_TYPES = frozenset({"building", "shed"})


@dataclass(frozen=True)
class Parking:
    lon: float
    lat: float
    capacity: int | None
    covered: bool
    guarded: bool = False
    indoor: bool = False
    lockers: bool = False

    @property
    def kind(self) -> str:
        """One kind per place, the safest first: guarded, indoor, lockers, covered or open."""
        if self.guarded:
            return "guarded"
        if self.indoor:
            return "indoor"
        if self.lockers:
            return "lockers"
        return "covered" if self.covered else "open"


# The order `cc:bike_parking_kinds` lists the kinds in.
PARKING_KINDS = ("open", "covered", "indoor", "guarded", "lockers")


@dataclass(frozen=True)
class PoiRow:
    ref: str            # 'node/<id>' | 'way/<id>' — item.source_ref format
    letter: str         # B C D F G O P Q (osm-data-architecture.md §5)
    kind: str | None    # serviceKind for D, placeKind for G, P and Q (contract), None otherwise
    name: str | None
    lon: float
    lat: float
    tags: dict[str, str]              # object's tags trimmed to contract.stored_tag_keys
    osm_version: int | None           # upstream version (materialize-on-edit snapshot source)
    osm_ts: datetime.datetime | None  # upstream last-edit timestamp
    src_region: str
    country_code: str | None


class _Collector(osmium.SimpleHandler):
    """Collects a PoiRow per matching letter for every node/way in the filtered PBF."""

    def __init__(self, contract: Contract, src_region: str, country_code: str | None):
        super().__init__()
        self._contract = contract
        self._src_region = src_region
        self._country_code = country_code
        # Set for O(1) membership in the per-object trim below (hot path: every
        # tag of every matching object in the extract).
        # Keys under DERIVED_TAG_PREFIX are written by this module only.
        self._stored_keys = frozenset(k for k in contract.stored_tag_keys
                                      if not k.startswith(DERIVED_TAG_PREFIX))
        self.rows: list[PoiRow] = []
        # node id -> [(way id, bicycle, bicycle:fee)] of the ferry routes that end there.
        self.ferry_ends: dict[int, list[tuple[int, str, str]]] = {}
        self._parking_rules = [spec.nearby_parking for spec in contract.letters.values() if spec.nearby_parking]
        self.parking: list[Parking] = []

    def _collect_parking(self, tags: dict[str, str], lon: float, lat: float) -> None:
        if not any(tags.get(rule.key) == rule.value for rule in self._parking_rules):
            return
        if tags.get("access", "").strip().lower() in _NO_ACCESS:
            return
        capacity = tags.get("capacity", "").strip()
        types = {t.strip() for t in tags.get("bicycle_parking", "").lower().split(";")}
        self.parking.append(Parking(
            lon=lon, lat=lat,
            capacity=int(capacity) if capacity.isdigit() else None,
            covered=tags.get("covered", "").strip().lower() == "yes" or bool(types & _COVERED_TYPES),
            guarded=tags.get("supervised", "").strip().lower() == "yes",
            indoor="building" in types or tags.get("indoor", "").strip().lower() == "yes",
            lockers="lockers" in types,
        ))

    def node(self, n) -> None:
        tags = {t.k: t.v for t in n.tags}
        if self._parking_rules and n.location.valid():
            self._collect_parking(tags, n.location.lon, n.location.lat)
        if not self._contract.letters_for(tags):
            return  # untagged/non-selector nodes (way corners survive tags-filter)
        self._emit(f"node/{n.id}", tags, n.location.lon, n.location.lat, n)

    def way(self, w) -> None:
        tags = {t.k: t.v for t in w.tags}
        letters = self._contract.letters_for(tags)
        if not letters and not self._parking_rules:
            return
        refs = list(w.nodes)
        if letters and tags.get("route") == "ferry" and refs:
            bike = (tags.get("bicycle", ""), tags.get("bicycle:fee", ""))
            for node_id in {refs[0].ref, refs[-1].ref}:
                self.ferry_ends.setdefault(node_id, []).append((w.id, *bike))
        # Closed way: drop the repeated closing node so it doesn't bias the mean.
        if len(refs) > 1 and refs[0].ref == refs[-1].ref:
            refs = refs[:-1]
        lons = [r.location.lon for r in refs if r.location.valid()]
        lats = [r.location.lat for r in refs if r.location.valid()]
        if not lons:  # node locations missing from the extract — skip
            return
        lon, lat = sum(lons) / len(lons), sum(lats) / len(lats)
        if self._parking_rules:
            self._collect_parking(tags, lon, lat)
        if letters:
            self._emit(f"way/{w.id}", tags, lon, lat, w)

    def _emit(self, ref: str, tags: dict[str, str], lon: float, lat: float, obj) -> None:
        for letter in sorted(self._contract.letters_for(tags)):
            self.rows.append(PoiRow(
                ref=ref,
                letter=letter,
                kind=self._contract.kind_for_letter(letter, tags),
                name=tags.get("name"),
                lon=lon,
                lat=lat,
                # Trimmed to the contract's serve-set. `osmium tags-filter`
                # selects OBJECTS, not keys, so `tags` here is the object's FULL
                # tag dict — a single memorial can arrive with 20 keys. Storing
                # all of them made coverage_poi a bulk OSM copy, which
                # osm-data-architecture.md §1 principle 1 forbids and principle 4
                # replaces with a narrow serving cache; measured at 3 countries,
                # 52 % of the stored tags payload was keys nothing reads
                # (coverage-provider.md §2). `name` is excluded by the contract
                # (promoted to the dedicated column), as is `email` (redundant
                # against website/phone, and often a private mailbox — storing
                # personal data we never serve is the liability without the
                # benefit). Each sibling row still gets its own dict, so a
                # consumer mutating one row's tags can't corrupt another.
                tags={k: v for k, v in tags.items() if k in self._stored_keys},
                osm_version=obj.version or None,
                osm_ts=obj.timestamp if obj.version else None,
                src_region=self._src_region,
                country_code=self._country_code,
            ))


def inherit_from_ferry_routes(routes: list[tuple[int, str, str]]) -> dict[str, str]:
    """The `cc:` tags a dock takes from the ferry routes that end at it.

    `routes` is (way id, bicycle, bicycle:fee) per route. Any route that lets a
    bike on gives "allowed" (its own value, the lowest way id first); else any
    that has you walk it gives "dismount"; else "no" when every route that has
    a `bicycle` tag says no. A route with no `bicycle` tag adds nothing, and a
    value we cannot word keeps the dock from a "no". The fee comes along only
    when every route that gave the answer says `bicycle:fee=yes`.
    """
    tagged = [(way_id, bike.strip().lower(), fee.strip().lower())
              for way_id, bike, fee in sorted(routes) if bike.strip()]
    for cls in ("allowed", "dismount"):
        winners = [r for r in tagged if _BIKE_CLASS.get(r[1]) == cls]
        if winners:
            out = {"cc:bicycle_from_route": winners[0][1],
                   "cc:ferry_route": ";".join(f"way/{way_id}" for way_id, _b, _f in winners)}
            if all(fee == "yes" for _w, _b, fee in winners):
                out["cc:bicycle:fee_from_route"] = "yes"
            return out
    if tagged and all(bike == "no" for _w, bike, _f in tagged):
        return {"cc:bicycle_from_route": "no",
                "cc:ferry_route": ";".join(f"way/{way_id}" for way_id, _b, _f in tagged)}
    return {}


def dock_route_tags(own_bicycle: bool, routes: list[tuple[int, str, str]]) -> dict[str, str]:
    """The `cc:` tags a dock gets from the ferry routes that end at it.

    A dock with no `bicycle` tag of its own takes their bike answer
    (inherit_from_ferry_routes), and `cc:ferry_route` names the routes that
    gave it. Otherwise, with its own tag or when no route gives an answer, the
    dock takes no answer and `cc:ferry_route` names every route that ends at
    it, so the drawer can still show the crossing facts of its one route.
    """
    inherited = {} if own_bicycle else inherit_from_ferry_routes(routes)
    if inherited or not routes:
        return inherited
    return {"cc:ferry_route": ";".join(f"way/{way_id}" for way_id in sorted({r[0] for r in routes}))}


def _with_inherited_bike_access(rows: list[PoiRow], ferry_ends: dict[int, list[tuple[int, str, str]]],
                                src_region: str) -> list[PoiRow]:
    """Rows with each ferry dock's route `cc:` tags added (letter F only)."""
    counts: Counter[str] = Counter()
    linked = 0
    out = []
    for row in rows:
        if row.letter == "F" and row.ref.startswith("node/") and row.tags.get("amenity") == "ferry_terminal":
            derived = dock_route_tags("bicycle" in row.tags, ferry_ends.get(int(row.ref[5:]), []))
            if derived:
                linked += 1
                if "cc:bicycle_from_route" in derived:
                    counts[derived["cc:bicycle_from_route"]] += 1
                row = dataclasses.replace(row, tags={**row.tags, **derived})
        out.append(row)
    if linked:
        print(f"[coverage] {src_region}: ferry docks linked to their routes: {linked}; inherit bike access: "
              + (", ".join(f"{value} {n}" for value, n in sorted(counts.items())) or "none"), file=sys.stderr)
    return out


_EARTH_M = 6_371_000.0


def station_parking_tags(lon: float, lat: float, parking: list[Parking], within_m: float) -> dict[str, str]:
    """The `cc:` parking tags of a station at (lon, lat): how many places lie
    within `within_m`, their spaces (with "+" when a place gives none) and how
    many are covered, guarded (`supervised=yes`), indoor storage with no guard
    tag (`bicycle_parking=building` or `indoor=yes`, often a card gate) or lockers, and which
    kinds of place are there (`cc:bike_parking_kinds`, one kind per place). Empty
    when none lies that close: a gap in the map is not a station without parking."""
    near = [p for p in parking if _metres(lon, lat, p.lon, p.lat) <= within_m]
    if not near:
        return {}
    out = {"cc:bike_parking": str(len(near))}
    known = [p.capacity for p in near if p.capacity is not None]
    if known:
        out["cc:bike_parking_capacity"] = str(sum(known)) + ("" if len(known) == len(near) else "+")
    for key, n in (("cc:bike_parking_covered", sum(1 for p in near if p.covered)),
                   ("cc:bike_parking_guarded", sum(1 for p in near if p.guarded)),
                   ("cc:bike_parking_indoor", sum(1 for p in near if p.indoor and not p.guarded)),
                   ("cc:bike_parking_lockers", sum(1 for p in near if p.lockers))):
        if n:
            out[key] = str(n)
    kinds = {p.kind for p in near}
    out["cc:bike_parking_kinds"] = ";".join(k for k in PARKING_KINDS if k in kinds)
    return out


def _metres(lon1: float, lat1: float, lon2: float, lat2: float) -> float:
    """Equirectangular distance, exact enough at a few hundred metres."""
    x = math.radians(lon2 - lon1) * math.cos(math.radians((lat1 + lat2) / 2))
    return _EARTH_M * math.hypot(x, math.radians(lat2 - lat1))


def _with_station_parking(rows: list[PoiRow], parking: list[Parking], rules: dict[str, NearbyParking],
                          src_region: str) -> list[PoiRow]:
    """Rows with each station's parking `cc:` tags added (letters with a nearbyParking rule)."""
    if not rules or not parking:
        return rows
    # Cells wider than the distance in both directions up to 70 degrees north, so the nine round a station hold every candidate.
    cell = max(r.within_m for r in rules.values()) / 111_000.0 * 3
    grid: dict[tuple[int, int], list[Parking]] = {}
    for p in parking:
        grid.setdefault((int(p.lon // cell), int(p.lat // cell)), []).append(p)
    counted = 0
    out = []
    for row in rows:
        rule = rules.get(row.letter)
        if rule and any(row.tags.get(k) == v for k, _, v in (s.partition("=") for s in rule.stations)):
            cx, cy = int(row.lon // cell), int(row.lat // cell)
            near = [p for dx in (-1, 0, 1) for dy in (-1, 0, 1) for p in grid.get((cx + dx, cy + dy), [])]
            derived = station_parking_tags(row.lon, row.lat, near, rule.within_m)
            if derived:
                counted += 1
                row = dataclasses.replace(row, tags={**row.tags, **derived})
        out.append(row)
    print(f"[coverage] {src_region}: stations with bike parking nearby: {counted}", file=sys.stderr)
    return out


def parse_pois(
    filtered_pbf: Path,
    contract: Contract,
    src_region: str,
    country_code: str | None,
) -> Iterator[PoiRow]:
    """Yield PoiRows from a tags-filtered PBF (one row per matching letter)."""
    handler = _Collector(contract, src_region, country_code)
    # locations=True + flex_mem index: way-node coordinates for the centroid.
    handler.apply_file(str(filtered_pbf), locations=True, idx="flex_mem")
    rows = _with_inherited_bike_access(handler.rows, handler.ferry_ends, src_region)
    rules = {letter: spec.nearby_parking for letter, spec in contract.letters.items() if spec.nearby_parking}
    yield from _with_station_parking(rows, handler.parking, rules, src_region)
