'use strict';

const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = readFileSync(join(__dirname, '../../plugins/jlife-challenges/assets/roster.js'), 'utf8');

function fixture() {
  const handlers = new Map();
  const target = {
    addEventListener: (type, handler) => handlers.set(type, handler),
  };
  let content = '';
  const names = {
    set textContent(value) { content = value; },
    set innerHTML(value) { content = value; },
    hasChildNodes: () => content !== '',
  };
  const loading = { hidden: true };
  const status = { hidden: false };
  const count = { textContent: '(2 members)' };
  const panel = {
    dataset: { rosterUrl: '/wp-json/jlife/v1/group/roster', rosterNonce: 'synthetic', rosterCampaign: '2', rosterGroup: '6' },
    querySelector: (selector) => ({
      '[data-roster-names]': names,
      '[data-roster-loading]': loading,
      '[data-roster-status]': status,
    })[selector],
  };
  const details = {
    ...target,
    open: false,
    querySelector: (selector) => selector === '.jl-member-count' ? count : panel,
  };
  const document = { ...target, hidden: false, querySelector: () => details };
  const navigator = { onLine: true };
  const requests = [];
  const fetch = (url, options) => new Promise((resolve, reject) => requests.push({ url, options, resolve, reject }));
  const window = { ...target, fetch, AbortController };
  vm.runInNewContext(script, { window, document, navigator, fetch, AbortController });

  return {
    details, document, navigator, requests, status, count,
    html: () => content,
    fire: (event, detail) => handlers.get(event)(detail),
  };
}

const payload = (html, count = '(2 members)') => ({ ok: true, json: async () => ({ html, count }) });
const settle = () => new Promise(setImmediate);

test('history snapshots are cleared synchronously and Back needs a fresh roster response', async () => {
  const page = fixture();
  assert.equal(page.requests.length, 0);
  page.details.open = true;
  const opening = page.fire('toggle');
  const original = page.requests[0];
  assert.equal(original.options.cache, 'no-store');
  assert.equal(original.options.method, 'POST');
  assert.equal(original.options.mode, 'same-origin');
  assert.equal(original.options.headers['X-WP-Nonce'], 'synthetic');
  assert.deepEqual(JSON.parse(original.options.body), { campaign_id: 2, group_id: 6 });
  original.resolve(payload('<ul><li>OLD NAME</li></ul>'));
  await opening;
  assert.match(page.html(), /OLD NAME/);

  page.fire('pagehide', { persisted: true });
  assert.equal(page.html(), '');
  page.fire('pageshow', { persisted: true });
  assert.equal(page.html(), '');
  page.requests[1].resolve(payload('<p>1 additional member not displayed</p>', '(1 member)'));
  await settle();
  assert.doesNotMatch(page.html(), /OLD NAME/);
  assert.match(page.html(), /not displayed/);
  assert.equal(page.count.textContent, '(1 member)');
});

test('late responses cannot restore names after hide, and offline or denied Back stays empty', async () => {
  const page = fixture();
  page.details.open = true;
  const opening = page.fire('toggle');
  const original = page.requests[0];
  page.fire('pagehide', { persisted: true });
  assert.equal(original.options.signal.aborted, true);
  page.navigator.onLine = false;
  page.fire('pageshow', { persisted: true });
  assert.equal(page.requests.length, 1);
  original.resolve(payload('<li>STALE RESPONSE</li>'));
  await opening;
  assert.equal(page.html(), '');
  assert.equal(page.status.hidden, false);

  page.navigator.onLine = true;
  const online = page.fire('online');
  page.requests[1].resolve({ ok: false, json() { throw new Error('Never read denied content'); } });
  await online;
  assert.equal(page.html(), '');
  assert.equal(page.status.hidden, false);
});

test('a hidden or closed disclosure is emptied, including on a transport failure after reopening', async () => {
  const page = fixture();
  page.details.open = true;
  const opening = page.fire('toggle');
  page.requests[0].resolve(payload('<li>VISIBLE NAME</li>'));
  await opening;
  page.document.hidden = true;
  page.fire('visibilitychange');
  assert.equal(page.html(), '');
  page.document.hidden = false;
  const visible = page.fire('visibilitychange');
  page.requests[1].reject(new Error('network unavailable'));
  await visible;
  assert.equal(page.html(), '');
  assert.equal(page.status.hidden, false);
  page.details.open = false;
  await page.fire('toggle');
  assert.equal(page.requests.length, 2);
});
