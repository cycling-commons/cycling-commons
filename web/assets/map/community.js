// SPDX-License-Identifier: AGPL-3.0-only
/* Route community and utility confirmations; curator decide POST.
   @see docs/specs/route-domain.md §6; docs/specs/moderation-and-contribution.md §10 */
import { I18N, D, tpl } from './i18n.js';
import { CATALOG, layerByKey, LETTER_KEY } from './catalog.js';
import { render } from './render.js';
import { mapToast, closeDrawer, openDrawer, osmDrawer, renderPendingContext } from './drawer.js';
import { _pickSegs } from './picking.js';
import { dropPendingFromSearch } from './search-ui.js';
import { addCuratedFeature } from './osm-pools.js';
import { showPendingShape } from './pending-shape.js';
import { escPend, curatorMayEdit } from './util.js';
import { osmAnsweredHtml } from './osm-question.js';
import { postConfirm } from './confirm-post.js';
import { voteHref, voteLinkHtml, voteCategory, voteCastButtonHtml, voteDoneHtml, hasVoted, votedLinkHtml } from './vote-link.js';
import { updateCoverageScopeFilter } from './coverage.js';

const CC_BIKES=['Road','Gravel','MTB','E-bike','Handbike','Recumbent','Trike','Tandem'];
/* `metadata` leads: asking for a detail to be corrected is the common errand,
   and the five after it report a problem (docs/specs/route-domain.md §7.1). */
const CC_REASONS=[['metadata',D.reasonMetadata||'A detail is wrong'],['broken-track',D.reasonBroken||'Wrong / broken track'],['trim-privacy',D.reasonPrivacy||'Trim a private start/end'],['duplicate',D.reasonDuplicate||'Duplicate of another route'],['not-rideable',D.reasonNotRideable||'Not actually rideable'],['other',D.reasonOther||'Something else']];
const _rcTokens={};
/* What each route says now, so the value widget can start from it rather than
   making the rider retype it. Handed over by the drawer when it builds a panel. */
const _rcCurrent={};

export const CC_VOTABLE=new Set(['climbs','stays','scenic','history']);
export const CC_CONFIRMABLE=new Set(['water','services','hazards','transit','shelter','toilets','scenic','history','stays','climbs','surface']);
export const CC_BREAKABLE=new Set(['water','services','toilets']);

const _cfTokens={};

function markItemVerified(itemId){
  for(const layer of CATALOG){
    const f = (layer.features||[]).find(x => x.id != null && String(x.id) === String(itemId));
    if(!f) continue;
    f.v = 1;
    render();
    return;
  }
}

/* The fields a rider may ask to have changed, served once per page from
   RouteMetadata (CatalogSchemaProvider::routeCorrectionFields). Public
   vocabulary, identical for every reader, so it rides the page like any label. */
const routeFields = () => Array.isArray(window.CC_ROUTE_FIELDS) ? window.CC_ROUTE_FIELDS : [];

export function setRouteCurrent(id, values){ _rcCurrent[id] = values || {}; }

/* The curator's shortcut to this route's form on the Routes desk. Editing
   still happens only on the desk; this is the doorway (route-domain.md §7.1). */
function deskLink(id, regionId){
  if(!curatorMayEdit(regionId)) return '';
  const lbl = escPend(D.editOnDesk||'Edit this route on the desk');
  return `<a class="cc-rc-desk" href="/moderate/routes/${encodeURIComponent(id)}" aria-label="${lbl}" title="${lbl}">`
    + '<svg viewBox="0 0 24 24" width="15" height="15" aria-hidden="true" fill="none"'
    + ' stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'
    + '<path d="M4 20h4l10-10a2.8 2.8 0 0 0-4-4L4 16v4z"/><path d="M13.5 6.5l4 4"/>'
    + '</svg></a>';
}

/* The value widget for ONE field, prefilled with what the route says now. A
   narrow drawer box fits one field at a time: a picker plus its widget, never
   an eight-field form (docs/specs/route-domain.md §7.1). */
function fieldWidget(field, current){
  const opts = Object.entries(field.choices || {});
  if(field.kind === 'select'){
    const chosen = typeof current === 'string' ? current : ((current && current.label) || '');
    return `<select class="cc-rc-val" data-kind="select"><option value="">${escPend(D.notSet||'Not set')}</option>`
      + opts.map(([v,l])=>`<option value="${escPend(v)}"${v===chosen?' selected':''}>${escPend(l)}</option>`).join('')
      + '</select>';
  }
  if(field.kind === 'multiselect'){
    const on = Array.isArray(current) ? current.map(String) : [];
    return '<div class="cc-rc-chips" data-kind="multiselect">'
      + opts.map(([v,l])=>`<label class="cc-rc-chip"><input type="checkbox" value="${escPend(v)}"${on.includes(v)?' checked':''}><span>${escPend(l)}</span></label>`).join('')
      + '</div>';
  }
  if(field.kind === 'textarea'){
    return `<textarea class="cc-rc-val" data-kind="textarea" maxlength="2000">${escPend(typeof current==='string'?current:'')}</textarea>`;
  }
  return `<input type="text" class="cc-rc-val" data-kind="text" maxlength="200" value="${escPend(typeof current==='string'?current:'')}">`;
}

