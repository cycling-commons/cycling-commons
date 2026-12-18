// SPDX-License-Identifier: AGPL-3.0-only
//
// Every drawer that offers a vote links to the season ballot with the row
// picked (route-domain.md §8d). An OpenStreetMap place has no catalogue id
// and gets no link.
'use strict';

import test from 'node:test';
import assert from 'node:assert/strict';
import { voteHref, VOTE_CATEGORY, voteLabel, voteLinkHtml, osmVoteButtonHtml, voteCategory, voteCastButtonHtml, voteDoneHtml, hasVoted, votedLinkHtml } from '../../assets/map/vote-link.js';

test('a catalogue row gets the ballot with itself picked', () => {
  assert.equal(voteHref('/vote', 'climbs', 42), '/vote?cat=climbs&pick=42');
  assert.equal(voteHref('/fr/voter', 'stays', '7'), '/fr/voter?cat=where-to-sleep&pick=7');
});

test('a route goes to the quality rides list', () => {
  assert.equal(voteHref('/vote', 'experience', 9), '/vote?cat=quality-rides&pick=9');
});

test('an OpenStreetMap place with no catalogue id gets no link', () => {
  assert.equal(voteHref('/vote', 'scenic', null), null);
  assert.equal(voteHref('/vote', 'scenic', undefined), null);
  assert.equal(voteHref('/vote', 'scenic', 'node/123'), null);
  assert.equal(voteHref('/vote', 'scenic', 0), null);
});

test('a kind that is confirmed, not voted, gets no link', () => {
  assert.equal(voteHref('/vote', 'water', 5), null);
  assert.equal(voteHref('/vote', 'toString', 5), null);
});

test('no ballot address, no link', () => {
  assert.equal(voteHref('', 'climbs', 5), null);
  assert.equal(voteHref(undefined, 'climbs', 5), null);
});

test('the categories are the five votable types', () => {
  assert.deepEqual(Object.values(VOTE_CATEGORY).sort(), ['climbs', 'history-culture', 'quality-rides', 'scenic-views', 'where-to-sleep']);
});

const esc = (v) => String(v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
const LABELS = { north: 'Vote it into the best of Spring 2027', south: 'Vote it into the best of Autumn 2027' };

test('the button names the round open in the place\'s half of the world', () => {
  assert.equal(voteLabel(LABELS, 52.64, 'Vote'), 'Vote it into the best of Spring 2027');
  assert.equal(voteLabel(LABELS, -33.87, 'Vote'), 'Vote it into the best of Autumn 2027');
  assert.equal(voteLabel(LABELS, 0, 'Vote'), 'Vote it into the best of Spring 2027');
});

test('no place or no labels: the north round, else the plain words', () => {
  assert.equal(voteLabel(LABELS, null, 'Vote'), 'Vote it into the best of Spring 2027');
  assert.equal(voteLabel(LABELS, NaN, 'Vote'), 'Vote it into the best of Spring 2027');
  assert.equal(voteLabel(undefined, 52, 'Vote'), 'Vote');
});

test('a catalogue row links to the ballot with itself picked', () => {
  assert.equal(voteLinkHtml(voteHref('/vote', 'stays', 812), LABELS.north, esc),
    '<a class="cc-d-act cc-d-vote" href="/vote?cat=where-to-sleep&amp;pick=812">▲ Vote it into the best of Spring 2027</a>');
});

test('an OpenStreetMap place gets a working vote button that confirms it first', () => {
  const html = osmVoteButtonHtml(LABELS.north, esc);
  assert.equal(html, '<button type="button" class="cc-d-act cc-d-vote" data-osm-stance="exists" data-osm-vote>▲ Vote it into the best of Spring 2027</button>');
  assert.doesNotMatch(html, /disabled/);
});

test('the labels are escaped', () => {
  assert.match(osmVoteButtonHtml("Votez <b>l'été</b>", esc), /▲ Votez &lt;b>l&#39;été&lt;\/b>/);
});

test('a signed-in rider casts with one tap: the button names the category and the row', () => {
  assert.equal(voteCategory('stays'), 'where-to-sleep');
  assert.equal(voteCategory('water'), null);
  assert.equal(voteCastButtonHtml('where-to-sleep', 812, LABELS.north, esc),
    '<button type="button" class="cc-d-act cc-d-vote" data-vote-cast data-vote-cat="where-to-sleep" data-vote-id="812">▲ Vote it into the best of Spring 2027</button>');
});

test('the receipt says where the vote landed and links to the rider\'s list', () => {
  assert.equal(voteDoneHtml('Your vote counts. It is number 1 of your 5.', '/vote?cat=where-to-sleep&region=noord-holland', 'See your top 5', esc),
    '<span class="cc-osmcf-done cc-d-voted" role="status">Your vote counts. It is number 1 of your 5. <a href="/vote?cat=where-to-sleep&amp;region=noord-holland">See your top 5</a></span>');
});

test('a row the rider voted for shows as voted, with a link to their list', () => {
  const mine = ['where-to-sleep:812', 'climbs:40'];
  assert.equal(hasVoted(mine, 'where-to-sleep', 812), true);
  assert.equal(hasVoted(mine, 'where-to-sleep', 813), false);
  assert.equal(hasVoted(mine, 'climbs', 812), false);
  assert.equal(hasVoted(undefined, 'climbs', 40), false);
  assert.equal(votedLinkHtml('/vote?cat=where-to-sleep&pick=812', 'You voted for it · see your list', esc),
    '<a class="cc-d-act cc-d-vote is-voted" href="/vote?cat=where-to-sleep&amp;pick=812">✓ You voted for it · see your list</a>');
});
