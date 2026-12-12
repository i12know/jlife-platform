/* The Appearance setting on My Marathon (#420): Light, Dark or System. The
 * choice is kept only in this browser (localStorage) and applied at once; the
 * head script applies it on every signed-in screen before the first paint. System removes
 * the stored choice, so the screens follow the device again, including when the
 * device changes between light and dark. Without storage nothing is saved and
 * the section stays usable only for this page view. */
(function () {
	'use strict';
	var section = document.querySelector('section.jl-appearance');
	if (!section) { return; }
	var key = section.getAttribute('data-appearance-key') || 'jlife-appearance';
	var status = section.querySelector('.jl-appearance-status');
	var root = document.documentElement;

	function stored() {
		try {
			var t = window.localStorage.getItem(key);
			return (t === 'light' || t === 'dark') ? t : 'system';
		} catch (e) { return 'system'; }
	}
	function apply(choice) {
		if (choice === 'light' || choice === 'dark') {
			root.setAttribute('data-theme', choice);
		} else {
			root.removeAttribute('data-theme');
		}
	}
	function save(choice) {
		try {
			if (choice === 'light' || choice === 'dark') {
				window.localStorage.setItem(key, choice);
			} else {
				window.localStorage.removeItem(key);
			}
			return true;
		} catch (e) { return false; }
	}

	var current = stored();
	section.querySelectorAll('input[name=jl_appearance]').forEach(function (radio) {
		radio.checked = radio.value === current;
		radio.addEventListener('change', function () {
			if (!radio.checked) { return; }
			apply(radio.value);
			var saved = save(radio.value);
			if (status) {
				// Never leave an earlier "Saved." standing after a save that failed.
				status.textContent = saved ? (section.getAttribute('data-saved') || 'Saved.') : '';
			}
		});
	});
	section.hidden = false;
}());
