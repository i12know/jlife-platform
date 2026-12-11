#!/usr/bin/env node
/**
 * Fetch the pinned FluentSMTP release for the real-plugin test harness.
 *
 * Downloads the official ZIP, refuses to use it unless its SHA-256 matches the
 * pin below, and extracts it under ./vendor/ (git-ignored; PHPCS skips it; the ZIP is never
 * committed). Re-running is safe: a cached ZIP is re-verified, not trusted.
 *
 * Usage:
 *   node plugins/jlife-auth/tests/real-fluentsmtp/fetch-fluentsmtp.js
 *   node .../fetch-fluentsmtp.js --zip /path/to/fluent-smtp.2.5.0.zip   (offline; still hash-checked)
 *
 * To move to another FluentSMTP version, change VERSION and SHA256 together in
 * the same pull request as docs/fluentsmtp-mail-transport.md and
 * THIRD_PARTY_NOTICES.md.
 */
'use strict';

const crypto = require('crypto');
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');

const VERSION = '2.5.0';
const SHA256 = '42ba4c0072420fcfe5e83fc2aa25ae866b387d69a623ce72bffaaa586c7f30b8';
const URL = `https://downloads.wordpress.org/plugin/fluent-smtp.${VERSION}.zip`;

const cacheDir = path.join(__dirname, 'vendor');
const zipPath = path.join(cacheDir, `fluent-smtp.${VERSION}.zip`);
const outDir = path.join(cacheDir, `fluent-smtp-${VERSION}`);

function sha256(file) {
	return crypto.createHash('sha256').update(fs.readFileSync(file)).digest('hex');
}

function fail(message) {
	console.error(`fetch-fluentsmtp: ${message}`);
	process.exit(1);
}

async function obtain() {
	const argIndex = process.argv.indexOf('--zip');
	fs.mkdirSync(cacheDir, { recursive: true });

	if (argIndex !== -1) {
		const given = process.argv[argIndex + 1];
		if (!given || !fs.existsSync(given)) {
			fail('--zip needs the path of an existing file.');
		}
		fs.copyFileSync(given, zipPath);
	} else if (!fs.existsSync(zipPath) || sha256(zipPath) !== SHA256) {
		console.log(`Downloading ${URL}`);
		const response = await fetch(URL);
		if (!response.ok) {
			fail(`download failed: HTTP ${response.status}`);
		}
		fs.writeFileSync(zipPath, Buffer.from(await response.arrayBuffer()));
	}

	const actual = sha256(zipPath);
	if (actual !== SHA256) {
		fs.rmSync(zipPath, { force: true });
		fail(`SHA-256 mismatch (expected ${SHA256}, got ${actual}). The file was removed and nothing was extracted.`);
	}
	console.log(`SHA-256 verified: ${actual}`);
}

function extract() {
	fs.rmSync(outDir, { recursive: true, force: true });
	fs.mkdirSync(outDir, { recursive: true });
	try {
		execFileSync('unzip', ['-q', '-o', zipPath, '-d', outDir], { stdio: 'inherit' });
	} catch (e) {
		// Windows 10+ and macOS ship a bsdtar that reads ZIP files.
		execFileSync('tar', ['-xf', zipPath, '-C', outDir], { stdio: 'inherit' });
	}
	const main = path.join(outDir, 'fluent-smtp', 'fluent-smtp.php');
	if (!fs.existsSync(main) || !new RegExp(`^\\s*Version:\\s*${VERSION.replace(/\./g, '\\.')}\\s*$`, 'm').test(fs.readFileSync(main, 'utf8'))) {
		fail(`extracted plugin is not FluentSMTP ${VERSION}.`);
	}
	console.log(`Ready: ${path.relative(process.cwd(), path.dirname(main))}`);
}

obtain().then(extract).catch((e) => fail(e.message));
