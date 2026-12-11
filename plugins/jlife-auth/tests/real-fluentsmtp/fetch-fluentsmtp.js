#!/usr/bin/env node
/**
 * Fetch and verify the pinned FluentSMTP release for the real-plugin test harness.
 *
 * Two pins live in pinned-release.json:
 *  - zip_sha256:  the official ZIP must match before anything is extracted.
 *  - tree_sha256: the EXTRACTED files must match too (every file's SHA-256 plus
 *    its path, so a modified, added, removed or stale file is detected).
 * bootstrap.php re-checks tree_sha256 on every test run and refuses to load the
 * plugin otherwise, so a stale or hand-edited extraction can never run as the
 * pinned release. Links are never followed. The fetcher REFUSES a linked cache
 * folder (vendor/) and a linked, multiply linked or non-regular cached ZIP, before
 * any cache I/O. A linked extraction root or plugin folder is instead unlinked and
 * rebuilt from the verified ZIP (the link is removed, never its target), and
 * bootstrap.php refuses such a link if one is ever found at test time. The ZIP is
 * written only to a newly created temporary file and renamed into place, so an
 * existing file (or an alias of one) is never overwritten. On ANY failure
 * (including an unreadable or malformed pin file) every extraction under ./vendor/
 * is deleted.
 *
 * The extraction goes under ./vendor/ (git-ignored; PHPCS skips it). The ZIP is
 * never committed.
 *
 * Usage:
 *   node plugins/jlife-auth/tests/real-fluentsmtp/fetch-fluentsmtp.js
 *   node .../fetch-fluentsmtp.js --zip /path/to/fluent-smtp.2.5.0.zip   (offline; still hash-checked)
 *   node .../fetch-fluentsmtp.js --print-tree-hash   (maintainers: show the tree hash of a fresh, ZIP-verified extraction)
 *
 * To move to another FluentSMTP version, update pinned-release.json (all three
 * values; use 64 zeros as tree_sha256 until --print-tree-hash has told you the real one) in the same pull request as bootstrap.php, docs/fluentsmtp-mail-transport.md
 * and THIRD_PARTY_NOTICES.md.
 */
'use strict';

const crypto = require('crypto');
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');

const cacheDir = path.join(__dirname, 'vendor');

function sha256File(file) {
	return crypto.createHash('sha256').update(fs.readFileSync(file)).digest('hex');
}

function isLink(target) {
	try {
		return fs.lstatSync(target).isSymbolicLink();
	} catch (e) {
		return false;
	}
}

function lstatOrNull(target) {
	try {
		return fs.lstatSync(target);
	} catch (e) {
		return null;
	}
}

let pendingTmp = null;

/**
 * Put a verified ZIP into the cache without ever opening an existing cache entry for writing:
 * write to a newly created (exclusive) temporary file, verify its SHA-256, then replace the
 * cache entry by renaming. A failed or wrong download is discarded; nothing else is touched.
 */
function placeZip(zipPath, expected, write) {
	const tmp = `${zipPath}.${process.pid}.${crypto.randomBytes(6).toString('hex')}.tmp`;
	pendingTmp = tmp;
	write(tmp);
	const actual = sha256File(tmp);
	if (actual !== expected) {
		fs.rmSync(tmp, { force: true });
		fs.rmSync(zipPath, { force: true }); // absent, or a plain single-link file (checked before any I/O)
		pendingTmp = null;
		throw new Error(`ZIP SHA-256 mismatch (expected ${expected}, got ${actual}). The file was discarded and nothing was extracted.`);
	}
	fs.renameSync(tmp, zipPath);
	pendingTmp = null;
}

/** Delete every extraction under ./vendor/ (not the cached ZIP). Never goes through a link. */
function invalidateExtractions() {
	if (isLink(cacheDir) || !fs.existsSync(cacheDir)) {
		return;
	}
	for (const name of fs.readdirSync(cacheDir)) {
		if (name.startsWith('fluent-smtp-') && !name.endsWith('.zip')) {
			// rmSync on a link removes the link itself, not its target.
			fs.rmSync(path.join(cacheDir, name), { recursive: true, force: true });
		}
	}
}

function fail(message) {
	invalidateExtractions();
	const leftover = pendingTmp && lstatOrNull(pendingTmp);
	if (leftover && leftover.isFile()) {
		fs.rmSync(pendingTmp, { force: true });
	}
	console.error(`fetch-fluentsmtp: ${message}`);
	process.exit(1);
}

/** Read and validate the pin file. Called inside the guarded flow, so any error invalidates the cache. */
function loadPin() {
	const pin = JSON.parse(fs.readFileSync(path.join(__dirname, 'pinned-release.json'), 'utf8'));
	const hex64 = /^[0-9a-f]{64}$/;
	if (!pin || typeof pin.version !== 'string' || !/^\d+\.\d+\.\d+$/.test(pin.version) || !hex64.test(pin.zip_sha256) || !hex64.test(pin.tree_sha256)) {
		throw new Error('pinned-release.json is malformed (need version x.y.z and two 64-character lowercase hex hashes).');
	}
	return pin;
}

