// SPDX-License-Identifier: AGPL-3.0-only
//
// The map turns off MapLibre 6's cut overzoom tiles (docs/specs/map-and-search.md
// section 2). The worker caches each cut tile with only the source layers visible
// when it was cut, so a category switched on between z15 and z16 drew nothing
// until the camera moved. A MapLibre that changes these parts fails here.
'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const ROOT = path.join(__dirname, '..', '..');
const read = rel => fs.readFileSync(path.join(ROOT, rel), 'utf8');
const boot = read('assets/map/catalog-load.js');
const lib = read('public/lib/maplibre-gl/6.8.0/maplibre-gl.mjs');
const worker = read('public/lib/maplibre-gl/6.8.0/maplibre-gl-worker.mjs');

test('the map options set zoomLevelsToOverscale to undefined', () => {
  const opts = boot.slice(boot.indexOf('window.__ccMapOpts = {'), boot.indexOf('};', boot.indexOf('window.__ccMapOpts = {')));
  assert.match(opts, /zoomLevelsToOverscale:\s*undefined/);
});

test('the MapLibre we ship cuts overzoom tiles only when the option is set, and an explicit undefined wins over its default', () => {
  assert.ok(lib.includes('zoomLevelsToOverscale:4'), 'the default changed');
  assert.ok(lib.includes('let t={...wm,...e,'), 'the options are no longer merged by spread');
  assert.ok(lib.includes('this._zoomLevelsToOverscale=t.zoomLevelsToOverscale'), 'the option is read another way');
  assert.ok(lib.includes('this.map._zoomLevelsToOverscale===void 0)return'), 'the overzoom cut no longer checks the option');
  assert.ok(worker.includes('this.overzoomedTileResultCache.get(o)'), 'the worker cache changed: check whether it still drops hidden layers');
});
