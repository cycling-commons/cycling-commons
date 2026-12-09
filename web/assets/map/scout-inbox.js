/* SPDX-License-Identifier: AGPL-3.0-only */
/* Scout inbox drafts into the review page's entries (docs/specs/scout-app-link.md §6).
   Pure: no DOM, no map, so node tests read it directly. */

/**
 * @param {Array<object>} drafts what ScoutInbox::listFor() gives the page
 * @param {object} tables lettersFor(tag, detail), and the device surface tables
 *   osmSurface, deviceClass, deviceDeclarable, keyed on the surface code
 * @returns {{points: Array<object>, stretches: Array<object>}}
 */
export function inboxEntries(drafts, tables) {
  const points = [];
  const stretches = [];
  (drafts || []).forEach(d => {
    const at = d.observedOn || '';
    const photos = Array.isArray(d.photos) ? d.photos : [];
    const common = {
      draftId: d.id,
      daysLeft: d.daysLeft,
      inboxPhotos: photos,
      mediaIds: photos.length ? JSON.stringify(photos.map(p => p.id)) : undefined,
      approved: false,
    };
    if ('surface' === d.tag && d.segment && Array.isArray(d.segment.line)) {
      stretches.push({
        ...common,
        /* Noon UTC of the ride day: the server keeps the date only. */
        seg: { startTime: at ? new Date(at + 'T12:00:00Z') : null, bkey: null },
        cls: tables.deviceClass[d.detail] || 'gravel',
        surface: tables.deviceDeclarable[d.detail] || '',
        osmSurface: tables.osmSurface[d.detail] || '',
        geom: d.segment,
        startIdx: -1,
        endIdx: -1,
        name: d.note || '',
        needsEnd: false,
        /* The phone set the end; there is no ride here to drag it along. */
        fixed: true,
      });
      return;
    }
    const tag = d.tag || 'other';
    const offered = tables.lettersFor(tag, d.detail);
    points.push({
      ...common,
      tag,
      /* 'other' and a photo-only draft start unchosen, as a FIT 'other' does. */
      letter: d.tag && 'other' !== tag ? (offered[0] || 'B') : '',
      /* A photo-only draft must say what it is: no free-text notice. */
      pickLetter: !d.tag,
      lat: d.lat,
      lng: d.lng,
      at,
      name: d.title || d.note || '',
      osmSurface: '',
      detail: d.detail || null,
      bkey: null,
    });
  });
  return { points, stretches };
}

/** Days left before a draft is deleted, for its card: '' when unknown. */
export function daysLeftText(days, one, many) {
  if (typeof days !== 'number' || days < 0) return '';
  return 1 === days ? one : String(many).replace('{n}', String(days));
}
