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
 * pinned release. On any failure the extraction is deleted.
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
 * values) in the same pull request as bootstrap.php, docs/fluentsmtp-mail-transport.md
 * and THIRD_PARTY_NOTICES.md.
 */
'use strict';

const crypto = require('crypto');
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');

const pin = JSON.parse(fs.readFileSync(path.join(__dirname, 'pinned-release.json'), 'utf8'));
const VERSION = pin.version;
const URL = `https://downloads.wordpress.org/plugin/fluent-smtp.${VERSION}.zip`;

const cacheDir = path.join(__dirname, 'vendor');
const zipPath = path.join(cacheDir, `fluent-smtp.${VERSION}.zip`);
const outDir = path.join(cacheDir, `fluent-smtp-${VERSION}`);
const pluginDir = path.join(outDir, 'fluent-smtp');

function sha256File(file) {
	return crypto.createHash('sha256').update(fs.readFileSync(file)).digest('hex');
}

function fail(message) {
	fs.rmSync(outDir, { recursive: true, force: true });
	console.error(`fetch-fluentsmtp: ${message}`);
	process.exit(1);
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

async function obtain() {
	const argIndex = process.argv.indexOf('--zip');
	fs.mkdirSync(cacheDir, { recursive: true });
	// Never leave a previous extraction around while the new ZIP is unverified.
	fs.rmSync(outDir, { recursive: true, force: true });

	if (argIndex !== -1) {
		const given = process.argv[argIndex + 1];
		if (!given || !fs.existsSync(given)) {
			fail('--zip needs the path of an existing file.');
		}
		fs.copyFileSync(given, zipPath);
	} else if (!fs.existsSync(zipPath) || sha256File(zipPath) !== pin.zip_sha256) {
		console.log(`Downloading ${URL}`);
		const response = await fetch(URL);
		if (!response.ok) {
			fail(`download failed: HTTP ${response.status}`);
		}
		fs.writeFileSync(zipPath, Buffer.from(await response.arrayBuffer()));
	}

	const actual = sha256File(zipPath);
	if (actual !== pin.zip_sha256) {
		fs.rmSync(zipPath, { force: true });
		fail(`ZIP SHA-256 mismatch (expected ${pin.zip_sha256}, got ${actual}). The file was removed and nothing was extracted.`);
	}
	console.log(`ZIP SHA-256 verified: ${actual}`);
}

function extractAndVerify() {
	fs.mkdirSync(outDir, { recursive: true });
	try {
		execFileSync('unzip', ['-q', '-o', zipPath, '-d', outDir], { stdio: 'inherit' });
	} catch (e) {
		// Windows 10+ and macOS ship a bsdtar that reads ZIP files.
		execFileSync('tar', ['-xf', zipPath, '-C', outDir], { stdio: 'inherit' });
	}
	if (!fs.existsSync(path.join(pluginDir, 'fluent-smtp.php'))) {
		fail('the ZIP did not extract to fluent-smtp/fluent-smtp.php.');
	}
	const tree = treeHash(pluginDir);
	if (process.argv.includes('--print-tree-hash')) {
		console.log(`tree SHA-256: ${tree}`);
		return;
	}
	if (tree !== pin.tree_sha256) {
		fail(`extracted files do not match the pinned tree hash (expected ${pin.tree_sha256}, got ${tree}). The extraction was deleted.`);
	}
	console.log(`Extraction verified (tree SHA-256 ${tree}).`);
	console.log(`Ready: ${path.relative(process.cwd(), pluginDir)}`);
}

obtain().then(extractAndVerify).catch((e) => fail(e.message));
