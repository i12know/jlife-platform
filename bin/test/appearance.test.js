'use strict';

// Appearance on My Marathon (#420): Light, Dark or System, kept in this browser.
// Runs the real setting script and the real head script (read from the PHP
// source) against a minimal fake page, so no browser is needed; the colours
// themselves still need a browser check.

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const PLUGIN = path.join(__dirname, '..', '..', 'plugins', 'jlife-challenges');
const SOURCE = fs.readFileSync(path.join(PLUGIN, 'assets', 'appearance.js'), 'utf8');
const PHP = fs.readFileSync(path.join(PLUGIN, 'includes', 'appearance.php'), 'utf8');
// The head script, as PHP prints it: the one constant spliced into the literal.
const HEAD = (function () {
	const m = PHP.match(/return '<script>(.*)<\/script>';/);
	assert.ok(m, 'head script found');
	return m[1].replace('\' . JLIFE_CHALLENGES_APPEARANCE_KEY . \'', 'jlife-appearance');
}());

function storage(initial, { broken = false } = {}) {
	const data = new Map(Object.entries(initial));
	const calls = [];
	return {
		calls,
		data,
		breakNow() { broken = true; },
		getItem(k) { if (broken) { throw new Error('denied'); } return data.has(k) ? data.get(k) : null; },
		setItem(k, v) { if (broken) { throw new Error('denied'); } calls.push(['set', k, v]); data.set(k, String(v)); },
		removeItem(k) { if (broken) { throw new Error('denied'); } calls.push(['remove', k]); data.delete(k); }
	};
}

function root() {
	const attrs = {};
	return {
		attrs,
		setAttribute(k, v) { attrs[k] = v; },
		removeAttribute(k) { delete attrs[k]; },
		getAttribute(k) { return k in attrs ? attrs[k] : null; }
	};
}

function page(store) {
	const html = root();
	const status = { textContent: '' };
	const radios = ['system', 'light', 'dark'].map(function (value) {
		const r = { value, checked: value === 'system', handlers: {} };
		r.addEventListener = function (type, fn) { r.handlers[type] = fn; };
		return r;
	});
	const section = {
		hidden: true,
		getAttribute(k) { return { 'data-appearance-key': 'jlife-appearance', 'data-saved': 'Đã lưu.' }[k] || null; },
		querySelector(sel) { return sel === '.jl-appearance-status' ? status : null; },
		querySelectorAll(sel) { return sel === 'input[name=jl_appearance]' ? radios : []; }
	};
	const context = {
		document: {
			documentElement: html,
			querySelector(sel) { return sel === 'section.jl-appearance' ? section : null; }
		},
		window: { localStorage: store }
	};
	context.localStorage = store;
	vm.runInNewContext(SOURCE, context);
	function pick(value) {
		radios.forEach(function (r) { r.checked = r.value === value; });
		radios.find(function (r) { return r.value === value; }).handlers.change();
	}
	return { html, status, radios, section, pick };
}

function head(store) {
	const html = root();
	vm.runInNewContext(HEAD, { localStorage: store, document: { documentElement: html } });
	return html.getAttribute('data-theme');
}

test('the head script applies only a stored light or dark', function () {
	assert.strictEqual(head(storage({})), null, 'System: nothing set');
	assert.strictEqual(head(storage({ 'jlife-appearance': 'dark' })), 'dark');
	assert.strictEqual(head(storage({ 'jlife-appearance': 'light' })), 'light');
	assert.strictEqual(head(storage({ 'jlife-appearance': 'blue' })), null, 'anything else is ignored');
	assert.strictEqual(head(storage({ 'jlife-appearance': 'dark' }, { broken: true })), null, 'no storage: System, no error');
});

test('the setting shows the stored choice and unhides itself', function () {
	const p = page(storage({ 'jlife-appearance': 'dark' }));
	assert.strictEqual(p.section.hidden, false);
	assert.deepStrictEqual(p.radios.filter(function (r) { return r.checked; }).map(function (r) { return r.value; }), ['dark']);
	assert.strictEqual(p.status.textContent, '', 'nothing announced on load');
});

test('Light and Dark apply at once and persist; System forgets the choice', function () {
	const store = storage({});
	const p = page(store);
	p.pick('dark');
	assert.strictEqual(p.html.getAttribute('data-theme'), 'dark');
	assert.strictEqual(store.data.get('jlife-appearance'), 'dark');
	assert.strictEqual(p.status.textContent, 'Đã lưu.');
	p.pick('light');
	assert.strictEqual(p.html.getAttribute('data-theme'), 'light');
	assert.strictEqual(store.data.get('jlife-appearance'), 'light');
	p.pick('system');
	assert.strictEqual(p.html.getAttribute('data-theme'), null, 'the device decides again');
	assert.strictEqual(store.data.has('jlife-appearance'), false);
	assert.strictEqual(head(store), null, 'and the next page load agrees');
});

test('a later failed save clears the earlier Saved notice', function () {
	const store = storage({});
	const p = page(store);
	p.pick('dark');
	assert.strictEqual(p.status.textContent, 'Đã lưu.');
	store.breakNow();
	p.pick('light');
	assert.strictEqual(p.html.getAttribute('data-theme'), 'light', 'still applied to this page');
	assert.strictEqual(p.status.textContent, '', 'no stale Saved.');
	assert.strictEqual(store.data.get('jlife-appearance'), 'dark', 'the stored choice is unchanged');
});

test('without storage the choice still applies to this page and claims no save', function () {
	const p = page(storage({}, { broken: true }));
	assert.strictEqual(p.section.hidden, false);
	p.pick('light');
	assert.strictEqual(p.html.getAttribute('data-theme'), 'light');
	assert.strictEqual(p.status.textContent, '');
});
