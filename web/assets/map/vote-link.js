// SPDX-License-Identifier: AGPL-3.0-only
/* The season ballot link a drawer offers (docs/specs/route-domain.md §8d).
   The ballot reads the region from the row itself, so the link names only
   the category and the row. */

/** Map layer key to the ballot category (an ItemType value). */
export const VOTE_CATEGORY = Object.freeze({
  climbs: 'climbs',
  stays: 'where-to-sleep',
  scenic: 'scenic-views',
  history: 'history-culture',
  experience: 'quality-rides',
});

/** The ballot URL with this row picked, or null when the row cannot get a vote. */
export function voteHref(base, layerKey, id) {
  const cat = Object.prototype.hasOwnProperty.call(VOTE_CATEGORY, layerKey) ? VOTE_CATEGORY[layerKey] : null;
  if (!base || !cat || id == null || !/^[1-9]\d*$/.test(String(id))) return null;
  return `${base}?cat=${encodeURIComponent(cat)}&pick=${encodeURIComponent(String(id))}`;
}

/** The button's words name the round open in the place's half of the world. */
export function voteLabel(labels, lat, fallback) {
  const l = labels || {};
  const named = typeof lat === 'number' && Number.isFinite(lat) && lat < 0 ? l.south : l.north;
  return named || fallback;
}

/** The vote button of a catalogue row: the ballot with the row picked. */
export function voteLinkHtml(href, label, esc) {
  return `<a class="cc-d-act cc-d-vote" href="${esc(href)}">▲ ${esc(label)}</a>`;
}

/** The vote button of an OpenStreetMap place: it confirms the place, then casts the vote. */
export function osmVoteButtonHtml(label, esc) {
  return `<button type="button" class="cc-d-act cc-d-vote" data-osm-stance="exists" data-osm-vote>▲ ${esc(label)}</button>`;
}

/** The ballot category of a layer, or null when it gets no vote. */
export function voteCategory(layerKey) {
  return Object.prototype.hasOwnProperty.call(VOTE_CATEGORY, layerKey) ? VOTE_CATEGORY[layerKey] : null;
}

/** The vote button of a catalogue row for a signed-in rider: one tap casts the vote. */
export function voteCastButtonHtml(category, id, label, esc) {
  return `<button type="button" class="cc-d-act cc-d-vote" data-vote-cast data-vote-cat="${esc(category)}" data-vote-id="${esc(id)}">▲ ${esc(label)}</button>`;
}

/** Whether the rider already voted for this row in the open round ("category:id" keys from the map page). */
export function hasVoted(keys, category, id) {
  return Array.isArray(keys) && category != null && id != null && keys.includes(`${category}:${id}`);
}

/** The vote button once the rider voted for the row: a link to their list, where they can reorder or remove it. */
export function votedLinkHtml(href, label, esc) {
  return `<a class="cc-d-act cc-d-vote is-voted" href="${esc(href)}">✓ ${esc(label)}</a>`;
}

/** What the drawer says once the vote is in: where it landed, and the way to the rider's own list. */
export function voteDoneHtml(message, ballotHref, linkLabel, esc) {
  return `<span class="cc-osmcf-done cc-d-voted" role="status">${esc(message)} <a href="${esc(ballotHref)}">${esc(linkLabel)}</a></span>`;
}
