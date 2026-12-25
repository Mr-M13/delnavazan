/**
 * ORP-SEC-004 / A-15.3 deterministic Node harness for theme/assets/js/pricing-region.js.
 *
 * Verifies stored/manual/default region selection renders the authoritative regional price
 * without making any network request or depending on an external geolocation endpoint.
 */
(() => {
  'use strict';
  const fs = require('fs');
  const path = require('path');
  const vm = require('vm');
  const source = fs.readFileSync(path.join(path.resolve(__dirname, '../..'), 'theme/assets/js/pricing-region.js'), 'utf8');
  const assert = (condition, message) => { if (!condition) throw new Error(message); };

  const regions = {
    US: {
      currency: 'USD', configured: true,
      display: '$55.00', displayPersian: '۵۵٬۰۰۰ دلار',
      instalmentDisplay: '$27.50', instalmentDisplayPersian: '۲۷٫۵ دلار',
      introductoryLabel: 'کلاس آشنایی رایگان است.',
    },
    AU: {
      currency: 'AUD', configured: true,
      display: 'A$250.00', displayPersian: '۲۵۰ دلار استرالیا',
      instalmentDisplay: 'A$125.00', instalmentDisplayPersian: '۱۲۵ دلار استرالیا',
      introductoryLabel: 'کلاس آشنایی رایگان است.',
    },
  };

  const makeElement = () => {
    const listeners = new Map();
    return {
      value: '',
      textContent: '',
      innerHTML: '',
      children: [],
      addEventListener(type, callback) { listeners.set(type, callback); },
      dispatch(type) { const callback = listeners.get(type); if (callback) callback({ currentTarget: this }); },
      appendChild(child) { this.children.push(child); },
    };
  };

  const run = (stored, options = {}) => {
    let saved = stored;
    let fetchCalls = 0;
    const select = makeElement();
    const amount = makeElement();
    const instalment = makeElement();
    const region = makeElement();
    const intro = makeElement();
    const elements = {
      '[data-dzn-pricing-select]': select,
      '[data-dzn-pricing-amount]': amount,
      '[data-dzn-pricing-instalment]': instalment,
      '[data-dzn-pricing-region]': region,
      '[data-dzn-pricing-intro]': intro,
    };
    const ledger = { querySelector(selector) { return elements[selector] || null; } };
    const document = {
      querySelector(selector) {
        if (options.missingLedger) return null;
        return selector === '[data-dzn-pricing]' ? ledger : null;
      },
      createElement() { return makeElement(); },
    };
    const window = {
      dznThemePricing: options.missingConfig ? undefined : {
        storageKey: 'dzn-pricing-region',
        defaultRegion: 'US',
        regions,
      },
      localStorage: {
        getItem() { if (options.throwStorage) throw new Error('storage access blocked'); return saved; },
        setItem(key, value) {
          if (options.throwStorage) throw new Error('storage access blocked');
          if (key === 'dzn-pricing-region') saved = value;
        },
      },
      fetch() { fetchCalls += 1; throw new Error('external network request attempted'); },
    };
    vm.runInNewContext(source, { window, document, console });
    return { select, amount, instalment, region, intro, fetchCalls: () => fetchCalls, saved: () => saved };
  };

  const fallback = run(null);
  assert(fallback.fetchCalls() === 0, 'Default render must make zero fetch requests');
  assert(fallback.select.value === 'US', 'Default region must select US');
  assert(fallback.amount.textContent === '۵۵٬۰۰۰ دلار', 'Default render must show authoritative US price');
  assert(fallback.instalment.textContent === '۲۷٫۵ دلار', 'Default render must show authoritative US instalment');

  const stored = run('AU');
  assert(stored.fetchCalls() === 0, 'Stored region render must make zero fetch requests');
  assert(stored.select.value === 'AU', 'Stored region must be selected');
  assert(stored.amount.textContent === '۲۵۰ دلار استرالیا', 'Stored region must show its authoritative price');
  assert(stored.instalment.textContent === '۱۲۵ دلار استرالیا', 'Stored region must show its authoritative instalment');

  const manual = run(null);
  manual.select.value = 'AU';
  manual.select.dispatch('change');
  assert(manual.fetchCalls() === 0, 'Manual selection must make zero fetch requests');
  assert(manual.saved() === 'AU', 'Manual selection must persist only the local region preference');
  assert(manual.amount.textContent === '۲۵۰ دلار استرالیا', 'Manual selection must update the displayed price');

  const invalid = run('ZZ');
  assert(invalid.fetchCalls() === 0, 'Invalid stored region must make zero fetch requests');
  assert(invalid.select.value === 'US', 'Invalid stored region must fall back to the configured default');

  const missingConfig = run(null, { missingConfig: true });
  assert(missingConfig.fetchCalls() === 0, 'Missing config must make zero fetch requests');
  assert(missingConfig.amount.textContent === '', 'Missing config must not attempt a price render');

  const missingLedger = run(null, { missingLedger: true });
  assert(missingLedger.fetchCalls() === 0, 'Missing ledger must make zero fetch requests');
  assert(missingLedger.amount.textContent === '', 'Missing ledger must not attempt a price render');

  const blockedStorage = run('AU', { throwStorage: true });
  assert(blockedStorage.fetchCalls() === 0, 'Blocked storage must make zero fetch requests');
  assert(blockedStorage.select.value === 'US', 'Blocked storage must fall back to the configured default');
  assert(blockedStorage.amount.textContent === '۵۵٬۰۰۰ دلار', 'Blocked storage must still render the default price');

  const blockedManual = run(null, { throwStorage: true });
  blockedManual.select.value = 'AU';
  blockedManual.select.dispatch('change');
  assert(blockedManual.fetchCalls() === 0, 'Blocked storage manual selection must make zero fetch requests');
  assert(blockedManual.amount.textContent === '۲۵۰ دلار استرالیا', 'Blocked storage manual selection must still update the price');

  const placeholder = run(null);
  placeholder.select.value = '';
  placeholder.select.dispatch('change');
  assert(placeholder.fetchCalls() === 0, 'Placeholder selection must make zero fetch requests');
  assert(placeholder.saved() === null, 'Placeholder selection must not persist a region');
  assert(placeholder.amount.textContent === '—', 'Placeholder selection must render neutral amount');
  assert(placeholder.instalment.textContent === '—', 'Placeholder selection must render neutral instalment');
  assert(placeholder.region.textContent !== '', 'Placeholder selection must render neutral region guidance');

  console.log('Pricing region lookup privacy unit passed');
})();