/* Repaint the value widget under the picker, and show it only for a detail
   correction; a reported problem points at the line instead. */
export function paintRouteField(box){
  const reason = box.querySelector('.cc-rc-reason');
  const meta = box.querySelector('[data-rc-meta]');
  const marker = box.querySelector('[data-rc-marker]');
  if(!reason || !meta) return;
  const isMeta = reason.value === 'metadata';
  meta.hidden = !isMeta;
  if(marker) marker.hidden = isMeta;
  if(!isMeta) return;
  const slot = box.querySelector('[data-rc-field-slot]');
  const picker = box.querySelector('.cc-rc-field');
  const field = routeFields().find(f=>f.key===picker.value);
  if(!slot || !field){ if(slot) slot.innerHTML=''; return; }
  const now = _rcCurrent[box.dataset.route] || {};
  slot.innerHTML = `<label class="cc-rc-l">${escPend(D.shouldBe||'What should it say?')}</label>` + fieldWidget(field, now[field.key]);
}

/** Casts a season vote in the background (route-domain.md §8d): the reply says where it landed, or why not. */
function castVote(category, id){
  const body=new URLSearchParams();
  body.set('_token', window.CC_VOTE_TOKEN || ''); body.set('do', 'cast'); body.set('cat', category); body.set('id', String(id));
  return fetch(window.CC_VOTE_URL, {method:'POST', credentials:'same-origin',
    headers:{'X-Requested-With':'XMLHttpRequest','Accept':'application/json','Content-Type':'application/x-www-form-urlencoded'},
    body:body.toString()})
    .then(r=>r.json().then(j=>({ok:r.ok, j})))
    .then(({ok, j})=>{
      const voted = ok && j && j.voted;
      const already = !!(j && j.reason==='already_voted');
      if(voted || already) window.CC_MY_VOTES = (window.CC_MY_VOTES || []).concat(`${category}:${id}`);
      if(voted) return voteDoneHtml(j.message, j.ballot, j.link, escPend);
      if(already) return votedLinkHtml(`${window.CC_VOTE_URL}?cat=${encodeURIComponent(category)}&pick=${encodeURIComponent(String(id))}`, D.voted||'You voted for it · see your list', escPend);
      return `<span class="cc-osmcf-done cc-d-voted" role="status">${escPend((j && j.error) || D.osmFailed || 'That could not be sent, try again.')}</span>`;
    });
}

export function routeCommunityPanel(id, state, regionId, voteWords){
  const bikeL=I18N.bikes||{};
  const bikeOpts=CC_BIKES.map(b=>`<option value="${b}">${bikeL[b]||b}</option>`).join('');
  const bikePickOpts=`<option value="" selected disabled>${D.bikeTypePh||'Bike type…'}</option>`+bikeOpts;
  const reasonOpts=CC_REASONS.map(([v,l])=>`<option value="${escPend(v)}">${escPend(l)}</option>`).join('');
  const fieldOpts=routeFields().map(f=>`<option value="${escPend(f.key)}">${escPend(f.label)}</option>`).join('');
  // docs/specs/route-domain.md §8d: a verified route is voted for on the season ballot, picked there.
  const voteUrl = (window.CC_VOTING_LIVE && state==='verified') ? voteHref(window.CC_VOTE_URL, 'experience', id) : null;
  const voteBlock = !voteUrl ? ''
    : hasVoted(window.CC_MY_VOTES, 'quality-rides', id) ? votedLinkHtml(voteUrl, D.voted||'You voted for it · see your list', escPend)
    : voteLinkHtml(voteUrl, voteWords || D.voteRound || 'Vote for it for next season', escPend);
  const rideProgress = state==='unverified' ? `<span class="cc-rc-count" data-rc="rides">…</span>` : '';
  return `<div class="cc-rc" data-route="${id}" data-state="${state||''}">
    ${deskLink(id, regionId)}
    <div class="cc-rc-ride">
      <label class="cc-rc-l">${D.rodeThis||'I rode this'} ${rideProgress}</label>
      <div class="cc-rc-row"><select class="cc-rc-rbike">${bikePickOpts}</select>
        <button class="cc-rc-btn" data-rc-act="rode-it">✓ ${D.rodeThis||'I rode this'}</button></div>
    </div>
    ${voteBlock}
    <details class="cc-rc-suggest"><summary>${D.suggestCorrection||'Suggest a correction'}</summary>
      <select class="cc-rc-reason">${reasonOpts}</select>
      <div class="cc-rc-meta" data-rc-meta hidden>
        <label class="cc-rc-l">${D.whichDetail||'Which detail?'}</label>
        <select class="cc-rc-field">${fieldOpts}</select>
        <div data-rc-field-slot></div>
      </div>
      <div data-rc-marker>
        <button type="button" class="cc-rc-mark" data-rc-mark="${id}">✎ ${D.markParts||'Mark the part(s) on the map'}</button>
        <span class="cc-rc-marks" data-rc-marks></span>
      </div>
      <label class="cc-rc-l cc-rc-notel">${D.curatorNote||'Note for the curator (optional)'}</label>
      <textarea class="cc-rc-note" placeholder="${D.optionalDetail||'Optional detail…'}"></textarea>
      <button class="cc-rc-btn" data-rc-act="suggest">${D.send||'Send'}</button>
    </details>
    <a class="cc-d-act edit" href="/routes/${id}.gpx">⤓ ${D.downloadGpx||'Download GPX'}</a>
    <div class="cc-rc-login" hidden>${D.loginRate||'Log in to rate this route'} · <a href="/login">${I18N.login||'Log in'}</a></div>
  </div>`;
}

