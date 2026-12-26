# SPDX-License-Identifier: AGPL-3.0-only
"""Which Wikidata item a region's Wikipedia lead comes from (no network)."""
from wikimedia import region_context

OLD = {"item": "Q1", "de": "Bezirk Balvi (2009–2021)"}
NEW = {"item": "Q2", "en": "Balvi Municipality", "de": "Bezirksgemeinde Balvi"}


def fake_get(items, entities=None):
    def get(url, attempts=4):
        if url.startswith(region_context.SPARQL):
            return {"results": {"bindings": [
                {"iso": {"value": iso}, **{k: {"value": v} for k, v in item.items()}} for iso, item in items
            ]}}
        return {"entities": entities or {}}
    return get


def test_of_two_items_with_one_code_the_one_with_more_articles_wins(monkeypatch):
    monkeypatch.setattr(region_context.time, "sleep", lambda s: None)
    for order in ([OLD, NEW], [NEW, OLD]):
        monkeypatch.setattr(region_context, "_get", fake_get([("LV-015", i) for i in order]))
        assert region_context.sitelinks_by_iso(["LV-015"]) == {
            "LV-015": {"en": "Balvi Municipality", "de": "Bezirksgemeinde Balvi"},
        }


def test_a_reviewed_text_item_replaces_the_matched_one(monkeypatch):
    monkeypatch.setattr(region_context.time, "sleep", lambda s: None)
    qid = region_context.TEXT_QID_OVERRIDES["GR-M"]
    monkeypatch.setattr(region_context, "_get", fake_get(
        [("GR-M", {"item": "Q9", "en": "Decentralized Administration of Crete"})],
        {qid: {"sitelinks": {"enwiki": {"title": "Crete"}}}},
    ))
    assert region_context.sitelinks_by_iso(["GR-M"]) == {"GR-M": {"en": "Crete"}}
