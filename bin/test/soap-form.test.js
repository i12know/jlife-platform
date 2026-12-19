'use strict';

// The SOAP page script (#98): one textbox, autosave of the single text, a local
// backup that survives a dropped connection. Runs the real script against
// a minimal fake page, so no browser is needed.

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const SOURCE = fs.readFileSync(path.join(__dirname, '..', '..', 'plugins', 'jlife-challenges', 'assets', 'soap.js'), 'utf8');
const HEADINGS = ['S — Scripture', 'O — Observation', 'A — Application', 'P — Prayer'];
const TEMPLATE = HEADINGS.join('\n\n');
const KEY = 'jl-soap-1-20-7-d001';

// `carried` is the form's data-carried: a practice draft brought over for this day (#305),
// with one ticked group box, its note and its copied photo.
function load({ serverText = TEMPLATE, backup, status = 'draft', storageThrows = false, carried, entry = !!carried, store = new Map(), owner = '1-20', campaign = '7', day = 'd001', network, unsaved = false, busy, links = [], base } = {}) {
	if (backup !== undefined) { store.set(KEY, backup); }
	const timers = [];
	const fetches = [];
	const box = {
		value: serverText,
		defaultValue: serverText,
		handlers: {},
		addEventListener(type, fn) { (this.handlers[type] = this.handlers[type] || []).push(fn); },
		dispatchEvent() {},
		focus() {},
		setSelectionRange() {}
	};
	const saved = { textContent: '' };
	const tick = { checked: true, defaultChecked: true, value: '12', addEventListener() {} };
	const recover = { hidden: true, addEventListener(name, fn) { this[name] = fn; } };
	const sending = { now: false }; // busy.js: the form is being sent
	const events = {};
	const windowEvents = {};
	const note = { hidden: false };
	const photo = { hidden: false };
	const added = [];
	const parts = carried ? { '.jl-carried-note': note, '.jl-photo-preview': photo } : {};
	const form = {
		elements: { jl_text: box },
		dataset: {
			owner,
			campaign,
			day,
			status,
			unsaved: unsaved ? '1' : '',
			rest: '/wp-json/jlife/v1/soap/draft',
			nonce: 'nonce123',
			template: TEMPLATE,
			i18n: JSON.stringify({ saving: 'Saving…', saved: 'Draft saved', local: 'Saved on this device (offline)', restored: 'Restored your unsaved draft', save_failed: 'Could not save', review_restored: 'Review your writing' })
		},
		querySelector(sel) { return sel === '.jl-saved' ? saved : sel === '.jl-recover-writing' ? recover : (sel === 'input[name="jl_base"]' ? (base || null) : (parts[sel] || null)); },
		querySelectorAll(sel) {
			return carried && sel === 'input[name="jl_share_groups[]"]' ? [tick] : [];
		},
		appendChild(node) { added.push(node); },
		addEventListener(name, fn) { events[name] = fn; }
	};
	if (carried) { form.dataset.carried = carried; }
	if (entry) { form.dataset.entry = '1'; } // the server holds a record for this day
	const storage = storageThrows
		? { getItem() { throw new Error('blocked'); }, setItem() { throw new Error('blocked'); }, removeItem() { throw new Error('blocked'); } }
		: {
			getItem(k) { return store.has(k) ? store.get(k) : null; },
			setItem(k, v) { store.set(k, String(v)); },
			removeItem(k) { store.delete(k); }
		};
	const context = {
		document: {
			querySelector(sel) { return sel === 'form.jl-soap' ? form : null; },
			querySelectorAll(sel) { return sel === 'a.jl-daynav-link' ? links : []; },
			createElement() { return {}; }
		},
		localStorage: storage,
		window: { location: {}, jlifeBusy: busy || { isPending: () => sending.now, hold: () => () => {} }, addEventListener(name, fn) { windowEvents[name] = fn; } },
		fetch(url, opts) { fetches.push({ url, opts }); return network ? network() : Promise.resolve({ ok: true }); },
		setTimeout(fn, ms) { timers.push({ fn, ms }); return timers.length; },
		clearTimeout() {},
		Event: class { constructor(type) { this.type = type; } }
	};
	vm.createContext(context);
	vm.runInContext(SOURCE, context);
	return { form, window: context.window, box, saved, store, timers, fetches, tick, note, photo, added, recover, sending, events, windowEvents };
}