export function hydrateRouteCommunity(id){
  const box=document.querySelector(`.cc-rc[data-route="${id}"]`); if(!box) return;
  // The correction box follows its two pickers: which kind of correction, and
  // for a detail correction, which field (docs/specs/route-domain.md §7.1).
  const reason=box.querySelector('.cc-rc-reason'), field=box.querySelector('.cc-rc-field');
  if(reason) reason.addEventListener('change', ()=>paintRouteField(box));
  if(field) field.addEventListener('change', ()=>paintRouteField(box));
  paintRouteField(box);
  const segs=_pickSegs[id];
  if(segs && segs.length){
    const m=box.querySelector('[data-rc-marks]');
    if(m) m.textContent = tpl((segs.length===1?D.marksOne:D.marksMany)||`· {n} stretch${segs.length===1?'':'es'} marked`, {n:segs.length});
  }
  if(!window.CC_RIDECHECK){
    const l=box.querySelector('.cc-rc-login'); if(l) l.hidden=false;
    box.classList.add('cc-rc-anon');
    return;
  }
  fetch(`/routes/${id}/community`, {credentials:'same-origin', headers:{'Accept':'application/json'}})
    .then(r=>{ if(r.status===401||r.status===403){ box.querySelector('.cc-rc-login').hidden=false; box.classList.add('cc-rc-anon'); throw new Error('anon'); } if(!r.ok) throw new Error('community'); return r.json(); })
    .then(s=>{ _rcTokens[id]=s.token; paintRouteCommunity(box, s); })
    .catch(()=>{});
}

function paintRouteCommunity(box, s){
  const rides=box.querySelector('[data-rc="rides"]'); if(rides) rides.textContent=`· ${tpl(D.ridesProgress||'{n} of {m} to verify', {n:s.rideCount, m:s.threshold})}`;
  if(s.iRode){ const b=box.querySelector('[data-rc-act="rode-it"]'); if(b){ b.textContent=`✓ ${D.youRode||'You rode this'}`; b.disabled=true; } }
}

const CC_CF_STANCES={
  potability:[['potable',`✓ ${D.potable||'Potable'}`],['not_potable',`✗ ${D.notPotable||'Not potable'}`]],
  existence:[['exists',`✓ ${D.confirmHere||'Confirm it’s here'}`]],
  accuracy:[['exists',`✓ ${D.asDescribed||'Yes'}`],
            ['not_as_described',`✗ ${D.notAsDescribed||'No'}`]],
};
const CC_CF_NEGATIVE=new Set(['not_potable','not_as_described']);
export function hydrateItemConfirm(id){
  const box=document.querySelector(`.cc-cf[data-item="${id}"]`); if(!box) return;
  fetch(`/items/${id}/confirmations`, {credentials:'same-origin', headers:{'Accept':'application/json'}})
    .then(r=>{ if(!r.ok) throw new Error('confirm'); return r.json(); })
    .then(s=>paintItemConfirm(box, s))
    .catch(()=>{});
}
/* A fresh token from the GET snapshot, for postConfirm's one retry. Null when
   the snapshot carries none: the rider is signed out. */
