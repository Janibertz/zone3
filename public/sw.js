const CACHE_NAME = 'zone3-v7';
// Seiten zum Ansehen ohne Netz (28.12.2026). Eigener Speicher, damit ein neuer
// Service Worker (CACHE_NAME) den gespeicherten Stand nicht wegwirft.
const PAGES = 'zone3-pages-v1';

// ── Push Notifications ────────────────────────────────────────────────────────

self.addEventListener('push', (event) => {
  let data = { title: 'Zone3', body: '', url: '/dashboard' };
  try { data = { ...data, ...event.data?.json() }; } catch {}

  event.waitUntil(
    self.registration.showNotification(data.title, {
      body: data.body,
      icon: '/icons/icon-192.png',
      badge: '/icons/badge-72.png',
      data: { url: data.url },
      vibrate: [100, 50, 100],
    })
  );
});

self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  const url = event.notification.data?.url ?? '/dashboard';
  event.waitUntil(
    clients.matchAll({ type: 'window', includeUncontrolled: true }).then((list) => {
      // Focus existing tab if open
      for (const client of list) {
        if (client.url.includes(self.location.origin) && 'focus' in client) {
          client.navigate(url);
          return client.focus();
        }
      }
      return clients.openWindow(url);
    })
  );
});


const STATIC_ASSETS = [
  '/offline.html',
];

/*
 * Ohne Netz (und während einer Wartung) zeigt Zone3 den zuletzt geladenen
 * Stand dieser Seiten. Nur Seiten zum Ansehen, nie Admin, Formulare oder
 * Fremdes. Gespeichert wird je Adresse die Seite (HTML) und die
 * Inertia-Antwort (JSON), beide mit der Zeit, zu der sie geladen wurden.
 */
const PAGE_PATHS = /^\/(dashboard|plan|calendar|activities(\/\d+)?|mehr(\/(einstellungen|hilfe|laufen|woche|kraft|rad|schwimmen|geraete(\/(?!(kalender|telegram)$)[a-z-]+)?))?|statistics|events(\/\d+\/plan)?)$/;
const JSON_PATHS = /^\/(api\/wellbeing\/today|training-sessions\/\d+(\/steps)?)$/;
const MAX_PAGES = 80;
const MAINTENANCE = 'X-Zone3-Maintenance';
const SAVED_AT = 'X-Zone3-Saved-At';

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE_NAME).then((cache) => cache.addAll(STATIC_ASSETS).catch(() => {}))
  );
  self.skipWaiting();
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((keys) =>
      Promise.all(keys.filter((k) => k !== CACHE_NAME && k !== PAGES).map((k) => caches.delete(k)))
    )
  );
  self.clients.claim();
});

// Abmelden oder ein anderes Konto: der gespeicherte Stand gehört dem alten.
self.addEventListener('message', (event) => {
  const msg = event.data || {};
  if (msg.type === 'zone3-clear') {
    event.waitUntil(caches.delete(PAGES));
  }
  // Dateien, die die Seite geladen hat, bevor der Service Worker sie sah
  // (erster Start): nachträglich merken, sonst fehlt offline das JS (29.12.2026).
  if (msg.type === 'zone3-assets' && Array.isArray(msg.urls)) {
    event.waitUntil((async () => {
      const cache = await caches.open(CACHE_NAME);
      for (const href of msg.urls.slice(0, 120)) {
        let url;
        try { url = new URL(href, self.location.origin); } catch { continue; }
        if (url.origin !== self.location.origin || !/\.(js|css|woff2?)$/.test(url.pathname)) continue;
        if (await cache.match(url.href)) continue;
        try {
          const response = await fetch(url.href, { cache: 'force-cache' });
          if (response.ok) await cache.put(url.href, response);
        } catch { /* nächstes Mal */ }
      }
    })());
  }
  if (msg.type === 'zone3-user' && msg.id) {
    event.waitUntil((async () => {
      const cache = await caches.open(PAGES);
      const owner = await cache.match('/__zone3_owner');
      const known = owner ? await owner.text() : null;
      if (known && known !== String(msg.id)) {
        await caches.delete(PAGES);
      }
      if (known !== String(msg.id)) {
        await (await caches.open(PAGES)).put('/__zone3_owner', new Response(String(msg.id)));
      }
    })());
  }
});

// Nicht Zone3 antwortet, sondern die Strecke davor (Proxy, Cloudflare 520–527):
// beim Neustart des Webservers (29.12.2026, 521). Gilt wie kein Netz.
function unreachable(response) {
  if (response.headers.get(MAINTENANCE)) return false;
  const s = response.status;
  return s === 502 || s === 503 || s === 504 || (s >= 520 && s <= 530);
}

function keyFor(url, kind) {
  return url.pathname + url.search + (kind === 'inertia' ? (url.search ? '&' : '?') + '__inertia=1' : '');
}

