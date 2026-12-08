'use strict';

// Listening to the day's passages (#289). Runs the real player against a fake
// page and a fake audio element whose reading position and wall clock move
// separately, so buffering can be played out. Real phones still need a check.

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const SOURCE = process.env.JLS_AUDIO_JS || path.join(__dirname, '..', '..', 'plugins', 'jlife-scripture', 'assets', 'audio.js');
const settle = () => new Promise((resolve) => setImmediate(resolve));

const A = 'https://cdn.test/a.mp3';
const B = 'https://cdn.test/b.mp3';

function load(segments, passages = 3) {
	let clock = 0;
	let timers = [];
	const fetches = [];
	const seeks = [];
	const handlers = {};
	const audio = {
		readyState: 0, paused: true, ended: false, error: null, seeking: false, muted: false, time: 0, source: '',
		addEventListener(type, fn) { handlers[type] = fn; },
		get src() { return this.source; },
		set src(url) { Object.assign(this, { source: url, readyState: 0, time: 0, ended: false, error: null, seeking: false }); },
		get currentTime() { return this.time; },
		set currentTime(t) { seeks.push(t); Object.assign(this, { time: t, seeking: true, ended: false }); },
		play() { this.paused = false; return Promise.resolve(); },
		pause() { if (!this.paused) { this.paused = true; handlers.pause(); } }
	};
	const statuses = [];
	const buttons = Array.from({ length: passages }, (_, i) => {
		const status = { textContent: '' };
		statuses.push(status);
		const passage = { querySelector: (sel) => (sel === '.jls-audio-status' ? status : { textContent: `P${i}` }) };
		return {
			dataset: { listen: `listen ${i}`, pause: `pause ${i}`, resume: `resume ${i}` },
			classList: { toggle() {} },
			attributes: {},
			setAttribute(k, v) { this.attributes[k] = v; },
			closest: (sel) => (sel === '.jls-passage' ? passage : { after() {} }),
			addEventListener(type, fn) { this.click = fn; }
		};
	});
	const reader = {
		dataset: { jlsAudio: JSON.stringify({ endpoint: '/x', nonce: 'n', payload: 'p', text: { paused: 'paused', finished: 'finished', failed: 'failed', again: 'again' } }) },
		append() {},
		querySelector: () => ({ hidden: true, querySelector: () => ({}) }),
		querySelectorAll: (sel) => (sel === '.jls-listen' ? buttons : [])
	};
	vm.runInNewContext(fs.readFileSync(SOURCE, 'utf8'), {
		document: { querySelectorAll: () => [reader], createElement: () => audio },
		window: {}, navigator: {}, btoa, AbortController, Date: { now: () => clock },
		fetch: (url, options) => new Promise((resolve, reject) => {
			options.signal?.addEventListener('abort', () => reject(new Error('aborted')));
			fetches.push({
				ok: (list = segments) => resolve({ ok: true, json: async () => ({ segments: list, copyright: 'c' }) }),
				refuse: () => resolve({ ok: false }),
				fail: () => reject(new Error('network'))
			});
		}),
		setTimeout: (fn, ms) => { const t = { fn, at: clock + ms }; timers.push(t); return t; },
		clearTimeout: (t) => { timers = timers.filter((x) => x !== t); }
	});
	const page = {
		audio, fetches, seeks, statuses, handlers,
		tap: (i) => buttons[i].click(),
		label: (i) => buttons[i].attributes['aria-label'],
		// The browser has the file (or the seek) ready.
		ready() {
			if (audio.readyState === 0) {
				audio.readyState = 4;
				handlers.loadedmetadata();
			}
			if (audio.seeking) {
				audio.seeking = false;
				handlers.seeked();
			}
			if (!audio.paused) { handlers.playing(); }
		},
		// Wall time passes; the reading moves with it unless stalled or paused.
		run(ms, { stalled = false } = {}) {
			for (let i = 0; i < ms; i += 10) {
				clock += 10;
				if (!stalled && !audio.paused && !audio.seeking && audio.readyState > 0) {
					audio.time = Math.round((audio.time + 0.01) * 1000) / 1000;
				}
				const due = timers.filter((t) => t.at <= clock);
				timers = timers.filter((t) => t.at > clock);
				due.forEach((t) => t.fn());
				if (!stalled && clock % 250 === 0 && audio.readyState > 0) { handlers.timeupdate(); }
			}
		},
		async begin(i = 0) {
			page.tap(i);
			fetches.at(-1).ok();
			await settle();
			page.ready();
		}
	};
	return page;
}

const slice = (passage, url, start, end) => ({ passage, url, start, end });

test('buffering just before the end of a verse does not move on', async () => {
	const p = load([slice(0, A, 10, 12), slice(1, B, 5, 8)]);
	await p.begin();
	p.run(1600);
	p.run(5000, { stalled: true });
	assert.strictEqual(p.audio.src.startsWith(A), true, 'still the first passage after 5 s of buffering');
	p.run(300);
	assert.ok(p.audio.currentTime > 11.8 && p.audio.src.startsWith(A));
	p.run(200);
	assert.ok(p.audio.src.startsWith(B), 'moves on once the verse has been read');
});

