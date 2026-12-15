/* Wrecklog service worker: makes the site installable and keeps the page shell on hand.
   Killboard data (api.php) always comes from the network and is never stored here. */
const V = new URL(location).searchParams.get('v') || '0';
const SHELL = 'wl-shell-' + V;
// on a hosted board the files come from the main site and are cached there, so only the page is kept here
const SHARED = new URL(location).searchParams.has('shared');
const ASSETS = SHARED ? ['./'] : ['./', 'assets/app.css?v=' + V, 'assets/app.js?v=' + V, 'assets/viewer.js?v=' + V, 'assets/icons/icon-192.png'];

self.addEventListener('install', e => {
  e.waitUntil(caches.open(SHELL).then(c => c.addAll(ASSETS)).catch(() => {}).then(() => self.skipWaiting()));
});
self.addEventListener('activate', e => {
  e.waitUntil(caches.keys().then(ks => Promise.all(ks.filter(k => k.startsWith('wl-shell-') && k !== SHELL).map(k => caches.delete(k)))).then(() => self.clients.claim()));
});

const OFFLINE = `<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Offline</title>
<body style="margin:0;min-height:100vh;display:grid;place-items:center;background:#05070a;color:#c8d0d7;font:16px system-ui,sans-serif;text-align:center">
<div><p style="font-size:20px;color:#eef3f6;margin:0 0 6px">No connection</p><p style="margin:0 0 16px;color:#7e8a95">The killboard needs the network. Try again when you're back online.</p>
<button onclick="location.reload()" style="min-height:40px;padding:0 16px;background:#16212a;border:1px solid #5fb4d6;color:#eef3f6;font:inherit">Try again</button></div>`;

self.addEventListener('fetch', e => {
  const r = e.request, u = new URL(r.url);
  if (r.method !== 'GET' || u.origin !== location.origin) return;
  const file = u.pathname.split('/').pop();
  // never touch data, sign-in or downloads
  if (/^(api|login|callback|logout|model|hardpoints|manifest|share|rss)\.php$/.test(file)) return;
  if (r.mode === 'navigate') {
    // fresh page when online; the last good copy (or a short notice) when not
    e.respondWith(fetch(r).then(res => { if (res.ok) { const cp = res.clone(); caches.open(SHELL).then(c => c.put('./', cp)); } return res; })
      .catch(() => caches.match('./').then(m => m || new Response(OFFLINE, {headers: {'Content-Type': 'text/html; charset=utf-8'}}))));
    return;
  }
  if (u.pathname.includes('/assets/')) {
    // versioned files: cache first, fill on the way past
    e.respondWith(caches.match(r).then(m => m || fetch(r).then(res => { if (res.ok && u.search) { const cp = res.clone(); caches.open(SHELL).then(c => c.put(r, cp)); } return res; })));
  }
});

/* ---------- notifications: kills and losses, sent by Wrecklog (the message is encrypted; only this browser can read it) ---------- */
self.addEventListener('push', e => {
  let m = {};
  try { m = e.data ? e.data.json() : {}; } catch (x) { m = {title: e.data ? e.data.text() : ''}; }
  const url = new URL(m.url || './', self.registration.scope).href;
  e.waitUntil(self.registration.showNotification(m.title || 'Wrecklog', {
    body: m.body || '', icon: m.icon || new URL('assets/icons/icon-192.png', self.registration.scope).href,
    badge: new URL('assets/icons/icon-192.png', self.registration.scope).href, tag: m.tag || undefined, renotify: !!m.tag, data: {url}}));
});
self.addEventListener('notificationclick', e => {
  e.notification.close();
  const url = (e.notification.data && e.notification.data.url) || self.registration.scope;
  e.waitUntil(clients.matchAll({type: 'window', includeUncontrolled: true}).then(list => {
    for (const c of list) if (c.url.startsWith(self.registration.scope) && 'focus' in c) { c.navigate(url).catch(() => {}); return c.focus(); }
    return clients.openWindow(url);
  }));
});
