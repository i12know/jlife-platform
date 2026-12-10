// Scripture provider keys (#402) never ship: not in the installer, its
// example configuration, the deployment tools or the plugins. Each
// installation starts with no API.Bible, Bible Brain or YouVersion key; its
// operator enters their own on J-Life → Scripture after installing (#331).
// GPL-2.0-or-later.
'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const ROOT = path.join(__dirname, '..', '..');

function files(dir, keep) {
  const out = [];
  for (const entry of fs.readdirSync(path.join(ROOT, dir), { withFileTypes: true })) {
    const rel = path.join(dir, entry.name);
    if (entry.isDirectory()) {
      if (!['tests', 'vendor', 'node_modules', 'languages'].includes(entry.name)) out.push(...files(rel, keep));
    } else if (keep(entry.name)) {
      out.push(rel);
    }
  }
  return out;
}

const SHIPPED = [
  ...files('bin/latoc', (n) => !n.startsWith('test')),
  ...files('bin/deploy', (n) => !n.startsWith('test')),
  ...files('plugins', (n) => /\.(php|json|js)$/.test(n)),
];

test('the shipped files are found', () => {
  assert.ok(SHIPPED.includes(path.join('bin', 'latoc', 'installer.php')));
  assert.ok(SHIPPED.includes(path.join('plugins', 'jlife-scripture', 'includes', 'credentials.php')));
});

test('no shipped file defines a provider key or stores a saved one', () => {
  for (const rel of SHIPPED) {
    const text = fs.readFileSync(path.join(ROOT, rel), 'utf8');
    assert.doesNotMatch(text, /define\s*\(\s*['"]JLIFE_(APIBIBLE|BIBLEBRAIN|YOUVERSION)_KEY['"]/, rel);
    assert.doesNotMatch(text, /JLIFE_(APIBIBLE|BIBLEBRAIN|YOUVERSION)_KEY['"]?\s*[:=]\s*['"][^'"]/, rel);
    if (!rel.endsWith(path.join('jlife-scripture', 'includes', 'credentials.php'))) {
      assert.doesNotMatch(text, /jlife_scripture_cred_/, rel);
    }
  }
});

test('the installer gives a new site no provider configuration', () => {
  const installer = fs.readFileSync(path.join(ROOT, 'bin', 'latoc', 'installer.php'), 'utf8');
  assert.doesNotMatch(installer, /APIBIBLE|BIBLEBRAIN|YOUVERSION|bible\.php/i);
  for (const example of ['config.example.json', 'mail.example.json', 'profile.example.json']) {
    const text = fs.readFileSync(path.join(ROOT, 'bin', 'latoc', example), 'utf8');
    assert.doesNotMatch(text, /api\.bible|bible ?brain|youversion|apibible|biblebrain/i, example);
  }
});
