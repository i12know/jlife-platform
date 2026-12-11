/**
 * Offline refusal tests for fetch-fluentsmtp.js (no network, no Docker, no real ZIP needed).
 *
 * Each case builds a disposable folder holding a copy of the fetcher and its pin, plants a
 * link or a bad input, runs the fetcher, and checks that it exits non-zero AND that a
 * sentinel outside the cache was left untouched.
 *
 * Run: node --test plugins/jlife-auth/tests/real-fluentsmtp/fetch-fluentsmtp.test.js
 * Optional: FLUENTSMTP_TEST_ZIP=/path/to/the/official/fluent-smtp.2.5.0.zip also runs the happy path.
 */
'use strict';

const test = require('node:test');
const assert = require('node:assert');
const fs = require('fs');
const os = require('os');
const path = require('path');
const { spawnSync } = require('child_process');

const SOURCE = __dirname;
const SENTINEL_TEXT = 'KEEP';

function makeCase() {
	const root = fs.mkdtempSync(path.join(os.tmpdir(), 'fsmtp-fetch-'));
	const dir = path.join(root, 'harness');
	fs.mkdirSync(dir);
	fs.copyFileSync(path.join(SOURCE, 'fetch-fluentsmtp.js'), path.join(dir, 'fetch-fluentsmtp.js'));
	fs.copyFileSync(path.join(SOURCE, 'pinned-release.json'), path.join(dir, 'pinned-release.json'));
	const sentinel = path.join(root, 'outside-cache-sentinel.txt');
	fs.writeFileSync(sentinel, SENTINEL_TEXT);
	const bad = path.join(root, 'bad.zip');
	fs.writeFileSync(bad, 'DISPOSABLE-REPLACEMENT');
	return {
		root,
		dir,
		sentinel,
		bad,
		vendor: path.join(dir, 'vendor'),
		zip: path.join(dir, 'vendor', 'fluent-smtp.2.5.0.zip'),
		extraction: path.join(dir, 'vendor', 'fluent-smtp-2.5.0'),
		run(...args) {
			const result = spawnSync(process.execPath, [path.join(dir, 'fetch-fluentsmtp.js'), ...args], { encoding: 'utf8' });
			return { status: result.status, out: `${result.stdout}${result.stderr}` };
		},
		sentinelIntact() {
			return fs.readFileSync(sentinel, 'utf8') === SENTINEL_TEXT;
		},
		leftovers() {
			return fs.existsSync(this.vendor) ? fs.readdirSync(this.vendor).filter((name) => name.endsWith('.tmp')) : [];
		},
		cleanup() {
			fs.rmSync(root, { recursive: true, force: true });
		},
	};
}

function trySymlink(target, linkPath, type) {
	try {
		fs.symlinkSync(target, linkPath, type);
		return true;
	} catch (e) {
		return false;
	}
}

test('a hard-linked cached ZIP is refused and the outside file is not overwritten (--zip)', (t) => {
	const c = makeCase();
	t.after(() => c.cleanup());
	fs.mkdirSync(c.vendor);
	fs.linkSync(c.sentinel, c.zip);

	const r = c.run('--zip', c.bad);

	assert.strictEqual(r.status, 1);
	assert.match(r.out, /multiply linked|link/);
	assert.ok(c.sentinelIntact(), 'sentinel must be unchanged');
	assert.deepStrictEqual(c.leftovers(), []);
});

test('a hard-linked cached ZIP is refused before any download or read', (t) => {
	const c = makeCase();
	t.after(() => c.cleanup());
	fs.mkdirSync(c.vendor);
	fs.linkSync(c.sentinel, c.zip);

	const r = c.run();

	assert.strictEqual(r.status, 1);
	assert.doesNotMatch(r.out, /Downloading/);
	assert.ok(c.sentinelIntact(), 'sentinel must be unchanged');
});

test('a symlinked cached ZIP is refused and the outside file is not overwritten', (t) => {
	const c = makeCase();
	t.after(() => c.cleanup());
	fs.mkdirSync(c.vendor);
	if (!trySymlink(c.sentinel, c.zip, 'file')) {
		t.skip('this account cannot create file symlinks here');
		return;
	}

	const r = c.run('--zip', c.bad);

	assert.strictEqual(r.status, 1);
	assert.ok(c.sentinelIntact(), 'sentinel must be unchanged');
	assert.deepStrictEqual(c.leftovers(), []);
});

