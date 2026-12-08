/* Busy feedback (#385): a control whose action is under way is dimmed and a
 * repeat does nothing. Labels, layout and focus never change, and no timer
 * unlocks a request that may still be running on the server.
 * Both page shells print this inline in the head, so it works before the first
 * button shows and other scripts can rely on it. jlife-auth and jlife-challenges
 * ship identical copies (bin/test/busy-feedback.test.js). */
(function () {
	'use strict';
	var held = new Map(); // control -> its release()
	var pending = null; // the page load under way: { key: form or address, release, loading }

	function hold(control) {
		if (!control || held.has(control)) { return null; }
		function release() {
			if (held.get(control) !== release) { return; }
			held.delete(control);
			control.classList.remove('jl-busy');
			control.removeAttribute('aria-busy');
			control.removeAttribute('aria-disabled');
		}
		held.set(control, release);
		control.classList.add('jl-busy');
		control.setAttribute('aria-busy', 'true');
		control.setAttribute('aria-disabled', 'true');
		return release;
	}
	function isPending(key) { return !!pending && pending.key === key; }
	// A browser loads one page at a time, so a new load replaces the one before it.
	function start(key, control) {
		if (isPending(key)) { return null; }
		if (pending) { pending.release(); }
		var unhold = hold(control);
		var load = { key: key, loading: false, release: function () {
			if (pending === load) { pending = null; }
			if (unhold) { unhold(); }
		} };
		pending = load;
		return load.release;
	}
	function ordinaryClick(event) {
		return !event.defaultPrevented && event.button === 0 && !event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey;
	}
	// The address a link loads in this tab on this site, or '' (other sites, new tabs, downloads, jumps within the page).
	function destination(link) {
		if (!link || (link.target && link.target !== '_self') || link.hasAttribute('download')) { return ''; }
		var url = new URL(link.href, window.location.href);
		var jump = link.getAttribute('href').indexOf('#') !== -1 && url.pathname === window.location.pathname && url.search === window.location.search;
		return url.origin === window.location.origin && !jump ? url.href : '';
	}

	// hold(control): dim and lock it; returns release(), or null if it is already busy.
	// leave(link): the same for a link whose page is loaded later by a script.
	// isPending(form or address): is it the page load under way?
	window.jlifeBusy = { hold: hold, isPending: isPending, leave: function (link) { return start(link.href, link); } };

	// A repeat on a busy control, or on any submit button of a form being sent, stops here.
	document.addEventListener('click', function (event) {
		var control = event.target.closest && event.target.closest('button,input,a[href]');
		if (!control || (control.tagName === 'A' && !ordinaryClick(event))) { return; }
		if (held.has(control) || (control.type === 'submit' && control.form && isPending(control.form))) {
			event.preventDefault();
			event.stopImmediatePropagation();
		}
	}, true);
	// These two run after the page's own handlers, which may cancel first.
	document.addEventListener('submit', function (event) {
		var form = event.target;
		if (event.defaultPrevented || form.method !== 'post') { return; }
		if (!start(form, event.submitter || form.querySelector('[type=submit]'))) { event.preventDefault(); }
	});
	document.addEventListener('click', function (event) {
		if (!ordinaryClick(event)) { return; }
		var link = event.target.closest && event.target.closest('a[href]');
		var address = destination(link);
		if (address && !start(address, link)) { event.preventDefault(); }
	});

	// Shown again from history: everything is usable.
	window.addEventListener('pageshow', function (event) {
		if (!event.persisted) { return; }
		pending = null;
		held.forEach(function (release) { release(); });
	});
	// A stopped load unlocks its control. Starting a second load cancels the first, and that
	// error comes before the second one's own "navigate": it must not unlock the second.
	if (window.navigation) {
		window.navigation.addEventListener('navigate', function () { if (pending) { pending.loading = true; } });
		window.navigation.addEventListener('navigateerror', function () { if (pending && pending.loading) { pending.release(); } });
	}
}());
