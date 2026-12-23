(() => {
  'use strict';

  const config = window.dznConsentConfig || {};
  const COOKIE_NAME = String(config.cookieName || 'dzn_marketing_consent');
  const COOKIE_MAX_AGE = Number(config.cookieMaxAge) > 0 ? Math.floor(Number(config.cookieMaxAge)) : 15552000;
  const FACEBOOK_SCRIPT_URL = String(config.facebookScriptUrl || 'https://connect.facebook.net/en_US/fbevents.js');
  const STRINGS = Object.assign({
    unset: 'No choice saved yet; advertising is off.',
    accepted: 'Marketing consent is accepted.',
    denied: 'Marketing consent is denied.',
  }, config.strings || {});
  // Authoritative booking references are REQ- followed by a 26-character Identifier::uid().
  const REFERENCE_PATTERN = /^REQ-[0-9A-HJKMNP-TV-Z]{26}$/;

  const metaElement = document.querySelector('meta[name="dzn-meta-pixel-id"]');
  const pixelId = metaElement && typeof metaElement.getAttribute === 'function'
    ? String(metaElement.getAttribute('content') || '').trim()
    : '';
  const validPixelId = /^[0-9]{5,20}$/.test(pixelId);

  let revoked = false;
  let loadAttempted = false;
  const sentLeads = new Set();

  const readCookie = (name) => {
    const prefix = name + '=';
    const parts = String(document.cookie || '').split(';');
    for (const part of parts) {
      const trimmed = part.trim();
      if (trimmed.indexOf(prefix) === 0) {
        try {
          return decodeURIComponent(trimmed.slice(prefix.length));
        } catch (_error) {
          return trimmed.slice(prefix.length);
        }
      }
    }
    return '';
  };

  const cookieSuffix = (domain, maxAge) => {
    const secure = window.location && window.location.protocol === 'https:' ? '; Secure' : '';
    return '; Max-Age=' + maxAge + '; Path=/; SameSite=Lax' + (domain ? '; Domain=' + domain : '') + secure;
  };

  const writeCookie = (name, value, maxAge) => {
    document.cookie = name + '=' + encodeURIComponent(value) + cookieSuffix('', maxAge);
  };

  const deleteCookie = (name) => {
    const host = String((window.location && window.location.hostname) || '').toLowerCase();
    const labels = host.split('.').filter(Boolean);
    const parent = labels.length > 2 ? '.' + labels.slice(-2).join('.') : '';
    const domains = ['', host, host ? '.' + host : '', parent];
    for (const domain of Array.from(new Set(domains))) {
      document.cookie = name + '=' + cookieSuffix(domain, 0);
    }
  };

  const currentConsent = () => {
    const raw = readCookie(COOKIE_NAME).trim().toLowerCase();
    if (raw === 'accepted') return 'accepted';
    if (raw === 'denied') return 'denied';
    return 'unset';
  };

  const allowed = () => currentConsent() === 'accepted' && !revoked && validPixelId;

  const ensureFbq = () => {
    if (typeof window.fbq === 'function') return window.fbq;
    const fbq = function () {
      if (fbq.callMethod) fbq.callMethod.apply(fbq, arguments);
      else fbq.queue.push(arguments);
    };
    window.fbq = fbq;
    if (!window._fbq) window._fbq = fbq;
    fbq.push = fbq;
    fbq.loaded = true;
    fbq.version = '2.0';
    fbq.queue = [];
    return fbq;
  };

  const buildHelper = () => ({
    trackLead: function (reference) {
      if (!allowed() || !loadAttempted || typeof window.fbq !== 'function') return false;
      const eventId = String(reference || '').trim();
      if (!REFERENCE_PATTERN.test(eventId) || sentLeads.has(eventId)) return false;
      sentLeads.add(eventId);
      window.fbq('track', 'Lead', { content_name: 'intro_booking_request' }, { eventID: eventId });
      return true;
    }
  });

  window.dznMetaPixel = buildHelper();

  const neutralizeFbq = () => {
    const noop = function () {};
    noop.queue = [];
    window.fbq = noop;
    window._fbq = noop;
  };

  const loadPixel = () => {
    if (!allowed() || loadAttempted) return false;
    loadAttempted = true;
    const fbq = ensureFbq();
    if (!document.querySelector('script[data-dzn-meta-pixel="1"]')) {
      const script = document.createElement('script');
      script.async = true;
      script.src = FACEBOOK_SCRIPT_URL;
      script.setAttribute('data-dzn-meta-pixel', '1');
      (document.head || document.body || document.documentElement).appendChild(script);
    }
    fbq('init', pixelId);
    fbq('track', 'PageView');
    return true;
  };

  const banner = document.querySelector('[data-dzn-consent-banner]');
  const dialog = document.getElementById('dzn-consent-dialog');

  const render = () => {
    const state = currentConsent();
    if (banner) banner.hidden = !(validPixelId && state === 'unset');
    document.querySelectorAll('[data-dzn-consent-state]').forEach((node) => {
      node.textContent = STRINGS[state] || STRINGS.unset;
    });
    document.querySelectorAll('[data-dzn-consent-withdraw]').forEach((node) => {
      node.hidden = state !== 'accepted';
    });
  };

  const openSettings = () => {
    if (!dialog) return;
    if (typeof dialog.showModal === 'function') {
      if (!dialog.open) dialog.showModal();
    } else {
      dialog.hidden = false;
      dialog.setAttribute('open', '');
    }
  };

  const closeSettings = () => {
    if (!dialog) return;
    if (typeof dialog.close === 'function') {
      dialog.close();
    } else {
      dialog.hidden = true;
      dialog.removeAttribute('open');
    }
  };

  const applyConsent = (value) => {
    const next = value === 'accepted' ? 'accepted' : 'denied';
    const wasRevoked = revoked;
    writeCookie(COOKIE_NAME, next, COOKIE_MAX_AGE);
    if (next === 'accepted') {
      revoked = false;
      if (wasRevoked && loadAttempted) {
        // The previously loaded pixel was neutralized on withdrawal; a fresh page starts cleanly.
        if (window.location && typeof window.location.reload === 'function') window.location.reload();
        return;
      }
      loadPixel();
    } else {
      revoked = true;
      deleteCookie('_fbp');
      deleteCookie('_fbc');
      if (loadAttempted) neutralizeFbq();
      window.dznMetaPixel = buildHelper();
    }
    render();
  };

  const init = () => {
    document.querySelectorAll('[data-dzn-consent-choice]').forEach((button) => {
      button.addEventListener('click', () => applyConsent(button.getAttribute('data-dzn-consent-choice')));
    });
    document.querySelectorAll('[data-dzn-consent-open]').forEach((button) => {
      button.addEventListener('click', openSettings);
    });
    document.querySelectorAll('[data-dzn-consent-close]').forEach((button) => {
      button.addEventListener('click', closeSettings);
    });
    document.querySelectorAll('[data-dzn-consent-withdraw]').forEach((button) => {
      button.addEventListener('click', () => applyConsent('denied'));
    });
    render();
    if (allowed()) loadPixel();
  };

  window.dznConsent = {
    getConsent: currentConsent,
    setConsent: applyConsent,
    openSettings: openSettings,
    closeSettings: closeSettings,
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
