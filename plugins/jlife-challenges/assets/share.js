/* Share page (M7, #62, #98): the phone's share sheet (Web Share API) with a
 * copy fallback for the whole entry. Nothing here is sent to the server;
 * "Post to My Group" is a normal form submit. */
(function () {
	'use strict';
	var holder = document.getElementById('jl-share-data');
	var form = document.getElementById('jl-share-form');
	if (!holder || !form) { return; }
	var data = JSON.parse(holder.getAttribute('data-share'));
	var preview = document.getElementById('jl-preview');
	var chat = document.getElementById('jl-chat');
	var copy = document.getElementById('jl-copy');
	var note = document.getElementById('jl-copied');

	// The text is fixed (the whole entry): the page only previews, copies and shares it.
	function text() { return data.text; }

	function copyText() {
		var t = text();
		var done = function () { note.textContent = data.copied; };
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(t).then(done, selectPreview).then(window.jlifeBusy.hold(copy));
		} else { selectPreview(); }
	}
	function selectPreview() {
		var range = document.createRange();
		range.selectNodeContents(preview);
		var sel = window.getSelection();
		sel.removeAllRanges();
		sel.addRange(range);
	}

	if (navigator.share) {
		chat.hidden = false;
		chat.addEventListener('click', function () {
			var release = window.jlifeBusy.hold(chat);
			navigator.share({ text: text() }).then(release, release); // a rejection is a cancel
		});
	}
	copy.hidden = false;
	copy.addEventListener('click', copyText);
}());