test('pausing near the end holds the place, and resuming finishes the verse', async () => {
	const p = load([slice(0, A, 10, 12), slice(1, B, 5, 8)]);
	await p.begin();
	p.run(1700);
	p.tap(0);
	assert.strictEqual(p.label(0), 'resume 0');
	p.run(5000);
	assert.ok(p.audio.src.startsWith(A));
	const at = p.audio.currentTime;
	p.tap(0);
	p.run(100);
	assert.ok(p.audio.currentTime > at && p.audio.currentTime < 12);
	p.run(400);
	assert.ok(p.audio.src.startsWith(B));
	assert.strictEqual(p.fetches.length, 1);
});

test('a short gap in the same recording is skipped', async () => {
	const p = load([slice(0, A, 10, 12), slice(0, A, 12.4, 14)]);
	await p.begin();
	p.run(2050);
	assert.strictEqual(p.seeks.at(-1), 12.4);
	p.ready();
	p.run(100);
	assert.ok(p.audio.currentTime >= 12.4);
});

test('a passage that begins where the last one ended plays on without a seek', async () => {
	const p = load([slice(0, A, 10, 12), slice(1, A, 12, 14)]);
	await p.begin();
	const seeks = p.seeks.length;
	p.run(2100);
	assert.strictEqual(p.label(0), 'pause 1');
	assert.strictEqual(p.seeks.length, seeks);
	p.run(2100);
	assert.strictEqual(p.statuses[1].textContent, 'finished');
	assert.strictEqual(p.audio.paused, true);
});

test('choosing a passage close by in the same file goes to its exact start', async () => {
	const p = load([slice(0, A, 10, 12), slice(1, A, 10.5, 14)]);
	await p.begin();
	p.run(300);
	p.tap(0);
	p.tap(1);
	assert.strictEqual(p.seeks.at(-1), 10.5);
});

for (const how of ['fail', 'refuse', 'ok']) {
	test(`an older lookup that ends late (${how}) leaves newer playback alone`, async () => {
		const p = load([slice(0, A, 10, 20), slice(1, B, 5, 30)]);
		await p.begin();
		// The link breaks: fresh links are asked for. Meanwhile the reader picks passage 2.
		p.audio.error = { code: 2 };
		p.handlers.error();
		assert.strictEqual(p.fetches.length, 2);
		p.tap(0);
		p.tap(1);
		p.ready();
		p.run(500);
		p.fetches[1][how]([slice(0, 'https://cdn.test/new.mp3', 0, 9)]);
		await settle();
		p.run(500);
		assert.ok(p.audio.src.startsWith(B));
		assert.strictEqual(p.audio.paused, false);
		assert.strictEqual(p.label(1), 'pause 1');
		assert.strictEqual(p.statuses[1].textContent, '');
	});
}

test('rapid taps share one lookup and the last choice plays', async () => {
	const p = load([slice(0, A, 1, 2), slice(1, B, 5, 8), slice(2, A, 30, 40)]);
	for (const i of [0, 0, 1, 1, 2]) { p.tap(i); }
	assert.strictEqual(p.fetches.length, 1);
	p.fetches[0].ok();
	await settle();
	p.ready();
	assert.strictEqual(p.label(0), 'pause 2');
	assert.strictEqual(p.seeks.at(-1), 30);
});

test('a lookup cancelled by a tap starts nothing when it answers', async () => {
	const p = load([slice(0, A, 1, 2)]);
	p.tap(0);
	p.tap(0);
	p.fetches[0].ok();
	await settle();
	assert.strictEqual(p.audio.paused, true);
	assert.strictEqual(p.label(0), 'listen 0');
});

test('a failed or hanging lookup says so, and the next tap asks again', async () => {
	const p = load([slice(0, A, 1, 2)]);
	p.tap(0);
	p.fetches[0].refuse();
	await settle();
	assert.strictEqual(p.statuses[0].textContent, 'failed');
	p.tap(0);
	assert.strictEqual(p.fetches.length, 2);
	p.run(20100);
	await settle();
	assert.strictEqual(p.statuses[0].textContent, 'failed');
	p.tap(0);
	assert.strictEqual(p.fetches.length, 3);
});

test('a link that breaks while paused stays paused, then resumes at the same place', async () => {
	const p = load([slice(0, A, 10, 20)]);
	await p.begin();
	p.run(3000);
	p.tap(0);
	p.audio.error = { code: 2 };
	p.handlers.error();
	assert.strictEqual(p.fetches.length, 1, 'nothing until a tap');
	const at = p.audio.currentTime;
	p.tap(0);
	p.fetches[1].ok();
	await settle();
	p.ready();
	assert.strictEqual(p.seeks.at(-1), at);
	assert.strictEqual(p.audio.paused, false);
});
test('late events from the replaced source change nothing', async () => {
	const p = load([slice(0, A, 10, 12), slice(1, B, 5, 8)]);
	p.tap(0);
	p.fetches[0].ok();
	await settle();
	p.handlers.loadedmetadata();
	p.handlers.seeked();
	p.handlers.ended();
	p.handlers.error();
	assert.strictEqual(p.audio.muted, true, 'silent until the real seek');
	assert.strictEqual(p.fetches.length, 1);
	p.ready();
	assert.strictEqual(p.audio.currentTime, 10);
	assert.ok(p.audio.src.startsWith(A));
});
