// SPDX-License-Identifier: AGPL-3.0-only
// Privacy and terms pages: a #id jump lands below the sticky top bar, and jumps
// again once the fonts have reflowed the page, unless the reader scrolled already.
(function () {
  var root = document.documentElement;
  function measure() {
    var nav = document.querySelector('.topnav');
    if (nav) root.style.setProperty('--nav-h', nav.getBoundingClientRect().height + 'px');
  }
  measure();
  window.addEventListener('resize', measure, { passive: true });

  var id;
  try { id = decodeURIComponent((window.location.hash || '').slice(1)); } catch (e) { return; }
  if (!id) return;
  var moved = false;
  function mark() { moved = true; }
  ['wheel', 'touchstart', 'keydown', 'mousedown'].forEach(function (type) {
    window.addEventListener(type, mark, { once: true, passive: true });
  });
  function go() {
    measure();
    var target = document.getElementById(id);
    if (target && !moved) target.scrollIntoView({ block: 'start' });
  }
  go();
  window.addEventListener('load', function () {
    if (document.fonts && document.fonts.ready) document.fonts.ready.then(go, go);
    else go();
  }, { once: true });
})();