async function remember(key, response) {
  const headers = new Headers(response.headers);
  headers.set(SAVED_AT, new Date().toISOString());
  const body = await response.clone().blob();
  const cache = await caches.open(PAGES);
  await cache.put(key, new Response(body, { status: 200, headers }));
  const keys = await cache.keys();
  for (const old of keys.slice(0, Math.max(0, keys.length - MAX_PAGES))) {
    if (!old.url.endsWith('/__zone3_owner')) await cache.delete(old);
  }
}

async function saved(url, kind) {
  const cache = await caches.open(PAGES);
  return (await cache.match(keyFor(url, kind))) || (url.search ? cache.match(keyFor(new URL(url.pathname, url), kind)) : undefined);
}

async function tell(clientId, message) {
  const client = clientId ? await self.clients.get(clientId) : null;
  if (client) client.postMessage(message);
}

// Die gespeicherte Seite trägt, wann und warum sie gezeigt wird.
async function markHtml(response, reason) {
  const at = response.headers.get(SAVED_AT) || '';
  const html = (await response.text()).replace('<head>', `<head><meta name="zone3-saved" content="${at}" data-reason="${reason}">`);
  return new Response(html, { status: 200, headers: { 'Content-Type': 'text/html; charset=utf-8' } });
}

self.addEventListener('fetch', (event) => {
  const { request } = event;
  const url = new URL(request.url);

  if (
    request.method !== 'GET' ||
    url.origin !== location.origin ||
    url.pathname.startsWith('/strava/')
  ) {
    return;
  }

  const isPage = PAGE_PATHS.test(url.pathname);

  // Ganze Seite: erst das Netz, ohne Netz der gespeicherte Stand.
  if (request.mode === 'navigate') {
    if (isPage && url.searchParams.get('stand') === 'gespeichert') {
      event.respondWith((async () => {
        const hit = await saved(new URL(url.pathname, url), 'html');
        return hit ? markHtml(hit, 'maintenance') : fetch(request);
      })());
      return;
    }
    const fallback = async (reason) => {
      const hit = isPage ? await saved(url, 'html') : undefined;
      return hit ? markHtml(hit, reason) : caches.match('/offline.html');
    };
    event.respondWith(
      fetch(request)
        .then((response) => {
          if (unreachable(response)) return fallback('server');
          if (isPage && response.ok && !response.redirected) {
            event.waitUntil(remember(keyFor(url, 'html'), response));
          }
          return response;
        })
        .catch(() => fallback('offline'))
    );
    return;
  }

  // Inertia-Seitenwechsel: dieselbe Regel, die Seite bekommt Bescheid.
  if (isPage && request.headers.get('X-Inertia')) {
    event.respondWith((async () => {
      let response;
      try {
        response = await fetch(request);
      } catch (e) {
        const hit = await saved(url, 'inertia');
        if (!hit) throw e;
        event.waitUntil(tell(event.clientId, { type: 'zone3-saved', reason: 'offline', at: hit.headers.get(SAVED_AT) }));
        return hit;
      }
      if (unreachable(response)) {
        const hit = await saved(url, 'inertia');
        if (hit) {
          event.waitUntil(tell(event.clientId, { type: 'zone3-saved', reason: 'server', at: hit.headers.get(SAVED_AT) }));
          return hit;
        }
        return response;
      }
      if (response.headers.get(MAINTENANCE)) {
        const hit = await saved(url, 'inertia');
        if (hit) {
          event.waitUntil(tell(event.clientId, { type: 'zone3-saved', reason: 'maintenance', at: hit.headers.get(SAVED_AT) }));
          return hit;
        }
        return response;
      }
      if (response.ok && response.headers.get('X-Inertia')) {
        event.waitUntil(remember(keyFor(url, 'inertia'), response));
        event.waitUntil(tell(event.clientId, { type: 'zone3-live' }));
      }
      return response;
    })());
    return;
  }

  // Kleine Abfragen, die eine gespeicherte Seite braucht (Details, Tagesform).
  if (JSON_PATHS.test(url.pathname)) {
    event.respondWith(
      fetch(request)
        .then(async (response) => {
          if (unreachable(response)) return (await saved(url, 'json')) || response;
          if (response.ok) event.waitUntil(remember(keyFor(url, 'json'), response));
          return response;
        })
        .catch(async () => (await saved(url, 'json')) || Response.error())
    );
    return;
  }

  if (url.pathname.startsWith('/api/')) {
    return;
  }

  // Dateien (JS, CSS, Bilder, Schriften): erst der Speicher.
  if (url.pathname.match(/\.(js|css|png|jpg|jpeg|webp|svg|woff2?)$/)) {
    event.respondWith(
      caches.match(request).then((cached) => {
        if (cached) return cached;
        return fetch(request).then((response) => {
          if (response.ok) {
            const clone = response.clone();
            caches.open(CACHE_NAME).then((cache) => cache.put(request, clone));
          }
          return response;
        });
      })
    );
  }
});