function refreshConfirmToken(id){
  return fetch(`/items/${id}/confirmations`, {credentials:'same-origin', headers:{'Accept':'application/json'}})
    .then(r=>r.ok ? r.json() : {})
    .then(s=>{ if(s && s.token){ _cfTokens[id]=s.token; return s.token; } delete _cfTokens[id]; return null; })
    .catch(()=>null);
}
function paintItemConfirm(box, s){
  // Token lives on the GET snapshot, not the POST reply — cache it or a just-confirmed rider is told to log in.
  const id=box.getAttribute('data-item');
  if(s.token) _cfTokens[id]=s.token;
  const authed=!!_cfTokens[id];
  const defs=CC_CF_STANCES[s.stanceKind]||CC_CF_STANCES.existence;
  const heading = s.mine
    ? (s.stanceKind==='potability' ? (D.waterA||'Drinking water')
      : s.stanceKind==='accuracy' ? (D.surfaceCfA||'Surface')
      : (D.hereA||'Still here'))
    : (s.stanceKind==='potability' ? (D.waterQ||'Is the water drinkable?')
      : s.stanceKind==='accuracy' ? (D.surfaceCfQ||'Is it as described?')
      : (D.hereQ||'Is this still here?'));
  const btns=defs.map(([v,l])=>{
    const mine=s.mine===v?' is-mine':'';
    const primary=CC_CF_NEGATIVE.has(v)?'':' cf-yes';
    return `<button class="cc-cf-btn${primary}${mine}" data-cf-act="${v}"${authed?'':' disabled'}>${l}</button>`;
  }).join('');
  /* A curator's word settles the state on its own, so the tally names that
     witness instead of counting heads (owner 2026-09-10). The count still
     shows when riders stand behind it too: the curator is the stronger
     evidence, not the only evidence. */
  const tally = !s.total ? ''
    : s.byCurator
      ? (s.total === 1
          ? (D.confirmedCurator || 'A curator confirmed')
          : tpl(D.confirmedCuratorMany || '{n} confirmed, one a curator', {n: s.total}))
      : tpl((s.total===1?D.confirmedOne:D.confirmedMany) || `{n} rider${s.total===1?'':'s'} confirmed`, {n: s.total});
  const total = tally ? `<span class="cc-cf-total">· ${tally}</span>` : '';
  const mineLabel = s.mine
    ? (defs.find(([v])=>v===s.mine)||[])[1] || s.mine
    : '';
  const question = s.stanceKind==='potability' ? (D.waterQ||'Is the water drinkable?')
    : s.stanceKind==='accuracy' ? (D.surfaceCfQ||'Is it as described?')
    : (D.hereQ||'Is this still here?');
  const yours = s.mine
    ? `<div class="cc-cf-yours">${tpl(
        (s.mineSource === 'form' ? D.youAnsweredOnForm : D.youConfirmed)
          || (s.mineSource === 'form' ? 'You answered: {a} — when you added this place' : 'You answered: {a}'),
        {a:mineLabel})}</div>`
    : '';
  const useEdit = (s.mine && CC_CF_NEGATIVE.has(s.mine))
    ? `<div class="cc-cf-use-edit"><span>${D.cfUseEditQ||'Something changed?'}</span><span>${D.cfUseEdit||'Use ✎ Edit this item to correct the record.'}</span></div>`
    : '';
  box.querySelector('[data-cf-body]').innerHTML = s.mine
    ? `<div class="cc-cf-h">${heading} ${total}</div>
       <button type="button" class="cc-cf-change" data-cf-change>${escPend(tpl(D.changeAnswer||'Change my answer to “{q}”', {q: question}))}</button>
       <div class="cc-cf-more" hidden>${yours}<div class="cc-cf-row">${btns}</div></div>${useEdit}`
    : `<div class="cc-cf-h">${heading} ${total}</div><div class="cc-cf-row">${btns}</div>`;
  box.querySelector('.cc-cf-login').hidden = authed;
}

function warnPick(sel, msg){ if(sel){ sel.classList.add('cc-rc-invalid'); sel.focus(); } mapToast(msg); }
function rcPost(box, act){
  const id=box.dataset.route, token=_rcTokens[id];
  if(!token){ mapToast(D.toastLoginRate||'Please log in to rate routes.'); return; }
  const body=new URLSearchParams(); body.set('_token', token);
  if(act==='rode-it'){
    const sel=box.querySelector('.cc-rc-rbike');
    if(!sel.value){ warnPick(sel, D.pickBikeRode||'Pick the bike type you rode it on first.'); return; }
    body.set('bike_type', sel.value);
  }
  if(act==='suggest'){
    const reason=box.querySelector('.cc-rc-reason').value;
    body.set('reason', reason);
    // The note is the rider's word to the curator, not route content: the
    // public "Note for riders" is one of the fields below.
    body.set('note', box.querySelector('.cc-rc-note').value);
    if(reason==='metadata'){
      const picker=box.querySelector('.cc-rc-field');
      if(!picker || !picker.value){ warnPick(picker, D.pickDetail||'Pick the detail you want changed first.'); return; }
      body.set('field', picker.value);
      const chips=box.querySelectorAll('.cc-rc-chips input:checked');
      const val=box.querySelector('.cc-rc-val');
      if(box.querySelector('.cc-rc-chips')) chips.forEach(c=>body.append('value[]', c.value));
      else if(val) body.set('value', val.value);
    } else {
      const segs=_pickSegs[id]; if(segs && segs.length) body.set('segments', JSON.stringify(segs));
    }
  }
  box.querySelectorAll('.cc-rc-btn').forEach(b=>b.disabled=true);
  fetch(`/routes/${id}/${act}`, {method:'POST', credentials:'same-origin',
    headers:{'X-Requested-With':'XMLHttpRequest','Accept':'application/json','Content-Type':'application/x-www-form-urlencoded'}, body:body.toString()})
    .then(r=>{ if(!r.ok) throw new Error(String(r.status)); return r.json(); })
    .then(s=>{
      box.querySelectorAll('.cc-rc-btn').forEach(b=>b.disabled=false);
      if(act==='suggest'){ delete _pickSegs[id]; const m=box.querySelector('[data-rc-marks]'); if(m) m.textContent=''; mapToast(D.toastCurator||'Thanks — a curator will review it.'); box.querySelector('.cc-rc-suggest').open=false; box.querySelector('.cc-rc-note').value=''; return; }
      paintRouteCommunity(box, s);
      if(act==='rode-it' && s.state==='verified' && box.dataset.state==='unverified'){ mapToast(D.toastVerified||'Verified — thanks for confirming this route!'); box.dataset.state='verified'; }
      else mapToast(D.toastRecorded||'Recorded — thanks!');
    })
    .catch(err=>{ box.querySelectorAll('.cc-rc-btn').forEach(b=>b.disabled=false); mapToast(err.message==='429'?(D.toastLimit||'Daily limit reached — try again tomorrow.'):(D.toastErr||'Could not record that — please try again.')); });
}

