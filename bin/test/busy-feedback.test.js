/* Tests for the busy-feedback lifecycle; DOM event doubles, not browser QA. */
'use strict';
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.resolve(__dirname, '../..');
const authSource = fs.readFileSync(path.join(root, 'plugins/jlife-auth/assets/busy.js'), 'utf8');
const challengesSource = fs.readFileSync(path.join(root, 'plugins/jlife-challenges/assets/busy.js'), 'utf8');
function target() {
	const handlers = new Map();
	return { addEventListener(name, fn) { handlers.set(name, [...(handlers.get(name) || []), fn]); }, fire(name, event) { for (const fn of handlers.get(name) || []) { fn(event); if (event.stopped) break; } } };
}
function boot() {
	const document = target();
	const window = Object.assign(target(), { navigation: target(), location: new URL('https://example.test/today/') });
	vm.runInNewContext(authSource, { document, window, Map, URL });
	return { document, window };
}
function form(method = 'post') {
	const f = { tagName: 'FORM', method, elements: [], querySelector: () => f.elements[0] || null };
	const make = (name, value, label) => {
		const attrs = new Map();
		const classes = new Set();
		const button = { tagName: 'BUTTON', form: f, type: 'submit', name, value, textContent: label, disabled: false,
			classList: { add: c => classes.add(c), remove: c => classes.delete(c), contains: c => classes.has(c) },
			getAttribute: n => attrs.has(n) ? attrs.get(n) : null,
			setAttribute: (n, v) => attrs.set(n, v), removeAttribute: n => attrs.delete(n), closest: selector => selector.includes('button') ? button : null };
		f.elements.push(button); return button;
	};
	return { f, b: make('jl_encourage', '5-3-on', 'Encourage'), make };
}
function event(target, submitter, canceled = false) {
	return { target, submitter, button: 0, defaultPrevented: canceled, stopped: false,
		preventDefault() { this.defaultPrevented = true; }, stopImmediatePropagation() { this.stopped = true; } };
}
test('both standalone plugins ship identical behavior', () => assert.equal(authSource, challengesSource));
test('first activation dims; original label and submitter value remain intact', () => {
	const { document } = boot(); const { f, b } = form();
	const e = event(f, b); document.fire('submit', e);
	assert.equal(e.defaultPrevented, false); assert.equal(b.classList.contains('jl-busy'), true);
	assert.equal(b.getAttribute('aria-busy'), 'true'); assert.equal(b.getAttribute('aria-disabled'), 'true');
	assert.equal(b.disabled, false); assert.equal(b.value, '5-3-on'); assert.equal(b.textContent, 'Encourage');
});
test('repeat click and keyboard submit are blocked while other forms remain usable', () => {
	const { document } = boot(); const { f, b } = form();
	document.fire('submit', event(f, b)); const click = event(b); document.fire('click', click);
	assert.equal(click.defaultPrevented, true); assert.equal(click.stopped, true);
	const repeat = event(f); document.fire('submit', repeat); assert.equal(repeat.defaultPrevented, true);
	const other = form(); const next = event(other.f, other.b); document.fire('submit', next); assert.equal(next.defaultPrevented, false);
});
test('auth language button retains its submitter value and original Vietnamese text', () => {
	const { document } = boot(); const { f, make } = form();
	const lang = make('jl_relang', 'vi', 'Tiếng Việt'); document.fire('submit', event(f, lang));
	assert.equal(lang.value, 'vi'); assert.equal(lang.textContent, 'Tiếng Việt'); assert.equal(lang.disabled, false);
	assert.equal(lang.classList.contains('jl-busy'), true);
});
test('GET, dialog and prevented submission are untouched', () => {
	const { document } = boot();
	for (const { f, b } of [form('get'), form('dialog')]) {
		document.fire('submit', event(f, b)); assert.equal(b.classList.contains('jl-busy'), false);
	}
	const { f, b } = form(); document.fire('submit', event(f, b, true));
	assert.equal(b.classList.contains('jl-busy'), false);
});
test('Enter fallback marks a submit button without disabling it', () => {
	const { document } = boot(); const { f, b } = form();
	document.fire('submit', event(f)); assert.equal(b.classList.contains('jl-busy'), true); assert.equal(b.disabled, false);
});
test('coming back from history restores the control and allows the next deliberate action', () => {
	const { document, window } = boot(); const { f, b } = form();
	document.fire('submit', event(f, b)); window.fire('pageshow', { persisted: false });
	assert.equal(b.classList.contains('jl-busy'), true);
	window.fire('pageshow', { persisted: true }); assert.equal(b.classList.contains('jl-busy'), false);
	assert.equal(b.getAttribute('aria-busy'), null); assert.equal(b.getAttribute('aria-disabled'), null);
	const next = event(f, b); document.fire('submit', next); assert.equal(next.defaultPrevented, false);
});
test('navigation failure resets; no timer unlocks a pending native POST', () => {
	const { document, window } = boot(); const { f, b } = form();
	document.fire('submit', event(f, b)); assert.equal(b.classList.contains('jl-busy'), true);
	assert.doesNotMatch(authSource, /setTimeout|setInterval/);
	window.navigation.fire('navigate', {}); window.navigation.fire('navigateerror', {}); assert.equal(b.classList.contains('jl-busy'), false);
	const retry = event(f, b); document.fire('submit', retry); assert.equal(retry.defaultPrevented, false);
});

