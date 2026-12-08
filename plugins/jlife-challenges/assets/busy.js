/* Busy feedback (#385): a control whose action is under way is dimmed and a
 * repeat does nothing. Labels, layout and focus never change, and no timer
 * unlocks a request that may still be running on the server.
 * Both page shells print this inline in the head, so it works before the first
 * button shows and other scripts can rely on it. jlife-auth and jlife-challenges
 * ship identical copies (bin/test/busy-feedback.test.js). */
(function () {
	'use strict';
	var held = new Map(); // control -> its release()
	var sent = new Set(); // POST forms sent from this page. The server may still be working on one after its
	// page load is stopped or replaced, so each stays locked until this page is left or shown again from history.
	var pending = null; // the link being followed: { address, release, loading }; a newer link or form replaces it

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
	function isPending(key) { return sent.has(key) || (!!pending && pending.address === key); }
	function follow(address, link) {
		if (isPending(address)) { return null; }
		if (pending) { pending.release(); }
		var unhold = hold(link);
		var load = { address: address, loading: false, release: function () {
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
	// isPending(form or address): is that form sent, or that link being followed?
	window.jlifeBusy = { hold: hold, isPending: isPending, leave: function (link) { return follow(link.href, link); } };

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
		if (sent.has(form)) { event.preventDefault(); return; }
		if (pending) { pending.release(); }
		sent.add(form);
		hold(event.submitter || form.querySelector('[type=submit]'));
	});
	document.addEventListener('click', function (event) {
		if (!ordinaryClick(event)) { return; }
		var link = event.target.closest && event.target.closest('a[href]');
		var address = destination(link);
		if (address && !follow(address, link)) { event.preventDefault(); }
	});

	// Shown again from history: everything is usable.
	window.addEventListener('pageshow', function (event) {
		if (!event.persisted) { return; }
		pending = null;
		sent.clear();
		held.forEach(function (release) { release(); });
	});
	// A stopped load unlocks its link. Starting a second load cancels the first, and that
	// error comes before the second one's own "navigate": it must not unlock the second.
	if (window.navigation) {
		window.navigation.addEventListener('navigate', function () { if (pending) { pending.loading = true; } });
		window.navigation.addEventListener('navigateerror', function () { if (pending && pending.loading) { pending.release(); } });
	}
}());
