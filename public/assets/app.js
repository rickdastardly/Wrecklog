/* Wrecklog front end. Hash routes (#/kill/123, #/character/456 …), data from api.php, 3D from viewer.js. */
'use strict';
(() => {
/* ---------- helpers ---------- */
const $ = (s, r = document) => r.querySelector(s), $$ = (s, r = document) => [...r.querySelectorAll(s)];
/* Page addresses. Pages live at clean addresses (…/kill/123), so a link copied from the address bar shows a proper
   preview in Discord: the server sees the whole address and describes the page (index.php). Links inside the site are
   still written #/kill/123: a click on one is caught below and goes to the clean address without loading the page again,
   and an old #/ link anyone saved or shared still opens the right page (cleanUrl tidies the address). BASE is the
   site's folder (<base> in index.php), ROUTE() the page within it ("/kill/123?x=1") and HASH() the same as "#/kill/…". */
const BASE = (document.querySelector('base')?.getAttribute('href') || '/').replace(/\/?$/, '/');
const ROUTE = () => location.hash.startsWith('#/') ? location.hash.slice(1) : '/' + location.pathname.slice(Math.min(location.pathname.length, BASE.length)).replace(/^\/+/, '') + location.search;
const HASH = () => '#' + ROUTE();
// (a server that can't send clean addresses to index.php, data-clean in index.php, keeps the #/ ones)
const CLEAN = document.body.dataset.clean === '1';
const urlOf = r => BASE + (CLEAN ? '' : '#/') + String(r).replace(/^#?\/?/, '');
function setUrl(r, push = false, state = null) { try { history[push ? 'pushState' : 'replaceState'](push ? state : history.state, '', urlOf(r)); } catch (x) {} }
function cleanUrl() { if (CLEAN && location.hash.startsWith('#/')) setUrl(location.hash); }
/** Go to a page: '#/kill/123' or '/kill/123'. replace: instead of adding to the back button's list. */
function goTo(r, replace = false) {
  if (urlOf(r) !== location.pathname + location.search + location.hash) setUrl(r, !replace);
  dispatchEvent(new HashChangeEvent('hashchange'));
}
// browser dialogs speak the visitor's language too (L10T is in the languages section below)
const confirm = s => window.confirm(L10T(s)), alert = s => window.alert(L10T(s)), prompt = (s, v) => window.prompt(L10T(s), v);
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
const isk = v => { v = +v || 0; return v >= 1e12 ? (v / 1e12).toFixed(2) + 't' : v >= 1e9 ? (v / 1e9).toFixed(2) + 'b' : v >= 1e6 ? (v / 1e6).toFixed(2) + 'm' : v >= 1e3 ? (v / 1e3).toFixed(1) + 'k' : v.toFixed(0) };
const n0 = v => (+v || 0).toLocaleString('en');
const SECC = ['#ca6a9f', '#d76969', '#ef5257', '#ee571c', '#dc6d07', '#f3fd82', '#71e554', '#60dba3', '#4ecef8', '#399aeb', '#4d8be6'];
const secR = s => s > 0 && s < .05 ? .1 : Math.round(s * 10) / 10;
const secC = s => SECC[Math.max(0, Math.min(10, Math.round(secR(s) * 10)))];
const secT = s => secR(s).toFixed(1);
const secH = sy => sy ? `<span class="sec" style="color:${secC(sy.sec)}">${secT(sy.sec)}</span> <a href="#/system/${sy.id}">${esc(sy.name)}</a>` : '?';
/* times show in EVE time (UTC) unless the visitor chose their own time in Display settings */
const LOCALT = () => document.documentElement.dataset.tz === 'local';
const p2 = n => String(n).padStart(2, '0');
const tUTC = t => new Date(t * 1000).toISOString().slice(0, 16).replace('T', ' ');
const tEVE = t => { if (!LOCALT()) return tUTC(t); const d = new Date(t * 1000); return `${d.getFullYear()}-${p2(d.getMonth() + 1)}-${p2(d.getDate())} ${p2(d.getHours())}:${p2(d.getMinutes())}`; };
const hm = t => tEVE(t).slice(11, 16);
const hmU = t => tUTC(t).slice(11, 16);
const TZ = () => LOCALT() ? 'local' : 'EVE';
/* the visitor's language (picked in the page head); "5m ago" and the like come from the browser's own wording for it */
const LANG = document.documentElement.lang || 'en';
const LOC = LANG === 'en' ? 'en-GB' : LANG;   // dates are written the visitor's way: "Thursday, 1 October", "1. Oktober", "10月1日"
const RTF = LANG !== 'en' && window.Intl && Intl.RelativeTimeFormat ? new Intl.RelativeTimeFormat(LANG, {numeric: 'auto', style: 'narrow'}) : null;
const ago = t => {
  const d = (Date.now() / 1000 - t) / 60;
  if (RTF) return d < 1 ? RTF.format(0, 'second') : d < 60 ? RTF.format(-Math.round(d), 'minute') : d < 1440 ? RTF.format(-Math.round(d / 60), 'hour') : RTF.format(-Math.round(d / 1440), 'day');
  return d < 1 ? 'just now' : d < 60 ? Math.round(d) + 'm ago' : d < 1440 ? Math.round(d / 60) + 'h ago' : Math.round(d / 1440) + 'd ago';
};
const IMG = 'https://images.evetech.net';
const pic = {
  character: (id, s = 64) => `${IMG}/characters/${id}/portrait?size=${s}`,
  corporation: (id, s = 64) => `${IMG}/corporations/${id}/logo?size=${s}`,
  alliance: (id, s = 64) => `${IMG}/alliances/${id}/logo?size=${s}`,
  render: (id, s = 128) => `${IMG}/types/${id}/render?size=${s}`,
  icon: (id, s = 64) => `${IMG}/types/${id}/icon?size=${s}`,
};
const im = (src, s, alt = '', cls = '') => `<img${cls ? ` class="${cls}"` : ''} src="${src}" width="${s}" height="${s}" alt="${esc(alt)}" loading="lazy" decoding="async">`;
// (pictures that fail to load are hidden by a listener in the page head, which also catches the header's own icon)
// kill lists use CCP's in-game ship icons, as zKillboard does; renders are kept for the big cards and the kill page
const shipImg = (id, s = 52) => id ? im(pic.icon(id, 64), s, '', 'th') : `<span class="th thg" style="width:${s}px;height:${s}px"></span>`;
const ent = (r, kind) => r ? `<a href="#/${kind}/${r.id}">${esc(r.name)}</a>` : '';
const org = (c, a) => [ent(c, 'corporation'), ent(a, 'alliance')].filter(Boolean).join(' · ');
const catKind = c => ({character: 'character', corporation: 'corporation', alliance: 'alliance'}[c] || c);
const main = () => $('#main');
let MYTH = null;   // the themes a visitor can pick for themselves (theme_choices in supporters.php)
let ME = null, CSRF = '', SITE = 'Wrecklog', SSO = true, VERSION = '', COMMIT = '', HOSTED_ON = false, BME = null;
// on a hosted board (stemp.gurista.co.uk) the page says whose board it is
const HOSTED = document.body.dataset.site ? JSON.parse(document.body.dataset.site) : null;

/* Reads that don't change from one second to the next are kept for a short while (seconds), so going back to a page,
   or opening one a panel already asked for, is instant instead of another trip to the server. Any change (POST) or
   history pull empties it. */
const API_TTL = {front: 15, since: 60, my_week: 60, kill: 60, entity: 30, intel: 60, entity_kills: 30, months: 120, leaderboard: 60, entity_tops: 60, summary: 120, facts: 120,
  calendar: 120, statbox: 60, campaigns: 30, campaign: 30, camp_kills: 30, wars: 60, war: 60, war_kills: 60, entity_wars: 60, compare: 60, trophies: 120,
  ranks: 60, battles: 30, battle: 30, where: 60, report: 120, wrapped: 300, search: 60, item: 120, fits: 120};
const apiCache = new Map();
const APIV = (() => { try { return new URL(document.currentScript.src).searchParams.get('v') || ''; } catch (e) { return ''; } })();
async function api(a, p = {}) {
  // logged in: a different address from the logged-out one, so Cloudflare's shared copy (see EDGE_TTL in api.php) is never used for it
  // v: this release's asset version, so a copy Cloudflare kept from before an update is never used after it
  const q = new URLSearchParams({a, ...p, ...(ME || BME ? {u: 1} : {}), ...(APIV ? {v: APIV} : {})}), key = q.toString(), ttl = API_TTL[a];
  if (a === 'pull') apiCache.clear();
  if (ttl) { const c = apiCache.get(key); if (c && performance.now() - c.t < ttl * 1000) return JSON.parse(await c.p); }
  const go = (async () => {
    // {pending: true}: a big corp or alliance seen for the first time, worked out in the background; ask again shortly
    for (let tries = 0; ; tries++) {
      const r = await fetch('api.php?' + q, {credentials: 'same-origin'});
      const txt = await r.text(); let j;
      try { j = JSON.parse(txt); } catch (e) { j = {error: 'The server sent something unexpected.'}; }
      if (!r.ok || j.error) throw Object.assign(new Error(j.error || 'Request failed'), {status: r.status});
      if (!j || !j.pending) return txt;
      if (tries >= 90) throw new Error('This is taking longer than usual. Try again in a minute.');
      await new Promise(res => setTimeout(res, 2000));
    }
  })();
  if (ttl) { apiCache.set(key, {t: performance.now(), p: go}); go.catch(() => apiCache.delete(key)); if (apiCache.size > 120) apiCache.delete(apiCache.keys().next().value); }
  return JSON.parse(await go);
}
async function post(a, body) {
  if (typeof killPre !== 'undefined') killPre.clear();
  apiCache.clear();
  const r = await fetch('api.php?a=' + a, {method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/json', 'X-CSRF': CSRF}, body: JSON.stringify(body)});
  const j = await r.json().catch(() => ({error: 'The server sent something unexpected.'}));
  if (!r.ok || j.error) throw new Error(j.error || 'Request failed');
  return j;
}
const errBox = e => `<div class="wrap"><div class="flash err" style="margin-top:20px">${esc(e.message || e)}</div></div>`;
// links that unfurl in Discord and Slack: share.php describes the page, then forwards to it
const shareUrl = (kind, hash = HASH()) => location.origin + urlOf(hash);   // index.php describes any page for Discord and Slack
const loginHref = () => 'login.php?next=' + encodeURIComponent(HASH());
const ssoBtn = (label = 'Log in with EVE Online') => SSO ? `<a class="sso" href="${loginHref()}"><img src="https://web.ccpgamescdn.com/eveonlineassets/developers/eve-sso-login-black-small.png" alt="${esc(label)}" height="30" data-fb="${esc(label)}"></a>` : '<span class="sub">EVE login is not configured on this server yet.</span>';

/* ---------- kill rows ---------- */
// ISK tiers: colour of the value, and a thin bar under the row on a log scale from 1m to 10t
const tierOf = v => v >= 1e10 ? 3 : v >= 1e9 ? 2 : v >= 1e8 ? 1 : 0;
const magW = v => Math.max(0, Math.min(100, (Math.log10(Math.max(1, v)) - 6) / 7 * 100));
function krow(k) {
  const cls = k.loss === true ? ' loss' : k.loss === false ? '' : ' neu';
  const vc = k.v.char, who = vc || k.v.corp;
  const tags = [k.solo ? 'Solo' : '', k.npc ? 'NPC' : '', k.public ? '' : '<span class="private">Private</span>'].filter(Boolean);
  return `<a class="krow${cls}${k.public ? '' : ' priv'} t${tierOf(k.value)}" href="#/kill/${k.id}" data-id="${k.id}">
  <div class="thumb">${shipImg(k.ship.id)}</div>
  <div><div class="s">${esc(k.ship.name)}</div><div class="t">${esc(k.ship.group)}${tags.length ? ' · ' + tags.join(' · ') : ''}</div></div>
  <div class="who2">${vc ? im(pic.character(vc.id, 64), 36) : k.v.corp ? im(pic.corporation(k.v.corp.id, 64), 36) : '<span class="ph0"></span>'}<div><div class="s nm">${esc(who ? who.name : 'Unknown')}</div><div class="t">${vc ? esc(k.v.corp?.name || '') : ''}${k.v.ally ? (vc ? ' · ' : '') + esc(k.v.ally.name) : ''}</div></div></div>
  <div><div class="t"><span class="sec" style="color:${k.sys ? secC(k.sys.sec) : ''}">${k.sys ? secT(k.sys.sec) : ''}</span> <span class="sy">${esc(k.sys?.name || '')}</span> · ${esc(k.sys?.region || '')}</div><div class="t">${k.fb.char ? esc(k.fb.char.name) : 'NPC'}${k.n > 1 ? ` <span class="nn">+${k.n - 1}</span>` : ''}</div></div>
  <div class="v"><b class="num">${isk(k.value)}</b><div class="t">${k.loss === true ? '<span class="lt">Loss<span class="ltd"> · </span></span>' : ''}${tEVE(k.t).slice(5)}</div></div><i class="mag" style="width:${magW(k.value).toFixed(1)}%"></i></a>`;
}
const filtBar = (cur, opts = [['', 'All'], ['pvp', 'No NPC'], ['solo', 'Solo'], ['big', '1b+'], ['hs', 'High'], ['ls', 'Low'], ['ns', 'Null'], ['wh', 'W-space']]) => opts.map(([f, l]) => `<button class="btn" data-f="${f}" aria-pressed="${cur === f}">${l}</button>`).join('');

/** A paged kill list. fetcher(before, filter) → rows */
function killList(host, fetcher, opts = {}) {
  let filter = opts.filter || '', last = 0, busy = false, lastDay = '';
  host.innerHTML = `${opts.noFilter ? '' : `<div class="filt" role="group" aria-label="Filter">${filtBar(filter)}</div>`}<div class="pn"><div class="ph">${opts.title || 'Killmails'}<span class="sp"></span>${opts.extra || ''}</div><div class="kl"></div><div class="more"><button class="btn" type="button">Load more</button></div></div>`;
  const list = $('.kl', host), more = $('.more', host);
  const load = async reset => {
    if (busy) return; busy = true;
    if (reset) { last = 0; lastDay = ''; list.innerHTML = '<p class="empty">Loading…</p>'; }
    try {
      const rows = await fetcher(last, filter);
      if (reset) list.innerHTML = '';
      list.insertAdjacentHTML('beforeend', rows.map(r => { const d = dayOf(r.t); const h = !lastDay || d < lastDay ? `<div class="dayh">${dayLbl(r.t)}</div>` : ''; if (!lastDay || d < lastDay) lastDay = d; return h + krow(r); }).join(''));
      if (rows.length) last = rows[rows.length - 1].id;
      more.hidden = rows.length < 50;
      if (reset && !rows.length) list.innerHTML = `<p class="empty">${opts.empty || 'No killmails yet.'}</p>`;
    } catch (e) { list.innerHTML = `<p class="empty">${esc(e.message)}</p>`; }
    busy = false;
  };
  $$('[data-f]', host).forEach(b => b.onclick = () => { filter = b.dataset.f; $$('[data-f]', host).forEach(x => x.setAttribute('aria-pressed', x === b)); load(true); });
  $('button', more).onclick = () => load(false);
  load(true);
  return {reload: () => load(true), prepend: rows => { let added = 0; list.querySelector('.empty')?.remove(); rows.reverse().forEach(r => { if (!$(`[data-id="${r.id}"]`, list)) { added++; const head = list.firstElementChild?.classList.contains('dayh') ? list.firstElementChild : null; if (head) head.insertAdjacentHTML('afterend', krow(r)); else list.insertAdjacentHTML('afterbegin', krow(r)); $(`[data-id="${r.id}"]`, list)?.classList.add('new'); } }); return added; }, filter: () => filter};
}

/* a link to pass on: phones get their share sheet (Discord, messages…), everything else copies it */
const canShare = () => !!navigator.share && matchMedia('(pointer: coarse)').matches;
async function passLink(url, btn) {
  const t = (document.querySelector('h1')?.textContent || '').trim() + ' · ' + SITE;
  if (canShare()) { try { await navigator.share({title: t, url}); return; } catch (x) { if (x.name === 'AbortError') return; } }
  try { await navigator.clipboard.writeText(url); btn.textContent = 'Link copied'; } catch (x) { prompt('Copy this link', url); }
}
const dayOf = t => tEVE(t).slice(0, 10);
const dayLbl = t => { const d = dayOf(t), now = Date.now() / 1000; return d === dayOf(now) ? 'Today' : d === dayOf(now - 86400) ? 'Yesterday' : new Date(t * 1000).toLocaleDateString(LOC, {weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', timeZone: LOCALT() ? undefined : 'UTC'}); };

/* ---------- quick facts under a name ---------- */
/* members under a corp or alliance name: an alliance not counted yet is counted while the page shows (api 'members') */
const memLine = e => `${e.members != null ? ` · <span title="${e.membersApprox ? 'zKillboard\'s figure, until this site has counted them' : e.membersSrc === 'dotlan' ? `From DOTLAN, read ${ago(e.membersAt)}` : `Added up from ESI, counted ${ago(e.membersAt)}`}">${e.membersApprox ? '~' : ''}${n0(e.members)}${e.membersPartial ? '+' : ''} member${e.members === 1 ? '' : 's'}</span>` : ''}${e.corps ? ` · ${n0(e.corps)} corp${e.corps === 1 ? '' : 's'}` : ''}`;
function drawFacts(f) {
  const h = $('#facts'); if (!h || !f.n) return;
  const two = x => String(x).padStart(2, '0');
  const bits = [];
  if (f.ships && f.ships[0]) bits.push(`<a class="fct" href="#/ship/${f.ships[0].id}">${im(pic.icon(f.ships[0].id, 32), 20)}<span>Usually flies <b>${esc(f.ships[0].name)}</b> <span class="sub">${f.ships[0].share}%</span></span></a>`);
  if (f.regions && f.regions[0]) bits.push(`<span class="fct"><span>Mostly in <b>${esc(f.regions[0].name)}</b> <span class="sub">${f.regions[0].share}%</span></span></span>`);
  if (f.peak) bits.push(`<span class="fct"><span>Active <b>${two(f.peak.from)}:00–${two(f.peak.to)}:00</b> EVE <span class="sub">${f.peak.share}%</span></span></span>`);
  if (f.gang) bits.push(`<span class="fct"><span>${f.gang <= 1 ? '<b>Solo</b> most of the time' : `Gangs of about <b>${f.gang}</b>`}${f.solo && f.gang > 1 ? ` <span class="sub">${f.solo}% solo</span>` : ''}</span></span>`);
  h.innerHTML = bits.join('') + `<span class="sub fctn">from their last ${n0(f.n)} kills stored here</span>`;
}

/* ---------- activity calendar: a year of days, Monday at the top. Click a day (or use the arrow keys) for that day ---------- */
function drawCalendar(r, kind, id) {
  const h = $('#cal'); if (!h) return;
  const by = new Map(r.days.map(x => [x.d, x]));
  const today = r.today, dow = d => (new Date(d * 864e5).getUTCDay() + 6) % 7;
  const start = today - 52 * 7 - dow(today);
  const mx = Math.max(1, ...r.days.map(x => x.k + x.l));
  const MN = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  let cells = '', months = '', kills = 0, losses = 0, active = 0, lastM = -1, lastCol = -9;
  for (let d = start; d <= today; d++) {
    const x = by.get(d), n = x ? x.k + x.l : 0, c = Math.floor((d - start) / 7), row = dow(d);
    if (x) { kills += x.k; losses += x.l; active++; }
    const lv = n ? Math.min(4, Math.ceil(Math.sqrt(n / mx) * 4)) : 0;
    const tone = !x ? '' : x.k >= x.l ? 'k' : 'l';
    const dt = new Date(d * 864e5).toISOString().slice(0, 10);
    cells += `<i class="c${lv} ${tone}" data-d="${d}" style="grid-column:${c + 1};grid-row:${row + 1}" title="${dt}: ${x ? `${x.k} kill${x.k === 1 ? '' : 's'}, ${x.l} loss${x.l === 1 ? '' : 'es'}` : 'nothing'}"></i>`;
    // a month's name where its first full week starts, and never squeezed against the one before
    const m = new Date(d * 864e5).getUTCMonth();
    if (row === 0 && m !== lastM) { if (c - lastCol >= 3 && c <= 50) { months += `<span style="grid-column:${c + 1} / span 4">${MN[m]}</span>`; lastCol = c; } lastM = m; }
  }
  h.innerHTML = `<div class="ig" style="padding:12px 14px 0">Activity, last 12 months</div>
   <div class="calw"><div class="calm" aria-hidden="true">${months}</div><div class="calg" tabindex="0" role="application" aria-label="Activity calendar. Pick a day to see its kills; arrow keys move between days, Enter opens one." aria-describedby="calsel">${cells}</div></div>
   <div class="calk sub"><span>${n0(kills)} kills, ${n0(losses)} losses on ${n0(active)} days</span><span class="sp"></span><span>Less</span>${[0, 1, 2, 3, 4].map(l => `<i class="c${l} ${l ? 'k' : ''}"></i>`).join('')}<span>More</span><span style="margin-left:10px"><i class="c3 l"></i> more losses than kills</span></div>
   <p class="sub calhint" id="calsel">${active ? 'Click a day to see what happened.' : ''}</p>`;
  const g = $('.calg', h), w = $('.calw', h);
  if (w) w.scrollLeft = w.scrollWidth;   // on narrow screens, the most recent months first
  let sel = null;
  const pick = (d, open) => {
    $$('.calg i.sel', h).forEach(x => x.classList.remove('sel'));
    const el = $(`.calg i[data-d="${d}"]`, h); if (!el) return;
    el.classList.add('sel'); sel = d; $('#calsel').textContent = el.title;
    if (open) calDay(d, kind, id);
  };
  g.onclick = e => { const el = e.target.closest('i[data-d]'); if (el) pick(+el.dataset.d, true); };
  g.onkeydown = e => {
    const step = {ArrowLeft: -7, ArrowRight: 7, ArrowUp: -1, ArrowDown: 1}[e.key];
    if (step) { e.preventDefault(); pick(Math.min(today, Math.max(start, (sel ?? today) + step)), false); }
    else if ((e.key === 'Enter' || e.key === ' ') && sel != null) { e.preventDefault(); calDay(sel, kind, id); }
  };
}
/** One day from the calendar: kills and losses, ISK, when in the day, where, and the mails themselves. */
async function calDay(d, kind, id) {
  const h = $('#calday'); if (!h) return;
  h.innerHTML = '<p class="sub" style="padding:8px 0">Loading…</p>';
  let r; try { r = await api('entity_day', {kind, id, d}); } catch (e) { h.innerHTML = `<p class="sub">${esc(e.message)}</p>`; return; }
  if (!$('#calday')) return;
  const s = r.sum, date = new Date(d * 864e5).toLocaleDateString(LOC, {weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC'});
  const hx = Math.max(1, ...s.hours), busy = s.hours.indexOf(Math.max(...s.hours));
  h.innerHTML = `<div class="cday"><div class="cdh"><b>${esc(date)}</b><button class="btn" type="button" style="margin-left:auto" data-cdx aria-label="Close this day">Close</button></div>
   ${s.k + s.l ? `<div class="cdst"><div><b class="num" style="color:var(--killt)">${n0(s.k)}</b><span>kill${s.k === 1 ? '' : 's'}${s.solo ? ` · ${n0(s.solo)} solo` : ''}</span></div><div><b class="num" style="color:var(--losst)">${n0(s.l)}</b><span>loss${s.l === 1 ? '' : 'es'}</span></div>
     <div><b class="num" style="color:var(--gold)">${isk(s.ik)}</b><span>ISK destroyed</span></div><div><b class="num">${isk(s.il)}</b><span>ISK lost</span></div>
     <div><b class="num">${hmU(s.first)}–${hmU(s.last)}</b><span>Active, EVE time${s.k + s.l > 2 ? ` · busiest ${p2(busy)}:00` : ''}</span></div></div>
    <div class="cdhr" role="img" aria-label="Kills and losses by hour, busiest at ${p2(busy)}:00 EVE">${s.hours.map((n, i) => `<i style="height:${n ? Math.max(8, n / hx * 100) : 0}%" title="${p2(i)}:00 EVE: ${n}"></i>`).join('')}</div>
    <div class="cdhx sub" aria-hidden="true"><span>00</span><span>06</span><span>12</span><span>18</span><span>23</span></div>
    ${r.systems.length ? `<p class="sub" style="margin:8px 0 0">Where: ${r.systems.map(x => `<a href="#/system/${x.id}"><span style="color:${secC(x.sec)}">${secT(x.sec)}</span> ${esc(x.name)}</a> (${x.n})`).join(' · ')}</p>` : ''}
    <div class="cdk">${r.kills.map(krow).join('')}</div>${r.more ? '<p class="sub">Showing the first 300 of the day.</p>' : ''}`
    : '<p class="sub" style="margin:6px 0 0">Nothing stored for this day.</p>'}</div>`;
  $('[data-cdx]', h).onclick = () => { h.innerHTML = ''; $('.calg')?.focus(); };
  h.scrollIntoView({block: 'nearest', behavior: RM ? 'auto' : 'smooth'});
}

/* ---------- stats box (zKillboard style) and rankings ---------- */
const rk = r => r ? `<span class="rk">#${n0(r)}</span>` : '<span class="rk z">–</span>';
function drawStatBox(s) {
  const h = $('#statbox'); if (!h) return;
  const effC = e => e == null ? 'var(--dim)' : e >= 50 ? 'var(--kill)' : 'var(--loss)';
  const blk = (lbl, b, ranks) => `<tbody><tr class="sbh"><th colspan="${ranks ? 6 : 4}">${lbl}</th></tr>
    <tr><td>Ships</td><td class="num k">${n0(b.ships.d)}</td>${ranks ? `<td>${rk(b.ships.rd)}</td>` : ''}<td class="num l">${n0(b.ships.l)}</td>${ranks ? `<td>${rk(b.ships.rl)}</td>` : ''}<td class="num" style="color:${effC(b.ships.eff)}">${b.ships.eff == null ? '–' : b.ships.eff + '%'}</td></tr>
    <tr><td>Points</td><td class="num k">${b.points.d == null ? '–' : n0(b.points.d)}</td>${ranks ? `<td>${rk(b.points.rd)}</td>` : ''}<td></td>${ranks ? '<td></td>' : ''}<td></td></tr>
    <tr><td>ISK</td><td class="num k">${isk(b.isk.d)}</td>${ranks ? `<td>${rk(b.isk.rd)}</td>` : ''}<td class="num l">${isk(b.isk.l)}</td>${ranks ? `<td>${rk(b.isk.rl)}</td>` : ''}<td class="num" style="color:${effC(b.isk.eff)}">${b.isk.eff == null ? '–' : b.isk.eff + '%'}</td></tr></tbody>`;
  const head = ranks => `<thead><tr><th></th><th class="num">Destroyed</th>${ranks ? '<th>Rank</th>' : ''}<th class="num">Lost</th>${ranks ? '<th>Rank</th>' : ''}<th class="num">Eff.</th></tr></thead>`;
  h.innerHTML = `<div class="sbox"><table class="sbt">${head(true)}${blk('All time', s.all, true)}</table><table class="sbt">${head(false)}${blk('Last 3 months', s.recent, false)}</table><table class="sbt">${head(false)}${blk('Last 7 days', s.week, false)}</table></div>
   <p class="sub" style="margin:0;padding:0 14px 4px">${s.allFrom === 'zkb'
     ? `<span>${n0(s.all.solo)} solo kills, all time.</span> <span>All time is from zKillboard, because the history import hasn't reached their older kills yet. Ranks appear once it has; the last 3 months and 7 days count the ${n0(s.stored)} killmails stored here.</span>`
     : `${n0(s.all.solo)} solo kills · ${n0(s.all.fb)} final blows, all time. Counted from killmails stored on ${esc(SITE)}, NPC kills left out.`} <a href="#/ranks">Rankings ›</a>${s.ready ? '' : ` · Still counting older kills (${s.pct}%), so totals and ranks will grow.`}</p>`;
}
const RKIND = [['character', 'Pilots'], ['corporation', 'Corporations'], ['alliance', 'Alliances'], ['ship', 'Ships'], ['system', 'Systems']];
async function viewRanks(q) {
  const st = {per: q.get('per') || 'week', kind: q.get('kind') || 'character', m: q.get('m') || 'k'};
  main().innerHTML = `<div class="wrap"><div class="khead"><div><h1>Rankings</h1><div class="sub">Who's killing the most, from every public killmail stored on ${esc(SITE)}. NPC kills don't count.</div></div></div>
   <div class="pn xf" id="rkf"></div><div id="rkt" style="margin-top:14px"></div></div>`;
  const draw = async () => {
    setUrl('#/ranks?' + new URLSearchParams(st));
    $('#rkt').innerHTML = '<div class="pn"><p class="empty">Loading…</p></div>';
    let d; try { d = await api('ranks', st); } catch (e) { $('#rkt').innerHTML = errBox(e); return; }
    st.m = d.metric;
    const seg = (key, opts) => `<div class="seg" role="group">${opts.map(([v, l]) => `<button class="btn" data-k="${key}" data-v="${v}" aria-pressed="${st[key] === v}"${key === 'm' && st.per === 'week' && !['k', 'ki'].includes(v) ? ' disabled title="Only kills and ISK for the last 7 days"' : ''}>${l}</button>`).join('')}</div>`;
    $('#rkf').innerHTML = `<div class="xr"><span class="xl">Period</span>${seg('per', Object.entries(d.periods))}</div><div class="xr"><span class="xl">Who</span>${seg('kind', RKIND)}</div><div class="xr"><span class="xl">By</span>${seg('m', Object.entries(d.metrics))}</div>`;
    $$('#rkf [data-k]').forEach(b => b.onclick = () => { st[b.dataset.k] = b.dataset.v; draw(); });
    const k = st.kind, wk = st.per === 'week';
    const icon = r => k === 'ship' ? im(pic.icon(r.id, 64), 32) : k === 'system' ? `<span class="sec" style="color:${secC(r.sec)}">${secT(r.sec)}</span>` : im(pic[k](r.id, 64), 32);
    const href = r => `#/${k}/${r.id}`;
    const cols = wk ? [['k', 'Kills', n0], ['ki', 'ISK destroyed', isk]] : [['k', 'Kills', n0], ['ki', 'ISK destroyed', isk], ['kp', 'Points', n0], ['ks', 'Solo', n0], ['kf', 'Final blows', n0], ['l', 'Losses', n0], ['eff', 'Eff.', v => v == null ? '–' : v + '%']];
    d.rows.forEach(r => { r.eff = r.ki + r.li > 0 ? Math.round(r.ki / (r.ki + r.li) * 1000) / 10 : null; });
    $('#rkt').innerHTML = `<div class="pn"><div class="ph">${esc((RKIND.find(x => x[0] === k) || RKIND[0])[1])} · ${esc(d.metrics[d.metric])} · ${esc(d.periods[d.per])}</div>${d.rows.length ? `<div class="scroll"><table class="stack rkt"><thead><tr><th>#</th><th>${esc((RKIND.find(x => x[0] === k) || RKIND[0])[1].replace(/s$/, ''))}</th>${cols.map(([c, l]) => `<th class="num${c === d.metric ? ' on' : ''}">${l}</th>`).join('')}</tr></thead><tbody>
      ${d.rows.map(r => `<tr><td class="num rkn">${r.rank}</td><td><a class="rkw" href="${href(r)}">${icon(r)}<span><span class="n">${esc(r.name)}</span>${r.group || r.region ? `<span class="s">${esc(r.group || r.region)}</span>` : ''}</span></a></td>${cols.map(([c, , f]) => `<td class="num${c === d.metric ? ' on' : ''}">${f(r[c])}</td>`).join('')}</tr>`).join('')}</tbody></table></div>` : '<p class="empty">Nothing counted for this period yet.</p>'}
      ${d.ready.ready ? '' : `<p class="sub" style="padding:8px 12px;margin:0">Still counting kills stored before this version (${d.ready.pct}% done). Longer periods fill in as it goes.</p>`}</div>`;
  };
  draw();
}

/* ---------- pickers: search-as-you-type chips for pilots, corps, alliances, ships, systems, regions ---------- */
const CATL = {character: 'Pilot', corporation: 'Corp', alliance: 'Alliance', ship: 'Ship', system: 'System', region: 'Region'};
const catPic = (c, id) => c === 'ship' ? pic.icon(id, 64) : pic[c] ? pic[c](id, 64) : '';
function picker(host, {cats, items = [], max = 50, placeholder = 'Type a name', single = false, onChange = () => {}}) {
  let list = items.map(x => ({kind: x.kind || x.cat, id: +x.id, name: x.name}));
  host.innerHTML = `<div class="pk"><div class="pkc"></div><div class="pki"><input type="text" placeholder="${esc(placeholder)}" autocomplete="off" aria-label="${esc(placeholder)}"><div class="pkr" hidden></div></div></div>`;
  const inp = $('input', host), res = $('.pkr', host), chips = $('.pkc', host);
  let t = null, rows = [], seq = 0;
  const draw = () => {
    chips.innerHTML = list.map((x, i) => `<span class="pch">${catPic(x.kind, x.id) ? im(catPic(x.kind, x.id), 22) : ''}<span>${esc(x.name)}</span><span class="sub">${CATL[x.kind] || ''}</span><button type="button" data-rm="${i}" aria-label="Remove ${esc(x.name)}">×</button></span>`).join('');
    $$('[data-rm]', chips).forEach(b => b.onclick = () => { list.splice(+b.dataset.rm, 1); draw(); onChange(list); });
    inp.hidden = single && list.length > 0 || list.length >= max;
  };
  const add = r => { if (!list.some(x => x.kind === r.cat && x.id === r.id)) list.push({kind: r.cat, id: r.id, name: r.name}); if (single) list = list.slice(-1); inp.value = ''; res.hidden = true; draw(); onChange(list); };
  inp.addEventListener('input', () => { clearTimeout(t); const q = inp.value.trim(); if (q.length < 2) { res.hidden = true; return; }
    t = setTimeout(async () => { const my = ++seq; try { const r = await api('search', {q, full: q.length >= 4 ? 1 : 0}); if (my !== seq) return; rows = r.results.filter(x => cats.includes(x.cat)).slice(0, 10);
      res.innerHTML = rows.length ? rows.map((x, i) => `<button type="button" data-i="${i}">${catPic(x.cat, x.id) ? im(catPic(x.cat, x.id), 26) : '<span style="width:26px"></span>'}<span>${esc(x.name)}</span><span class="sub">${CATL[x.cat]}</span></button>`).join('') : '<p class="empty" style="margin:0">No matches</p>'; res.hidden = false;
      $$('[data-i]', res).forEach(b => b.onclick = () => add(rows[+b.dataset.i])); } catch (e) {} }, 220); });
  inp.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); if (rows[0] && !res.hidden) add(rows[0]); } if (e.key === 'Escape') res.hidden = true; });
  document.addEventListener('click', e => { if (!host.contains(e.target)) res.hidden = true; });
  draw();
  return {get: () => list.map(x => ({kind: x.kind, id: x.id, name: x.name})), set: l => { list = l; draw(); }};
}

/* ---------- campaigns ---------- */
const dstr = t => tEVE(t).slice(0, 10);
const campDates = c => `${dstr(c.start)} – ${c.end ? dstr(c.end) : 'ongoing'}`;
const sideLead = s => s ? `${im(pic[s.kind](s.id, 64), 28)}<span>${esc(s.name || '')}</span>` : '';
async function viewCampaigns() {
  main().innerHTML = '<div class="skel" role="status">Loading campaigns…</div>';
  const {list} = await api('campaigns');
  main().innerHTML = `<div class="wrap"><div class="khead"><div><h1>Campaigns</h1><div class="sub">A running score between two sides: your corp against a war target, a deployment, a home-defence season. Every stored kill where one side shot the other counts, from the start date on.</div></div>${ME ? '<div><a class="btn pri" href="#/campaign/new">New campaign</a></div>' : ''}</div>
   ${list.length ? `<div class="cgrid">${list.map(c => { const tot = c.a.isk + c.b.isk || 1; return `<a class="ccard" href="#/campaign/${c.id}"><div class="cn"><span translate="no">${esc(c.name)}</span>${c.visibility === 'private' ? ' <span class="chip">Private</span>' : ''}${c.mine ? ' <span class="chip">Yours</span>' : ''}</div><div class="sub">${campDates(c)}</div>
     <div class="cvs"><div class="cs">${sideLead(c.a.lead)}</div><span class="sub">vs</span><div class="cs r">${sideLead(c.b.lead)}</div></div>
     <div class="tug${c.a.isk + c.b.isk ? '' : ' even'}"><i style="width:${c.a.isk + c.b.isk ? c.a.isk / tot * 100 : 0}%"></i></div><div class="cvs num"><span><b style="color:var(--kill)">${isk(c.a.isk)}</b> · ${n0(c.a.kills)} kills</span><span>${c.a.eff == null ? '' : c.a.eff + '%'}</span><span><b style="color:var(--loss)">${isk(c.b.isk)}</b> · ${n0(c.b.kills)} kills</span></div></a>`; }).join('')}</div>`
    : `<div class="pn cta"><p>No campaigns yet.${ME ? ' Start one: pick your side, the other side, and a start date.' : ' Log in to start one.'}</p>${ME ? '<a class="btn pri" href="#/campaign/new">New campaign</a>' : ssoBtn()}</div>`}</div>`;
}
async function viewCampaign(id) {
  main().innerHTML = '<div class="skel" role="status">Adding up the campaign…</div>';
  const c = await api('campaign', {id});
  const A = c.a, B = c.b, tot = A.isk + B.isk || 1;
  const memb = s => s.members.map(m => `<a class="pch" href="#/${m.kind}/${m.id}">${im(pic[m.kind](m.id, 64), 22)}<span>${esc(m.name)}</span></a>`).join('');
  const pilots = (s, col) => s.pilots.length ? s.pilots.map((p, i) => `<a class="trow" href="#/character/${p.id}"><span class="r">${i + 1}</span>${im(pic.character(p.id, 64), 32)}<span class="nm">${esc(p.name)} <span class="sub">${p.fb ? p.fb + ' final blow' + (p.fb > 1 ? 's' : '') : ''}</span></span><span class="c num" style="color:${col}">${p.k}</span></a>`).join('') : '<p class="empty">No kills yet.</p>';
  const CL = {frig: 'Frigates', dessie: 'Destroyers', cruiser: 'Cruisers', bc: 'Battlecruisers', bs: 'Battleships', cap: 'Capitals', super: 'Supercarriers', titan: 'Titans', freighter: 'Freighters', indy: 'Industrials', pod: 'Capsules', struct: 'Structures', other: 'Other'};
  const cls = Object.keys(CL).filter(k => A.classes[k] || B.classes[k]);
  main().innerHTML = `<div class="wrap"><div class="khead"><div><div class="sub"><a href="#/campaigns">Campaigns</a> › ${campDates(c)}${c.places.length ? ' · ' + c.places.map(p => p.kind === 'system' ? `<a href="#/system/${p.id}">${esc(p.name)}</a>` : `<a href="#/region/${p.id}">${esc(p.name)}</a>`).join(', ') : ''}</div><h1 translate="no">${esc(c.name)}</h1>
     ${c.blurb ? `<p style="margin:8px 0 0;max-width:70ch" translate="no">${esc(c.blurb)}</p>` : ''}<div class="sub" style="margin-top:6px">Set up by ${esc(c.by.name)}${c.visibility === 'private' ? ' · Private: only they can see it' : ''}</div></div>
     <div style="display:flex;gap:8px;flex-wrap:wrap">${c.visibility === 'public' ? '<button class="btn" type="button" id="clink">Copy link</button>' : ''}${c.canEdit ? `<a class="btn" href="#/campaign/${c.id}/edit">Edit</a><button class="btn" type="button" id="cdel">Delete</button>` : ''}</div></div>
   <div class="pn score"><div class="sd"><div class="ml">${memb(A)}</div><b class="num" style="color:var(--kill)">${isk(A.isk)}</b><span>ISK destroyed · ${n0(A.kills)} kills · ${n0(A.points)} points</span></div>
    <div class="mid"><b class="num">${A.eff == null ? '–' : A.eff + '%'}</b><span>efficiency</span></div>
    <div class="sd r"><div class="ml">${memb(B)}</div><b class="num" style="color:var(--loss)">${isk(B.isk)}</b><span>ISK destroyed · ${n0(B.kills)} kills · ${n0(B.points)} points</span></div>
    <div class="tug big${A.isk + B.isk ? '' : ' even'}"><i style="width:${A.isk + B.isk ? A.isk / tot * 100 : 0}%"></i></div></div>
   <div class="pn" style="margin-top:14px"><div class="ph">ISK destroyed per day<span class="sp"></span><span class="lg"><i style="background:var(--kill)"></i>First side <i style="background:var(--loss)"></i>Other side</span></div><div class="cfig" id="cfig"></div></div>
   <div class="grid3" style="margin-top:14px">
    <div class="pn"><div class="ph">Top pilots · first side</div>${pilots(A, 'var(--kill)')}</div>
    <div class="pn"><div class="ph">What died</div>${cls.length ? `<table class="ctab"><thead><tr><th></th><th class="num">First side lost</th><th class="num">Other side lost</th></tr></thead><tbody>${cls.map(k => `<tr><td>${CL[k]}</td><td class="num">${n0(B.classes[k]?.n || 0)} <span class="sub">${isk(B.classes[k]?.isk || 0)}</span></td><td class="num">${n0(A.classes[k]?.n || 0)} <span class="sub">${isk(A.classes[k]?.isk || 0)}</span></td></tr>`).join('')}</tbody></table>` : '<p class="empty">Nothing yet.</p>'}</div>
    <div class="pn"><div class="ph">Top pilots · other side</div>${pilots(B, 'var(--loss)')}</div></div>
   <div class="tabs" role="tablist"><button role="tab" data-cs="" aria-selected="true">All kills</button><button role="tab" data-cs="a" aria-selected="false">First side's kills</button><button role="tab" data-cs="b" aria-selected="false">Other side's kills</button></div>
   <div id="ckl"></div></div>`;
  const list = side => killList($('#ckl'), before => api('camp_kills', {id, side, before}).then(r => r.kills), {noFilter: true, title: side === 'a' ? "First side's kills" : side === 'b' ? "Other side's kills" : 'Every kill between the two sides', empty: 'No kills between these sides yet. Kills count once they are stored here; history arrives as boards, watchlists and the history import fill in.'});
  $$('[data-cs]').forEach(b => b.onclick = () => { $$('[data-cs]').forEach(x => x.setAttribute('aria-selected', x === b)); list(b.dataset.cs); });
  list('');
  if ($('#clink')) $('#clink').onclick = async ev => { const url = shareUrl('campaign', '#/campaign/' + c.id); passLink(url, ev.target); };
  if ($('#cdel')) $('#cdel').onclick = async () => { if (!confirm('Delete this campaign? The kills stay; only the scoreboard goes.')) return; await post('camp_delete', {id: c.id}); goTo('#/campaigns'); };
  // daily bars: first side up, other side down
  const fig = $('#cfig'), S = c.series;
  const draw = () => { if (!fig.isConnected || fig.clientWidth < 60) return; const W = fig.clientWidth - 24, H = 164, mid = H / 2, mx = Math.max(1, ...S.map(d => Math.max(d.a, d.b))), bw = Math.max(1, W / Math.max(1, S.length) - 1);
    fig.innerHTML = S.length ? `<svg width="${W}" height="${H}" role="img" aria-label="ISK destroyed per day by each side"><line x1="0" x2="${W}" y1="${mid}" y2="${mid}" stroke="#36434f"/>${S.map((d, i) => { const x = i * (W / S.length); return `<g><title>${d.d}: first side ${isk(d.a)} (${d.an}), other side ${isk(d.b)} (${d.bn})</title><rect x="${x}" y="${mid - d.a / mx * (mid - 4)}" width="${bw}" height="${d.a / mx * (mid - 4)}" fill="var(--kill)"/><rect x="${x}" y="${mid}" width="${bw}" height="${d.b / mx * (mid - 4)}" fill="var(--loss)"/></g>`; }).join('')}<text x="4" y="14" fill="#7e8a95" font-size="11">${S[0].d}</text><text x="${W - 4}" y="${H - 4}" fill="#7e8a95" font-size="11" text-anchor="end">${S[S.length - 1].d}</text></svg>` : '<p class="empty">Starts in the future.</p>'; };
  draw(); new ResizeObserver(draw).observe(fig);
}
async function viewCampaignForm(id) {
  if (!ME) { main().innerHTML = `<div class="wrap"><div class="khead"><div><h1>New campaign</h1><div class="sub">Log in to set up a campaign.</div></div></div><div class="pn cta">${ssoBtn()}</div></div>`; return; }
  const c = id ? await api('campaign', {id}) : null;
  const today = new Date().toISOString().slice(0, 10);
  main().innerHTML = `<div class="wrap"><div class="khead"><div><div class="sub"><a href="#/campaigns">Campaigns</a></div><h1>${c ? 'Edit campaign' : 'New campaign'}</h1></div></div>
   <form class="pn form" id="cf" style="max-width:860px">
    <label>Name<input type="text" name="name" maxlength="120" required value="${esc(c?.name || '')}" placeholder="e.g. Autumn deployment, or Us vs Them war"></label>
    <label>About it <span class="sub">(optional)</span><textarea name="blurb" rows="2" maxlength="600">${esc(c?.blurb || '')}</textarea></label>
    <div class="f2"><div><span class="fl">First side <span class="sub">(usually yours)</span></span><div id="pa"></div></div><div><span class="fl">Other side</span><div id="pb"></div></div></div>
    <div><span class="fl">Only count kills in <span class="sub">(optional: systems or regions)</span></span><div id="pp"></div></div>
    <div class="f2"><label>Start<input type="date" name="start" required value="${c ? dstr(c.start) : today}"></label><label>End <span class="sub">(leave empty while it's running)</span><input type="date" name="end" value="${c && c.end ? dstr(c.end) : ''}"></label></div>
    <fieldset class="radio"><legend>Who can see it</legend><label><input type="radio" name="vis" value="public" ${!c || c.visibility === 'public' ? 'checked' : ''}><span><b>Everyone</b></span></label><label><input type="radio" name="vis" value="private" ${c && c.visibility === 'private' ? 'checked' : ''}><span><b>Only me</b></span></label></fieldset>
    <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap"><button class="btn pri" type="submit">${c ? 'Save' : 'Create campaign'}</button><span class="sub" id="cmsg" role="status"></span></div></form></div>`;
  const ents = ['character', 'corporation', 'alliance'];
  const mine = ME.ally ? [{kind: 'alliance', id: ME.ally.id, name: ME.ally.name}] : ME.corp && ME.corp.id >= 98000000 ? [{kind: 'corporation', id: ME.corp.id, name: ME.corp.name}] : [{kind: 'character', id: ME.id, name: ME.name}];
  const pa = picker($('#pa'), {cats: ents, items: c ? c.a.members : mine, placeholder: 'Add a pilot, corp or alliance'});
  const pb = picker($('#pb'), {cats: ents, items: c ? c.b.members : [], placeholder: 'Add a pilot, corp or alliance'});
  const pp = picker($('#pp'), {cats: ['system', 'region'], items: c ? c.places : [], placeholder: 'Add a system or region'});
  $('#cf').onsubmit = async e => { e.preventDefault(); const f = e.target;
    $('#cmsg').textContent = 'Saving…';
    try { const r = await post('camp_save', {id: c?.id, name: f.name.value, blurb: f.blurb.value, side_a: pa.get(), side_b: pb.get(), places: pp.get(), start: f.start.value, end: f.end.value, visibility: f.vis.value}); goTo('#/campaign/' + r.id); }
    catch (x) { $('#cmsg').textContent = x.message; } };
}

/* ---------- compare ---------- */
async function viewCompare(q) {
  let sel = (q.get('e') || '').split(',').filter(Boolean).map(s => { const [kind, id] = s.split(':'); return {kind, id: +id, name: ''}; }).filter(x => KLBL[x.kind] && x.id).slice(0, 4);
  main().innerHTML = `<div class="wrap"><div class="khead"><div><h1>Compare</h1><div class="sub">Up to four pilots, corporations or alliances side by side, from the kills stored on ${esc(SITE)}.</div></div></div>
   <div class="pn" style="padding:12px"><div id="cmpp"></div></div><div id="cmpo" style="margin-top:14px"></div></div>`;
  let pk;
  const go = () => { setUrl('#/compare' + (sel.length ? '?e=' + sel.map(x => `${x.kind}:${x.id}`).join(',') : '')); load(); };
  const load = async () => {
    const o = $('#cmpo'); if (!sel.length) { o.innerHTML = '<p class="sub">Add someone to start. Tip: every pilot, corp and alliance page has a Compare button.</p>'; return; }
    o.innerHTML = '<div class="pn"><p class="empty">Comparing…</p></div>';
    const {list} = await api('compare', {e: sel.map(x => `${x.kind}:${x.id}`).join(',')});
    if (pk && sel.some(x => !x.name)) { sel = list.map(r => ({kind: r.kind, id: r.id, name: r.name})); pk.set(sel); }
    const P = [['all', 'All time'], ['recent', 'Last 3 months'], ['week', 'Last 7 days']];
    const rows = [
      ['Ships destroyed', s => s.ships.d, n0], ['Ships lost', s => s.ships.l, n0, true], ['ISK destroyed', s => s.isk.d, isk], ['ISK lost', s => s.isk.l, isk, true],
      ['ISK efficiency', s => s.isk.eff, v => v == null ? '–' : v + '%'], ['Ship efficiency', s => s.ships.eff, v => v == null ? '–' : v + '%'], ['Points', s => s.points.d, n0], ['Solo kills', s => s.solo, n0], ['Final blows', s => s.fb, n0]];
    const cell = (vals, i, f, low) => { const v = vals[i], good = vals.filter(x => x != null); const best = good.length > 1 && v != null && v === (low ? Math.min(...good) : Math.max(...good)) && good.some(x => x !== v); return `<td class="num${best ? ' best' : ''}">${f(v)}</td>`; };
    o.innerHTML = `<div class="pn"><div class="scroll"><table class="cmpt"><thead><tr><th></th>${list.map(r => `<th><a class="cmph" href="#/${r.kind}/${r.id}">${im(pic[r.kind](r.id, 64), 48)}<span>${esc(r.name)}${r.ticker ? ` <span class="sub">[${esc(r.ticker)}]</span>` : ''}</span></a></th>`).join('')}</tr></thead>
      ${P.map(([p, l]) => `<tbody><tr class="sbh"><th colspan="${list.length + 1}">${l}</th></tr>${rows.filter(([, , , , all]) => !all || p === 'all').map(([lab, get, f, low]) => { const vals = list.map(r => get(r.stats[p])); return `<tr><td>${lab}</td>${vals.map((_, i) => cell(vals, i, f, low)).join('')}</tr>`; }).join('')}</tbody>`).join('')}
      <tbody><tr class="sbh"><th colspan="${list.length + 1}">Other</th></tr>
       <tr><td>All-time rank by kills</td>${list.map(r => `<td class="num">${r.stats.all.ships.rd ? '#' + n0(r.stats.all.ships.rd) : '–'}</td>`).join('')}</tr>
       <tr><td>Trophy points</td>${(() => { const v = list.map(r => r.trophies ? r.trophies.points : null); return v.map((_, i) => cell(v, i, x => x == null ? '–' : n0(x))).join(''); })()}</tr>
       <tr><td>Kills, last 12 months</td>${list.map(r => { const mx = Math.max(1, ...r.months.map(m => m.k)); return `<td><span class="spk">${r.months.map(m => `<i title="${m.m}: ${m.k} kills, ${m.l} losses" style="height:${Math.max(2, m.k / mx * 100)}%"></i>`).join('')}</span></td>`; }).join('')}</tr></tbody></table></div>
      <p class="sub" style="margin:0;padding:8px 12px">The best figure in each row is highlighted.</p></div>`;
  };
  pk = picker($('#cmpp'), {cats: ['character', 'corporation', 'alliance'], items: sel, max: 4, placeholder: 'Add a pilot, corporation or alliance', onChange: l => { sel = l; go(); }});
  load();
}

/* ---------- wars ---------- */
const WST = {active: 'Active', pending: 'Starting soon', ending: 'Retracted, ending', finished: 'Finished'};
const warSide = s => `${im(pic[s.kind](s.id, 64), 36)}<span><span class="nm">${esc(s.name)}</span>${s.ticker ? ` <span class="sub">[${esc(s.ticker)}]</span>` : ''}</span>`;
const warRow = (w, role) => { const tot = w.ag.isk + w.df.isk; return `<a class="wrow" href="#/war/${w.id}"><div class="ws">${warSide(w.ag)}</div><div class="wvs"><span class="chip wst ${w.status}">${WST[w.status]}</span>${role ? `<span class="sub">${role === 'aggressor' ? 'They declared' : role === 'defender' ? 'Declared on them' : 'Ally'}</span>` : ''}<span class="sub">${w.mutual ? 'Mutual · ' : ''}${tEVE(w.declared || w.started).slice(0, 10)}${w.allies ? ` · ${w.allies} all${w.allies > 1 ? 'ies' : 'y'}` : ''}</span></div><div class="ws r">${warSide(w.df)}</div>
  <div class="wsc"><span class="num"><b>${isk(w.ag.isk)}</b> · ${n0(w.ag.ships)}</span><span class="tug${tot ? '' : ' even'}"><i style="width:${tot ? w.ag.isk / tot * 100 : 0}%"></i></span><span class="num"><b>${isk(w.df.isk)}</b> · ${n0(w.df.ships)}</span></div></a>`; };
const battleTabs = on => `<div class="tabs" role="tablist" style="margin-top:0"><a role="tab" class="tabl" href="#/battles" aria-selected="${on === 'b'}">Battle reports</a><a role="tab" class="tabl" href="#/wars" aria-selected="${on === 'w'}">Wars</a></div>`;
async function viewWars(q) {
  const which = q.get('which') === 'finished' ? 'finished' : 'active';
  main().innerHTML = `<div class="wrap"><div class="khead"><div><h1>Wars</h1><div class="sub">Wars declared in game, from CCP's public records: who declared on whom, their allies, and what each side has destroyed. Kills listed for a war are fetched and stored here too.</div></div></div>${battleTabs('w')}
   <div class="seg" style="margin-bottom:12px"><a class="btn" href="#/wars" aria-pressed="${which === 'active'}">Active</a><a class="btn" href="#/wars?which=finished" aria-pressed="${which === 'finished'}">Finished</a></div><div id="wl2"><div class="pn"><p class="empty">Loading wars…</p></div></div></div>`;
  let page = 0;
  const load = async () => {
    const {list, total} = await api('wars', {which, page});
    const h = $('#wl2');
    if (!page) h.innerHTML = list.length ? '<div class="pn wlist"></div><div class="more" style="text-align:center;margin-top:10px"><button class="btn" type="button">Load more</button></div>' : `<div class="pn cta"><p>${total ? 'No wars here.' : 'No wars fetched yet. The sync job pulls them from ESI every 15 minutes, starting with the newest.'}</p></div>`;
    if (!list.length) { const m = $('.more', h); if (m) m.hidden = true; return; }
    $('.wlist', h).insertAdjacentHTML('beforeend', list.map(w => warRow(w)).join(''));
    const m = $('.more', h); m.hidden = list.length < 50; $('button', m).onclick = () => { page++; load(); };
  };
  load();
}
async function viewWar(id) {
  main().innerHTML = '<div class="skel" role="status">Loading the war…</div>';
  const w = await api('war', {id});
  const tot = w.ag.isk + w.df.isk;
  const big = (s, cls) => `<a class="wbig ${cls}" href="#/${s.kind}/${s.id}">${im(pic[s.kind](s.id, 128), 96)}<span class="nm">${esc(s.name)}</span>${s.ticker ? `<span class="sub">[${esc(s.ticker)}]</span>` : ''}</a>`;
  main().innerHTML = `<div class="wrap"><div class="khead"><div><div class="sub"><a href="#/wars">Wars</a> › war ${w.id}</div><h1>${esc(w.ag.name)} vs ${esc(w.df.name)}</h1>
     <div class="tags" style="margin-top:8px"><span class="chip wst ${w.status}">${WST[w.status]}</span>${w.mutual ? '<span class="chip">Mutual</span>' : ''}${w.openAllies ? '<span class="chip">Open for allies</span>' : ''}<span class="sub"><span>Declared ${tEVE(w.declared || w.started).slice(0, 10)}</span>${w.started ? `<span>, fighting from ${tEVE(w.started)}</span>` : ''}${w.retracted ? `<span>, retracted ${tEVE(w.retracted).slice(0, 10)}</span>` : ''}${w.finished ? `<span>, ended ${tEVE(w.finished).slice(0, 10)}</span>` : ''}</span></div></div>
     <div><a class="btn" href="https://zkillboard.com/war/${w.id}/" rel="noopener">zKillboard ›</a></div></div>
   <div class="pn wscore"><div>${big(w.ag, 'l')}<div class="ln">Aggressor</div><b class="num" style="color:var(--kill)">${isk(w.ag.isk)}</b><span class="sub">ISK destroyed · ${n0(w.ag.ships)} ships</span></div>
    <div class="wmid">vs</div>
    <div class="r">${big(w.df, 'r')}<div class="ln">Defender</div><b class="num" style="color:var(--loss)">${isk(w.df.isk)}</b><span class="sub">ISK destroyed · ${n0(w.df.ships)} ships</span></div>
    <div class="tug big${tot ? '' : ' even'}"><i style="width:${tot ? w.ag.isk / tot * 100 : 0}%"></i></div>
    ${w.allyList.length ? `<div class="wal"><span class="sub">Defender's allies</span>${w.allyList.map(a => `<a class="pch" href="#/${a.kind}/${a.id}">${im(pic[a.kind](a.id, 64), 22)}<span>${esc(a.name)}</span></a>`).join('')}</div>` : ''}
    <p class="sub" style="grid-column:1/-1;margin:0">Totals are CCP's. ${n0(w.stored.n)} of the ${n0(w.stored.listed)} kills ESI lists for this war are stored here so far${w.stored.listed > w.stored.n ? '; the rest arrive over the next sync runs' : ''}.</p></div>
   <div id="wk" style="margin-top:14px"></div></div>`;
  killList($('#wk'), before => api('war_kills', {id, before}).then(r => r.kills), {noFilter: true, title: 'Kills in this war', empty: 'None stored yet for this war.'});
}
async function warsTab(host, kind, id) {
  host.innerHTML = '<div class="pn"><p class="empty">Loading wars…</p></div>';
  const {list} = await api('entity_wars', {kind, id});
  host.innerHTML = list.length ? `<div class="pn wlist">${list.map(w => warRow(w, w.role)).join('')}</div>` : '<div class="pn"><p class="empty">No wars found. Wars are fetched from ESI as the sync job runs, newest first.</p></div>';
}

/* ---------- threat profile on the Intel tab ---------- */
function threatHTML(t, kind) {
  if (!t) return '';
  const who = kind === 'character' ? 'They' : 'Members';
  const icons = l => l.length ? `<div class="thi">${l.map(x => `<span title="${esc(x.name)} ×${x.n}">${im(pic.icon(x.id, 32), 30, x.name)}<b>${x.n}</b></span>`).join('')}</div>` : '';
  const box = (title, on, body) => `<div class="thb${on ? ' on' : ''}"><div class="tht">${title}</div>${body}</div>`;
  const none = n => `<p class="sub">${n}</p>`;
  if (!t.kills && !t.losses) return `<div class="pn" style="margin-bottom:14px"><div class="ph">Threat profile · last ${t.days} days</div><p class="empty">No kills or losses stored for the last ${t.days} days.</p></div>`;
  const cy = t.cyno, cyParts = [cy.normal ? `${cy.normal} normal` : '', cy.covert ? `${cy.covert} covert` : '', cy.industrial ? `${cy.industrial} industrial` : ''].filter(Boolean).join(', ');
  return `<div class="pn threat" style="margin-bottom:14px"><div class="ph">Threat profile · last ${t.days} days<span class="sp"></span><span class="sub" style="text-transform:none;letter-spacing:0;font-weight:500">from ${n0(t.kills)} kills and ${n0(t.losses)} losses stored here</span></div>
   <div class="tht2">${t.tags.length ? t.tags.map(x => `<span class="chip${x.hot ? ' hot' : ''}">${esc(x.label)}</span>`).join('') : '<span class="sub">Nothing stands out: no capitals, drops, cynos or ganking in this window.</span>'}</div>
   <div class="thrg">
    ${box('Capitals', t.capKills, t.capKills ? `<p><b class="num">${n0(t.capKills)}</b> kill${t.capKills > 1 ? 's' : ''} ${kind === 'character' ? 'flying' : 'with a member in'} a capital${kind !== 'character' && t.capPilots ? ` · <b class="num">${t.capPilots}</b> pilot${t.capPilots > 1 ? 's' : ''}` : ''}</p>${icons(t.capFlown)}` : none(`${who} weren't seen in a capital.`))}
    ${box('Hot drops', t.drops || t.blopsDrops, t.drops || t.blopsDrops ? `<p><b class="num">${t.dropShare}%</b> of kills had capitals on the mail (${n0(t.drops)})${t.blopsDrops ? ` · <b class="num">${n0(t.blopsDrops)}</b> with black ops` : ''}${t.lastDrop ? ` · last ${ago(t.lastDrop)}` : ''}</p>${icons(t.dropCaps)}` : none('No capitals or black ops on their kills.'))}
    ${box('Cynos', t.cynoTotal, t.cynoTotal ? `<p>Lost <b class="num">${n0(t.cynoTotal)}</b> ship${t.cynoTotal > 1 ? 's' : ''} fitted with a cyno (${cyParts})${kind !== 'character' ? ` · <b class="num">${t.cynoPilots}</b> pilot${t.cynoPilots > 1 ? 's' : ''}` : ''}${t.lastCyno ? ` · last ${ago(t.lastCyno)}` : ''}</p>${icons(t.cynoHulls)}` : none('No cyno fitted on any loss.'))}
    ${box('Other signs', t.cloak || t.concord, `<p>${t.losses ? `<b class="num">${n0(t.cloak)}</b> of ${n0(t.losses)} losses fitted a cloak` : 'No losses to read fits from'}${t.concord ? ` · <b class="num">${n0(t.concord)}</b> killed by CONCORD in high-sec` : ''}</p>`)}
   </div><p class="sub" style="margin:0;padding:0 14px 12px">Cynos and cloaks come from the fits on their losses, so a pilot who never dies in a cyno ship won't show as one. Capitals and drops come from the ships on their kills.</p></div>`;
}

/* ---------- trophies ---------- */
const TIERC = {Common: '#9aa6b0', Uncommon: '#62ad6a', Rare: '#4f97d6', Epic: '#a98bd6', Legendary: '#d6a446'};
const tval = (t, v) => t.isk ? isk(v) : n0(v);
const medal = (t, col) => t.icon ? im(pic.icon(t.icon, 64), 46, '', 'tico') : `<svg class="tico" viewBox="0 0 46 46" width="46" height="46" aria-hidden="true"><path d="M23 3l17 9.5v21L23 43 6 33.5v-21z" fill="#0a0f13" stroke="${col}" stroke-width="2"/><path d="M23 12l3.2 6.6 7.2 1-5.2 5 1.3 7.2L23 28.4l-6.5 3.4 1.3-7.2-5.2-5 7.2-1z" fill="${col}" opacity=".9"/></svg>`;
async function trophiesTab(host, id) {
  host.innerHTML = '<div class="pn"><p class="empty">Counting trophies…</p></div>';
  const d = await api('trophies', {id});
  let cat = 'All';
  const cats = ['All', ...new Set(d.list.map(t => t.cat))];
  const card = t => {
    const col = t.level ? TIERC[t.tier] : 'var(--ln2)';
    const pct = t.next ? Math.min(100, (t.have - t.prev) / (t.next - t.prev) * 100) : 100;
    return `<div class="troph${t.level ? '' : ' none'}${t.scar ? ' scar' : ''}" style="--tc:${col}">${medal(t, col)}
      <div><div class="tn">${esc(t.name)}</div><div class="td">${esc(t.desc)}</div>
       <div class="tp"><span class="bar"><i style="width:${pct}%"></i></span><span class="num">${tval(t, t.have)}${t.next ? ' / ' + tval(t, t.next) : ''}</span></div>
       <div class="tl">${t.levels.map((_, i) => `<i class="${i < t.level ? 'on' : ''}"></i>`).join('')}<span>${t.level ? `${esc(t.tier)} · level ${t.level} of ${t.max}` : 'Not yet'}${t.points ? ` · ${n0(t.points)} pts` : ''}</span></div></div></div>`;
  };
  const draw = () => {
    host.innerHTML = `<div class="pn"><div class="tsum"><div><b class="num">${n0(d.points)}</b><span>Trophy points</span></div><div><b class="num">${d.earned} <small>of ${d.total}</small></b><span>Trophies</span></div><div><b class="num">${d.levels} <small>of ${d.maxLevels}</small></b><span>Levels</span></div>
      <div class="seg" role="group" aria-label="Category">${cats.map(c => `<button class="btn" data-tc="${esc(c)}" aria-pressed="${c === cat}">${esc(c)}</button>`).join('')}</div></div>
      <div class="tgrid2">${d.list.filter(t => cat === 'All' || t.cat === cat).sort((a, b) => (b.level > 0) - (a.level > 0) || b.level / b.max - a.level / a.max).map(card).join('')}</div>
      <p class="sub" style="margin:0;padding:0 14px 12px">From public, non-NPC killmails stored on ${esc(SITE)}. Battle scars score no points. Updated every few hours.${d.ready ? '' : ' Older kills are still being counted.'}</p></div>`;
    $$('[data-tc]', host).forEach(b => b.onclick = () => { cat = b.dataset.tc; draw(); });
  };
  draw();
}

/* ---------- hosted boards: one alliance or corp on its own subdomain ---------- */
const logoOf = (h, s) => pic[h.kind](h.id, s);
const monthYear = t => new Date(t * 1000).toLocaleDateString(LOC, {month: 'long', year: 'numeric', timeZone: 'UTC'});
function hostedHero(d) {
  const h = HOSTED, dy = d.day, eff = dy.isk + dy.lisk ? Math.round(dy.isk / (dy.isk + dy.lisk) * 100) : null;
  const lg = h.logo || logoOf(h, 128), an = h.announce;
  return `${an ? `<div class="hann" role="status"><span>${esc(an.text)}</span>${an.link ? `<a class="btn" href="${esc(an.link)}" target="_blank" rel="noopener">Read more</a>` : ''}</div>` : ''}<section class="hhero" style="--lg:url('${esc(lg)}')">
   <img class="hlogo" src="${esc(lg)}" width="128" height="128" alt="">
   <div class="hht"><div class="hkind">${h.kind === 'alliance' ? 'Alliance' : 'Corporation'} killboard${h.ticker ? ` <span class="tk">[${esc(h.ticker)}]</span>` : ''}</div>
    <h1 translate="no">${esc(h.name)}</h1>${h.banner ? `<p class="hban" translate="no">${esc(h.banner)}</p>` : ''}
    <div class="facts" id="facts"></div>
    <div class="hlinks"><a class="btn pri" href="#/${h.kind}/${h.id}">Stats and intel</a><a class="btn" href="#/kills">Search our kills</a><a class="btn" href="#/battles">Our battles</a><a class="btn" href="#/report/${thisMonth()}">This month</a>${(h.links || []).map(l => `<a class="btn" href="${esc(l.url)}" target="_blank" rel="noopener">${esc(l.label)}</a>`).join('')}${h.visibility === 'members' ? '' : '<a class="btn" href="rss.php">RSS</a>'}</div></div>
   <div class="htick">
    <div><b class="num" style="color:var(--kill)">${n0(dy.kills)}</b><span>Kills, 24 hours</span></div>
    <div><b class="num" style="color:var(--loss)">${n0(dy.losses)}</b><span>Losses, 24 hours</span></div>
    <div><b class="num" style="color:var(--gold)">${isk(dy.isk)}</b><span>ISK destroyed, 24 hours</span></div>
    <div><b class="num">${eff == null ? '–' : eff + '%'}</b><span>ISK efficiency, 24 hours</span></div>
    <div class="wide"><b class="num">${n0(d.total)}</b><span>Killmails${d.since ? ` since ${monthYear(d.since)}` : ''}</span></div>
   </div></section>`;
}
function hostedSide(d, topBox) {
  const t = d.tops;
  return `${secOn('pilots') ? topBox('Top pilots', t.characters, 'character') : ''}${secOn('ships') ? topBox('Ships we fly', t.ships, 'ship') : ''}${secOn('targets') ? topBox('Favourite targets', t.targets, 'alliance') : ''}${secOn('killers') ? topBox('Who kills us', t.killers, 'alliance') : ''}${secOn('systems') ? topBox('Where we fight', t.systems, 'system') : ''}
   ${d.losses && d.losses.length && secOn('losses') ? `<div class="pn"><div class="ph">Worst losses<span class="sp"></span><span style="text-transform:none;letter-spacing:0;font-weight:500">${d.days ? d.days + ' days' : 'All stored'}</span></div>${d.losses.map((k, i) => `<a class="trow" href="#/kill/${k.id}"><span class="r">${i + 1}</span>${im(pic.icon(k.ship.id, 64), 32)}<span class="nm">${esc(k.ship.name)} <span class="sub">${esc(k.v.char?.name || '')}</span></span><span class="c num" style="color:var(--loss)">${isk(k.value)}</span></a>`).join('')}</div>` : ''}`;
}

const secOn = k => !HOSTED || !HOSTED.sections || HOSTED.sections[k] !== false;
const boardLogin = (next, fresh) => `${HOSTED.main}/login.php?board=${encodeURIComponent(HOSTED.slug)}${fresh ? '&fresh=1' : ''}&next=${encodeURIComponent(next || '#/')}`;
/** The top-right corner on a board: its own login, separate from the main site's. */
function drawBoardAcct(a) {
  const full = `<a href="${esc(HOSTED.main)}/#/${HOSTED.kind}/${HOSTED.id}">Full page on ${esc(HOSTED.brand || 'Wrecklog')}</a>`;
  if (!BME) { a.innerHTML = `<a class="btn" href="${boardLogin(HASH())}">Log in</a>`; return; }
  a.innerHTML = `<div class="menu"><button class="who btn" type="button" aria-expanded="false" style="padding:0 8px 0 0;min-height:40px">${im(pic.character(BME.id, 64), 34)}<span style="text-align:left"><span class="n" style="display:block">${esc(BME.name)}</span><span class="m">${BME.admin ? 'Board admin' : BME.member ? 'Member' : 'Visitor'}</span></span></button>
   <div hidden>${BME.admin ? '<a href="#/admin">Board admin</a>' : ''}${full}<div class="sep"></div>
   <form method="post" action="logout.php"><input type="hidden" name="csrf" value="${esc(CSRF)}"><button type="submit">Log out</button></form></div></div>`;
  const btn = $('.menu > button', a), box = $('.menu > div', a);
  btn.onclick = e => { e.stopPropagation(); box.hidden = !box.hidden; btn.setAttribute('aria-expanded', !box.hidden); };
  document.addEventListener('click', e => { if (!a.contains(e.target)) { box.hidden = true; btn.setAttribute('aria-expanded', false); } });
}
function membersGate() {
  return `<div class="wrap"><section class="gate pn"><img src="${esc(HOSTED.logo || logoOf(HOSTED, 128))}" width="96" height="96" alt="">
   <h1>${esc(HOSTED.name)}</h1><p>This killboard is for members of the ${HOSTED.kind === 'alliance' ? 'alliance' : 'corporation'} only.</p>
   ${BME ? `<p class="sub">You're logged in as ${esc(BME.name)}, who isn't a member. If you've just joined, it can take an hour for EVE to tell us.</p>` : ''}
   <p><a class="btn pri" href="${boardLogin(HASH(), !!BME)}">${BME ? 'Log in with another character' : 'Log in with EVE Online'}</a></p></section></div>`;
}

/* ---------- a board's own admin panel ---------- */
const THEME_SW = {wrecklog: ['#05070a', '#0e1318', '#5fb4d6'], amarr: ['#0f0b07',  '#1a140c',  '#d7ac57'],
  caldari: ['#070b10',  '#0d141c',  '#7fb7e0'], gallente: ['#05100e',  '#0a1916',  '#3fd0a7'], minmatar: ['#110b08',  '#1b120d',  '#e2a387'],
  angel: ['#120a05',  '#1a100a',  '#e8833a'], bloodraiders: ['#0d0506',  '#16090a',  '#e85050'], concord: ['#060a10',  '#0c121c',  '#9cc9ff'],
  drifters: ['#030405',  '#06090b',  '#bff6ff'], edencom: ['#05080d',  '#0a0f18',  '#4fb8ff'], guristas: ['#0b0a08',  '#14120e',  '#f2c230'],
  jove: ['#060a06',  '#0c120c',  '#6fd6a0'], mordus: ['#08090b',  '#101215',  '#e84a42'], ore: ['#0c0a06',  '#16130d',  '#e0a22c'],
  sansha: ['#06090a',  '#0c1111',  '#8fd14f'], serpentis: ['#07080b',  '#0e0e14',  '#b5e61d'], sisters: ['#0d0809',  '#181011',  '#e66363'],
  triglavian: ['#0c0605', '#160c0a', '#e8503c'], photon: ['#050709', '#0c1014', '#6cc6dc']};
const LOCK_SVG = '<svg class="lock" width="14" height="14" viewBox="0 0 24 24" aria-label="Locked" fill="none" stroke="currentColor" stroke-width="2"><rect x="5" y="11" width="14" height="10" rx="1"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>';
/** Each faction theme's Google Fonts (from looks/supporters.php), and which themes are free; filled from the server's answers. */
const THEME_FONT = {}, THEME_FREE = new Set(['wrecklog', 'amarr', 'caldari', 'gallente', 'minmatar']);
/** The animated backdrop (assets/scene.js, from EVE-Skillsheet): loaded the first time a page shows a theme that has one
    (body.thscene: on unless the admin turned it off; html.nosc: this visitor turned it off), and rebuilt or taken away
    when the theme or either switch changes. */
let sceneLoad = null;
function sceneSync() {
  if (window.essScene) { window.essScene(); return; }   // it builds the theme's scene, or removes it when there is none
  if (!document.body.classList.contains('thscene') || document.documentElement.classList.contains('nosc') || sceneLoad) return;
  sceneLoad = document.createElement('script'); sceneLoad.src = document.querySelector('script[data-scene]').dataset.scene;
  document.head.appendChild(sceneLoad);
}
/** Load a theme's fonts when it starts showing (a preview, or a visitor's own pick); the page head does it on a fresh load. */
function themeFont(t) {
  const q = THEME_FONT[t]; let l = document.getElementById('wlthf');
  if (!q) return;
  const href = `https://fonts.googleapis.com/css2?${q}&display=swap`;
  if (l && l.href === href) return;
  if (!l) { l = document.createElement('link'); l.rel = 'stylesheet'; l.id = 'wlthf'; document.head.appendChild(l); }
  l.href = href;
}
const BTABS = [['', 'Overview'], ['branding', 'Look'], ['front', 'Front page'], ['links', 'Links'], ['access', 'Access'], ['discord', 'Discord'], ['admins', 'Admins'], ['activity', 'Activity']];
let boardLook = null, admTab = '';
// which backdrop ships have a cut-out (id → version) and each scene's light colour, filled in by the look editor
const SHIP_CUT = {}, BG_TINTS = {};
/** A scene setting: 'theme' (the theme's own), a scene's key, or '' (none). true/false came from before 1.59. */
const animPick = v => v === true || v == null ? 'theme' : v === false ? '' : String(v);
/** The scene a pick shows on a theme (anim_resolve in looks.php): Photon's for themes without one. */
const animKey = (list, pick, theme) => { const k = pick === 'theme' ? theme : pick; return (list || []).some(s => s.k === k) ? k : 'photon'; };
const animThumb = (list, k) => ((list || []).find(s => s.k === k) || {}).thumb || '';
const animName = (list, k) => ((list || []).find(s => s.k === k) || {}).name || k;
/**
 * Tiles for the animated scenes, each with CCP's screenshot: lead = tiles to put first, as [value, label, picture or '',
 * small note, text in place of a picture]; cur = the value picked (marked Active); lockd(value) = a supporter scene.
 */
function animTiles(name, list, cur, lockd, lead) {
  const tile = (k, label, thumb, note, ph) => { const lk = lockd(k), on = k === cur;
    return `<label class="bgt anm${lk ? ' lck' : ''}${on ? ' on' : ''}"${lk ? ' title="Supporter scene"' : ''}><input type="radio" name="${name}" value="${esc(k)}" ${on ? 'checked' : ''}${lk ? ' disabled' : ''}>`
      + (thumb ? `<img src="${esc(thumb)}" width="160" height="90" alt="" loading="lazy" referrerpolicy="no-referrer">` : `<i class="anph" aria-hidden="true">${esc(ph || '')}</i>`)
      + `<span>${esc(label)}${note ? ` <small>${esc(note)}</small>` : ''}</span>${on ? '<b class="bgpos">Active</b>' : ''}${lk ? LOCK_SVG : ''}</label>`; };
  return `<div class="bgs anims" role="radiogroup" aria-label="Animated scene">${lead.map(t => tile(...t)).join('')}${(list || []).map(s => tile(s.k, s.name, s.thumb)).join('')}</div>`;
}
/** Show a look on this page right now (same rules as look_body in looks.php). Put back on leaving if it isn't saved. */
function lookPreview(L) {
  const b = document.body, base = b.dataset.assets || '';
  if (!boardLook) { boardLook = {t: b.dataset.theme, s: b.getAttribute('style') || '', c: b.className, sc: b.dataset.scene || ''}; addEventListener('hashchange', lookRestore, {once: true}); }
  b.dataset.theme = L.theme; b.setAttribute('style', ''); themeFont(L.theme);
  const set = (k, v) => b.style.setProperty(k, v);
  if (L.theme === 'custom') { const c = L.custom;
    [['--bg', c.bg], ['--pa', c.pa], ['--ln', c.ln], ['--ac', c.ac], ['--pb', `color-mix(in srgb,${c.pa} 90%,#fff)`], ['--ln2', `color-mix(in srgb,${c.ln} 72%,#fff)`], ['--in', `color-mix(in srgb,${c.bg} 55%,${c.pa})`],
     ['--hv', `color-mix(in srgb,${c.pa} 84%,${c.ac})`], ['--ac2', `color-mix(in srgb,${c.ac} 55%,#fff)`], ['--g1', `color-mix(in srgb,${c.ac} 22%,${c.bg})`], ['--g2', `color-mix(in srgb,${c.pa} 60%,${c.bg})`]].forEach(([k, v]) => set(k, v));
  } else if (L.accent) { set('--ac', L.accent); set('--ac2', `color-mix(in srgb,${L.accent} 55%,#fff)`); }
  // full addresses: a relative url() inside a CSS variable is resolved against app.css (…/assets/), not the page,
  // which asked for assets/assets/bg/… and left the background black until a reload
  const abs = p => new URL(base + p, document.baseURI).href;
  const g = L.bg, scene = id => `url('${abs(`assets/bg/${id}.jpg?r=3`)}')`;
  b.classList.remove('has-bg', 'bg-ship', 'bg-cut', 'bg-ship2', 'bg-cut2');
  const pk = animPick(L.scene); b.classList.toggle('thscene', pk !== '');
  if (pk && pk !== 'theme') b.dataset.scene = pk; else delete b.dataset.scene;
  sceneSync();
  if (g.kind !== 'none') {
    b.classList.add('has-bg'); set('--bgdim', g.dim + '%'); set('--bgd', g.dim / 100);
    if (g.kind === 'scene') set('--bgimg', scene(g.id));
    if (g.kind === 'ship') { b.classList.add('bg-ship'); set('--bgimg', scene(g.scene)); set('--bgtint', BG_TINTS[g.scene] || '#8fb8d8');
      // SHIP_CUT holds "file&v=version" for each ship whose cut-out has been drawn
      const shipUrl = id => SHIP_CUT[id] ? `url('${abs(`bg.php?f=${SHIP_CUT[id]}`)}')` : `url('${pic.render(id, 1024)}')`;
      if (SHIP_CUT[g.id]) b.classList.add('bg-cut');
      set('--bgship', shipUrl(g.id));
      if (g.id2 && +g.id2 !== +g.id) { b.classList.add('bg-ship2'); if (SHIP_CUT[g.id2]) b.classList.add('bg-cut2'); set('--bgship2', shipUrl(g.id2)); } }
    if (g.kind === 'upload') set('--bgimg', `url('${abs(`bg.php?f=${encodeURIComponent(g.file)}`)}')`);
  }
}
/** The same readability rules as look_custom_problem in looks.php (WCAG contrast ratios). */
function lookProblem(c) {
  const lum = h => { const v = [1, 3, 5].map(i => parseInt(h.substr(i, 2), 16) / 255).map(x => x <= 0.03928 ? x / 12.92 : ((x + 0.055) / 1.055) ** 2.4); return 0.2126 * v[0] + 0.7152 * v[1] + 0.0722 * v[2]; };
  const cr = (a, b) => { const [x, y] = [lum(a), lum(b)]; return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
  if (cr('#c8d0d7', c.pa) < 7) return 'The panel colour is too light: text on it would be hard to read. Pick a darker one.';
  if (cr('#7e8a95', c.pa) < 3.6) return 'The panel colour is too light for the smaller grey text. Pick a darker one.';
  if (cr('#c8d0d7', c.bg) < 8) return 'The background colour is too light. Pick a darker one.';
  if (cr(c.ac, c.pa) < 3) return 'The accent colour is too close to the panel colour to stand out. Pick a brighter accent.';
  return '';
}
/* A saved look shows at once in this site's other open tabs too, not only after they reload */
const LOOK_BC = (() => { try { return new BroadcastChannel('wl-look'); } catch (e) { return null; } })();
function lookShare(L) { try { LOOK_BC && LOOK_BC.postMessage({host: location.host, look: JSON.parse(JSON.stringify(L))}); } catch (e) {} }
if (LOOK_BC) LOOK_BC.onmessage = e => {
  if (!e.data || e.data.host !== location.host || !e.data.look) return;
  const keep = boardLook; boardLook = null; lookPreview(e.data.look); boardLook = keep && {t: document.body.dataset.theme, s: document.body.getAttribute('style') || '', c: document.body.className, sc: document.body.dataset.scene || ''};
};
function lookRestore() { if (boardLook) { const b = document.body; b.dataset.theme = boardLook.t; b.setAttribute('style', boardLook.s); b.className = boardLook.c; if (boardLook.sc) b.dataset.scene = boardLook.sc; else delete b.dataset.scene; boardLook = null; sceneSync(); } }

/**
 * The look editor, used by Site admin (main site) and each board's admin panel.
 * d: {look, themes, scenes, ships}; save(changes) and upload(dataUrl) return promises; upload resolves to the new look.
 */
function lookEditor(host, d, save, upload, cutter) {
  let L = JSON.parse(JSON.stringify(d.look));
  Object.assign(BG_TINTS, d.tints || {}); (d.ships || []).forEach(sh => { if (sh.cut) SHIP_CUT[sh.id] = sh.cut; });
  Object.assign(THEME_FONT, d.fonts || {});
  // faction themes are for supporters: shown, but locked, unless this admin has unlocked them (or the board already uses one)
  const locked = k => !d.unlocked && d.free && k !== 'custom' && !d.free.includes(k) && k !== d.look.theme;
  // the same for the animated scenes: each is locked like its theme (Match the theme and Off never are)
  const sLocked = k => k !== '' && k !== 'theme' && !d.unlocked && d.free && !d.free.includes(k) && k !== animPick(d.look.scene);
  const base = document.body.dataset.assets || '';
  const sw = k => k === 'custom' ? [L.custom.bg, L.custom.pa, L.custom.ac] : (THEME_SW[k] || THEME_SW.wrecklog);
  const draw = () => {
    const g = L.bg, pk = animPick(L.scene), shown = pk ? animKey(d.anim, pk, L.theme) : '';
    host.innerHTML = `<form class="form pn lookf"><div class="ph">Theme</div><div class="bpad">
      <div class="themes" role="radiogroup" aria-label="Theme">${[...Object.entries(d.themes), ['custom', 'Your own colours']].map(([k, l]) => `<label class="thm${locked(k) ? ' lck' : ''}"${locked(k) ? ' title="Supporter theme"' : ''}><input type="radio" name="theme" value="${k}" ${L.theme === k ? 'checked' : ''}${locked(k) ? ' disabled' : ''}><span class="sw">${sw(k).map(c => `<i style="background:${c}"></i>`).join('')}</span><span>${esc(l)}</span>${locked(k) ? LOCK_SVG : ''}</label>`).join('')}</div>
      ${Object.keys(d.themes).some(locked) ? `<p class="hint">Locked themes are for supporters. ${esc(d.how || '')}</p>` : ''}
      ${L.theme === 'custom' ? `<div class="cust">${[['bg', 'Background'], ['pa', 'Panels'], ['ln', 'Borders'], ['ac', 'Accent']].map(([k, l]) => `<label>${l}<span class="cpick"><input type="color" name="c_${k}" value="${L.custom[k]}"><code>${L.custom[k]}</code></span></label>`).join('')}</div>
        <p class="hint">Text stays the same light grey, so the background and panels need to stay dark enough to read it.</p><p class="cwarn" role="status">${esc(lookProblem(L.custom))}</p>`
      : `<label class="ck"><input type="checkbox" name="own" ${L.accent ? 'checked' : ''}> Use my own accent colour</label>${L.accent ? `<label class="acc">Accent colour<input type="color" name="accent" value="${L.accent}"></label>` : ''}`}</div>
      <div class="ph">Background</div><div class="bpad">
      <h4 class="bgg">Animated EVE scene</h4>
      <p class="hint">CCP's official screenshot for each faction, slowly drifting, with ships fighting, cynos lighting and jumps behind the page, as on EVE-Skillsheet. ${shown ? `Showing now: <b>${esc(animName(d.anim, shown))}</b>.` : 'Off: the picture below shows instead.'}</p>
      ${animTiles('scn', d.anim, pk, sLocked, [['theme', 'Match the theme', animThumb(d.anim, animKey(d.anim, 'theme', L.theme)), animName(d.anim, animKey(d.anim, 'theme', L.theme)), ''], ['', 'Off', '', '', 'No animation']])}
      ${(d.anim || []).some(s => sLocked(s.k)) ? `<p class="hint">Locked scenes are for supporters. ${esc(d.how || '')}</p>` : ''}
      <h4 class="bgg">${pk ? 'Still picture' : 'Background picture'}</h4>
      <p class="hint">${pk ? 'Under the animated scene: visitors who turn animation off in Display settings see this instead.' : 'Shows behind the page.'}</p>
      <div class="bgk" role="radiogroup" aria-label="Background">${[['none', 'None'], ['scene', 'Space scene'], ['ship', 'Ship backdrop'], ['upload', 'Your own picture']].map(([k, l]) => `<label class="btn"><input type="radio" name="bgk" value="${k}" ${g.kind === k ? 'checked' : ''}> ${l}</label>`).join('')}</div>
      ${g.kind === 'scene' || g.kind === 'ship' ? `<p class="hint">${g.kind === 'ship' ? 'Space behind the ship' : 'Original space scenes, made for Wrecklog'}</p><div class="bgs">${Object.entries(d.scenes).map(([k, l]) => `<label class="bgt"><input type="radio" name="scene" value="${k}" ${(g.kind === 'scene' ? g.id : g.scene) === k ? 'checked' : ''}><img src="${base}assets/bg/${k}-t.jpg?r=3" width="160" height="90" alt=""><span>${esc(l)}</span></label>`).join('')}</div>` : ''}
      ${g.kind === 'ship' ? `<p class="hint">${cutter ? 'Ship' : "Ship, from CCP's image server"}</p><p class="hint">Pick one ship, or two to have them face each other across the page. The first sits on the right, the second on the left.</p><p class="hint cutm" role="status"></p>
        ${[...new Set(d.ships.map(sh => sh.group || ''))].map(grp => `${grp ? `<h4 class="bgg">${esc(grp)}</h4>` : ''}<div class="bgs ships">${d.ships.filter(sh => (sh.group || '') === grp).map(sh => { const at = +g.id === sh.id ? 'Right' : +g.id2 === sh.id ? 'Left' : '';
          return `<label class="bgt${at ? ' on' : ''}"><input type="checkbox" name="ship" value="${sh.id}" ${at ? 'checked' : ''}><img src="${pic.render(sh.id, 256)}" width="120" height="120" alt="" loading="lazy"><span>${esc(sh.name)}</span>${at ? `<b class="bgpos">${at}</b>` : ''}</label>`; }).join('')}</div>`).join('')}
        ${g.id2 ? '<p><button type="button" class="btn swap">Swap sides</button></p>' : ''}` : ''}
      ${g.kind === 'upload' ? `<div class="bgup">${g.file ? `<img src="${base}bg.php?f=${encodeURIComponent(g.file)}" alt="Your background" width="240" height="135">` : ''}<div><p class="hint">An EVE screenshot or wallpaper: JPEG, PNG or WebP, at least 1280 × 720, up to 6 MB.</p>
        <label class="btn pri up">${g.file ? 'Upload a different picture' : 'Upload a picture'}<input type="file" name="bgfile" accept="image/jpeg,image/png,image/webp" hidden></label> <span class="msg upm" role="status"></span></div></div>` : ''}
      ${g.kind !== 'none' ? `<label>How dark behind the panels <span class="hint">${g.dim}%</span><input type="range" name="dim" min="30" max="92" step="2" value="${g.dim}"></label>` : ''}
      <p class="hint">Changes show on this page as you pick them. Visitors see them once you save.</p>
      <div class="row"><button class="btn pri" type="submit">Save look</button><span class="msg" role="status"></span></div></div></form>`;
    const f = $('form', host);
    $$('input[name=theme]', f).forEach(r => r.onchange = () => { L.theme = r.value; if (r.value !== 'custom' && !L.accent) {} lookPreview(L); draw(); });
    $$('input[name=scn]', f).forEach(r => r.onchange = () => { L.scene = r.value; lookPreview(L); draw(); });
    if (f.own) f.own.onchange = () => { L.accent = f.own.checked ? (THEME_SW[L.theme] || THEME_SW.wrecklog)[2] : ''; lookPreview(L); draw(); };
    if (f.accent) f.accent.oninput = () => { L.accent = f.accent.value; lookPreview(L); };
    $$('.cust input[type=color]', f).forEach(i => i.oninput = () => { L.custom[i.name.slice(2)] = i.value; i.nextElementSibling.textContent = i.value; $('.cwarn', f).textContent = lookProblem(L.custom); lookPreview(L); });
    $$('input[name=bgk]', f).forEach(r => r.onchange = () => { const k = r.value; L.bg.kind = k;
      if (k === 'scene' && !d.scenes[L.bg.id]) L.bg.id = L.bg.scene || 'deep-space';
      if (k === 'ship' && !d.ships.some(x => x.id === +L.bg.id)) L.bg.id = String(d.ships[0].id);
      if (k !== 'upload' || L.bg.file) lookPreview(L); draw(); });
    $$('input[name=scene]', f).forEach(r => r.onchange = () => { if (L.bg.kind === 'scene') L.bg.id = r.value; else L.bg.scene = r.value; lookPreview(L); });
    // one or two ships: ticking a third replaces the one on the left; the right-hand ship can't be unticked while it's the only one
    $$('input[name=ship]', f).forEach(r => r.onchange = () => { const v = r.value, B = L.bg;
      if (r.checked) B.id2 = v;
      else if (+v === +B.id2) B.id2 = '';
      else if (B.id2) { B.id = B.id2; B.id2 = ''; }
      else { r.checked = true; return; }
      lookPreview(L); draw(); });
    if ($('.swap', f)) $('.swap', f).onclick = () => { const B = L.bg; [B.id, B.id2] = [B.id2, B.id]; lookPreview(L); draw(); };
    if (f.dim) f.dim.oninput = () => { L.bg.dim = +f.dim.value; $('.hint', f.dim.parentElement).textContent = f.dim.value + '%'; lookPreview(L); };
    if (f.bgfile) f.bgfile.onchange = () => { const file = f.bgfile.files[0], m = $('.upm', f); if (!file) return;
      if (file.size > 6291456) { m.textContent = 'That file is over 6 MB.'; return; }
      const rd = new FileReader(); rd.onload = async () => { m.textContent = 'Uploading…'; try { const nl = await upload(rd.result); L.bg = nl.bg; lookPreview(L); boardLook = null; lookShare(L); draw(); } catch (x) { m.textContent = x.message; } }; rd.readAsDataURL(file); };
    f.onsubmit = async e => { e.preventDefault(); const m = $('.row .msg', f); m.textContent = 'Saving…';
      const body = {theme: L.theme, scene: animPick(L.scene), accent: L.theme === 'custom' ? '' : L.accent, bg: {kind: L.bg.kind, id: L.bg.id, id2: L.bg.id2 || '', scene: L.bg.scene, dim: L.bg.dim}};
      if (L.theme === 'custom') body.custom = L.custom;
      // keep the look from the moment Save is pressed, so leaving before the answer comes back doesn't undo it
      const was = boardLook; boardLook = null;
      try { const r = await save(body); m.textContent = r.changed && r.changed.length ? 'Saved. Visitors see it now.' : 'Nothing changed.'; d.look = JSON.parse(JSON.stringify(L)); lookShare(L); }
      catch (x) { m.textContent = x.message; boardLook = was; } };
  };
  draw();
  // Site admin only: draw each backdrop ship from its 3D model on a clear background, once, so it sits in the
  // chosen scene instead of in a square of CCP's render backdrop. Runs in the background while the editor is open.
  if (cutter && d.ships && d.ships.some(sh => !sh.cut)) (async () => {
    const note = t => { const m = $('.cutm', host); if (m) m.textContent = t; };
    try { await loadViewer(); } catch (e) { return; }
    if (!window.SV || !window.SV.bake) return;
    // the ships in use first, so the preview turns into the cut-out soonest
    const todo = d.ships.filter(sh => !sh.cut).sort((a, b) => [+L.bg.id, +L.bg.id2].includes(b.id) - [+L.bg.id, +L.bg.id2].includes(a.id));
    for (const [i, sh] of todo.entries()) {
      if (!host.isConnected) return;
      note(`Preparing ship backdrops from their 3D models: ${i + 1} of ${todo.length}…`);
      try { const png = await window.SV.bake(sh.id, 1400); const r = await cutter(sh.id, png); (r.ships || []).forEach(x => { if (x.cut) { SHIP_CUT[x.id] = x.cut; sh.cut = x.cut; } }); if (L.bg.kind === 'ship' && (+L.bg.id === sh.id || +L.bg.id2 === sh.id)) lookPreview(L); }
      catch (e) { /* no 3D model for this hull: it keeps CCP's render */ }
    }
    note('');
  })();
}

async function viewBoardAdmin(tab = '') {
  const gate = (msg, again) => { main().innerHTML = `<div class="wrap"><section class="gate pn"><h1>Board admin</h1><p>${msg}</p>
    <p><a class="btn pri" href="${boardLogin('#/admin', again)}">${again ? 'Log in again' : 'Log in with EVE Online'}</a></p><p class="sub">Only ${esc(HOSTED.name)}'s owner and the admins they added can open this. Log in with that exact character, not an alt.</p></section></div>`; };
  if (!BME) { gate(`Log in with your EVE character to manage ${esc(HOSTED.name)}.`, false); return; }
  main().innerHTML = '<div class="skel" role="status">Loading…</div>';
  let d;
  try { d = await api('b_admin'); } catch (e) {
    if (e.status === 401 || e.status === 403) { gate(esc(e.message), true); return; }
    throw e;
  }
  const st = d.settings, S = d.site;
  if (!BTABS.some(t => t[0] === tab)) tab = '';
  const nav = BTABS.map(([k, l]) => `<a href="#/admin${k ? '/' + k : ''}" ${k === tab ? 'aria-current="page"' : ''}>${l}</a>`).join('');
  const body = {
    '': () => {
      const todo = [[!!S.logo, 'Upload your own logo', 'branding'], [!!S.banner, 'Add a line of banner text', 'branding'], [S.theme !== 'wrecklog' || !!S.accent, 'Pick a theme', 'branding'], [d.discord.set, 'Post kills to your Discord', 'discord'], [st.links.length > 0, 'Add links (Discord invite, recruitment)', 'links'], [d.admins.extra.length > 0, 'Add other admins', 'admins']];
      return `<div class="bstat"><div><b class="num">${n0(d.stats.kills)}</b><span>Killmails on this board</span></div><div><b class="num">${d.stats.first ? monthYear(d.stats.first) : '–'}</b><span>History goes back to</span></div>
        <div><b class="num">${1 + d.admins.extra.length}</b><span>Owner and admins</span></div><div><b>${st.visibility === 'members' ? 'Members only' : 'Public'}</b><span>Who can see it</span></div></div>
       <div class="pn"><div class="ph">Your board</div><div class="bpad"><p><a href="${esc(S.url)}">${esc(S.url.replace(/^https?:\/\//, ''))}</a> · live since ${d.stats.approved ? new Date(d.stats.approved * 1000).toLocaleDateString(LOC, {day: 'numeric', month: 'long', year: 'numeric'}) : 'today'}</p>
        <ul class="todo">${todo.map(([ok, l, t]) => `<li class="${ok ? 'y' : ''}"><span aria-hidden="true">${ok ? '✓' : '○'}</span><a href="#/admin/${t}">${l}</a></li>`).join('')}</ul></div></div>`;
    },
    branding: () => `<form class="form pn bf" id="bf"><div class="ph">Name and banner</div><div class="bpad">
       <label>Board name<input type="text" name="name" value="${esc(S.name)}" maxlength="60" required></label>
       <label>Banner text<span class="hint">One line under the name: a motto, or a recruitment note.</span><input type="text" name="banner" value="${esc(S.banner)}" maxlength="240"></label>
       <div class="row"><button class="btn pri" type="submit">Save</button><span class="msg" role="status"></span></div></div></form>
      <div class="pn"><div class="ph">Logo</div><div class="bpad blogo"><img src="${esc(S.logo || logoOf(S, 128))}" width="96" height="96" alt="Current logo" id="lgimg">
       <div><p>${S.logo ? 'Your own logo.' : 'The in-game logo. Upload your own to replace it.'}</p><p class="hint">PNG, JPEG or WebP, square, 12 to 1024 pixels, up to 1 MB. A transparent background looks best; small icons are kept sharp.</p>
       <div class="row"><label class="btn pri up">Upload a logo<input type="file" id="lgf" accept="image/png,image/jpeg,image/webp" hidden></label>${S.logo ? '<button class="btn" type="button" id="lgr">Use the in-game logo</button>' : ''}<span class="msg" id="lgm" role="status"></span></div></div></div></div>
      <div id="lookx"></div>`,
    front: () => `<form class="form pn" id="ff"><div class="ph">Sections</div><div class="bpad"><div class="checks">${Object.entries(d.sections).map(([k, l]) => `<label class="ck"><input type="checkbox" name="s_${k}" ${st.sections[k] ? 'checked' : ''}> ${esc(l)}</label>`).join('')}</div>
       <label>Kill feed shows<select name="feed">${Object.entries(d.feeds).map(([k, l]) => `<option value="${k}" ${st.feed === k ? 'selected' : ''}>${esc(l)}</option>`).join('')}</select></label></div>
       <div class="ph">Announcement</div><div class="bpad"><label>Text<span class="hint">Shown in a bar above everything. Leave empty for none.</span><input type="text" name="an_text" value="${esc(st.announce.text)}" maxlength="200"></label>
       <label>Link<span class="hint">Optional, https:// only.</span><input type="url" name="an_link" value="${esc(st.announce.link)}" placeholder="https://"></label>
       <label>Take it down after<span class="hint">Optional. Leave empty to keep it up until you remove it.</span><input type="date" name="an_until" value="${st.announce.until ? new Date(st.announce.until * 1000).toISOString().slice(0, 10) : ''}"></label>
       <div class="row"><button class="btn pri" type="submit">Save</button><span class="msg" role="status"></span></div></div></form>`,
    links: () => `<form class="form pn" id="lf"><div class="ph">Links</div><div class="bpad"><p class="hint">Up to 6 buttons under your name, such as your Discord invite, recruitment form or website. https:// only.</p>
       <div class="lrows">${[0, 1, 2, 3, 4, 5].map(i => `<div class="lrow"><input type="text" name="l${i}" value="${esc(st.links[i]?.label || '')}" placeholder="Label" maxlength="30" aria-label="Link ${i + 1} label"><input type="url" name="u${i}" value="${esc(st.links[i]?.url || '')}" placeholder="https://" aria-label="Link ${i + 1} address"></div>`).join('')}</div>
       <div class="row"><button class="btn pri" type="submit">Save links</button><span class="msg" role="status"></span></div></div></form>`,
    access: () => `<form class="form pn" id="af"><div class="ph">Who can see this board</div><div class="bpad"><div class="radio">
       <label><input type="radio" name="vis" value="public" ${st.visibility === 'public' ? 'checked' : ''}><span><b>Everyone</b><br><span class="hint">Anyone with the address can browse it.</span></span></label>
       <label><input type="radio" name="vis" value="members" ${st.visibility === 'members' ? 'checked' : ''}><span><b>Members only</b><br><span class="hint">Visitors log in with EVE, and only pilots in the ${S.kind === 'alliance' ? 'alliance' : 'corporation'} (and your admins) get in. The kills themselves are still public on zKillboard; this hides the board.</span></span></label></div>
       <div class="row"><button class="btn pri" type="submit">Save</button><span class="msg" role="status"></span></div></div></form>`,
    discord: () => `<form class="form pn" id="df"><div class="ph">Discord</div><div class="bpad">
       <label>Webhook<span class="hint">${d.discord.set ? 'A webhook is set. Paste a new one to replace it.' : 'In Discord: channel settings › Integrations › Webhooks › New webhook › Copy webhook URL.'}</span><input type="url" name="hook" placeholder="${d.discord.set ? 'Webhook set' : 'https://discord.com/api/webhooks/…'}" autocomplete="off"></label>
       <div class="checks"><label class="ck"><input type="checkbox" name="kills" ${st.discord.kills ? 'checked' : ''}> Post kills</label><label class="ck"><input type="checkbox" name="losses" ${st.discord.losses ? 'checked' : ''}> Post losses</label><label class="ck"><input type="checkbox" name="monthly" ${st.discord.monthly ? 'checked' : ''}> Post a monthly report on the 1st</label>${d.discord.set ? '<label class="ck"><input type="checkbox" name="stop"> Stop posting (remove the webhook)</label>' : ''}</div>
       <label>Only post kills worth at least<span class="hint">ISK. 0 posts everything.</span><input type="number" name="min" min="0" step="1000000" value="${d.discord.min || 0}"></label>
       <div class="row"><button class="btn pri" type="submit">Save</button>${d.discord.set ? '<button class="btn" type="button" id="dtest">Send a test post</button>' : ''}<span class="msg" role="status"></span></div></div></form>`,
    admins: () => { const own = d.role === 'owner', A = d.admins;
      const away = a => a.in ? '' : ` <span class="pill off">Not in the ${S.kind === 'alliance' ? 'alliance' : 'corporation'}, so locked out</span>`;
      return `<div class="pn"><div class="ph">Admins</div><div class="bpad"><p class="hint">Only these pilots can open this page, each with their own character (not an alt), while they're in the ${S.kind === 'alliance' ? 'alliance' : 'corporation'}. Each one is tied to the EVE account they first log in from, so a character that's sold loses access. Nobody else gets in, not CEOs or directors automatically, and not the site admin.</p></div>
       <div class="prow">${im(pic.character(A.owner.id, 64), 28)}<span style="flex:1">${esc(A.owner.name)}${away(A.owner)}</span><span class="pill active">Owner</span></div>
       ${A.extra.map(a => `<div class="prow">${im(pic.character(a.id, 64), 28)}<span style="flex:1">${esc(a.name)} <span class="sub">added by <span translate="no">${esc(a.by)}</span> <span>${ago(a.added)}${a.seen ? '' : ' · hasn\'t logged in yet'}</span></span>${away(a)}</span>
         ${own ? `<button class="btn" data-own="${a.id}" type="button">Make owner</button><button class="btn" data-rm="${a.id}" type="button">Remove</button>` : a.id === d.me ? `<button class="btn" data-rm="${a.id}" type="button">Step down</button>` : ''}</div>`).join('')}
       ${own ? `<form class="form bpad addf" id="adf"><label>Add an admin<span class="hint">Their exact pilot name. They log in here with that character.</span><span class="row"><input type="text" name="who" required autocomplete="off" spellcheck="false"><button class="btn pri" type="submit">Add</button></span></label><span class="msg" role="status"></span></form>` : '<p class="bpad hint">Only the owner can add or remove admins.</p>'}</div>`; },
    activity: () => `<div class="pn"><div class="ph">Activity</div>${d.log.length ? d.log.map(l => `<div class="prow"><span class="sub" style="width:110px;flex:none">${ago(l.at)}</span><span style="flex:1"><b>${esc(l.who || 'Someone')}</b> ${esc(l.what.charAt(0).toLowerCase() + l.what.slice(1))}</span></div>`).join('') : '<p class="empty">No changes yet.</p>'}</div>`,
  };
  main().innerHTML = `<div class="wrap"><div class="khead"><div><h1>Board admin</h1><div class="sub">${esc(S.name)} · ${esc(S.url.replace(/^https?:\/\//, ''))}</div></div><a class="btn" href="#/">View the board</a></div>
   <div class="badm"><nav class="bnav" aria-label="Board admin sections">${nav}</nav><div class="bbody">${body[tab]()}</div></div></div>`;
  const save = async (form, data) => { const m = $('.msg', form); m.textContent = 'Saving…'; try { const r = await post('b_save', data); m.textContent = r.changed.length ? 'Saved.' : 'Nothing changed.'; boardLook = null; return true; } catch (x) { m.textContent = x.message; return false; } };
  const reloadSoon = () => setTimeout(() => location.reload(), 600);
  const f = id => $(id);
  if (f('#bf')) f('#bf').onsubmit = async e => { e.preventDefault(); if (await save(e.target, {name: e.target.name.value, banner: e.target.banner.value})) reloadSoon(); };
  if (f('#lookx')) lookEditor(f('#lookx'), {look: {theme: st.theme, scene: st.scene, accent: st.accent, custom: st.custom, bg: st.bg}, ...d.lookOpts},
    body => post('b_save', body), async data => (await post('b_bg', {data})).site && (await api('b_admin')).settings);
  if (f('#lgf')) f('#lgf').onchange = e => { const file = e.target.files[0]; if (!file) return; const m = f('#lgm');
    if (file.size > 1048576) { m.textContent = 'That file is over 1 MB.'; return; }
    const rd = new FileReader(); rd.onload = async () => { m.textContent = 'Uploading…'; try { await post('b_logo', {data: rd.result}); m.textContent = 'Saved.'; reloadSoon(); } catch (x) { m.textContent = x.message; } }; rd.readAsDataURL(file); };
  if (f('#lgr')) f('#lgr').onclick = async () => { try { await post('b_logo', {reset: true}); reloadSoon(); } catch (x) { f('#lgm').textContent = x.message; } };
  if (f('#ff')) f('#ff').onsubmit = async e => { e.preventDefault(); const t = e.target, sec = {};
    Object.keys(d.sections).forEach(k => sec[k] = t['s_' + k].checked);
    const until = t.an_until.value ? Math.floor(Date.parse(t.an_until.value + 'T23:59:59Z') / 1000) : 0;
    if (await save(t, {sections: sec, feed: t.feed.value, announce: {text: t.an_text.value, link: t.an_link.value, until}})) reloadSoon(); };
  if (f('#lf')) f('#lf').onsubmit = async e => { e.preventDefault(); const t = e.target; if (await save(t, {links: [0, 1, 2, 3, 4, 5].map(i => ({label: t['l' + i].value, url: t['u' + i].value}))})) reloadSoon(); };
  if (f('#af')) f('#af').onsubmit = async e => { e.preventDefault(); if (await save(e.target, {visibility: e.target.vis.value})) reloadSoon(); };
  if (f('#df')) {
    f('#df').onsubmit = async e => { e.preventDefault(); const t = e.target, dc = {kills: t.kills.checked, losses: t.losses.checked, monthly: t.monthly.checked, min: +t.min.value || 0};
      if (t.stop && t.stop.checked) dc.webhook = ''; else if (t.hook.value.trim()) dc.webhook = t.hook.value.trim();
      if (await save(t, {discord: dc})) setTimeout(() => viewBoardAdmin('discord'), 700); };
    if (f('#dtest')) f('#dtest').onclick = async () => { const m = $('.msg', f('#df')); m.textContent = 'Posting…'; try { await post('b_discord_test', {}); m.textContent = 'Posted. Check the channel.'; } catch (x) { m.textContent = x.message; } };
  }
  if (f('#adf')) f('#adf').onsubmit = async e => { e.preventDefault(); const m = $('.msg', e.target); m.textContent = 'Adding…'; try { await post('b_admin_add', {name: e.target.who.value}); viewBoardAdmin('admins'); } catch (x) { m.textContent = x.message; } };
  $$('[data-own]').forEach(b => b.onclick = async () => { if (!confirm('Hand this board to them? They become the owner, and you stay on as an admin.')) return; try { await post('b_owner', {id: +b.dataset.own}); viewBoardAdmin('admins'); } catch (x) { alert(x.message); } });
  $$('[data-rm]').forEach(b => b.onclick = async () => { if (!confirm(+b.dataset.rm === d.me ? 'Step down as an admin of this board?' : 'Remove this admin?')) return; try { await post('b_admin_remove', {id: +b.dataset.rm}); viewBoardAdmin('admins'); } catch (x) { alert(x.message); } });
}

/* ---------- monthly reports and the hall of fame ---------- */
const monthName = p => p === 'all' ? 'All time' : new Date(p + '-01T00:00:00Z').toLocaleDateString(LOC, {month: 'long', year: 'numeric', timeZone: 'UTC'});
const thisMonth = () => new Date().toISOString().slice(0, 7);
const repHref = (kind, id, p) => HOSTED && kind === HOSTED.kind && +id === HOSTED.id ? `#/report/${p}` : `#/report/${kind}/${id}/${p}`;
async function viewReport(kind, id, period) {
  main().innerHTML = '<div class="skel" role="status">Putting the report together…</div>';
  const r = await api('report', HOSTED && !kind ? {p: period} : {kind, id, p: period});
  kind = r.kind; id = r.id; period = r.period;
  const t = r.totals, pv = r.prev ? r.prev.totals : null, all = period === 'all';
  const chg = (a, b, money) => { if (!pv || !b) return ''; const d = Math.round((a - b) / b * 100); return `<span class="chg ${d >= 0 ? 'up' : 'dn'}">${d >= 0 ? '▲' : '▼'} ${Math.abs(d)}%</span>`; };
  const avatar = (k, i, s) => k === 'character' ? pic.character(i, s) : pic[k](i, s);
  // every month from the first one with anything stored up to now, newest first, by year; quiet months say so
  const active = new Set(r.available || []), months = [];
  const ym = p => { const [y, m] = p.split('-').map(Number); return y * 12 + m - 1; };
  const first = r.firstMonth || (r.available || [])[0] || thisMonth();
  for (let i = ym(thisMonth()); i >= Math.min(ym(first), all ? Infinity : ym(period)); i--) months.push(`${Math.floor(i / 12)}-${String(i % 12 + 1).padStart(2, '0')}`);
  const monthOpts = () => { let out = '', yr = ''; for (const m of months) { if (m.slice(0, 4) !== yr) { out += `${yr ? '</optgroup>' : ''}<optgroup label="${m.slice(0, 4)}">`; yr = m.slice(0, 4); }
    out += `<option value="${m}" ${m === period ? 'selected' : ''}>${monthName(m)}${active.has(m) ? '' : ' (quiet)'}</option>`; } return out + (yr ? '</optgroup>' : ''); };
  const kcard = (k, loss) => `<a class="rk2 ${loss ? 'loss' : ''}" href="#/kill/${k.id}">${im(pic.render(k.ship.id, 256), 96, k.ship.name)}<span><b class="num">${isk(k.value)}</b><span class="nm">${esc(k.ship.name)}</span><span class="sub">${esc(loss ? (k.fb?.name ? 'killed by ' + k.fb.name : '') : (k.v.char?.name || k.v.corp?.name || ''))}</span><span class="sub">${k.sys ? `<span class="sec" style="color:${secC(k.sys.sec)}">${secT(k.sys.sec)}</span> ${esc(k.sys.name)} · ` : ''}${new Date(k.t * 1000).toLocaleDateString(LOC, {day: 'numeric', month: 'short', year: all ? 'numeric' : undefined, timeZone: 'UTC'})}</span></span></a>`;
  const list = (title, rows, kindOf, extra = '') => rows && rows.length ? `<div class="pn"><div class="ph">${title}${extra}</div>${rows.map((x, i) => {
      const k = kindOf === 'ship' ? 'ship' : kindOf === 'system' ? 'system' : catKind(x.cat || kindOf);
      const img = k === 'ship' ? im(pic.icon(x.id, 64), 28) : k === 'system' ? `<span class="sec" style="width:28px;text-align:center;color:${secC(x.sec)}">${secT(x.sec)}</span>` : im(pic[k] ? pic[k](x.id, 64) : '', 28);
      return `<a class="trow tb" href="#/${k}/${x.id}" style="--w:${(x.n / rows[0].n * 100).toFixed(1)}%"><span class="r">${i + 1}</span>${img}<span class="nm">${esc(x.name)}${k === 'system' ? ` <span class="sub">${esc(x.region)}</span>` : ''}</span><span class="c num">${n0(x.n)}</span></a>`; }).join('')}</div>` : '';
  // the chart: kills up, losses down, one bar per day (or per month for all time)
  const series = all ? (r.months || []).map(m => ({lab: m.m, k: m.k, l: m.l, key: m.m})) : (r.days || []).map(d => ({lab: new Date(d.d * 1000).getUTCDate(), k: d.k, l: d.l, key: Math.floor(d.d / 86400)}));
  const mx = Math.max(1, ...series.map(x => Math.max(x.k, x.l)));
  const chart = series.length ? `<div class="pn rchart"><div class="ph">${all ? 'Month by month' : 'Day by day'}<span class="sp"></span><span class="lg"><i class="k"></i>Kills <i class="l"></i>Losses</span></div>
    <div class="rbars" style="--n:${series.length}">${series.map(x => { const tip = `${all ? monthName(x.lab) : monthName(period).split(' ')[0] + ' ' + x.lab}: ${x.k} kills, ${x.l} losses`, has = x.k + x.l > 0;
      return `<div class="rb${has ? ' go' : ''}" title="${tip}"${has ? ` role="button" tabindex="0" data-rb="${x.key}" aria-label="${tip}. ${all ? 'Open that month' : 'Show that day'}"` : ''}><i class="k" style="height:${x.k / mx * 100}%"></i><i class="l" style="height:${x.l / mx * 100}%"></i></div>`; }).join('')}</div>
    <div class="rlab" style="--n:${series.length}">${series.map((x, i) => `<span>${all ? (String(x.lab).endsWith('-01') || i === 0 ? String(x.lab).slice(0, 4) : '') : ([1, 5, 10, 15, 20, 25].includes(x.lab) ? x.lab : '')}</span>`).join('')}</div>
    ${series.some(x => x.k + x.l) ? `<p class="sub rbhint">${all ? 'Click a month to open its report.' : 'Click a day to see its kills.'}</p>` : ''}</div>
   <div id="calday"></div>` : '';
  const hmx = Math.max(1, ...r.hours);
  main().innerHTML = `<div class="wrap rep">
   <div class="rhead">${im(avatar(kind, id, 128), 72, '', 'rav')}<div><div class="sub">${all ? 'Hall of fame' : 'Monthly report'} · <a href="#/${kind}/${id}">${esc(r.name)}</a></div><h1>${esc(monthName(period))}</h1></div>
    <nav class="rnav" aria-label="Pick a month">${!all && r.prev ? `<a class="btn" href="${repHref(kind, id, r.prev.period)}" aria-label="Previous month">‹</a>` : ''}
     <select id="rmon" aria-label="Month">${all ? '<option value="all" selected>All time</option>' : ''}${monthOpts()}</select>
     ${!all && r.next ? `<a class="btn" href="${repHref(kind, id, r.next)}" aria-label="Next month">›</a>` : ''}
     <a class="btn ${all ? 'pri' : ''}" href="${repHref(kind, id, all ? thisMonth() : 'all')}">${all ? 'This month' : 'Hall of fame'}</a>
     <button class="btn" id="rshare" type="button">Copy link</button></nav></div>
   <div class="rstat">
    <div><b class="num" style="color:var(--kill)">${n0(t.kills)}</b><span>Kills ${chg(t.kills, pv?.kills)}</span></div>
    <div><b class="num" style="color:var(--loss)">${n0(t.losses)}</b><span>Losses ${chg(t.losses, pv?.losses)}</span></div>
    <div><b class="num" style="color:var(--gold)">${isk(t.isk)}</b><span>ISK destroyed ${chg(t.isk, pv?.isk)}</span></div>
    <div><b class="num">${isk(t.lisk)}</b><span>ISK lost</span></div>
    <div><b class="num">${t.eff == null ? '–' : t.eff + '%'}</b><span>ISK efficiency${pv && pv.eff != null && t.eff != null ? ` <span class="chg ${t.eff >= pv.eff ? 'up' : 'dn'}">${t.eff >= pv.eff ? '▲' : '▼'} ${Math.abs(Math.round((t.eff - pv.eff) * 10) / 10)} pts</span>` : ''}</span></div>
    <div><b class="num">${n0(t.solo)}</b><span>Solo kills</span></div></div>
   ${all && (r.bestMonth || r.bestDay) ? `<div class="hof">${r.bestMonth ? `<div><span class="sub">Best month</span><b>${monthName(r.bestMonth.m)}</b><span class="sub">${n0(r.bestMonth.k)} kills · ${isk(r.bestMonth.ik)} ISK</span></div>` : ''}${r.bestDay ? `<div><span class="sub">Busiest day</span><b>${new Date(r.bestDay.d * 1000).toLocaleDateString(LOC, {day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC'})}</b><span class="sub">${n0(r.bestDay.n)} kills</span></div>` : ''}${r.first ? `<div><span class="sub">First kill stored</span><b>${new Date(r.first * 1000).toLocaleDateString(LOC, {month: 'long', year: 'numeric', timeZone: 'UTC'})}</b><span class="sub">${n0(t.kills + t.losses)} killmails since</span></div>` : ''}</div>` : ''}
   ${r.awards.length ? `<div class="awards">${r.awards.map((a, i) => `<a class="aw ${i === 0 ? 'first' : ''}" href="#/character/${a.p.id}">${im(pic.character(a.p.id, 128), 64)}<span><span class="sub">${esc(a.title)}</span><b>${esc(a.p.name)}</b><span class="why">${esc(a.why)}</span></span></a>`).join('')}</div>` : ''}
   ${t.kills + t.losses ? '' : `<p class="empty pn" style="padding:24px">No kills or losses stored for ${esc(monthName(period))}.</p>`}
   ${chart}
   <div class="rgrid">
    <div class="pn"><div class="ph">${all ? 'Biggest kills ever' : 'Best kills'}</div><div class="rk2s">${r.bestKills.map(k => kcard(k, false)).join('') || '<p class="empty">None.</p>'}</div></div>
    <div class="pn"><div class="ph">${all ? 'Worst losses ever' : 'Worst losses'}</div><div class="rk2s">${r.worstLosses.map(k => kcard(k, true)).join('') || '<p class="empty">None. Nice.</p>'}</div></div>
   </div>
   ${r.pilots.length > 1 ? `<div class="pn"><div class="ph">Top pilots</div><table class="tbl stack rpil"><thead><tr><th>#</th><th>Pilot</th><th class="num">Kills</th><th class="num">ISK destroyed</th><th class="num">Final blows</th><th class="num">Solo</th></tr></thead><tbody>${r.pilots.map((p, i) => `<tr><td>${i + 1}</td><td><a class="pl" href="#/character/${p.id}">${im(pic.character(p.id, 64), 26)}${esc(p.name)}</a></td><td class="num">${n0(p.kills)}</td><td class="num">${isk(p.isk)}</td><td class="num">${n0(p.fb)}</td><td class="num">${n0(p.solo)}</td></tr>`).join('')}</tbody></table></div>` : ''}
   <div class="rgrid3">${list('Ships we flew', r.ships, 'ship')}${list('Ships we killed', r.killed, 'ship')}${list('Ships we lost', r.lost, 'ship')}${list('Who we killed', r.targets, 'alliance')}${list('Who killed us', r.killers, 'alliance')}${list('Where', r.systems, 'system')}</div>
   ${r.hours.some(Boolean) ? `<div class="pn"><div class="ph">Kills by hour (EVE time)</div><div class="hrs">${r.hours.map((n, h) => `<i style="height:${n / hmx * 100}%" title="${String(h).padStart(2, '0')}:00, ${n} kills"></i>`).join('')}</div><div class="hlab2"><span>00:00</span><span>12:00</span><span>23:00</span></div></div>` : ''}
  </div>`;
  $('#rmon').onchange = e => { goTo(repHref(kind, id, e.target.value)); };
  // a bar: that day's kills below the chart (or, all time, that month's report)
  const bars = $('.rbars');
  if (bars) {
    const open = el => {
      if (all) { goTo(repHref(kind, id, el.dataset.rb)); return; }
      $$('.rb.sel', bars).forEach(x => x.classList.remove('sel')); el.classList.add('sel');
      calDay(+el.dataset.rb, kind, id);
    };
    bars.onclick = e => { const el = e.target.closest('[data-rb]'); if (el) open(el); };
    bars.onkeydown = e => { const el = e.target.closest('[data-rb]'); if (el && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); open(el); } };
  }
  $('#rshare').onclick = async () => { const u = location.href; passLink(u, $('#rshare')); };
}

/* ---------- Wrapped: a pilot's year as cards to tap through (src/wrapped.php works it out) ---------- */
// from December the year that's ending; before that, the last full one
const wrapYear = () => { const d = new Date(); return d.getUTCFullYear() - (d.getUTCMonth() === 11 ? 0 : 1); };
// 1 to 7 January (EVE time) the plain /wrapped address is all of EVE's year, as on the front page; a board has its own pilots' only
const wrapEveWeek = () => { const d = new Date(); return !HOSTED && d.getUTCMonth() === 0 && d.getUTCDate() <= 7; };
/** The front page's way in, through December (EVE time), gone by itself when the new year starts: a pilot's own year, or a search (and a login) for everyone else. */
function wrapBanner(d) {
  // the first week of January: all of EVE's year instead (the server says when it's ready, see eve_wrapped_banner)
  if (d.eveWrap && new Date().getUTCMonth() === 0) return `<section class="wban" aria-label="${d.eveWrap} Wrapped"><div><b class="wbt">${d.eveWrap} Wrapped</b><p>Everyone's year. Nobody's insurance.</p></div>
   <div class="wbb"><a class="btn pri" href="#/wrapped/eve/${d.eveWrap}">See the year</a></div></section>`;
  const y = wrapYear(), me = ME || BME; if (new Date().getUTCMonth() !== 11) return '';
  const own = `#/wrapped/me/${y}`;
  return `<section class="wban" aria-label="${y} Wrapped"><div><b class="wbt">${y} Wrapped</b><p>${me ? 'We need to talk about your year.' : 'Every pilot has a story. Most of them end in a wreck. Log in for yours, or look someone up.'}</p></div>
   <div class="wbb">${me ? `<a class="btn pri" href="#/wrapped/${me.id}/${y}">See yours</a>` : HOSTED ? `<a class="btn pri" href="${boardLogin(own)}">Log in to see yours</a>` : SSO ? `<a class="btn pri" href="login.php?next=${encodeURIComponent(own)}">Log in to see yours</a>` : ''}<button class="btn" type="button" id="wfind">Find a pilot</button></div></section>`;
}
/** The address to pass around (/wrapped): a pilot who's logged in goes on to their own year, anyone else logs in here first and lands on it. */
function wrapLogin(y) {
  main().innerHTML = `<div class="wrap"><section class="gate pn"><h1>${y} Wrapped</h1><p>We need to talk about your year.</p>
    <p>${HOSTED ? `<a class="btn pri" href="${boardLogin(HASH())}">Log in with EVE Online</a>` : ssoBtn()}</p>
    <p class="sub">Log in and your own Wrapped opens.</p></section></div>`;
  document.title = `${y} Wrapped · ${SITE}`;
}
/** Who they were this year: a name for what they flew most, and a line for the company they kept (wrapped_style works out both). */
const WRAP_ROLE = {
  tackler: ['The Fishhook', 'You find someone, you hold on, and you let your friends explain the rest.'],
  bomber: ['The Last Thing They Saw', 'Except they never saw you. That was the whole idea.'],
  hunter: ['The Name in Local', "One more pilot in local, and nobody's docking up in time."],
  'capital pilot': ['The Bad Weather', 'When you turn up, everyone else checks the forecast.'],
  'battleship pilot': ['The Immovable Object', 'Slow to arrive. Impossible to ignore.'],
  'frigate pilot': ['The Wasp', 'Small, fast, and somehow always in the way.'],
  'cruiser pilot': ['The Usual Suspect', 'Something died. You were nearby. Again.'],
  brawler: ['The Wild Card', 'Whatever was in the hangar, you undocked it.']};
const WRAP_SIZE = {Solo: "You don't need a fleet. You need a target.", 'Small-gang': 'A few good friends and one bad plan.',
  Fleet: 'There was always a seat for you in the fleet.', 'Big-fleet': 'One bee in a very angry swarm.'};
const WRAP_NT = ' translate="no"', WRAP = {
  day: t => new Date(t * 1000).toLocaleDateString(LOC, {day: 'numeric', month: 'long', timeZone: 'UTC'}),
  mon: (i, how) => new Date(Date.UTC(2024, i, 1)).toLocaleDateString(LOC, {month: how, timeZone: 'UTC'}),
  lab: (t, c = '') => `<p class="wlab ${c}">${t}</p>`,
  row: (a, b, raw = '') => `<div><dt>${a}</dt><dd${raw}>${b}</dd></div>`,
  rows: (...x) => `<dl class="wrows">${x.filter(Boolean).join('')}</dl>`,
  card: (cls, body) => `<section class="wc ${cls}" tabindex="-1" hidden>${body}</section>`,
  hull: (s, body) => WRAP.card('hull', `<img class="wship" src="${pic.render(s.id, 512)}" alt="${esc(s.name)}"><div class="wb">${body}</div>`)};
async function viewWrapped(id, year) {
  main().innerHTML = '<div class="skel" role="status">Wrapping up the year…</div>';
  const w = await api('wrapped', {id, y: year}), k = w.kills;
  const nt = WRAP_NT, {day, mon, lab, row, rows, card, hull} = WRAP;
  const pct = (n, of) => Math.max(1, Math.round(n / of * 100)) + '%';   // more mails than were opened: a share, not a count
  const mx = Math.max(1, ...w.months), top = w.months.indexOf(mx), up = k - w.prev, ship = w.ships[0];
  const [me, line] = w.style ? WRAP_ROLE[w.style.role] : [];
  const person = (t, x, line) => x ? `<div><span class="wlab">${t}</span><a class="wn" translate="no" href="#/${catKind(x.cat)}/${x.id}">${esc(x.name)}</a><span>${line}</span></div>` : '';
  const people = person('Your partner in crime', w.mate, w.mate && (w.read < k ? `There for about ${pct(w.mate.n, w.read)} of your kills.` : `There for ${n0(w.mate.n)} of your kills.`))
    + person("Won't be sending a card", w.foe, w.foe && `You destroyed ${n0(w.foe.n)} of their ships.`)
    + person('Keeps finding you', w.nemesis, w.nemesis && (w.lread < w.losses ? `On about ${pct(w.nemesis.n, w.lread)} of your losses.` : `On ${n0(w.nemesis.n)} of your ${n0(w.losses)} losses.`));
  const cell = (v, t, c = '') => `<div><b class="${c}"${nt}>${v}</b><span>${t}</span></div>`;
  // one kill every so often, over the part of the year that has passed
  const hrs = (Math.min(Date.now() / 1000, Date.UTC(w.year + 1, 0, 1) / 1000) - Date.UTC(w.year, 0, 1) / 1000) / 3600 / Math.max(1, k);
  const every = hrs >= 36 ? `That's one every ${Math.round(hrs / 24)} days.` : hrs >= 1.5 ? `That's one every ${Math.round(hrs)} hours, sleep included.` : 'That\'s about one an hour. Do you sleep?';
  const again = w.worst && w.worst.value > 0 ? Math.floor(w.isk / w.worst.value) : 0;
  // the question before the answer: their three ships in an order that gives nothing away
  const quiz = w.ships.length > 2 && w.ships.every(s => s.name) && w.ships[0].n > w.ships[1].n ? w.ships.slice(0, 3).sort((a, b) => a.name < b.name ? -1 : 1) : null;
  const cards = [
    card('space low', `${lab(`${esc(SITE)} Wrapped`)}<h1><span class="wy">${w.year}</span> <span class="wp" translate="no">${esc(w.name)}</span></h1>
      <p>${!(k + w.losses) ? 'Not a single kill or loss. Either you were very careful, or very docked.' : w.done ? 'We need to talk about your year.' : 'We need to talk about your year so far.'}</p>`),
    k && card('', `${lab('You were there when')}<h2 class="w1"><span${nt}>${n0(k)}</span><span class="wu">${k === 1 ? 'ship died' : 'ships died'}</span></h2>
      <p>${k > 1 ? every : 'One is enough to make a point.'}</p>${w.prev ? `<p>${up > 0 ? `${n0(up)} more than in ${w.year - 1}. New Eden noticed.` : up < 0 ? `${n0(-up)} fewer than in ${w.year - 1}. New Eden slept better.` : `Exactly as many as in ${w.year - 1}. Suspicious.`}</p>` : ''}
      <div class="wbars" role="img" aria-label="Kills per month">${w.months.map((n, i) => `<div class="${i === top ? 'on' : ''}"><b>${n || ''}</b><i style="--h:${(n / mx).toFixed(3)}"></i><span${nt}>${mon(i, 'narrow')}</span></div>`).join('')}</div>
      ${k > 4 ? `<p>${mon(top, 'long')} was the bad one. For them.</p>` : ''}`),
    k && card('', `${lab('The bill came to', 'g')}<h2 class="w1 g"${nt}>${isk(w.isk)}</h2><p>ISK of other people's things.</p>
      ${w.eff == null ? '' : `<div class="weff"><i style="width:${w.eff}%"></i></div>`}
      <p>${!w.losses ? 'And you lost nothing. Not one ship.' : w.eff >= 90 ? `You gave back ${isk(w.lisk)}. Barely a tip.` : w.eff >= 50 ? `You lost ${isk(w.lisk)} of your own. Call it running costs.` : `You lost ${isk(w.lisk)} of your own. A generous year.`}</p>
      ${w.rank ? `<p>${w.rank === 1 ? 'Nobody destroyed more this year. Nobody.' : w.rank === 2 ? 'Only one pilot destroyed more this year.' : `Only ${w.rank - 1} pilots destroyed more this year.`}</p>` : ''}`),
    quiz && card('', `${lab('Quick question')}<h2 class="w3">Which ship did you fly the most?</h2><div class="wquiz">${quiz.map(s => `<button type="button" data-s="${s.id}">${im(pic.render(s.id, 128), 64)}<span${nt}>${esc(s.name)}</span></button>`).join('')}</div>
      <p id="wquizr" role="status">No looking at your killboard.</p>`),
    ship && hull(ship, `${lab('You two went everywhere')}<h2 class="w2"${nt}>${esc(ship.name)}</h2><p>${w.read < k ? `You were in one for about ${pct(ship.n, w.read)} of your kills.` : `You were in one for ${n0(ship.n)} of your ${n0(k)} kills.`}</p>
      ${w.ships.length > 1 ? `<p>But you were seen with others.</p>${rows(...w.ships.slice(1).map(s => row(esc(s.name), w.read < k ? pct(s.n, w.read) : n0(s.n), nt)))}` : ''}`),
    w.best && hull(w.best.ship, `${lab("Somebody's worst day", 'g')}<h2 class="w2 g"${nt}>${isk(w.best.value)} ISK</h2>
      <p><a href="#/kill/${w.best.id}"${nt}>${esc(w.best.ship.name)}</a> · <span${nt}>${esc(w.best.sys)}</span> · <span${nt}>${day(w.best.t)}</span></p>
      <p>${w.best.n === 1 ? 'And you did it alone.' : w.best.fb ? 'The last shot was yours.' : w.best.dmg < 1 ? 'You barely scratched it. It still counts.' : `You did ${w.best.dmg}% of the damage.`}</p>
      ${w.best.n > 1 ? rows(row('Pilots on it', n0(w.best.n)), w.best.fb && row('Your damage', w.best.dmg + '%')) : ''}`),
    w.worst && hull(w.worst.ship, `${lab('In loving memory of', 'l')}<h2 class="w2"${nt}>${esc(w.worst.ship.name)}</h2>
      <p><a href="#/kill/${w.worst.id}"${nt}>${isk(w.worst.value)} ISK</a> · <span${nt}>${esc(w.worst.sys)}</span> · <span${nt}>${day(w.worst.t)}</span></p>
      <p>${w.worst.n === 1 ? 'It only took one pilot.' : `It took ${n0(w.worst.n)} pilots to bring it down.`}</p>${again > 1 ? `<p>Your kills would have paid for it ${n0(again)} times over.</p>` : ''}
      ${w.losses > 1 ? rows(row('Also lost this year', n0(w.losses - 1))) : ''}`),
    w.system && card('', `${lab('You basically live in')}<h2 class="w1 wnm"${nt}>${esc(w.system.name)}</h2><p>${n0(w.system.n)} of your kills happened there. The locals know your name.</p>
      ${rows(row('Systems with a kill', n0(w.systems)), w.region && row('Favourite region', esc(w.region), nt), w.space && row('Mostly in', w.space))}`),
    w.day && k > 4 && card('', `${lab('The worst time to meet you')}<h2 class="w1 wnm"${nt}>${String(w.hour).padStart(2, '0')}:00</h2><p>EVE time. Undock at your own risk.</p>
      ${w.day.n > 1 ? `<p>${n0(w.day.n)} kills on ${day(w.day.t)} alone. You had no other plans.</p>` : ''}${rows(row('Days with a kill', n0(w.active)), w.streak > 1 && row('Most days in a row', n0(w.streak)))}`),
    people && card('', `<h2 class="w3">You didn't do it alone</h2><div class="wppl">${people}</div>`),
    w.style && card('crimson low', `${lab(`In ${w.year} you were`)}<h2 class="w2">${me}</h2><p>${line}</p><p>${WRAP_SIZE[w.style.size]}</p>
      ${rows(row('Average gang', n0(w.gang)), row('Solo kills', n0(w.solo)), row('Final blows', n0(w.fb)))}`),
    k + w.losses && card('space', `<div class="wsum"><div class="wsh">${lab(`${esc(SITE)} Wrapped ${w.year}`)}<h2 class="w3" translate="no">${esc(w.name)}</h2>${me ? `<p>${me}</p>` : ''}</div>
      <div class="wsg">${cell(n0(k), 'Ships killed')}${cell(isk(w.isk), 'ISK destroyed', 'g')}${cell(w.eff == null ? '–' : w.eff + '%', 'Efficiency')}${cell(n0(w.solo), 'Solo kills')}${ship ? cell(esc(ship.name), 'Ship of the year') : ''}${w.system ? cell(esc(w.system.name), 'Second home') : ''}</div></div>
      <button class="btn pri" type="button" id="wshare">Copy link</button><button class="btn" type="button" id="wagain">Watch again</button>`)].filter(Boolean);
  wrapShow(cards, `#/character/${id}`, `#/wrapped/${id}/${w.year}`);
  if (quiz) $$('.wquiz button').forEach(b => b.onclick = () => {
    $$('.wquiz button').forEach(x => { x.disabled = true; if (+x.dataset.s === ship.id) x.classList.add('yes'); });
    if (+b.dataset.s !== ship.id) b.classList.add('no');
    $('#wquizr').textContent = +b.dataset.s === ship.id ? 'Of course you knew.' : 'Wrong. It was right there the whole time.';
  });
}
/** Draw the cards and move through them: buttons, taps and arrow keys. */
function wrapShow(cards, back, link) {
  main().innerHTML = `<div class="wrp" id="wrp"><div class="wstage">
    <div class="wsegs" aria-hidden="true">${cards.map(() => '<i></i>').join('')}</div>
    <div class="wtop"><b translate="no">${esc(SITE)}</b><a class="btn" href="${back}">Close</a></div>
    ${cards.join('')}
    <div class="wnav"><button class="btn" type="button" id="wprev" aria-label="Previous card">‹</button><span class="num" id="wat"></span><button class="btn" type="button" id="wnext" aria-label="Next card">›</button></div></div></div>`;
  const box = $('#wrp'), all = $$('.wc', box), segs = $$('.wsegs i', box); let at = -1;
  const show = i => {
    i = Math.max(0, Math.min(all.length - 1, i)); if (i === at) return;
    const first = at < 0; at = i;
    all.forEach((c, n) => c.hidden = n !== i); segs.forEach((s, n) => s.classList.toggle('on', n <= i));
    $('#wat').textContent = `${i + 1} / ${all.length}`; $('#wprev').disabled = i === 0; $('#wnext').disabled = i === all.length - 1;
    if (!first) all[i].focus({preventScroll: true});   // screen readers read the new card, and the arrow keys keep working
  };
  $('#wprev').onclick = () => show(at - 1); $('#wnext').onclick = () => show(at + 1);
  if ($('#wagain')) { $('#wagain').onclick = () => show(0); $('#wshare').onclick = e => passLink(shareUrl('wrapped', link), e.target); }
  // a tap on the left third goes back, anywhere else goes on; links and buttons do their own thing
  $('.wstage', box).onclick = e => { if (e.target.closest('a, button') || String(getSelection())) return; const r = e.currentTarget.getBoundingClientRect(); show(at + (e.clientX - r.left < r.width / 3 ? -1 : 1)); };
  box.onkeydown = e => { const d = {ArrowRight: 1, ArrowLeft: -1}[e.key]; if (d) { e.preventDefault(); show(at + d); } else if (e.key === 'Escape') goTo(back); };
  show(0); box.querySelector('h1').tabIndex = -1; box.querySelector('h1').focus({preventScroll: true});
}

/** All of EVE's year (eve_wrapped in src/wrapped.php), linked from the front page in the first week of January. */
async function viewEveWrapped(year) {
  main().innerHTML = '<div class="skel" role="status">Wrapping up the year…</div>';
  const w = await api('wrapped', {id: 'eve', y: year}), nt = WRAP_NT, {day, mon, lab, row, rows, card, hull} = WRAP;
  const mil = n => n >= 1e6 ? (n / 1e6).toFixed(2) + 'm' : n0(n), mx = Math.max(1, ...w.months), top = w.months.indexOf(mx), days = w.year % 4 ? 365 : 366;
  const big = v => v >= 1e14 ? n0(Math.round(v / 1e12)) + 't' : isk(v);   // a year of EVE is hundreds of trillions: no decimals
  const cell = (v, t, c = '') => `<div><b class="${c}"${nt}>${v}</b><span>${t}</span></div>`;
  const [fl, lo] = [w.flown[0], w.lost[0]], note = w.cover != null && w.cover < 99.5 ? `<p class="wnote">${esc(SITE)} holds ${w.cover}% of the year's public killmails, so the real totals are higher.</p>` : '';
  const who = (t, x, kind) => x ? `<div><span class="wlab">${t}</span><a class="wn" translate="no" href="#/${kind}/${x.id}">${esc(x.name)}</a><span>On ${n0(x.n)} kills</span></div>` : '';
  const people = who('Deadliest pilot', w.pilot, 'character') + who('Deadliest corporation', w.corp, 'corporation') + who('Deadliest alliance', w.alliance, 'alliance');
  const cards = [
    card('space low', `${lab(`${esc(SITE)} Wrapped`)}<h1><span class="wy">${w.year}</span> <span class="wp">All of EVE</span></h1><p>Everyone's year. Nobody's insurance.</p>${note}`),
    card('', `${lab('This year New Eden lost')}<h2 class="w1 g2"><span${nt}>${mil(w.kills)}</span><span class="wu">ships</span></h2><p>That's one every ${Math.max(2, Math.round(days * 86400 / Math.max(1, w.kills)))} seconds.</p><p>${n0(w.pilots)} pilots had a hand in it.</p>
      <div class="wbars" role="img" aria-label="Kills per month">${w.months.map((n, i) => `<div class="${i === top ? 'on' : ''}"><i style="--h:${(n / mx).toFixed(3)}"></i><span${nt}>${mon(i, 'narrow')}</span></div>`).join('')}</div><p>${mon(top, 'long')} was the worst of it.</p>`),
    card('', `${lab('The bill came to', 'g')}<h2 class="w1 g"${nt}>${big(w.isk)}</h2><p>ISK. Somebody mined all of that.</p>${rows(row('Every day, on average', isk(w.isk / days) + ' ISK', nt), row('Solo kills', n0(w.solo)))}`),
    fl && hull(fl, `${lab('Everyone had the same idea')}<h2 class="w2"${nt}>${esc(fl.name)}</h2><p>It was there for ${n0(fl.n)} kills, more than any other ship. You've probably met one.</p>${rows(...w.flown.slice(1).map(s => row(esc(s.name), n0(s.n), nt)))}`),
    lo && hull(lo, `${lab('Never made it home', 'l')}<h2 class="w2 l"${nt}>${esc(lo.name)}</h2><p>${n0(lo.n)} of them undocked and didn't come back.</p>${rows(...w.lost.slice(1).map(s => row(esc(s.name), n0(s.n), nt)))}`),
    w.best && hull(w.best.ship, `${lab('The most expensive mistake of the year', 'g')}<h2 class="w2 g"${nt}>${isk(w.best.value)} ISK</h2>
      <p><a href="#/kill/${w.best.id}"${nt}>${esc(w.best.ship.name)}</a> · <span${nt}>${esc(w.best.sys)}</span> · <span${nt}>${day(w.best.t)}</span></p>${rows(row('Pilots on it', n0(w.best.n)))}`),
    w.system && card('', `${lab('Do not autopilot through')}<h2 class="w1 wnm"${nt}>${esc(w.system.name)}</h2><p>${n0(w.system.n)} kills happened there.</p>
      ${rows(w.region && row('Deadliest region', esc(w.region), nt), ...Object.entries(w.space).map(([z, p]) => row(z, p + '%')))}`),
    w.day && card('crimson low', `${lab('The day nobody stayed docked', 'l')}<h2 class="w2"${nt}>${day(w.day.t)}</h2><p>${n0(w.day.n)} kills and ${isk(w.day.isk)} ISK, gone in a day.</p>${rows(row('Busiest hour', String(w.hour).padStart(2, '0') + ':00 EVE', nt))}`),
    people && card('', `<h2 class="w3">Mostly their fault</h2><div class="wppl">${people}</div>`),
    card('space', `<div class="wsum"><div class="wsh">${lab(`${esc(SITE)} Wrapped ${w.year}`)}<h2 class="w3">All of EVE</h2></div>
      <div class="wsg">${cell(mil(w.kills), 'Ships killed')}${cell(big(w.isk), 'ISK destroyed', 'g')}${cell(mil(w.pilots), 'Pilots')}${cell(n0(w.solo), 'Solo kills')}${fl ? cell(esc(fl.name), 'Ship of the year') : ''}${w.system ? cell(esc(w.system.name), 'Deadliest system') : ''}</div></div>${note}
      <button class="btn pri" type="button" id="wshare">Copy link</button><button class="btn" type="button" id="wagain">Watch again</button>`)].filter(Boolean);
  wrapShow(cards, '#/', `#/wrapped/eve/${w.year}`);
}

/** The page offering a killboard: host your own from GitHub, or get NAME.domain here. */
async function viewGetKb() {
  main().innerHTML = '<div class="skel" role="status">Loading…</div>';
  const d = await api('get_kb');
  const repo = d.repo ? `https://github.com/${d.repo}` : '';
  const opt = d.options || [];
  main().innerHTML = `<div class="wrap gkb">
   <div class="khead"><div><h1>Get a killboard</h1><div class="sub">For your alliance or corporation, with every kill back to ${esc(SITE)}'s full history.</div></div></div>
   <div class="gkg">
    <section class="pn gk"><div class="ph">Hosted here</div><div class="gkb2">
     <p class="gkh"><b>Your own address</b>, like <span class="dom">yourname.${esc(d.domain || 'example.com')}</span></p>
     <p>Nothing to install or pay for. Your board runs on ${esc(SITE)}'s server and reads the same killmail store, so it opens with your whole history already there. Your name and logo go at the top, with a line of your own text, and kills can post to your Discord.</p>
     <p class="sub">Any CEO or director can ask for a corporation board. Alliance boards are for the CEO or a director of the executor corporation.${d.auto ? '' : ' The site admin approves each one.'}</p>
     <div id="gkform">${!d.domain ? '<p class="empty">Hosted boards are switched off on this site.</p>' : !ME ? `<p>Log in with the leader's character to ask for one.</p>${ssoBtn()}` : !opt.length ? `<p class="empty">None of your characters is a CEO or director. If you've just been given roles, log in again so EVE tells ${esc(SITE)}.</p><p><a class="btn" href="login.php?as=director">Log in again with corp roles</a></p>` : opt.map(o => gkOpt(o, d.domain)).join('')}</div>
    </div></section>
    <section class="pn gk"><div class="ph">Host your own</div><div class="gkb2">
     <p class="gkh"><b>Run ${esc(SITE)} on your own server</b></p>
     <p>The code is free. It runs on any PHP 8.1 host, or in Docker on a home server with a Cloudflare tunnel. Your copy builds its own killmail store from zKillboard and EVE Ref's archives, back to 2007 if you want it.</p>
     ${repo ? `<p><a class="btn pri" href="${esc(repo)}" target="_blank" rel="noopener">Get the code on GitHub</a> <a class="btn" href="${esc(repo)}/archive/refs/heads/main.zip" rel="noopener">Download .zip</a></p>` : '<p class="empty">Ask the site admin for a copy.</p>'}
    </div></section>
   </div>
   ${d.boards.length ? `<div class="pn" style="margin-top:14px"><div class="ph">Boards on ${esc(SITE)}</div><div class="gkl">${d.boards.map(b => `<a class="gkc" href="${esc(b.url)}">${im(pic[b.kind](b.id, 128), 56)}<span><b>${esc(b.name)}</b><span class="sub">${esc(b.url.replace(/^https:\/\//, ''))}</span></span></a>`).join('')}</div></div>` : ''}
  </div>`;
  wireGkb(d);
}
function gkOpt(o, dom) {
  const s = o.site, slugDef = (o.name || '').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 30);
  const head = `<div class="gko-h">${im(pic[o.kind](o.id, 64), 40)}<b>${esc(o.name)}</b><span class="sub">${o.kind === 'alliance' ? 'Alliance' : 'Corporation'}</span></div>`;
  if (!s || s.status === 'denied') return `<form class="gko form" data-k="${o.kind}" data-id="${o.id}">${head}
    ${s ? `<p class="gks"><span class="pill denied">Declined</span> ${s.note ? esc(s.note) : 'The site admin turned down the last request.'} You can ask again.</p>` : ''}
    <label>Address<span class="slug"><input type="text" name="slug" value="${esc(slugDef)}" maxlength="30" autocomplete="off" spellcheck="false" aria-describedby="sm-${o.id}"><span>.${esc(dom)}</span></span><span class="hint" id="sm-${o.id}"></span></label>
    <button class="btn pri" type="submit">Ask for this board</button><span class="msg"></span></form>`;
  const st = {active: 'Live', pending: 'Waiting for approval', off: 'Suspended'}[s.status] || s.status;
  return `<div class="gko">${head}
   <p class="gks"><span class="pill ${s.status}">${st}</span> ${s.status === 'active' ? `<a href="${esc(s.url)}" target="_blank" rel="noopener">${esc(s.url.replace(/^https?:\/\//, ''))}</a>` : esc(s.url.replace(/^https?:\/\//, ''))}</p>
   ${s.note ? `<p class="hint">${esc(s.note)}</p>` : ''}
   ${s.status === 'active' ? `<p><a class="btn pri" href="${esc(s.url)}/#/admin">Open its admin panel</a></p><p class="hint">Settings live on the board itself. Its owner and the admins they add log in there.</p>` : s.status === 'pending' ? '<p class="hint">The site admin will look at it soon.</p>' : ''}</div>`;
}
function wireGkb(d) {
  $$('.gko[data-k]').forEach(f => {
    const inp = f.slug, hint = $('.hint', f); let t;
    const check = () => { clearTimeout(t); t = setTimeout(async () => { const r = await api('site_slug', {slug: inp.value}).catch(() => null); if (r) { hint.textContent = r.problem || `${r.slug}.${d.domain} is free.`; hint.classList.toggle('bad', !!r.problem); } }, 250); };
    inp.addEventListener('input', check); check();
    f.onsubmit = async ev => { ev.preventDefault(); const m = $('.msg', f); m.textContent = 'Sending…';
      try { const r = await post('site_request', {kind: f.dataset.k, id: +f.dataset.id, slug: inp.value}); m.textContent = r.site.status === 'active' ? 'Your board is live.' : 'Sent. The site admin will approve it.'; setTimeout(viewGetKb, 900); } catch (x) { m.textContent = x.message; } };
  });
}
async function drawAdminSites() {
  const h = $('#admsites'); if (!h) return;
  const d = await api('admin_sites');
  const cf = d.cf, cfBox = d.token && cf && cf.ok ? `<details class="cfs ok cfd"><summary><b>Cloudflare is set up.</b> Every address ending .${esc(cf.domain)} reaches this server. You can delete CF_API_TOKEN now.</summary><ul>${cf.steps.map(x => `<li>${esc(x)}</li>`).join('')}</ul></details>` : d.token ? `<div class="cfs ${cf ? (cf.ok ? 'ok' : 'bad') : ''}">${!cf ? '<b>Cloudflare setup is waiting to run.</b> It runs with the sync job within a few minutes, or now:' : cf.ok ? `<b>Cloudflare is set up.</b> Every address ending .${esc(cf.domain)} now reaches this server. You can delete CF_API_TOKEN from .env and the token in Cloudflare.` : `<b>Cloudflare setup didn't finish:</b> ${esc(cf.error)}`}
     ${cf && cf.steps && cf.steps.length ? `<ul>${cf.steps.map(s => `<li>${esc(s)}</li>`).join('')}</ul>` : ''}${!cf || !cf.ok ? '<button class="btn pri" id="cfrun" type="button">Run Cloudflare setup now</button>' : ''}</div>` : '';
  const wireCf = () => { const b = $('#cfrun'); if (b) b.onclick = async () => { b.disabled = true; b.textContent = 'Talking to Cloudflare…'; try { await post('admin_cfsetup', {}); } catch (x) { alert(x.message); } drawAdminSites(); }; };
  const thSel = '', wireTh = () => {};
  if (!d.domain) { h.innerHTML = `<div class="ph">Hosted boards</div>${cfBox || '<p class="sub" style="padding:10px 12px;margin:0">Off. Put a Cloudflare API token in CF_API_TOKEN and Wrecklog sets up the subdomains itself; README.md, "Hosted boards", says which permissions it needs.</p>'}`; wireCf(); wireTh(); return; }
  const st = {active: 'Live', pending: 'Waiting', off: 'Suspended', denied: 'Declined'};
  const cnt = k => d.sites.filter(s => s.status === k).length;
  if (ME) { ME.waiting = cnt('pending'); const wb = $('h1 .admwait'); if (wb) { if (ME.waiting) wb.textContent = `${ME.waiting} board${ME.waiting > 1 ? 's' : ''} waiting`; else wb.remove(); } }
  const tabs = [['pending', 'Waiting'], ['active', 'Live'], ['off', 'Suspended'], ['denied', 'Declined'], ['all', 'All']].filter(([k]) => k === 'all' || k === 'pending' || cnt(k));
  if (!tabs.some(t => t[0] === admTab)) admTab = cnt('pending') ? 'pending' : 'all';
  const rows = d.sites.filter(s => admTab === 'all' || s.status === admTab);
  const tools = `<div class="htools"><label class="ck"><input type="checkbox" id="hauto" ${d.auto ? 'checked' : ''}> New boards go live without waiting for me</label>${thSel}</div>`;
  const row = s => {
    const acts = s.status === 'pending' ? `<button class="btn pri" data-sa="${s.id}" data-do="active">Approve</button><button class="btn" data-open="deny" data-id="${s.id}">Deny</button>`
      : s.status === 'active' ? `<a class="btn" href="${esc(s.url)}" target="_blank" rel="noopener">Visit</a><button class="btn" data-open="off" data-id="${s.id}">Suspend</button><button class="btn" data-open="rename" data-id="${s.id}">Move address</button><button class="btn" data-open="owner" data-id="${s.id}">Change owner</button><button class="btn" data-open="delete" data-id="${s.id}">Delete</button>`
      : s.status === 'off' ? `<button class="btn pri" data-sa="${s.id}" data-do="active">Reactivate</button><button class="btn" data-open="owner" data-id="${s.id}">Change owner</button><button class="btn" data-open="delete" data-id="${s.id}">Delete</button>`
      : `<button class="btn" data-sa="${s.id}" data-do="delete">Remove</button>`;
    const facts = [`<a href="${esc(s.url)}" target="_blank" rel="noopener">${esc(s.slug)}.${esc(d.domain)}</a>`, `${s.kind === 'alliance' ? 'Alliance' : 'Corporation'}: <a href="#/${s.kind}/${s.eid}">${esc(s.ent)}</a>`, `${s.status === 'pending' || s.status === 'denied' ? 'asked by' : 'owner'} <a href="#/character/${s.requested_by}">${esc(s.by || '?')}</a>${s.status === 'pending' || s.status === 'denied' ? ' ' + ago(s.created) : ''}`];
    if (s.status === 'active') facts.push(`${n0(s.kills)} killmail${s.kills === 1 ? '' : 's'}`, `${esc(d.themes[s.theme] || '')} theme`, s.visibility === 'members' ? 'members only' : 'public');
    else if (s.kills) facts.push(`${n0(s.kills)} killmail${s.kills === 1 ? '' : 's'} stored for them`);
    if (s.admins) facts.push(`${s.admins} extra admin${s.admins > 1 ? 's' : ''}`);
    return `<div class="hsrow st-${s.status}" data-row="${s.id}">
     <img src="${esc(s.logo || pic[s.kind](s.eid, 64))}" width="40" height="40" alt="">
     <div class="hsm"><div><b>${esc(s.name || s.ent)}</b> <span class="pill ${s.status}">${st[s.status] || s.status}</span></div>
      <div class="sub">${facts.join(' · ')}</div>${s.note ? `<div class="hullnote">${s.status === 'off' ? 'Suspended' : 'Declined'}: ${esc(s.note)}</div>` : ''}</div>
     <div class="hsa">${acts}</div>
     <form class="hinl" data-for="${s.id}" hidden></form></div>`;
  };
  h.innerHTML = `<div class="ph">Hosted boards<span class="sp"></span><span style="text-transform:none;letter-spacing:0;font-weight:500">*.${esc(d.domain)}</span></div>${cfBox}
    <div class="htabs" role="tablist">${tabs.map(([k, l]) => `<button class="btn" role="tab" data-ht="${k}" aria-selected="${k === admTab}">${l}${k === 'all' ? ` · ${d.sites.length}` : cnt(k) ? ` · ${cnt(k)}` : ''}</button>`).join('')}</div>
    ${rows.length ? rows.map(row).join('') : `<p class="empty">${admTab === 'pending' ? 'No requests waiting. Leaders ask from the Get a killboard page' + (d.auto ? ', and new boards go live without you while the box below is ticked.' : '.') : 'None.'}</p>`}${tools}`;
  wireCf(); wireTh();
  $('#hauto').onchange = e => post('admin_hosted', {auto: e.target.checked}).then(drawAdminSites).catch(x => alert(x.message));
  $$('[data-ht]', h).forEach(b => b.onclick = () => { admTab = b.dataset.ht; drawAdminSites(); });
  const act = async body => { try { await post('admin_site', body); drawAdminSites(); } catch (x) { return x.message; } };
  $$('[data-sa]', h).forEach(b => b.onclick = () => act({site: +b.dataset.sa, do: b.dataset.do}).then(m => m && alert(m)));
  $$('[data-open]', h).forEach(b => b.onclick = () => {
    const id = +b.dataset.id, s = d.sites.find(x => x.id === id), f = $(`.hinl[data-for="${id}"]`, h), kind = b.dataset.open;
    $$('.hinl', h).forEach(x => { if (x !== f) x.hidden = true; });
    if (!f.hidden && f.dataset.kind === kind) { f.hidden = true; return; }
    f.dataset.kind = kind; f.hidden = false;
    f.innerHTML = {
      deny: `<label>Reason<span class="hint">Optional. ${esc(s.by || 'They')} will see it on the Get a killboard page, and can ask again.</span><input type="text" name="v" maxlength="300" placeholder="For example: please use your alliance's name"></label><div class="row"><button class="btn danger" type="submit">Deny request</button><button class="btn" type="button" data-x>Cancel</button><span class="msg"></span></div>`,
      off: `<label>Reason<span class="hint">Optional. Shown to anyone who visits ${esc(s.slug)}.${esc(d.domain)} while it's suspended.</span><input type="text" name="v" maxlength="300"></label><div class="row"><button class="btn danger" type="submit">Suspend board</button><button class="btn" type="button" data-x>Cancel</button><span class="msg"></span></div>`,
      rename: `<label>New address<span class="slug"><input type="text" name="v" value="${esc(s.slug)}" maxlength="30" spellcheck="false" autocomplete="off"><span>.${esc(d.domain)}</span></span><span class="hint">The old address stops working straight away.</span></label><div class="row"><button class="btn pri" type="submit">Move</button><button class="btn" type="button" data-x>Cancel</button><span class="msg"></span></div>`,
      owner: `<label>New owner<span class="hint">Their exact pilot name. Use this when the owner has quit EVE or left the ${s.kind === 'alliance' ? 'alliance' : 'corporation'}. The new owner's EVE account is pinned the first time they open the admin panel. You still get no access yourself.</span><input type="text" name="v" maxlength="40" spellcheck="false" autocomplete="off"></label><div class="row"><button class="btn pri" type="submit">Change owner</button><button class="btn" type="button" data-x>Cancel</button><span class="msg"></span></div>`,
      delete: `<p>Delete <b>${esc(s.name || s.ent)}</b>? Its address stops working, and its logo, admins, settings and activity log are removed. Killmails stay stored.</p><div class="row"><button class="btn danger" type="submit">Delete board</button><button class="btn" type="button" data-x>Cancel</button><span class="msg"></span></div>`,
    }[kind];
    $('[data-x]', f).onclick = () => { f.hidden = true; };
    const inp = $('input', f); if (inp) inp.focus(); else $('button[type=submit]', f).focus();
    f.onsubmit = async e => { e.preventDefault(); const v = f.v ? f.v.value : '';
      const body = {site: id, do: {deny: 'denied', off: 'off', rename: 'rename', delete: 'delete', owner: 'owner'}[kind]}; if (kind === 'rename') body.slug = v; else if (kind === 'owner') body.name = v; else body.note = v;
      $('.msg', f).textContent = 'Saving…'; const m = await act(body); if (m) $('.msg', f).textContent = m; };
  });
}

/* ---------- front page: right now ---------- */
function nowHTML(n) {
  const mx = Math.max(1, ...n.hours.map(h => h.n)), tk = n.hours.reduce((s, h) => s + h.n, 0), ti = n.hours.reduce((s, h) => s + h.isk, 0);
  const peak = n.hours.reduce((a, h) => h.n > a.n ? h : a, n.hours[0]);
  return `<section class="pn now" aria-label="Right now"><div class="nowg">
   <div class="nowc"><div class="ph">Last 24 hours<span class="sp"></span><span class="sub nows">${n0(tk)} kills · ${isk(ti)} ISK</span></div>
    <div class="hbars">${n.hours.map(h => `<i class="t${tierOf(h.isk / Math.max(1, h.n) * 4)}" style="height:${Math.max(2, h.n / mx * 100)}%" title="${hm(h.h)} ${TZ()}: ${h.n} kills, ${isk(h.isk)} ISK"></i>`).join('')}</div>
    <div class="hlab2"><span>${hm(n.hours[0].h)}</span><span>${peak.n ? `Busiest ${hm(peak.h)}, ${peak.n} kills` : ''}</span><span>now</span></div></div>
   <div class="nowc"><div class="ph">Fights, last 3 hours</div>${n.fights.length ? n.fights.map(f => `<a class="fnow" href="#/battle/${f.key}">${f.live ? '<span class="lv" title="Kills in the last 30 minutes"></span>' : '<span class="lv off"></span>'}<span class="fnx"><span class="nm"><span class="sec" style="color:${secC(f.sys.sec)}">${secT(f.sys.sec)}</span> ${esc(f.sys.name)}</span><span class="sub">${esc(f.sys.region)} · ${f.count} destroyed · ${ago(f.end)}</span></span><span class="fi">${f.ships.map(s => im(pic.icon(s, 32), 24)).join('')}</span><b class="num t${tierOf(f.isk)}">${isk(f.isk)}</b></a>`).join('') : '<p class="empty">No fights of 3 or more kills in the last 3 hours.</p>'}</div>
   <div class="nowc"><div class="ph">Busiest systems, last hour</div>${n.hot.length ? n.hot.map((s, i) => `<a class="trow tb" href="#/system/${s.id}" style="--w:${(s.n / n.hot[0].n * 100).toFixed(1)}%"><span class="r">${i + 1}</span><span class="sec" style="color:${secC(s.sec)};width:30px;text-align:center">${secT(s.sec)}</span><span class="nm">${esc(s.name)} <span class="sub">${esc(s.region)}</span></span><span class="c num">${n0(s.n)}</span></a>`).join('') : '<p class="empty">Quiet: no kills in the last hour.</p>'}</div>
  </div></section>`;
}

/* ---------- kill explorer ---------- */
const XGROUPS = [
  ['a', 'Activity', [['solo', 'Solo'], ['pvp', 'PvP only'], ['awox', 'Awox'], ['gank', 'Highsec ganks'], ['npc', 'NPC']]],
  ['s', 'Space', [['hs', 'High'], ['ls', 'Low'], ['ns', 'Null'], ['wh', 'W-space'], ['pv', 'Pochven'], ['abyss', 'Abyssal']]],
  ['v', 'Value', [['1b', '1b+'], ['5b', '5b+'], ['10b', '10b+'], ['100b', '100b+']]],
  ['c', 'Victim', [['c:frig', 'Frigates'], ['c:dessie', 'Destroyers'], ['c:cruiser', 'Cruisers'], ['c:bc', 'Battlecruisers'], ['c:bs', 'Battleships'], ['c:cap', 'Capitals'], ['c:super', 'Supers'], ['c:titan', 'Titans'], ['c:freighter', 'Freighters'], ['c:indy', 'Industrials'], ['c:struct', 'Structures'], ['c:pod', 'Pods']]],
  ['g', 'Attackers', [['g1', '1'], ['g2', '2–4'], ['g5', '5–9'], ['g10', '10–24'], ['g25', '25–49'], ['g50', '50–99'], ['g100', '100+']]],
  ['tz', 'Timezone', [['tz:au', 'AU'], ['tz:ru', 'RU'], ['tz:eu', 'EU'], ['tz:use', 'US East'], ['tz:usw', 'US West']]],
];
const XPER = [['d7', '7 days'], ['d30', '30 days'], ['d90', '90 days'], ['d365', '1 year'], ['', 'All time']];
const XPRESET = [['Big kills', {v: '10b'}], ['Solo', {a: 'solo'}], ['Capitals', {c: 'c:cap'}], ['Supers & titans', {c: 'c:titan'}], ['Structures', {c: 'c:struct'}], ['Awox', {a: 'awox'}], ['Ganks', {a: 'gank'}], ['W-space', {s: 'wh'}], ['Abyssal', {s: 'abyss'}]];
function viewExplore(q) {
  const st = {}; XGROUPS.forEach(([k]) => { if (q.get(k)) st[k] = q.get(k); });
  st.d = q.has('d') ? q.get('d') : 'd30';
  // advanced search: who (with side), lost ship, where, dates. Kept in the address as w=kind:id:name|… so links can be shared.
  let who = (q.get('w') || '').split('|').filter(Boolean).map(s => { const [kind, id, ...n] = s.split(':'); return {kind, id: +id, name: decodeURIComponent(n.join(':'))}; }).filter(x => CATL[x.kind] && x.id);
  st.side = q.get('side') || 'any'; st.from = q.get('from') || ''; st.to = q.get('to') || '';
  const go = () => { const p = new URLSearchParams(); Object.entries(st).forEach(([k, v]) => { if (v || k === 'd') p.set(k, v); }); if (st.side === 'any') p.delete('side'); if (who.length) p.set('w', who.map(x => `${x.kind}:${x.id}:${encodeURIComponent(x.name)}`).join('|')); setUrl('#/kills?' + p); draw(); };
  const whoTok = () => who.map(x => ['character', 'corporation', 'alliance'].includes(x.kind) ? `e:${x.kind}:${x.id}:${st.side}` : x.kind === 'ship' ? `ship:${x.id}` : x.kind === 'system' ? `sys:${x.id}` : `reg:${x.id}`);
  const dt = s => s ? s.replace(/-/g, '') : '';
  const tokens = () => [...XGROUPS.map(([k]) => st[k]).filter(Boolean), ...whoTok(), st.from ? 'from:' + dt(st.from) : '', st.to ? 'to:' + dt(st.to) : '', st.from || st.to ? '' : st.d].filter(Boolean).join(',');
  const label = () => { const parts = [...who.map(x => x.name + (['character', 'corporation', 'alliance'].includes(x.kind) && st.side !== 'any' ? (st.side === 'att' ? ' killing' : ' dying') : '')), ...XGROUPS.map(([k, , os]) => os.find(o => o[0] === st[k])?.[1]).filter(Boolean)]; return (parts.length ? parts.join(' · ') : 'All kills') + ' · ' + (st.from || st.to ? `${st.from || 'start'} to ${st.to || 'now'}` : XPER.find(p => p[0] === st.d)[1].toLowerCase()); };
  main().innerHTML = `<div class="wrap"><div class="khead"><div><h1>Kill explorer</h1><div class="sub">Every stored killmail, sliced the way you want. Pick one option in any row and combine rows freely.</div></div></div>
   <div class="xpre">${XPRESET.map(([l, p], i) => `<button class="btn" type="button" data-pre="${i}">${l}</button>`).join('')}</div>
   <div class="pn xf">${XGROUPS.map(([k, l, os]) => `<div class="xr"><span class="xl">${l}</span><div class="seg" role="group" aria-label="${l}"><button class="btn" data-g="${k}" data-v="">Any</button>${os.map(([v, t]) => `<button class="btn" data-g="${k}" data-v="${v}">${t}</button>`).join('')}</div></div>`).join('')}
    <div class="xr"><span class="xl">Period</span><div class="seg" role="group" aria-label="Period">${XPER.map(([v, t]) => `<button class="btn" data-g="d" data-v="${v}">${t}</button>`).join('')}</div></div>
    <div class="xr"><span class="xl">Dates</span><div class="xd"><input type="date" id="xfrom" aria-label="From" value="${esc(st.from)}"><span class="sub">to</span><input type="date" id="xto" aria-label="To" value="${esc(st.to)}"><span class="sub">Dates replace the period.</span></div></div>
    <div class="xr"><span class="xl">Search</span><div class="xw"><div id="xwho"></div><div class="seg" role="group" aria-label="Pilots, corps and alliances as"><span class="sub" style="align-self:center">Pilots, corps and alliances as</span><button class="btn" data-g="side" data-v="any">Either</button><button class="btn" data-g="side" data-v="att">Attacker</button><button class="btn" data-g="side" data-v="vic">Victim</button></div></div></div></div>
   <div id="xl" style="margin-top:14px"></div></div>`;
  $$('[data-g]').forEach(b => b.onclick = () => { st[b.dataset.g] = b.dataset.v; go(); });
  $$('[data-pre]').forEach(b => b.onclick = () => { XGROUPS.forEach(([k]) => delete st[k]); Object.assign(st, XPRESET[+b.dataset.pre][1]); go(); });
  picker($('#xwho'), {cats: ['character', 'corporation', 'alliance', 'ship', 'system', 'region'], items: who, max: 10, placeholder: 'Add a pilot, corp, alliance, lost ship, system or region', onChange: l => { who = l; go(); }});
  $('#xfrom').onchange = e => { st.from = e.target.value; go(); }; $('#xto').onchange = e => { st.to = e.target.value; go(); };
  const draw = () => {
    $$('[data-g]').forEach(b => b.setAttribute('aria-pressed', (st[b.dataset.g] || '') === b.dataset.v && !(b.dataset.g === 'd' && (st.from || st.to))));
    const f = tokens();
    killList($('#xl'), before => api('feed', {before, f}).then(r => r.kills), {noFilter: true, title: esc(label()), empty: 'No stored kills match. Try a longer period or fewer filters.'});
  };
  draw();
}

/* ---------- front page ---------- */
let livePoll = null;
async function viewFront() {
  main().innerHTML = '<div class="skel" role="status">Loading the latest kills…</div>';
  const d = await api('front');
  const per = d.days ? d.days + ' days' : 'All stored';
  const topBox = (title, rows, kind) => `<div class="pn"><div class="ph">${title}<span class="sp"></span><span style="text-transform:none;letter-spacing:0;font-weight:500">${per}</span></div>${rows.length ? rows.map((r, i) => {
      const k = kind === 'ship' ? 'ship' : kind === 'system' ? 'system' : catKind(r.cat || kind);
      const img = kind === 'ship' ? im(pic.icon(r.id, 64), 32) : kind === 'system' ? `<span style="width:32px;text-align:center" class="sec" ><span style="color:${secC(r.sec)}">${secT(r.sec)}</span></span>` : im(pic[k] ? pic[k](r.id, 64) : '', 32);
      return `<a class="trow tb" href="#/${k}/${r.id}" style="--w:${(r.n / rows[0].n * 100).toFixed(1)}%"><span class="r">${i + 1}</span>${img}<span class="nm">${esc(r.name)}${kind === 'system' ? ` <span class="sub">${esc(r.region)}</span>` : ''}</span><span class="c num">${n0(r.n)}</span></a>`;
    }).join('') : '<p class="empty">Nothing yet.</p>'}</div>`;
  main().innerHTML = `<div class="wrap">
   ${wrapBanner(d)}
   ${HOSTED ? hostedHero(d) : frontHero(d)}
   ${!ME && !HOSTED ? `<div class="pn cta"><p><b style="color:var(--hi)">Your own killboard, and your corp's.</b> Log in with EVE Online, start a board, and ${esc(SITE)} pulls your history from zKillboard and keeps it current. Boards can be public or members-only, with private notes on every kill.</p>${ssoBtn()}</div>` : ''}
   ${(d.big.length || d.bigStruct.length) && secOn('biggest') ? `<section class="pn mv" aria-label="Most valuable kills"><div class="ph">${HOSTED ? 'Biggest kills' : 'Most valuable'}<span class="sub mvp">${d.days ? 'last ' + per : 'all stored'}</span><span class="sp"></span>
     <span class="seg" role="group" aria-label="Ships or structures">${d.big.length ? '<button class="btn" data-bk="big" aria-pressed="true">Ships</button>' : ''}${d.bigStruct.length ? `<button class="btn" data-bk="bigStruct" aria-pressed="${!d.big.length}">Structures</button>` : ''}</span>
</div>
    <div class="mvwrap"><button class="mvarr l" type="button" data-mv="-1" aria-label="Scroll left" aria-controls="bigk"><span aria-hidden="true">‹</span></button><div class="mvs" id="bigk" tabindex="0" aria-label="Most valuable kills, scroll sideways"></div><button class="mvarr r" type="button" data-mv="1" aria-label="Scroll right" aria-controls="bigk"><span aria-hidden="true">›</span></button></div></section>` : ''}
   ${d.now && secOn('now') ? nowHTML(d.now) : ''}
   ${HOSTED && secOn('record') ? '<div class="pn hrec"><div class="ph">Record</div><div id="statbox"></div></div>' : ''}
   <div class="fgrid"><div id="feed"></div>
    <div class="side">${HOSTED ? hostedSide(d, topBox) : `${sideLinksHTML(d.side)}${ME ? '<div id="myweek"></div>' : ''}${frontTops(d, per)}${sideActiveHTML(d.side, d.active)}${otdHTML(d.otd)}
     ${d.comments && d.comments.length ? `<div class="pn"><div class="ph">Latest comments</div>${d.comments.map(c => `<a class="lcm" href="#/kill/${c.kill}">${im(pic.icon(c.ship.id, 64), 32)}<div><div class="s"><b>${esc(c.by.name)}</b> on ${esc(c.ship.name)} · ${ago(c.t)}</div><div class="b">${esc(c.body)}</div></div></a>`).join('')}</div>` : ''}
     ${d.drops.length ? `<div class="pn"><div class="ph">Biggest drops<span class="sp"></span><span style="text-transform:none;letter-spacing:0;font-weight:500">${per}</span></div><p class="sub" style="margin:2px 12px 6px">Most ISK left in the wreck for the killers to loot, not the most expensive kills.</p>${d.drops.map((k, i) => `<a class="trow" href="#/kill/${k.id}" title="${isk(k.dropped)} dropped, out of ${isk(k.value)} destroyed and dropped in all"><span class="r">${i + 1}</span>${im(pic.icon(k.ship.id, 64), 32)}<span class="nm">${esc(k.ship.name)} <span class="sub">${esc(k.v.char?.name || k.v.corp?.name || '')}</span></span><span class="c num" style="color:var(--killt);text-align:right">${isk(k.dropped)} dropped<span class="sub" style="display:block;font-size:.85em">of ${isk(k.value)}</span></span></a>`).join('')}</div>` : ''}
     ${d.boards.length ? `<div class="pn"><div class="ph">Boards on ${esc(SITE)}</div>${d.boards.map(b => `<a class="trow" href="#/${b.kind}/${b.id}"><span></span>${im(pic[b.kind](b.id, 64), 32)}<span class="nm">${esc(b.name)}</span><span class="r">${b.kind === 'character' ? 'Pilot' : 'Corp'}</span></a>`).join('')}</div>` : ''}`}
    </div></div></div>`;
  if ($('#wfind')) $('#wfind').onclick = () => openSearch();
  let mvEnds = () => {};
  const bigk = which => {
    const h = $('#bigk'); if (!h) return;
    h.innerHTML = d[which].map((k, i) => `<a class="mvc t${tierOf(k.value)}" href="#/kill/${k.id}"><span class="mvi">${im(pic.render(k.ship.id, 256), 256, k.ship.name)}</span><span class="mvr num">${i + 1}</span>
      <b class="num mvv">${isk(k.value)}</b><span class="mvn">${esc(k.ship.name)}</span><span class="mvw">${esc(k.v.char?.name || k.v.corp?.name || '')}</span>
      <span class="mvx"><span class="sec" style="color:${k.sys ? secC(k.sys.sec) : ''}">${k.sys ? secT(k.sys.sec) : ''}</span> ${esc(k.sys?.name || '')} · ${ago(k.t)}</span></a>`).join('');
    h.scrollLeft = 0;
    $$('[data-bk]').forEach(b => b.setAttribute('aria-pressed', b.dataset.bk === which));
    requestAnimationFrame(() => mvEnds());
  };
  $$('[data-mv]').forEach(b => b.onclick = () => { const h = $('#bigk'); h.scrollBy({left: +b.dataset.mv * h.clientWidth * 0.8, behavior: RM ? 'auto' : 'smooth'}); });
  // the arrows sit at either end of the row; each one hides once there's nothing further that way
  mvEnds = () => { const h = $('#bigk'); if (!h) return; const max = h.scrollWidth - h.clientWidth - 2;
    $$('.mvarr').forEach(b => { const off = b.dataset.mv === '-1' ? h.scrollLeft <= 2 : h.scrollLeft >= max; b.disabled = off; }); };
  if ($('#bigk')) { $('#bigk').addEventListener('scroll', () => requestAnimationFrame(mvEnds), {passive: true}); addEventListener('resize', mvEnds, {passive: true}); }
  if ($('#bigk')) $('#bigk').addEventListener('keydown', e => { if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') { e.preventDefault(); e.stopPropagation(); $('#bigk').scrollBy({left: (e.key === 'ArrowRight' ? 1 : -1) * 220, behavior: RM ? 'auto' : 'smooth'}); } });
  $$('[data-bk]').forEach(b => b.onclick = () => bigk(b.dataset.bk));
  bigk(d.big.length ? 'big' : 'bigStruct');
  const L = killList($('#feed'), (before, f) => api('feed', {before, f}).then(r => r.kills), {filter: HOSTED ? ({nonpc: 'pvp', big: 'big'}[HOSTED.feed] || '') : '', title: HOSTED ? 'Kills and losses' : 'Kill feed', extra: '<span class="live"><i></i>Live</span>', empty: HOSTED ? 'No kills or losses stored yet. The history import fills this in as it reaches them.' : 'No public kills stored yet. Start a board and the history arrives within a few minutes.'});
  if (HOSTED) { if (secOn('record')) api('statbox', {kind: HOSTED.kind, id: HOSTED.id}).then(drawStatBox).catch(() => {}); api('facts', {kind: HOSTED.kind, id: HOSTED.id}).then(drawFacts).catch(() => {}); }
  if (!HOSTED) { frontTopsWire(d); sinceVisit(); if (ME) myWeek(); }
  clearInterval(livePoll);
  // new kills drop into the feed every 30 seconds; while the tab is in the background they're counted in its title instead
  let unseen = 0, polls = 0;
  const title = () => { const t = document.title.replace(/^\(\d+\+?\) /, ''); document.title = unseen ? `(${unseen > 99 ? '99+' : unseen}) ${t}` : t; };
  const poll = async () => { if (!$('#feed')) return; try { const r = await api('feed', {f: L.filter()}); const n = L.prepend(r.kills.slice(0, 20)); if (document.hidden) { unseen += n; title(); } } catch (e) {} };
  // and the numbers at the top every minute (the server works them out again every minute too)
  const tick = async () => { if (!$('#ftick')) return; try { const f = await api('front'); if ($('#ftick') && f.day) $('#ftick').innerHTML = frontTick(f); } catch (e) {} };
  livePoll = setInterval(() => { polls++; if (!document.hidden || polls % 2 === 0) poll(); if (!document.hidden && polls % 2 === 0) tick(); }, 30000);
  document.addEventListener('visibilitychange', function seen() { if (!$('#feed')) { document.removeEventListener('visibilitychange', seen); unseen = 0; title(); return; } if (!document.hidden) { unseen = 0; title(); } });
}

/* the front page's sidebar: the owner's other projects and the Discord (Site admin › Sidebar), and the week's activity */
const SIDE_ICONS = {
  skillsheet: '<path d="M6 4h14l6 6v18H6z M20 4v6h6 M10 15h12 M10 19h12 M10 23h8" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/>',
  sovmap: '<path d="M16 3l11 6.5v13L16 29 5 22.5v-13z M16 3v26 M5 9.5l22 13 M27 9.5l-22 13" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/>',
  guides: '<path d="M4 7c4-2 8-2 12 1 4-3 8-3 12-1v19c-4-2-8-2-12 1-4-3-8-3-12-1z M16 8v19" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/>',
  discord: '<path d="M25.7 7.3A22 22 0 0 0 20.3 5.6l-.7 1.4a20 20 0 0 0-7.2 0l-.7-1.4a22 22 0 0 0-5.4 1.7C2.9 12.4 2 17.4 2.4 22.3a22 22 0 0 0 6.6 3.4l1.4-2.3a14 14 0 0 1-2.3-1.1l.6-.4a15.6 15.6 0 0 0 13.6 0l.6.4c-.7.4-1.5.8-2.3 1.1l1.4 2.3a22 22 0 0 0 6.6-3.4c.5-5.7-.9-10.6-3.9-15zM11.5 19.3c-1.3 0-2.4-1.2-2.4-2.7s1-2.7 2.4-2.7 2.4 1.2 2.4 2.7-1 2.7-2.4 2.7zm9 0c-1.3 0-2.4-1.2-2.4-2.7s1-2.7 2.4-2.7 2.4 1.2 2.4 2.7-1 2.7-2.4 2.7z" fill="currentColor"/>',
};
function sideLinksHTML(sd) {
  if (!sd || !sd.links || !sd.links.length) return '';
  return `<nav class="pn sidel" aria-label="More from us"><div class="ph">More from us</div>${sd.links.map(l => {
    const ic = `<svg class="sli" width="28" height="28" viewBox="0 0 32 32" aria-hidden="true">${SIDE_ICONS[l.key] || ''}</svg>`;
    const txt = `<span class="sln"><b>${esc(l.label)}</b><span class="sub">${l.url ? esc(l.blurb) : 'Coming soon'}</span></span>`;
    return l.url ? `<a class="slr sl-${esc(l.key)}" href="${esc(l.url)}" target="_blank" rel="noopener">${ic}${txt}<span class="slx" aria-hidden="true">↗</span></a>`
      : `<div class="slr sl-${esc(l.key)} soon" aria-disabled="true">${ic}${txt}</div>`; }).join('')}</nav>`;
}
function sideActiveHTML(sd, a) {
  if (!a || (sd && sd.activity === false) || !a.kills) return '';
  const rows = [['Characters', a.characters], ['Corporations', a.corporations], ['Alliances', a.alliances], ['Ships', a.ships], ['Systems', a.systems], ['Regions', a.regions], ['Total kills', a.kills]];
  return `<div class="pn sidea"><div class="ph">Current activity<span class="sp"></span><span style="text-transform:none;letter-spacing:0;font-weight:500">${a.days} days</span></div><p class="sub" style="margin:6px 12px 2px">On at least one kill in the last ${a.days} days.</p>
    <dl>${rows.map(([k, v]) => `<div><dt>${k}</dt><dd class="num">${n0(v)}</dd></div>`).join('')}</dl></div>`;
}

/* the front page's opening: the day in numbers with how it compares to the day before, and the kill of the day */
function frontHero(d) {
  return frontHeroHTML(d);
}
/* the three numbers at the top, on their own so the open page can bring them up to date (see viewFront's poll) */
function frontTick(d) {
  const delta = (a, b) => { if (!a || !b) return ''; const p = (a - b) / b * 100; if (Math.abs(p) < 1) return '<em class="dl">Same as the day before</em>';
    return `<em class="dl ${p > 0 ? 'up' : 'dn'}"><span aria-hidden="true">${p > 0 ? '▲' : '▼'}</span> <span>${Math.abs(p) >= 100 ? n0(Math.round(Math.abs(p))) : Math.abs(p).toFixed(0)}% ${p > 0 ? 'up on the day before' : 'down on the day before'}</span></em>`; };
  return `<div><b class="num">${n0(d.day.kills)}</b><span>Kills, last 24 hours</span>${d.prev ? delta(d.prev.liveKills, d.prev.kills) : ''}</div><div><b class="num" style="color:var(--gold)">${isk(d.day.isk)}</b><span>ISK destroyed, 24 hours</span>${d.prev ? delta(d.prev.liveIsk, d.prev.isk) : ''}</div><div><b class="num">${n0(d.total)}</b><span>Killmails stored</span></div>`;
}
function frontHeroHTML(d) {
  const k = d.kotd;
  return `<section class="fhero">
    <div class="fhl"><h1>Latest kills</h1><p class="sub">Live from zKillboard. Search anyone to see their kills and intel, watch the people you care about, and log in to start your own board or your corp's.</p>
     <div class="tick" id="ftick" aria-live="off">${frontTick(d)}</div>
     <div id="since" role="status"></div></div>
    ${k ? `<a class="kotd t${tierOf(k.value)}" href="#/kill/${k.id}" aria-label="${k.today ? 'Kill of the day' : 'Biggest kill lately'}: ${esc(k.ship.name)}, ${isk(k.value)} ISK">
     <span class="kol">${k.today ? 'Kill of the day' : 'Biggest kill lately'}</span>
     <span class="koi"><img src="${pic.render(k.ship.id, 512)}" width="512" height="512" alt="" decoding="async"></span>
     <span class="kot"><b class="num kov">${isk(k.value)} <small>ISK</small></b><span class="kon">${esc(k.ship.name)}</span>
      <span class="kow">${k.v.char ? esc(k.v.char.name) : esc(k.v.corp?.name || '')}${k.v.char && k.v.corp ? ` <span class="sub">${esc(k.v.corp.name)}</span>` : ''}</span>
      <span class="kox">${k.sys ? `<span class="sec" style="color:${secC(k.sys.sec)}">${secT(k.sys.sec)}</span> <span translate="no">${esc(k.sys.name)}</span> · ` : ''}<span>${k.n === 1 ? 'Solo' : `${n0(k.n)} pilots`}</span> · <span>${ago(k.t)}</span></span></span></a>` : ''}
   </section>`;
}
/* the top lists, in one panel with a tab per list instead of five panels stacked down the side */
const FTOPS = [['characters', 'Pilots', 'character', 'Top pilots'], ['corporations', 'Corporations', 'corporation', 'Top corporations'], ['alliances', 'Alliances', 'alliance', 'Top alliances'], ['ships', 'Ships', 'ship', 'Top ships'], ['systems', 'Systems', 'system', 'Top systems']];
function frontTops(d, per) {
  const have = FTOPS.filter(([k]) => d.tops[k] && d.tops[k].length);
  if (!have.length) return '';
  return `<div class="pn ftop"><div class="ph">Top<span class="sp"></span><span style="text-transform:none;letter-spacing:0;font-weight:500">${per}</span></div><div class="seg ftabs" role="tablist" aria-label="Top lists">${have.map(([k, l, , t], i) => `<button class="btn" role="tab" id="ft-${k}" aria-controls="ftl" aria-selected="${!i}" data-ft="${k}" title="${t}">${l}</button>`).join('')}</div><div id="ftl" role="tabpanel"></div></div>`;
}
function frontTopsWire(d) {
  const box = $('#ftl'); if (!box) return;
  const show = key => { const [, , kind] = FTOPS.find(t => t[0] === key), rows = d.tops[key] || [];
    box.setAttribute('aria-labelledby', 'ft-' + key);
    box.innerHTML = rows.map((r, i) => { const k = kind === 'ship' || kind === 'system' ? kind : catKind(r.cat || kind);
      const img = kind === 'ship' ? im(pic.icon(r.id, 64), 32) : kind === 'system' ? `<span style="width:32px;text-align:center" class="sec"><span style="color:${secC(r.sec)}">${secT(r.sec)}</span></span>` : im(pic[k] ? pic[k](r.id, 64) : '', 32);
      return `<a class="trow tb" href="#/${k}/${r.id}" style="--w:${(r.n / rows[0].n * 100).toFixed(1)}%"><span class="r">${i + 1}</span>${img}<span class="nm">${esc(r.name)}${kind === 'system' ? ` <span class="sub">${esc(r.region)}</span>` : ''}</span><span class="c num">${n0(r.n)}</span></a>`; }).join('');
    $$('[data-ft]').forEach(b => b.setAttribute('aria-selected', b.dataset.ft === key)); };
  $$('[data-ft]').forEach(b => { b.onclick = () => show(b.dataset.ft);
    b.onkeydown = e => { if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return; const all = $$('[data-ft]'), i = all.indexOf(b), n = all[(i + (e.key === 'ArrowRight' ? 1 : all.length - 1)) % all.length]; n.focus(); n.click(); }; });
  show($('[data-ft]').dataset.ft);
}
/* on this day in earlier years: the biggest kill stored for today's date */
function otdHTML(list) {
  if (!list || !list.length) return '';
  return `<div class="pn otd"><div class="ph">On this day</div>${list.map(({year, kill: k}) => `<a class="trow" href="#/kill/${k.id}"><span class="r num">${year}</span>${im(pic.icon(k.ship.id, 64), 32)}<span class="nm">${esc(k.ship.name)} <span class="sub">${esc(k.v.char?.name || k.v.corp?.name || '')}</span></span><span class="c num" style="color:var(--gold)">${isk(k.value)}</span></a>`).join('')}</div>`;
}
/* since your last visit: this browser remembers when it last opened the front page (nothing is sent but that time) */
async function sinceVisit() {
  let last = 0; const now = Math.floor(Date.now() / 1000);
  try { last = +localStorage.getItem('wl-last') || 0; localStorage.setItem('wl-last', now); } catch (e) { return; }
  const box = $('#since'); if (!box || !last || now - last < 900) return;
  try {
    const r = await api('since', {t: last}); if (!r || !r.n || !$('#since')) return;
    const capped = r.from > last + 60;
    box.innerHTML = `<div class="since"><b>${capped ? 'In the last 3 days' : 'Since your last visit'}</b>${capped ? '' : `<span class="sub">${ago(last)}</span>`}
      <span><b class="num">${n0(r.n)}</b> <span>kills</span></span><span><b class="num" style="color:var(--gold)">${isk(r.isk)}</b> <span>ISK destroyed</span></span>
      ${r.top ? `<a href="#/kill/${r.top.id}"><span>Biggest kill</span> <span translate="no">${esc(r.top.ship.name)}</span> <span class="num">${isk(r.top.value)}</span></a>` : ''}<button class="x" type="button" aria-label="Dismiss">×</button></div>`;
    $('.x', box).onclick = () => { box.innerHTML = ''; };
  } catch (e) {}
}
/* your week: the logged-in pilot's last 7 days, against the 7 before */
async function myWeek() {
  const box = $('#myweek'); if (!box) return;
  let w; try { w = await api('my_week'); } catch (e) { return; }
  if (!$('#myweek')) return;
  const a = w.now, b = w.before, eff = a.ik + a.il ? a.ik / (a.ik + a.il) * 100 : null;
  const tr = (x, y) => x === y || (!x && !y) ? '' : `<em class="dl ${x > y ? 'up' : 'dn'}" title="The week before: ${n0(y)}"><span aria-hidden="true">${x > y ? '▲' : '▼'}</span> ${n0(Math.abs(x - y))}</em>`;
  box.innerHTML = `<div class="pn myw"><div class="ph">Your week<span class="sp"></span><a class="phl" href="#/character/${ME.id}">Your board</a></div>
    ${a.k + a.l ? `<div class="mywg"><div><b class="num" style="color:var(--killt)">${n0(a.k)}</b><span>Kills</span>${tr(a.k, b.k)}</div><div><b class="num" style="color:var(--losst)">${n0(a.l)}</b><span>Losses</span></div>
      <div><b class="num" style="color:var(--gold)">${isk(a.ik)}</b><span>ISK destroyed</span></div><div><b class="num">${eff === null ? '–' : eff.toFixed(0) + '%'}</b><span>Efficiency</span></div></div>
      ${w.best ? `<a class="trow" href="#/kill/${w.best.id}"><span class="r">Best</span>${im(pic.icon(w.best.ship.id, 64), 32)}<span class="nm">${esc(w.best.ship.name)} <span class="sub">${esc(w.best.v.char?.name || w.best.v.corp?.name || '')}</span></span><span class="c num" style="color:var(--gold)">${isk(w.best.value)}</span></a>` : ''}`
    : '<p class="empty">No kills or losses in the last 7 days.</p>'}</div>`;
}

/* ---------- entity pages ---------- */
const KLBL = {character: 'Pilot', corporation: 'Corporation', alliance: 'Alliance'};
const sumCat = c => c === 6 ? 'ship' : c === 87 ? 'fighter' : [22, 23, 40, 65].includes(c) ? 'struct' : 'other';
async function viewEntity(kind, id, tab) {
  main().innerHTML = '<div class="skel" role="status">Loading…</div>';
  const acct = kind === 'account';
  // ask for the side panels at the same time as the page itself (api() hands the same answer to their later calls)
  if (!acct) for (const a of ['statbox', 'calendar', 'facts', 'summary']) api(a, {kind, id}).catch(() => {});
  // Intel reads thousands of mails on a big corp or alliance: start it now, so the tab is ready when it's opened
  if (kind === 'corporation' || kind === 'alliance') setTimeout(() => { if (ROUTE().startsWith(`/${kind}/${id}`)) api('intel', {kind, id}).catch(() => {}); }, 400);
  const e = acct ? await api('account') : await api('entity', {kind, id});
  if (acct) id = e.id;
  const b = e.board, z = e.zkb;
  const st = z ? {k: z.shipsDestroyed, l: z.shipsLost, ik: z.iskDestroyed, il: z.iskLost, solo: z.soloKills, src: 'All time, from zKillboard'} : {k: e.local.kills, l: e.local.losses, ik: e.local.iskK, il: e.local.iskL, solo: e.local.solo, src: 'From mails stored here'};
  const eff = st.ik + st.il ? st.ik / (st.ik + st.il) * 100 : 0;
  const admin = b && b.admin, member = b && b.member;
  const vis = b ? (b.visibility === 'public' ? '<span class="badge">Public board</span>' : `<span class="badge priv">${kind === 'character' ? 'Private board' : 'Members-only board'}</span>`) : '';
  const tabs = [['recent', 'Recent'], ['intel', 'Intel'], ['kills', 'Kills'], ['losses', 'Losses'], ['top', 'Top'], ['battles', 'Battles']];
  if (kind === 'character') tabs.push(['trophies', 'Trophies']);
  if (kind === 'corporation' || kind === 'alliance') { tabs.splice(5, 0, ['members', 'Members']); tabs.push(['wars', 'Wars']); }
  if (acct) tabs.push(['characters', `Characters · ${e.chars.length}`]);
  if (admin) tabs.push(['settings', 'Board settings']);
  tab = tabs.some(t => t[0] === tab) ? tab : 'recent';
  const head = acct ? `<div class="pn ehead">${im(pic.character(id, 256), 128, '', 'pic')}
    <div><div class="sub">My board · every character on your login</div><h1>${esc(e.name)}${e.chars.length > 1 ? ` <span class="sub" style="font-size:1.125rem">+${e.chars.length - 1} alt${e.chars.length > 2 ? 's' : ''}</span>` : ''}</h1>
     <div class="aff">${e.chars.map(c => `<a href="#/character/${c.id}">${im(pic.character(c.id, 64), 32)}${esc(c.name)}</a>`).join('')}</div><div id="cal" class="hcal"></div></div>
    <div class="act"><span class="badge priv">Only you see this view</span><a class="btn" href="login.php?alt=1">Add a character</a></div></div>` : '';
  main().innerHTML = `<div class="wrap">
   ${head}${acct ? '' : `<section class="pn ehead eh2"${(m => m ? ` style="--mark:url(${m})"` : '')(e.ally ? pic.alliance(e.ally.id, 256) : e.corp ? pic.corporation(e.corp.id, 256) : kind === 'character' ? '' : pic[kind](id, 256))}>${im(pic[kind](id, 256), 128, '', 'pic')}
    <div class="ehm"><div class="sub">${KLBL[kind]}${e.ticker ? ` [${esc(e.ticker)}]` : ''}<span id="emem">${memLine(e)}</span> ${vis}</div><h1>${esc(e.name)}</h1>
     <div class="aff">${e.corp ? `<a href="#/corporation/${e.corp.id}">${im(pic.corporation(e.corp.id, 64), 32)}${esc(e.corp.name)}</a>` : ''}${e.ally ? `<a href="#/alliance/${e.ally.id}">${im(pic.alliance(e.ally.id, 64), 32)}${esc(e.ally.name)}</a>` : ''}</div>
     ${b && b.blurb ? `<p style="margin:10px 0 0;max-width:70ch">${esc(b.blurb)}</p>` : ''}
     <div class="etools">${ME ? `<button class="btn${e.watching ? ' pri' : ''}" id="watchb" type="button" aria-pressed="${!!e.watching}">${e.watching ? 'Watching' : 'Watch'}</button>` : ''}<button class="btn" type="button" id="elink">Copy link</button><a class="btn" href="#/compare?e=${kind}:${id}">Compare</a><a class="btn" href="${repHref(kind, id, thisMonth())}">Report</a>${kind === 'character' ? `<a class="btn" href="#/wrapped/${id}/${wrapYear()}">Wrapped</a>` : ''}<a class="btn" href="rss.php?kind=${kind}&id=${id}" title="RSS feed of their kills and losses">RSS</a><span class="ext"><a href="https://zkillboard.com/${kind}/${id}/" rel="noopener">zKillboard</a><a href="https://eve-kill.com/${kind}/${id}" rel="noopener">EVE-KILL</a>${kind === 'character' ? `<a href="https://evewho.com/character/${id}" rel="noopener">EVEWho</a>` : ''}${kind === 'alliance' ? `<a href="https://evemaps.dotlan.net/alliance/${id}" rel="noopener">DOTLAN</a>` : ''}</span></div><div class="facts" id="facts"></div><div id="cal" class="hcal"></div></div>
    <div class="est"><div class="esg"><div><b class="num" style="color:var(--killt)">${n0(st.k)}</b><span>Ships destroyed</span></div><div><b class="num" style="color:var(--losst)">${n0(st.l)}</b><span>Ships lost</span></div><div><b class="num" style="color:var(--gold)">${isk(st.ik)}</b><span>ISK destroyed</span></div><div><b class="num">${isk(st.il)}</b><span>ISK lost</span></div><div><b class="num">${n0(st.solo)}</b><span>Solo kills</span></div><div><b class="num">${eff.toFixed(1)}%</b><span>ISK efficiency</span></div></div>
     <div class="effb" title="ISK efficiency ${eff.toFixed(1)}%"><i style="width:${eff}%"></i></div>
     <p class="sub">${st.src}${z ? ` · ${n0(e.local.kills + e.local.losses)} stored here` : ''}${z && z.dangerRatio != null ? ` · ${z.dangerRatio}% dangerous, ${z.gangRatio}% in gangs` : ''}</p></div></section>`}
   ${e.canCreate ? `<div class="pn cta"><p><b style="color:var(--hi)">${kind === 'character' ? 'This is you. Start your personal board?' : 'Start a board for your corporation?'}</b> ${esc(SITE)} will pull ${kind === 'character' ? 'your' : 'the corp\'s'} history from zKillboard and keep it current from the live feed. You choose whether it's public or ${kind === 'character' ? 'just for you' : 'for corp members only'}.</p><button class="btn pri" id="mkboard" type="button">Start ${kind === 'character' ? 'my' : 'corp'} board</button></div>` : ''}
   ${b && !b.canView ? `<div class="flash">This is a members-only board. You can see the kills that are public on zKillboard; notes, battle write-ups and privately synced mails are for ${kind === 'character' ? 'the pilot' : 'corp members'} only.</div>` : ''}
   <div id="calday"></div>
   <div id="pullf"></div>
   ${e.history && !e.history.complete ? `<p class="sub" style="margin:10px 0 0">History on ${esc(SITE)} currently goes back to ${tEVE(e.history.oldest).slice(0, 10)} and is still being imported; older kills will appear as it reaches them.</p>` : ''}
   ${b && b.backfilling && b.canView ? `<div class="flash">Pulling history from zKillboard. New pages arrive every minute; ${n0(b.queued)} mails waiting to load.</div>` : ''}
   ${acct ? `<div class="skv" style="margin-top:14px"><div><b class="num">${n0(st.k)}</b><span>Ships destroyed</span></div><div><b class="num">${n0(st.l)}</b><span>Ships lost</span></div><div><b class="num" style="color:var(--gold)">${isk(st.ik)}</b><span>ISK destroyed</span></div><div><b class="num">${isk(st.il)}</b><span>ISK lost</span></div><div><b class="num">${eff.toFixed(1)}%</b><span>ISK efficiency</span></div><div><b class="num">${n0(st.solo)}</b><span>Solo kills</span></div></div>
   <p class="sub" style="margin:6px 0 14px">${st.src}</p>` : '<div style="height:14px"></div>'}
   <div class="pn sumpn" id="sumpn"><div class="ph"><span>Stats</span><span class="sp"></span><button class="btn" id="sumt" type="button" aria-expanded="true" aria-controls="sumb" style="min-height:30px">Hide</button></div>
    <div id="sumb">${acct ? '' : '<div id="statbox"></div>'}<div class="ig" id="sumh" style="padding:12px 14px 0">Summary</div>
     <div class="sumctl"><div class="seg" role="group" aria-label="Show"><button class="btn" data-sf="all" aria-pressed="true">All</button><button class="btn" data-sf="ship" aria-pressed="false">Ships</button><button class="btn" data-sf="struct" aria-pressed="false">Structures and deployables</button><button class="btn" data-sf="fighter" aria-pressed="false">Fighters</button></div>
      <div class="seg" role="group" aria-label="Sort"><button class="btn" data-ss="name" aria-pressed="true">A–Z</button><button class="btn" data-ss="k" aria-pressed="false">Most killed</button><button class="btn" data-ss="l" aria-pressed="false">Most lost</button></div></div>
     <div class="sumgrid" id="sumg"><p class="empty">Loading…</p></div><div style="height:14px"></div></div></div>
   <div class="tabs" role="tablist">${tabs.map(([k, l]) => `<button role="tab" data-tab="${k}" aria-selected="${k === tab}">${l}</button>`).join('')}</div>
   <div id="tabc"></div></div>`;
  // summary box
  let sumRows = [], sumF = 'all', sumS = 'name', sumG = null;   // sumG: a ship class picked in the Summary, which the kill lists below then show alone
  const drawSum = () => {
    const rows = sumRows.filter(r => sumF === 'all' || sumCat(r.cat) === sumF).sort((a, b) => sumS === 'name' ? a.name.localeCompare(b.name) : sumS === 'k' ? b.k - a.k || b.l - a.l : b.l - a.l || b.k - a.k);
    const mk = Math.max(1, ...rows.map(r => r.k));
    const host = $('#sumg');
    host.onclick = ev => { const bt = ev.target.closest('[data-sg]'); if (!bt) return; const r = sumRows.find(x => x.gid === +bt.dataset.sg); if (!r) return;
      sumG = {id: r.gid, name: r.name}; drawSum(); showTab(bt.dataset.side); $('#tabc').scrollIntoView({block: 'start', behavior: RM ? 'auto' : 'smooth'}); };
    $('#sumg').innerHTML = `<div class="srow hd"><span>Ship class</span><span style="text-align:right">Killed</span><span style="text-align:right">Lost</span></div>` + rows.map(r => `<div class="srow sclk${sumG && sumG.id === r.gid ? ' on' : ''}" title="${esc(r.name)}: ${r.k} killed, ${r.l} lost"><button type="button" class="nm" data-sg="${r.gid}" data-side="recent" aria-label="${esc(r.name)}: show kills and losses">${esc(r.name)}</button><button type="button" class="num k${r.k ? '' : ' z'}" data-sg="${r.gid}" data-side="kills" aria-label="${esc(r.name)} killed: ${r.k}, show them"${r.k ? '' : ' disabled'}>${n0(r.k)}</button><button type="button" class="num l${r.l ? '' : ' z'}" data-sg="${r.gid}" data-side="losses" aria-label="${esc(r.name)} lost: ${r.l}, show them"${r.l ? '' : ' disabled'}>${n0(r.l)}</button><i class="bar" style="width:${r.k / mk * 100}%"></i></div>`).join('') || '<p class="empty">Nothing in this group.</p>';
  };
  $$('[data-sf]').forEach(x => x.onclick = () => { sumF = x.dataset.sf; $$('[data-sf]').forEach(y => y.setAttribute('aria-pressed', y === x)); drawSum(); });
  $$('[data-ss]').forEach(x => x.onclick = () => { sumS = x.dataset.ss; $$('[data-ss]').forEach(y => y.setAttribute('aria-pressed', y === x)); drawSum(); });
  const sumSet = open => { $('#sumb').hidden = !open; $('#sumt').textContent = open ? 'Hide' : 'Show'; $('#sumt').setAttribute('aria-expanded', open); try { localStorage.setItem('wl-sum-open', open ? '1' : '0') } catch (x) {} };
  $('#sumt').onclick = () => sumSet($('#sumb').hidden);
  { let o = true; try { o = localStorage.getItem('wl-sum-open') !== '0' } catch (x) {} sumSet(o); }
  if (!acct) api('statbox', {kind, id}).then(drawStatBox).catch(() => {});
  api('calendar', {kind, id}).then(r => drawCalendar(r, kind, id)).catch(() => {});
  if (!acct) api('facts', {kind, id}).then(drawFacts).catch(() => {});
  if (kind === 'alliance' && (e.members == null || e.membersApprox)) api('members', {kind, id}).then(m => { const h = $('#emem'); if (h && m.members != null) h.innerHTML = memLine(m); }).catch(() => {});
  api('summary', {kind, id}).then(s => { if (!$('#sumg')) return; sumRows = s.groups; $('#sumh').textContent = s.src === 'zkb' ? 'Summary · all time · zKillboard' : `Summary · from mails stored on ${SITE}`; drawSum(); }).catch(x => { if ($('#sumg')) $('#sumg').innerHTML = `<p class="empty">${esc(x.message)}</p>`; });

  if ($('#mkboard')) $('#mkboard').onclick = async ev => { ev.target.disabled = true; try { await post('board_create', {kind: e.canCreate}); await loadMe(); route(); } catch (x) { ev.target.disabled = false; alert(x.message); } };
  const showTab = t => {
    $$('.tabs [data-tab]').forEach(x => x.setAttribute('aria-selected', x.dataset.tab === t));
    setUrl(acct ? `#/me${t === 'recent' ? '' : '/' + t}` : `#/${kind}/${id}${t === 'recent' ? '' : '/' + t}`);
    const host = $('#tabc');
    if (['recent', 'kills', 'losses'].includes(t)) {
      const side = t === 'recent' ? 'all' : t;
      const gf = f => [f, sumG ? 'sc:' + sumG.id : ''].filter(Boolean).join(',');
      killList(host, (before, f) => api('entity_kills', {kind, id, side, before, f: gf(f)}).then(r => r.kills), {title: (t === 'recent' ? 'Kills and losses' : t === 'kills' ? 'Kills' : 'Losses') + (sumG ? ` · ${esc(sumG.name)}` : ''),
        extra: sumG ? `<button class="btn" type="button" data-sgclr style="min-height:28px">Show every ship class</button>` : '', empty: sumG ? `None of their ${esc(sumG.name)} kills or losses are stored on ${esc(SITE)} yet. The Summary counts are zKillboard's, for all time.` : b ? 'Nothing here yet. If the board is new, history is still loading.' : 'No kills stored for them yet.'});
      const clr = $('[data-sgclr]', host); if (clr) clr.onclick = () => { sumG = null; drawSum(); showTab(t); };
    } else if (t === 'top') entityTops(host, kind, id);
    else if (t === 'intel') intelTab(host, kind, id, e);
    else if (t === 'battles') battleList(host, {kind, id}, `${kind}:${id}`);
    else if (t === 'members') leaderboardTab(host, kind, id);
    else if (t === 'trophies') trophiesTab(host, id);
    else if (t === 'wars') warsTab(host, kind, id);
    else if (t === 'characters') charactersTab(host, e);
    else if (t === 'settings') boardSettings(host, e);
  };
  $$('.tabs [data-tab]').forEach(x => x.onclick = () => showTab(x.dataset.tab));
  showTab(tab);
  if ($('#elink')) $('#elink').onclick = async ev => { const url = shareUrl(kind, `#/${kind}/${id}`); passLink(url, ev.target); };
  if ($('#watchb')) $('#watchb').onclick = async ev => {
    const btn = ev.currentTarget, on = btn.getAttribute('aria-pressed') !== 'true';
    btn.disabled = true;
    try { const r = await post('watch', {kind, id, on}); btn.setAttribute('aria-pressed', r.watching); btn.textContent = r.watching ? 'Watching' : 'Watch'; btn.classList.toggle('pri', r.watching); } catch (x) { alert(x.message); }
    btn.disabled = false;
  };
  // refresh only the kill lists as history arrives, so other tabs keep their state
  if (e.pull && !e.pull.done) runPull(kind, id, () => { const t = $('.tabs [aria-selected=true]')?.dataset.tab || 'recent'; if (['recent', 'kills', 'losses'].includes(t)) showTab(t); });
}

/** First look at someone: pull their recent zKillboard history, a few seconds per request, with progress. */
let pullRun = 0;
async function runPull(kind, id, onDone) {
  const my = ++pullRun, box = $('#pullf');
  const draw = p => {
    if (!box || my !== pullRun) return;
    const got = Math.max(0, p.found - p.left), pct = p.found ? got / p.found * 100 : 5;
    box.innerHTML = `<div class="pn pullbox"><div><b>Pulling recent history from zKillboard</b><div class="sub">${p.listed ? `${n0(got)} of ${n0(p.found)} killmails loaded` : 'Asking zKillboard for the latest kills…'} · keep browsing, it carries on in the background.</div></div><div class="pbar"><i style="width:${pct}%"></i></div></div>`;
  };
  draw({found: 0, left: 0, listed: false});
  let lastShown = 0;
  for (let i = 0; i < 150 && my === pullRun && document.body.contains(box); i++) {
    let p;
    try { p = await api('pull', {kind, id}); } catch (e) { box.innerHTML = ''; return; }
    draw(p);
    const got = p.found - p.left;
    if (!document.body.contains(box) || my !== pullRun) return;   // they moved on; the cron job finishes the rest
    if (p.done) { box.innerHTML = ''; onDone(); return; }
    if (got - lastShown >= 40) { lastShown = got; onDone(); }
    await new Promise(r => setTimeout(r, 700));
  }
}

/* ---------- intel ---------- */
const DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
const yrs = t => { const d = (Date.now() / 1000 - t) / 86400; return d >= 365 ? (d / 365.25).toFixed(1) + ' years' : Math.round(d) + ' days'; };
const span = (a, b) => { const d = ((b || Date.now() / 1000) - a) / 86400; return d >= 365 ? (d / 365.25).toFixed(1) + ' y' : d >= 30 ? Math.round(d / 30.4) + ' mo' : Math.max(1, Math.round(d)) + ' d'; };
const hh = h => String(h).padStart(2, '0') + ':00';
/** Corps and alliances: the other groups on their kills, outside their own. */
function fliesWithHTML(f, kind) {
  const rows = f.groups.map((x, i) => `<a class="trow" href="#/${x.kind}/${x.id}" title="${x.kind === 'alliance' ? 'Alliance' : 'Corporation'}: on ${n0(x.n)} of their ${n0(f.kills)} kills (${x.share}%), ${n0(x.pilots)} pilots"><span class="r">${i + 1}</span>${im(pic[x.kind](x.id, 64), 32)}<span class="nm">${esc(x.name || String(x.id))} <span class="grp-ship">${n0(x.pilots)} pilot${x.pilots === 1 ? '' : 's'} · ${x.share}%</span></span><span class="c num" title="Killmails together">${n0(x.n)}</span></a>`).join('');
  return `<div class="pn" style="margin-bottom:14px"><div class="ph">Flies with · 180 days<span class="sp"></span><span style="text-transform:none;letter-spacing:0;font-weight:500">outside their own ${kind === 'alliance' ? 'alliance' : 'corp and alliance'}</span></div>${rows ? `<div class="fwg">${rows}</div>` : `<p class="empty">${f.kills ? `No one outside their own ${kind === 'alliance' ? 'alliance' : 'corp'} on their stored kills.` : 'No kills stored.'}</p>`}</div>`;
}
// a pilot's Intel: lists of pilots, groups and hulls, each a numbered row like the rest of the tab
const iPil = (xs, empty) => xs && xs.length ? xs.map((x, i) => `<a class="trow" href="#/character/${x.id}"><span class="r">${i + 1}</span>${im(pic.character(x.id, 64), 32)}<span class="nm">${esc(x.name || String(x.id))}${x.corp ? ` <span class="grp-ship">${esc(x.corp.name)}</span>` : ''}</span><span class="c num" title="Killmails">${n0(x.n)}</span></a>`).join('') : `<p class="empty">${empty}</p>`;
const iGrp = (xs, empty) => xs && xs.length ? xs.map((x, i) => `<a class="trow" href="#/${x.kind}/${x.id}"><span class="r">${i + 1}</span>${im(pic[x.kind](x.id, 64), 32)}<span class="nm">${esc(x.name || String(x.id))}${x.isk != null ? ` <span class="grp-ship">${isk(x.isk)} ISK</span>` : x.pilots != null ? ` <span class="grp-ship">${n0(x.pilots)} pilot${x.pilots === 1 ? '' : 's'} · ${x.share}%</span>` : ''}</span><span class="c num" title="Killmails">${n0(x.n)}</span></a>`).join('') : `<p class="empty">${empty}</p>`;
const iShp = (xs, empty) => xs && xs.length ? xs.map((x, i) => `<a class="trow" href="#/ship/${x.id}"><span class="r">${i + 1}</span>${im(pic.icon(x.id, 64), 32)}<span class="nm">${esc(x.name)} <span class="grp-ship">${esc(x.group)}</span></span><span class="c num">${n0(x.n)}</span></a>`).join('') : `<p class="empty">${empty}</p>`;
const iPn = (title, body, note = '') => `<div class="pn"><div class="ph">${title}${note ? `<span class="sp"></span><span style="text-transform:none;letter-spacing:0;font-weight:500">${note}</span>` : ''}</div>${body}</div>`;
function pilotIntelHTML(d) {
  const S = d.shoots, K = d.killedBy, B = d.blows, T = d.totals;
  if (!S) return d.associates ? `<div style="margin-bottom:14px">${iPn('Flies with · 180 days', iPil(d.associates, 'No shared killmails stored.'))}</div>` : '';   // saved before 1.60.0: the full one follows within minutes
  const g = (b, s, st = '') => `<div><b class="num"${st}>${b}</b><span>${s}</span></div>`;
  const tot = T ? `<div class="pn" style="margin-bottom:14px"><div class="ph">Record · last 6 months</div><div class="st"><div class="grid2 g4">${g(n0(T.kills), 'Kills') + g(n0(T.losses), 'Losses')
    + g(isk(T.iskKilled), 'ISK destroyed', ' style="color:var(--gold)"') + g(isk(T.iskLost), 'ISK lost') + g(T.eff != null ? T.eff + '%' : '—', 'Efficiency (ISK)')
    + g(n0(T.solo), 'Solo kills') + g(B && B.kills ? Math.round(B.final / B.kills * 100) + '%' : '—', 'Final blows') + g(B && B.dmg != null ? B.dmg + '%' : '—', 'Their share of the damage')}</div></div></div>` : '';
  const C = d.corps;   // saved before 1.61.0: no corps list until it is worked out again
  return `<div class="igrid" style="margin-bottom:14px">${iPn('Flies with · pilots · 180 days', iPil(d.associates, 'No shared killmails stored.'))}
    ${C ? iPn('Flies with · corporations', iCorp(C), `on ${n0(C.kills)} kills`) : iPn('Flies with · other corps and alliances', iGrp(d.flies && d.flies.groups, 'No one outside their own corp and alliance on their kills.'))}</div>
   ${C && d.flies && d.flies.groups.length ? fliesWithHTML(d.flies, 'character') : ''}
   ${tot}
   ${fightsHTML(S, K)}
   <div class="igrid" style="margin-bottom:14px">${iPn('Ships they kill', iShp(S.ships, 'No kills stored.'))}${iPn('Weapons they use', iShp(d.weapons, 'Nothing stored.'))}</div>
   <div class="igrid" style="margin-bottom:14px">${iPn('Ships that kill them', iShp(K.ships, 'No losses stored.'))}${iPn('Ships they lose', iShp(K.lost, 'No losses stored.'))}</div>`;
}
// the corps of the pilots on their kills, their own corp marked
const iCorp = C => C.list.length ? C.list.map((x, i) => `<a class="trow" href="#/corporation/${x.id}" title="On ${n0(x.n)} of their ${n0(C.kills)} kills (${x.share}%), ${n0(x.pilots)} pilot${x.pilots === 1 ? '' : 's'}${x.ally ? ' · ' + esc(x.ally.name) : ''}"><span class="r">${i + 1}</span>${im(pic.corporation(x.id, 64), 32)}<span class="nm">${esc(x.name || String(x.id))}${x.own ? ' <span class="owntag">their corp</span>' : ''} <span class="grp-ship">${n0(x.pilots)} pilot${x.pilots === 1 ? '' : 's'} · ${x.share}%</span></span><span class="c num" title="Killmails together">${n0(x.n)}</span></a>`).join('') : '<p class="empty">No one else on their stored kills.</p>';
/** Who they shoot most and who kills them most: groups and pilots, for a pilot, corp or alliance. */
const fightsHTML = (S, K, own = '') => S && K ? `<div class="igrid" style="margin-bottom:14px">${iPn('Shoots most · corps and alliances', iGrp(S.groups, 'No kills stored.'), `from ${n0(S.kills)} kills${own}`)}${iPn('Shoots most · pilots', iPil(S.pilots, 'No kills stored.'))}</div>
   <div class="igrid" style="margin-bottom:14px">${iPn('Killed most by · corps and alliances', iGrp(K.groups, 'No losses stored.'), `from ${n0(K.losses)} losses${own}`)}${iPn('Killed most by · pilots', iPil(K.pilots, 'No losses stored.'))}</div>` : '';
async function intelTab(host, kind, id, e) {
  host.innerHTML = '<p class="empty">Reading the record…</p>';
  let d;
  try { d = await api('intel', {kind, id}); } catch (x) { host.innerHTML = `<p class="empty">${esc(x.message)}</p>`; return; }
  const g = (b, s) => `<div><b class="num">${b}</b><span>${s}</span></div>`;
  const r = d.record || {};
  let rec = '';
  if (kind === 'character') rec = g(r.born ? yrs(r.born) : '—', r.born ? 'Pilot age · born ' + tEVE(r.born).slice(0, 10) : 'Pilot age')
    + (r.sec != null ? `<div><b class="num" style="color:${r.sec < -2 ? 'var(--loss)' : r.sec < 0 ? '#e0a144' : 'var(--kill)'}">${r.sec.toFixed(2)}</b><span>Security status</span></div>` : g('—', 'Security status'))
    + g(d.historyCount ?? '—', 'Corporations joined') + g(d.history && d.history[0] ? span(d.history[0].from) : '—', 'In current corp');
  else if (kind === 'corporation') rec = g(r.founded ? yrs(r.founded) : '—', r.founded ? 'Founded ' + tEVE(r.founded).slice(0, 10) : 'Age') + g(r.members != null ? n0(r.members) : '—', 'Members')
    + g(n0(d.active || 0), 'Pilots on a kill, 30 days') + g(r.ceo ? ent(r.ceo, 'character') : '—', 'CEO') + g(r.tax != null ? r.tax + '%' : '—', 'Tax rate');
  else if (kind === 'alliance') rec = g(r.founded ? yrs(r.founded) : '—', r.founded ? 'Founded ' + tEVE(r.founded).slice(0, 10) : 'Age') + g(r.members != null ? n0(r.members) + (r.membersPartial ? '+' : '') : '—', 'Members') + g(r.corps != null ? n0(r.corps) : '—', 'Member corporations')
    + g(n0(d.active || 0), 'Pilots on a kill, 30 days') + g(r.executor ? ent(r.executor, 'corporation') : '—', 'Executor');
  const G = d.gang, pc = n => G.kills ? Math.round(n / G.kills * 100) + '%' : '—';
  const L = d.last;
  const mx = Math.max(1, ...d.heat.grid.flat());
  const heat = `<div class="heat" role="img" aria-label="Activity by weekday and hour, EVE time">${d.heat.grid.map((row, di) => `<span class="dl">${DAYS[di]}</span>${row.map((n, h) => `<i title="${DAYS[di]} ${hh(h)} · ${n}" style="opacity:${n ? .15 + n / mx * .85 : .06}"></i>`).join('')}`).join('')}<span></span>${[0, 6, 12, 18].map(h => `<span class="hl" style="grid-column:${h + 2} / span 6">${hh(h)}</span>`).join('')}</div>`;
  const hk = kind === 'character' ? 'corporation' : 'alliance';
  const hist = d.history ? `<div class="pn" style="margin-top:14px"><div class="ph">${kind === 'character' ? 'Corporation history' : 'Alliance history'}${d.historyCount > d.history.length ? ` · latest ${d.history.length} of ${d.historyCount}` : ''}</div>${d.history.map(h => `<div class="hrow">${h.id ? im(pic[hk](h.id, 64), 28) : '<span></span>'}<div>${h.id ? ent(h, hk) : esc(h.name)}${h.npc ? ' <span class="sub">NPC corp</span>' : ''}<div class="sub">${tEVE(h.from).slice(0, 10)} – ${h.to ? tEVE(h.to).slice(0, 10) : 'now'}</div></div><span class="sub num">${span(h.from, h.to)}</span></div>`).join('')}</div>` : '';
  const sysList = d.systems && d.systems.length ? d.systems.map((x, i) => `<a class="trow" href="#/system/${x.id}"><span class="r">${i + 1}</span><span class="nm"><span style="color:${secC(x.sec)}">${secT(x.sec)}</span> ${esc(x.name)} <span class="grp-ship">${esc(x.region)}</span></span><span class="c num">${n0(x.n)}</span></a>`).join('') : '<p class="empty">Nothing stored.</p>';
  const side = kind === 'character' || kind === 'account'
    ? iPn('Where they fight · 180 days', sysList)
    : d.corps ? `<div class="pn"><div class="ph">Member corporations · ${n0(r.corps ?? d.corps.length)}${d.corps.length >= 200 && r.corps > d.corps.length ? ` · ${n0(d.corps.length)} shown` : ''}</div><div class="clist">${d.corps.map(x => `<a class="trow" href="#/corporation/${x.id}"><span></span>${im(pic.corporation(x.id, 64), 32)}<span class="nm">${esc(x.name)}</span><span></span></a>`).join('')}</div></div>` : '<div></div>';
  // corps and alliances: who they fly with leads the tab
  const flies = kind === 'character' || kind === 'account' ? pilotIntelHTML(d) : (d.flies ? fliesWithHTML(d.flies, kind) : '') + fightsHTML(d.shoots, d.killedBy, ` · not their own ${kind === 'alliance' ? 'alliance' : 'corp'}`);
  host.innerHTML = `${flies}${threatHTML(d.threat, kind)}<div class="pn"><div class="ph">Public record</div><div class="st"><div class="grid2 g4">${rec}</div></div></div>
   <div class="igrid">
    <div class="pn"><div class="ph">Last seen</div><div class="st">${L ? `<a class="lrow" href="#/kill/${L.kill}" style="border:0;padding:0">${L.ship ? shipImg(L.ship.id, 44) : '<span></span>'}<div><div class="n">${ago(L.t)}${L.ship ? ' · ' + esc(L.ship.name) : ''}</div><div class="s">${L.sys ? `<span style="color:${secC(L.sys.sec)}">${secT(L.sys.sec)}</span> ${esc(L.sys.name)}, ${esc(L.sys.region)} · ` : ''}${tEVE(L.t)}</div></div></a>` : '<p class="sub" style="margin:0">No killmails stored yet.</p>'}
     <h3>How they fight · 180 days</h3><div class="grid2">${g(G.kills ? n0(G.kills) : '0', 'Kills') + g(G.avg ?? '—', 'Average pilots on their kills') + g(pc(G.solo), 'Solo') + g(pc(G.small), '5 pilots or fewer') + g(pc(G.big), '30 pilots or more')}</div></div></div>
    <div class="pn"><div class="ph">When they're active<span class="sp"></span><span style="text-transform:none;letter-spacing:0;font-weight:500">${d.heat.src === 'zkb' ? 'all time, zKillboard' : 'stored kills, 180 days'}</span></div><div class="st">
     ${d.peak ? `<p style="margin:0 0 10px">Busiest ${hh(d.peak.from)}–${hh(d.peak.to)} EVE, with ${d.peak.share}% of their kills.</p>` : '<p class="sub" style="margin:0 0 10px">Not enough kills to tell.</p>'}${heat}</div></div>
   </div>
   <div class="igrid">
    <div class="pn"><div class="ph">Flies most · 180 days</div>${d.ships.length ? d.ships.map((x, i) => `<a class="trow" href="#/ship/${x.id}"><span class="r">${i + 1}</span>${im(pic.icon(x.id, 64), 32)}<span class="nm">${esc(x.name)} <span class="grp-ship">${esc(x.group)}</span></span><span class="c num">${n0(x.n)}</span></a>`).join('') : '<p class="empty">Nothing stored.</p>'}
     <div class="ig">Regions</div>${d.regions.length ? d.regions.map(x => `<div class="trow" style="grid-template-columns:minmax(0,1fr) auto"><span class="nm">${esc(x.name)}</span><span class="c num">${n0(x.n)}</span></div>`).join('') : '<p class="empty">Nothing stored.</p>'}</div>
    ${side}
   </div>
   ${hist}
   <p class="sub">From CCP's public records and the killmails stored here. Looking someone up pulls their latest kills from zKillboard; watch them to keep everything.</p>`;
}


async function entityTops(host, kind, id) {
  host.innerHTML = '<p class="empty">Loading…</p>';
  const draw = async days => {
    const t = await api('entity_tops', {kind, id, days});
    const box = (title, rows, how) => `<div class="pn"><div class="ph">${title}</div>${rows && rows.length ? rows.map((r, i) => {
        const k = how === 'ship' ? 'ship' : how === 'system' ? 'system' : catKind(r.cat || 'corporation');
        const img = how === 'ship' ? im(pic.icon(r.id, 64), 32) : how === 'system' ? `<span class="sec" style="width:32px;text-align:center;color:${secC(r.sec)}">${secT(r.sec)}</span>` : im((pic[k] || pic.corporation)(r.id, 64), 32);
        return `<a class="trow" href="#/${k}/${r.id}"><span class="r">${i + 1}</span>${img}<span class="nm">${esc(r.name)}${how === 'ship' ? ` <span class="grp-ship">${esc(r.group)}</span>` : how === 'system' ? ` <span class="grp-ship">${esc(r.region)}</span>` : ''}</span><span class="c num">${n0(r.n)}</span></a>`;
      }).join('') : '<p class="empty">Nothing yet.</p>'}</div>`;
    const mx = Math.max(1, ...t.hours);
    host.innerHTML = `<div class="pn" style="margin-bottom:14px"><div class="ph">Last 12 months<span class="sp"></span><span class="live" style="gap:12px"><span><i style="background:var(--kill);box-shadow:none;animation:none"></i> Kills</span><span><i style="background:var(--loss);box-shadow:none;animation:none"></i> Losses</span></span></div><div id="months"><p class="empty">Loading…</p></div></div>
     <div class="filt" role="group" aria-label="Period">${[[0, 'All stored'], [7, '7 days'], [30, '30 days'], [90, '90 days']].map(([d, l]) => `<button class="btn" data-days="${d}" aria-pressed="${d === days}">${l}</button>`).join('')}</div>
     ${t.capped ? `<p class="sub" style="margin:0 0 10px">From their newest ${n0(t.capped)} kills and losses${days ? ` in the last ${days} days` : ''}: they have too many to count every one quickly.</p>` : ''}
     <div class="tgrid">${box('Ships flown', t.ships, 'ship')}${box('Ships killed', t.victims, 'ship')}${box('Systems', t.systems, 'system')}${box('Most killed', t.opponents, 'ent')}${box('Killed by', t.killers, 'ent')}${t.pilots ? box('Top pilots', t.pilots.map(p => ({...p, cat: 'character'})), 'ent') : ''}</div>
     <div class="pn" style="margin-top:14px"><div class="ph">Kills by hour · EVE time</div><div class="hours">${t.hours.map((n, h) => `<i title="${String(h).padStart(2, '0')}:00 · ${n} kills" style="height:${n / mx * 100}%"></i>`).join('')}</div><div class="hlab"><span>00:00</span><span>06:00</span><span>12:00</span><span>18:00</span><span>23:00</span></div></div>`;
    $$('[data-days]', host).forEach(x => x.onclick = () => draw(+x.dataset.days));
    api('months', {kind, id}).then(r => { if ($('#months')) $('#months').innerHTML = monthsChart(r.months); }).catch(() => {});
  };
  try { await draw(0); } catch (e) { host.innerHTML = `<p class="empty">${esc(e.message)}</p>`; }
}

function monthsChart(ms) {
  const mk = Math.max(1, ...ms.map(m => m.k)), ml = Math.max(1, ...ms.map(m => m.l));
  const MN = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  return `<div class="mchart">${ms.map(m => `<div class="mc" title="${m.m}: ${m.k} kills (${isk(m.ik)} ISK), ${m.l} losses (${isk(m.il)} ISK)"><span class="u"><b class="num">${m.k || ''}</b><i style="height:${m.k / mk * 100}%"></i></span><span class="d"><i style="height:${m.l / ml * 100}%"></i><b class="num">${m.l || ''}</b></span><span class="lb">${MN[+m.m.slice(5) - 1]}</span></div>`).join('')}</div>
  <div class="sumtot" style="padding:4px 14px 12px"><span>Kills <b>${n0(ms.reduce((s, m) => s + m.k, 0))}</b></span><span>ISK destroyed <b>${isk(ms.reduce((s, m) => s + m.ik, 0))}</b></span><span>Losses <b>${n0(ms.reduce((s, m) => s + m.l, 0))}</b></span><span>ISK lost <b>${isk(ms.reduce((s, m) => s + m.il, 0))}</b></span></div>`;
}

async function leaderboardTab(host, kind, id, month = '') {
  host.innerHTML = '<p class="empty">Loading…</p>';
  let d;
  try { d = await api('leaderboard', {kind, id, month}); } catch (e) { host.innerHTML = `<p class="empty">${esc(e.message)}</p>`; return; }
  let sort = 'kills';
  const MN = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
  const label = m => MN[+m.slice(5) - 1] + ' ' + m.slice(0, 4);
  const cols = [['kills', 'Kills'], ['fb', 'Final blows'], ['solo', 'Solo'], ['isk', 'ISK destroyed'], ['dmg', 'Damage'], ['losses', 'Losses'], ['iskL', 'ISK lost'], ['eff', 'Efficiency']];
  d.rows.forEach(r => r.eff = r.isk + r.iskL ? r.isk / (r.isk + r.iskL) * 100 : 0);
  const draw = () => {
    const rows = [...d.rows].sort((a, b) => b[sort] - a[sort] || b.kills - a.kills);
    const fmt = (k, v) => k === 'isk' || k === 'iskL' ? isk(v) : k === 'eff' ? v.toFixed(1) + '%' : n0(v);
    $('#lbt').innerHTML = `<table class="stack lb"><thead><tr><th>#</th><th>Pilot</th>${cols.map(([k, l]) => `<th class="num"><button type="button" data-sort="${k}" aria-pressed="${k === sort}">${l}</button></th>`).join('')}</tr></thead>
     <tbody>${rows.map((r, i) => `<tr${ME && r.id === ME.id ? ' class="me"' : ''}><td class="num">${i + 1}</td><td><a class="lbn" href="#/character/${r.id}">${im(pic.character(r.id, 64), 28)}${esc(r.name)}</a></td>${cols.map(([k]) => `<td class="num${k === sort ? ' on' : ''}">${fmt(k, r[k])}</td>`).join('')}</tr>`).join('')}</tbody></table>`;
    $$('#lbt [data-sort]').forEach(b => b.onclick = () => { sort = b.dataset.sort; draw(); });
  };
  host.innerHTML = `<div class="pn"><div class="ph">Members · ${label(d.month)}<span class="sp"></span><label class="sub" style="text-transform:none;letter-spacing:0">Month <select id="lbm" class="msel">${d.months.map(m => `<option value="${m}"${m === d.month ? ' selected' : ''}>${label(m)}</option>`).join('')}</select></label></div>
   <div class="sumtot" style="padding:10px 14px"><span>Kills <b>${n0(d.total.kills)}</b></span><span>Pilots on a kill <b>${n0(d.total.pilots)}</b></span></div>
   ${d.rows.length ? '<div class="scroll" id="lbt"></div>' : '<p class="empty">Nobody on a killmail this month.</p>'}
   <p class="sub" style="padding:0 14px 12px;margin:0">Counts pilots by the ${kind === 'corporation' ? 'corporation' : 'alliance'} they were in on each killmail. Tap a column to sort.</p></div>`;
  $('#lbm').onchange = ev => leaderboardTab(host, kind, id, ev.target.value);
  if (d.rows.length) draw();
}

function charactersTab(host, e) {
  host.innerHTML = `<div class="pn"><div class="ph">Characters on this login</div>${e.chars.map(c => `<div class="lrow" style="grid-template-columns:44px minmax(0,1fr) auto">${im(pic.character(c.id, 64), 44)}<div><div class="n"><a href="#/character/${c.id}" style="color:inherit">${esc(c.name)}</a>${c.main ? ' <span class="chip">Main</span>' : ''}</div>
     <div class="s">${esc(c.corp?.name || '')} · ${c.board ? (c.board === 'public' ? 'Public board' : 'Private board') : 'No board'} · ${c.sync ? 'Killmail sync on' + (c.synced ? ', ' + ago(c.synced) : '') : 'No killmail sync'}</div></div>
     <div class="extl">${c.sync ? '' : `<a class="btn" href="login.php?alt=1">Allow sync</a>`}${c.main ? '' : `<button class="btn dng" type="button" data-unlink="${c.id}">Unlink</button>`}</div></div>`).join('')}
   <div class="form"><p style="margin:0">Log in with another character and it joins this account: its kills appear on My board, and its own page gets a private board. Other people never see which characters are linked.</p>
    <div class="extl"><a class="btn pri" href="login.php?alt=1">Add a character</a><a class="btn" href="login.php?alt=1&as=director">Add a director (corp sync)</a></div>
    <p class="sub" style="margin:0">Tip: when EVE asks which character to log in with, pick the one you want to add.</p></div></div>`;
  $$('[data-unlink]', host).forEach(b => b.onclick = async () => { if (!confirm('Unlink this character? Its kills leave My board; its own page keeps its board.')) return; try { await post('alt_unlink', {char: +b.dataset.unlink}); route(); } catch (x) { alert(x.message); } });
}

function boardSettings(host, e) {
  const b = e.board, me = e.kind === 'character';
  host.innerHTML = `<div class="pn"><div class="ph">Board settings</div><form class="form" id="bset">
   <fieldset style="border:0;padding:0;margin:0;display:grid;gap:8px"><legend class="dsp" style="font-size:1rem;margin-bottom:6px">Who can see this board</legend><div class="radio">
    <label><input type="radio" name="vis" value="public" ${b.visibility === 'public' ? 'checked' : ''}><span><b>Public</b><br><span class="hint">Anyone can open it, like zKillboard. Privately synced mails show here too.</span></span></label>
    <label><input type="radio" name="vis" value="members" ${b.visibility === 'members' ? 'checked' : ''}><span><b>${me ? 'Only me' : 'Corp members only'}</b><br><span class="hint">Others still see kills that are public on zKillboard, but not this board's notes, private mails or write-ups.</span></span></label></div></fieldset>
   <label>About this board<span class="hint">A line or two shown under the name.</span><textarea name="blurb" rows="2" maxlength="400">${esc(b.blurb || '')}</textarea></label>
   <label>Discord webhook<span class="hint">Post new kills and losses to a channel. In Discord: channel settings › Integrations › Webhooks › Copy webhook URL.</span><input type="url" name="webhook" value="${esc(b.webhook || '')}" placeholder="https://discord.com/api/webhooks/…"></label>
   <label>Only post kills worth at least (million ISK)<input type="number" name="min" min="0" step="1" value="${Math.round((b.webhook_min || 0) / 1e6)}"></label>
   <label class="ck"><input type="checkbox" name="digest"${b.digest ? ' checked' : ''}> ${me ? 'Post a weekly summary to the same channel every Monday: kills, losses, efficiency, best kill, worst loss' : 'Post a weekly summary to the same channel every Monday: kills, losses, efficiency, best kill, worst loss and top pilots'}</label>
   <div style="display:flex;gap:8px;flex-wrap:wrap"><button class="btn pri" type="submit">Save</button><span class="sub" id="bmsg" role="status"></span></div>
   <hr style="border:0;border-top:1px solid var(--ln);width:100%">
   <div><b>Private killmails</b><p class="sub" style="margin:4px 0 8px">${me ? 'Mails that never reach zKillboard (or arrive there late) can be read straight from ESI. Log in once with the killmail permission and the sync runs every 15 minutes.' : 'A director can log in with corporation killmail access, and every mail the corp has from ESI is pulled in every 15 minutes.'}</p>
    <a class="btn" href="login.php?as=${me ? 'pilot' : 'director'}&next=${encodeURIComponent(HASH())}">${me ? 'Allow killmail sync' : 'Log in as director for corp sync'}</a>
    ${ME && ME.sync ? `<span class="sub" style="margin-left:8px">Sync is on${ME.synced ? ', last run ' + ago(ME.synced) : ''}.</span>` : ''}</div>
   <hr style="border:0;border-top:1px solid var(--ln);width:100%">
   <div><button class="btn dng" type="button" id="bdel">Remove this board</button><p class="sub" style="margin:6px 0 0">Removes the board and its notes. Killmails stay in the database.</p></div>
  </form></div>`;
  $('#bset').onsubmit = async ev => {
    ev.preventDefault(); const f = ev.target;
    try { await post('board_update', {board: b.id, visibility: f.vis.value, blurb: f.blurb.value, webhook: f.webhook.value, webhook_min: (+f.min.value || 0) * 1e6, digest: f.digest.checked}); $('#bmsg').textContent = 'Saved.'; }
    catch (x) { $('#bmsg').textContent = x.message; }
  };
  $('#bdel').onclick = async () => { if (!confirm('Remove this board and all of its notes? Killmails stay stored.')) return; try { await post('board_delete', {board: b.id}); await loadMe(); route(); } catch (x) { alert(x.message); } };
}

/* ---------- battles ---------- */
async function battleList(host, q, pov) {
  host.innerHTML = '<p class="empty">Looking for fights…</p>';
  try {
    const {battles} = await api('battles', q);
    host.innerHTML = `<div class="pn"><div class="ph">${q.kind ? 'Fights, last 90 days' : 'Recent fights · 3 or more kills · last 14 days'}</div>${battles.length ? battles.map(b => `<a class="bcard" href="#/battle/${b.key}${pov ? '?pov=' + pov : ''}"><div><div class="sub">${tEVE(b.start).slice(0, 10)} · ${hm(b.start)}–${hm(b.end)} ${TZ()}</div><h2><span class="sec" style="color:${secC(b.sys.sec)}">${secT(b.sys.sec)}</span> ${esc(b.sys.name)}</h2><div class="sub">${esc(b.sys.region)} · ${b.count} destroyed · ${b.pilots} pilots</div></div>
      <div style="text-align:right"><b class="dsp num" style="font-size:1.625rem;color:var(--gold)">${isk(b.isk)}</b><div class="sub">ISK destroyed</div></div>
      <div class="strip">${b.ships.map(s => `<span>${im(pic.icon(s, 64), 40)}</span>`).join('')}</div></a>`).join('') : '<p class="empty">No fights found. Kills in the same system less than 15 minutes apart count as one fight.</p>'}</div>`;
  } catch (e) { host.innerHTML = `<p class="empty">${esc(e.message)}</p>`; }
}
async function viewBattles(q = new URLSearchParams()) {
  main().innerHTML = `<div class="wrap"><div class="khead"><div><h1>Battle reports</h1><div class="sub">Kills in the same system less than 15 minutes apart are grouped into one fight. Sides are worked out from who shot whom; on any report you can move a group to the other side.</div></div></div>${battleTabs('b')}
   <details class="pn bld"${q.get('sys') ? ' open' : ''}><summary class="ph">Build a battle report<span class="sp"></span><span class="sub" style="text-transform:none;letter-spacing:0">for fights across several systems or a longer window</span></summary>
    <form class="form" id="bf" style="max-width:none"><div><span class="fl">Systems <span class="sub">(up to 10)</span></span><div id="bsys"></div></div>
     <div class="f3"><label>Date (EVE)<input type="date" name="d" required></label><label>From (EVE time)<input type="time" name="f" required></label><label>To (EVE time)<input type="time" name="t" required></label></div>
     <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap"><button class="btn pri" type="submit">Build report</button><span class="sub" id="bmsg" role="status">At most 48 hours. A "to" time earlier than "from" runs into the next day.</span></div></form></details>
   <div id="bl"></div></div>`;
  const pre = (q.get('sys') || '').split(',').filter(Boolean).map(Number);
  const from = +q.get('from') || Math.floor(Date.now() / 1000) - 3600, to = +q.get('to') || Math.floor(Date.now() / 1000);
  const f = $('#bf'); f.d.value = tUTC(from).slice(0, 10); f.f.value = hmU(from); f.t.value = hmU(to);
  // systems passed in from a report: look their names up
  const items = (await Promise.all(pre.map(id => api('where', {what: 'system', id}).then(r => ({kind: 'system', id, name: r.head.name})).catch(() => null)))).filter(Boolean);
  const sp = picker($('#bsys'), {cats: ['system'], items, max: 10, placeholder: 'Add a system'});
  f.onsubmit = e => { e.preventDefault(); const sys = sp.get().map(s => s.id); if (!sys.length) { $('#bmsg').textContent = 'Add at least one system.'; return; }
    const a = Date.parse(f.d.value + 'T' + f.f.value + ':00Z') / 1000; let b2 = Date.parse(f.d.value + 'T' + f.t.value + ':00Z') / 1000; if (b2 <= a) b2 += 86400;
    goTo(`#/battle/custom?sys=${sys.join(',')}&from=${a}&to=${b2}`); };
  battleList($('#bl'), {});
}
const CLC = {frig: ['Frigates', '#7fd1c0'], dessie: ['Destroyers', '#5fb4d6'], cruiser: ['Cruisers', '#4f97d6'], bc: ['Battlecruisers', '#8f7ad6'], bs: ['Battleships', '#a98bd6'], cap: ['Capitals', '#d6a446'], super: ['Supercarriers', '#e09a3e'], titan: ['Titans', '#ff8a4c'], freighter: ['Freighters', '#8fb86a'], indy: ['Industrials', '#6f9a5a'], pod: ['Capsules', '#56636e'], struct: ['Structures', '#d07a5a'], other: ['Other', '#36434f']};
function compBar(comp) {
  const tot = Object.values(comp).reduce((a, b) => a + b, 0) || 1;
  const e = Object.entries(comp);
  return `<div class="comp"><div class="compb">${e.map(([k, n]) => `<i style="width:${n / tot * 100}%;background:${(CLC[k] || CLC.other)[1]}" title="${(CLC[k] || CLC.other)[0]}: ${n}"></i>`).join('')}</div>
   <div class="compl">${e.map(([k, n]) => `<span><i style="background:${(CLC[k] || CLC.other)[1]}"></i>${(CLC[k] || CLC.other)[0]} <b class="num">${n}</b></span>`).join('')}</div></div>`;
}
/* a battle report laid out the way fleet commanders read them: the two sides next to each other, every pilot in a row
   with their ship, damage and what they lost, and tabs for ship types, the timeline, damage and fleet makeup */
const BR_TABS = [['involved', 'Involved'], ['summary', 'Ship types'], ['timeline', 'Timeline'], ['damage', 'Damage'], ['comp', 'Composition']];
async function viewBattle(key, q) {
  main().innerHTML = '<div class="skel" role="status">Building the battle report…</div>';
  const pov = (q.get('pov') || '').split(':');
  const swap = (q.get('swap') || '').split(',').filter(Boolean);
  const tab = BR_TABS.some(t => t[0] === q.get('tab')) ? q.get('tab') : 'involved';
  const b = await api('battle', {key, pov: pov[0] || '', povid: pov[1] || '', swap: swap.join(','), w: q.get('w') || '', sys: q.get('sys') || '', from: q.get('from') || '', to: q.get('to') || ''});
  const sysName = b.systems ? b.systems.map(s => esc(s.name)).join(', ') : esc(b.sys.name);
  const A = b.teams.A, B = b.teams.B, tot = A.isk + B.isk || 1;
  const pilots = A.pilots.length + B.pilots.length, mins = Math.max(1, Math.round((b.end - b.start) / 60));
  const dur = mins >= 120 ? `${(mins / 60).toFixed(1).replace(/\.0$/, '')} hours` : `${mins} minutes`;
  const eff = (t, o) => o.isk + t.isk ? o.isk / (o.isk + t.isk) * 100 : 0;
  const link = (ps) => { const p = new URLSearchParams(q); Object.entries(ps).forEach(([k, v]) => v === '' || v == null ? p.delete(k) : p.set(k, v)); return `#/battle/${key}${[...p].length ? '?' + p : ''}`; };
  const logo = (e, kind) => e ? `<a href="#/${kind}/${e.id}" class="brl" title="${esc(e.name)}">${im(pic[kind](e.id, 64), 26, e.name)}</a>` : '<span class="brl"></span>';
  const team = (t, o, s) => `<section class="pn brt b${s}" aria-label="Side ${s}"><div class="brth"><h2>Side ${s}</h2><span class="sub">${n0(t.pilots.length)} pilots</span></div>
    <div class="brts"><div><span>ISK lost</span><b class="num">${isk(t.isk)}</b></div><div><span>Efficiency</span><b class="num">${eff(t, o).toFixed(1)}%</b></div>
     <div><span>Ships lost</span><b class="num">${n0(t.lost.length)}</b></div><div><span>Damage dealt</span><b class="num">${n0(t.dmg)}</b></div></div>
    <div class="brg">${t.groups.map(g => `<div class="brgr">${g.cat && pic[g.cat] ? im(pic[g.cat](g.id, 64), 24) : '<span style="width:24px"></span>'}<span class="num sub">${g.n}</span><span class="brgn">${g.cat ? `<a href="#/${g.cat}/${g.id}">${esc(g.name)}</a>` : esc(g.name)}${g.cat === 'corporation' ? ' <span class="sub">corp</span>' : ''}</span>
      <button type="button" class="btn brmv" data-swap="${g.id}" title="Move ${esc(g.name)} to the other side" aria-label="Move ${esc(g.name)} to the other side"><span aria-hidden="true">${s === 'A' ? '→' : '←'}</span></button></div>`).join('')}</div></section>`;
  // one pilot: ship, name, what they did, what they lost
  const prow = (p, t, byDmg) => { const lost = p.losses.length, L = p.losses[0];
    const share = t.dmg ? p.dmg / t.dmg * 100 : 0;
    return `<div class="bp${lost ? ' lost' : ''}"${byDmg ? ` style="--w:${share.toFixed(1)}%"` : ''}>
     ${L ? `<a href="#/kill/${L.kill}" title="${esc(L.name)} lost: open the killmail">${shipImg(p.ship?.id, 40)}</a>` : shipImg(p.ship?.id, 40)}
     <div class="bpn"><a href="#/character/${p.id}" translate="no">${esc(p.name)}</a><span class="sub">${esc(p.ship?.name || '')}${p.ships.length ? ` <span class="bpx">${p.ships.map(x => im(pic.icon(x.id, 32), 18, x.name)).join('')}</span>` : ''}${p.pod ? ` <a class="bpod" href="#/kill/${p.pod.kill}">pod</a>` : ''}</span></div>
     <div class="bpv">${L ? `<span><span class="sub">${n0(L.tanked)} tanked</span> <span class="bpl num">${isk(p.losses.reduce((a, l) => a + l.value, 0) + (p.pod ? p.pod.value : 0))}</span></span>` : p.pod ? `<span class="bpl num">${isk(p.pod.value)}</span>` : ''}
      <span class="sub num">${p.dmg ? `${n0(p.dmg)} (${share.toFixed(1)}%)` : ''} <span title="Killmails they're on">[${p.mails}]</span></span></div>
     ${logo(p.corp, 'corporation')}${logo(p.ally, 'alliance')}</div>`; };
  const cols = (f) => `<div class="brc">${['A', 'B'].map(s => `<div class="brcol b${s}">${f(b.teams[s], s)}</div>`).join('')}</div>`;
  const pane = {
    involved: () => cols(t => t.pilots.length ? t.pilots.map(p => prow(p, t)).join('') : '<p class="empty">No pilots.</p>'),
    damage: () => cols(t => t.pilots.length ? [...t.pilots].sort((x, y) => y.dmg - x.dmg || y.mails - x.mails).map(p => prow(p, t, true)).join('') : '<p class="empty">No pilots.</p>'),
    summary: () => cols(t => { const mx = Math.max(1, ...t.types.map(y => y.isk));
      return `<div class="bty bth"><span></span><span>Ship type</span><span>Involved</span><span>Lost</span><span>ISK lost</span></div>${t.types.map(y => `<a class="bty${y.lost ? ' lost' : ''}" href="#/ship/${y.id}">${shipImg(y.id, 32)}<span class="n">${esc(y.name)}<span class="sub">${esc(y.group)}</span></span><span class="num">${y.n}</span><span class="num">${y.lost || ''}</span><span class="num bti">${y.isk ? `${isk(y.isk)}<i style="width:${(y.isk / mx * 100).toFixed(1)}%"></i>` : ''}</span></a>`).join('')}`; }),
    timeline: () => `<div class="btl">${b.timeline.map(k => { const card = `<a class="btk" href="#/kill/${k.id}">${shipImg(k.ship.id, 36)}<span class="n"><b translate="no">${esc(k.v.char?.name || k.v.corp?.name || '')}</b><span class="sub">${esc(k.ship.name)} · <span>${n0(k.tanked)} tanked</span></span></span><span class="num v">${isk(k.value)}</span></a>`;
      return `<div class="btr">${k.side === 'A' ? card : '<span></span>'}<span class="btt num">${hm(k.t)}${b.systems && b.systems.length > 1 ? `<span class="sub" translate="no">${esc(k.sys?.name || '')}</span>` : ''}</span>${k.side === 'B' ? card : '<span></span>'}</div>`; }).join('') || '<p class="empty">No losses.</p>'}</div>`,
    comp: () => { const keys = [...new Set([...Object.keys(A.comp), ...Object.keys(B.comp)])].sort((x, y) => ((B.comp[y] || 0) + (A.comp[y] || 0)) - ((B.comp[x] || 0) + (A.comp[x] || 0)));
      const mx = Math.max(1, ...keys.map(k => Math.max(A.comp[k] || 0, B.comp[k] || 0)));
      return `<div class="brc"><div class="brcol bA">${compBar(A.comp)}</div><div class="brcol bB">${compBar(B.comp)}</div></div>
       <div class="bfly" role="table" aria-label="Ships by hull class, side A against side B">${keys.map(k => `<div class="bfr" role="row"><span class="bfa" role="cell"><b class="num">${A.comp[k] || ''}</b><i style="width:${((A.comp[k] || 0) / mx * 100).toFixed(1)}%"></i></span><span class="bfk" role="rowheader">${(CLC[k] || CLC.other)[0]}</span><span class="bfb" role="cell"><i style="width:${((B.comp[k] || 0) / mx * 100).toFixed(1)}%"></i><b class="num">${B.comp[k] || ''}</b></span></div>`).join('')}</div>`; },
  };
  const wins = b.windows || [];
  main().innerHTML = `<div class="wrap br"><div class="brhead"><div><div class="sub"><a href="#/battles">Battles</a> › ${sysName}</div><h1>Battle in ${sysName}</h1>
    <div class="sub" style="margin-top:6px">${b.systems ? b.systems.map(secH).join(' · ') : `${secH(b.sys)}, ${esc(b.sys.region)}`} · ${tEVE(b.start).slice(0, 10)} ${hm(b.start)}–${hm(b.end)} ${TZ()} · <span>${dur}</span> · <span>ended ${ago(b.end)}</span></div></div>
    <div class="brk"><div><b class="num" style="color:var(--gold)">${isk(b.isk)}</b><span>ISK destroyed</span></div><div><b class="num">${n0(pilots)}</b><span>Pilots</span></div><div><b class="num">${n0(b.count)}</b><span>Killmails</span></div></div></div>
   <div class="brtools"><button class="btn" id="b-brlink" type="button">Copy link</button><button class="btn" id="b-edit" type="button" aria-expanded="false" aria-controls="bred">Adjust systems and times</button>${swap.length ? '<button class="btn" id="b-reset" type="button">Reset sides</button>' : ''}</div>
   <form class="pn bred" id="bred" hidden><div class="ph">Systems and times <span class="sub" style="text-transform:none;letter-spacing:0">EVE time</span></div><div class="bpad"><div id="bwins"></div>
    <div class="row"><button class="btn" type="button" id="b-add">Add a system</button><button class="btn pri" type="submit">Update report</button><span class="msg" role="status"></span></div>
    <p class="hint">Each system has its own window, up to 48 hours, so a fight that moves from one system to the next is one report.</p></div></form>
   <div class="brsplit"><div class="sub"><span style="color:var(--bA)">Side A lost ${isk(A.isk)}</span><span style="color:var(--bB)">Side B lost ${isk(B.isk)}</span></div><div class="split"><i style="width:${A.isk / tot * 100}%;background:var(--bA)"></i><i style="width:${B.isk / tot * 100}%;background:var(--bB)"></i></div></div>
   <div class="brc brcards">${team(A, B, 'A')}${team(B, A, 'B')}</div>
   <div class="tabs brtabs" role="tablist" aria-label="Battle report">${BR_TABS.map(([k, l]) => `<a role="tab" class="tabl" href="${link({tab: k === 'involved' ? '' : k})}" aria-selected="${k === tab}">${l}</a>`).join('')}</div>
   <div class="brpane" role="tabpanel">${pane[tab]()}</div>
   <p class="sub" style="margin:14px 0 0">Built from killmails stored on ${esc(SITE)}, so it covers fights involving its boards rather than every loss in the system.</p></div>`;
  $('#b-brlink').onclick = async ev => { const url = shareUrl('battle', HASH()); passLink(url, ev.target); };
  const setSwap = list => { goTo(link({swap: list.join(',')})); };
  $$('[data-swap]').forEach(x => x.onclick = () => { const g = x.dataset.swap; setSwap(swap.includes(g) ? swap.filter(s => s !== g) : [...swap, g]); });
  if ($('#b-reset')) $('#b-reset').onclick = () => setSwap([]);
  // the systems and times editor: one row per system, each with its own window
  const f = $('#bred'), rows = [];
  const toInp = t => tUTC(t).replace(' ', 'T'), fromInp = v => Math.floor(Date.parse(v + ':00Z') / 1000);
  const addRow = (w) => { const el = document.createElement('div'); el.className = 'bwin';
    el.innerHTML = `<div class="bws"></div><label>From<input type="datetime-local" name="from" value="${toInp(w.from)}" required></label><label>To<input type="datetime-local" name="to" value="${toInp(w.to)}" required></label><button type="button" class="btn brm" aria-label="Remove this system">×</button>`;
    $('#bwins').append(el);
    const sy = (b.systems || [b.sys]).find(x => x.id === w.sys);
    const r = {el, pk: picker($('.bws', el), {cats: ['system'], items: sy ? [{kind: 'system', id: sy.id, name: sy.name}] : [], max: 1, placeholder: 'Add a system'})};
    rows.push(r); $('.brm', el).onclick = () => { if (rows.length < 2) return; rows.splice(rows.indexOf(r), 1); el.remove(); }; };
  (wins.length ? wins : [{sys: b.sys.id, from: b.start - 600, to: b.end + 600}]).forEach(addRow);
  $('#b-add').onclick = () => { if (rows.length >= 10) return; const last = rows[rows.length - 1]; addRow({sys: 0, from: fromInp($('[name=from]', last.el).value), to: fromInp($('[name=to]', last.el).value)}); };
  $('#b-edit').onclick = e => { f.hidden = !f.hidden; e.currentTarget.setAttribute('aria-expanded', !f.hidden); };
  f.onsubmit = e => { e.preventDefault(); const m = $('.msg', f);
    const w = rows.map(r => { const s = r.pk.get()[0], a = fromInp($('[name=from]', r.el).value), z = fromInp($('[name=to]', r.el).value); return s && a && z > a ? `${s.id}:${a}:${z}` : null; });
    if (w.some(x => !x)) { m.textContent = 'Every row needs a system, and a "to" time after its "from" time.'; return; }
    goTo(`#/battle/custom?w=${w.join(',')}`); };
}

/* ---------- kill page: fitting wheel laid out like the client's fitting window ---------- */
// a pod's wheel holds its implants: attribute enhancers (slots 1-5) along the top, hardwirings (slots 6-10) along the bottom
const GRP = {hi: {c: -90, col: '#5fb4d6'}, mid: {c: 0, col: '#d6a446'}, lo: {c: 90, col: '#8fb86a'}, rig: {c: 150, col: '#a98bd6'}, sub: {c: -165, col: '#d07a5a'}, drone: {c: 180, col: '#7fd1c0'},
  imp: {c: -90, col: '#d6a446'}, hw: {c: 90, col: '#5fb4d6'}};
const GK = ['hi', 'mid', 'lo', 'rig', 'sub', 'drone', 'imp', 'hw'];
const SLOT_C = {hi: '#5fb4d6', mid: '#d6a446', lo: '#8fb86a', rig: '#a98bd6', sub: '#c8d0d7', imp: '#d6a446', hw: '#5fb4d6'};
const SL = {hi: 'High slot', mid: 'Mid slot', lo: 'Low slot', rig: 'Rig slot', sub: 'Subsystem', drone: 'Drone bay', fighter: 'Fighter bay', cargo: 'Cargo', implant: 'Implant', imp: 'Implant slot', hw: 'Hardwiring slot', hold: 'Other hold', other: 'Other'};
const SLG = {hi: 'High slots', mid: 'Mid slots', lo: 'Low slots', rig: 'Rig slots', sub: 'Subsystems', drone: 'Drone bay', fighter: 'Fighter bay', cargo: 'Cargo', implant: 'Implants', imp: 'Implants, slots 1–5', hw: 'Hardwirings, slots 6–10', hold: 'Other holds', other: 'Other'};
const isPod = k => k.ship.id === 670 || k.ship.id === 33328 || k.ship.group === 'Capsule';
const SP = 12.6, RR = 45;
const pt = (a, r) => [50 + r * Math.cos(a * Math.PI / 180), 50 + r * Math.sin(a * Math.PI / 180)];
const arc = (r, a0, a1) => { const [x0, y0] = pt(a0, r), [x1, y1] = pt(a1, r); return `M${x0.toFixed(2)} ${y0.toFixed(2)}A${r} ${r} 0 ${a1 - a0 > 180 ? 1 : 0} 1 ${x1.toFixed(2)} ${y1.toFixed(2)}`; };
const isWeapon = m => /Weapon|Launcher|Projector|Disintegrator/.test(m.group) && !/Probe|Sphere|Survey|Defender|Interdiction/.test(m.group);
const isLauncher = m => /Launcher/.test(m.group);
let cur = null, sel = -1, slots = [], mode = '3', forcedR = false, glInit = false, glOK = true;
const sv = () => window.SV && window.SV.ok ? window.SV : null;

function buildFit(k) {
  const mods = [], charges = [];
  const pod = isPod(k);
  k.items.forEach((it, i) => { it.i = i; it.st = it.qd > 0 ? 'o' : 'x'; it.q = it.qd + it.qx;
    // on a pod, implants with a known slot go on the wheel: 1-5 on the top arc, 6-10 on the bottom
    if (pod && it.slot === 'implant' && it.ix != null) { it.slot = it.ix < 5 ? 'imp' : 'hw'; it.ix = it.ix % 5; }
    (it.charge && GK.includes(it.slot) && it.slot !== 'drone' ? charges : mods).push(it); });
  charges.forEach(c => { const m = mods.find(m => m.flag === c.flag && !m.charge && GK.includes(m.slot)); if (m) m.c = c; else mods.push(c); });
  const fit = mods.filter(m => ['hi', 'mid', 'lo', 'rig', 'sub', 'imp', 'hw'].includes(m.slot));
  const drones = mods.filter(m => m.slot === 'drone');
  drones.forEach((d, j) => d.dix = j);
  // a pod has no fitting slots, only its ten implant slots
  const lay = pod ? {imp: 5, hw: 5} : {...k.layout, drone: Math.min(5, drones.length)};
  return {fit, drones, lay};
}
function layout(k) {
  const out = []; let mount = 0;
  GK.forEach(g => {
    const n = k.lay[g]; if (!n) return;
    for (let j = 0; j < n; j++) {
      const a = GRP[g].c + (j - (n - 1) / 2) * SP;
      const m = g === 'drone' ? k.drones[j] : k.fit.find(x => x.slot === g && x.ix === j);
      const o = {g, a, m: m || null, mount: null};
      // a turret gets a mount: the 3D view shows it where CCP's hull data puts that slot's gun. Launchers have no mount on the model
      if (m && g === 'hi' && isWeapon(m) && !isLauncher(m)) { o.mount = mount++; o.hpSlot = j + 1; }
      if (m && /Propulsion/.test(m.group)) o.mount = 'engine';
      out.push(o);
    }
  });
  return out;
}
function ringSVG(k) {
  let s = `<defs><radialGradient id="rg" cx="50%" cy="50%" r="50%"><stop offset="78%" stop-color="#0a0f14" stop-opacity="0"/><stop offset="80%" stop-color="#070b0f" stop-opacity=".92"/><stop offset="99%" stop-color="#0b1117"/><stop offset="100%" stop-color="#1b2530"/></radialGradient></defs>
  <circle cx="50" cy="50" r="50" fill="url(#rg)"/><circle cx="50" cy="50" r="49.7" fill="none" stroke="#3a4855" stroke-width=".35"/><circle cx="50" cy="50" r="40" fill="none" stroke="#2a3540" stroke-width=".3"/>`;
  for (let i = 0; i < 180; i++) { const a = i * 2, [x0, y0] = pt(a, 40), [x1, y1] = pt(a, i % 5 ? 40.6 : 41.3); s += `<line x1="${x0.toFixed(2)}" y1="${y0.toFixed(2)}" x2="${x1.toFixed(2)}" y2="${y1.toFixed(2)}" stroke="#a6dcf0" stroke-opacity="${i % 5 ? .12 : .32}" stroke-width=".22"/>`; }
  GK.forEach(g => {
    const n = k.lay[g]; if (!n) return;
    const a0 = GRP[g].c - (n - 1) / 2 * SP - SP / 2, a1 = GRP[g].c + (n - 1) / 2 * SP + SP / 2;
    s += `<path d="${arc(RR, a0, a1)}" fill="none" stroke="#0d141b" stroke-width="10.8"/><path d="${arc(RR, a0, a1)}" fill="none" stroke="${GRP[g].col}" stroke-opacity=".10" stroke-width="10.8"/>
    <path d="${arc(49.75, a0 + .6, a1 - .6)}" fill="none" stroke="${GRP[g].col}" stroke-opacity=".9" stroke-width=".7"/><path d="${arc(39.9, a0 + .6, a1 - .6)}" fill="none" stroke="${GRP[g].col}" stroke-opacity=".45" stroke-width=".35"/>`;
    [a0, a1].forEach(a => { const [x0, y0] = pt(a, 39.6), [x1, y1] = pt(a, 50); s += `<line x1="${x0.toFixed(2)}" y1="${y0.toFixed(2)}" x2="${x1.toFixed(2)}" y2="${y1.toFixed(2)}" stroke="${GRP[g].col}" stroke-opacity=".5" stroke-width=".3"/>`; });
  });
  return s;
}
const iconOf = (m, s = 64) => im(pic.icon(m.id, s), s, '', 'mi');
/* what kind of module it is (meta group from ESI): a small tag on the fitting wheel and in the item list. Tech I gets none */
const META = {2: ['T2', 'Tech II'], 53: ['T2', 'Tech II'], 3: ['S', 'Storyline'], 4: ['F', 'Faction'], 52: ['F', 'Faction'], 5: ['O', 'Officer'],
  6: ['D', 'Deadspace'], 14: ['T3', 'Tech III'], 15: ['A', 'Abyssal']};
function minfoHTML(o) {
  if (!o) return `<div class="ic">${cur ? im(pic.icon(cur.ship.id, 64), 44, '', 'mi') : ''}</div><b>Tap a slot to inspect it</b><span class="sub">Drag to rotate the ship, pinch or scroll to zoom. Turret slots fly the camera to the turret's mount.</span>`;
  if (!o.m) return `<div class="ic" style="color:var(--dim)"></div><b>Empty ${SL[o.g].toLowerCase()}</b><span class="sub">Nothing fitted.</span>`;
  const m = o.m;
  return `<div class="ic" style="overflow:hidden">${iconOf(m)}</div><b>${m.q > 1 ? m.q + ' × ' : ''}<a href="#/item/${m.id}" title="How often this is lost, and where">${esc(m.name)}</a></b><span class="sub">${SL[o.g]} · ${META[m.meta] ? `<span class="mtn mt${m.meta}">${META[m.meta][1]}</span> · ` : ''}${esc(m.group)} · <span style="color:${m.st === 'x' ? 'var(--losst)' : 'var(--killt)'}">${m.st === 'x' ? 'Destroyed' : 'Dropped'}</span> · ${isk(m.price * m.q)} ISK${m.c ? ' · loaded with ' + esc(m.c.name) : ''}${mountText(o)}</span>`;
}
function select(i) {
  sel = i; const o = slots[i];
  $$('#socks .sk').forEach((b, j) => b.classList.toggle('on', j === i));
  $$('#items .it[data-i]').forEach(b => b.classList.toggle('on', !!(o && o.m && +b.dataset.i === o.m.i)));
  $('#minfo').innerHTML = minfoHTML(o);
  if (mode === '3') { const S = sv(); if (S) { S.focus(o && typeof o.mount === 'number' ? o.mount : null); syncAuto(); } }
}
function factsHTML(k) {
  const g = (b, s) => `<div><b class="num">${b}</b><span>${s}</span></div>`;
  const tot = k.attackers.reduce((s, a) => s + a.dmg, 0) || 1, npc = k.attackers.filter(a => !a.char).reduce((s, a) => s + a.dmg, 0);
  const top = [...k.attackers].sort((a, b) => b.dmg - a.dmg)[0];
  const used = ['hi', 'mid', 'lo', 'rig', 'sub'].filter(x => k.lay[x]).map(x => `<span>${SLG[x]} ${k.fit.filter(m => m.slot === x).length}/${k.lay[x]}</span>`).join(" · ");
  const L = k.fit.filter(m => m.slot === 'hi' && isWeapon(m) && isLauncher(m)).length, T = k.fit.filter(m => m.slot === 'hi' && isWeapon(m) && !isLauncher(m)).length;
  return `<h3>Killmail</h3><div class="grid2">${g(n0(k.victim.damage), 'Damage taken') + g(k.attackers.length, 'Pilots involved') + g(esc(top?.char?.name || top?.ship?.name || '—'), `Top damage · ${top ? (top.dmg / tot * 100).toFixed(1) : 0}%`) + g((npc / tot * 100).toFixed(1) + '%', 'Damage from NPCs') + g(k.points || '—', 'zKillboard points') + g(esc(k.near || '—'), 'Nearest celestial')}</div>
  <h3>Value</h3>${k.breakdown ? valBar(k) : ''}<div class="grid2">${g(isk(k.value.hull), 'Hull (market average)') + g(isk(k.value.fitted), 'Fitted value')}<div><b class="num" style="color:var(--killt)">${isk(k.value.dropped)}</b><span>Dropped</span></div><div><b class="num" style="color:var(--losst)">${isk(k.value.destroyed)}</b><span>Destroyed</span></div></div>
  <h3>${isPod(k) ? 'Implants' : 'Fit'}</h3>${isPod(k) ? `<div class="grid2">${g(k.fit.filter(m => m.slot === 'imp').length + ' / 5', SLG.imp) + g(k.fit.filter(m => m.slot === 'hw').length + ' / 5', SLG.hw)}</div>` : `<div class="grid2">${g(T + (k.hull.turrets != null ? ' / ' + k.hull.turrets : ''), 'Turrets fitted / hardpoints') + g(L + (k.hull.launchers != null ? ' / ' + k.hull.launchers : ''), 'Launchers fitted / hardpoints')}<div style="grid-column:1/-1"><span>${used || 'No fitted modules on this mail.'}</span></div></div>`}
  ${hullHTML(k)}`;
}
/** The victim's other recent losses and the final blow pilot's other recent kills. */
function prevHTML(k) {
  const p = k.prev; if (!p || (!p.victim.length && !p.fb.length)) return '';
  const fbp = k.attackers.find(a => a.fb)?.char, vc = k.victim.char;
  const row = (r, lost) => `<a class="pvr" href="#/kill/${r.id}">${im(pic.icon(r.ship.id, 32), 28)}<span class="nm">${esc(r.ship.name)} <span class="sub">${lost ? (r.sys ? `<span style="color:${secC(r.sys.sec)}">${secT(r.sys.sec)}</span> ${esc(r.sys.name)}` : '') : esc(r.v.char?.name || r.v.corp?.name || '')}</span></span><span class="sub">${ago(r.t)}</span><b class="num t${tierOf(r.value)}">${isk(r.value)}</b></a>`;
  return `<div class="pn" style="margin-top:14px"><div class="ph">Previously</div><div class="prevg">
   ${p.victim.length && vc ? `<div><div class="pvh">${esc(vc.name)} also lost</div>${p.victim.map(r => row(r, true)).join('')}</div>` : ''}
   ${p.fb.length && fbp ? `<div><div class="pvh">${esc(fbp.name)} also killed</div>${p.fb.map(r => row(r, false)).join('')}</div>` : ''}</div></div>`;
}
/** Who was on the mail, grouped by alliance (or corp), and the hulls they brought. */
function invSummary(k) {
  const g = new Map(), sh = new Map();
  k.attackers.forEach(a => { const o = a.ally || a.corp || a.faction; if (o) { const key = (a.ally ? 'alliance' : a.corp ? 'corporation' : 'faction') + ':' + o.id; const v = g.get(key) || {o, kind: key.split(':')[0], n: 0, dmg: 0}; v.n++; v.dmg += a.dmg; g.set(key, v); }
    if (a.ship) { const v = sh.get(a.ship.id) || {s: a.ship, n: 0}; v.n++; sh.set(a.ship.id, v); } });
  const tot = k.attackers.reduce((s, a) => s + a.dmg, 0) || 1;
  const G = [...g.values()].sort((a, b) => b.n - a.n || b.dmg - a.dmg).slice(0, 6), S = [...sh.values()].sort((a, b) => b.n - a.n).slice(0, 10);
  return `<div class="invs">${G.map(x => `<a class="invg" href="${x.kind === 'faction' ? '#' : `#/${x.kind}/${x.o.id}`}" title="${esc(x.o.name)}: ${x.n} pilots, ${(x.dmg / tot * 100).toFixed(1)}% of damage">${x.kind !== 'faction' ? im(pic[x.kind](x.o.id, 64), 28) : '<span></span>'}<span class="nm">${esc(x.o.name)}</span><b class="num">${x.n}</b><i style="width:${(x.dmg / tot * 100).toFixed(1)}%"></i></a>`).join('')}${g.size > 6 ? `<span class="sub">+${g.size - 6} more groups</span>` : ''}</div>
   <div class="invsh">${S.map(x => `<span title="${esc(x.s.name)} ×${x.n}">${im(pic.icon(x.s.id, 32), 28, x.s.name)}<b>${x.n}</b></span>`).join('')}</div>`;
}
function valBar(k) {
  const b = k.breakdown, tot = b.hull + b.modules + b.other || 1;
  const seg = (v, c, l) => v > 0 ? `<i style="width:${v / tot * 100}%;background:${c}" title="${l}: ${isk(v)} ISK"></i>` : '';
  return `<div class="vbar">${seg(b.hull, '#4f97d6', 'Hull')}${seg(b.modules, '#d6a446', 'Modules')}${seg(b.other, '#7e8a95', 'Cargo, drones and other')}</div>
   <div class="vleg"><span><i style="background:#4f97d6"></i>Hull ${isk(b.hull)}</span><span><i style="background:#d6a446"></i>Modules ${isk(b.modules)}</span><span><i style="background:#7e8a95"></i>Cargo and other ${isk(b.other)}</span><span>${b.dropPct}% dropped</span></div>`;
}
/** DNA fitting string: ship, subsystems, highs, mids, lows, rigs, drones, charges, then '::'. */
function dna(k) {
  const cnt = list => { const m = new Map(); list.forEach(x => m.set(x.id, (m.get(x.id) || 0) + (x.q || 1))); return [...m].map(([id, q]) => `${id};${q}`); };
  const by = g => k.fit.filter(m => m.slot === g);
  const charges = k.fit.filter(m => m.c).map(m => m.c);
  return [k.ship.id, ...cnt(by('sub')), ...cnt(by('hi')), ...cnt(by('mid')), ...cnt(by('lo')), ...cnt(by('rig')), ...cnt(k.drones), ...cnt(charges)].join(':') + '::';
}
/** Hull stats: CCP's base values from the server, or (once picked) the fitted values worked out in the browser. */
let hullMode = (() => { try { return localStorage.getItem('wl.hull') === 'fit' ? 'fit' : 'base'; } catch (e) { return 'base'; } })();
const FITSTATS = new URL(document.currentScript?.dataset.fitstats || 'assets/fitstats.js', document.baseURI).href;
let fitP = null;
function hullHTML(k) {
  const h = k.hull; if (!h || !Object.keys(h).length) return '';
  const tg = (m, l) => `<button class="btn" type="button" data-hm="${m}" aria-pressed="${hullMode === m}">${l}</button>`;
  return `<h3 class="hullh">Hull<span class="hmode" role="group" aria-label="Hull values">${tg('base', 'Base values')}${tg('fit', 'With fit')}</span></h3><div id="hullv">${hullBody(k, null)}</div>`;
}
function hullBody(k, f) {
  const h = f || k.hull, r = (f ? f.resists : k.resists) || {};
  const g = (b, s) => `<div><b class="num">${b}</b><span>${s}</span></div>`;
  const RC = ['#4f97d6', '#d4534d', '#b4bec6', '#e09a3e'];
  const note = f ? `<span>With everything fitted, flown with every skill at V.</span>${f.propOff ? ' <span>Propulsion modules off.</span>' : ''}` : 'Base values, before modules and skills.';
  const res = Object.keys(r).length ? `<div class="resg"><span></span><span class="hd">EM</span><span class="hd">Thermal</span><span class="hd">Kinetic</span><span class="hd">Explosive</span></div>` + ['shield', 'armor', 'structure'].filter(l => r[l]).map(l => `<div class="resg"><span>${l[0].toUpperCase() + l.slice(1)} ${h[l] != null ? `<span class="sub num">${n0(Math.round(h[l]))}</span>` : ''}</span>${r[l].map((v, i) => `<div class="c"><i style="width:${Math.max(0, Math.min(100, v))}%;background:${RC[i]}"></i><span>${v.toFixed(0)}%</span></div>`).join('')}</div>`).join('') : '';
  const sp = [];
  if (f) {
    if (f.ehp != null) sp.push(g(n0(Math.round(f.ehp)), 'Effective HP · even damage'));
    if (f.dps) sp.push(g(n0(Math.round(f.dps)), `DPS${f.alpha ? ' · volley ' + n0(Math.round(f.alpha)) : ''}`));
  }
  const capS = !f ? 'Capacitor' : f.capStable > 0 ? `Capacitor · stable at ${f.capStable.toFixed(0)}%` : f.capLasts >= 0 ? `Capacitor · lasts ${f.capLasts >= 60 ? Math.floor(f.capLasts / 60) + 'm ' : ''}${Math.round(f.capLasts % 60)}s` : 'Capacitor';
  if (h.cap != null) sp.push(g(n0(Math.round(h.cap)) + ' GJ', capS));
  if (h.speed != null) sp.push(g(n0(Math.round(h.speed)) + ' m/s', `Max velocity${f && f.align != null ? ' · aligns in ' + f.align.toFixed(1) + 's' : ''}`));
  if (h.sig != null) sp.push(g(n0(Math.round(h.sig)) + ' m', 'Signature radius'));
  if (h.range != null) sp.push(g((h.range / 1000).toFixed(1) + ' km', `Targeting range${h.targets ? ' · ' + Math.round(h.targets) + ' targets' : ''}`));
  const used = (u, out, unit, l, lu) => g((u != null ? n0(Math.round(u)) + ' / ' : '') + n0(Math.round(out)) + ' ' + unit, u != null ? lu : l);
  if (h.cpu != null) sp.push(used(f?.cpuUsed, h.cpu, 'tf', 'CPU', 'CPU used / output'));
  if (h.pg != null) sp.push(used(f?.pgUsed, h.pg, 'MW', 'Powergrid', 'Powergrid used / output'));
  if (h.dronebay) sp.push(g(n0(Math.round(h.dronebay)) + ' m³', `Drone bay${h.bandwidth ? ' · ' + n0(Math.round(h.bandwidth)) + ' Mbit/s' : ''}`));
  if (h.cargo) sp.push(g(n0(Math.round(h.cargo)) + ' m³', 'Cargo hold'));
  return `<p class="sub hullnote">${note}</p>${res}<div class="grid2" style="margin-top:8px">${sp.join('')}</div>`;
}
/** The Base values / With fit switch. The engine and its data (about 11 MB from jsDelivr, cached by the browser) load only when With fit is picked. */
function wireHull(k) {
  const box = $('#hullv'); if (!box) return;
  const show = async m => {
    hullMode = m; try { localStorage.setItem('wl.hull', m); } catch (e) {}
    $$('.hmode [data-hm]').forEach(b => b.setAttribute('aria-pressed', b.dataset.hm === m));
    if (m === 'base') { box.innerHTML = hullBody(k, null); return; }
    if (k.fitted) { box.innerHTML = hullBody(k, k.fitted); return; }
    box.innerHTML = '<p class="sub hullnote" role="status">Working out the fitted stats…</p>';
    try {
      if (!fitP) fitP = import(FITSTATS).catch(e => { fitP = null; throw e; });
      const f = await (await fitP).fitted(k);
      k.fitted = f;
      if (cur === k && hullMode === 'fit') box.innerHTML = hullBody(k, f);
    } catch (e) {
      if (cur !== k || hullMode !== 'fit') return;
      box.innerHTML = `<p class="sub hullnote" role="status">Couldn't work out the fitted stats: ${esc(e.message || 'the fitting engine did not load')}. <button class="btn" type="button" id="hretry">Try again</button></p>` + hullBody(k, null);
      $('#hretry').onclick = () => show('fit');
    }
  };
  $$('.hmode [data-hm]').forEach(b => b.onclick = () => { if (b.dataset.hm !== hullMode || (b.dataset.hm === 'fit' && !k.fitted)) show(b.dataset.hm); });
  if (hullMode === 'fit') show('fit');
}
/** The victim first: their portrait, who they fly for, and what they were flying. */
function pilotHTML(k) {
  const v = k.victim, who = v.char || v.corp; if (!who) return '';
  const kind = v.char ? 'character' : 'corporation';
  const orgs = [v.char && v.corp ? ['corporation', v.corp] : null, v.ally ? ['alliance', v.ally] : null].filter(Boolean);
  return `<div class="pn kpilot"><div class="ph">${v.char ? 'Pilot' : 'Owner'}</div><div class="kpb">
   <a class="kpp" href="#/${kind}/${who.id}" aria-label="${esc(who.name)}">${im(pic[kind](who.id, 256), 128, who.name)}</a>
   <div class="kpi"><a class="kpn" href="#/${kind}/${who.id}">${esc(who.name)}</a>
    ${orgs.map(([t, o]) => `<a class="kpo" href="#/${t}/${o.id}">${im(pic[t](o.id, 64), 28)}<span>${esc(o.name)}</span></a>`).join('')}
    ${!v.corp && v.faction ? `<span class="sub">${esc(v.faction.name)}</span>` : ''}
    <div class="kps">${im(pic.icon(k.ship.id, 64), 28)}<span>Flying a <b>${esc(k.ship.name)}</b> · ${esc(k.ship.group)}</span></div>
   </div></div></div>`;
}
function itemsHTML(k) {
  const by = g => k.items.filter(m => m.slot === g).sort((a, b) => a.flag - b.flag || a.charge - b.charge);
  const order = ['imp', 'hw', 'hi', 'mid', 'lo', 'rig', 'sub', 'drone', 'fighter', 'cargo', 'implant', 'hold', 'other'];
  const row = m => `<button type="button" class="it ${m.st}${m.charge ? ' chg' : ''}" data-i="${m.i}"><span class="iic">${iconOf(m, 32)}</span><span>${esc(m.name)}${m.in ? ` <span class="sub">in ${esc(m.in)}</span>` : ''}${m.bpc ? ' <span class="sub">(copy)</span>' : ''}</span><span class="num">${m.q > 1 ? '×' + n0(m.q) : ''}</span><span class="num" style="text-align:right">${isk(m.price * m.q)}</span></button>`;
  return `<div class="it" style="font-weight:600;color:var(--hi)"><span class="iic">${im(pic.icon(k.ship.id, 32), 30, '', 'mi')}</span><span>${esc(k.ship.name)}</span><span></span><span class="num" style="text-align:right">${isk(k.value.hull)}</span></div>` +
    order.map(g => { const ms = by(g); return ms.length ? `<div class="ig">${SLG[g]}</div>` + ms.map(row).join('') : ''; }).join('') +
    `<div class="tot"><div><span class="sub">Destroyed</span><b class="num" style="color:var(--losst)">${isk(k.value.destroyed)}</b></div><div><span class="sub">Dropped</span><b class="num" style="color:var(--killt)">${isk(k.value.dropped)}</b></div><div><span class="sub">Total</span><b class="num" style="color:var(--gold)">${isk(k.value.total)}</b></div></div>`;
}
function attHTML(k) {
  // one row per pilot, laid out to scan down: portrait and ship side by side, then name, what they flew and shot with, who they fly
  // for (logos and names), and on the right their damage with a bar of their share. Pilots who did no damage come last, under a heading.
  const tot = k.attackers.reduce((a, x) => a + x.dmg, 0) || 1, top = Math.max(1, ...k.attackers.map(x => x.dmg));
  const pill = (t, cls = '') => `<span class="atk-b${cls}">${t}</span>`;
  const logo = (o, kind) => o ? `<a class="atk-org" href="#/${kind}/${o.id}" title="${esc(o.name)}">${im(pic[kind](o.id, 64), 20)}<span>${esc(o.name)}</span></a>` : '';
  const row = a => {
    const nm = a.char ? ent(a.char, 'character') : esc(a.ship?.name || a.faction?.name || 'NPC');
    const orgs = a.corp || a.ally ? logo(a.corp, 'corporation') + logo(a.ally, 'alliance') : a.faction ? `<span class="atk-org">${esc(a.faction.name)}</span>` : '';
    const pct = a.dmg / tot * 100;
    // an NPC or a structure is its own ship: its name already says it, so the ship line would only repeat it
    const ship = a.ship && a.char ? `<a class="atk-t" href="#/ship/${a.ship.id}" title="${esc(a.ship.name)}"><span>${esc(a.ship.name)}</span></a>` : '';
    const gun = a.weapon && a.weapon.id !== a.ship?.id ? `<a class="atk-t atk-g" href="#/item/${a.weapon.id}" title="${esc(a.weapon.name)}">${im(pic.icon(a.weapon.id, 32), 20)}<span>${esc(a.weapon.name)}</span></a>` : '';
    const isTop = a.dmg === top && a.dmg > 0;
    return `<div class="atk${a.fb ? ' fb' : ''}${isTop ? ' top' : ''}${a.dmg ? '' : ' nod'}">
    <div class="atk-av">${a.char ? im(pic.character(a.char.id, 128), 48, a.char.name) : ''}${a.ship ? `<a href="#/ship/${a.ship.id}" class="atk-sh" title="${esc(a.ship.name)}">${im(pic.icon(a.ship.id, 64), 48, a.ship.name)}</a>` : ''}</div>
    <div class="atk-m"><div class="atk-n"><span class="atk-nm">${nm}</span>${a.fb ? pill('Final blow', ' l') : ''}${isTop ? pill('Top damage') : ''}</div>
     ${ship || gun ? `<div class="atk-x">${ship}${gun}</div>` : ''}
     ${orgs ? `<div class="atk-o">${orgs}</div>` : ''}</div>
    <div class="atk-d"><b class="num">${n0(a.dmg)}</b><span class="num">${pct >= 10 ? pct.toFixed(0) : pct.toFixed(1)}%</span><div class="atk-bar" aria-hidden="true"><i style="width:${(a.dmg / top * 100).toFixed(1)}%"></i></div></div></div>`;
  };
  const hit = k.attackers.filter(a => a.dmg > 0 || a.fb), none = k.attackers.filter(a => !a.dmg && !a.fb);
  return hit.map(row).join('') + (none.length ? `<div class="atk-h">No damage · ${none.length}</div>` + none.map(row).join('') : '');
}
function eft(k) {
  const by = g => k.fit.filter(m => m.slot === g).sort((a, b) => a.ix - b.ix);
  const line = m => m.name + (m.c ? ', ' + m.c.name : '');
  const who = k.victim.char?.name || k.victim.corp?.name || '';
  return [`[${k.ship.name}, ${who}'s ${k.ship.name}]`, ...by('lo').map(line), '', ...by('mid').map(line), '', ...by('hi').map(line), '', ...by('rig').map(line), '', ...by('sub').map(line), '', ...k.drones.map(m => `${m.name} x${m.q}`), '', ...k.items.filter(m => m.slot === 'cargo').map(m => `${m.name} x${m.q}`)].join('\n').replace(/\n{3,}/g, '\n\n');
}
function hpPips(k) {
  if (isPod(k)) return '';
  const L = k.fit.filter(m => m.slot === 'hi' && isWeapon(m) && isLauncher(m)).length, T = k.fit.filter(m => m.slot === 'hi' && isWeapon(m) && !isLauncher(m)).length;
  const row = (n, of, lbl, svg) => (n || of) ? `<div class="hpr" title="${n} of ${of || n} ${lbl}">${svg}<span>${'<i></i>'.repeat(n)}${'<i style="opacity:.25"></i>'.repeat(Math.max(0, (of || 0) - n))}</span></div>` : '';
  return row(T, k.hull.turrets, 'turret hardpoints used', '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><circle cx="12" cy="15" r="5"/><path d="M12 10V3M9 10V5M15 10V5"/></svg>') + row(L, k.hull.launchers, 'launcher hardpoints used', '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M12 2c3 3 4 7 4 12l-4 3-4-3c0-5 1-9 4-12z"/></svg>');
}
function notesHTML(k) {
  if (!k.notes.length) return ME ? '' : `<div class="pn" style="margin-top:14px"><div class="ph">Notes</div><div class="note"><p class="sub" style="margin:0 0 10px">Log in and start a board to keep private notes on kills, for yourself or your corp.</p>${ssoBtn()}</div></div>`;
  return `<div class="pn" style="margin-top:14px"><div class="ph">Notes<span class="sp"></span><span style="text-transform:none;letter-spacing:0;font-weight:500" id="nwho"></span></div><div class="note">
   ${k.notes.length > 1 ? `<div class="ntabs" role="tablist">${k.notes.map((n, i) => `<button class="btn" data-nb="${i}" aria-pressed="${i === 0}">${esc(n.label)}</button>`).join('')}</div>` : ''}
   <div class="tags" id="ntags" style="margin:0 0 10px"></div><textarea id="ntext" placeholder="What happened? Who baited, what we'd do differently…" aria-label="Note for this kill"></textarea><div class="sub" id="nsaved" style="margin-top:6px"></div></div></div>`;
}
function drawComments(kid, list) {
  const h = $('#cmts'); if (!h) return;
  h.innerHTML = `<div class="ph">Comments · ${list.length}</div>
   ${list.length ? `<div class="cml">${list.map(c => `<div class="cm1">${im(pic.character(c.by.id, 64), 32)}<div><div class="cmh"><a href="#/character/${c.by.id}">${esc(c.by.name)}</a><span class="sub">${ago(c.t)}</span>${ME && (ME.id === c.by.id || ME.admin) ? `<button class="btn" type="button" data-cdel="${c.id}" style="min-height:24px;padding:0 8px;margin-left:auto">Remove</button>` : ''}</div><p translate="no">${esc(c.body)}</p></div></div>`).join('')}</div>` : '<p class="empty" style="padding:12px">No comments yet.</p>'}
   ${ME ? `<form class="cmf" id="cmf"><textarea name="body" rows="2" maxlength="1000" placeholder="Say something about this kill. Everyone can read comments." aria-label="Comment"></textarea><div><button class="btn pri" type="submit">Post comment</button><span class="sub" id="cmsg2" role="status"></span></div></form>` : `<p class="sub" style="padding:0 12px 12px;margin:0">Log in to comment.</p>`}`;
  $$('[data-cdel]', h).forEach(b => b.onclick = async () => { try { drawComments(kid, (await post('comment_delete', {id: +b.dataset.cdel})).comments); } catch (x) { alert(x.message); } });
  const f = $('#cmf');
  if (f) f.onsubmit = async e => { e.preventDefault(); try { drawComments(kid, (await post('comment', {kill: kid, body: f.body.value})).comments); } catch (x) { $('#cmsg2').textContent = x.message; } };
}
function wireNotes(k) {
  if (!k.notes.length) return;
  let cur = 0, timer = null;
  const show = i => {
    cur = i; const n = k.notes[i];
    $$('[data-nb]').forEach(b => b.setAttribute('aria-pressed', +b.dataset.nb === i));
    $('#nwho').textContent = n.kind === 'char' ? 'Only you can see these' : 'Shared with your corp';
    $('#ntext').value = n.body;
    $('#ntags').innerHTML = k.noteTags.map(t => `<button type="button" class="btn" aria-pressed="${n.tags.includes(t)}">${esc(t)}</button>`).join('');
    $('#nsaved').textContent = n.updated ? `Last saved ${ago(n.updated)}${n.author ? ' by ' + n.author : ''}` : '';
    $$('#ntags .btn').forEach(b => b.onclick = () => { b.setAttribute('aria-pressed', b.getAttribute('aria-pressed') !== 'true'); save(); });
  };
  const save = () => {
    const n = k.notes[cur];
    n.body = $('#ntext').value; n.tags = $$('#ntags .btn').filter(b => b.getAttribute('aria-pressed') === 'true').map(b => b.textContent);
    clearTimeout(timer); $('#nsaved').textContent = 'Saving…';
    timer = setTimeout(async () => { try { await post('note', {kill: k.id, board: n.board, body: n.body, tags: n.tags}); n.updated = Date.now() / 1000; $('#nsaved').textContent = 'Saved'; } catch (e) { $('#nsaved').textContent = e.message; } }, 700);
  };
  $('#ntext').oninput = save;
  $$('[data-nb]').forEach(b => b.onclick = () => show(+b.dataset.nb));
  show(0);
}

async function viewKill(id) {
  main().innerHTML = '<div class="skel" role="status">Loading killmail…</div>';
  let k;
  try { k = structuredClone(await killFetch(+id)); }
  catch (e) {
    if (e.status === 404) { main().innerHTML = `<div class="wrap"><div class="khead"><div><h1>Killmail ${esc(id)}</h1><div class="sub">${esc(e.message)} Only kills involving a board on ${esc(SITE)} are stored.</div></div></div>${ME ? `<a class="btn pri" href="#/add?link=${encodeURIComponent(id)}">Load it from zKillboard</a>` : ''} <a class="btn" href="https://zkillboard.com/kill/${encodeURIComponent(id)}/">Open on zKillboard ›</a></div>`; return; }
    throw e;
  }
  Object.assign(k, buildFit(k));
  cur = k; sel = -1;
  const v = k.victim, loss = ME && (v.char?.id === ME.id || (ME.corp && v.corp?.id === ME.corp.id));
  main().innerHTML = `<section class="wrap">
  <div class="khead" id="khead" style="--bgimg:url(${pic.render(k.ship.id, 512)})"><div><div class="sub kn"><a href="#/">Kills</a> › ${k.id}<span class="knav">${k.older ? `<a class="btn" href="#/kill/${k.older}" id="k-prev" aria-label="Older kill" title="Older kill (←)">‹</a>` : ''}${k.next ? `<a class="btn" href="#/kill/${k.next}" id="k-next" aria-label="Newer kill" title="Newer kill (→)">›</a>` : ''}</span></div><h1>${esc(k.ship.name)} destroyed</h1>
   <div class="sub" style="margin-top:6px">${v.char ? ent(v.char, 'character') + ' · ' : ''}${org(v.corp, v.ally) || esc(v.faction?.name || '')} · ${secH(k.sys)}, ${k.sys?.rid ? `<a href="#/region/${k.sys.rid}">${esc(k.sys.region)}</a>` : esc(k.sys?.region || '')} · ${tEVE(k.t)} ${TZ()}</div>
   <div class="tags">${ME ? `<span class="chip ${loss ? 'l' : 'k'}">${loss ? 'Loss' : 'Kill'}</span>` : ''}${k.solo ? '' : `<span class="chip">${k.attackers.length} involved</span>`}<span class="chip">${esc(k.ship.group)}</span>${(k.tags || []).map(t => `<span class="chip tag${['Awox', 'Gank', 'Titan', 'Supercarrier', 'Big kill'].includes(t) ? ' hot' : ''}">${esc(t)}</span>`).join('')}${k.public ? '' : '<span class="chip" style="color:#ecd3a4;border-color:#6b5128">Private · from ESI</span>'}<button class="btn" id="b-link" type="button" style="min-height:28px">Copy link</button><span class="ext"><a href="https://zkillboard.com/kill/${k.id}/" rel="noopener">zKillboard</a><a href="https://eve-kill.com/kill/${k.id}" rel="noopener">EVE-KILL</a>${k.hash ? `<a href="https://esi.evetech.net/killmails/${k.id}/${k.hash}/" rel="noopener">ESI</a>` : ''}${k.sys ? `<a href="https://evemaps.dotlan.net/system/${encodeURIComponent(k.sys.name)}" rel="noopener">DOTLAN</a>` : ''}${v.char ? `<a href="https://evewho.com/character/${v.char.id}" rel="noopener">EVEWho</a>` : ''}</span></div></div>
   <div class="val"><div class="sub">Total value</div><b class="num t${tierOf(k.value.total)}">${isk(k.value.total)} ISK</b><div class="sub num">${isk(k.value.dropped)} dropped</div></div></div>
  <div class="kgrid">
   <div class="kcol kl">
   ${pilotHTML(k)}
   <div class="pn kfit"><div class="ph">Fitting<span class="sp"></span><span class="xp" id="xp"><button class="btn" id="b-eft" type="button">Copy fit (EFT)</button>${HOSTED ? '' : '<button class="btn" id="b-fit" type="button" title="Put this fit into your saved fittings in EVE">Save to EVE</button>'}<button class="btn" id="b-xp" type="button" aria-expanded="false" aria-label="More export formats">More…</button><span class="xpm" id="xpm" hidden><button type="button" data-xp="dna">Copy DNA</button><button type="button" data-xp="chat">Copy in-game fitting link</button><button type="button" data-xp="esi"${k.hash ? '' : ' disabled'}>Copy ESI killmail link</button><button type="button" data-xp="game"${k.hash ? '' : ' disabled'}>Copy in-game killmail link</button></span></span></div>
    <div class="wheel m3d" id="wheel"><div class="stage" id="stage"><div class="layer" id="layer"><img id="shipimg" alt="${esc(k.ship.name)}" draggable="false" src="${pic.render(k.ship.id, 512)}"></div></div><div class="vig"></div><svg class="ring" id="ring" viewBox="0 0 100 100" aria-hidden="true"></svg><div class="hp" id="hp"></div><div id="socks"></div><div class="glmsg" id="glmsg">Loading 3D view…</div></div>
    <div class="wctl" role="group" aria-label="View mode"><button class="btn" id="m-3" type="button" aria-pressed="true">3D model</button><button class="btn" id="m-r" type="button" aria-pressed="false">Render</button></div>
    <div class="wctl" role="group" aria-label="View controls"><button class="btn" id="z-out" type="button" aria-label="Zoom out"><svg width="18" height="18" viewBox="0 0 18 18"><path d="M3 9h12" stroke="currentColor" stroke-width="2"/></svg></button><button class="btn" id="z-in" type="button" aria-label="Zoom in"><svg width="18" height="18" viewBox="0 0 18 18"><path d="M3 9h12M9 3v12" stroke="currentColor" stroke-width="2"/></svg></button><button class="btn" id="v-reset" type="button">Reset view</button><button class="btn" id="v-auto" type="button" aria-pressed="true">Auto-rotate</button></div>
    <div class="legend"><span><i style="background:#5fb4d6"></i>High</span><span><i style="background:#d6a446"></i>Mid</span><span><i style="background:#8fb86a"></i>Low</span><span><i style="background:#a98bd6"></i>Rig</span><span><i style="background:var(--loss)"></i>Destroyed</span><span><i style="background:var(--kill)"></i>Dropped</span></div>
    <div class="minfo" id="minfo"></div><textarea class="copyfb" id="copyfb" hidden readonly aria-label="Fit in EFT format"></textarea></div>
   <div class="kitems"><div class="pn"><div class="ph">Items</div><div id="items">${itemsHTML(k)}</div></div><div class="pn" id="fitcmp" hidden style="margin-top:14px"></div></div>
   </div>
   <div class="kcol kr">
   <div class="pn kfacts"><div class="ph">Killmail facts</div><div class="st">${factsHTML(k)}</div></div>
   <div class="krest">
    ${k.fight ? `<div class="pn" style="margin-bottom:14px"><div class="ph">Same fight · ${k.fight.count} destroyed<span class="sp"></span><a class="btn" href="#/battle/${k.fight.key}" style="min-height:30px;text-transform:none;letter-spacing:0">Battle report ›</a></div>${k.fight.kills.filter(x => x.id !== k.id).slice(0, 8).map(x => `<a class="lrow" href="#/kill/${x.id}">${shipImg(x.ship.id, 44)}<div><div class="n">${esc(x.ship.name)}</div><div class="s">${esc(x.v.char?.name || x.v.corp?.name || '')} · ${hm(x.t)}</div></div><div class="v num">${isk(x.value)}</div></a>`).join('')}</div>` : ''}
    <div class="pn"><div class="ph">Involved · ${k.attackers.length}</div>${k.attackers.length > 2 ? invSummary(k) : ''}<div id="atts">${attHTML(k)}</div></div>
    ${prevHTML(k)}
    ${notesHTML(k)}
    <div class="pn" style="margin-top:14px" id="cmts"></div>
   </div></div>
  </div>
  <p class="sub" style="margin:14px 0 0">3D hulls are EVE Online game assets converted to glTF by EstamelGG's EVE Model Gallery. Turrets aren't part of the hull models: the markers show where CCP's own hull data mounts each turret, and none are shown for a hull whose data can't be matched to its model. Base hull values come from CCP's static data. Fitted values are worked out in your browser by EVEShip.fit's dogma engine, with every skill at V.</p>
  </section>`;
  slots = layout(k);
  $('#ring').innerHTML = ringSVG(k); $('#hp').innerHTML = hpPips(k);
  $('#socks').innerHTML = slots.map((o, i) => { const [x, y] = pt(o.a, RR); return `<button type="button" class="sk${o.m ? '' : ' empty'}${o.g === 'sub' ? ' sub' : ''}" style="left:${x}%;top:${y}%;--sc:${SLOT_C[o.g] || '#5fb4d6'}" ${o.m ? `data-st="${o.m.st}"` : ''} aria-label="${o.m ? esc(SL[o.g] + ': ' + o.m.name + (META[o.m.meta] ? ', ' + META[o.m.meta][1] : '')) : 'Empty ' + SL[o.g].toLowerCase()}" title="${o.m ? esc(o.m.name) + (META[o.m.meta] ? ' (' + META[o.m.meta][1] + ')' : '') : 'Empty'}">${o.m ? iconOf(o.m) + (META[o.m.meta] ? `<span class="mtag" style="--ico:url('${pic.icon(o.m.id, 64)}')" aria-hidden="true"></span>` : '') : ''}${o.m && o.m.q > 1 ? `<span class="q">×${o.m.q}</span>` : ''}</button>`; }).join('');
  $$('#socks .sk').forEach((b, i) => b.onclick = () => select(sel === i ? -1 : i));
  $$('#items .it[data-i]').forEach(b => b.onclick = () => { const i = slots.findIndex(o => o.m && o.m.i === +b.dataset.i); if (i >= 0) { select(i); $('#wheel').scrollIntoView({behavior: 'smooth', block: 'center'}); } else $$('#items .it').forEach(x => x.classList.toggle('on', x === b)); });
  $('#minfo').innerHTML = minfoHTML(null);
  $('#b-link').onclick = async e => { const url = shareUrl('kill', '#/kill/' + k.id); passLink(url, e.target); };
  $('#b-eft').hidden = !k.fit.length;
  const xcopy = async (t, b) => { const old = b.textContent; try { await navigator.clipboard.writeText(t); b.textContent = 'Copied'; } catch (e) { prompt('Copy this:', t); } setTimeout(() => b.textContent = old, 1500); };
  $('#b-xp').onclick = e => { e.stopPropagation(); const m = $('#xpm'); m.hidden = !m.hidden; $('#b-xp').setAttribute('aria-expanded', !m.hidden); };
  document.addEventListener('click', e => { if ($('#xpm') && !e.target.closest('#xp')) $('#xpm').hidden = true; });
  $$('[data-xp]').forEach(b => b.onclick = () => {
    const x = b.dataset.xp, d = dna(k);
    xcopy(x === 'dna' ? d : x === 'chat' ? `<url=fitting:${d}>${k.ship.name}</url>` : x === 'esi' ? `https://esi.evetech.net/killmails/${k.id}/${k.hash}/` : `<url=killReport:${k.id}:${k.hash}>Kill: ${(v.char?.name || v.corp?.name || '')} (${k.ship.name})</url>`, b);
  });

  if ($('#b-fit')) $('#b-fit').onclick = async () => {
    const b = $('#b-fit'), go = 'login.php?as=fits&next=' + encodeURIComponent('#/kill/' + k.id);
    if (!ME) { location.href = go; return; }
    b.disabled = true; b.textContent = 'Saving…';
    try {
      const r = await post('fit_save', {id: k.id});
      if (r.need === 'scope') { b.disabled = false; b.textContent = 'Save to EVE'; if (confirm('To save fits, EVE needs your OK once. Continue to EVE?')) location.href = go; return; }
      b.textContent = 'Saved in EVE as “' + r.name + '”';
    } catch (x) { b.disabled = false; b.textContent = 'Save to EVE'; alert(x.message); }
  };
  $('#b-eft').onclick = async () => { const t = eft(k); try { await navigator.clipboard.writeText(t); $('#b-eft').textContent = 'Copied, paste into Pyfa or the game'; } catch (e) { const f = $('#copyfb'); f.hidden = false; f.value = t; f.select(); $('#b-eft').textContent = 'Select and copy below'; } };
  wireNotes(k);
  drawComments(k.id, k.comments || []);
  wireViewer();
  setMode(forcedR ? 'r' : '3', forcedR);
  drawFitCompare(k);
  wireHull(k);
  // the page is up: now fetch the 3D viewer; if it can't load, the picture view stays
  setTimeout(loadViewer, 30); setTimeout(() => { if (!sv() && mode === '3' && $('#wheel')) setMode('r', true); }, 12000);
}

/* still render: pan and zoom */
const RV = {s: 1, x: 0, y: 0}; let rvA = 0;
const RM = matchMedia('(prefers-reduced-motion: reduce)').matches || document.documentElement.classList.contains('rm');
function wireViewer() {
  const stg = $('#stage'), lay = $('#layer');
  const apply = () => { lay.style.transform = `translate(${RV.x}px,${RV.y}px) scale(${RV.s})`; };
  const clamp = o => { const w = stg.clientWidth, m = (o.s - 1) * w / 2; o.x = Math.max(-m, Math.min(m, o.x)); o.y = Math.max(-m, Math.min(m, o.y)); return o; };
  const to = (t, d = 520) => { t = clamp({...t, s: Math.max(1, Math.min(5, t.s))}); if (RM) d = 1; const f = {...RV}, t0 = performance.now(); cancelAnimationFrame(rvA); const step = n => { const q = Math.min(1, Math.max(0, (n - t0) / d)), e = q < .5 ? 2 * q * q : 1 - ((2 - 2 * q) ** 2) / 2; RV.s = f.s + (t.s - f.s) * e; RV.x = f.x + (t.x - f.x) * e; RV.y = f.y + (t.y - f.y) * e; apply(); if (q < 1) rvA = requestAnimationFrame(step); }; rvA = requestAnimationFrame(step); };
  const zoomAt = (f, cx = 0, cy = 0, anim = true) => { const s2 = Math.max(1, Math.min(5, RV.s * f)), r = s2 / RV.s; const t = {s: s2, x: cx - (cx - RV.x) * r, y: cy - (cy - RV.y) * r}; if (anim) to(t, 260); else { cancelAnimationFrame(rvA); Object.assign(RV, clamp(t)); apply(); } };
  Object.assign(RV, {s: 1, x: 0, y: 0}); apply();
  const pts = new Map(); let pinch = null; const rel = (x, y) => { const r = stg.getBoundingClientRect(); return [x - r.left - r.width / 2, y - r.top - r.height / 2]; };
  stg.onpointerdown = e => { try { stg.setPointerCapture(e.pointerId) } catch (x) {} pts.set(e.pointerId, {x: e.clientX, y: e.clientY}); cancelAnimationFrame(rvA); if (pts.size === 2) { const [a, b] = [...pts.values()]; pinch = {d: Math.hypot(a.x - b.x, a.y - b.y) || 1, s: RV.s}; } };
  stg.onpointermove = e => { if (!pts.has(e.pointerId)) return; const p0 = pts.get(e.pointerId), p1 = {x: e.clientX, y: e.clientY}; pts.set(e.pointerId, p1); if (pts.size === 1) { RV.x += p1.x - p0.x; RV.y += p1.y - p0.y; clamp(RV); apply(); } else if (pinch) { const [a, b] = [...pts.values()]; const d = Math.hypot(a.x - b.x, a.y - b.y); const [cx, cy] = rel((a.x + b.x) / 2, (a.y + b.y) / 2); zoomAt(pinch.s * d / pinch.d / RV.s, cx, cy, false); } };
  stg.onpointerup = stg.onpointercancel = e => { pts.delete(e.pointerId); if (pts.size < 2) pinch = null; };
  stg.addEventListener('wheel', e => { e.preventDefault(); const [cx, cy] = rel(e.clientX, e.clientY); zoomAt(e.deltaY < 0 ? 1.18 : 1 / 1.18, cx, cy, false); }, {passive: false});
  stg.ondblclick = e => { const [cx, cy] = rel(e.clientX, e.clientY); if (RV.s > 1.2) to({s: 1, x: 0, y: 0}); else zoomAt(2.4, cx, cy); };
  $('#z-in').onclick = () => { if (mode === 'r') zoomAt(1.4); else sv()?.zoom(.72); };
  $('#z-out').onclick = () => { if (mode === 'r') zoomAt(1 / 1.4); else sv()?.zoom(1.38); };
  $('#v-reset').onclick = () => { select(-1); if (mode === 'r') to({s: 1, x: 0, y: 0}); else { const S = sv(); if (S) { S.focus(null); S.setAuto(true); syncAuto(); } } };
  $('#m-r').onclick = () => setMode('r');
  $('#m-3').onclick = () => { forcedR = false; setMode('3'); };
  $('#v-auto').onclick = () => { const S = sv(); if (S) { S.setAuto(!S.getAuto()); syncAuto(); } };
}
function syncAuto() { const S = sv(); if (S && $('#v-auto')) $('#v-auto').setAttribute('aria-pressed', S.getAuto()); }
function setMode(m, auto) {
  if (!$('#wheel')) return;
  mode = m; forcedR = !!auto && m === 'r';
  $('#wheel').classList.toggle('m3d', m === '3');
  $('#m-r').setAttribute('aria-pressed', m === 'r'); $('#m-3').setAttribute('aria-pressed', m === '3'); $('#v-auto').hidden = m !== '3';
  $('#m-3').disabled = !glOK;
  const S = sv();
  if (m === '3') { if (!S) $('#glmsg').hidden = false; else load3d(); } else if (S) S.setActive(false);
  if (sel >= 0) select(sel);
}
/* CCP's turret mounts for a hull (hardpoints.php), fetched once per ship type */
const hpCache = new Map();
function hpFetch(id) {
  if (!hpCache.has(id)) hpCache.set(id, fetch(`${document.body.dataset.assets || ''}hardpoints.php?id=${id}`).then(r => r.json()).catch(() => ({none: 'The mount data could not be loaded.'})));
  return hpCache.get(id);
}
/* what the slot panel says about where a module sits on the model */
function mountText(o) {
  if (!o.m) return '';
  if (o.mount === 'engine') return ' · engines';
  if (o.g === 'hi' && isWeapon(o.m) && isLauncher(o.m)) return ' · launchers have no mount on the model';
  if (typeof o.mount !== 'number') return '';
  const S = sv(), h = mode === '3' && S && S.hp ? S.hp() : null;
  if (!h) return ' · turret mount ' + o.hpSlot;
  return h.ok ? ' · turret mount ' + o.hpSlot + ', from CCP\'s hull data' : ' · turret mount ' + o.hpSlot + ' (not shown: ' + (h.why || 'no mount data for this hull') + ')';
}
function load3d() {
  const S = sv(); if (!S || !cur || mode !== '3' || !$('#wheel')) return;
  const wheel = $('#wheel');
  if (!glInit || !wheel.querySelector('canvas.gl')) {
    if (!glInit) { glInit = true; glOK = S.init(wheel); if (!glOK) { setMode('r', true); return; } }
    else S.attach(wheel);
  }
  const k = cur, g = $('#glmsg'); g.hidden = false; g.textContent = `Loading ${k.ship.name} model…`;
  const mounts = slots.filter(o => typeof o.mount === 'number').sort((a, b) => a.mount - b.mount).map(o => o.hpSlot);
  hpFetch(k.ship.id).then(hp => { if (cur !== k) return; S.load({id: k.ship.id, mounts, hp: hp.slots || null, radius: hp.radius || 0, why: hp.none || ''}, {
    onProgress: (l, t) => { if (cur === k && $('#glmsg')) g.textContent = `Loading ${k.ship.name} model… ${(l / 1048576).toFixed(1)}${t ? ' of ' + (t / 1048576).toFixed(1) : ''} MB`; },
    onDone: () => { if (cur !== k) return; g.hidden = true; if (sel >= 0) select(sel); },
    onError: () => { if (cur !== k) return; g.hidden = true; setMode('r', true); $('#m-3').disabled = true; $('#m-3').title = 'No 3D model for this hull yet'; },
  }); });
  S.setActive(true); syncAuto();
}
window.addEventListener('sv-ready', () => { if (cur && $('#wheel') && mode === '3') load3d(); });
/* the 3D viewer (and three.js, about 300 KB) is fetched once a kill page has been drawn, so it never holds the page up */
const VIEWER = new URL(document.currentScript?.dataset.viewer || 'assets/viewer.js', document.baseURI).href;
let viewerP = null;
function loadViewer() {
  if (!viewerP) viewerP = import(VIEWER).catch(() => { viewerP = null; });
  return viewerP;
}
/* pointing at a kill link starts fetching that killmail, so the page opens straight away when clicked. Kept a minute; any change you make clears it */
const killPre = new Map();
let preT = 0;
function killFetch(id) {
  const c = killPre.get(id);
  if (c && c.at > Date.now() - 60000) return c.p;
  const p = api('kill', {id}); killPre.set(id, {p, at: Date.now()}); p.catch(() => killPre.delete(id));
  if (killPre.size > 30) killPre.delete(killPre.keys().next().value);
  return p;
}
/* the same for pilots, corps and alliances: their page's data starts loading on hover (kept 30 seconds by api()) */
let preE = 0;
['pointerover', 'focusin'].forEach(t => addEventListener(t, e => {
  const a = e.target.closest?.('a[href^="#/character/"], a[href^="#/corporation/"], a[href^="#/alliance/"]'); if (!a) return;
  const m = /^#\/(character|corporation|alliance)\/(\d+)$/.exec(a.getAttribute('href')); clearTimeout(preE);
  if (m) preE = setTimeout(() => api('entity', {kind: m[1], id: m[2]}).catch(() => {}), t === 'pointerover' ? 140 : 0);
}, {passive: true}));
['pointerover', 'touchstart', 'focusin'].forEach(t => addEventListener(t, e => {
  const a = e.target.closest?.('a[href^="#/kill/"]'); if (!a) return;
  const id = +a.getAttribute('href').slice(7); clearTimeout(preT);
  if (id) preT = setTimeout(() => killFetch(id), t === 'pointerover' ? 90 : 0);
}, {passive: true}));

/* ---------- this fit against what other pilots fly on the same hull ---------- */
async function drawFitCompare(k) {
  const box = $('#fitcmp'), mods = k.fit.filter(m => !m.charge && ['hi', 'mid', 'lo', 'rig', 'sub'].includes(m.slot));
  if (!box || mods.length < 3) return;
  let f; try { f = await api('fits', {id: k.ship.id}); } catch (e) { return; }
  if (cur !== k || !document.contains(box) || f.n < 8) return;
  const share = new Map(); f.slots.forEach(s => s.mods.forEach(m => share.set(s.slot + ':' + m.id, m.share)));
  const floor = new Map(f.slots.map(s => [s.slot, Math.min(...s.mods.map(m => m.share))]));
  const mine = new Map(); mods.forEach(m => { const key = m.slot + ':' + m.id, o = mine.get(key) || {m, n: 0}; o.n++; mine.set(key, o); });
  const shareOf = key => share.has(key) ? share.get(key) : null;
  // how standard: the average share of the modules fitted here (a module outside the top list counts as rare)
  const vals = [...mine.keys()].map(key => shareOf(key) ?? Math.min(5, floor.get(key.split(':')[0]) ?? 5));
  const score = Math.round(vals.reduce((a, b) => a + b, 0) / (vals.length || 1));
  const parts = [...mine.entries()].map(([key, o]) => key + 'x' + o.n).sort().join(',');
  const match = f.fits.findIndex(x => x.slots.flatMap(s => s.mods.map(m => `${s.slot}:${m.id}x${m.q}`)).sort().join(',') === parts);
  const odd = [...mine.entries()].map(([key, o]) => ({m: o.m, s: shareOf(key)})).filter(x => x.s === null || x.s < 15).sort((a, b) => (a.s ?? -1) - (b.s ?? -1)).slice(0, 6);
  const miss = f.slots.flatMap(s => s.mods.filter(m => m.share >= 50 && !mine.has(s.slot + ':' + m.id)).map(m => ({m, slot: s.slot}))).sort((a, b) => b.m.share - a.m.share).slice(0, 6);
  const word = score >= 60 ? (odd.length > 1 ? 'Mostly standard' : 'Standard fit') : score >= 35 ? 'Its own twist' : 'Unusual fit';
  const row = (id, name, note) => `<div class="fcr">${im(pic.icon(id, 32), 24)}<a class="nm" href="#/item/${id}">${esc(name)}</a><span class="sub num">${note}</span></div>`;
  box.innerHTML = `<div class="ph">Compared with other ${esc(k.ship.name)} fits<span class="sp"></span><a class="sub" href="#/ship/${k.ship.id}">Common fits ›</a></div>
   <div class="fcmp"><div class="fcs"><div><b>${word}</b><span class="sub">${match >= 0 ? `This is common fit ${match + 1}, flown on ${f.fits[match].share}% of losses.` : score >= 60 ? (odd.length > 1 ? 'Mostly common picks, with a few modules most pilots leave out.' : 'Most of these modules are what other pilots fit.') : 'Several modules here are ones most pilots leave out.'} From ${n0(f.n)} ${esc(k.ship.name)} losses stored here.</span></div>
     <div class="fcm" role="img" aria-label="${score}% standard"><i style="width:${score}%"></i></div></div>
    ${odd.length ? `<div class="fcl"><h4>Unusual on this hull</h4>${odd.map(x => row(x.m.id, x.m.name, x.s === null ? 'rare' : x.s + '% of fits')).join('')}</div>` : ''}
    ${miss.length ? `<div class="fcl"><h4>Most pilots also fit</h4>${miss.map(x => row(x.m.id, x.m.name, x.m.share + '% of fits')).join('')}</div>` : ''}
    ${!odd.length && !miss.length ? '<p class="sub" style="margin:0">Nothing out of the ordinary: every module here is a common pick.</p>' : ''}</div>`;
  box.hidden = false;
}
/* ---------- system and ship pages ---------- */
async function viewWhere(what, id) {
  main().innerHTML = '<div class="skel" role="status">Loading…</div>';
  const d = await api('where', {what, id}), h = d.head;
  const tile = (v, l, c) => `<div><b class="num"${c ? ` style="color:${c}"` : ''}>${v}</b><span>${l}</span></div>`;
  const tops = (title, rows, kind) => rows.length ? `<div class="pn"><div class="ph">${title}</div>${rows.map((r, i) => `<a class="trow" href="#/${kind}/${r.id}"><span class="r">${i + 1}</span>${im(kind === 'ship' ? pic.icon(r.id, 64) : pic[kind](r.id, 64), 32)}<span class="nm">${esc(r.name)}</span><span class="c num">${n0(r.n)}</span></a>`).join('')}</div>` : '';
  const mx = Math.max(1, ...h.hours);
  const sub = what === 'system' ? `Solar system · ${h.rid ? `<a href="#/region/${h.rid}">${esc(h.region)}</a>` : esc(h.region)}` : what === 'region' ? `Region · ${n0(h.systems)} systems` : esc(h.group);
  const title = what === 'system' ? `<span class="sec" style="color:${secC(h.sec)}">${secT(h.sec)}</span> ${esc(h.name)}` : esc(h.name);
  const links = what === 'system' ? `<a class="btn" href="https://zkillboard.com/system/${id}/" rel="noopener">zKillboard ›</a><a class="btn" href="https://evemaps.dotlan.net/system/${encodeURIComponent(h.name)}" rel="noopener">DOTLAN ›</a>`
    : what === 'region' ? `<a class="btn" href="https://zkillboard.com/region/${id}/" rel="noopener">zKillboard ›</a><a class="btn" href="https://evemaps.dotlan.net/map/${encodeURIComponent(h.name.replace(/ /g, '_'))}" rel="noopener">DOTLAN ›</a>`
    : `<a class="btn" href="https://zkillboard.com/ship/${id}/" rel="noopener">zKillboard ›</a><a class="btn" href="https://everef.net/types/${id}" rel="noopener">EVE Ref ›</a>`;
  const filt = `${what === 'system' ? 'Kills in this system' : what === 'region' ? 'Kills in this region' : 'Losses of this hull'}`;
  main().innerHTML = `<div class="wrap"><div class="khead"><div style="display:flex;gap:14px;align-items:center">${what === 'ship' ? im(pic.render(id, 128), 96) : ''}<div><div class="sub">${sub}</div><h1>${title}</h1></div></div>
   <div class="extl"><a class="btn" href="#/kills?d=&w=${what}:${id}:${encodeURIComponent(encodeURIComponent(h.name))}">Search kills ›</a><a class="btn" href="rss.php?kind=${what}&id=${id}">RSS</a>${links}</div></div>
   <div class="skv">${what === 'ship'
     ? tile(n0(h.all.l || 0), 'Lost, all time', 'var(--loss)') + tile(isk(h.all.li || 0), 'ISK lost, all time') + tile(n0(h.all.k || 0), 'Kills it took part in, all time', 'var(--kill)') + tile(n0(h.n30.n), 'Lost, last 30 days') + tile(isk(h.n30.isk), 'ISK lost, 30 days', 'var(--gold)') + tile(n0(h.n7.n), 'Lost, last 7 days')
     : tile(n0(h.n7.n), 'Kills, last 7 days') + tile(isk(h.n7.isk), 'ISK, 7 days', 'var(--gold)') + tile(n0(h.n30.n), 'Kills, last 30 days') + tile(isk(h.n30.isk), 'ISK, 30 days', 'var(--gold)') + tile(n0(h.all.k || 0), 'Kills, all time') + tile(isk(h.all.ki || 0), 'ISK, all time')}</div>
   <div class="placeg">
    <div class="pn"><div class="ph">${what === 'ship' ? 'Lost by hour' : 'Busy hours'} · EVE time, last 90 days</div><div class="hours">${h.hours.map((n, hr) => `<i title="${String(hr).padStart(2, '0')}:00 · ${n} kills" style="height:${n / mx * 100}%"></i>`).join('')}</div><div class="hlab"><span>00</span><span>06</span><span>12</span><span>18</span><span>23</span></div></div>
    ${what === 'ship' && h.months ? `<div class="pn"><div class="ph">Last 12 months · kills it took part in, and losses</div>${monthsChart(h.months)}</div>` : ''}
    ${what === 'region' && h.systemsTop.length ? `<div class="pn"><div class="ph">Busiest systems · 30 days</div>${h.systemsTop.map((s, i) => `<a class="trow" href="#/system/${s.id}"><span class="r">${i + 1}</span><span class="sec" style="color:${secC(s.sec)};width:32px;text-align:center">${secT(s.sec)}</span><span class="nm">${esc(s.name)}</span><span class="c num">${n0(s.n)}</span></a>`).join('')}</div>` : ''}
   </div>
   ${h.sample ? `<p class="sub" style="margin:14px 0 8px">${what === 'ship' ? 'Who kills this hull most' : 'Who fights here most'}, from the newest ${n0(h.sample)} kills of the last 90 days:</p>
   <div class="tgrid tg5">${tops('Pilots', h.tops.pilots, 'character')}${tops('Corporations', h.tops.corps, 'corporation')}${tops('Alliances', h.tops.allys, 'alliance')}${tops('Ships they fly', h.tops.ships, 'ship')}${tops('What dies here', h.tops.victims, 'ship')}</div>` : ''}
   <div id="wl" style="margin-top:14px"></div></div>`;
  if (what === 'ship') $('#wl').insertAdjacentHTML('beforebegin', '<div id="fits" style="margin-top:14px"></div>');
  killList($('#wl'), (before, f) => api('where', {what, id, before, f}).then(r => r.kills), {title: filt, empty: `None stored on ${esc(SITE)}.`});
  if (what === 'ship') api('fits', {id}).then(f => drawFits(f, id, h.name)).catch(() => {});
}
const FSLOT = {hi: 'High slots', mid: 'Mid slots', lo: 'Low slots', rig: 'Rig slots', sub: 'Subsystems'};
function drawFits(f, ship, shipName) {
  const h = $('#fits'); if (!h || f.n < 3) return;
  const fitEft = (x, i) => { const by = s => (x.slots.find(z => z.slot === s)?.mods || []).flatMap(m => Array(m.q).fill(m.name)); return [`[${shipName}, Common fit ${i + 1}]`, ...by('lo'), '', ...by('mid'), '', ...by('hi'), '', ...by('rig'), '', ...by('sub')].join('\n').replace(/\n{3,}/g, '\n\n').trim(); };
  h.innerHTML = `<div class="fitsgrid">
   <div class="pn"><div class="ph">Most used modules<span class="sp"></span><span class="sub" style="text-transform:none;letter-spacing:0">from ${n0(f.n)} losses</span></div><div class="fmods">${f.slots.map(s => `<div><div class="fs">${FSLOT[s.slot]}</div>${s.mods.map(m => `<div class="fm">${im(pic.icon(m.id, 32), 24)}<span class="nm">${esc(m.name)}</span><span class="bar"><i style="width:${m.share}%"></i></span><b class="num">${m.share}%</b></div>`).join('')}</div>`).join('')}</div></div>
   <div class="pn"><div class="ph">Common fits</div>${f.fits.map((x, i) => `<div class="cfit"><div class="cfh"><b>Fit ${i + 1}</b><span class="sub">${x.n} loss${x.n > 1 ? 'es' : ''} · ${x.share}% · about ${isk(x.value)} ISK</span><span class="sp"></span><a class="btn" href="#/kill/${x.kill}">Example</a><button class="btn" type="button" data-eft="${i}">Copy EFT</button></div>
     <div class="cfm">${x.slots.map(s => `<div><span class="fs">${FSLOT[s.slot]}</span>${s.mods.map(m => `<span class="cm" title="${esc(m.name)}">${im(pic.icon(m.id, 32), 26, m.name)}${m.q > 1 ? `<i>${m.q}</i>` : ''}</span>`).join('')}</div>`).join('')}</div></div>`).join('') || '<p class="empty">Not enough losses yet.</p>'}</div></div>`;
  $$('[data-eft]', h).forEach(b => b.onclick = async () => { const t = fitEft(f.fits[+b.dataset.eft], +b.dataset.eft); try { await navigator.clipboard.writeText(t); b.textContent = 'Copied'; } catch (e) { prompt('Copy the fit:', t); } setTimeout(() => b.textContent = 'Copy EFT', 1600); });
}

/* ---------- add a killmail ---------- */
function viewAdd(q) {
  main().innerHTML = `<div class="wrap"><div class="khead"><div><h1>Add a killmail</h1><div class="sub">Paste an ESI killmail link (copied in game: right-click the mail › Copy External Kill Link), a zKillboard or EVE-KILL kill link, or a kill ID.</div></div></div>
   <div class="pn">${ME ? `<form class="form" id="addf"><label>Link or ID<input type="text" name="link" required value="${esc(q.get('link') || '')}" placeholder="https://esi.evetech.net/killmails/12345/abcdef…/"></label><div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap"><button class="btn pri" type="submit">Load killmail</button><span class="sub" id="amsg" role="status"></span></div></form>` : `<div class="form"><p style="margin:0">Log in to add killmails.</p>${ssoBtn()}</div>`}</div></div>`;
  const f = $('#addf'); if (!f) return;
  f.onsubmit = async e => { e.preventDefault(); $('#amsg').textContent = 'Fetching from ESI…'; try { const r = await post('add_kill', {link: f.link.value}); goTo('#/kill/' + r.id); } catch (x) { $('#amsg').textContent = x.message; } };
}
function viewLogin(what) {
  main().innerHTML = `<div class="wrap"><div class="khead"><div><h1>${what === 'corp' ? 'Your corp board' : 'Your board'}</h1><div class="sub">Log in with EVE Online to open ${what === 'corp' ? "your corporation's" : 'your personal'} killboard. ${esc(SITE)} only sees your character name and corporation, plus your killmails if you allow it. It never sees your password.</div></div></div><div class="pn cta">${ssoBtn()}</div></div>`;
}

/* ---------- site admin ---------- */
function updPanel(u, done = null) {
  const inst = u.installed || {};
  const short = s => s ? s.slice(0, 7) : '';
  if (!u.configured) return `<div class="ph">Updates</div><div class="st"><p style="margin:0">Not set up. Once Wrecklog is on GitHub, set <code>update_repo</code> to <code>owner/name</code> in src/config.php (Docker: <code>UPDATE_REPO</code> in .env). The site then checks every 6 hours and lists what changed since your last update.</p><p class="sub" style="margin:8px 0 0">Version ${esc(u.version)}${inst.sha ? ' · commit ' + short(inst.sha) : ''}</p></div>`;
  const busy = u.requested || u.running;
  const last = u.last;
  let state;
  const to = u.head && /^(\d+\.\d+\.\d+)/.exec(u.head.msg || '');
  if (busy) state = `Installing${to ? ' ' + to[1] : ''}…`;
  else if (u.error) state = 'Could not check';
  else if (u.available) state = u.ahead ? `${u.ahead} change${u.ahead > 1 ? 's' : ''} available` : 'Update available';
  else state = 'Up to date';
  // files the last update left because they were in use: not a new version, but they can be installed again from here
  const again = !busy && !u.available && last && last.ok && last.sha === inst.sha && last.stuck && last.stuck.length;
  const notes = [];
  if (last && last.ok && last.rebuild && u.docker) notes.push('The last update changed the Docker setup. On the server, in the wrecklog folder, run <code>docker compose up -d --build</code> to finish it.');
  if (last && last.ok && last.setup) notes.push(u.setupAuto && u.setupAuto.sha === last.sha && u.setupAuto.ok
    ? `The last update changed <code>windows\\setup.ps1</code>, so the server ran it again by itself ${ago(u.setupAuto.at)}. Its output is in <code>data\\logs\\setup.log</code>.`
    : u.setupAuto && u.setupAuto.sha === last.sha ? `The last update changed <code>windows\\setup.ps1</code>, and the server couldn't run it by itself (${esc(u.setupAuto.error || 'unknown error')}). Run it again on the server to finish it.`
    : 'The last update changed <code>windows\\setup.ps1</code>. The background jobs run it again by themselves within a minute.');
  if (last && last.ok && last.sha === inst.sha && last.stuck && last.stuck.length) notes.push(`${last.stuck.length} file${last.stuck.length > 1 ? 's were' : ' was'} in use and kept the old version: <code>${last.stuck.map(esc).join(', ')}</code>. They are installed again by themselves within a few minutes, or press Install them again.`);
  return `<div class="ph">Updates<span class="sp"></span><span style="text-transform:none;letter-spacing:0;font-weight:500">${esc(state)}</span></div><div class="st">
    <div class="grid2 g4"><div><b class="num">${inst.sha ? short(inst.sha) : 'zip'}</b><span>Installed${inst.at ? ' · ' + ago(inst.at) : ''}</span></div><div><b class="num">${u.head ? short(u.head.sha) : '—'}</b><span>Newest on GitHub${u.head ? ' · ' + tEVE(u.head.date).slice(0, 10) : ''}</span></div><div><b class="num">${esc(u.branch || '')}</b><span>${esc(u.repo || '')}</span></div><div><b class="num">${u.checked ? ago(u.checked) : 'never'}</b><span>Last checked</span></div></div>
    ${done && done.last && done.last.ok ? `<div class="updok" role="status"><span aria-hidden="true">✓</span><div><b>Wrecklog${done.to ? ' ' + esc(done.to) : ''} is installed</b><span class="sub">${n0(done.last.changed)} file${done.last.changed === 1 ? '' : 's'} changed${done.last.removed ? ', ' + n0(done.last.removed) + ' removed' : ''}. This page is still the old version until you reload.</span></div><button class="btn pri" type="button" data-reload2>Reload now</button></div>` : ''}
    ${busy ? `<div id="updprog" class="updprog" role="status" aria-live="polite">${updProgHTML({busy: true, requested: u.requested, running: u.running, prog: null, now: Date.now() / 1000})}</div>` : ''}
    ${u.error ? `<div class="flash err">${esc(u.error)}</div>` : ''}
    ${last && !last.ok ? `<div class="flash err">The last update failed: ${esc(last.error)}</div>` : ''}
    ${last && last.ok && !u.available ? `<p class="sub" style="margin:10px 0 0">Updated ${ago(last.at)}: ${last.changed} file${last.changed === 1 ? '' : 's'} changed${last.removed ? ', ' + last.removed + ' removed' : ''}.</p>` : ''}
    ${notes.map(n => `<div class="flash">${n}</div>`).join('')}
    ${u.available && !inst.sha ? `<p style="margin:10px 0 0">This copy was installed from a zip, so the changes since then can't be listed. Updating installs <b>${esc(u.head.msg || short(u.head.sha))}</b> and from then on every update shows its changes here.</p>` : ''}
    ${u.available && u.noCompare ? '<p class="sub" style="margin:10px 0 0">GitHub can\'t list the changes since your copy (the repository\'s history was rewritten), so updating installs the whole newest copy.</p>' : ''}
    ${u.commits && u.commits.length ? `<div class="ig" style="padding-left:0">Changes since your last update</div>${u.commits.map(c => `<div class="hrow" style="grid-template-columns:76px minmax(0,1fr) auto;gap:10px;padding-left:0"><code>${esc(c.sha)}</code><span>${esc(c.msg)}${c.by ? ` <span class="sub">· ${esc(c.by)}</span>` : ''}</span><span class="sub">${ago(c.date)}</span></div>`).join('')}${u.rebuild && u.docker ? '<p class="sub">These changes include the Docker setup: after updating, run <code>docker compose up -d --build</code> on the server.</p>' : ''}` : ''}
    <div class="extl" style="margin-top:12px"><button class="btn" type="button" data-upd="check"${busy ? ' disabled' : ''}>Check now</button>${u.available || again ? `<button class="btn pri" type="button" data-upd="apply"${busy ? ' disabled' : ''}>${busy ? 'Installing…' : again ? 'Install them again' : 'Update now'}</button>` : ''}<span class="sub" id="updm" role="status">${busy ? 'The background jobs pick this up within a minute.' : ''}</span></div>
    <p class="sub" style="margin:10px 0 0">Updates never touch your settings or data: <code>src/config.php</code>, <code>.env</code> and <code>data/</code> are left alone.</p></div>`;
}
function wireUpd() {
  $$('[data-reload2]').forEach(b => b.onclick = () => location.reload());
  $$('[data-upd]').forEach(b => b.onclick = async () => {
    b.disabled = true; $('#updm').textContent = b.dataset.upd === 'check' ? 'Asking GitHub…' : 'Queued…';
    try { await post('admin_update', {do: b.dataset.upd}); } catch (x) { $('#updm').textContent = x.message; b.disabled = false; return; }
    const d = await api('admin'); $('#updp').innerHTML = updPanel(d.update); wireUpd(); await loadMe();
    if (d.update.requested || d.update.running) pollUpd();
  });
}
/* the progress of an update being installed: one bar for the whole thing, and each step with its own percentage */
const UPD_STEP_L = [['queued', 'Waiting for the background job'], ['check', 'Checking GitHub'], ['download', 'Downloading'], ['unpack', 'Unpacking'], ['copy', 'Copying files'], ['install', 'Installing files'], ['finish', 'Finishing']];
function updProgHTML(st) {
  const p = st.prog || {step: st.running ? 'check' : 'queued', frac: 0, pct: 0, detail: ''};
  const cur = UPD_STEP_L.findIndex(([k]) => k === p.step), waited = st.requested ? Math.max(0, Math.round(st.now - st.requested)) : 0;
  const pct = p.step === 'queued' ? 0 : p.pct, quiet = p.at && st.now - p.at > 60 && p.step !== 'queued';
  const detail = p.step === 'queued' ? `Waiting for the background job to start it (it runs every minute): ${waited} s so far` : (p.detail || '');
  return `<div class="updbar-h"><b class="num">${pct.toFixed(0)}%</b><span>${esc(detail)}</span></div>
   <div class="pbar updpb${p.step === 'queued' ? ' wait' : ''}"><i style="width:${p.step === 'queued' ? Math.min(100, waited / 60 * 100) : pct}%"></i></div>
   <ol class="updsteps">${UPD_STEP_L.map(([k, l], i) => { const f = i < cur ? 1 : i === cur ? (k === 'queued' ? Math.min(.99, waited / 60) : p.frac || 0) : 0;
     return `<li class="${i < cur ? 'y' : i === cur ? 'on' : ''}"><span aria-hidden="true">${i < cur ? '✓' : i === cur ? '●' : '○'}</span>${l}<b class="num">${i < cur ? '100%' : i === cur ? Math.round(f * 100) + '%' : ''}</b></li>`; }).join('')}</ol>
   ${quiet ? `<p class="sub" style="margin:6px 0 0">No progress for ${st.now - p.at >= 120 ? Math.round((st.now - p.at) / 60) + ' minutes' : Math.round(st.now - p.at) + ' seconds'}. Antivirus scanning can hold a step up for a while.${st.running ? ` If the job stopped, it starts again by itself ${Math.max(0, Math.ceil((st.running + 600 - st.now) / 60))} minutes from now.` : ''} The <a href="#/admin/log">log</a> says more.</p>` : ''}`;
}
/* While an update installs, one poller keeps everything showing it in step: the bar along the top of every page, the
   progress block in Site admin › Updates and the Updates entry in the Site admin menu. */
let updWatchT = 0;
async function updWatch() {
  clearTimeout(updWatchT);
  let st; try { st = await api('admin_update_status'); } catch (e) { updWatchT = setTimeout(updWatch, 3000); return; }
  const p = st.prog || {}, pct = st.busy ? (p.step === 'queued' || !p.step ? 0 : Math.round(p.pct || 0)) : 100;
  const ub = $('#updbar'), el = $('#updprog'), chip = $('.bnav a[data-at="updates"]');
  if (st.busy) {
    if (ub && $('.ubp', ub)) { $('.ubp', ub).textContent = p.step === 'queued' || !p.step ? 'waiting for the background job' : `${pct}% · ${p.detail || ''}`; $('.ubbar i', ub).style.width = pct + '%'; }
    if (el) el.innerHTML = updProgHTML(st);
    if (chip) chip.innerHTML = `Updates <span class="chip">${pct}%</span>`;
    updWatchT = setTimeout(updWatch, 1000);
    return;
  }
  // finished (or failed): say so everywhere, and offer the reload that starts the new version in this browser
  const ok = st.last && st.last.ok;
  if (ub) { ub.hidden = false; ub.classList.toggle('bad', !ok); ub.innerHTML = ok
    ? `<div class="wrap"><span><b>Wrecklog${st.to ? ' ' + esc(st.to) : ''} is installed.</b> ${n0(st.last.changed)} file${st.last.changed === 1 ? '' : 's'} changed. Reload to use it.</span><button class="btn pri" type="button" data-reload>Reload now</button></div>`
    : `<div class="wrap"><span><b>The update didn't install.</b> ${esc(st.last ? st.last.error || '' : '')}</span><a class="btn" href="#/admin/updates">Details</a></div>`;
    const rb = $('[data-reload]', ub); if (rb) rb.onclick = () => location.reload(); }
  if (chip) chip.textContent = 'Updates';
  if ($('#updp')) { try { const d = await api('admin'); $('#updp').innerHTML = updPanel(d.update, st); wireUpd(); } catch (e) {} }
}
let updTimer = null;
function pollUpd() { updWatch(); }

/* Site admin › Backups: the nightly copies, where they are, and a button for one now */
function bkPanel(b) {
  if (!b) return '';
  const L = b.last, ok = b.list.filter(x => x.complete), newest = ok[0];
  const age = newest ? (Date.now() / 1000 - newest.at) : null;
  const state = !b.on ? 'Off' : b.asked ? 'Backing up within 15 minutes' : !newest ? 'No backup yet' : age < 36 * 3600 ? 'Up to date' : 'Overdue';
  return `<div class="ph">Backups<span class="sp"></span><span style="text-transform:none;letter-spacing:0;font-weight:500">${esc(state)}</span></div><div class="bpad">
   ${!b.on ? '<p class="sub">Off. Set <code>backups</code> to <code>true</code> in src/config.php to make one every night.</p>' : `
   <div class="grid2 g4"><div><b class="num">${newest ? ago(newest.at) : '–'}</b><span>Last backup</span></div><div><b class="num">${newest ? bytes(newest.size) : '–'}</b><span>Its size</span></div>
    <div><b class="num">${n0(ok.length)} of ${n0(b.keep)}</b><span>Kept</span></div><div><b class="num">${String(b.hour).padStart(2, '0')}:00</b><span>Every night, EVE time</span></div></div>
   ${L && !L.ok ? `<div class="flash err">The last backup failed: ${esc(L.error || '')}</div>` : ''}
   ${L && L.ok && L.note ? `<p class="sub">${esc(L.note)}</p>` : ''}
   <p class="sub" style="margin:12px 0 6px">Saved to <code>${esc(b.dir)}</code>${b.free ? ` · ${bytes(b.free)} free there` : ''}. Each backup holds a copy of the database taken while the site keeps running, your settings (they contain your secrets, so keep backups private) and boards' uploaded logos and backgrounds.${/[\\/]data[\\/]backups$/.test(b.dir) ? ' They\'re on the same drive as the site: to survive a failed drive, set <code>backup_dir</code> in src/config.php to a folder on another drive.' : ''}</p>
   <div class="extl"><button class="btn pri" type="button" id="bknow" ${b.asked ? 'disabled' : ''}>${b.asked ? 'Backup asked for' : 'Back up now'}</button><span class="sub" id="bkm" role="status">${b.asked ? 'The sync job makes it within 15 minutes.' : ''}</span></div>
   ${b.list.length ? `<div class="scroll" style="margin-top:12px"><table class="stack"><thead><tr><th>Backup</th><th>Made</th><th class="num">Size</th></tr></thead><tbody>${b.list.map(x => `<tr><td data-l="Backup"><code>${esc(x.name)}</code>${x.complete ? '' : ' <span class="sub">(unfinished)</span>'}</td><td data-l="Made">${tEVE(x.at)} · ${ago(x.at)}</td><td data-l="Size" class="num">${bytes(x.size)}</td></tr>`).join('')}</tbody></table></div>` : ''}
   <details style="margin-top:12px"><summary>Restoring a backup</summary><ol class="sub">
    <li>Stop the site and the background jobs (Windows: <code>Stop-Website Wrecklog; Get-ScheduledTask "Wrecklog*" | Disable-ScheduledTask</code>).</li>
    <li>Copy the backup's <code>database.sqlite</code> to <code>data\\wrecklog.sqlite</code>, and delete <code>wrecklog.sqlite-wal</code> and <code>wrecklog.sqlite-shm</code> next to it if they're there.</li>
    <li>Copy <code>config.php</code> back to <code>src\\</code>, and the <code>logos</code> and <code>backgrounds</code> folders back into <code>data\\</code>.</li>
    <li>Start everything again (<code>Get-ScheduledTask "Wrecklog*" | Enable-ScheduledTask; Start-Website Wrecklog</code>).</li></ol></details>`}
  </div>`;
}
/** How long the rest of the history import takes, in words: "3 days", "7 hours", "40 minutes". */
function histEta(secs) {
  const m = secs / 60, h = m / 60, d = h / 24;
  return d >= 2 ? `${Math.round(d)} days` : h >= 2 ? `${Math.round(h)} hours` : `${Math.max(1, Math.round(m))} minutes`;
}
function histPanel(h) {
  if (!h || !h.enabled) return `<div class="ph">Full history import</div><p class="sub" style="padding:12px 14px;margin:0">Off. Set <code>history_import</code> to <code>true</code> in src/config.php to import every killmail since ${'2007'}.</p>`;
  const pct = Math.min(100, h.days / h.totalDays * 100);
  const state = h.complete ? 'Complete' : h.paused ? 'Paused' : h.error ? 'Waiting to retry' : h.day ? 'Importing ' + h.day : 'Starting';
  return `<div class="ph">Full history import<span class="sp"></span><span style="text-transform:none;letter-spacing:0;font-weight:500">${esc(state)}</span></div>
   <div class="st"><div class="pbar" style="height:10px;margin-bottom:12px"><i style="width:${pct}%"></i></div>
    <div class="grid2 g4"><div><b class="num">${n0(h.kills)}</b><span>Killmails imported${h.expected ? ' of about ' + n0(h.expected) : ''}</span></div><div><b class="num">${n0(h.days)} / ${n0(h.totalDays)}</b><span>Days done</span></div><div><b class="num">${h.oldest ? esc(h.oldest) : '—'}</b><span>Covered back to</span></div><div><b class="num">${esc(h.from)}</b><span>Importing back to</span></div></div>
    ${h.error ? `<div class="flash err">${esc(h.error)}</div>` : ''}
    ${h.complete && h.audit ? histAudit(h) : ''}
    ${h.rate && !h.complete ? `<p class="hrate"><b class="num">${n0(Math.round(h.rate * 60))}</b> killmails a minute${h.expected > h.kills ? ` · about <b>${histEta((h.expected - h.kills) / h.rate)}</b> to go at this pace` : ''}</p>` : ''}
    <p class="sub" style="margin:12px 0">Every killmail from EVE Ref's daily archives, newest days first, read straight from each day's archive. Live kills keep arriving from zKillboard meanwhile. Imported kills are valued as zKillboard values them, at Jita prices on the day of the kill.</p>
    ${h.complete ? '' : `<div class="hfast"><div><b>${h.fast ? 'Fast import is on' : 'Fast import'}</b><p class="sub">${h.fast ? 'The history job works for 10 minutes at a time instead of about 40 seconds a minute, in bigger batches, with more memory for the database. Pages still load; saving something can take a moment longer while it runs.' : 'Let the history job work almost non-stop, in bigger batches, until the import is done. Pages still load; saving something can take a moment longer while it runs.'}</p></div>
     <button class="btn${h.fast ? '' : ' pri'}" type="button" data-hist="${h.fast ? 'steady' : 'fast'}">${h.fast ? 'Back to steady' : 'Import faster'}</button></div>`}
    <form class="extl" id="histf"><button class="btn" type="button" data-hist="${h.paused ? 'resume' : 'pause'}">${h.paused ? 'Resume' : 'Pause'}</button>
     <label class="sub" style="display:flex;gap:6px;align-items:center">Import back to <input type="date" name="from" min="2007-12-05" value="${esc(h.from)}" class="msel"></label><button class="btn" type="submit">Set</button><span class="sub" id="histm" role="status"></span></form></div>`;
}

/** Once the import is complete: the check for days with kills missing, and the days being imported again. */
function histAudit(h) {
  const a = h.audit;
  const where = a.done ? `All ${n0(a.checked)} days checked${a.doneAt ? ' ' + ago(a.doneAt) : ''}; the last 30 days are checked again every 6 hours.` : `Checking day by day against EVE Ref's counts: ${n0(a.checked)} days checked so far${a.at ? `, now at ${esc(a.at)}` : ''}.`;
  return `<div class="hfast"><div><b>Check for missing kills</b><p class="sub">${where} ${a.found ? `${n0(a.found)} day${a.found === 1 ? '' : 's'} came up short (about ${n0(a.short)} kills) and ${a.redo ? `${n0(a.redo)} ${a.redo === 1 ? 'is' : 'are'} waiting to be imported again` : 'have been imported again'}.` : 'No short days found.'}${a.recovered ? ` ${n0(a.recovered)} missing kills stored so far.` : ''}</p></div>
   <button class="btn" type="button" data-hist="recheck">Check everything again</button></div>`;
}

/* ---------- Site admin › Server: how the machine and the site are doing ---------- */
const bytes = v => v >= 1099511627776 ? (v / 1099511627776).toFixed(1) + ' TB' : v >= 1073741824 ? (v / 1073741824).toFixed(1) + ' GB' : v >= 1048576 ? Math.round(v / 1048576) + ' MB' : Math.round((v || 0) / 1024) + ' KB';
const dur = s => s >= 86400 ? Math.floor(s / 86400) + 'd ' + Math.floor(s % 86400 / 3600) + 'h' : s >= 3600 ? Math.floor(s / 3600) + 'h ' + Math.floor(s % 3600 / 60) + 'm' : Math.round(s / 60) + 'm';
/** A small chart: series of {v, c (colour), kind: 'line'|'bar'}, same length, against max. */
/* Server panel charts: hover (or focus and use the arrow keys) to read the values at any point */
const SRVC = {};
let srvcN = 0;
function srvChart(label, xs, series, max, fmt, foot, opts = {}) {
  const W = 480, H = 110, n = Math.max(1, xs.length), bw = W / n, id = 'sc' + (++srvcN);
  const y = v => H - 4 - Math.min(1, (v || 0) / (max || 1)) * (H - 10);
  let g = '';
  for (const s of series) {
    if (s.kind === 'bar') g += s.v.map((v, i) => v ? `<rect x="${(i * bw + bw * .15).toFixed(1)}" y="${y(v).toFixed(1)}" width="${(bw * .7).toFixed(1)}" height="${(H - 4 - y(v)).toFixed(1)}" fill="${s.c}" opacity=".8"/>` : '').join('');
    else { const pts = s.v.map((v, i) => v == null ? null : `${(i * bw + bw / 2).toFixed(1)},${y(v).toFixed(1)}`).filter(Boolean); if (pts.length > 1) g += `<polyline points="${pts.join(' ')}" fill="none" stroke="${s.c}" stroke-width="1.8" stroke-linejoin="round" vector-effect="non-scaling-stroke"/>`; }
  }
  SRVC[id] = {xs, series, fmt, n, step: opts.step || 3600};
  const last = series.map(s => { const v = [...s.v].reverse().find(x => x != null); return `<span><i style="background:${s.c}"></i>${esc(s.name)} <b class="num">${s.show != null ? esc(s.show) : v == null ? '–' : fmt(v, s)}</b></span>`; }).join('');
  return `<figure class="srvc" id="${id}" tabindex="0" aria-label="${esc(label)}: hover or use the arrow keys to read values"><figcaption>${esc(label)}${opts.live ? ' <span class="srvlive"><i></i>live</span>' : ''}</figcaption>
    <div class="srvcw"><svg viewBox="0 0 ${W} ${H}" preserveAspectRatio="none" role="img" aria-label="${esc(label)}">
    <line x1="0" y1="${H - 4}" x2="${W}" y2="${H - 4}" stroke="var(--ln)"/><line x1="0" y1="${y(max / 2)}" x2="${W}" y2="${y(max / 2)}" stroke="var(--ln)" stroke-dasharray="3 4"/>${g}</svg>
    <i class="srvx" hidden></i><div class="srvtip" role="status" hidden></div></div>
    <div class="srvl">${last}<span class="sub">${esc(foot)}</span></div></figure>`;
}
/* one set of listeners for every chart in the panel */
function srvTips(host) {
  if (host.dataset.tips) return; host.dataset.tips = '1';
  const show = (fig, i) => { const c = SRVC[fig.id]; if (!c) return; i = Math.max(0, Math.min(c.n - 1, i)); fig.dataset.i = i;
    const w = $('.srvcw', fig), x = $('.srvx', fig), tip = $('.srvtip', fig), t = c.xs[i];
    const when = t ? (c.step >= 3600 ? `${tEVE(t).slice(5, 10)} ${hm(t)}–${hm(t + c.step)}` : c.step >= 300 ? `${tEVE(t).slice(5, 10)} ${hm(t)}` : `${hm(t)}:${String(new Date(t * 1000).getUTCSeconds()).padStart(2, '0')}`) : '';
    tip.innerHTML = `<b>${when}</b>${c.series.map(s => `<span><i style="background:${s.c}"></i>${esc(s.name)} <b class="num">${s.v[i] == null ? '–' : s.tip ? s.tip(i) : c.fmt(s.v[i], s)}</b></span>`).join('')}`;
    const px = (i + .5) / c.n * w.clientWidth; x.style.left = px + 'px'; x.hidden = tip.hidden = false;
    tip.style.left = Math.min(Math.max(0, px - tip.offsetWidth / 2), w.clientWidth - tip.offsetWidth) + 'px'; };
  const hide = fig => { $('.srvx', fig).hidden = $('.srvtip', fig).hidden = true; delete fig.dataset.i; };
  host.srvShow = show;
  host.addEventListener('pointermove', e => { const fig = e.target.closest('.srvc'); if (!fig || !SRVC[fig.id]) return; const r = $('.srvcw', fig).getBoundingClientRect(); if (e.clientY > r.bottom) return; show(fig, Math.floor((e.clientX - r.left) / r.width * SRVC[fig.id].n)); });
  host.addEventListener('pointerout', e => { const fig = e.target.closest('.srvc'); if (fig && !fig.contains(e.relatedTarget)) hide(fig); });
  host.addEventListener('keydown', e => { const fig = e.target.closest('.srvc'); if (!fig || !SRVC[fig.id] || !['ArrowLeft', 'ArrowRight', 'Home', 'End', 'Escape'].includes(e.key)) return; e.preventDefault();
    if (e.key === 'Escape') return hide(fig); const n = SRVC[fig.id].n, i = fig.dataset.i == null ? n - 1 : +fig.dataset.i;
    show(fig, e.key === 'Home' ? 0 : e.key === 'End' ? n - 1 : i + (e.key === 'ArrowRight' ? 1 : -1)); });
  host.addEventListener('focusout', e => { const fig = e.target.closest('.srvc'); if (fig) hide(fig); });
}
function srvHTML(d) {
  const now = d.now || {}, S = d.samples || [], H = d.hours || [], last = H[H.length - 1] || {}, prev = H[H.length - 2] || {};
  const reqH = (last.n || 0) + 0, avg = last.avg ?? prev.avg, p95 = last.p95 ?? prev.p95;
  const memP = now.memT ? Math.round(now.memU / now.memT * 100) : null, diskP = now.diskT ? Math.round((1 - now.diskF / now.diskT) * 100) : null;
  // kills stored per hour, from the 5-minute samples
  const kh = []; for (let i = 1; i < S.length; i++) { const h = Math.floor(S[i].t / 3600) * 3600, dk = Math.max(0, (S[i].kills || 0) - (S[i - 1].kills || 0)); const b = kh.find(x => x.t === h); if (b) b.v += dk; else kh.push({t: h, v: dk}); }
  const tiles = [
    [now.cpu == null ? '–' : now.cpu + '%', `CPU${now.cores ? ' · ' + now.cores + ' cores' : ''}${now.load != null ? ' · load ' + now.load : ''}`, now.cpu > 85],
    [memP == null ? '–' : memP + '%', now.memT ? `Memory · ${bytes(now.memU)} of ${bytes(now.memT)}` : 'Memory', memP > 90],
    [now.diskF ? bytes(now.diskF) : '–', `Disk free${diskP != null ? ' · ' + diskP + '% used' : ''}`, now.diskT && now.diskF / now.diskT < .08],
    [bytes(d.db.db), `Database (${esc(d.db.driver)})${d.db.wal > 33554432 ? ' · log ' + bytes(d.db.wal) : ''}`, d.db.wal > 268435456],
    [avg == null ? '–' : avg + ' ms', `Average answer · 95% under ${p95 == null ? '–' : p95 + ' ms'}`, p95 > 1500],
    [now.up ? dur(now.up) : '–', 'Server up for']];
  return `<div class="ph">Server<span class="sp"></span><span class="sub" id="srvst" style="text-transform:none;letter-spacing:0">${now.t ? 'sampled ' + ago(now.t) : 'no sample yet: the feed job takes one every 5 minutes'} · ${n0(reqH)} requests this hour</span></div>
   <div class="skv srvk">${tiles.map(([v, l, bad], i) => `<div data-tile="${i}"${bad ? ' class="warn"' : ''}><b class="num">${v}</b><span>${l}</span></div>`).join('')}</div>
   <div class="srvg srvlv" id="srvlive"></div>
   <div class="srvg">
    ${srvChart('CPU and memory', S.map(x => x.t), [{name: 'CPU', v: S.map(x => x.cpu), c: 'var(--ac)'}, {name: 'Memory', v: S.map(x => x.memT ? Math.round(x.memU / x.memT * 100) : null), c: 'var(--gold)'}], 100, v => v + '%', 'every 5 minutes, last 24 hours', {step: 300})}
    ${srvChart('Requests and answer times', H.map(x => x.t), [{name: 'Requests', v: H.map(x => x.n), c: 'var(--acm)', kind: 'bar'}, {name: '95% under', show: p95 == null ? '–' : n0(p95) + ' ms', v: H.map(x => x.p95 == null ? null : x.p95 / Math.max(1, ...H.map(z => z.p95 || 0)) * Math.max(1, ...H.map(z => z.n))), c: 'var(--gold)', tip: i => H[i].p95 == null ? '–' : n0(H[i].p95) + ' ms'}],
      Math.max(1, ...H.map(x => x.n)), v => n0(v), `per hour; the line is the slowest 5% (top: ${n0(Math.max(0, ...H.map(z => z.p95 || 0)))} ms)`)}
    ${srvChart('Killmails stored', kh.map(x => x.t), [{name: 'Stored', v: kh.map(x => x.v), c: 'var(--kill)', kind: 'bar'}], Math.max(1, ...kh.map(x => x.v)), v => n0(v), `per hour · ${n0(now.kills || 0)} in all`)}
   </div>
   <div class="srvt">
    <div><div class="ig">Slowest requests, last hour</div>${d.actions.length ? `<div class="scroll"><table class="stack"><thead><tr><th>What</th><th class="num">Count</th><th class="num">Average</th><th class="num">95% under</th><th class="num">Slowest</th></tr></thead><tbody>
      ${d.actions.map(a => `<tr><td><code>${esc(a.what.replace(/^api:/, ''))}</code></td><td class="num">${n0(a.n)}</td><td class="num">${n0(a.avg)} ms</td><td class="num${a.p95 > 1500 ? ' bad' : ''}">${n0(a.p95)} ms</td><td class="num">${n0(a.max)} ms</td></tr>`).join('')}</tbody></table></div>` : '<p class="sub">No requests yet this hour.</p>'}
      ${(last.busy || prev.busy) ? `<p class="sub">${n0((last.busy || 0) + (prev.busy || 0))} page${(last.busy || 0) + (prev.busy || 0) === 1 ? '' : 's'} in the last two hours skipped saving a cache because a background job was writing; they didn't wait for it.</p>` : ''}
      ${(last.err || prev.err) ? `<p class="sub" style="color:var(--losst)">${n0((last.err || 0) + (prev.err || 0))} server errors in the last two hours: see the recent log below.</p>` : ''}</div>
    <div><div class="ig">Software</div>
      <p class="sub" style="margin:0">PHP ${esc(d.php.version)} on ${esc(d.php.os)}${d.php.opcache ? ` · OPcache ${d.php.opcache.on ? `on, ${d.php.opcache.hit}% hits, ${n0(d.php.opcache.scripts)} scripts` : 'off'}` : ' · OPcache not loaded'} · ${n0(d.db.queue)} mails waiting to load${d.db.pulls ? ` · ${n0(d.db.pulls)} histories loading` : ''}</p>
      ${d.slow.length ? `<div class="ig" style="margin-top:12px">Took over a second, last hour</div>${d.slow.map(x => `<div class="prow"><span class="sub" style="width:70px;flex:none">${ago(x.t)}</span><code style="flex:1">${esc(x.what.replace(/^api:/, ''))}</code><span class="num">${(x.ms / 1000).toFixed(1)} s</span></div>`).join('')}` : ''}</div>
   </div>`;
}
/* The panel's live part: the feed job reads the machine every 10 seconds while this is open, and the page asks for
   the readings every 5. The whole panel (24-hour charts, slow requests) is refreshed every minute */
let srvTimer = 0, srvLiveT = 0, srvFull = 0;
const srvRunAsked = {};   // Run now pressed (job: when), so the row says starting… until the job shows up
async function srvLoad() {
  clearTimeout(srvTimer);
  const el = $('#srvp'); if (!el) return;
  try { el.innerHTML = srvHTML(await api('admin_server')); srvFull = Date.now(); srvTips(el); } catch (e) { el.innerHTML = `<div class="ph">Server</div><p class="sub bpad">${esc(e.message)}</p>`; }
  srvLive();
}
async function srvLive() {
  clearTimeout(srvLiveT);
  const el = $('#srvp'); if (!el) return;
  if (document.hidden || !el.offsetParent) { srvLiveT = setTimeout(srvLive, 5000); return; }
  if (Date.now() - srvFull > 60000) return srvLoad();
  let d; try { d = await fetch('api.php?a=admin_live', {credentials: 'same-origin'}).then(r => r.ok ? r.json() : null); } catch (e) { d = null; }
  const box = $('#srvlive');
  if (d && box) {
    const L = d.live || [], R = d.reqs || [], cur = L[L.length - 1], fresh = cur && d.now - cur.t < 40;
    const reqs5 = R.reduce((a, x) => a + x.n, 0), withMs = R.filter(x => x.avg != null), avg = withMs.length ? Math.round(withMs.reduce((a, x) => a + x.avg * x.n, 0) / Math.max(1, withMs.reduce((a, x) => a + x.n, 0))) : null;
    const tile = (i, v, l, bad) => { const t = $(`[data-tile="${i}"]`, el); if (!t) return; if (v != null) $('b', t).textContent = v; if (l) $('span', t).textContent = l; t.classList.toggle('warn', !!bad); t.classList.add('tlv'); };
    if (fresh) { tile(0, cur.cpu == null ? '–' : cur.cpu + '%', null, cur.cpu > 85); if (cur.mem != null) tile(1, Math.round(cur.mem) + '%', cur.memT ? `Memory · ${bytes(cur.memU)} of ${bytes(cur.memT)}` : null, cur.mem > 90); if (cur.diskF) tile(2, bytes(cur.diskF)); }
    if (d.db && d.db.db) tile(3, bytes(d.db.db));
    // the setup checks' cron rows, kept live from the same readings: they turn green again as soon as a job runs
    if (d.jobs) $$('[data-cron]').forEach(row => {
      const t = d.jobs[row.dataset.cron], run = (d.jobs.run || {})[row.dataset.cron]; if (!t && !run) return;
      const ok = run || d.now - t < +row.dataset.within, chk = $('.chk', row);   // still running counts as running
      chk.className = 'chk ' + (ok ? 'y' : 'n'); chk.textContent = ok ? '✓' : '!';
      $('.sub', row).textContent = run ? `running for ${Math.max(1, Math.floor((d.now - run.start) / 60))} min` : new Date(t * 1000).toISOString().slice(0, 16).replace('T', ' ') + ' EVE';
    });
    if (avg != null) tile(4, avg + ' ms', `Average answer, last 5 minutes`, avg > 1500);
    const st = $('#srvst'); if (st) st.innerHTML = `<span class="srvlive"><i></i>live</span> ${fresh ? 'machine read ' + Math.max(0, d.now - cur.t) + ' s ago' : 'waiting for the feed job to read the machine (every 10 seconds while this is open)'} · ${n0(reqs5)} requests in the last 5 minutes${d.history.on && !d.history.done && d.history.rate ? ` · history import ${n0(Math.round(d.history.rate * 60))} a minute${d.history.fast ? ' (fast)' : ''}` : ''}`;
    // charts for the last minutes: keep the one with focus or a tooltip showing where it is
    const keep = box.querySelector('.srvc[data-i]'), ki = keep ? [keep.dataset.i, [...box.children].indexOf(keep)] : null;
    box.innerHTML = (L.length > 1 ? srvChart('Right now: CPU and memory', L.map(x => x.t), [{name: 'CPU', v: L.map(x => x.cpu), c: 'var(--ac)'}, {name: 'Memory', v: L.map(x => x.mem), c: 'var(--gold)'}], 100, v => Math.round(v) + '%', 'every 10 seconds, last 15 minutes', {step: 10, live: true})
        : `<figure class="srvc"><figcaption>Right now: CPU and memory <span class="srvlive"><i></i>live</span></figcaption><p class="sub">The first readings arrive within half a minute: the feed job reads the machine every 10 seconds while this panel is open.</p></figure>`)
      + srvChart('Right now: requests', R.map(x => x.t), [{name: 'Requests', v: R.map(x => x.n), c: 'var(--acm)', kind: 'bar'}, {name: 'Slowest', v: R.map(x => x.max ? x.max / Math.max(1, ...R.map(z => z.max)) * Math.max(1, ...R.map(z => z.n)) : null), c: 'var(--gold)', tip: i => R[i].max ? n0(R[i].max) + ' ms' : '–', show: R.length && Math.max(...R.map(z => z.max)) ? n0(Math.max(...R.map(z => z.max))) + ' ms' : '–'}],
        Math.max(1, ...R.map(x => x.n)), v => n0(v), 'every 10 seconds, last 5 minutes', {step: 10, live: true})
      + `<figure class="srvc srvjobs"><figcaption>Jobs <span class="srvlive"><i></i>live</span></figcaption>${[['Live feed' + (d.jobs.wire ? ` (${esc(d.jobs.wire)})` : ''), d.jobs.feed, 300, 'feed'], ['Sync', d.jobs.sync, 1800, 'sync'], ...(d.history.on ? [['History import', d.jobs.history, 300, 'history']] : []), ...((d.jobs.run || {}).front ? [['Front page builder', (d.jobs.run.front || {}).start, 600, 'front']] : []), ...((d.jobs.run || {}).warm ? [['Cache refresher', (d.jobs.run.warm || {}).start, 600, 'warm']] : []), ...((d.jobs.run || {}).wrapped ? [['Wrapped', (d.jobs.run.wrapped || {}).start, 1800, 'wrapped']] : []), ...((d.jobs.run || {}).backup ? [['Backup', (d.jobs.run.backup || {}).start, 6 * 3600, 'backup']] : [])].map(([n, t, every, key]) => {
          // running longer than it should (Site admin can stop it: the next job to start carries that out)
          const run = (d.jobs.run || {})[key], long = run && d.now - run.start > ((d.jobs.limit || {})[key] || 600);
          return `<div class="prow"><span class="chk ${t && d.now - t < every && !long ? 'y' : 'n'}" aria-hidden="true">${t && d.now - t < every && !long ? '✓' : '!'}</span><span style="flex:1">${n}${long ? ` <span class="sub">· running for ${ago(run.start).replace(/ ago$/, '')}</span>` : ''}</span>${long ? (run.stopping ? '<span class="sub">stopping…</span>' : `<button class="btn sm" data-jobstop="${key}">Stop</button>`) : `<span class="sub num">${t ? (d.now - t < 120 ? (d.now - t) + ' s ago' : ago(t)) : 'never'}</span>`}${!run && !(t && d.now - t < every) && ['feed', 'sync', 'history'].includes(key) ? (srvRunAsked[key] && Date.now() - srvRunAsked[key] < 90000 ? '<span class="sub">starting…</span>' : `<button class="btn sm" data-jobrun="${key}" title="Start it now, instead of waiting for its schedule">Run now</button>`) : ''}</div>`; }).join('')}
        <p class="sub" style="margin:8px 0 0">${n0(d.queue)} mails waiting to load${d.history.on && d.history.day ? ` · history import on ${esc(d.history.day)}, ${n0(d.history.kills)} imported` : ''}</p></figure>`;
    if (ki && el.srvShow) { const f = box.children[ki[1]]; if (f && SRVC[f.id]) el.srvShow(f, +ki[0]); }
  }
  srvLiveT = setTimeout(srvLive, 5000);
}
// Run now on a late job: the next job to start (within a minute) starts it, or the server straight away if none is running
document.addEventListener('click', async e => {
  const b = e.target.closest && e.target.closest('[data-jobrun]');
  if (!b) return;
  b.disabled = true; b.textContent = 'Starting…';
  try { await post('admin_job', {do: 'run', job: b.dataset.jobrun}); srvRunAsked[b.dataset.jobrun] = Date.now(); } catch (x) { b.textContent = x.message; }
});
document.addEventListener('click', async e => {
  const b = e.target.closest && e.target.closest('[data-jobstop]');
  if (!b) return;
  b.disabled = true; b.textContent = 'Stopping…';
  try { await post('admin_job', {do: 'stop', job: b.dataset.jobstop}); } catch (x) { b.textContent = x.message; }
});
const SATABS = [['', 'Overview'], ['boards', 'Boards and pilots'], ['look', 'Look'], ['sidebar', 'Sidebar'], ['supporters', 'Supporters'], ['access', 'Who can log in'], ['updates', 'Updates'], ['history', 'History import'], ['downtime', 'Downtime'], ['backups', 'Backups'], ['log', 'Log']];
/* Site admin › Downtime: take the site offline for the history import (or anything else), now or later */
function dtPanel(d) {
  if (!d) return '';
  const hm = t => new Date(t * 1000).toISOString().slice(0, 16).replace('T', ' ');
  const back = d.end ? `until ${hm(d.end)} EVE` : 'until the history import is complete';
  const state = d.down ? 'On' : d.planned ? 'Planned' : 'Off';
  const h = d.history;
  const now = new Date(Date.now() + 3600e3), iso = now.toISOString().slice(0, 13) + ':00';
  return `<div class="ph">Downtime<span class="sp"></span><span style="text-transform:none;letter-spacing:0;font-weight:500">${state}</span></div><div class="bpad">
   ${d.down || d.planned ? `<div class="flash${d.down ? '' : ' ok'}">${d.down ? `Down since ${hm(d.start)} EVE, ${back}.` : `Planned for ${hm(d.start)} EVE, ${back}. Every page shows a notice until then.`}${d.import ? ' The history import runs flat out meanwhile.' : ''}</div>
   ${d.down && d.import && h ? `<p class="sub">Reached ${esc(h.oldest || '–')} · ${n0(h.kills)} killmails · ${h.rate ? n0(Math.round(h.rate)) + ' a second' : '–'}${h.eta ? ' · about ' + histEta(h.eta) + ' to go' : ''}</p>` : ''}
   <div class="extl"><button class="btn pri" type="button" data-dt="end">${d.down ? 'End downtime now' : 'Cancel the downtime'}</button><a class="btn" href="./?downtime-preview" target="_blank" rel="noopener">See the maintenance page</a><span class="sub" id="dtm" role="status"></span></div>`
   : `<p class="sub" style="margin-top:0">Takes the killboard offline: visitors (and anything using the API) get a maintenance page with the import's progress, and nothing else runs for them. You still see the whole site while logged in as the owner. New kills keep arriving from zKillboard.</p>
   ${d.owner ? '' : '<div class="flash err">Set OWNER_ID first: only the site owner can take the site down, and only the owner gets past the maintenance page.</div>'}
   <form class="form" id="dtf" style="max-width:640px">
    <div class="radio"><label><input type="radio" name="when" value="now" checked><span><b>Now</b></span></label>
     <label><input type="radio" name="when" value="at"><span><b>Later</b>, at <input type="datetime-local" name="start" value="${iso}" class="msel" aria-label="Start, EVE time"> EVE</span></label></div>
    <label class="chk"><input type="checkbox" name="import" checked> Run the history import flat out while the site is down</label>
    <div class="radio"><label><input type="radio" name="until" value="done" checked><span><b>Until the import is complete</b><br><span class="hint">The site comes back by itself.</span></span></label>
     <label><input type="radio" name="until" value="at"><span><b>Until</b> <input type="datetime-local" name="end" class="msel" aria-label="End, EVE time"> EVE</span></label></div>
    <label>What the maintenance page says<span class="hint">Optional. Leave it empty for: we're importing every killmail since 2007 in one go.</span><textarea name="reason" rows="2" maxlength="400"></textarea></label>
    <div class="extl"><button class="btn pri" type="submit">Take the site down</button><a class="btn" href="./?downtime-preview" target="_blank" rel="noopener">Preview the page</a><span class="sub" id="dtm" role="status"></span></div>
   </form>
   <p class="sub">From the server you can also run <code>php cron/downtime.php on</code> (or <code>off</code>, or <code>status</code>).</p>`}
  </div>`;
}
function wireDt() {
  const p = $('#dtp'); if (!p) return;
  const show = () => location.reload();   // the notice under the header changes too
  const utc = v => v ? Math.floor(Date.parse(v + ':00Z') / 1000) : 0;
  $$('[data-dt]', p).forEach(b => b.onclick = async () => { if (!confirm(b.textContent + '?')) return; b.disabled = true; try { show(await post('admin_downtime', {do: b.dataset.dt})); } catch (x) { $('#dtm').textContent = x.message; b.disabled = false; } });
  const f = $('#dtf'); if (!f) return;
  f.onsubmit = async ev => { ev.preventDefault();
    const start = f.when.value === 'now' ? 0 : utc(f.start.value), end = f.until.value === 'at' ? utc(f.end.value) : null;
    if (f.when.value === 'at' && !start) { $('#dtm').textContent = 'Pick when it starts.'; return; }
    if (f.until.value === 'at' && !end) { $('#dtm').textContent = 'Pick when it ends.'; return; }
    if (!confirm(start ? 'Plan this downtime?' : 'Take the site down now? Visitors will see the maintenance page.')) return;
    $('#dtm').textContent = 'Saving…';
    try { show(await post('admin_downtime', {do: 'plan', start, end, reason: f.reason.value, import: f.import.checked})); } catch (x) { $('#dtm').textContent = x.message; } };
}
async function viewAdmin(tab = (HASH().match(/^#\/admin\/(\w+)/) || [])[1] || '') {
  if (!SATABS.some(([k]) => k === tab)) tab = '';
  main().innerHTML = '<div class="skel" role="status">Loading…</div>';
  let d;
  try { d = await api('admin'); } catch (e) {
    if (e.status !== 401) throw e;
    main().innerHTML = `<div class="wrap"><section class="gate pn"><h1>Site admin</h1><p>${esc(e.message)}</p><p class="sub">Log in with ${esc(ME ? ME.name : 'the site owner')} itself, not an alt.</p><p><a class="btn pri" href="login.php?next=${encodeURIComponent('#/admin')}">Log in again</a></p></section></div>`;
    return;
  }
  const c = d.counts, a = d.access;
  main().innerHTML = `<div class="wrap"><div class="khead"><div><h1>Site admin${ME && ME.waiting ? `<a class="admwait" href="#/admin/boards">${ME.waiting} board${ME.waiting > 1 ? 's' : ''} waiting</a>` : ''}</h1><div class="sub">How ${esc(SITE)} is running, its look, who can log in, and every board and pilot.</div></div></div>
   <div class="badm"><nav class="bnav" aria-label="Site admin">${SATABS.map(([k, l]) => `<a href="#/admin${k ? '/' + k : ''}" data-at="${k}"${k === tab ? ' aria-current="page"' : ''}>${l}${k === 'boards' && ME && ME.waiting ? ` <span class="chip">${ME.waiting}</span>` : ''}${k === 'updates' && d.update && d.update.available ? ' <span class="chip">New</span>' : ''}${k === '' && d.checks.some(x => !x.ok) ? ' <span class="chip l">!</span>' : ''}</a>`).join('')}</nav><div class="admb">
    <section class="admt" data-at="" ${tab === '' ? '' : 'hidden'}>
   <div class="skv"><div><b class="num">${n0(c.killmails)}</b><span>Killmails · ${n0(c.private)} private</span></div><div><b class="num">${n0(c.queue)}</b><span>Waiting to load</span></div><div><b class="num">${n0(c.boards)}</b><span>Boards</span></div><div><b class="num">${n0(c.users)}</b><span>Pilots logged in</span></div><div><b class="num">${c.dbMB ?? '—'} MB</b><span>Database</span></div><div><b class="num">${c.models} · ${c.modelMB} MB</b><span>3D models cached</span></div></div>
   <div class="pn srvp" id="srvp"><div class="ph">Server</div><p class="sub bpad">Loading…</p></div>
    <div style="margin-top:14px">    <div class="pn"><div class="ph">Setup checks</div>${d.checks.map(x => `<div class="prow"${x.cron ? ` data-cron="${x.cron}" data-within="${x.within}"` : ''}><span class="chk ${x.ok ? 'y' : 'n'}" aria-hidden="true">${x.ok ? '✓' : '!'}</span><span style="flex:1">${esc(x.name)}</span><span class="sub">${esc(x.info || '')}</span></div>`).join('')}
     ${d.checks.some(x => !x.ok) ? '<p class="sub" style="padding:8px 12px;margin:0">README.md explains each step. The cron checks turn green a minute after the jobs are set up.</p>' : ''}</div></div>
    </section>
    <section class="admt" data-at="boards" ${tab === 'boards' ? '' : 'hidden'}>
   <div class="pn" id="admsites"></div>
   <div class="pn" style="margin-top:14px"><div class="ph">Boards · ${d.boards.length}</div><div class="scroll"><table class="stack"><thead><tr><th>Board</th><th>Type</th><th>Visibility</th><th>Started by</th><th>History</th><th></th></tr></thead><tbody>
    ${d.boards.map(b => `<tr><td><a href="#/${b.kind}/${b.entity}">${esc(b.name)}</a>${b.discord ? ' <span class="chip">Discord</span>' : ''}</td><td>${b.kind === 'character' ? 'Pilot' : 'Corp'}</td><td>${b.visibility === 'public' ? 'Public' : 'Members only'}</td><td>${esc(b.by)}</td><td>${esc(b.backfill)}</td><td><div class="extl"><button class="btn" data-bf="${b.id}" type="button">Reload history</button><button class="btn dng" data-bd="${b.id}" type="button">Remove</button></div></td></tr>`).join('')}</tbody></table></div></div>
   <div class="pn" style="margin-top:14px"><div class="ph">Pilots · ${d.users.length}</div><div class="scroll"><table class="stack"><thead><tr><th>Pilot</th><th>Corporation</th><th>Alt of</th><th>Sync</th><th>Last login</th><th></th></tr></thead><tbody>
    ${d.users.map(u => `<tr><td><a href="#/character/${u.id}">${esc(u.name)}</a>${u.admin ? ` <span class="chip">${d.ownerLocked ? 'Site owner' : 'Admin'}</span>` : ''}</td><td>${esc(u.corp)}</td><td>${esc(u.main || '')}</td><td>${u.sync ? 'On' : '—'}</td><td>${u.last ? ago(u.last) : ''}</td><td>${d.ownerLocked || (ME && u.id === ME.id) ? '' : `<button class="btn" type="button" data-ua="${u.id}" data-do="${u.admin ? 'unadmin' : 'admin'}">${u.admin ? 'Remove admin' : 'Make admin'}</button>`}</td></tr>`).join('')}</tbody></table></div></div>
    </section>
    <section class="admt" data-at="look" ${tab === 'look' ? '' : 'hidden'}>
   <div id="admlook" class="admlook"></div>
    </section>
    <section class="admt" data-at="sidebar" ${tab === 'sidebar' ? '' : 'hidden'}>
   <div id="admside"><div class="pn"><div class="ph">Sidebar</div><p class="sub bpad">Loading…</p></div></div>
    </section>
    <section class="admt" data-at="supporters" ${tab === 'supporters' ? '' : 'hidden'}>
   <div id="supp"><div class="pn"><div class="ph">Supporters</div><p class="sub bpad">Loading…</p></div></div>
    </section>
    <section class="admt" data-at="access" ${tab === 'access' ? '' : 'hidden'}>
    <div class="pn"><div class="ph">Who can log in</div><form class="form" id="accf" style="max-width:none">
     <div class="radio"><label><input type="radio" name="mode" value="any" ${a.mode !== 'list' ? 'checked' : ''}><span><b>Anyone with an EVE account</b><br><span class="hint">Any pilot can log in and start a board.</span></span></label>
      <label><input type="radio" name="mode" value="list" ${a.mode === 'list' ? 'checked' : ''}><span><b>Only these corporations and alliances</b><br><span class="hint">Pilots outside them can still browse public boards. Linked alts of members are let in.</span></span></label></div>
     <label>Corporations and alliances<span class="hint">One per line. Exact names or IDs.</span><textarea name="list" rows="4">${esc(a.list.map(x => x.name).join('\n'))}</textarea></label>
     <div class="extl"><button class="btn pri" type="submit">Save</button><span class="sub" id="accm" role="status"></span></div></form></div>
    </section>
    <section class="admt" data-at="updates" ${tab === 'updates' ? '' : 'hidden'}>
   <div class="pn" id="updp">${updPanel(d.update)}</div>
    </section>
    <section class="admt" data-at="history" ${tab === 'history' ? '' : 'hidden'}>
   <div class="pn" id="histp">${histPanel(d.history)}</div>
    </section>
    <section class="admt" data-at="downtime" ${tab === 'downtime' ? '' : 'hidden'}>
   <div class="pn" id="dtp">${dtPanel(d.downtime)}</div>
    </section>
    <section class="admt" data-at="backups" ${tab === 'backups' ? '' : 'hidden'}>
   <div class="pn" id="bkp">${bkPanel(d.backup)}</div>
    </section>
    <section class="admt" data-at="log" ${tab === 'log' ? '' : 'hidden'}>
   <div class="pn"><div class="ph">Recent log</div><pre style="border:0;max-height:360px">${esc(d.log.join('\n') || 'Nothing logged yet.')}</pre></div>
   ${d.srvlog ? `<div class="pn"><div class="ph">Server log</div><p class="hint" style="margin:8px 14px 0">What the server did to stay quick, like starting the database's write-ahead log over. Kept for good, a file a month, in <code>${esc(d.srvlog.file)}</code>.</p><pre style="border:0;max-height:360px">${esc(d.srvlog.lines.join('\n') || 'Nothing yet this month.')}</pre></div>` : ''}
    </section>
   </div></div></div>`;
  // tabs switch in place (no reload); the address still says which, so a link or a reload lands on it
  $$('.bnav a[data-at]').forEach(a => a.onclick = e => { e.preventDefault(); const k = a.dataset.at;
    $$('.admt').forEach(x => { x.hidden = x.dataset.at !== k; }); $$('.bnav a').forEach(x => x === a ? x.setAttribute('aria-current', 'page') : x.removeAttribute('aria-current'));
    setUrl('#/admin' + (k ? '/' + k : ''), true, history.state); scrollTo(0, 0); if (k === '') srvLoad(); });
  srvLoad();
  $('#accf').onsubmit = async ev => {
    ev.preventDefault(); const f = ev.target; $('#accm').textContent = 'Saving…';
    try { const r = await post('admin_access', {mode: f.mode.value, list: f.list.value}); $('#accm').textContent = r.missed.length ? 'Saved. Not found: ' + r.missed.join(', ') : 'Saved.'; } catch (x) { $('#accm').textContent = x.message; }
  };
  wireUpd(); wireDt();
  if (d.update.requested || d.update.running) pollUpd();
  const bkb = $('#bknow');
  if (bkb) bkb.onclick = async () => { bkb.disabled = true; try { const r = await post('admin_backup', {do: 'now'}); $('#bkp').innerHTML = bkPanel(r.backup); } catch (x) { $('#bkm').textContent = x.message; bkb.disabled = false; } };
  const hf = $('#histf');
  if (hf) {
    $$('[data-hist]').forEach(b => b.onclick = async () => { await post('admin_history', {do: b.dataset.hist}); viewAdmin('history'); });
    hf.onsubmit = async ev => { ev.preventDefault(); try { await post('admin_history', {do: 'from', from: hf.from.value}); viewAdmin('history'); } catch (x) { $('#histm').textContent = x.message; } };
  }
  $$('[data-bf]').forEach(b => b.onclick = async () => { await post('admin_board', {board: +b.dataset.bf, do: 'backfill'}); b.textContent = 'Queued'; b.disabled = true; });
  $$('[data-bd]').forEach(b => b.onclick = async () => { if (!confirm('Remove this board and its notes? Killmails stay stored.')) return; await post('admin_board', {board: +b.dataset.bd, do: 'delete'}); viewAdmin(); });
  $$('[data-ua]').forEach(b => b.onclick = async () => { try { await post('admin_user', {user: +b.dataset.ua, do: b.dataset.do}); viewAdmin(); } catch (x) { alert(x.message); } });
  drawAdminSites().catch(() => {});
  api('admin_supporters').then(drawSupporters).catch(() => {});
  api('admin_side').then(drawSideAdmin).catch(() => {});
  api('admin_look').then(ld => { const h = $('#admlook'); if (!h) return; h.innerHTML = '<div class="khead2"><h2>Look of the main site</h2><span class="sub">Hosted boards choose their own in their admin panels.</span></div><div id="admicon"></div><div id="admlookx"></div>';
    iconEditor($('#admicon'), ld.icon, ld.iconSmall, ld.iconFrom);
    lookEditor($('#admlookx'), ld, body => post('admin_look', body), async data => (await post('admin_look', {upload: data})).look, (id, png) => post('admin_look', {cut: {id, data: png}})); }).catch(() => {});
}

/* Site admin › Sidebar: the links in the front page's sidebar. An empty address shows the link as "Coming soon". */
function drawSideAdmin(d) {
  const h = $('#admside'); if (!h) return;
  h.innerHTML = `<div class="pn"><div class="ph">Front page sidebar</div><form class="form bpad" id="sidef" style="max-width:none">
    <p class="hint">Links shown in the "More from us" box beside the kill feed. Leave an address empty to use the built-in one (Guides has none yet, so it shows as <i>Coming soon</i>); untick a link to hide it.</p>
    ${d.links.map(l => `<fieldset class="sidef"><legend><label class="ck"><input type="checkbox" name="show_${l.key}" ${l.show ? 'checked' : ''}> <b>${esc(l.label)}</b></label></legend>
      <label>Address<input name="url_${l.key}" type="url" inputmode="url" placeholder="https://…" value="${esc(l.url)}" autocomplete="off" spellcheck="false"></label></fieldset>`).join('')}
    <label class="ck"><input type="checkbox" name="activity" ${d.activity ? 'checked' : ''}> Show the "Current activity" box (pilots, corporations and kills in the last 7 days)</label>
    <div class="extl"><button class="btn pri" type="submit">Save</button><span class="sub" id="sidem" role="status"></span></div></form></div>`;
  $('#sidef').onsubmit = async ev => {
    ev.preventDefault(); const f = ev.target, links = {};
    d.links.forEach(l => { links[l.key] = {url: f['url_' + l.key].value.trim(), show: f['show_' + l.key].checked}; });
    $('#sidem').textContent = 'Saving…';
    try { const r = await post('admin_side', {links, activity: f.activity.checked}); drawSideAdmin(r); $('#sidem').textContent = 'Saved. Visitors see it within a minute.'; } catch (x) { $('#sidem').textContent = x.message; }
  };
}

/* Site admin › Supporters: who has unlocked the faction themes, the wallet donations are read from, and hand-made supporters */
function drawSupporters(d) {
  const h = $('#supp'); if (!h) return;
  const isk = v => n0(Math.round(v / 1e6)) + 'm', w = d.wallet, locked = Object.keys(d.themes).filter(k => !d.free.includes(k)).map(k => d.themes[k]);
  h.innerHTML = `<div class="pn"><div class="ph">How themes unlock</div><div class="bpad">
    <p>${d.free.map(k => esc(d.themes[k])).join(', ')} are free for everyone. ${locked.map(esc).join(', ')} unlock for pilots who give <b>${isk(d.isk)} ISK</b> in total to ${d.target ? `<b>${esc(d.target.name)}</b>` : 'your donation character'} in game, or whom you mark as supporters below. A gift from any character on a pilot's login unlocks them for all of its characters. You always have every theme.</p></div></div>
   <div class="pn"><div class="ph">Donation wallet</div><div class="bpad">
    ${w ? `<p>Reading donations to <b>${esc(w.name)}</b>${w.at ? `, last checked ${ago(w.at)}` : ''}. Wrecklog looks once an hour; EVE keeps 30 days of a wallet journal, and every donation seen is kept for good.</p>
      ${w.error ? `<p class="cwarn">${esc(w.error)}</p>` : ''}
      <div class="row"><button class="btn" type="button" data-sp="check">Check now</button><a class="btn" href="login.php?as=wallet">Connect a different character</a><button class="btn dng" type="button" data-sp="disconnect">Stop reading it</button><span class="msg" role="status"></span></div>`
    : `<p>Log in with the character players give ISK to, and allow Wrecklog to read its wallet. Donations are then picked up within the hour, and nobody has to unlock themes by hand.</p>
      <p class="hint">The site's EVE application (developers.eveonline.com) needs the <code>esi-wallet.read_character_wallet.v1</code> permission added first. You stay logged in here as yourself.</p>
      <div class="row"><a class="btn pri" href="login.php?as=wallet">Connect the donation wallet</a></div>`}
   </div></div>
   <div class="pn"><div class="ph">Supporters · ${d.supporters.filter(s => s.ok).length}</div>
    <form class="bpad" id="spadd"><div class="row"><input name="who" placeholder="Character name" aria-label="Character name" autocomplete="off" required><button class="btn pri" type="submit">Unlock every theme for them</button><span class="msg" role="status"></span></div><p class="hint">For a gift Wrecklog can't see, like one given before the wallet was connected.</p></form>
    ${d.supporters.length ? `<div class="scroll"><table class="stack"><thead><tr><th>Pilot</th><th>Given</th><th>Themes</th><th></th></tr></thead><tbody>
     ${d.supporters.map(s => `<tr><td data-l="Pilot"><a href="#/character/${s.id}">${esc(s.name)}</a></td><td data-l="Given" class="num">${s.isk ? isk(s.isk) + ' ISK' : '—'}</td><td data-l="Themes">${s.ok ? 'Unlocked' : `${isk(d.isk - s.isk)} ISK to go`}${s.grant ? ' <span class="chip">By you</span>' : ''}</td><td>${s.grant ? `<button class="btn" type="button" data-ug="${s.id}">Take back</button>` : ''}</td></tr>`).join('')}</tbody></table></div>`
    : '<p class="sub bpad">Nobody yet.</p>'}</div>
   ${d.recent.length ? `<div class="pn"><div class="ph">Latest donations</div><div class="scroll"><table class="stack"><thead><tr><th>When</th><th>From</th><th>ISK</th></tr></thead><tbody>
     ${d.recent.map(r => `<tr><td data-l="When">${ago(r.t)}</td><td data-l="From"><a href="#/character/${r.id}">${esc(r.name)}</a></td><td data-l="ISK" class="num">${n0(r.isk)}</td></tr>`).join('')}</tbody></table></div></div>` : ''}`;
  const run = async (body, m) => { if (m) m.textContent = 'Working…'; try { drawSupporters(await post('admin_supporters', body)); } catch (x) { if (m) m.textContent = x.message; else alert(x.message); } };
  $$('[data-sp]', h).forEach(b => b.onclick = () => { if (b.dataset.sp === 'disconnect' && !confirm('Stop reading donations? Supporters keep their themes.')) return; run({do: b.dataset.sp}, $('.msg', b.parentElement)); });
  $$('[data-ug]', h).forEach(b => b.onclick = () => run({do: 'ungrant', who: b.dataset.ug}));
  $('#spadd', h).onsubmit = e => { e.preventDefault(); run({do: 'grant', who: e.target.who.value}, $('.msg', e.target)); };
}

/* The main site's icon (Site admin): an uploaded picture, or Wrecklog's own wreck-with-loot. Shows at once in the header and the tab. */
const BICO_SVG = '<svg class="bico" width="40" height="40" viewBox="0 0 32 32" aria-hidden="true"><path d="M5 5h13l-2.5 4 3.5 2 1.5-3.5L27 10v17H5z" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linejoin="round"/><rect x="11" y="14" width="10" height="9" style="fill:var(--ac)"/></svg>';
const BICO_FAV = "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Cpath d='M5 5h13l-2.5 4 3.5 2 1.5-3.5L27 10v17H5z' fill='none' stroke='%23c8d0d7' stroke-width='2.4' stroke-linejoin='round'/%3E%3Crect x='11' y='14' width='10' height='9' fill='%235fb4d6'/%3E%3C/svg%3E";
function iconShow(url, small) {
  const b = $('.top .brand:not(.hb)'), old = b && $('.bico', b);
  if (old) old.outerHTML = url ? `<img class="bico${small ? ' px' : ''}" src="${esc(url)}" width="40" height="40" alt="">` : BICO_SVG;
  const f = document.querySelector('link[rel=icon]'); if (f) f.href = url || BICO_FAV;
  const a = document.querySelector('link[rel=apple-touch-icon]'); if (a) a.href = url || 'assets/icons/apple-180.png';
}
function iconEditor(host, url, small, from) {
  if (!host) return;
  const upl = from === 'upload';
  host.innerHTML = `<div class="pn icof"><div class="ph">Site icon</div><div class="bpad icorow">
    <span class="icoprev">${url ? `<img class="${small ? 'px' : ''}" src="${esc(url)}" width="64" height="64" alt="Your icon">` : BICO_SVG.replace('width="40" height="40"', 'width="64" height="64"')}</span>
    <div><p class="hint">Shown next to the site's name, in browser tabs and on phones' home screens. ${upl ? 'Your uploaded icon.' : from === 'repo' ? "This site's default icon, from <code>public/assets/icons/site-icon.png</code> in the code." : "Wrecklog's own: a wreck with loot in it."} PNG, JPEG or WebP, square, 12 to 1024 pixels, up to 1 MB. A transparent background looks best; small icons are kept sharp.</p>
    <div class="row"><label class="btn pri up">${upl ? 'Upload a different icon' : 'Upload an icon'}<input type="file" accept="image/png,image/jpeg,image/webp" hidden></label>${upl ? ` <button class="btn" type="button" data-icoreset>Remove the upload</button>` : ''} <span class="msg" role="status"></span></div></div></div></div>`;
  const m = $('.msg', host), done = r => { iconShow(r.icon, r.iconSmall); iconEditor(host, r.icon, r.iconSmall, r.iconFrom); $('.msg', host).textContent = 'Saved. Visitors see it now.'; };
  $('input[type=file]', host).onchange = e => { const file = e.target.files[0]; if (!file) return;
    if (file.size > 1048576) { m.textContent = 'That file is over 1 MB.'; return; }
    const rd = new FileReader(); rd.onload = async () => { m.textContent = 'Uploading…'; try { done(await post('admin_look', {icon: rd.result})); } catch (x) { m.textContent = x.message; } }; rd.readAsDataURL(file); };
  const r = $('[data-icoreset]', host); if (r) r.onclick = async () => { m.textContent = 'Saving…'; try { done(await post('admin_look', {icon: null})); } catch (x) { m.textContent = x.message; } };
}

/* ---------- watchlist ---------- */
async function viewWatch() {
  if (!ME) { main().innerHTML = `<div class="wrap"><div class="khead"><div><h1>Watchlist</h1><div class="sub">Log in to keep an eye on pilots, corporations and alliances. Everything they lose or kill is kept, and shows up here as it happens.</div></div></div><div class="pn cta">${ssoBtn()}</div></div>`; return; }
  main().innerHTML = '<div class="skel" role="status">Loading…</div>';
  const {list} = await api('watchlist');
  const card = w => `<div class="wcard"><a href="#/${w.kind}/${w.id}" class="wl">${im(pic[w.kind](w.id, 64), 48)}<div><div class="n">${esc(w.name)}</div><div class="s">${w.kind === 'character' ? esc(w.corp || 'Pilot') : KLBL[w.kind]}</div></div></a>
    <div class="s">${w.last ? `Seen ${ago(w.last.t)}${w.last.sys ? ` in <span style="color:${secC(w.last.sys.sec)}">${secT(w.last.sys.sec)}</span> ${esc(w.last.sys.name)}` : ''}` : 'No kills stored yet'}</div>
    <div class="wk"><span><b class="num" style="color:var(--kill)">${w.k7}</b> kills</span><span><b class="num" style="color:var(--loss)">${w.l7}</b> losses</span><span class="sub">7 days</span><button class="btn" type="button" data-unw="${w.kind}:${w.id}" aria-label="Stop watching ${esc(w.name)}">Remove</button></div></div>`;
  main().innerHTML = `<div class="wrap"><div class="khead"><div><h1>Watchlist</h1><div class="sub">Pilots, corporations and alliances you're keeping an eye on. Their kills are kept for good, and their recent history is pulled from zKillboard when you add them. Only you see this list.</div></div></div>
   ${list.length ? `<div class="wgrid">${list.map(card).join('')}</div><div id="wfeed" style="margin-top:14px"></div>` : `<div class="pn cta"><p>Nothing here yet. Open any pilot, corp or alliance (search at the top) and press <b>Watch</b>.</p></div>`}</div>`;
  $$('[data-unw]').forEach(b => b.onclick = async () => { const [kind, id] = b.dataset.unw.split(':'); await post('watch', {kind, id: +id, on: false}); viewWatch(); });
  if (list.length) $('.wgrid').insertAdjacentHTML('afterend', '<div id="walerts" style="margin-top:14px"></div>');
  if (list.length) $('#walerts').insertAdjacentHTML('beforebegin', '<div id="wpush" style="margin-top:14px"></div>'); else $('.wrap', main()).insertAdjacentHTML('beforeend', '<div id="wpush" style="margin-top:14px"></div>');
  drawPush().catch(() => {});
  if (list.length) api('alerts').then(drawAlerts).catch(() => {});
  if (list.length) killList($('#wfeed'), (before, f) => api('watch_feed', {before, f}).then(r => r.kills), {title: 'Activity', empty: 'No kills stored for your watchlist yet. History arrives within a few minutes of adding someone.'});
}

/* ---------- notifications on this phone or computer (web push, sent by Wrecklog itself) ---------- */
const b64uBytes = s => Uint8Array.from(atob(s.replace(/-/g, '+').replace(/_/g, '/') + '==='.slice((s.length + 3) % 4)), c => c.charCodeAt(0));
async function drawPush() {
  const h = $('#wpush'); if (!h) return;
  const ok = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
  const ios = /iP(hone|ad|od)/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  const app = matchMedia('(display-mode: standalone)').matches || navigator.standalone;
  let reg = null, sub = null, dev = null;
  if (ok) { reg = await navigator.serviceWorker.getRegistration(); sub = reg ? await reg.pushManager.getSubscription() : null; if (sub) { try { dev = (await api('push_get', {endpoint: sub.endpoint})).device; } catch (x) {} } }
  const on = !!(sub && dev), p = dev ? dev.prefs : {mine: true, corp: false, watch: true, kills: true, losses: true, min: 0};
  const note = !ok ? (ios && !app ? 'On iPhone and iPad, add Wrecklog to your Home Screen first (Share › Add to Home Screen), then open it from there and turn notifications on.' : 'This browser can\'t show notifications from websites.')
    : !reg ? 'Notifications need the site\'s secure (https) address.' : Notification.permission === 'denied' ? 'Notifications are blocked for this site. Allow them in your browser\'s site settings, then come back to this page.' : '';
  h.innerHTML = `<details class="pn alrt"${on ? '' : ' open'}><summary class="ph">Notifications on this device<span class="sp"></span><span class="sub" style="text-transform:none;letter-spacing:0">${on ? `On${dev.sent ? ` · ${n0(dev.sent)} sent${dev.lastSent ? ', last ' + ago(dev.lastSent) : ''}` : ''}` : 'Off'}</span></summary>
   <form class="form" id="pf" style="max-width:760px"><p class="sub" style="margin:0">A notification on this phone or computer when a kill or loss comes in, the way a chat app tells you about a message. Set up each device on its own.</p>
    ${note ? `<p class="flash" style="margin:0">${note}</p>` : `<fieldset class="pchk"><legend>Tell me about</legend><label class="ck"><input type="checkbox" name="mine"${p.mine ? ' checked' : ''}> ${esc(ME.name)}</label>${ME.corp ? `<label class="ck"><input type="checkbox" name="corp"${p.corp ? ' checked' : ''}> <span>${esc(ME.corp.name || 'My corporation')} <span class="sub">(the whole corp, can be busy)</span></span></label>` : ''}<label class="ck"><input type="checkbox" name="watch"${p.watch ? ' checked' : ''}> My watchlist</label></fieldset>
    <div class="alrow"><label>Only kills worth at least (ISK)<input type="number" name="min" min="0" step="1000000" value="${p.min || 0}"></label><label class="ck"><input type="checkbox" name="kills"${p.kills ? ' checked' : ''}> Kills</label><label class="ck"><input type="checkbox" name="losses"${p.losses ? ' checked' : ''}> Losses</label></div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center"><button class="btn pri" type="submit">${on ? 'Save' : 'Turn on for this device'}</button>${on ? '<button class="btn" type="button" id="ptest">Send a test</button><button class="btn" type="button" id="poff">Turn off</button>' : ''}<span class="sub" id="pmsg" role="status"></span></div>`}</form></details>`;
  const f = $('#pf'), msg = t => { if ($('#pmsg')) $('#pmsg').textContent = t; };
  if (note) return;
  f.onsubmit = async e => {
    e.preventDefault(); msg('Turning on…');
    try {
      if (Notification.permission !== 'granted' && await Notification.requestPermission() !== 'granted') { msg('Notifications weren\'t allowed, so nothing changed.'); return; }
      const s = sub || await reg.pushManager.subscribe({userVisibleOnly: true, applicationServerKey: b64uBytes((await api('push_key')).key)});
      await post('push_set', {sub: s.toJSON(), prefs: {mine: f.mine.checked, corp: !!(f.corp && f.corp.checked), watch: f.watch.checked, kills: f.kills.checked, losses: f.losses.checked, min: +f.min.value || 0}});
      const was = on; await drawPush(); $('#wpush details').open = true; msg(was ? 'Saved.' : 'On. New kills and losses will show up on this device.');
    } catch (x) { msg(x.message || 'Notifications could not be turned on.'); }
  };
  if ($('#ptest')) $('#ptest').onclick = async () => { msg('Sending…'); try { const r = await post('push_test', {endpoint: sub.endpoint}); msg(r.ok ? 'Sent. It should appear in a few seconds.' : 'The push service didn\'t accept it. Try turning off and on again.'); } catch (x) { msg(x.message); } };
  if ($('#poff')) $('#poff').onclick = async () => { try { await post('push_off', {endpoint: sub.endpoint}); await sub.unsubscribe(); } catch (x) {} await drawPush(); };
}
function drawAlerts(a) {
  const h = $('#walerts'); if (!h) return;
  h.innerHTML = `<details class="pn alrt"><summary class="ph">Discord alerts<span class="sp"></span><span class="sub" style="text-transform:none;letter-spacing:0">${a.webhook ? `On${a.sent ? ` · ${n0(a.sent)} sent${a.lastSent ? ', last ' + ago(a.lastSent) : ''}` : ''}` : 'Off'}</span></summary>
   <form class="form" id="alf" style="max-width:760px"><p class="sub" style="margin:0">Post every kill and loss of the people on your watchlist to a Discord channel, within a minute or two. In Discord: Server settings › Integrations › Webhooks › New webhook › Copy webhook URL.</p>
    <label>Webhook link<input type="url" name="webhook" value="${esc(a.webhook)}" placeholder="https://discord.com/api/webhooks/…" autocomplete="off"></label>
    <div class="alrow"><label>Only kills worth at least (ISK)<input type="number" name="min" min="0" step="1000000" value="${a.min || 0}"></label>
     <label class="ck"><input type="checkbox" name="kills"${a.kills ? ' checked' : ''}> Their kills</label><label class="ck"><input type="checkbox" name="losses"${a.losses ? ' checked' : ''}> Their losses</label></div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center"><button class="btn pri" type="submit">Save</button>${a.webhook ? '<button class="btn" type="button" id="altest">Send a test</button><button class="btn" type="button" id="aloff">Turn off</button>' : ''}<span class="sub" id="almsg" role="status"></span></div></form></details>`;
  const f = $('#alf'), msg = t => $('#almsg').textContent = t;
  f.onsubmit = async e => { e.preventDefault(); try { const r = await post('alerts_set', {webhook: f.webhook.value.trim(), min: +f.min.value || 0, kills: f.kills.checked, losses: f.losses.checked}); drawAlerts(r); $('#walerts details').open = true; $('#almsg').textContent = r.webhook ? 'Saved. New kills post from now on.' : 'Alerts are off.'; } catch (x) { msg(x.message); } };
  if ($('#altest')) $('#altest').onclick = async () => { msg('Sending…'); try { const r = await post('alerts_test', {}); msg(r.ok ? 'Sent. Check your channel.' : 'Discord did not accept it. Check the link.'); } catch (x) { msg(x.message); } };
  if ($('#aloff')) $('#aloff').onclick = async () => { try { drawAlerts(await post('alerts_set', {webhook: ''})); } catch (x) { msg(x.message); } };
}

/* ---------- search page ---------- */
async function viewSearch(q) {
  const term = (q.get('q') || '').trim();
  main().innerHTML = `<div class="wrap"><div class="khead"><div><h1>Search</h1><div class="sub">Pilots, corporations, alliances, ships, items and systems. Partial names work; anyone not seen here yet is found through zKillboard.</div></div></div>
   <form class="pn form" id="sform" style="max-width:none" role="search"><label>Name<input type="text" name="q" value="${esc(term)}" placeholder="At least 2 letters" autocomplete="off" autocapitalize="off" spellcheck="false" enterkeyhint="search" required minlength="2"></label><div><button class="btn pri" type="submit">Search</button></div></form><div id="sout" style="margin-top:14px"></div></div>`;
  $('#sform').onsubmit = ev => { ev.preventDefault(); goTo('#/search?q=' + encodeURIComponent(ev.target.q.value.trim())); };
  if (!term) return;
  $('#sout').innerHTML = '<p class="empty">Searching…</p>';
  const {results} = await api('search', {q: term, full: 1});
  const groups = [['character', 'Pilots'], ['corporation', 'Corporations'], ['alliance', 'Alliances'], ['ship', 'Ships'], ['item', 'Items'], ['system', 'Systems']];
  const row = r => `<a class="trow" href="#/${r.cat}/${r.id}"><span></span>${r.cat === 'system' ? '<span></span>' : im(r.cat === 'ship' || r.cat === 'item' ? pic.icon(r.id, 64) : pic[r.cat](r.id, 64), 32)}<span class="nm">${esc(r.name)}</span><span class="r">${r.cat === 'character' || r.cat === 'corporation' || r.cat === 'alliance' ? 'Intel ›' : ''}</span></a>`;
  $('#sout').innerHTML = results.length ? `<div class="tgrid">${groups.map(([c, l]) => { const rs = results.filter(r => r.cat === c); return rs.length ? `<div class="pn"><div class="ph">${l} · ${rs.length}</div>${rs.map(row).join('')}</div>` : ''; }).join('')}</div>` : '<div class="pn"><p class="empty">No matches. Check the spelling, or paste the exact in-game name.</p></div>';
}

/* ---------- account area ---------- */
function drawAcct() {
  const a = $('#acct');
  const ub = $('#updbar');
  if (ub) {
    const u = ME && ME.update;
    ub.hidden = !(u && u.available);
    if (u && u.available) ub.innerHTML = `<div class="wrap"><span><b>${u.to ? `Wrecklog ${esc(u.to)} is available` : 'Wrecklog update available'}</b>${u.ahead ? ` · ${u.ahead} change${u.ahead > 1 ? 's' : ''} since your last update` : ''}</span><a class="btn" href="#/admin/updates">Review</a></div>`;
    if (u && u.requested) { ub.hidden = false; ub.innerHTML = `<div class="wrap"><span><b>Installing Wrecklog${u.to ? ' ' + esc(u.to) : ''}…</b> <span class="ubp">starting</span></span><span class="pbar ubbar"><i style="width:0"></i></span><a class="btn" href="#/admin/updates">Details</a></div>`; updWatch(); }
  }
  const fv = $('#ver'); if (fv) fv.textContent = VERSION ? `Wrecklog ${VERSION}${COMMIT ? ' · ' + COMMIT : ''}` : '';
  $('#nav-me').hidden = !ME; $('#nav-watch').hidden = !ME; $('#nav-corp').hidden = true;
  const gk = $('#nav-getkb'); if (gk) gk.hidden = !HOSTED_ON || !!HOSTED || !!ME;
  if (HOSTED) { drawBoardAcct(a); return; }
  if (!ME) { a.innerHTML = ssoBtn() + (SSO ? `<a class="btn slog" href="${loginHref()}">Log in</a>` : ''); return; }
  a.innerHTML = `<div class="menu"><button class="who btn" type="button" aria-expanded="false" style="padding:0 8px 0 0;min-height:40px">${im(pic.character(ME.id, 64), 34)}<span style="text-align:left"><span class="n" style="display:block">${esc(ME.name)}</span><span class="m">${esc(ME.corp?.name || '')}</span></span></button>
   <div hidden><div class="mhead"><b>${esc(ME.name)}</b><span>${esc(ME.corp?.name || '')}</span></div><a href="#/me">My board${ME.alts ? ` · ${ME.alts + 1} characters` : ''}</a><a href="#/character/${ME.id}">${esc(ME.name)}'s page</a>${ME.corp && ME.corp.id >= 98000000 ? `<a href="#/corporation/${ME.corp.id}">Corp board</a>` : ''}${(ME.corps || []).filter(c => c.id !== ME.corp?.id).map(c => `<a href="#/corporation/${c.id}">${esc(c.name)}</a>`).join('')}${HOSTED_ON ? '<a href="#/getkb">Get a killboard</a>' : ''}<a href="#/watch">Watchlist</a><a href="#/campaigns">Campaigns</a><a href="#/me/characters">Characters</a><a href="#/add">Add a killmail</a>${ME.admin ? `<a href="#/admin">Site admin${ME.waiting ? ` <span class="admwait">${ME.waiting} waiting</span>` : ''}</a>` : ''}<div class="sep"></div>
   <a href="login.php?as=pilot">${ME.sync ? 'Killmail sync is on' : 'Allow killmail sync'}</a><a href="login.php?as=director">Director: sync corp killmails</a><a href="login.php?alt=1">Add a character</a><div class="sep"></div>
   <form method="post" action="logout.php"><input type="hidden" name="csrf" value="${esc(CSRF)}"><button type="submit">Log out</button></form></div></div>`;
  const btn = $('.menu > button', a), box = $('.menu > div', a);
  btn.onclick = e => { e.stopPropagation(); box.hidden = !box.hidden; btn.setAttribute('aria-expanded', !box.hidden); };
  document.addEventListener('click', e => { if (!a.contains(e.target)) { box.hidden = true; btn.setAttribute('aria-expanded', false); } });
  box.addEventListener('click', e => { if (e.target.closest('a')) box.hidden = true; });
}
async function loadMe() {
  try { const m = await api('me'); ME = m.user; CSRF = m.csrf; SITE = (HOSTED ? HOSTED.name : m.site) || 'Wrecklog'; SSO = m.sso; HOSTED_ON = !!m.hostedOn; BME = m.viewer || null; VERSION = m.version || ''; COMMIT = m.commit || ''; MYTH = m.themes || null; if (MYTH) { Object.assign(THEME_FONT, MYTH.fonts || {}); MYTH.siteTheme = HOSTED ? HOSTED.theme : m.theme; MYTH.siteScene = m.siteScene; } } catch (e) { ME = null; }
  drawAcct();
}

/* ---------- search ----------
   computers: a dropdown under the box. Phones (1.60.2): a magnifier in the header opens search over the whole screen,
   with big rows, the keyboard's Search key going to every result, and Cancel to close it. */
{
  const inp = $('#sq'), box = $('#sres'), html = document.documentElement, phone = matchMedia('(max-width:600px)');
  let t = null, rows = [], on = -1, seq = 0, busy = false;
  const CAT = {character: 'Pilot', corporation: 'Corporation', alliance: 'Alliance', ship: 'Ship', item: 'Item', system: 'System'};
  const isOpen = () => html.classList.contains('sopen');
  const ph = inp.placeholder;
  const open = () => { html.classList.add('sopen'); inp.placeholder = 'Name of a pilot, corp, ship…'; inp.focus(); draw(); };
  const close = () => { html.classList.remove('sopen'); inp.placeholder = ph; box.hidden = true; inp.value = ''; rows = []; on = -1; inp.blur(); };
  const all = q => goTo('#/search?q=' + encodeURIComponent(q));
  const go = r => { close(); goTo(`#/${r.cat}/${r.id}`); };
  const draw = () => {
    const q = inp.value.trim();
    if (q.length < 2) { if (isOpen()) { box.innerHTML = '<p class="empty shint">Pilots, corporations, alliances, ships, items and systems. Type two letters or more.</p>'; box.hidden = false; } else box.hidden = true; return; }
    const list = rows.map((r, i) => `<a href="#/${r.cat}/${r.id}" class="${i === on ? 'on' : ''}">${r.cat === 'ship' || r.cat === 'item' ? im(pic.icon(r.id, 64), 32) : r.cat === 'system' ? '<span class="sic"></span>' : im(pic[r.cat](r.id, 64), 32)}<span class="n">${esc(r.name)}</span><span class="c">${CAT[r.cat] || esc(r.cat)}</span></a>`).join('');
    box.innerHTML = (rows.length ? list : `<p class="empty" style="margin:0">${busy ? 'Searching…' : 'No matches yet.'}</p>`) + `<a class="sall" href="#/search?q=${encodeURIComponent(q)}">See all results for “${esc(q)}”${rows.length ? '' : ', zKillboard included'}</a>`;
    box.hidden = false;
  };
  inp.addEventListener('input', () => {
    clearTimeout(t); const q = inp.value.trim(); ++seq;
    if (q.length < 2) { rows = []; busy = false; draw(); return; }
    busy = true; if (!rows.length) draw();
    t = setTimeout(async () => { const my = ++seq; try { const r = await api('search', {q}); if (my !== seq) return; rows = r.results; on = -1; busy = false; draw(); } catch (e) { if (my === seq) { busy = false; draw(); } } }, 220);
  });
  inp.addEventListener('focus', () => { if (inp.value.trim().length >= 2) draw(); });
  inp.addEventListener('keydown', e => {
    if (e.key === 'Enter' && (box.hidden || on < 0) && inp.value.trim().length >= 2) { const q = inp.value.trim(); close(); all(q); e.preventDefault(); return; }
    if (e.key === 'Escape') { if (isOpen()) close(); else box.hidden = true; return; }
    if (box.hidden) return; if (e.key === 'ArrowDown') { on = Math.min(rows.length - 1, on + 1); draw(); e.preventDefault(); } else if (e.key === 'ArrowUp') { on = Math.max(0, on - 1); draw(); e.preventDefault(); } else if (e.key === 'Enter' && on >= 0 && rows[on]) { go(rows[on]); e.preventDefault(); } });
  box.addEventListener('click', e => { if (e.target.closest('a')) close(); });
  $('.sbtn').addEventListener('click', open);
  $('.scx').addEventListener('click', close);
  document.addEventListener('click', e => { if (!e.target.closest('.srch') && !e.target.closest('.sbtn')) box.hidden = true; });
  // turning a phone sideways past the breakpoint: no full-screen search left behind
  phone.addEventListener('change', () => { if (!phone.matches && isOpen()) { html.classList.remove('sopen'); inp.blur(); } });
  window.openSearch = () => phone.matches ? open() : inp.focus();
}

/* ---------- router ---------- */
let lastPath = null;
/* a thin bar along the top while a page is on its way: shown only if it takes more than a moment */
const ldBar = (() => { const b = document.createElement('div'); b.id = 'ldbar'; b.setAttribute('aria-hidden', 'true'); document.body.prepend(b); return b; })();
let ldT = 0, ldN = 0;
function ldStart() { const n = ++ldN; clearTimeout(ldT); ldT = setTimeout(() => { if (n === ldN) ldBar.className = 'on'; }, 120); return n; }
function ldDone(n) { if (n !== ldN) return; clearTimeout(ldT); if (ldBar.className === 'on') { ldBar.className = 'done'; setTimeout(() => { if (n === ldN) ldBar.className = ''; }, 350); } }
async function route() {
  const ld = ldStart();
  try { await routeGo(); } finally { ldDone(ld); }
}
async function routeGo() {
  const raw = ROUTE().replace(/^\/?/, ''), [path, qs] = raw.split('?'), q = new URLSearchParams(qs || ''), p = path.split('/').filter(Boolean);
  const S = sv(); if (S) S.setActive(false);
  if (p[0] !== 'kill') cur = null;
  const v = p[0] || 'front';
  $$('.nav a').forEach(a => a.toggleAttribute('aria-current', false));
  const navOn = v === 'campaign' ? 'campaigns' : v === 'battle' || v === 'wars' || v === 'war' ? 'battles' : v === 'kill' || v === 'front' ? 'front' : (v === 'corporation' && ME && ME.corp && +p[1] === ME.corp.id) ? 'corp' : v;
  $$(`.nav a[data-v="${navOn}"]`).forEach(a => a.setAttribute('aria-current', 'page'));
  if (v !== 'front') clearInterval(livePoll);
  // pages for one thing take its number: anything else in the address is a typo or someone poking, so say so plainly
  const numId = {kill: 1, character: 1, corporation: 1, alliance: 1, war: 1, item: 1, system: 1, ship: 1, region: 1, campaign: 1}[v];
  if (numId && !(v === 'campaign' && p[1] === 'new') && !/^\d{1,12}$/.test(p[1] || '')) { main().innerHTML = badAddr(); document.title = 'Not found · ' + SITE; return; }
  try {
    if (v === 'front') await viewFront();
    else if (v === 'kill') await viewKill(p[1]);
    else if (['character', 'corporation', 'alliance'].includes(v)) await viewEntity(v, +p[1], p[2]);
    else if (v === 'kills') viewExplore(q);
    else if (v === 'ranks') await viewRanks(q);
    else if (v === 'compare') await viewCompare(q);
    else if (v === 'wars') await viewWars(q);
    else if (v === 'war') await viewWar(+p[1]);
    else if (v === 'campaigns') await viewCampaigns();
    else if (v === 'campaign') { if (p[1] === 'new') await viewCampaignForm(0); else if (p[2] === 'edit') await viewCampaignForm(+p[1]); else await viewCampaign(+p[1]); }
    else if (v === 'battles') await viewBattles(q);
    else if (v === 'scan') await viewScan(p[1]);
    else if (v === 'item') await viewItem(p[1]);
    else if (v === 'battle') await viewBattle(p[1], q);
    else if (v === 'system' || v === 'ship' || v === 'region') await viewWhere(v, +p[1]);
    else if (v === 'add') viewAdd(q);
    else if (v === 'admin') await (HOSTED ? viewBoardAdmin(p[1]) : viewAdmin(p[1] || ''));
    else if (v === 'report') { if (['character', 'corporation', 'alliance'].includes(p[1])) await viewReport(p[1], +p[2], p[3] || thisMonth()); else if (HOSTED) await viewReport(null, 0, p[1] || thisMonth()); else { goTo('#/', true); return; } }
    else if (v === 'wrapped') { if (p[1] === 'eve') { await viewEveWrapped(+p[2] || wrapYear()); restoreScroll(); document.title = `${+p[2] || wrapYear()} Wrapped · ${SITE}`; lastPath = path; return; } if (!p[1] && wrapEveWeek()) { try { await viewEveWrapped(wrapYear()); restoreScroll(); document.title = `${wrapYear()} Wrapped · ${SITE}`; lastPath = path; return; } catch (e) { /* not ready: their own */ } } if (!p[1] || p[1] === 'me') { const me = ME || BME; if (me) goTo(`#/wrapped/${me.id}/${+p[2] || wrapYear()}`, true); else wrapLogin(+p[2] || wrapYear()); return; } if (!/^\d{1,12}$/.test(p[1] || '')) { goTo('#/', true); return; } await viewWrapped(+p[1], +p[2] || wrapYear()); }
    else if (v === 'getkb') { if (HOSTED) { location.href = HOSTED.main + '/#/getkb'; return; } await viewGetKb(); }
    else if (v === 'watch') await viewWatch();
    else if (v === 'search') await viewSearch(q);
    else if (v === 'me') { if (ME) await viewEntity('account', ME.id, p[1]); else viewLogin('me'); }
    else if (v === 'corp') { if (ME && ME.corp) goTo(`#/corporation/${ME.corp.id}`, true); else viewLogin('corp'); return; }
    else { goTo('#/', true); return; }
  } catch (e) { main().innerHTML = HOSTED && e.status === 403 && /members only/i.test(e.message) ? membersGate() : errBox(e); }
  restoreScroll();
  document.title = (document.querySelector('h1')?.textContent || '').trim() + ' · ' + SITE;
  // a new page (not a filter or tab on the same one): move focus to its heading, so screen readers announce it and
  // keyboard users carry on from the top of the content instead of the link they pressed in the old page
  const ae = document.activeElement;
  if (lastPath !== null && path !== lastPath && !(ae && ae.matches('input,select,textarea,[contenteditable]'))) { const h1 = main().querySelector('h1'); if (h1) { h1.tabIndex = -1; h1.focus({preventScroll: true}); } }
  lastPath = path;
  if (canShare()) for (const id of ['clink', 'elink', 'b-brlink', 'b-link', 'rshare']) { const b = $('#' + id); if (b && /copy/i.test(b.textContent)) b.textContent = 'Share'; }
}
const badAddr = () => `<div class="wrap"><div class="khead"><div><h1>Not found</h1><div class="sub">There's nothing at this address. Pages for a kill, pilot, corporation, ship or system end in its number, like #/kill/123456789.</div></div></div><p><a class="btn pri" href="#/">Back to the latest kills</a></p></div>`;
/* ---------- item pages: how often something is lost, and where ---------- */
async function viewItem(id) {
  main().innerHTML = '<div class="skel" role="status">Loading the item…</div>';
  let d; try { d = await api('item', {id}); } catch (e) { main().innerHTML = errBox(e); return; }
  if (d.cat === 6) { goTo('#/ship/' + d.id, true); return; }
  const a = d.all, both = a.destroyed + a.dropped, max = Math.max(1, ...d.months.map(m => m.destroyed + m.dropped));
  const mon = m => new Date(m.month + '-01T00:00:00Z').toLocaleDateString(LOC, {month: 'short', timeZone: 'UTC'});
  main().innerHTML = `<div class="wrap"><div class="khead ihead"><div class="ihi">${im(pic.icon(d.id, 64), 64, d.name)}</div><div><h1>${esc(d.name)}</h1><div class="sub">${esc(d.group)}${d.price ? ` · about ${isk(d.price)} ISK each in Jita` : ''}</div></div></div>
   <div class="istat">
    <div><b class="num">${n0(a.kills)}</b><span>kills it was lost on</span></div>
    <div><b class="num" style="color:var(--losst)">${n0(a.destroyed)}</b><span>destroyed · ${isk(a.iskDestroyed)} ISK</span></div>
    <div><b class="num" style="color:var(--killt)">${n0(a.dropped)}</b><span>dropped · ${isk(a.iskDropped)} ISK</span></div>
    <div><b class="num">${both ? Math.round(a.dropped / both * 100) + '%' : '–'}</b><span>drop rate</span></div></div>
   ${d.ready.ready ? '' : `<p class="flash" style="margin:0 0 14px">Still counting this item on kills stored before item pages existed (${d.ready.pct}% done), so these numbers are growing.</p>`}
   <div class="igrid"><div class="pn"><div class="ph">Last 12 months<span class="sp"></span><span class="sub ilg"><i class="x"></i>Destroyed <i class="o"></i>Dropped</span></div>
     <div class="ibars" role="img" aria-label="Destroyed and dropped, month by month">${d.months.map(m => `<div class="ib" title="${mon(m)}: ${n0(m.destroyed)} destroyed, ${n0(m.dropped)} dropped"><div class="ibs"><i class="o" style="height:${m.dropped / max * 100}%"></i><i class="x" style="height:${m.destroyed / max * 100}%"></i></div><span>${mon(m)}</span></div>`).join('')}</div></div>
    <div class="pn"><div class="ph">Fitted on</div>${d.hulls.length ? d.hulls.map(h => `<a class="fcr" href="#/ship/${h.id}">${im(pic.icon(h.id, 32), 24)}<span class="nm">${esc(h.name)}</span><span class="sub num">${h.n}</span></a>`).join('') + `<p class="sub" style="margin:0;padding:8px 14px">From the newest ${n0(d.sample)} kills stored here.</p>` : '<p class="empty">Not fitted on any of the newest kills.</p>'}</div></div>
   <div class="pn" style="margin-top:14px"><div class="ph">Recent kills with ${esc(d.name)}</div><div class="kl">${d.kills.length ? d.kills.map(krow).join('') : '<p class="empty">None among the newest kills stored here.</p>'}</div></div></div>`;
}
/* ---------- scan: paste local chat or D-Scan ---------- */
async function viewScan(id) {
  main().innerHTML = `<div class="wrap"><div class="khead"><div><h1>Scan</h1><div class="sub">Paste local chat to see who's there and what they've been doing, or a directional scan to count what's coming. Each scan gets a link you can share with your fleet.</div></div></div>
   <form class="pn scanf" id="scf"${id ? ' hidden' : ''}><label class="vh" for="sct">Local chat or directional scan</label>
    <textarea id="sct" rows="9" spellcheck="false" placeholder="Local: in the chat window, click a name in the member list, select all (Ctrl+A), copy (Ctrl+C) and paste here.&#10;D-Scan: in the scanner window, click a result, select all, copy and paste here."></textarea>
    <div class="scb"><button class="btn pri" type="submit">Scan</button><span class="sub" id="scmsg" role="status"></span></div></form>
   <div id="scout"></div></div>`;
  const f = $('#scf'), out = $('#scout'), msg = t => $('#scmsg').textContent = t;
  f.onsubmit = async e => {
    e.preventDefault(); const text = $('#sct').value; if (!text.trim()) { msg('Paste local chat or a directional scan first.'); return; }
    msg('Scanning…'); f.querySelector('button').disabled = true;
    try { const r = await post('scan', {text}); setUrl('#/scan/' + r.id, true); f.hidden = true; msg(''); drawScan(r); }
    catch (x) { msg(x.message); } finally { f.querySelector('button').disabled = false; }
  };
  if (!id) { $('#sct').focus(); return; }
  out.innerHTML = '<div class="skel" role="status">Loading the scan…</div>';
  try { drawScan(await api('scan_get', {id})); } catch (x) { out.innerHTML = `<div class="flash err">${esc(x.message)}</div>`; f.hidden = false; }
}
function drawScan(r) {
  const out = $('#scout'), head = (title, extra = '') => `<div class="ph">${title}<span class="sp"></span><span class="sub" style="text-transform:none;letter-spacing:0">scanned ${ago(r.at)}</span>${extra}</div>`;
  const tools = `<div class="scb"><button class="btn" type="button" id="sclink">Copy link</button><button class="btn" type="button" id="scnew">New scan</button></div>`;
  if (r.kind === 'dscan') {
    const typeRow = t => `<span class="scc" title="${esc(t.name)}">${im(pic.icon(t.id, 32), 24, t.name)}<span>${esc(t.name)}</span><b class="num">${t.n}</b></span>`;
    out.innerHTML = `<div class="pn">${head('Directional scan')}
     <div class="scsum"><div><b class="num">${n0(r.ships)}</b><span>ships</span></div>${r.grid !== null ? `<div><b class="num">${n0(r.grid)}</b><span>on grid, within ${n0(r.gridKm)} km</span></div>` : ''}<div><b class="num">${r.classes.length}</b><span>ship classes</span></div></div>
     ${r.flags.length ? `<div class="scflags">${r.flags.map(x => `<div class="scflag"><b>${esc(x.label)} · ${x.n}</b>${x.types.map(typeRow).join('')}</div>`).join('')}</div>` : ''}
     <div class="sccl">${r.classes.map(c => `<div class="sccg"><div class="scch"><b>${esc(c.group)}</b><span class="num">${c.n}${r.grid !== null && c.grid ? ` <span class="sub">· ${c.grid} on grid</span>` : ''}</span></div>${c.types.map(typeRow).join('')}</div>`).join('') || '<p class="empty">No ships on this scan.</p>'}</div>
     ${r.other.length ? `<div class="sco">${r.other.map(o => `<div class="sccg"><div class="scch"><b>${esc(o.label)}</b><span class="num">${o.n}</span></div>${o.types.slice(0, 8).map(typeRow).join('')}</div>`).join('')}</div>` : ''}
     ${tools}</div>`;
  } else {
    const hourAgo = Date.now() / 1000 - 3600, act = r.pilots.filter(p => p.k || p.l).length, now = r.pilots.filter(p => p.last && p.last.t > hourAgo).length;
    let only = null;
    const rows = () => r.pilots.filter(p => !only || (p.ally ? 'alliance:' + p.ally.id : 'corporation:' + (p.corp && p.corp.id)) === only).map(p => `<tr class="${p.k || p.l ? '' : 'quiet'}">
      <td data-l="Pilot"><a class="scp" href="#/character/${p.id}">${im(pic.character(p.id, 64), 32)}<span><span class="n">${esc(p.name)}</span>${p.last && p.last.t > hourAgo ? '<span class="chip hot">Active this hour</span>' : ''}</span></a></td>
      <td data-l="Corp, alliance">${p.corp ? `<a href="#/corporation/${p.corp.id}">${esc(p.corp.ticker ? '[' + p.corp.ticker + ']' : p.corp.name)}</a>` : ''}${p.ally ? ` <a class="sub" href="#/alliance/${p.ally.id}">${esc(p.ally.name)}</a>` : ''}</td>
      <td data-l="Kills" class="num"><b style="color:${p.k ? 'var(--killt)' : 'var(--dim)'}">${n0(p.k)}</b>${p.solo ? `<span class="sub"> · ${p.solo} solo</span>` : ''}</td>
      <td data-l="Losses" class="num" style="color:${p.l ? 'var(--losst)' : 'var(--dim)'}">${n0(p.l)}</td>
      <td data-l="Last seen">${p.last ? `<a href="#/kill/${p.last.kill}">${ago(p.last.t)}</a>${p.last.sys ? ` <span class="sub"><span class="sec" style="color:${secC(p.last.sys.sec)}">${secT(p.last.sys.sec)}</span> ${esc(p.last.sys.name)}</span>` : ''}` : '<span class="sub">Not seen here</span>'}</td>
      <td data-l="Last ship">${p.last && p.last.ship ? `<span class="scs">${im(pic.icon(p.last.ship.id, 32), 24, p.last.ship.name)}${esc(p.last.ship.name)}</span>` : ''}</td></tr>`).join('');
    const draw = () => {
      out.innerHTML = `<div class="pn">${head(`Local · ${n0(r.pilots.length)} pilot${r.pilots.length === 1 ? '' : 's'}`)}
       <div class="scsum"><div><b class="num">${n0(r.pilots.length)}</b><span>pilots</span></div><div><b class="num">${n0(act)}</b><span>with kills or losses, last ${r.days} days</span></div><div><b class="num" style="color:#ffb35a">${n0(now)}</b><span>active in the last hour</span></div><div><b class="num">${n0(r.groups.length)}</b><span>alliances and corps</span></div></div>
       <div class="scg" role="group" aria-label="Show one group">${r.groups.map(g => { const key = g.kind + ':' + g.id; return `<button class="scgb" type="button" data-g="${key}" aria-pressed="${only === key}">${im(pic[g.kind](g.id, 64), 28)}<span>${esc(g.name || '')}${g.ticker ? ` <span class="sub">[${esc(g.ticker)}]</span>` : ''}</span><b class="num">${g.n}</b><i style="width:${Math.round(g.n / r.pilots.length * 100)}%"></i></button>`; }).join('')}</div>
       <div class="scroll"><table class="stack sct"><thead><tr><th>Pilot</th><th>Corp, alliance</th><th class="num">Kills, ${r.days} days</th><th class="num">Losses</th><th>Last seen</th><th>Last ship</th></tr></thead><tbody>${rows()}</tbody></table></div>
       ${r.unknown.length ? `<p class="sub" style="padding:8px 14px;margin:0">Not found in EVE: ${r.unknown.slice(0, 20).map(esc).join(', ')}${r.unknown.length > 20 ? ` and ${r.unknown.length - 20} more` : ''}.</p>` : ''}
       ${tools}</div>`;
      $$('.scgb', out).forEach(b => b.onclick = () => { only = only === b.dataset.g ? null : b.dataset.g; draw(); });
      wire();
    };
    draw(); return;
  }
  wire();
  function wire() {
    $('#sclink').onclick = e => passLink(location.origin + urlOf('#/scan/' + r.id), e.target);
    $('#scnew').onclick = () => { setUrl('#/scan', true); $('#scf').hidden = false; $('#sct').value = ''; $('#sct').focus(); out.innerHTML = ''; };
  }
}
/* ---------- languages: the page is written in English. For a visitor who reads another language, each piece of text is swapped
   for its translation as it is drawn, from assets/i18n/<lang>.json (English text in, translation out; {0} stands for a number or
   name). Names that come from EVE and anything people wrote themselves are left as they are: see L10_SKIP and translate="no" ---------- */
const LANGS = [['', 'Same as my browser'], ['en', 'English'], ['de', 'Deutsch'], ['fr', 'Français'], ['ru', 'Русский'], ['es', 'Español'], ['ja', '日本語'], ['zh', '简体中文'], ['ko', '한국어']];
const L10_SKIP = '[translate=no], script, style, textarea, code, pre, #clk, a[href^="#/character/"], a[href^="#/corporation/"], a[href^="#/alliance/"]';
const L10_ATTR = ['placeholder', 'title', 'aria-label'];
let L10N = null, L10P = [];
const L10_DONE = new WeakMap();   // node → the text this put there, so moved nodes are not translated twice
function l10Set(d) {
  L10N = new Map(Object.entries(d)); L10P = [];
  for (const [k, v] of L10N) {
    if (!/\{\d\}/.test(k)) continue;
    const parts = k.split(/(\{\d\})/), idx = [];
    // a {0} never reaches across a " · " unless the text itself has one, so "12 kills · 3 losses" splits where it should
    const cap = k.includes('·') ? '(.+?)' : '((?:(?! · ).)+?)';
    const re = parts.map(x => { const m = /^\{(\d)\}$/.exec(x); if (m) { idx.push(+m[1]); return cap; } return x.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); }).join('');
    const lit = parts.filter((x, i) => i % 2 === 0).sort((a, b) => b.length - a.length)[0] || '';
    L10P.push({re: new RegExp('^' + re + '$'), idx, v, lit});
  }
  L10P.sort((a, b) => b.lit.length - a.lit.length);   // the most specific pattern first; "{0} · {1}" last
}
/* one string: its translation, or null when there is none. Tries the whole text, then the {0} patterns, then the words with numbers
   and punctuation at either end set aside ("12 kills") */
function tr(s, deep = 0) {
  const t = s.trim();
  if (!t || !/[A-Za-z]/.test(t)) return null;
  const pat = x => {
    for (const p of L10P) {
      if (p.lit && !x.includes(p.lit)) continue;
      const m = p.re.exec(x);
      // what fills a {0} gets translated too when it is ours ("Kills" in "Kills · 30 days"), and stays as it is when it is a name or a number
      if (!m) continue;
      const out = p.v.replace(/\{(\d)\}/g, (_, n) => { const g = m[p.idx.indexOf(+n) + 1] ?? ''; return (deep < 2 && tr(g, deep + 1)) || g; });
      if (out !== x) return out;   // "{0} · {1}" between two names changes nothing: keep looking
    }
    return null;
  };
  let r = L10N.get(t) ?? pat(t);
  if (r == null) {
    const m = /^([\s\d.,:;%+\-–—·()×/]*)(.*?)([\s\d.,:;%+\-–—·()×/]*)$/.exec(t);
    if (m && m[2] && (m[1] || m[3])) {
      const lead = m[1].replace(/^[\s\d.,]*/, '');   // "50% solo": try "% solo" too
      const x = L10N.get(m[2]) ?? (lead ? L10N.get(lead + m[2]) : null) ?? pat(m[2]);
      if (x != null) r = (lead && L10N.has(lead + m[2]) ? m[1].slice(0, m[1].length - lead.length) : m[1]) + x + m[3];
      else if (m[3]) { const y = L10N.get(m[2] + m[3]) ?? pat(m[2] + m[3]); if (y != null) r = m[1] + y; }   // a sentence's own full stop
    }
  }
  return r == null ? null : s.replace(t, () => r);
}
const L10T = s => (L10N && tr(String(s))) || s;
function l10Text(n, checked) {
  if (L10_DONE.get(n) === n.data) return;
  const p = n.parentElement; if (!p || (!checked && p.closest(L10_SKIP))) return;
  const r = tr(n.data); if (r != null && r !== n.data) { n.data = r; L10_DONE.set(n, r); }
}
function l10Attrs(el) {
  for (const a of L10_ATTR) {
    const v = el.getAttribute(a); if (!v) continue;
    const done = L10_DONE.get(el); if (done && done[a] === v) continue;
    const r = tr(v); if (r != null && r !== v) { el.setAttribute(a, r); L10_DONE.set(el, Object.assign(done || {}, {[a]: r})); }
  }
}
function l10Node(root) {
  if (!L10N || !root) return;
  if (root.nodeType === 3) { l10Text(root); return; }
  if (root.nodeType !== 1 || root.closest(L10_SKIP)) return;
  l10Attrs(root);
  const w = document.createTreeWalker(root, NodeFilter.SHOW_ELEMENT | NodeFilter.SHOW_TEXT, {acceptNode: n => n.nodeType === 1 && n.matches(L10_SKIP) ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_ACCEPT});
  for (let n = w.nextNode(); n; n = w.nextNode()) if (n.nodeType === 3) l10Text(n, true); else l10Attrs(n);
}
// made before any other watcher of the page, so table headers are already translated when phones copy them into each cell
new MutationObserver(ms => {
  if (!L10N) return;
  for (const m of ms) if (m.type === 'childList') m.addedNodes.forEach(l10Node); else if (!m.target.closest(L10_SKIP)) l10Attrs(m.target);
}).observe(document.body, {childList: true, subtree: true, attributes: true, attributeFilter: L10_ATTR});
const l10Ready = Promise.resolve(window.WL_L10N || null).then(d => { if (d && typeof d === 'object') { l10Set(d); l10Node(document.body); } }).catch(() => {});

/* ---------- display settings: each visitor's own text size, colours, contrast, times, density and motion ---------- */
const DSP_OPTS = [
  ['fz', 'Text size', [['', 'Standard'], ['1', 'Large'], ['2', 'Larger']]],
  ['cb', 'Kill and loss colours', [['', 'Green and red'], ['1', 'Colour-blind friendly']], 'Blue for kills and orange for losses, and losses are labelled in words.'],
  ['hc', 'Contrast', [['', 'Standard'], ['1', 'High contrast']], 'Brighter text and lines, and solid panels over any background picture.'],
  ['tz', 'Times', [['', 'EVE time'], ['local', 'My local time']], 'Kill times and dates. Charts of busy hours stay in EVE time.'],
  ['dense', 'Kill lists', [['', 'Comfortable'], ['1', 'Compact']]],
  ['rm', 'Motion', [['', 'As my device'], ['1', 'Less motion']]]];
/* each visitor's own theme and animated scene. Kept in cookies, so the server can check they may use them before it
   draws the page, and for a logged-in pilot on their login too (my_look in supporters.php), so they follow them to every
   page, browser and board. Picking shows it at once; Save, Done or closing the panel keeps it (nothing is undone). */
const ckGet = n => (document.cookie.match(new RegExp(`(?:^|;\\s*)${n}=([\\w-]+)`)) || [])[1] || '';
const ckSet = (n, v) => { document.cookie = v ? `${n}=${v}; path=/; max-age=31536000; samesite=lax${location.protocol === 'https:' ? '; secure' : ''}` : `${n}=; path=/; max-age=0; samesite=lax`; };
let DSPSEL = {}, DSPWAS = null, DSPBUSY = false;   // the unsaved pick, and the page as it was before the preview
const DSP_VARS = ['--bg', '--pa', '--ln', '--ac', '--pb', '--ln2', '--in', '--hv', '--ac2', '--g1', '--g2'];
const dspMine = () => { const T = MYTH || {}; return T.mine || {theme: ckGet('wl_theme'), scene: ckGet('wl_scene') || (dspGet().nosc ? 'off' : '')}; };
const dspPick = () => { const m = dspMine(); return {theme: DSPSEL.theme ?? m.theme, scene: DSPSEL.scene ?? m.scene}; };
function dspPreview() {
  const T = MYTH; if (!T) return;
  const b = document.body, p = dspPick();
  if (!DSPWAS) DSPWAS = {t: b.dataset.theme, c: b.className, sc: b.dataset.scene || '', nosc: document.documentElement.classList.contains('nosc'),
    v: DSP_VARS.map(k => [k, b.style.getPropertyValue(k)])};
  const t = p.theme || T.siteTheme || DSPWAS.t; b.dataset.theme = t; themeFont(t);
  // the site's own colours or accent sit on the page as inline colours: a theme of the visitor's own replaces them
  // (as look_body does on the server), and Site default brings them back
  DSPWAS.v.forEach(([k, v]) => { if (p.theme || !v) b.style.removeProperty(k); else b.style.setProperty(k, v); });
  // '' = as the site has it; 'off' = none; 'theme' = the theme's own; or one by name
  const s = p.scene === '' ? animPick(T.siteScene) : p.scene === 'off' ? '' : p.scene;
  b.classList.toggle('thscene', s !== ''); if (s && s !== 'theme') b.dataset.scene = s; else delete b.dataset.scene;
  if (p.scene !== '') document.documentElement.classList.remove('nosc'); else document.documentElement.classList.toggle('nosc', !!DSPWAS.nosc);
  sceneSync();
}
/* Keep the pick: in this browser (cookies) and, logged in, on the pilot's login. Then the page is drawn again by the
   server, which checks the pick (a locked theme stays off until it's unlocked) and brings the theme's fonts. */
async function dspSave() {
  if (DSPBUSY || (DSPSEL.theme === undefined && DSPSEL.scene === undefined)) return;
  const T = MYTH, p = dspPick(), m = $('#dspm'), say = t => { if (m) m.textContent = t; };
  DSPBUSY = true;
  if (T && T.login) { say('Saving…'); try { await post(HOSTED ? 'b_my_look' : 'my_look', p); } catch (x) { DSPBUSY = false; say(x.message); const dlg = $('#dspd'); if (dlg && !dlg.open) dlg.showModal(); return; } }
  ckSet('wl_theme', p.theme); ckSet('wl_scene', p.scene);
  const d = dspGet(); if (d.nosc) { delete d.nosc; try { localStorage.setItem('wl-display', JSON.stringify(d)); } catch (x) {} }
  say('Saved.'); location.reload();
}
function dspThemes() {
  const T = MYTH; if (!T) return '';
  const p = dspPick(), cur = p.theme, lockd = k => !T.unlocked && !T.free.includes(k), who = ME || BME;
  const sLockd = k => !['', 'theme', 'off'].includes(k) && lockd(k);
  const isk = n0(T.isk / 1e6) + 'm ISK', mineK = animKey(T.anim, 'theme', cur || T.siteTheme || document.body.dataset.theme);
  const how = T.unlocked ? `Thank you for supporting ${esc(SITE)}: every theme is yours.`
    : `Faction themes unlock when you give ${isk} in game to <b translate="no">${esc(T.to || 'the site admin')}</b>, in one go or a few. ${T.wallet ? "It's picked up within the hour." : 'The site admin then unlocks them for you.'} ${who ? 'Any character on your login counts.' : `<a href="login.php?next=${encodeURIComponent(HASH() || '#/')}">Log in</a> with the character that gave, or one linked to it.`}`;
  const changed = DSPSEL.theme !== undefined || DSPSEL.scene !== undefined;
  return `<fieldset><legend>Theme</legend><div class="themes dthm" role="radiogroup" aria-label="Theme">
    <label class="thm"><input type="radio" name="wlth" value="" ${cur === '' || (lockd(cur) && cur) ? 'checked' : ''}><span class="sw"><i style="background:var(--bg)"></i><i style="background:var(--pa)"></i><i style="background:var(--ac)"></i></span><span>Site default</span></label>
    ${Object.entries(T.list).map(([k, l]) => `<label class="thm${lockd(k) ? ' lck' : ''}"${lockd(k) ? ' title="Supporter theme"' : ''}><input type="radio" name="wlth" value="${k}" ${cur === k && !lockd(k) ? 'checked' : ''}${lockd(k) ? ' disabled' : ''}><span class="sw">${(THEME_SW[k] || THEME_SW.wrecklog).map(c => `<i style="background:${c}"></i>`).join('')}</span><span>${esc(l)}</span>${lockd(k) ? LOCK_SVG : ''}</label>`).join('')}</div>
    <p class="hint">${how}</p></fieldset>
    <fieldset><legend>Animated backdrop</legend><p class="hint">CCP's EVE Online scene for a faction, with ships fighting behind the page.</p>
    ${animTiles('wlsc', T.anim, p.scene, sLockd, [['', "The site's", '', '', 'As the site has it'], ['theme', 'Match my theme', animThumb(T.anim, mineK), animName(T.anim, mineK), ''], ['off', 'Off', '', '', 'No animation']])}</fieldset>
    <div class="row"><button class="btn pri" type="button" id="dsps">${changed ? 'Save' : 'Saved'}</button><span class="msg" id="dspm" role="status"></span></div>
    <p class="hint">${T.login ? 'Saved on your login: your theme and backdrop follow you to every page and every board, in any browser.' : `Saved in this browser. <a href="login.php?next=${encodeURIComponent(HASH() || '#/')}">Log in</a> to keep them on every board and every browser.`}</p>`;
}
const dspGet = () => { try { return JSON.parse(localStorage.getItem('wl-display') || '{}') || {}; } catch (x) { return {}; } };
function dspApply(d) {
  const h = document.documentElement;
  h.classList.remove('fz1', 'fz2'); if (d.fz) h.classList.add('fz' + d.fz);
  for (const k of ['cb', 'hc', 'dense', 'rm', 'nosc']) h.classList.toggle(k, !!d[k]);
  sceneSync();
  if (d.tz === 'local') h.dataset.tz = 'local'; else delete h.dataset.tz;
}
function openDisplay() {
  let dlg = $('#dspd');
  if (!dlg) {
    document.body.insertAdjacentHTML('beforeend', `<dialog id="dspd" class="dspd" aria-labelledby="dspt"><form method="dialog" class="pn">
      <div class="ph" id="dspt">Display settings<span class="sp"></span><button class="btn" value="close" style="min-height:30px">Done</button></div>
      <div class="dspbody">
       <p class="sub">For you only. Text size and the rest are saved in this browser as you pick them; your theme and animated backdrop once you press Save. Unless you pick your own, ${esc(SITE)}'s stay as its admins chose them.</p>
       <fieldset><legend>Language</legend><select name="lang" id="dspl" aria-label="Language">${LANGS.map(([v, l]) => `<option value="${v}"${v ? ' translate="no"' : ''}>${l}</option>`).join('')}</select><p class="hint">Ship, item and place names stay in English, as EVE gives them.</p></fieldset>
       <div id="dspth"></div>
       ${DSP_OPTS.map(([k, label, opts, hint]) => `<fieldset><legend>${label}</legend><div class="dseg">${opts.map(([v, l]) => `<label><input type="radio" name="${k}" value="${v}"><span>${l}</span></label>`).join('')}</div>${hint ? `<p class="hint">${hint}</p>` : ''}</fieldset>`).join('')}
       <div class="dsps" aria-hidden="true"><span class="chip k">Kill</span><span class="chip l">Loss</span><span class="sub" id="dspx"></span></div>
       <div class="row"><button class="btn" type="button" id="dspr">Back to standard</button></div>
      </div></form></dialog>`);
    dlg = $('#dspd');
    const sync = () => { const d = dspGet(); for (const [k] of DSP_OPTS) for (const r of $$(`input[name=${k}]`, dlg)) r.checked = (d[k] || '') === r.value; $('#dspl').value = d.lang || ''; $('#dspth').innerHTML = dspThemes(); $('#dspx').innerHTML = `<span>Example time:</span> <span translate="no">${tEVE(Date.now() / 1000)} ${TZ()}</span>`; };
    dlg.addEventListener('change', e => {
      if (!e.target.name) return;
      if (e.target.name === 'wlth' || e.target.name === 'wlsc') {
        const th = e.target.name === 'wlth', sc = dspPick().scene;
        DSPSEL[th ? 'theme' : 'scene'] = e.target.value;
        // a theme of their own brings its own animated scene, unless they picked another: the site's scene is often
        // another faction's, which would hide the new theme; back to Site default, back to the site's scene
        if (th && e.target.value && sc === '') DSPSEL.scene = 'theme';
        if (th && !e.target.value && sc === 'theme') DSPSEL.scene = '';
        dspPreview(); sync(); return; }
      const d = dspGet(), was = d.tz; if (e.target.value) d[e.target.name] = e.target.value; else delete d[e.target.name];
      try { localStorage.setItem('wl-display', JSON.stringify(d)); } catch (x) {}
      if (e.target.name === 'lang') { location.reload(); return; }   // the page head picks the words up again
      dspApply(d); sync(); if ((d.tz || '') !== (was || '')) route();
    });
    $('#dspr').onclick = () => { const lang = dspGet().lang; try { localStorage.removeItem('wl-display'); if (lang) localStorage.setItem('wl-display', JSON.stringify({lang})); } catch (x) {} const was = document.documentElement.dataset.tz; dspApply({}); sync(); if (was) route(); };
    dlg.addEventListener('click', e => { if (e.target === dlg) dlg.close(); if (e.target.id === 'dsps') dspSave(); });
    dlg.addEventListener('close', dspSave);   // Done, Esc or a click outside keeps the pick too
    dlg.sync = sync;
  }
  dlg.sync(); dlg.showModal();
}
$$('[data-dsp]').forEach(b => b.onclick = e => { e.preventDefault(); openDisplay(); });
sceneSync();   // the theme's animated backdrop, if it has one and the site has no picture of its own
/* phones: the menu scrolls sideways; fade its edge while there is more, and bring the current page's link into view */
const navEl = $('.nav'), navEnd = () => navEl.classList.toggle('end', navEl.scrollLeft + navEl.clientWidth >= navEl.scrollWidth - 4);
navEl.addEventListener('scroll', navEnd, {passive: true}); addEventListener('resize', navEnd);
addEventListener('hashchange', () => setTimeout(() => { const a = $('.nav a[aria-current=page]'); if (a && navEl.scrollWidth > navEl.clientWidth) a.scrollIntoView({block: 'nearest', inline: 'nearest'}); navEnd(); }, 50));
/* going back puts you where you were on the page: the scroll position is kept with each history entry */
if ('scrollRestoration' in history) history.scrollRestoration = 'manual';
let scrollSave = 0, scrollWant = null;
addEventListener('scroll', () => { clearTimeout(scrollSave); const h = ROUTE(), y = Math.round(scrollY); scrollSave = setTimeout(() => { if (ROUTE() === h) try { history.replaceState(Object.assign({}, history.state, {y}), ''); } catch (x) {} }, 150); }, {passive: true});
['wheel', 'touchstart', 'keydown'].forEach(t => addEventListener(t, () => { scrollWant = null; }, {passive: true}));
function restoreScroll() {
  const y = history.state && history.state.y;
  if (!y) { scrollTo(0, 0); return; }
  // lists below the fold can still be loading: keep trying for a moment until the page is tall enough
  const want = scrollWant = {y, until: Date.now() + 2000};
  const go = () => { if (scrollWant !== want) return; scrollTo(0, y); if (Math.abs(scrollY - y) > 4 && Date.now() < want.until) setTimeout(go, 100); };
  go();
}
addEventListener('hashchange', () => { cleanUrl(); route(); });
// back and forward between clean addresses (no # in them, so no hashchange of their own)
addEventListener('popstate', () => { if (!location.hash.startsWith('#/')) dispatchEvent(new HashChangeEvent('hashchange')); });
// a click on a site link (#/…) goes to its clean address without loading the page again. New tabs, downloads and
// links with a modifier key are left to the browser (they open …/#/…, which tidies itself)
document.addEventListener('click', e => {
  if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
  const a = e.target.closest && e.target.closest('a[href^="#/"]');
  if (!a || (a.target && a.target !== '_self') || a.hasAttribute('download')) return;
  e.preventDefault(); goTo(a.getAttribute('href'));
});
// "Skip to content": the first thing a keyboard user reaches. A plain #main link would be read as a page address here.
{ const sk = $('.skip'); if (sk) sk.onclick = e => { e.preventDefault(); const t = main().querySelector('h1') || main(); t.tabIndex = -1; t.focus(); }; }
/* keyboard shortcuts: / search, j/k move through kills, ←/→ older and newer kill, ? help */
addEventListener('keydown', e => {
  if (e.ctrlKey || e.metaKey || e.altKey || e.target.closest('input, textarea, select, [contenteditable]')) return;
  const rows = () => $$('.kl .krow'), at = () => rows().indexOf(document.activeElement);
  if (e.key === '/') { e.preventDefault(); openSearch(); }
  else if (e.key === 'j' || e.key === 'k') { const r = rows(); if (!r.length) return; const i = Math.max(0, Math.min(r.length - 1, at() + (e.key === 'j' ? 1 : -1))); r[i].focus(); r[i].scrollIntoView({block: 'nearest'}); }
  else if ((e.key === 'ArrowLeft' || e.key === 'ArrowRight') && cur) { const a = $(e.key === 'ArrowLeft' ? '#k-prev' : '#k-next'); if (a) goTo(a.getAttribute('href')); }
  else if (e.key === '?') {
    let d = $('#keys'); if (d) { d.remove(); return; }
    document.body.insertAdjacentHTML('beforeend', `<div id="keys" class="keys" role="dialog" aria-label="Keyboard shortcuts"><div class="pn"><div class="ph">Keyboard shortcuts<span class="sp"></span><button class="btn" type="button" id="keysx" style="min-height:28px">Close</button></div><dl><dt>/</dt><dd>Search</dd><dt>j / k</dt><dd>Next / previous kill in a list (Enter opens it)</dd><dt>← / →</dt><dd>Older / newer kill on a kill page</dd><dt>?</dt><dd>Show or hide this</dd></dl></div></div>`);
    $('#keysx').onclick = () => $('#keys').remove(); $('#keys').onclick = ev => { if (ev.target.id === 'keys') $('#keys').remove(); };
  } else if (e.key === 'Escape') $('#keys')?.remove();
});
// small screens stack table cells; give each cell its column name
new MutationObserver(() => { for (const c of $$('.stack td:not([data-l])')) { let i = 0, p = c; while ((p = p.previousElementSibling)) i += p.colSpan; c.dataset.l = c.closest('table').rows[0].cells[i]?.textContent || ''; } }).observe(document.body, {childList: true, subtree: true});
const tick = () => { $('#clk').textContent = new Date().toISOString().slice(11, 16); }; tick(); setInterval(tick, 15000);
/* downtime: planned (everyone sees when it starts) or on (only the site owner can see the site, so tell them) */
{ const el = $('#wldt'); let dt = null; try { dt = el ? JSON.parse(el.textContent) : null; } catch (x) {}
  if (dt) {
    const hm = t => new Date(t * 1000).toISOString().slice(11, 16), dd = t => new Date(t * 1000).toLocaleDateString(undefined, {weekday: 'short', day: 'numeric', month: 'short', timeZone: 'UTC'});
    const back = dt.end ? `until ${hm(dt.end)} EVE` : dt.import ? 'until the history import is done' : '';
    const txt = dt.down ? `<b>Downtime is on.</b> Visitors see the maintenance page ${back}; you're seeing the site because you're the owner. <a href="#/admin/downtime">Downtime settings</a>`
      : `<b>Planned downtime:</b> the killboard goes offline ${dd(dt.start)} at ${hm(dt.start)} EVE (<span data-dtin></span>) ${back}.${dt.reason ? ' ' + esc(dt.reason) : ''}`;
    document.querySelector('header.top').insertAdjacentHTML('afterend', `<div class="dtbar${dt.down ? ' on' : ''}" role="status"><div class="wrap">${txt}</div></div>`);
    const tin = () => { const x = $('[data-dtin]'); if (!x) return; const m = Math.max(0, Math.round((dt.start - Date.now() / 1000) / 60)); x.textContent = m >= 120 ? `in ${Math.round(m / 60)} hours` : m >= 1 ? `in ${m} minute${m > 1 ? 's' : ''}` : 'any moment now';
      if (dt.start <= Date.now() / 1000 + 5) setTimeout(() => location.reload(), 8000); };
    tin(); setInterval(tin, 30000);
  } }
cleanUrl();   // an old #/ link: its clean address
Promise.all([loadMe(), l10Ready]).then(route).then(navEnd);
window.WL = {route};
})();