/**
 * Tree hash: SHA-256 over "<file sha256>  <relative/path>\n" lines, in byte order of the
 * path. Only regular files; anything else (a link, a device) is an error.
 * bootstrap.php implements the same algorithm: keep them in step.
 */
function treeHash(dir) {
	const files = [];
	(function walk(current) {
		for (const entry of fs.readdirSync(current, { withFileTypes: true })) {
			const full = path.join(current, entry.name);
			if (entry.isDirectory()) {
				walk(full);
			} else if (entry.isFile()) {
				files.push(path.relative(dir, full).split(path.sep).join('/'));
			} else {
				throw new Error(`unexpected non-regular entry: ${path.relative(dir, full)}`);
			}
		}
	})(dir);
	files.sort((a, b) => Buffer.compare(Buffer.from(a), Buffer.from(b)));
	const lines = files.map((rel) => `${sha256File(path.join(dir, rel))}  ${rel}\n`);
	return crypto.createHash('sha256').update(lines.join('')).digest('hex');
}

async function main() {
	const pin = loadPin();
	const url = `https://downloads.wordpress.org/plugin/fluent-smtp.${pin.version}.zip`;
	const zipPath = path.join(cacheDir, `fluent-smtp.${pin.version}.zip`);
	const outDir = path.join(cacheDir, `fluent-smtp-${pin.version}`);
	const pluginDir = path.join(outDir, 'fluent-smtp');

	// Links are never followed: refuse before touching anything under the cache.
	if (isLink(cacheDir)) {
		throw new Error('the cache folder vendor/ is a link; refusing to use it.');
	}
	// The cached ZIP must be absent or a plain single-link file. A symlink, a hard link
	// (a second name for a file outside the cache) or anything else could make a write here
	// overwrite some other file, so refuse before any cache I/O.
	const cached = lstatOrNull(zipPath);
	if (cached && (!cached.isFile() || cached.nlink > 1)) {
		throw new Error('the cached ZIP path is a link, a multiply linked file or not a regular file; refusing to read or write it.');
	}
	fs.mkdirSync(cacheDir, { recursive: true });
	// Never leave a previous extraction around while the new ZIP is unverified.
	invalidateExtractions();

	const argIndex = process.argv.indexOf('--zip');
	if (argIndex !== -1) {
		const given = process.argv[argIndex + 1];
		if (!given || !fs.existsSync(given)) {
			throw new Error('--zip needs the path of an existing file.');
		}
		placeZip(zipPath, pin.zip_sha256, (tmp) => fs.copyFileSync(given, tmp, fs.constants.COPYFILE_EXCL));
	} else if (!cached || sha256File(zipPath) !== pin.zip_sha256) {
		console.log(`Downloading ${url}`);
		const response = await fetch(url);
		if (!response.ok) {
			throw new Error(`download failed: HTTP ${response.status}`);
		}
		const body = Buffer.from(await response.arrayBuffer());
		placeZip(zipPath, pin.zip_sha256, (tmp) => fs.writeFileSync(tmp, body, { flag: 'wx' }));
	}

	const actual = sha256File(zipPath);
	if (actual !== pin.zip_sha256) {
		throw new Error(`ZIP SHA-256 mismatch (expected ${pin.zip_sha256}, got ${actual}); nothing was extracted.`);
	}
	console.log(`ZIP SHA-256 verified: ${actual}`);

	fs.mkdirSync(outDir, { recursive: true });
	try {
		execFileSync('unzip', ['-q', '-o', zipPath, '-d', outDir], { stdio: 'inherit' });
	} catch (e) {
		// Windows 10+ and macOS ship a bsdtar that reads ZIP files.
		execFileSync('tar', ['-xf', zipPath, '-C', outDir], { stdio: 'inherit' });
	}
	if (isLink(outDir) || isLink(pluginDir) || !fs.existsSync(path.join(pluginDir, 'fluent-smtp.php'))) {
		throw new Error('the ZIP did not extract to a real fluent-smtp/fluent-smtp.php (a link or a missing file was found).');
	}
	const tree = treeHash(pluginDir);
	if (process.argv.includes('--print-tree-hash')) {
		console.log(`tree SHA-256: ${tree}`);
		return;
	}
	if (tree !== pin.tree_sha256) {
		throw new Error(`extracted files do not match the pinned tree hash (expected ${pin.tree_sha256}, got ${tree}). The extraction was deleted.`);
	}
	console.log(`Extraction verified (tree SHA-256 ${tree}).`);
	console.log(`Ready: ${path.relative(process.cwd(), pluginDir)}`);
}

main().catch((e) => fail(e.message));
