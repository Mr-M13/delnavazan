/**
 * Deterministic Node harness for theme/assets/js/consent.js and the booking Lead hook.
 *
 * Proves affirmative consent-first loading, default denial, accessible accept/reject/withdraw
 * behavior, Meta cookie cleanup, fixed Lead payload and one-shot booking-reference dedupe without
 * any browser network or Meta request.
 */
(() => {
  'use strict';
  const fs = require('fs');
  const path = require('path');
  const vm = require('vm');
  const root = path.resolve(__dirname, '../..');
  const consentSource = fs.readFileSync(path.join(root, 'theme/assets/js/consent.js'), 'utf8');
  const bookingSource = fs.readFileSync(path.join(root, 'theme/assets/js/booking.js'), 'utf8');

  const assert = (condition, message) => {
    if (!condition) throw new Error(message);
  };

  const VALID_REF_1 = 'REQ-0123456789ABCDEFGHJKMNPQRS';
  const VALID_REF_2 = 'REQ-0123456789ABCDEFGHJKMNPQRT';
  const queueArray = (queue) => queue.map((entry) => Array.from(entry));

  const makeElement = (initialAttrs = {}) => {
    const attrs = new Map(Object.entries(initialAttrs));
    const listeners = new Map();
    const element = {
      hidden: false,
      open: false,
      modalCalls: 0,
      closeCalls: 0,
      textContent: '',
      async: false,
      src: '',
      getAttribute(name) { return attrs.has(name) ? attrs.get(name) : null; },
      setAttribute(name, value) { attrs.set(String(name), String(value)); },
      removeAttribute(name) { attrs.delete(name); },
      addEventListener(type, callback) {
        if (!listeners.has(type)) listeners.set(type, []);
        listeners.get(type).push(callback);
      },
      dispatch(type, event = {}) {
        for (const callback of (listeners.get(type) || [])) callback(event);
      },
      parentNode: null,
      remove() {
        if (this.parentNode && typeof this.parentNode.removeChild === 'function') this.parentNode.removeChild(this);
      },
      click() { this.dispatch('click', { currentTarget: this }); },
      showModal() { this.open = true; this.modalCalls += 1; },
      close() { this.open = false; this.closeCalls += 1; },
    };
    return element;
  };

  const createSharedWorld = (mode = 'both', initialCookie = null) => {
    const cookies = new Map();
    if (initialCookie !== null) cookies.set('dzn_marketing_consent', initialCookie);
    const storageMap = new Map();
    const windows = [];
    const channels = new Map();
    class FakeBroadcastChannel {
      constructor(name) {
        this.name = name;
        this.onmessage = null;
        this.listeners = [];
        this.closed = false;
        if (!channels.has(name)) channels.set(name, new Set());
        channels.get(name).add(this);
      }
      addEventListener(type, callback) {
        if (type === 'message') this.listeners.push(callback);
      }
      postMessage(data) {
        for (const peer of Array.from(channels.get(this.name) || [])) {
          if (peer === this || peer.closed) continue;
          const event = { data: JSON.parse(JSON.stringify(data)) };
          if (typeof peer.onmessage === 'function') peer.onmessage(event);
          for (const callback of peer.listeners) callback(event);
        }
      }
      close() {
        this.closed = true;
        const set = channels.get(this.name);
        if (set) set.delete(this);
      }
    }
    const localStorage = {
      getItem(key) { return storageMap.has(key) ? storageMap.get(key) : null; },
      setItem(key, value) {
        const oldValue = storageMap.has(key) ? storageMap.get(key) : null;
        storageMap.set(String(key), String(value));
        const event = { key: String(key), oldValue, newValue: String(value) };
        for (const win of windows) {
          for (const listener of (win.listeners.get('storage') || [])) listener(event);
        }
      },
      removeItem(key) {
        const oldValue = storageMap.has(key) ? storageMap.get(key) : null;
        storageMap.delete(String(key));
        const event = { key: String(key), oldValue, newValue: null };
        for (const win of windows) {
          for (const listener of (win.listeners.get('storage') || [])) listener(event);
        }
      },
    };
    return {
      cookies,
      storageMap,
      windows,
      BroadcastChannel: mode === 'both' ? FakeBroadcastChannel : undefined,
      localStorage: mode === 'none' ? undefined : localStorage,
    };
  };

  const makeHarness = (options = {}) => {
    const shared = options.shared || null;
    const cookies = shared ? shared.cookies : new Map();
    if (options.cookie !== undefined && !cookies.has('dzn_marketing_consent')) cookies.set('dzn_marketing_consent', options.cookie);
    for (const [name, value] of Object.entries(options.extraCookies || {})) cookies.set(name, value);

    const banner = makeElement({ 'data-dzn-consent-banner': '' });
    banner.hidden = true;
    const dialog = makeElement({ id: 'dzn-consent-dialog' });
    const acceptButtons = [makeElement({ 'data-dzn-consent-choice': 'accepted' }), makeElement({ 'data-dzn-consent-choice': 'accepted' })];
    const rejectButtons = [makeElement({ 'data-dzn-consent-choice': 'denied' }), makeElement({ 'data-dzn-consent-choice': 'denied' })];
    const openButtons = [makeElement({ 'data-dzn-consent-open': '' }), makeElement({ 'data-dzn-consent-open': '' })];
    const closeButton = makeElement({ 'data-dzn-consent-close': '' });
    const withdrawButton = makeElement({ 'data-dzn-consent-withdraw': '' });
    const stateNode = makeElement({ 'data-dzn-consent-state': '' });
    const meta = options.pixelId ? {
      getAttribute(name) { return name === 'content' ? options.pixelId : null; },
    } : null;
    const appendedScripts = [];

    const parseCookieString = (raw) => {
      const parts = String(raw || '').split(';').map((part) => part.trim()).filter(Boolean);
      const pair = parts.shift() || '';
      const eq = pair.indexOf('=');
      if (eq < 0) return null;
      const name = pair.slice(0, eq).trim();
      const value = pair.slice(eq + 1).trim();
      let maxAge = null;
      for (const attr of parts) {
        const [key, val] = attr.split('=').map((part) => (part || '').trim());
        if (key.toLowerCase() === 'max-age') maxAge = Number(val);
      }
      return { name, value, maxAge };
    };

    const head = {
      children: appendedScripts,
      appendChild(element) { element.parentNode = head; appendedScripts.push(element); return element; },
      removeChild(element) {
        const index = appendedScripts.indexOf(element);
        if (index >= 0) appendedScripts.splice(index, 1);
        element.parentNode = null;
        return element;
      },
    };
    const document = {
      readyState: 'complete',
      head,
      documentElement: makeElement(),
      get cookie() {
        return Array.from(cookies.entries()).map(([name, value]) => `${name}=${value}`).join('; ');
      },
      set cookie(raw) {
        const parsed = parseCookieString(raw);
        if (!parsed || !parsed.name) return;
        if (Number.isFinite(parsed.maxAge) && parsed.maxAge <= 0) cookies.delete(parsed.name);
        else cookies.set(parsed.name, parsed.value);
      },
      querySelector(selector) {
        if (selector === 'meta[name="dzn-meta-pixel-id"]') return meta;
        if (selector === '[data-dzn-consent-banner]') return banner;
        if (selector === 'script[data-dzn-meta-pixel="1"]') {
          return appendedScripts.find((script) => script.getAttribute('data-dzn-meta-pixel') === '1') || null;
        }
        return null;
      },
      querySelectorAll(selector) {
        if (selector === '[data-dzn-consent-choice]') return acceptButtons.concat(rejectButtons);
        if (selector === '[data-dzn-consent-open]') return openButtons;
        if (selector === '[data-dzn-consent-close]') return [closeButton];
        if (selector === '[data-dzn-consent-withdraw]') return [withdrawButton];
        if (selector === '[data-dzn-consent-state]') return [stateNode];
        if (selector === 'script[data-dzn-meta-pixel="1"]') {
          return appendedScripts.filter((script) => script.getAttribute('data-dzn-meta-pixel') === '1');
        }
        return [];
      },
      getElementById(id) { return id === 'dzn-consent-dialog' ? dialog : null; },
      addEventListener() {},
      createElement(tag) { return makeElement({ 'data-tag': tag }); },
    };

    const windowListeners = new Map();
    const sandbox = {
      document,
      console,
      location: {
        protocol: 'https:',
        hostname: 'delnavazan.com',
        reloadCalls: 0,
        reload() { this.reloadCalls += 1; },
      },
      addEventListener(type, callback) {
        if (!windowListeners.has(type)) windowListeners.set(type, []);
        windowListeners.get(type).push(callback);
      },
      dznConsentConfig: {
        cookieName: 'dzn_marketing_consent',
        cookieMaxAge: 15552000,
        facebookScriptUrl: 'https://connect.facebook.net/en_US/fbevents.js',
        strings: { unset: 'unset', accepted: 'accepted', denied: 'denied' },
      },
    };
    if (shared) {
      if (shared.BroadcastChannel) sandbox.BroadcastChannel = shared.BroadcastChannel;
      if (shared.localStorage) sandbox.localStorage = shared.localStorage;
      shared.windows.push({ listeners: windowListeners });
    }
    sandbox.window = sandbox;
    vm.createContext(sandbox);
    vm.runInContext(consentSource, sandbox);

    return {
      sandbox,
      windowListeners,
      document,
      cookies,
      banner,
      dialog,
      acceptButton: acceptButtons[0],
      rejectButton: rejectButtons[0],
      openButton: openButtons[0],
      closeButton,
      withdrawButton,
      stateNode,
      appendedScripts,
    };
  };

  const attachProvider = (harness) => {
    const provider = {
      commands: [],
      beacons: [],
      active: false,
      revoked: false,
      blocked: null,
      load() {
        const target = harness.sandbox.fbq;
        if (typeof target !== 'function' || !Object.isExtensible(target)) {
          provider.blocked = 'locked_fbq';
          return provider;
        }
        try {
          Object.defineProperty(target, 'callMethod', {
            configurable: true,
            writable: true,
            value: function (...args) {
              provider.commands.push(args);
              if (args[0] === 'consent' && args[1] === 'revoke') {
                provider.revoked = true;
                return;
              }
              if (provider.revoked) return;
              if (args[0] === 'track') provider.beacons.push(args);
            },
          });
        } catch (_error) {
          provider.blocked = 'cannot_attach';
          return provider;
        }
        provider.active = true;
        const queued = Array.isArray(target.queue) ? target.queue.slice() : [];
        if (Array.isArray(target.queue)) target.queue.length = 0;
        for (const entry of queued) target.callMethod.apply(target, Array.from(entry));
        return provider;
      },
      simulateAsyncBeacon() {
        if (provider.revoked || provider.blocked || !provider.active) return false;
        provider.beacons.push(['async_internal']);
        return true;
      },
    };
    return provider;
  };

  // 1. Default denial: absent cookie does not load Meta, create any cookie or allow tracking.
  let h = makeHarness({ pixelId: '888269353885959' });
  assert(h.appendedScripts.length === 0, 'absent consent must not append fbevents script');
  assert(typeof h.sandbox.fbq === 'undefined', 'absent consent must not define fbq');
  assert(!h.cookies.has('dzn_marketing_consent'), 'absent consent must not create consent cookie');
  assert(h.banner.hidden === false, 'first-visit banner must be shown for eligible public pixel');
  assert(h.sandbox.dznMetaPixel.trackLead(VALID_REF_1) === false, 'Lead must be inert before consent');
  assert(h.stateNode.textContent === 'unset', 'state label shows unset');
  assert(h.withdrawButton.hidden === true, 'withdraw hidden while not accepted');

  // 2. Accept: explicit cookie, dynamic script load, PageView once, one-shot Lead dedupe.
  h = makeHarness({ pixelId: '888269353885959' });
  h.acceptButton.click();
  assert(h.cookies.get('dzn_marketing_consent') === 'accepted', 'Accept must store accepted');
  assert(h.appendedScripts.length === 1, 'Accept must load fbevents once');
  assert(h.appendedScripts[0].src === 'https://connect.facebook.net/en_US/fbevents.js', 'fbevents URL');
  assert(h.appendedScripts[0].async === true, 'fbevents async');
  assert(Array.isArray(h.sandbox.fbq.queue), 'fbq queue exists');
  assert(JSON.stringify(queueArray(h.sandbox.fbq.queue).slice(0, 2)) === JSON.stringify([['init', '888269353885959'], ['track', 'PageView']]), 'init and PageView queued once after consent');
  assert(h.banner.hidden === true, 'banner hidden after choice');
  assert(h.sandbox.location.reloadCalls === 0, 'Accept must not reload/interfere with forms');
  assert(h.withdrawButton.hidden === false, 'withdraw visible after accept');
  assert(typeof h.sandbox.dznMetaPixel.track === 'undefined', 'no generic track helper');
  assert(h.sandbox.dznMetaPixel.trackLead(VALID_REF_1) === true, 'first valid Lead allowed');
  const leadIndex = h.sandbox.fbq.queue.length - 1;
  assert(JSON.stringify(queueArray(h.sandbox.fbq.queue)[leadIndex]) === JSON.stringify(['track', 'Lead', { content_name: 'intro_booking_request' }, { eventID: VALID_REF_1 }]), 'fixed Lead payload and eventID');
  assert(h.sandbox.dznMetaPixel.trackLead(VALID_REF_1) === false, 'duplicate Lead for same reference blocked');
  assert(h.sandbox.fbq.queue.length === leadIndex + 1, 'duplicate Lead sent no event');
  assert(h.sandbox.dznMetaPixel.trackLead('not-a-reference') === false, 'invalid reference rejected');
  assert(h.sandbox.dznMetaPixel.trackLead(VALID_REF_2) === true, 'new authoritative reference allowed');
  assert(h.sandbox.fbq.queue.length === leadIndex + 2, 'second reference sends once');

  // 3. Denied cookie: no script, no banner, inert helper.
  h = makeHarness({ pixelId: '888269353885959', cookie: 'denied' });
  assert(h.appendedScripts.length === 0, 'denied cookie must not load Meta');
  assert(h.banner.hidden === true, 'denied hides first-visit banner');
  assert(h.stateNode.textContent === 'denied', 'denied state label');
  assert(h.sandbox.dznMetaPixel.trackLead(VALID_REF_1) === false, 'denied helper inert');

  // 4. Previously accepted page load: script loads, PageView queued, no banner.
  h = makeHarness({ pixelId: '888269353885959', cookie: 'accepted' });
  assert(h.appendedScripts.length === 1, 'accepted page load loads script');
  assert(JSON.stringify(queueArray(h.sandbox.fbq.queue).slice(0, 2)) === JSON.stringify([['init', '888269353885959'], ['track', 'PageView']]), 'accepted load PageView once');
  assert(h.banner.hidden === true, 'accepted page load hides banner');
  assert(h.withdrawButton.hidden === false, 'accepted page load shows withdraw');

  // 5. Reject: denied cookie, no script, no reload, essential flow untouched.
  h = makeHarness({ pixelId: '888269353885959' });
  h.rejectButton.click();
  assert(h.cookies.get('dzn_marketing_consent') === 'denied', 'Reject stores denied');
  assert(h.appendedScripts.length === 0, 'Reject never loads Meta');
  assert(h.sandbox.location.reloadCalls === 0, 'Reject must not reload the page');
  assert(h.banner.hidden === true, 'Reject hides banner');

  // 6. Withdraw after acceptance: denied, cookie cleanup, fbq neutralized, no further Lead.
  h = makeHarness({ pixelId: '888269353885959', cookie: 'accepted' });
  h.document.cookie = '_fbp=fb.1.12345; Path=/';
  h.document.cookie = '_fbc=fb.1.12345.abcdef; Path=/';
  assert(h.cookies.has('_fbp') && h.cookies.has('_fbc'), 'advertising cookies seeded');
  const originalQueue = h.sandbox.fbq.queue;
  const queueBeforeWithdraw = originalQueue.length;
  h.openButton.click();
  assert(h.dialog.modalCalls === 1 && h.dialog.open === true, 'Cookie settings opens dialog');
  h.withdrawButton.click();
  assert(h.cookies.get('dzn_marketing_consent') === 'denied', 'Withdraw stores denied');
  assert(!h.cookies.has('_fbp') && !h.cookies.has('_fbc'), 'Withdraw removes _fbp/_fbc');
  assert(h.sandbox.location.reloadCalls === 0, 'Withdraw must not reload the form page');
  assert(h.sandbox.dznMetaPixel.trackLead(VALID_REF_1) === false, 'Lead blocked after withdrawal');
  assert(originalQueue.length === queueBeforeWithdraw, 'no further fbq event after withdrawal');
  assert(h.sandbox.fbq.queue.length === 0, 'loaded fbq neutralized on withdrawal');
  assert(h.withdrawButton.hidden === true, 'withdraw control hidden after denial');
  h.closeButton.click();
  assert(h.dialog.closeCalls === 1 && h.dialog.open === false, 'dialog closes accessibly');

  // 7. Re-accept after withdrawal requires a fresh page load to reinitialize cleanly.
  h = makeHarness({ pixelId: '888269353885959', cookie: 'accepted' });
  h.withdrawButton.click();
  h.withdrawButton.click();
  h.acceptButton.click();
  assert(h.sandbox.location.reloadCalls === 1, 're-accept after withdrawal triggers clean reload');
  assert(h.appendedScripts.length === 0, 're-accept relies on the clean reload instead of re-injecting into the withdrawn document');

  // 8. No Meta config when integration disabled/ineligible: consent controls remain usable and inert.
  h = makeHarness({ pixelId: null });
  assert(h.appendedScripts.length === 0, 'missing config loads nothing');
  assert(h.banner.hidden === true, 'no banner when no config');
  h.acceptButton.click();
  assert(h.cookies.get('dzn_marketing_consent') === 'accepted', 'preference can still be stored');
  assert(h.appendedScripts.length === 0, 'no script without config');

  // 9. Booking hook: only after authoritative success, fixed helper, no arbitrary event names.
  const failGuard = bookingSource.indexOf("if (!response.ok || !result.success || !result.request_reference)");
  const trackLeadCall = bookingSource.indexOf('window.dznMetaPixel.trackLead(result.request_reference)');
  assert(failGuard > 0, 'booking.js success guard exists');
  assert(trackLeadCall > failGuard, 'Lead call must follow the authoritative success guard');
  assert((bookingSource.match(/trackLead\(/g) || []).length === 1, 'booking.js has one Lead call');
  assert(!bookingSource.includes('dznMetaPixel.track('), 'booking.js must not use arbitrary track helper');
  assert(!bookingSource.includes('fbq('), 'booking.js must not call fbq directly');
  assert(!/(?:^|\W)(Purchase|Schedule|AddToCart|InitiateCheckout)\b/.test(consentSource), 'no additional conversion events in consent.js');
  assert((consentSource.match(/fbq\('track'/g) || []).length === 2, 'only PageView and Lead fbq calls in consent.js');

  // 10. Executed provider script: consent traffic reaches the provider, withdrawal tells the
  // provider to revoke, removes the loader, clears cookies and stops later internal events.
  h = makeHarness({ pixelId: '888269353885959' });
  h.acceptButton.click();
  h.document.cookie = '_fbp=fb.1.12345; Path=/';
  h.document.cookie = '_fbc=fb.1.12345.abcdef; Path=/';
  const providerLoaded = attachProvider(h);
  providerLoaded.load();
  assert(providerLoaded.active === true, 'provider script double must attach after consent load');
  assert(providerLoaded.beacons.length === 1 && providerLoaded.beacons[0][0] === 'track' && providerLoaded.beacons[0][1] === 'PageView', 'queued PageView reaches executed provider');
  assert(h.sandbox.dznMetaPixel.trackLead(VALID_REF_1) === true, 'Lead reaches executed provider after consent');
  assert(providerLoaded.beacons.length === 2 && providerLoaded.beacons[1][1] === 'Lead', 'executed provider receives fixed Lead exactly once');
  h.withdrawButton.click();
  assert(providerLoaded.revoked === true, 'withdrawal sends provider consent revoke');
  assert(providerLoaded.commands.some((args) => args[0] === 'consent' && args[1] === 'revoke'), 'provider received explicit consent revoke command');
  const providerBeaconsAtWithdraw = providerLoaded.beacons.length;
  assert(h.cookies.get('dzn_marketing_consent') === 'denied', 'withdrawal denies consent cookie');
  assert(!h.cookies.has('_fbp') && !h.cookies.has('_fbc'), 'withdrawal clears existing advertising cookies');
  assert(h.appendedScripts.length === 0, 'withdrawal removes injected provider loader script');
  assert(Object.isFrozen(h.sandbox.fbq), 'withdrawal locks the neutralized fbq global');
  assert(providerLoaded.simulateAsyncBeacon() === false && providerLoaded.beacons.length === providerBeaconsAtWithdraw, 'provider internal events are stopped after revoke');
  assert(h.sandbox.dznMetaPixel.trackLead(VALID_REF_2) === false, 'helper stays inert after provider withdrawal');

  // 11. Withdrawal during load: provider script arrives after withdrawal and must not initialize.
  h = makeHarness({ pixelId: '888269353885959' });
  h.acceptButton.click();
  assert(h.appendedScripts.length === 1, 'script appended before load completes');
  const lateProvider = attachProvider(h);
  h.withdrawButton.click();
  assert(h.appendedScripts.length === 0, 'withdrawal removes not-yet-executed loader from DOM');
  lateProvider.load();
  assert(lateProvider.blocked === 'locked_fbq' && lateProvider.active === false && lateProvider.beacons.length === 0, 'late provider execution cannot attach to locked fbq or send beacons');
  assert(h.sandbox.dznMetaPixel.trackLead(VALID_REF_1) === false, 'late-load withdrawal keeps helper inert');

  // 12. Two open tabs/documents: withdrawal propagates over BroadcastChannel/storage sync.
  const sharedBoth = createSharedWorld('both', 'accepted');
  const tabA = makeHarness({ pixelId: '888269353885959', shared: sharedBoth });
  const tabB = makeHarness({ pixelId: '888269353885959', shared: sharedBoth });
  assert(tabA.appendedScripts.length === 1 && tabB.appendedScripts.length === 1, 'both open documents load the pixel on accepted consent');
  const providerA = attachProvider(tabA);
  const providerB = attachProvider(tabB);
  providerA.load();
  providerB.load();
  assert(providerA.beacons.length === 1 && providerB.beacons.length === 1, 'both documents deliver PageView before withdrawal');
  sharedBoth.cookies.set('_fbp', 'fb.1.12345');
  sharedBoth.cookies.set('_fbc', 'fb.1.12345.abcdef');
  tabA.openButton.click();
  tabA.withdrawButton.click();
  assert(sharedBoth.cookies.get('dzn_marketing_consent') === 'denied', 'single withdrawal updates shared consent cookie');
  assert(!sharedBoth.cookies.has('_fbp') && !sharedBoth.cookies.has('_fbc'), 'withdrawal clears advertising cookies for both documents');
  assert(providerA.revoked === true && providerB.revoked === true, 'withdrawal revokes provider in both open documents');
  assert(tabA.appendedScripts.length === 0 && tabB.appendedScripts.length === 0, 'withdrawal removes provider loader from both documents');
  assert(tabB.withdrawButton.hidden === true && tabB.sandbox.dznMetaPixel.trackLead(VALID_REF_1) === false, 'other tab reflects denied state and inert helper immediately');
  assert(providerB.simulateAsyncBeacon() === false && providerA.simulateAsyncBeacon() === false, 'no internal provider events continue in either tab');

  // 13. Storage-event fallback when BroadcastChannel is unavailable also propagates withdrawal.
  const sharedStorage = createSharedWorld('storage', 'accepted');
  const storageTabA = makeHarness({ pixelId: '888269353885959', shared: sharedStorage });
  const storageTabB = makeHarness({ pixelId: '888269353885959', shared: sharedStorage });
  const storageProviderA = attachProvider(storageTabA);
  const storageProviderB = attachProvider(storageTabB);
  storageProviderA.load();
  storageProviderB.load();
  storageTabA.withdrawButton.click();
  assert(storageProviderA.revoked === true && storageProviderB.revoked === true, 'storage sync fallback revokes provider in other open document');
  assert(storageTabA.appendedScripts.length === 0 && storageTabB.appendedScripts.length === 0, 'storage sync removes loader in both documents');

  console.log('Meta Pixel consent unit: PASS');
})();