function hidePendingPin(id){
  const layer=layerByKey.pending; if(!layer) return;
  layer.features=layer.features.filter(f=>!(f.pending && String(f.pending.id)===String(id)));
  dropPendingFromSearch(id);
  render();
}

let _modToken;
function moderationToken(){
  if(_modToken) return _modToken;
  _modToken = window.CC_MOD_TOKEN
    ? Promise.resolve(window.CC_MOD_TOKEN)
    : Promise.reject(new Error('moderation token not available'));
  return _modToken;
}
export function submitModeration(btn){
  const box=btn.closest('.cc-mod'); if(!box) return;
  const id=box.dataset.id, decision=btn.dataset.decision;
  const noteEl=box.querySelector('.cc-mod-note');
  const note=(noteEl||{}).value||'';
  if('needs_info'===decision && !note.trim()){
    if(noteEl){ noteEl.classList.add('cc-mod-invalid'); noteEl.focus(); }
    mapToast(D.needsInfoNote||'Ask the rider what you need to know — a needs-info with no question tells them nothing.', {center:true});
    return;
  }
  // docs/specs/photo-uploads.md §5c — per-photo decisions ride the same decide POST.
  const rejected = Array.prototype.slice
    .call(box.querySelectorAll('.cc-mod-photo-cb'))
    .filter(cb => !cb.checked)
    .map(cb => cb.dataset.media);
  box.querySelectorAll('.cc-mod-btn').forEach(b=>b.disabled=true);
  moderationToken().then(token=>{
    const body=new URLSearchParams();
    body.set('moderation_decision[submission_id]', id);
    body.set('moderation_decision[decision]', decision);
    body.set('moderation_decision[note]', note);
    const alsoCb=box.querySelector('.cc-mod-confirm-cb');
    if(alsoCb && alsoCb.checked && decision==='approve') body.set('moderation_decision[and_confirm]', '1');
    body.set('moderation_decision[media_reject]', JSON.stringify(rejected));
    body.set('moderation_decision[_token]', token);
    return fetch('/moderate/decide', { method:'POST', credentials:'same-origin',
      headers:{'X-Requested-With':'XMLHttpRequest','Accept':'application/json','Content-Type':'application/x-www-form-urlencoded'},
      body:body.toString() });
  })
    .then(r=>{
      if(r.ok) return r.json();
      // A 422 names why (ModerateController::decide): show that, not "try again".
      return r.json().catch(()=>({})).then(j=>{ throw Object.assign(new Error('decide'), {code: j && j.error, text: j && j.message}); });
    })
    .then(res=>{
      hidePendingPin(id); closeDrawer();
      try {
        if (typeof BroadcastChannel === 'function') {
          const ch = new BroadcastChannel('cc-moderation');
          ch.postMessage({ decided: Number(id), decision });
          ch.close();
        }
      } catch (e) { /* no BroadcastChannel: keep old behaviour */ }
      let reopen = null;
      /* The OSM refs the approved place claims: OpenStreetMap's own line or pin under it goes at once, as after a
         reload (catalog-load.js CC_CURATED_REFS). The filters read the list when the layers below are applied again. */
      if(res.item && Array.isArray(res.item.refs) && res.item.refs.length){
        const held = new Set(window.CC_CURATED_REFS || []);
        res.item.refs.forEach(r => held.add(r));
        window.CC_CURATED_REFS = Array.from(held);
        updateCoverageScopeFilter();
      }
      if(res.item && res.item.feature && LETTER_KEY[res.item.letter]){
        const key = LETTER_KEY[res.item.letter];
        addCuratedFeature(key, res.item.feature);
        const p = res.item.feature.properties || {};
        const g = (res.item.feature.geometry||{}).coordinates || [];
        reopen = () => openDrawer(layerByKey[key], osmDrawer(layerByKey[key], p, [g[1], g[0]], p.src));
      } else if(res.item && res.item.segment){
        /* An approved road stretch joins the surface layer at once, as a reload would draw it: the pending line is
           gone with the drawer, and without this the road vanished until a hard refresh. */
        const seg = res.item.segment;
        if(!window.CC_SURFACE) window.CC_SURFACE = { segments: [] };
        const list = window.CC_SURFACE.segments || (window.CC_SURFACE.segments = []);
        const at = list.findIndex(x => String(x.id) === String(seg.id));
        if(at >= 0) list[at] = seg; else list.push(seg);
        if(typeof window.__ccApplySurface === 'function') window.__ccApplySurface();
        const lyr = layerByKey['surface'];
        const f = lyr && (lyr.features||[]).find(x => String(x.id) === String(seg.id));
        if(f) reopen = () => openDrawer(lyr, f);
      } else if(res.item && res.item.climb){
        const lyr = layerByKey['climbs'];
        if(lyr){
          const at = (lyr.features||[]).findIndex(f => String(f.id) === String(res.item.climb.id));
          if(at >= 0) lyr.features[at] = res.item.climb; else lyr.features.push(res.item.climb);
          render();
          reopen = () => openDrawer(lyr, res.item.climb);
        }
      }
      if(reopen) setTimeout(reopen, 0);
      mapToast('needs_info'===decision
        ? tpl(D.decisionAsked||'Question sent to the rider · {ref} — it leaves the map until they answer, and waits in the desk queue.', {ref:res.reference})
        : tpl(D.decisionRecorded||'Decision recorded ({d}) · {ref}', {d:decision.replace('_',' '), ref:res.reference}),
        {center:true});
    })
    .catch(err=>{
      _modToken=undefined; box.querySelectorAll('.cc-mod-btn').forEach(b=>b.disabled=false);
      const code = err && err.code;
      if('osm_unanswered'===code){
        // catalog-data-model.md §5b — the question is right here; point at it.
        const q=box.querySelector('.cc-mod-osm[data-osm-state="open"]');
        if(q){ q.classList.add('cc-mod-invalid'); const first=q.querySelector('.cc-mod-osm-opt'); if(first) first.focus(); }
        mapToast(D.osmUnanswered||'Link this place to OSM, or record that it has no OSM counterpart, before approving it.', {center:true});
        return;
      }
      if('text_credit_undecided'===code){
        // moderation-and-contribution.md §3.1b - the credit is decided on the text's form.
        mapToast(D.textCreditUndecided||'Approve this text on its form (✎): choose there whether the Wikipedia credit stays.', {center:true});
        return;
      }
      if('text_links_unconfirmed'===code){
        // moderation-and-contribution.md §3.1c - links that are not plainly fine are confirmed on the text's form.
        mapToast(D.textLinksUnconfirmed||'Approve this text on its form (✎): confirm there that you opened the links that are not marked OK.', {center:true});
        return;
      }
      if('needs_info_note_required'===code){
        mapToast(D.needsInfoNote||'Ask the rider what you need to know — a needs-info with no question tells them nothing.', {center:true});
        return;
      }
      if('reject_note_required'===code){
        // content-reports.md §7 - the note is the reason the rider is sent; the server words it.
        if(noteEl){ noteEl.classList.add('cc-mod-invalid'); noteEl.focus(); }
        mapToast(err.text||D.decisionErr||'Could not record the decision.', {center:true});
        return;
      }
      mapToast(D.decisionErr||'Could not record the decision — please try again.', {center:true});
    });
}

