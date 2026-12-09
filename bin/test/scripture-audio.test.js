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
// The file is there and playback has begun, so the player has made its start
// seek, and that has landed; but no sound ever follows.
const arriveSilently = (p) => {
	p.audio.readyState = 1;
	p.handlers.loadedmetadata();
	p.handlers.playing();
	p.audio.seeking = false;
	p.handlers.seeked();
};

const A = 'https://cdn.test/a.mp3';
const B = 'https://cdn.test/b.mp3';

function load(segments, passages = 3, { safari = false, quietSamePlace = false } = {}) {
	let clock = 0;
	let timers = [];
	const fetches = [];
	const seeks = [];
	const heard = [];
	const plays = [];
	const handlers = {};
	const audio = {
		readyState: 0, paused: true, ended: false, error: null, seeking: false, muted: false, time: 0, source: '',
		// Where the sound really comes from, which only iPhone Safari (`safari`) can
		// make differ from `time`: a #t= link reports its place without moving the
		// sound, and a seek made before playback has begun is reported, not heard.
		audible: 0, begun: false, fragment: null,
		addEventListener(type, fn) { handlers[type] = fn; },
		get src() { return this.source; },
		set src(url) {
			const at = /#t=([\d.]+)$/.exec(url);
			Object.assign(this, { source: url, readyState: 0, time: 0, audible: 0, begun: false, fragment: at ? Number(at[1]) : null, ended: false, error: null, seeking: false });
		},
		get currentTime() { return this.time; },
		set currentTime(t) {
			seeks.push(t);
			if (quietSamePlace && t === this.time) { return; } // A no-op: no seeking, no seeked.
			Object.assign(this, { time: t, seeking: true, ended: false });
			if (!safari || this.begun) { this.audible = t; }
		},
		play() {
			this.paused = false;
			return new Promise((resolve, reject) => plays.push(reject));
		},
		// A real pause event is queued, not immediate: with `late` the test delivers it.
		late: false,
		pause() { if (!this.paused) { this.paused = true; if (!this.late) { handlers.pause(); } } }
	};
	const statuses = [];
	const buttons = Array.from({ length: passages }, (_, i) => {
		const status = { textContent: '' };
		statuses.push(status);
		const passage = { querySelector: (sel) => (sel === '.jls-audio-status' ? status : { textContent: `P${i}` }) };
		return {
			dataset: { listen: `listen ${i}`, pause: `pause ${i}`, resume: `resume ${i}`, loading: `loading ${i}` },
			classes: {},
			classList: { toggle: (name, on) => { buttons[i].classes[name] = on; } },
			attributes: {},
			setAttribute(k, v) { this.attributes[k] = v; },
			closest: (sel) => (sel === '.jls-passage' ? passage : { after() {} }),
			addEventListener(type, fn) { this.click = fn; }
		};
	});
	const notice = { textContent: '' };
	const info = { hidden: true, open: false, querySelector: () => notice, addEventListener(type, fn) { this.toggle = fn; } };
	const reader = {
		dataset: { jlsAudio: JSON.stringify({ endpoint: '/x', nonce: 'n', payload: 'p', text: { loading: 'loading', paused: 'paused', finished: 'finished', failed: 'failed', again: 'again' } }) },
		append() {},
		querySelector: () => info,
		querySelectorAll: (sel) => (sel === '.jls-listen' ? buttons : [])
	};
	vm.runInNewContext(fs.readFileSync(SOURCE, 'utf8'), {
		document: { querySelectorAll: () => [reader], createElement: () => audio },
		window: {}, navigator: {}, btoa, AbortController, Date: { now: () => clock },
		fetch: (url, options) => new Promise((resolve, reject) => {
			options.signal?.addEventListener('abort', () => reject(new Error('aborted')));
			fetches.push({
				ok: (list = segments) => resolve({ ok: true, json: async () => ({ segments: list, copyright: 'c' }) }),
				refuse: (status) => resolve({ ok: false, status }),
				fail: () => reject(new Error('network'))
			});
		}),
		setTimeout: (fn, ms) => { const t = { fn, at: clock + ms }; timers.push(t); return t; },
		clearTimeout: (t) => { timers = timers.filter((x) => x !== t); }
	});
	const page = {
		audio, fetches, seeks, plays, statuses, handlers, info, notice,
		// What the button shows: waiting, playing, paused or nothing.
		shows: (i) => Object.keys(buttons[i].classes).filter((name) => buttons[i].classes[name]).join().replaceAll('jls-', ''),
		tap: (i) => buttons[i].click(),
		age: (ms) => { clock += ms; },
		label: (i) => buttons[i].attributes['aria-label'],
		// The browser has the file (or the seek) ready: metadata, then playback
		// begins (which is when the player makes its start seek), then the seek
		// lands, and Safari sends 'playing' again after a seek.
		ready() {
			if (audio.readyState === 0) {
				audio.readyState = 4;
				if (safari && audio.fragment !== null) { audio.time = audio.fragment; } // Reported, not heard.
				handlers.loadedmetadata();
				page.hear();
			}
			if (!audio.paused) {
				audio.begun = true;
				handlers.playing();
				page.hear();
			}
			if (audio.seeking) {
				audio.seeking = false;
				handlers.seeked();
				page.hear();
				if (!audio.paused) { handlers.playing(); }
			}
			page.hear();
		},
		// Every place the sound has come from while it could be heard.
		heard,
		hear() {
			if (!audio.muted && !audio.paused && audio.begun && !audio.seeking) { heard.push(audio.audible); }
		},
		// Wall time passes; the reading moves with it unless stalled or paused.
		run(ms, { stalled = false } = {}) {
			for (let i = 0; i < ms; i += 10) {
				clock += 10;
				if (!stalled && !audio.paused && !audio.seeking && audio.readyState > 0) {
					audio.time = Math.round((audio.time + 0.01) * 1000) / 1000;
					if (audio.begun) { audio.audible = Math.round((audio.audible + 0.01) * 1000) / 1000; }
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
	assert.deepStrictEqual([p.label(0), p.label(1), p.shows(1)], ['listen 0', 'pause 1', 'playing']);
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
	assert.strictEqual(p.label(2), 'pause 2');
	assert.strictEqual(p.seeks.at(-1), 30);
});

test('tapping again while it loads does not cancel; after five seconds it does, and the answer is kept', async () => {
	const p = load([slice(0, A, 1, 2)]);
	p.tap(0);
	for (const wait of [200, 1500, 3000]) {
		p.run(wait);
		p.tap(0);
		assert.deepStrictEqual([p.label(0), p.shows(0)], ['loading 0', 'waiting']);
	}
	p.run(400);
	p.tap(0);
	assert.deepStrictEqual([p.label(0), p.shows(0)], ['listen 0', '']);
	p.fetches[0].ok();
	await settle();
	assert.deepStrictEqual([p.audio.paused, p.label(0)], [true, 'listen 0']);
	p.tap(0);
	p.ready();
	assert.deepStrictEqual([p.fetches.length, p.audio.paused, p.shows(0)], [1, false, 'playing']);
});

test('a tap shows at once, and the ring turns until there is sound', async () => {
	const p = load([slice(0, A, 10, 20)]);
	p.tap(0);
	assert.deepStrictEqual([p.shows(0), p.statuses[0].textContent], ['waiting', 'loading']);
	p.fetches[0].ok();
	await settle();
	p.handlers.playing(); // Playing in name only: no data and no seek yet.
	assert.strictEqual(p.shows(0), 'waiting');
	p.ready();
	assert.deepStrictEqual([p.shows(0), p.statuses[0].textContent], ['playing', '']);
	p.run(1000);
	p.audio.readyState = 2;
	p.handlers.waiting();
	assert.strictEqual(p.shows(0), 'waiting');
	p.tap(0);
	assert.strictEqual(p.shows(0), 'paused', 'once heard, a tap always pauses');
});

test('a double tap starts the passage once and does not pause it', async () => {
	const p = load([slice(0, A, 10, 20), slice(1, B, 5, 8)]);
	await p.begin();
	p.run(1000);
	p.tap(1);
	p.ready();
	p.run(250);
	p.tap(1);
	assert.deepStrictEqual([p.audio.paused, p.shows(1)], [false, 'playing']);
	p.run(300);
	p.tap(1);
	assert.deepStrictEqual([p.audio.paused, p.shows(1)], [true, 'paused']);
});

test('one tap on another passage switches to it, silently until it is there', async () => {
	for (const url of [A, B]) {
		const p = load([slice(0, A, 10, 20), slice(1, url, 50, 60)]);
		await p.begin();
		p.run(1000);
		p.tap(1);
		assert.deepStrictEqual([p.audio.muted, p.shows(0), p.shows(1), p.label(0)], [true, '', 'waiting', 'listen 0']);
		p.ready();
		assert.deepStrictEqual([p.audio.muted, p.audio.paused, p.audio.currentTime, p.shows(1), p.fetches.length], [false, false, 50, 'playing', 1]);
	}
});

test('a seek that lands but never plays is noticed within 15 seconds, and so is the retry', async () => {
	const p = load([slice(0, A, 10, 60)]);
	p.tap(0);
	p.fetches[0].ok();
	await settle();
	// The file and the seek to verse 10 arrive; no sound ever follows.
	arriveSilently(p);
	assert.deepStrictEqual([p.audio.currentTime, p.shows(0), p.label(0)], [10, 'waiting', 'loading 0']);
	p.run(14900, { stalled: true });
	assert.strictEqual(p.fetches.length, 1, 'not before 15 seconds');
	p.run(200, { stalled: true });
	assert.strictEqual(p.fetches.length, 2, 'fresh links at 15 seconds, not 30');
	p.fetches[1].ok();
	await settle();
	arriveSilently(p);
	p.run(15100, { stalled: true });
	assert.deepStrictEqual([p.fetches.length, p.audio.paused, p.shows(0), p.statuses[0].textContent], [2, true, 'paused', 'failed']);
	assert.strictEqual(p.label(0), 'resume 0');
	p.run(60000, { stalled: true });
	assert.strictEqual(p.fetches.length, 2, 'bounded: nothing more until a tap');
});

test('switching to a passage in the same file that then never plays is noticed within 15 seconds', async () => {
	const p = load([slice(0, A, 10, 20), slice(1, A, 50, 60)]);
	await p.begin();
	p.run(3000);
	p.tap(1);
	p.audio.seeking = false;
	p.handlers.seeked(); // Arrived at 50, but silent.
	p.audio.readyState = 2;
	p.run(15100, { stalled: true });
	assert.strictEqual(p.fetches.length, 2);
});

test('steady reading, pause and resume never set the watchdog off', async () => {
	const p = load([slice(0, A, 10, 100)]);
	await p.begin();
	p.run(40000);
	p.tap(0);
	p.run(60000);
	p.tap(0);
	p.run(40000);
	assert.deepStrictEqual([p.fetches.length, p.audio.paused, p.shows(0)], [1, false, 'playing']);
});

// The stall watch, case by case (#397): fifteen seconds without the reading
// moving on by itself, counted from the last time it did.
const buffer = (p, ms) => {
	p.audio.readyState = 2;
	p.handlers.waiting();
	p.run(ms, { stalled: true });
	p.audio.readyState = 4;
	p.handlers.playing();
};

// Seek events in the order browsers send them (#397). The HTML seek steps
// clear `seeking`, then fire timeupdate, then seeked: the jump arrives
// before its seeked, and must not count as reading.
const landed = (p) => {
	p.audio.seeking = false;
	p.handlers.timeupdate();
	p.handlers.seeked();
};

test('Codex fixture: a silent start whose seek completes at 12 s still recovers at 15 s', async () => {
	const p = load([slice(0, A, 10, 60)]);
	p.tap(0);
	p.fetches[0].ok();
	await settle();
	p.audio.readyState = 1;
	p.handlers.loadedmetadata();
	p.handlers.playing(); // Seeks to verse 10.
	p.run(12000, { stalled: true });
	landed(p); // timeupdate at 10 s, then seeked; no sound follows.
	p.run(2900, { stalled: true });
	assert.strictEqual(p.fetches.length, 1);
	p.run(200, { stalled: true });
	assert.strictEqual(p.fetches.length, 2, 'fresh links at 15 s, not 27');
	p.fetches[1].ok();
	await settle();
	p.audio.readyState = 1;
	p.handlers.loadedmetadata();
	p.handlers.playing();
	p.run(12000, { stalled: true });
	landed(p);
	p.run(3100, { stalled: true });
	assert.deepStrictEqual([p.fetches.length, p.audio.paused, p.statuses[0].textContent], [2, true, 'failed'], 'the retry is held to 15 s too');
});

test('a seek the browser makes by itself while loading: seeking first, and that is not reading', async () => {
	const p = load([slice(0, A, 10, 60)]);
	p.tap(0);
	p.fetches[0].ok();
	await settle();
	// The browser moves to 10 itself, after loadedmetadata (as a start-time link did).
	Object.assign(p.audio, { readyState: 1, time: 10, seeking: true });
	p.handlers.loadedmetadata();
	p.handlers.seeking();
	p.run(5000, { stalled: true });
	landed(p);
	p.run(9900, { stalled: true });
	assert.strictEqual(p.fetches.length, 1);
	p.run(200, { stalled: true });
	assert.strictEqual(p.fetches.length, 2);
});

test('a seek from outside the page (lock screen) is not reading', async () => {
	const p = load([slice(0, A, 10, 100)]);
	await p.begin();
	p.run(5000);
	Object.assign(p.audio, { time: 50, seeking: true });
	p.handlers.seeking();
	p.run(2000, { stalled: true });
	landed(p);
	p.run(12900, { stalled: true });
	assert.strictEqual(p.fetches.length, 1, 'not before 20 s: 15 s from the last reading, at 5 s');
	p.run(200, { stalled: true });
	assert.strictEqual(p.fetches.length, 2);
});

test('a seek replaced by another: the late seeked of the first does not end the second', async () => {
	const p = load([slice(0, A, 10, 100), slice(1, A, 150, 200), slice(2, A, 250, 300)]);
	await p.begin();
	p.run(5000);
	p.tap(1); // Seeking to 150 ...
	p.tap(2); // ... replaced by a seek to 250.
	p.handlers.seeked(); // The first one's seeked, already queued, while the second goes on.
	p.run(5000, { stalled: true });
	p.audio.time = 250.3; // Browsers may land a little past the target.
	landed(p); // The second seek completes; no sound.
	p.run(9900, { stalled: true });
	assert.strictEqual(p.fetches.length, 1);
	p.run(200, { stalled: true });
	assert.strictEqual(p.fetches.length, 2, '15 s from the last switch');
});

test('a seek dropped by a new source does not block reading the new file', async () => {
	const p = load([slice(0, A, 10, 100), slice(1, A, 150, 200), slice(2, B, 0, 60)]); // B from its start: no seek follows.
	await p.begin();
	p.run(3000);
	p.tap(1); // A seek begins and is never finished ...
	p.tap(2); // ... because another file is loaded: no seeked will come.
	p.ready();
	p.run(40000);
	assert.deepStrictEqual([p.fetches.length, p.audio.paused, p.audio.src.startsWith(B)], [1, false, true]);
});

test('every order, then reading: no false stall', async () => {
	const p = load([slice(0, A, 10, 100), slice(1, A, 150, 200)]);
	await p.begin();
	p.run(4000);
	p.tap(1);
	landed(p);
	p.handlers.playing();
	p.run(40000);
	assert.deepStrictEqual([p.fetches.length, p.audio.paused], [1, false]);
});

test('a short buffer just before the watch looks is not a stall', async () => {
	const p = load([slice(0, A, 10, 100)]);
	await p.begin();
	p.run(14950);
	buffer(p, 60); // Across the 15-second mark.
	p.run(30000);
	assert.deepStrictEqual([p.fetches.length, p.audio.paused, p.audio.src.startsWith(A), p.shows(0)], [1, false, true, 'playing']);
});

test('short buffers again and again, each just before a mark, are not a stall', async () => {
	const p = load([slice(0, A, 10, 200)]);
	await p.begin();
	for (let i = 0; i < 8; i++) {
		p.run(13000);
		buffer(p, 1990);
	}
	assert.deepStrictEqual([p.fetches.length, p.audio.paused], [1, false]);
});

test('sustained buffering is a stall 15 seconds after the reading last moved', async () => {
	const p = load([slice(0, A, 10, 100)]);
	await p.begin();
	p.run(5000);
	p.audio.readyState = 2;
	p.handlers.waiting();
	assert.strictEqual(p.shows(0), 'waiting');
	p.run(14700, { stalled: true });
	assert.strictEqual(p.fetches.length, 1, 'not yet: 15 s since it last moved');
	p.run(400, { stalled: true });
	assert.strictEqual(p.fetches.length, 2, 'fresh links at 20 s: 15 after the last reading, not 30');
});

test('another passage starts the count afresh, and its seek is not reading', async () => {
	const p = load([slice(0, A, 10, 100), slice(1, A, 150, 200)]);
	await p.begin();
	p.run(14900);
	p.tap(1);
	p.ready();
	p.run(14900, { stalled: true });
	assert.strictEqual(p.fetches.length, 1, 'a fresh 15 s from the switch');
	p.run(200, { stalled: true });
	assert.strictEqual(p.fetches.length, 2);

	const q = load([slice(0, A, 10, 100), slice(1, A, 150, 200)]);
	await q.begin();
	q.run(14900);
	q.tap(1);
	q.ready();
	q.run(40000);
	assert.deepStrictEqual([q.fetches.length, q.audio.paused], [1, false], 'switching and reading on is fine');
});

test('resume starts the count afresh; a long pause is not a stall', async () => {
	const p = load([slice(0, A, 10, 100)]);
	await p.begin();
	p.run(10000);
	p.tap(0);
	p.run(60000);
	p.tap(0);
	p.ready();
	p.run(14900, { stalled: true });
	assert.strictEqual(p.fetches.length, 1, 'counted from the resume, not from before the pause');
	p.run(200, { stalled: true });
	assert.strictEqual(p.fetches.length, 2);
});

test('pausing during recovery holds; resuming gets one retry again, and no more', async () => {
	const p = load([slice(0, A, 10, 100)]);
	await p.begin();
	p.run(3000);
	p.run(15100, { stalled: true });
	assert.strictEqual(p.fetches.length, 2, 'recovery under way');
	p.tap(0); // Pause while the fresh links are looked up.
	p.fetches[1].ok();
	await settle();
	p.run(60000);
	assert.deepStrictEqual([p.audio.paused, p.shows(0), p.fetches.length], [true, 'paused', 2], 'the late answer does not start it');
	p.tap(0);
	if (p.fetches.length > 2) {
		p.fetches.at(-1).ok();
		await settle();
	}
	p.ready();
	const looked = p.fetches.length;
	p.run(30000);
	assert.deepStrictEqual([p.fetches.length, p.audio.paused], [looked, false], 'reads on');
	p.run(15100, { stalled: true });
	assert.strictEqual(p.fetches.length, looked + 1, 'one retry');
	p.fetches.at(-1).ok();
	await settle();
	p.ready();
	p.run(15100, { stalled: true });
	p.run(60000, { stalled: true });
	assert.deepStrictEqual([p.fetches.length, p.audio.paused, p.statuses[0].textContent], [looked + 1, true, 'failed'], 'then it stops and waits for a tap');
});

test('a reading that stands still gets fresh links once, then says so and keeps the place', async () => {
	const p = load([slice(0, A, 10, 60)]);
	await p.begin();
	p.run(20000);
	assert.strictEqual(p.fetches.length, 1, 'no alarm while it reads');
	const at = p.audio.currentTime;
	p.run(30100, { stalled: true });
	assert.strictEqual(p.fetches.length, 2);
	p.fetches[1].ok();
	await settle();
	p.run(15100, { stalled: true });
	assert.deepStrictEqual([p.fetches.length, p.audio.paused, p.shows(0), p.statuses[0].textContent], [2, true, 'paused', 'failed']);
	assert.ok(!p.statuses[0].className.includes('jls-quiet'), 'a problem is visible');
	p.tap(0);
	p.fetches[2].ok();
	await settle();
	p.ready();
	assert.deepStrictEqual([p.audio.currentTime, p.shows(0)], [at, 'playing']);
});

test('after a failure, another passage gets fresh links and its own start', async () => {
	const p = load([slice(0, A, 10, 20), slice(1, B, 5, 8)]);
	await p.begin();
	p.run(1000);
	p.audio.error = { code: 2 };
	p.handlers.error();
	p.fetches[1].fail();
	await settle();
	assert.deepStrictEqual([p.shows(0), p.statuses[0].textContent], ['paused', 'failed']);
	p.tap(1);
	assert.strictEqual(p.fetches.length, 3);
	p.fetches[2].ok();
	await settle();
	p.ready();
	assert.deepStrictEqual([p.audio.currentTime, p.shows(0), p.shows(1)], [5, '', 'playing']);
});

test('when every lookup slot is busy it asks once more', async () => {
	const p = load([slice(0, A, 1, 2)]);
	p.tap(0);
	p.fetches[0].refuse(503);
	await settle();
	assert.strictEqual(p.shows(0), 'waiting');
	p.run(2000);
	await settle();
	p.fetches[1].refuse(503);
	await settle();
	assert.deepStrictEqual([p.fetches.length, p.statuses[0].textContent], [2, 'failed']);
});

test('the notice opens without listening, and a tap shares its lookup', async () => {
	const p = load([slice(0, A, 1, 2)]);
	assert.strictEqual(p.info.hidden, false);
	assert.strictEqual(p.fetches.length, 0);
	p.info.open = true;
	p.info.toggle();
	assert.strictEqual(p.notice.textContent, 'loading');
	p.tap(0);
	p.fetches[0].ok();
	await settle();
	p.ready();
	assert.deepStrictEqual([p.fetches.length, p.notice.textContent, p.shows(0)], [1, 'c', 'playing']);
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

// The reader's latest choice wins, whatever order late media events come in.
const EVENTS = ['loadedmetadata', 'seeked', 'playing', 'pause', 'timeupdate', 'ended', 'error'];
const ORDERS = EVENTS.flatMap((a) => EVENTS.flatMap((b) => EVENTS.map((c) => [a, b, c]))).filter((o) => new Set(o).size === 3);
const deliver = (p, order) => order.forEach((type) => p.handlers[type]());

test('choosing another passage of the same file while loadedmetadata is queued', async () => {
	const p = load([slice(0, A, 10, 20), slice(1, A, 50, 60)]);
	p.tap(0);
	p.fetches[0].ok();
	await settle();
	p.audio.readyState = 4; // Ready, but the event has not been delivered.
	p.tap(0);
	p.tap(1);
	p.handlers.loadedmetadata();
	assert.strictEqual(p.label(1), 'loading 1', 'the new place is not heard yet');
	p.ready(); // Playback begins: the seek to the latest choice, then it lands.
	assert.deepStrictEqual([p.seeks.at(-1), p.audio.currentTime, p.label(1)], [50, 50, 'pause 1']);
});

test('a media error delivered before the pause event does not restart playback', async () => {
	const p = load([slice(0, A, 10, 20)]);
	await p.begin();
	p.run(3000);
	p.audio.late = true;
	p.audio.error = { code: 2 };
	p.tap(0);
	p.handlers.error();
	p.handlers.pause();
	await settle();
	assert.strictEqual(p.fetches.length, 1);
	assert.strictEqual(p.audio.paused, true);
	assert.strictEqual(p.label(0), 'resume 0');
});

test('after Pause, no order of late events plays, looks up or moves', async () => {
	for (const error of [null, { code: 2 }]) {
		for (const order of ORDERS) {
			const p = load([slice(0, A, 10, 20), slice(1, B, 5, 8)]);
			await p.begin();
			p.run(1000);
			Object.assign(p.audio, { late: true, error });
			p.tap(0);
			const [at, plays] = [p.audio.currentTime, p.plays.length];
			deliver(p, order);
			await settle();
			assert.deepStrictEqual([p.audio.paused, p.label(0), p.audio.currentTime, p.plays.length, p.fetches.length], [true, 'resume 0', at, plays, 1], order.join());
		}
	}
});

test('after choosing a passage, no order of late events leaves it', async () => {
	for (const url of [A, B]) {
		for (const readyState of [0, 4]) {
			for (const order of ORDERS) {
				const p = load([slice(0, A, 10, 20), slice(1, url, 50, 60)]);
				p.tap(0);
				p.fetches[0].ok();
				await settle();
				p.audio.readyState = readyState;
				p.audio.late = true;
				p.tap(0);
				p.tap(1);
				deliver(p, order);
				p.ready();
				assert.deepStrictEqual([p.audio.paused, p.audio.currentTime, p.audio.muted, p.label(1), p.fetches.length], [false, 50, false, 'pause 1', 1], `${url} ${readyState} ${order}`);
			}
		}
	}
});

test('pause then resume before any event arrives keeps playing from the same place', async () => {
	for (const order of ORDERS) {
		const p = load([slice(0, A, 10, 20)]);
		await p.begin();
		p.run(1000);
		p.audio.late = true;
		const at = p.audio.currentTime;
		p.tap(0);
		p.tap(0);
		deliver(p, order);
		assert.deepStrictEqual([p.audio.paused, p.audio.currentTime, p.label(0), p.fetches.length], [false, at, 'pause 0', 1], order.join());
	}
});

test('Pause while links are being renewed keeps the place', async () => {
	for (const how of ['ok', 'fail']) {
		const p = load([slice(0, A, 10, 20), slice(0, A, 30, 40)]);
		await p.begin();
		p.run(3000);
		const at = p.audio.currentTime;
		p.audio.error = { code: 2 };
		p.handlers.error();
		p.tap(0);
		p.fetches[1][how]();
		await settle();
		assert.deepStrictEqual([p.audio.paused, p.label(0), p.statuses[0].textContent], [true, 'resume 0', 'paused']);
		p.tap(0);
		if (how === 'fail') { p.fetches[2].ok(); } // The good answer was kept.
		await settle();
		p.ready();
		assert.deepStrictEqual([p.audio.paused, p.audio.currentTime, p.fetches.length], [false, at, how === 'ok' ? 2 : 3]);
	}
});

test('a browser that pauses the element when a link fails (Chrome) still gets fresh links', async () => {
	for (const order of [['error', 'pause'], ['pause', 'error']]) {
		const p = load([slice(0, A, 10, 20)]);
		await p.begin();
		p.run(3000);
		const at = p.audio.currentTime;
		Object.assign(p.audio, { paused: true, error: { code: 2 } });
		deliver(p, order);
		p.fetches[1].ok();
		await settle();
		p.ready();
		assert.deepStrictEqual([p.audio.paused, p.audio.currentTime, p.label(0)], [false, at, 'pause 0']);
	}
});

test('the lock screen can pause and resume', async () => {
	const p = load([slice(0, A, 10, 12), slice(1, B, 5, 8)]);
	await p.begin();
	p.audio.pause();
	assert.strictEqual(p.label(0), 'resume 0');
	p.audio.play();
	p.handlers.playing();
	assert.strictEqual(p.label(0), 'pause 0');
	p.run(2200);
	assert.ok(p.audio.src.startsWith(B));
});

test('a refused play() from before the latest tap changes nothing', async () => {
	const p = load([slice(0, A, 10, 20)]);
	await p.begin();
	const refused = p.plays.at(-1);
	p.age(600);
	p.tap(0);
	p.tap(0);
	refused(Object.assign(new Error(), { name: 'NotAllowedError' }));
	await settle();
	assert.strictEqual(p.label(0), 'pause 0');
	p.plays.at(-1)(Object.assign(new Error(), { name: 'NotAllowedError' }));
	await settle();
	assert.strictEqual(p.statuses[0].textContent, 'again');
});

test('pausing in the moment a range or file ends, then resuming, goes on to the next', async () => {
	for (const end of [12, null]) {
		const p = load([slice(0, A, 10, end), slice(1, B, 5, 8)]);
		await p.begin();
		p.age(600);
		Object.assign(p.audio, { time: 12, ended: end === null, paused: end === null });
		p.tap(0);
		p.tap(0);
		assert.ok(p.audio.src.startsWith(B));
		assert.strictEqual(p.label(1), 'loading 1');
	}
});

test('with links too old: resume keeps the place, another passage starts at its own start', async () => {
	for (const [choice, want] of [[0, 'place'], [1, 50]]) {
		const p = load([slice(0, A, 10, 20), slice(1, A, 50, 60)]);
		await p.begin();
		p.run(3000);
		const at = p.audio.currentTime;
		p.tap(0);
		p.age(24 * 3600 * 1000);
		p.tap(choice);
		p.fetches[1].ok();
		await settle();
		p.ready();
		assert.deepStrictEqual([p.audio.currentTime, p.label(0)], [want === 'place' ? at : want, choice ? 'listen 0' : 'pause 0']);
	}
});

// iPhone Safari, first play of a verse range (#289; hosted QA, Day 11, John
// 1:29-34): the recording began at verse 1, while currentTime said verse 29.
// Pause and resume put it right. The fixtures below give the fake element
// Safari's two observed habits (see `safari` in load()): a #t= link reports
// its place without moving the sound, and a seek made before playback has begun
// is reported, not heard. Position numbers alone cannot show this, so they
// also check where the sound really comes from (`audible`) and that it was
// never heard from anywhere else.
const RANGES = { English: [192.95, 244.65], Vietnamese: [187.34, 238.85] };

for (const [language, [start, end]] of Object.entries(RANGES)) {
	test(`Safari, ${language}: the first tap plays from the start of the range, never from the start of the chapter`, async () => {
		const p = load([slice(0, A, start, end)], 1, { safari: true });
		p.tap(0);
		p.fetches[0].ok();
		await settle();
		assert.ok(!p.audio.src.includes('#'), 'no start-time link: Safari would report it and ignore it');
		// The file is there; nothing may be heard yet, and no seek has been made.
		p.audio.readyState = 4;
		p.handlers.loadedmetadata();
		assert.deepStrictEqual([p.audio.muted, p.seeks.length], [true, 0]);
		// Playback begins, silently, from the start of the file: now the seek.
		p.audio.begun = true;
		p.handlers.playing();
		assert.deepStrictEqual([p.seeks, p.audio.muted, p.audio.seeking, p.shows(0)], [[start], true, true, 'waiting']);
		// The seek lands: only now is there sound.
		p.audio.seeking = false;
		p.handlers.seeked();
		p.handlers.playing(); // Safari sends it again after a seek.
		p.hear();
		assert.deepStrictEqual([p.audio.muted, p.shows(0), p.label(0), p.audio.audible], [false, 'playing', 'pause 0', start]);
		assert.strictEqual(p.seeks.length, 1, 'one seek, and no loop');
		p.run(2000);
		assert.ok(p.heard.length > 0 && Math.min(...p.heard) >= start, 'the sound was never heard from before the range');
		assert.ok(p.audio.audible > start + 1.9 && p.audio.audible < start + 2.1);
	});
}

test('Safari: the whole first tap through ready() is heard only from the range', async () => {
	const p = load([slice(0, A, 192.95, 244.65), slice(1, B, 5, 8)], 2, { safari: true });
	await p.begin();
	assert.deepStrictEqual([p.audio.audible, p.audio.muted, p.shows(0)], [192.95, false, 'playing']);
	assert.ok(Math.min(...p.heard) >= 192.95);
});

test('Safari: pausing before the start seek has been made keeps the place, and resuming gets there', async () => {
	const p = load([slice(0, A, 192.95, 244.65)], 1, { safari: true });
	p.tap(0);
	p.fetches[0].ok();
	await settle();
	p.audio.readyState = 4;
	p.handlers.loadedmetadata(); // Ready, but playback has not begun.
	p.run(5100, { stalled: true });
	p.tap(0);
	assert.deepStrictEqual([p.audio.paused, p.label(0), p.audio.muted], [true, 'resume 0', true]);
	p.run(5000);
	p.tap(0);
	p.ready();
	assert.deepStrictEqual([p.audio.audible, p.audio.muted, p.shows(0), p.fetches.length], [192.95, false, 'playing', 1]);
	assert.ok(p.heard.length > 0 && Math.min(...p.heard) >= 192.95);
});

test('Safari: playing again after the seek does not seek again', async () => {
	const p = load([slice(0, A, 192.95, 244.65)], 1, { safari: true });
	await p.begin();
	for (let i = 0; i < 5; i++) { p.handlers.playing(); p.run(250); }
	assert.deepStrictEqual(p.seeks, [192.95]);
});

test('Safari: a passage from the start of a file needs no seek', async () => {
	const p = load([slice(0, A, 0, 20)], 1, { safari: true });
	await p.begin();
	assert.deepStrictEqual([p.seeks.length, p.audio.audible, p.audio.muted, p.shows(0)], [0, 0, false, 'playing']);
});

test('Safari: switching to another passage and moving on by itself both start at the range', async () => {
	const p = load([slice(0, A, 10, 12), slice(1, B, 187.34, 238.85), slice(2, A, 300, 310)], 3, { safari: true });
	await p.begin(0);
	p.run(1000);
	p.tap(1); // Another file: silent until it is there.
	assert.strictEqual(p.audio.muted, true);
	p.ready();
	assert.deepStrictEqual([p.audio.audible, p.audio.muted, p.shows(1), p.fetches.length], [187.34, false, 'playing', 1]);
	p.run(1000);
	p.tap(2); // Back to the first file, a later place.
	p.ready();
	assert.deepStrictEqual([p.audio.audible, p.audio.muted, p.shows(2)], [300, false, 'playing']);
	assert.ok(p.heard.every((at) => at >= 10), 'never from the start of a chapter');
	assert.ok(![...p.heard].some((at) => at < 10));
});

test('Safari: automatic progression into a later file starts at its range', async () => {
	const p = load([slice(0, A, 10, 12), slice(1, B, 187.34, 238.85)], 2, { safari: true });
	await p.begin();
	p.run(2100);
	assert.strictEqual(p.audio.src, B);
	assert.strictEqual(p.audio.muted, true);
	p.ready();
	assert.deepStrictEqual([p.audio.audible, p.audio.muted, p.shows(1)], [187.34, false, 'playing']);
});

test('Safari: a start that never plays is still noticed at 15 seconds, with one retry', async () => {
	const p = load([slice(0, A, 192.95, 244.65)], 1, { safari: true });
	p.tap(0);
	p.fetches[0].ok();
	await settle();
	p.audio.readyState = 4;
	p.handlers.loadedmetadata(); // Metadata, but playback never begins.
	p.run(14900, { stalled: true });
	assert.strictEqual(p.fetches.length, 1);
	p.run(200, { stalled: true });
	assert.strictEqual(p.fetches.length, 2);
	p.fetches[1].ok();
	await settle();
	p.audio.readyState = 4;
	p.handlers.loadedmetadata();
	p.run(15100, { stalled: true });
	assert.deepStrictEqual([p.fetches.length, p.audio.paused, p.statuses[0].textContent], [2, true, 'failed']);
	p.run(60000, { stalled: true });
	assert.strictEqual(p.fetches.length, 2, 'bounded');
	assert.deepStrictEqual(p.seeks, [], 'no seek was made to a file that never played');
});

test('Safari: the lock screen resuming a start that is not yet in place still seeks to it', async () => {
	const p = load([slice(0, A, 192.95, 244.65)], 1, { safari: true });
	p.tap(0);
	p.fetches[0].ok();
	await settle();
	p.audio.readyState = 4;
	p.handlers.loadedmetadata();
	p.run(5100, { stalled: true });
	p.tap(0); // Paused before playback began.
	p.audio.paused = false; // The lock screen plays it.
	p.audio.begun = true;
	p.handlers.playing();
	p.ready();
	assert.deepStrictEqual([p.audio.audible, p.audio.muted, p.shows(0)], [192.95, false, 'playing']);
	assert.ok(Math.min(...p.heard) >= 192.95);
});

// PR #400 review (Codex, on 2217fa7): two cases the first Safari fixtures missed.

test('Safari: a switch within the file after metadata but before playback begins still seeks after playing', async () => {
	const p = load([slice(0, A, 10, 20), slice(1, A, 244.65, 250)], 2, { safari: true });
	p.tap(0);
	p.fetches[0].ok();
	await settle();
	p.audio.readyState = 4;
	p.handlers.loadedmetadata(); // Ready; playback has not begun.
	p.tap(1); // Rapid switch: the newest target must wait for 'playing'.
	assert.deepStrictEqual([p.seeks.length, p.audio.muted], [0, true], 'no seek that Safari would report and not sound');
	p.ready();
	assert.deepStrictEqual([p.seeks, p.audio.audible, p.audio.muted, p.shows(1)], [[244.65], 244.65, false, 'playing']);
	assert.ok(p.heard.length > 0 && Math.min(...p.heard) >= 244.65, 'never heard from the start of the chapter');
});

test('Safari: three quick switches before playback begins end at the last one', async () => {
	const p = load([slice(0, A, 10, 20), slice(1, A, 100, 110), slice(2, A, 244.65, 250)], 3, { safari: true });
	p.tap(0);
	p.fetches[0].ok();
	await settle();
	p.audio.readyState = 4;
	p.handlers.loadedmetadata();
	p.tap(1);
	p.tap(2);
	p.ready();
	assert.deepStrictEqual([p.seeks, p.audio.audible, p.audio.muted, p.shows(2)], [[244.65], 244.65, false, 'playing']);
});

// A browser that, asked to seek to where it already says it is, does nothing
// and sends no 'seeked'. The source may be at the place (reported = heard) or
// may only say so (the Safari failure), so the report cannot unmute it.
for (const [what, audibleAtStart] of [['already at the place', 192.95], ['reporting the place but sounding from the start', 0]]) {
	test(`Safari: a start seek that would be to the reported place still lands (${what})`, async () => {
		const p = load([slice(0, A, 192.95, 244.65)], 1, { safari: true, quietSamePlace: true });
		p.tap(0);
		p.fetches[0].ok();
		await settle();
		p.audio.readyState = 4;
		p.handlers.loadedmetadata();
		Object.assign(p.audio, { time: 192.95, audible: audibleAtStart }); // The element already says verse 29.
		p.audio.begun = true;
		p.handlers.playing();
		assert.strictEqual(p.audio.muted, true, 'the report alone does not unmute');
		p.ready();
		p.handlers.playing();
		assert.deepStrictEqual([p.audio.muted, p.shows(0), p.fetches.length], [false, 'playing', 1]);
		assert.ok(Math.abs(p.audio.audible - 192.95) < 0.01, `heard from ${p.audio.audible}`);
		assert.strictEqual(p.seeks.length, 1, 'still one seek');
		p.run(20000);
		assert.deepStrictEqual([p.fetches.length, p.audio.paused, p.statuses[0].textContent], [1, false, ''], 'the watchdog never had to act');
	});
}
