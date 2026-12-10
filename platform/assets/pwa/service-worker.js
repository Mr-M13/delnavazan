/**
 * Delnavazan installable app shell.
 *
 * Served from the site root by PwaShell. Every release substitutes a fresh
 * cache version, so a deploy activates a clean shell instead of reusing stale
 * assets. Only public shell responses are cached: authenticated, stateful,
 * admin and REST routes always go to the network.
 */
'use strict';

const CACHE_VERSION = '__DZN_PWA_CACHE_VERSION__';
const CACHE_NAME = 'dzn-pwa-' + CACHE_VERSION;
const CACHE_PREFIX = 'dzn-pwa-';

/* The worker sits at the site root, including a subdirectory install. */
const SCOPE_PATH = self.location.pathname.replace(/\/sw\.js$/, '');

const PRIVATE_PREFIXES = [
  '/wp-admin/',
  '/wp-login.php',
  '/wp-json/',
  '/admin-post.php',
  '/admin-ajax.php',
  '/login/',
  '/dashboard/',
  '/student-portal/',
  '/teacher-portal/',
  '/teacher-invitation/',
  '/student-account-claim/',
  '/admin-operations/',
  '/music-classroom/'
];

const CACHEABLE_ASSET = /\.(?:css|js|mjs|png|jpe?g|webp|avif|gif|svg|ico|woff2?|ttf|otf)$/i;

const OFFLINE_HTML = [
  '<!doctype html>',
  '<html lang="fa" dir="rtl">',
  '<head>',
  '<meta charset="utf-8">',
  '<meta name="viewport" content="width=device-width, initial-scale=1">',
  '<title>دلنوازان — آفلاین</title>',
  '<style>',
  'html{background:#FBF8F2;color:#252726;font-family:system-ui,-apple-system,"Segoe UI",Tahoma,sans-serif}',
  'body{display:grid;place-items:center;min-height:100vh;margin:0;padding:24px}',
  'main{max-width:28rem;text-align:center}',
  'h1{font-size:1.5rem;margin:0 0 .75rem;color:#104A4D}',
  'p{line-height:1.9;margin:0 0 1.5rem}',
  'button{font:inherit;padding:.7rem 1.4rem;border:0;border-radius:999px;background:#1E7B70;color:#fff;cursor:pointer}',
  '</style>',
  '</head>',
  '<body>',
  '<main>',
  '<h1>اتصال برقرار نیست</h1>',
  '<p>برای دیدن این صفحه دوباره به اینترنت وصل شوید.</p>',
  '<button type="button" onclick="location.reload()">تلاش دوباره</button>',
  '</main>',
  '</body>',
  '</html>'
].join('');

self.addEventListener('install', function (event) {
  event.waitUntil(caches.open(CACHE_NAME));
});

self.addEventListener('activate', function (event) {
  event.waitUntil(
    caches.keys()
      .then(function (names) {
        return Promise.all(names.map(function (name) {
          if (name.indexOf(CACHE_PREFIX) === 0 && name !== CACHE_NAME) {
            return caches.delete(name);
          }
          return Promise.resolve(false);
        }));
      })
      .then(function () {
        return self.clients.claim();
      })
  );
});

self.addEventListener('message', function (event) {
  if (event.data && event.data.type === 'SKIP_WAITING') {
    self.skipWaiting();
  }
});

self.addEventListener('fetch', function (event) {
  const request = event.request;
  if (request.method !== 'GET') {
    return;
  }
  const url = new URL(request.url);
  if (url.origin !== self.location.origin) {
    return;
  }
  if (isPrivate(routePath(url.pathname))) {
    return;
  }
  if (request.mode === 'navigate') {
    event.respondWith(networkFirst(request));
    return;
  }
  if (CACHEABLE_ASSET.test(url.pathname) && isPublicAsset(url.pathname)) {
    event.respondWith(cacheFirst(request));
  }
});

function routePath(pathname) {
  if (SCOPE_PATH !== '' && pathname.indexOf(SCOPE_PATH) === 0) {
    return pathname.slice(SCOPE_PATH.length) || '/';
  }
  return pathname;
}

function isPrivate(pathname) {
  return PRIVATE_PREFIXES.some(function (prefix) {
    return pathname === prefix || pathname.indexOf(prefix) === 0;
  });
}

function isPublicAsset(pathname) {
  /* Uploads can contain learner material, so only shipped theme, plugin and
     core assets are eligible for the shell cache. */
  return pathname.indexOf('/wp-content/themes/') !== -1
    || pathname.indexOf('/wp-content/plugins/') !== -1
    || pathname.indexOf('/wp-content/mu-plugins/') !== -1
    || pathname.indexOf('/wp-includes/') !== -1;
}

function isCacheable(response) {
  if (!response || !response.ok || response.type !== 'basic') {
    return false;
  }
  const cacheControl = (response.headers.get('Cache-Control') || '').toLowerCase();
  return cacheControl.indexOf('no-store') === -1 && cacheControl.indexOf('private') === -1;
}

function offlineResponse() {
  return new Response(OFFLINE_HTML, {
    status: 200,
    headers: {
      'Content-Type': 'text/html; charset=utf-8',
      'Cache-Control': 'no-store'
    }
  });
}

function networkFirst(request) {
  /* Navigations are never stored: a cached document could outlive the
     session that rendered it. Offline users get the branded fallback. */
  return fetch(request).catch(function () {
    return offlineResponse();
  });
}

function cacheFirst(request) {
  return caches.match(request).then(function (cached) {
    if (cached) {
      return cached;
    }
    return fetch(request)
      .then(function (response) {
        if (!isCacheable(response)) {
          return response;
        }
        const copy = response.clone();
        return caches.open(CACHE_NAME)
          .then(function (cache) {
            return cache.put(request, copy);
          })
          .catch(function () {
            /* A full or unavailable cache must not hide a fetched asset. */
          })
          .then(function () {
            return response;
          });
      })
      .catch(function () {
        return new Response('', { status: 504, statusText: 'Offline' });
      });
  });
}