/* The OSM question on a new place, answered where the place is approved
   (catalog-data-model.md §5b). Same endpoint as the queue card's chip; the
   answered chip replaces the question in place, and the pending feature is
   updated so reopening the drawer shows the answer, not the question again. */
export function answerOsm(btn){
  const box=btn.closest('.cc-mod'); if(!box) return;
  const q=btn.closest('.cc-mod-osm'); if(!q) return;
  const id=box.dataset.id, ref=btn.getAttribute('data-osm-answer')||'';
  const token=window.CC_OSM_TOKEN;
  if(!token){ mapToast(D.decisionErr||'Could not record the decision — please try again.', {center:true}); return; }
  q.querySelectorAll('.cc-mod-osm-opt').forEach(b=>b.disabled=true);
  const body=new URLSearchParams();
  body.set('submission_id', id); body.set('ref', ref); body.set('_token', token);
  fetch('/moderate/osm-answer', { method:'POST', credentials:'same-origin',
    headers:{'X-Requested-With':'XMLHttpRequest','Accept':'application/json','Content-Type':'application/x-www-form-urlencoded'},
    body:body.toString() })
    .then(r=>{
      if(r.ok) return r.json();
      return r.json().catch(()=>({})).then(j=>{ throw Object.assign(new Error('osm'), {code: j && j.error}); });
    })
    .then(res=>{
      const state = res && res.state, answered = res && res.ref ? res.ref : null;
      q.outerHTML = osmAnsweredHtml(state, answered, D);
      const layer=layerByKey.pending;
      const f=layer && (layer.features||[]).find(x=>x.pending && String(x.pending.id)===String(id));
      if(f) f.pending.osm = {state, ref: answered, candidates: []};
      mapToast('linked'===state ? (D.osmAnsweredLinked||'Linked. The place now names its OSM object.') : (D.osmAnsweredNone||'Recorded: this place has no OSM counterpart.'), {center:true});
    })
    .catch(err=>{
      q.querySelectorAll('.cc-mod-osm-opt').forEach(b=>b.disabled=false);
      const code = err && err.code;
      mapToast('ref_taken'===code ? (D.osmRefTaken||'Another served place already claims that OSM object. Resolve the duplicate first.')
        : 'bad_ref'===code ? (D.osmBadRef||'That is not an OSM object we can link.')
        : (D.decisionErr||'Could not record the decision — please try again.'), {center:true});
    });
}
let _pendingShape = null;
export function setPendingShape(shape){ _pendingShape = shape || null; }

