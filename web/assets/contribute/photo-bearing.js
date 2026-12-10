// SPDX-License-Identifier: AGPL-3.0-only
/* The way each rider photo's camera faced, set in the edit form's first step.
   One slider per photo the person may write to (EditablePhotos on the server);
   a cone at the pin shows the direction of the photo being set, and turns as
   the slider moves. Saved on release through POST /media/photos/{id}/bearing.
   Photos uploaded later in the form join the list once checked (`cc:photo-ready`).
   With no photo yet, one slider sets the direction for the photos the person adds next.
   docs/specs/photo-uploads.md section 5e. */
(function () {
  'use strict';
  var cfg = window.CC_BEARING || {};
  var media = window.CC_MEDIA || {};
  var box = document.getElementById('wz-bearing');
  var list = document.getElementById('wz-bearing-list');
  if (!box || !list || !media.uploadUrl) { return; }
  var D = cfg.i18n || {};
  var photos = Array.isArray(cfg.photos) ? cfg.photos.slice() : [];
  var item = window.CC_ITEM || {};
  var loc = typeof item.lat === 'number' && typeof item.lng === 'number' ? { lat: item.lat, lng: item.lng } : null;
  var map = null;
  var cone = null;
  var coneOn = false;
  var active = null;
  var token = null;
  var next = { id: '', sm: '', alt: '', bearing: null, pending: true };
  var COMPASS = ['n', 'ne', 'e', 'se', 's', 'sw', 'w', 'nw'];

  function facing(b) {
    if (typeof b !== 'number') { return D.none || 'Not set'; }
    var word = D[COMPASS[Math.round(b / 45) % 8]] || '';
    return String(D.facing || 'Facing %direction%').replace('%direction%', word) + ' · ' + b + '°';
  }

  function ensureToken() {
    if (token) { return Promise.resolve(token); }
    return fetch(media.tokenUrl, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' } })
      .then(function (r) { if (!r.ok) { throw new Error('token'); } return r.json(); })
      .then(function (d) { token = d.token; return token; });
  }

  function save(p, row) {
    row.classList.remove('saved', 'failed');
    ensureToken().then(function (tok) {
      var body = new FormData();
      body.append('_token', tok);
      body.append('bearing', typeof p.bearing === 'number' ? String(p.bearing) : '');
      return fetch(media.uploadUrl + '/' + encodeURIComponent(p.id) + '/bearing', { method: 'POST', body: body, credentials: 'same-origin', keepalive: true });
    }).then(function (r) {
      row.classList.toggle('saved', r.ok);
      row.classList.toggle('failed', !r.ok);
    }).catch(function () { row.classList.add('failed'); });
  }

  function drawCone() {
    if (!map || !window.maplibregl) { return; }
    var show = !!(active && typeof active.bearing === 'number' && loc);
    if (!show) {
      if (cone) { cone.remove(); cone = null; coneOn = false; }
      return;
    }
    if (!cone) {
      var el = document.createElement('div');
      el.className = 'wz-cone';
      el.setAttribute('aria-hidden', 'true');
      cone = new window.maplibregl.Marker({ element: el, anchor: 'center', rotationAlignment: 'map', pitchAlignment: 'map' });
    }
    // The pin hangs above its point (anchor bottom): turn the cone around the pin's round head.
    var pin = map.getContainer().querySelector('.cc-pin.maplibregl-marker');
    var lift = pin ? pin.offsetHeight / 2 : 16;
    cone.setLngLat([loc.lng, loc.lat]).setOffset([0, -lift]).setRotation(active.bearing);
    if (!coneOn) {
      cone.addTo(map);
      coneOn = true;
      // Before the first marker, not the first child: that is the map canvas, which would cover it.
      var el = cone.getElement();
      var first = el.parentNode.querySelector('.maplibregl-marker');
      if (first && first !== el) { el.parentNode.insertBefore(el, first); }
    }
  }

  function setActive(p) {
    active = p;
    Array.prototype.forEach.call(list.children, function (li) { li.classList.toggle('on', li.dataset.id === p.id); });
    drawCone();
  }

  function row(p) {
    // A div, not an li: the site paints every list inside a form as a field error.
    var li = document.createElement('div');
    li.setAttribute('role', 'listitem');
    li.className = 'wz-bearing-row' + (typeof p.bearing === 'number' ? '' : ' unset');
    li.dataset.id = p.id;
    var img = document.createElement(p.pending ? 'span' : 'img');
    if (p.pending) {
      img.className = 'wz-bearing-next';
      img.textContent = D.next || 'Your photo';
    } else {
      img.src = p.sm;
      img.alt = p.alt || '';
    }
    var range = document.createElement('input');
    range.type = 'range';
    range.min = '0';
    range.max = '359';
    range.step = '1';
    range.value = String(typeof p.bearing === 'number' ? p.bearing : 0);
    range.setAttribute('aria-label', D.slider || 'Camera direction');
    var out = document.createElement('span');
    out.className = 'wz-bearing-out';
    var clear = document.createElement('button');
    clear.type = 'button';
    clear.className = 'wz-bearing-x';
    clear.textContent = D.clear || 'Clear';
    var fail = document.createElement('span');
    fail.className = 'wz-bearing-fail';
    fail.textContent = D.failed || 'Not saved. Try again.';
    function show() {
      out.textContent = facing(p.bearing);
      range.setAttribute('aria-valuetext', out.textContent);
      clear.hidden = typeof p.bearing !== 'number';
      li.classList.toggle('unset', typeof p.bearing !== 'number');
    }
    range.addEventListener('focus', function () { setActive(p); });
    range.addEventListener('input', function () {
      p.bearing = parseInt(range.value, 10) % 360;
      show();
      setActive(p);
    });
    range.addEventListener('change', function () { if (!p.pending) { save(p, li); } });
    clear.addEventListener('click', function () {
      p.bearing = null;
      range.value = '0';
      show();
      setActive(p);
      if (!p.pending) { save(p, li); }
    });
    img.addEventListener('click', function () { setActive(p); range.focus(); });
    var ctl = document.createElement('span');
    ctl.className = 'wz-bearing-ctl';
    ctl.append(range, out);
    li.append(img, ctl, clear, fail);
    show();
    return li;
  }

  function render() {
    var rows = photos.length ? photos : [next];
    list.textContent = '';
    rows.forEach(function (p) { list.appendChild(row(p)); });
    box.hidden = false;
    if (!active || rows.indexOf(active) < 0) { setActive(rows[0]); } else { drawCone(); }
  }

  function useMap(m) {
    if (!m || map) { return; }
    map = m;
    drawCone();
  }

  document.addEventListener('cc:wmap', function (e) { useMap(e.detail); });
  if (window.Cc && window.Cc.wizardMap) { useMap(window.Cc.wizardMap); }
  document.addEventListener('cc:loc', function (e) {
    var d = e.detail;
    loc = d && d.type === 'point' && typeof d.lat === 'number' ? { lat: d.lat, lng: d.lng } : null;
    drawCone();
  });
  document.addEventListener('cc:photo-ready', function (e) {
    var d = e.detail || {};
    if (!d.id || photos.some(function (p) { return p.id === d.id; })) { return; }
    var p = { id: d.id, sm: d.sm, lg: d.lg, alt: d.alt || '', bearing: typeof d.bearing === 'number' ? d.bearing : null };
    photos.push(p);
    render();
    // A photo without its own direction takes the one set before it was added.
    if (p.bearing === null && typeof next.bearing === 'number') {
      p.bearing = next.bearing;
      render();
      var li = list.querySelector('[data-id="' + p.id + '"]');
      if (li) { save(p, li); }
    }
  });
  document.addEventListener('cc:photo-removed', function (e) {
    var id = e.detail && e.detail.id;
    photos = photos.filter(function (p) { return p.id !== id; });
    if (active && active.id === id) { active = null; }
    render();
  });

  render();
})();
