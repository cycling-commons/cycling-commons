// SPDX-License-Identifier: AGPL-3.0-only
// Scout inbox drafts become review cards (docs/specs/scout-app-link.md section 6).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { inboxEntries, daysLeftText } from '../../assets/map/scout-inbox.js';

const tables = {
  lettersFor: tag => ({ closure: ['E'], resupply: ['C', 'D'] }[tag] || []),
  osmSurface: { 6: 'gravel' },
  deviceClass: { 6: 'gravel' },
  deviceDeclarable: { 6: 'gravel' },
};
const line = [[4.3525, 50.8467], [4.354, 50.8471], [4.3611, 50.8502]];

test('a tag becomes a point card with its first letter and the note as name', () => {
  const { points, stretches } = inboxEntries([
    { id: 'd1', tag: 'closure', detail: 3, lat: 50.84, lng: 4.35, observedOn: '2026-09-12', note: 'Bridge out', photos: [], daysLeft: 9 },
  ], tables);
  assert.equal(stretches.length, 0);
  assert.equal(points[0].letter, 'E');
  assert.equal(points[0].name, 'Bridge out');
  assert.equal(points[0].draftId, 'd1');
  assert.equal(points[0].pickLetter, false);
  assert.equal(points[0].mediaIds, undefined);
});

test('a photo-only draft asks what it shows and takes the title', () => {
  const { points } = inboxEntries([
    { id: 'd2', tag: null, lat: 50.47, lng: 5.86, observedOn: '2026-09-12', title: 'Old mill', note: null, photos: [{ id: 'p1' }] },
  ], tables);
  assert.equal(points[0].letter, '');
  assert.equal(points[0].pickLetter, true);
  assert.equal(points[0].name, 'Old mill');
  assert.equal(points[0].mediaIds, '["p1"]');
});

test('a surface draft becomes a fixed stretch at noon UTC of its day', () => {
  const { stretches } = inboxEntries([
    { id: 'd3', tag: 'surface', detail: 6, lat: 50.84, lng: 4.35, observedOn: '2026-09-12', segment: { a: line[0], b: line[2], line } },
  ], tables);
  assert.equal(stretches[0].fixed, true);
  assert.equal(stretches[0].cls, 'gravel');
  assert.equal(stretches[0].seg.startTime.toISOString(), '2026-09-12T12:00:00.000Z');
  assert.deepEqual(stretches[0].geom.line, line);
});

test('days left reads one and many, and nothing when unknown', () => {
  assert.equal(daysLeftText(1, '1 day left', '{n} days left'), '1 day left');
  assert.equal(daysLeftText(9, '1 day left', '{n} days left'), '9 days left');
  assert.equal(daysLeftText(undefined, 'a', 'b'), '');
});