export function initCommunity(){
    // Delegated: the drawer body is re-rendered often; per-element listeners do not survive.
    document.addEventListener('click', e=>{
      const t=e.target.closest('[data-cf-change]'); if(!t) return;
      const more=t.parentElement.querySelector('.cc-cf-more'); if(more) more.hidden=false;
      t.hidden=true;
    });
    document.addEventListener('click', e=>{
      const btn=e.target.closest('[data-cf-act]'); if(!btn) return;
      const box=btn.closest('.cc-cf'); if(!box) return;
      const id=box.getAttribute('data-item'), token=_cfTokens[id];
      if(!token){ mapToast(D.osmLogin||'Please log in to confirm.'); return; }
      box.querySelectorAll('.cc-cf-btn').forEach(b=>b.disabled=true);
      postConfirm({id, stance:btn.getAttribute('data-cf-act'), token, fetch:(u,i)=>fetch(u,i), refreshToken:refreshConfirmToken})
        .then(out=>{
          if(out.ok){
            paintItemConfirm(box, out.data);
            if(out.data && out.data.verified) markItemVerified(id);
            mapToast(D.toastThanks||'Thanks — recorded.', {center:true});
            return;
          }
          box.querySelectorAll('.cc-cf-btn').forEach(b=>b.disabled=false);
          mapToast(out.reason==='login' ? (D.osmLogin||'Please log in to confirm.') : (D.toastErr||'Could not record that — please try again.'));
        });
    });
    document.addEventListener('click', e=>{
      const btn=e.target.closest('[data-vote-cast]'); if(!btn || btn.disabled) return;
      btn.disabled=true;
      castVote(btn.getAttribute('data-vote-cat'), btn.getAttribute('data-vote-id'))
        .then(html=>{ btn.outerHTML = html; })
        .catch(()=>{ btn.disabled=false; mapToast(D.osmFailed||'That could not be sent, try again.'); });
    });
    document.addEventListener('click', e=>{
      const btn=e.target.closest('[data-osm-stance]'); if(!btn) return;
      const box=btn.closest('.cc-osmcf'); if(!box) return;
      const ref=box.getAttribute('data-osm-ref');
      const itemId=box.getAttribute('data-item-cond');
      const voteBtn=box.querySelector('[data-osm-vote]');
      const voteWords=voteBtn ? voteBtn.textContent.replace(/^▲\s*/, '') : '';
      const wantsVote=btn.hasAttribute('data-osm-vote');
      const url=itemId ? `/items/${encodeURIComponent(itemId)}/condition` : '/osm/confirm';
      const token = window.CC_CONFIRM_TOKEN;
      if(!token){ mapToast(D.toastLoginConfirm||'Please log in to confirm.'); return; }
      box.querySelectorAll('.cc-d-act').forEach(b=>b.disabled=true);
      const body=new URLSearchParams();
      body.set('_token', token); body.set('stance', btn.getAttribute('data-osm-stance'));
      if(!itemId) body.set('ref', ref);
      fetch(url, {method:'POST', credentials:'same-origin',
        headers:{'X-Requested-With':'XMLHttpRequest','Accept':'application/json','Content-Type':'application/x-www-form-urlencoded'},
        body:body.toString()})
        .then(r=>r.json().then(j=>({ok:r.ok, status:r.status, j})))
        .then(({ok, status, j})=>{
          if(ok || 409===status){
            // A curator's own tap applied at once (moderation-and-contribution.md
            // §1.6): say so, and draw the served pin the reply carries.
            const applied = ok && j && j.applied;
            const props = applied && j.item && j.item.feature ? j.item.feature.properties : null;
            const cat = props && voteWords ? voteCategory(LETTER_KEY[j.item.letter]) : null;
            const canVote = !!(cat && voteHref(window.CC_VOTE_URL, LETTER_KEY[j.item.letter], props.id) && window.CC_VOTE_TOKEN);
            if(wantsVote && canVote){
              castVote(cat, props.id)
                .then(html=>{ box.innerHTML = html; })
                .catch(()=>{ box.innerHTML=`<span class="cc-osmcf-done">${escPend(D.osmFailed||'That could not be sent, try again.')}</span>`; });
              return;
            }
            box.innerHTML=`<span class="cc-osmcf-done">${
              409===status ? (D.osmAlready||'Already sent — a curator is looking at it.')
              : applied ? (j.verified ? (D.osmAppliedVerified||'On the map, confirmed by you.') : (D.osmApplied||'On the map. Nobody has confirmed it yet.'))
              : (D.osmSent||'Thanks, a curator will review it.')}</span>`
              + (canVote ? voteCastButtonHtml(cat, props.id, voteWords, escPend) : '');
            if(applied && j.item && j.item.feature && LETTER_KEY[j.item.letter]){
              addCuratedFeature(LETTER_KEY[j.item.letter], j.item.feature);
            }
            return;
          }
          throw new Error(String(status));
        })
        .catch(()=>{ box.querySelectorAll('.cc-d-act').forEach(b=>b.disabled=false);
                     mapToast(D.osmFailed||'That could not be sent — try again.'); });
    });
    document.addEventListener('click', e=>{
      const btn=e.target.closest('[data-rc-act]'); if(!btn) return;
      const box=btn.closest('.cc-rc'); if(!box) return;
      rcPost(box, btn.dataset.rcAct);
    });
    document.addEventListener('click', e=>{
      const btn=e.target.closest('.cc-mod-btn'); if(!btn) return;
      // A link (a text's Approve, which opens its form) follows its href.
      if(btn.disabled || !btn.dataset.decision) return;
      submitModeration(btn);
    });
    document.addEventListener('click', e=>{
      const btn=e.target.closest('[data-osm-answer]'); if(!btn || btn.disabled) return;
      answerOsm(btn);
    });
    document.addEventListener('click', e=>{
      const btn=e.target.closest('.cc-shape-btn'); if(!btn || btn.disabled) return;
      const box=btn.closest('.cc-mod'); if(!box) return;
      const side=btn.dataset.shapeSide;
      const shape=_pendingShape;
      if(!shape) return;
      box.querySelectorAll('.cc-shape-btn').forEach(b=>{
        const on = b === btn;
        b.classList.toggle('on', on);
        b.setAttribute('aria-pressed', on ? 'true' : 'false');
      });
      showPendingShape(shape, side);
      renderPendingContext(side);
      box.classList.toggle('is-before', side === 'before');
    });
    document.addEventListener('change', e=>{ const s=e.target.closest('.cc-rc-invalid'); if(s) s.classList.remove('cc-rc-invalid'); });
    document.addEventListener('input', e=>{ const n=e.target.closest('.cc-mod-note.cc-mod-invalid'); if(n && n.value.trim()) n.classList.remove('cc-mod-invalid'); });
}