function type(page, text) {
	page.box.value = text;
	page.box.handlers.input.forEach((fn) => fn());
}

test('copies without a known owner are kept on the device but never restored across accounts', () => {
	const old = JSON.stringify({ text: 'private legacy draft' });
	const store = new Map([['jl-soap-7-d001', old], [KEY, old]]);
	for (const scope of [{ owner: '1-21' }, { owner: '2-20' }, { campaign: '8' }, { day: 'd002' }]) {
		assert.strictEqual(load({ store, ...scope }).box.value, TEMPLATE);
	}
	assert.strictEqual(store.get('jl-soap-7-d001'), old);
});

test('a single-text backup is restored when the server copy is empty or just the template', () => {
	const backup = JSON.stringify({ v: 2, text: 'S — Scripture\nLuke 3\n\nO — Observation\nseen' });
	assert.strictEqual(load({ backup, serverText: TEMPLATE }).box.value, 'S — Scripture\nLuke 3\n\nO — Observation\nseen');
	assert.strictEqual(load({ backup, serverText: '' }).box.value, 'S — Scripture\nLuke 3\n\nO — Observation\nseen');
});

test('a backup never overwrites what the server already holds', () => {
	const backup = JSON.stringify({ v: 2, text: 'older local text' });
	const page = load({ backup, serverText: 'S — Scripture\nsaved on the server' });
	assert.strictEqual(page.box.value, 'S — Scripture\nsaved on the server');
	assert.strictEqual(page.recover.hidden, false);
});

test('an empty or template-only backup restores nothing', () => {
	const empty = JSON.stringify({ scripture: '', observation: '', application: '', prayer: '' });
	assert.strictEqual(load({ backup: empty }).box.value, TEMPLATE);
	assert.strictEqual(load({ backup: JSON.stringify({ v: 2, text: TEMPLATE }) }).box.value, TEMPLATE);
	assert.strictEqual(load({ backup: 'not json' }).box.value, TEMPLATE);
});

test('typing is backed up at once and autosaved as ONE text after a pause', async () => {
	const page = load();
	type(page, 'S — Scripture\nJohn 1:14\n\nO — Observation\nThe Word');
	assert.strictEqual(JSON.parse(page.store.get(KEY)).text, 'S — Scripture\nJohn 1:14\n\nO — Observation\nThe Word');
	assert.strictEqual(page.fetches.length, 0, 'not on every keystroke');
	assert.strictEqual(page.timers[page.timers.length - 1].ms, 1500);

	await page.timers[page.timers.length - 1].fn();
	assert.strictEqual(page.fetches.length, 1);
	const sent = page.fetches[0];
	assert.strictEqual(sent.url, '/wp-json/jlife/v1/soap/draft');
	assert.strictEqual(sent.opts.headers['X-WP-Nonce'], 'nonce123');
	assert.deepStrictEqual(JSON.parse(sent.opts.body), {
		campaign_id: 7,
		day_key: 'd001',
		text: 'S — Scripture\nJohn 1:14\n\nO — Observation\nThe Word'
	});
	assert.strictEqual(page.saved.textContent, 'Draft saved');
	assert.strictEqual(page.store.has(KEY), false, 'the local backup is cleared once the server has it');
});

test('a submitted entry is only backed up, never autosaved over', () => {
	const page = load({ status: 'submitted', serverText: 'S — Scripture\nx' });
	type(page, 'S — Scripture\nedited');
	page.timers[page.timers.length - 1].fn();
	assert.strictEqual(page.fetches.length, 0);
	assert.ok(page.store.has(KEY));
});