test('a non-regular cached ZIP path (a directory) is refused', (t) => {
	const c = makeCase();
	t.after(() => c.cleanup());
	fs.mkdirSync(c.zip, { recursive: true });

	const r = c.run('--zip', c.bad);

	assert.strictEqual(r.status, 1);
	assert.match(r.out, /not a regular file|link/);
	assert.ok(fs.statSync(c.zip).isDirectory(), 'the directory is left as it was');
});

test('a bad --zip leaves no ZIP, no temporary file and no extraction', (t) => {
	const c = makeCase();
	t.after(() => c.cleanup());
	fs.mkdirSync(path.join(c.extraction, 'stale'), { recursive: true });
	fs.writeFileSync(c.zip, 'old junk');

	const r = c.run('--zip', c.bad);

	assert.strictEqual(r.status, 1);
	assert.match(r.out, /SHA-256 mismatch/);
	assert.ok(!fs.existsSync(c.zip), 'the bad cached ZIP is discarded');
	assert.ok(!fs.existsSync(c.extraction), 'the stale extraction is deleted');
	assert.deepStrictEqual(c.leftovers(), []);
});

test('a linked cache folder (vendor/) is refused and its target is left untouched', (t) => {
	const c = makeCase();
	t.after(() => c.cleanup());
	const target = path.join(c.root, 'elsewhere');
	fs.mkdirSync(path.join(target, 'fluent-smtp-2.5.0'), { recursive: true });
	fs.writeFileSync(path.join(target, 'fluent-smtp-2.5.0', 'keep.txt'), SENTINEL_TEXT);
	if (!trySymlink(target, c.vendor, 'junction')) {
		t.skip('this account cannot create directory links here');
		return;
	}

	const r = c.run('--zip', c.bad);

	assert.strictEqual(r.status, 1);
	assert.match(r.out, /is a link/);
	assert.strictEqual(fs.readFileSync(path.join(target, 'fluent-smtp-2.5.0', 'keep.txt'), 'utf8'), SENTINEL_TEXT);
});

test('a linked extraction root is unlinked without touching its target', (t) => {
	const c = makeCase();
	t.after(() => c.cleanup());
	fs.mkdirSync(c.vendor);
	const target = path.join(c.root, 'elsewhere');
	fs.mkdirSync(target);
	fs.writeFileSync(path.join(target, 'keep.txt'), SENTINEL_TEXT);
	if (!trySymlink(target, c.extraction, 'junction')) {
		t.skip('this account cannot create directory links here');
		return;
	}

	const r = c.run('--zip', c.bad); // fails on the bad ZIP, after cleanup

	assert.strictEqual(r.status, 1);
	assert.ok(!fs.existsSync(c.extraction), 'the link is removed');
	assert.strictEqual(fs.readFileSync(path.join(target, 'keep.txt'), 'utf8'), SENTINEL_TEXT, 'its target is untouched');
});

test('a malformed pin exits non-zero and deletes the stale extraction', (t) => {
	const c = makeCase();
	t.after(() => c.cleanup());
	fs.mkdirSync(path.join(c.extraction, 'stale'), { recursive: true });
	fs.writeFileSync(path.join(c.dir, 'pinned-release.json'), '{bad');

	const r = c.run();

	assert.strictEqual(r.status, 1);
	assert.ok(!fs.existsSync(c.extraction));
});

test('happy path with the official ZIP (only when FLUENTSMTP_TEST_ZIP is set)', (t) => {
	if (!process.env.FLUENTSMTP_TEST_ZIP) {
		t.skip('set FLUENTSMTP_TEST_ZIP to run');
		return;
	}
	const c = makeCase();
	t.after(() => c.cleanup());

	const r = c.run('--zip', process.env.FLUENTSMTP_TEST_ZIP);

	assert.strictEqual(r.status, 0, r.out);
	assert.match(r.out, /Extraction verified/);
	assert.ok(fs.existsSync(path.join(c.extraction, 'fluent-smtp', 'fluent-smtp.php')));
	assert.deepStrictEqual(c.leftovers(), []);
	assert.ok(c.sentinelIntact());
});