export function initCuratorKeys(){
    // A/R arms Approve/Reject and focuses the note; Enter in the note submits. Never on Ctrl/Cmd/Alt.
    document.addEventListener('keydown', e=>{
      if(e.ctrlKey||e.metaKey||e.altKey) return;
      const t=e.target;
      const box=document.querySelector('#drawer.open .cc-mod'); if(!box) return;
      if(t && (t.tagName==='INPUT'||t.tagName==='TEXTAREA'||t.tagName==='SELECT'||t.isContentEditable)){
        if(e.key==='Enter' && !e.shiftKey && t.classList && t.classList.contains('cc-mod-note')){
          const armed=box.querySelector('.cc-mod-btn.armed');
          if(armed){ e.preventDefault(); armed.click(); }
        }
        return;
      }
      const arm=cls=>{
        const b=box.querySelector('.cc-mod-btn.'+cls); if(!b) return;
        box.querySelectorAll('.cc-mod-btn').forEach(x=>x.classList.toggle('armed', x===b));
        const n=box.querySelector('.cc-mod-note'); if(n) n.focus();
      };
      if(e.key==='a'||e.key==='A'){ e.preventDefault(); arm('approve'); }
      if(e.key==='r'||e.key==='R'){ e.preventDefault(); arm('reject'); }
    });
}