test('restore a submitted edit explicitly and retain it after failed or unacknowledged POST', () => {
	const oldText = 'server submitted text';
	const edit = 'unsubmitted changes';
	const page = load({ status: 'submitted', serverText: oldText });
	type(page, edit);
	page.events.submit({ submitter: { value: 'submit' } });
	assert.strictEqual(JSON.parse(page.store.get(KEY)).text, edit);

	const failure = load({ status: 'submitted', serverText: edit, store: page.store, unsaved: true });
	assert.ok(failure.store.has(KEY), 'a POST error is not a server acknowledgement');
	const back = load({ status: 'submitted', serverText: oldText, store: page.store });
	assert.strictEqual(back.box.value, oldText);
	assert.strictEqual(back.recover.hidden, false);
	back.recover.click();
	assert.strictEqual(back.box.value, edit);
	assert.strictEqual(back.fetches.length, 0);

	load({ status: 'submitted', serverText: edit, store: page.store });
	assert.ok(!page.store.has(KEY), 'rendered persisted text acknowledges the write');
});

test('older autosave acknowledgements never clear newer typing', async () => {
	let reply;
	const page = load({ network: () => new Promise(resolve => { reply = resolve; }) });
	type(page, 'first sent version');
	const older = page.timers.at(-1).fn();
	type(page, 'newer unsaved typing');
	const copy = page.store.get(KEY);
	assert.ok(copy, 'the newer words have a device copy while the first request is in flight');
	reply({ ok: true });
	await older;
	assert.strictEqual(page.store.get(KEY), copy);

	const latest = page.timers.at(-1).fn();
	reply({ ok: true });
	await latest;
	assert.ok(!page.store.has(KEY));
});

test('browser-restored controls cannot change a fresh form, and a live form keeps its own edits', () => {
	const page = load({ carried: 'untouched', serverText: 'Server copy' });
	page.box.value = 'Browser refill from another day';
	page.tick.checked = false;
	let prevented = false;
	page.events.submit({ preventDefault() { prevented = true; } });
	assert.ok(prevented, 'restored controls require a fresh decision before the POST');
	assert.strictEqual(page.saved.textContent, 'Review your writing');
	assert.strictEqual(page.box.value, 'Server copy');
	assert.strictEqual(page.tick.checked, true);
	page.events.submit({});
	page.sending.now = true;
	prevented = false;
	page.events.submit({ preventDefault() { prevented = true; } });
	assert.ok(prevented, 'a form being sent is not sent again');
	page.sending.now = false;
	type(page, 'Text typed on this form');
	page.box.value = 'Browser reset its control';
	page.windowEvents.pageshow({ persisted: true });
	assert.strictEqual(page.box.value, 'Text typed on this form');
});