function link(href, target = '') {
 const attrs = new Map([['href', href]]); const classes = new Set();
 const a = { tagName: 'A', href: new URL(href, 'https://example.test/today/').href, target,
   hasAttribute: n => attrs.has(n), getAttribute: n => attrs.get(n) ?? null,
   setAttribute: (n,v) => attrs.set(n,v), removeAttribute: n => attrs.delete(n),
   classList: { add: c => classes.add(c), remove: c => classes.delete(c), contains: c => classes.has(c) },
   closest: s => s.includes('a[href]') ? a : null };
 return a;
}
test('same navigation destination is locked, different destinations remain usable', () => {
 const { document, window } = boot();
 const a = link('/group/'), duplicate = link('/group/'), b = link('/marathon/');
 document.fire('click', event(a)); assert.equal(a.classList.contains('jl-busy'),true);
 const e = event(duplicate); document.fire('click',e); assert.equal(e.defaultPrevented,true);
 const other = event(b); document.fire('click',other); assert.equal(other.defaultPrevented,false);
 assert.equal(b.classList.contains('jl-busy'),true);
 window.fire('pageshow',{persisted:true}); assert.equal(a.classList.contains('jl-busy'),false); assert.equal(b.classList.contains('jl-busy'),false);
});
test('local anchors, canceled events, modified clicks, external and new-tab links stay native', () => {
 const { document } = boot();
 for (const a of [link('#help'),link('https://elsewhere.test/'),link('/group/','_blank')]) {
   const e = event(a); document.fire('click',e); assert.equal(a.classList.contains('jl-busy'),false); assert.equal(e.defaultPrevented,false);
 }
 const a = link('/group/'); const modified = event(a); modified.ctrlKey = true;
 document.fire('click',modified); assert.equal(a.classList.contains('jl-busy'),false);
 document.fire('click',event(a,undefined,true)); assert.equal(a.classList.contains('jl-busy'),false);
 document.fire('click',event(a)); const next = event(a); next.metaKey = true;
 document.fire('click',next); assert.equal(next.defaultPrevented,false);
});
test('explicit async control can settle or cancel independently of navigation', () => {
 const { window, document } = boot(); const { b } = form();
 const release = window.jlifeBusy.hold(b); assert.equal(b.classList.contains('jl-busy'),true);
 assert.equal(window.jlifeBusy.hold(b),null);
 const e = event(b); document.fire('click',e); assert.equal(e.defaultPrevented,true);
 window.navigation.fire('navigateerror',{}); assert.equal(b.classList.contains('jl-busy'),true);
 release(); assert.equal(b.classList.contains('jl-busy'),false);
 const next = window.jlifeBusy.hold(b); release(); assert.equal(b.classList.contains('jl-busy'),true); next();
});
test('a deferred link yields to a newer destination and releases on failure', () => {
 const { window } = boot(); const a = link('/soap/?day=d005'), b = link('/soap/?day=d007'); const busy = window.jlifeBusy;
 const first = busy.leave(a); assert.equal(busy.isPending(a.href),true); assert.equal(busy.leave(a),null);
 const next = busy.leave(b); assert.equal(busy.isPending(a.href),false); assert.equal(a.classList.contains('jl-busy'),false);
 first(); assert.equal(busy.isPending(b.href),true);
 next(); assert.equal(busy.isPending(b.href),false); assert.equal(b.classList.contains('jl-busy'),false);
});
test('cancelling an older load never unlocks the newer one (#386 review)', () => {
 const { document, window } = boot(); const one = form(), two = form();
 document.fire('submit', event(one.f, one.b)); window.navigation.fire('navigate', {});
 document.fire('submit', event(two.f, two.b));
 window.navigation.fire('navigateerror', {}); // the browser drops the first load, then starts the second
 window.navigation.fire('navigate', {});
 assert.equal(one.b.classList.contains('jl-busy'), false); assert.equal(two.b.classList.contains('jl-busy'), true);
 const repeat = event(two.f, two.b); document.fire('submit', repeat); assert.equal(repeat.defaultPrevented, true);
 window.navigation.fire('navigateerror', {}); assert.equal(two.b.classList.contains('jl-busy'), false, 'its own failure does');
});
test('both page shells print the script inline in the head, never as a late download (#386 review)', () => {
 assert.equal(authSource.includes("</script"), false);
 for (const file of ['plugins/jlife-auth/includes/pages.php', 'plugins/jlife-challenges/includes/screens.php']) {
  const php = fs.readFileSync(path.join(root, file), 'utf8');
  const inline = php.indexOf("'<script>' . file_get_contents( dirname( __DIR__ ) . '/assets/busy.js' )");
  assert.ok(inline > 0 && inline < php.indexOf('<body', inline), file); assert.equal(php.includes('busy.js?v'), false);
 }
});