// The same page with the real busy.js: send(button) is a tap or Enter on the form,
// posts the submissions the browser would really send.
function loadWithBusy(options = {}) {
	const on = { click: [], submit: [], pageshow: [], navigate: [], navigateerror: [] };
	const listen = { addEventListener(name, fn) { on[name].push(fn); } };
	const window = { ...listen, navigation: listen, location: new URL('https://example.test/soap/?day=d001') };
	vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../plugins/jlife-challenges/assets/busy.js'), 'utf8'), { document: listen, window, URL });
	const control = (extra) => ({ classList: { add() {}, remove() {} }, setAttribute() {}, removeAttribute() {}, ...extra });
	const arrow = control({ href: 'https://example.test/soap/?day=d002', addEventListener(name, fn) { this[name] = fn; } });
	const page = load({ ...options, busy: window.jlifeBusy, links: [arrow] });
	const fire = (name, event = {}) => on[name].forEach((fn) => fn(event));
	const posts = [];
	const submit = (form, submitter) => {
		const event = { target: form, submitter, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
		if (form === page.form) { page.events.submit(event); }
		fire('submit', event);
		if (!event.defaultPrevented) { posts.push(submitter); fire('navigateerror'); fire('navigate'); }
	};
	page.form.method = 'post';
	page.form.requestSubmit = (submitter) => submit(page.form, submitter);
	const button = control({ value: 'submit' });
	const other = control({ value: 'other' });
	return { ...page, posts, fire, button, other, send: () => submit(page.form, button), sendOther: () => submit({ method: 'post' }, other), tapArrow: () => arrow.click({ button: 0, preventDefault() {} }) };
}
const settle = () => new Promise((resolve) => setImmediate(resolve));

test('a reflection being submitted stays locked through another action, with an autosave queued (#387 review)', async () => {
	const replies = [];
	const page = loadWithBusy({ network: () => new Promise((resolve) => replies.push(resolve)) });
	type(page, 'First words');
	page.timers.at(-1).fn(); // the autosave is under way
	type(page, 'First words, finished');
	const queued = page.timers.at(-1).fn(); // and a second one waits for it
	page.send();
	page.send();
	assert.deepStrictEqual(page.posts, [], 'the submission waits for the older draft request');
	replies[0]({ ok: true });
	await queued;
	await settle();
	assert.deepStrictEqual(page.posts, [page.button], 'sent once');
	assert.strictEqual(page.fetches.length, 1, 'the queued autosave is dropped');

	page.sendOther();
	page.send();
	type(page, 'Typed while waiting');
	const copy = page.store.get(KEY);
	assert.strictEqual(await page.timers.at(-1).fn(), false);
	page.tapArrow();
	page.fire('navigateerror'); // stopped: the first answer is still unknown
	page.send();
	assert.strictEqual(await page.timers.at(-1).fn(), false);
	assert.deepStrictEqual(page.posts, [page.button, page.other], 'no second submission');
	assert.strictEqual(page.fetches.length, 1, 'no autosave can overtake the submission');
	assert.strictEqual(page.store.get(KEY), copy, 'the newer writing stays on the device');
	assert.strictEqual(JSON.parse(copy).text, 'Typed while waiting');

	page.fire('pageshow', { persisted: true });
	page.send();
	assert.deepStrictEqual(page.posts, [page.button, page.other, page.button], 'usable after Back');
});

test('Submit chosen while a day arrow is saving: one submission, and the arrow does not leave', async () => {
	let reply;
	const page = loadWithBusy({ network: () => new Promise((resolve) => { reply = resolve; }) });
	type(page, 'My words');
	page.tapArrow();
	page.send();
	reply({ ok: true });
	await settle();
	assert.deepStrictEqual(page.posts, [page.button]);
	assert.strictEqual(page.window.location.href, undefined);
});

test('a failed autosave never claims a device copy when storage is blocked', async () => {
	const page = load({ storageThrows: true, network: () => Promise.resolve({ ok: false }) });
	type(page, 'My unsaved words');
	await page.timers.at(-1).fn();
	assert.strictEqual(page.saved.textContent, 'Could not save');
});

// Practice drafts carried into the Marathon (#305).
const PRACTICE = 'What I wrote in the practice period.';

function assertCarriedKept(page) {
	assert.strictEqual(page.tick.checked, true);
	assert.strictEqual(page.note.hidden, false);
	assert.strictEqual(page.photo.hidden, false);
	assert.strictEqual(page.added.length, 0, 'no jl_fresh field');
}

test('a backup written on the carried draft is an edit of it: it does not replace the draft', () => {
	const backup = JSON.stringify({ v: 2, text: PRACTICE + ' Edited offline.', carried: true });
	const page = load({ carried: 'untouched', serverText: PRACTICE, backup });
	assert.strictEqual(page.box.value, PRACTICE + ' Edited offline.', 'the offline edit is not lost');
	assertCarriedKept(page);
	assert.strictEqual(page.fetches.length, 0, 'nothing is sent, so never "fresh"');

	// Saving it still keeps the draft: the ticks go along, "fresh" does not.
	type(page, page.box.value);
	page.timers[page.timers.length - 1].fn();
	assert.deepStrictEqual(JSON.parse(page.fetches[0].opts.body), { campaign_id: 7, day_key: 'd001', text: PRACTICE + ' Edited offline.', share_groups: [12] });
});

// The database wins (#433 follow-up): device writing made without sight of the saved
// record is never applied over it, and the script never asks the server to replace it.
for (const [name, extra] of [['from before the deploy (no "carried")', {}], ['marked carried:false', { carried: false }]]) {
	test(`own writing in a backup ${name} is not applied over an untouched carried draft`, () => {
		const backup = JSON.stringify({ v: 2, text: 'My new words.', ...extra });
		const page = load({ carried: 'untouched', serverText: PRACTICE, backup });
		assert.strictEqual(page.box.value, PRACTICE, 'the page keeps what the server holds');
		assert.strictEqual(page.recover.hidden, true);
		assertCarriedKept(page);
		assert.strictEqual(page.fetches.length, 0);
		type(page, PRACTICE + ' One more line.');
		page.timers.at(-1).fn();
		assert.deepStrictEqual(JSON.parse(page.fetches[0].opts.body), { campaign_id: 7, day_key: 'd001', text: PRACTICE + ' One more line.', share_groups: [12] });
	});
}

test('a blank saved record (cleared, or photo only) is not refilled from the device by itself', () => {
	const backup = JSON.stringify({ v: 2, text: 'Written before it was cleared.' });
	for (const serverText of ['', TEMPLATE]) {
		const page = load({ entry: true, serverText, backup });
		assert.strictEqual(page.box.value, serverText);
		assert.strictEqual(page.recover.hidden, false, 'the person can still choose to restore it');
		assert.strictEqual(page.fetches.length, 0);
		page.recover.click();
		assert.strictEqual(page.box.value, 'Written before it was cleared.');
	}
});

test('a template-only backup does not replace a carried draft', () => {
	for (const backup of [{ v: 2, text: TEMPLATE, carried: false }, { v: 2, text: TEMPLATE }]) {
		const page = load({ carried: 'untouched', serverText: PRACTICE, backup: JSON.stringify(backup) });
		assert.strictEqual(page.box.value, PRACTICE);
		assertCarriedKept(page);
		assert.strictEqual(page.fetches.length, 0);
	}
});

test('a carried draft already changed on the server is never overwritten by a backup', () => {
	const page = load({ carried: 'edited', serverText: 'Changed online.', backup: JSON.stringify({ v: 2, text: 'old', carried: false }) });
	assert.strictEqual(page.box.value, 'Changed online.');
	assertCarriedKept(page);
});

test('blocked storage never breaks the form', () => {
	const page = load({ storageThrows: true });
	assert.doesNotThrow(() => type(page, 'S — Scripture\nstill typing'));
	assert.strictEqual(page.box.value, 'S — Scripture\nstill typing');
});

// No stale overwrite (P1A): the page sends the saved version it last saw, and moves
// it forward on its own successful save, so its next autosave or Submit is current.
test('autosave sends the page\'s saved version and adopts the new one', async () => {
	const base = { value: 'a'.repeat(64) };
	const page = load({ base, network: () => Promise.resolve({ ok: true, json: () => Promise.resolve({ version: 'b'.repeat(64) }) }) });
	type(page, 'S — Scripture\nJohn 1:14');
	await page.timers[page.timers.length - 1].fn();
	await new Promise((r) => setImmediate(r));
	assert.strictEqual(JSON.parse(page.fetches[0].opts.body).base, 'a'.repeat(64));
	assert.strictEqual(base.value, 'b'.repeat(64));
});

test('a refused stale autosave keeps the page\'s version and the device copy', async () => {
	const base = { value: 'a'.repeat(64) };
	const page = load({ base, network: () => Promise.resolve({ ok: false, status: 409, json: () => Promise.resolve({ code: 'jlife_entry_changed' }) }) });
	type(page, 'Old page words');
	await page.timers[page.timers.length - 1].fn();
	await new Promise((r) => setImmediate(r));
	assert.strictEqual(base.value, 'a'.repeat(64));
	assert.strictEqual(JSON.parse(page.store.get(KEY)).text, 'Old page words', 'nothing typed is lost');
});

test('a page without a saved version (older markup) sends no base', async () => {
	const page = load();
	type(page, 'Words');
	await page.timers[page.timers.length - 1].fn();
	assert.strictEqual('base' in JSON.parse(page.fetches[0].opts.body), false);
});
