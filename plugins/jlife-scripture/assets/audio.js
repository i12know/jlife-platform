/* Listening to the day's passages (#289): one <audio> element playing slices of
 * chapter files in order. Links are asked for only after a tap. Only pause,
 * finish and problems are announced, so nothing talks over the reading. */
( () => {
	'use strict';
	const LINK_LIFE_MS = 23 * 3600 * 1000; // The provider's signed links last about 24 hours.
	const LOOKUP_MS = 20 * 1000; // The server gives up after about 12 seconds.

	// A moment of silence, so the first tap itself starts the audio element (iPhone Safari).
	function silence() {
		const bytes = new Uint8Array( 444 ).fill( 128, 44 );
		const view = new DataView( bytes.buffer );
		const text = ( at, s ) => [ ...s ].forEach( ( c, i ) => view.setUint8( at + i, c.charCodeAt( 0 ) ) );
		text( 0, 'RIFF' );
		view.setUint32( 4, 436, true );
		text( 8, 'WAVEfmt ' );
		view.setUint32( 16, 16, true );
		view.setUint16( 20, 1, true );
		view.setUint16( 22, 1, true );
		view.setUint32( 24, 8000, true );
		view.setUint32( 28, 8000, true );
		view.setUint16( 32, 1, true );
		view.setUint16( 34, 8, true );
		text( 36, 'data' );
		view.setUint32( 40, 400, true );
		return 'data:audio/wav;base64,' + btoa( String.fromCharCode( ...bytes ) );
	}

	function setUp( reader ) {
		const config = JSON.parse( reader.dataset.jlsAudio );
		const buttons = [ ...reader.querySelectorAll( '.jls-listen' ) ];
		const info = reader.querySelector( '.jls-audio-info' );
		const audio = document.createElement( 'audio' );
		audio.preload = 'auto';
		reader.append( audio );

		let state = 'idle'; // idle | loading | playing | paused
		let queue = null;
		let fetchedAt = 0;
		let index = 0; // Current slice.
		let passage = 0; // Current passage (button).
		let loadedUrl = null; // The chapter file in the audio element.
		let pendingSeek = null;
		let endTimer = null;
		let retried = false;
		let request = 0; // Ignores answers that a later tap replaced.
		let lookup = null; // The lookup in flight; it covers the whole day, so later taps share it.

		function say( message ) {
			buttons.forEach( ( button, i ) => {
				const status = button.closest( '.jls-passage' ).querySelector( '.jls-audio-status' );
				status.textContent = i === passage ? message : '';
			} );
		}

		function render() {
			buttons.forEach( ( button, i ) => {
				const current = i === passage;
				button.classList.toggle( 'jls-playing', current && ( state === 'playing' || state === 'loading' ) );
				button.setAttribute( 'aria-busy', String( current && state === 'loading' ) );
				let label = current && state === 'paused' ? button.dataset.resume : button.dataset.listen;
				// While it plays, every button pauses the passage being read.
				if ( state === 'playing' || state === 'loading' ) {
					label = buttons[ passage ].dataset.pause;
				}
				button.setAttribute( 'aria-label', label );
			} );
			if ( 'mediaSession' in navigator && state !== 'idle' && window.MediaMetadata ) {
				navigator.mediaSession.metadata = new window.MediaMetadata( {
					title: buttons[ passage ].closest( '.jls-passage' ).querySelector( '.jls-ref' ).textContent,
				} );
			}
		}

		function showPassage( i ) {
			passage = i;
			if ( queue ) {
				buttons[ i ].closest( '.jls-head' ).after( info );
				info.hidden = false;
			}
		}

		function clearEndTimer() {
			clearTimeout( endTimer );
			endTimer = null;
		}

		function start() {
			state = 'playing';
			render();
			audio.play().catch( ( error ) => {
				// AbortError only means another load or pause replaced this call.
				if ( error.name === 'NotAllowedError' && state === 'playing' ) {
					state = 'paused';
					render();
					say( config.text.again );
				}
			} );
		}

		// Play one slice, from its start or from a saved position. carryOn: it
		// begins exactly where the one playing ends, so no seek.
		function go( i, at, carryOn = false ) {
			clearEndTimer();
			index = i;
			const slice = queue.segments[ i ];
			const time = at ?? slice.start;
			showPassage( slice.passage );
			say( '' );
			if ( loadedUrl === slice.url && ! audio.error ) {
				if ( audio.readyState === 0 ) {
					pendingSeek = time;
				} else if ( ! carryOn ) {
					audio.currentTime = time;
				}
			} else {
				loadedUrl = slice.url;
				pendingSeek = time;
				audio.muted = time > 0; // Silent until the seek has happened.
				audio.src = time > 0 && slice.url.startsWith( 'https:' ) ? `${ slice.url }#t=${ time }` : slice.url;
			}
			start();
		}

		function stop( message ) {
			request++;
			clearEndTimer();
			state = 'idle';
			index = 0;
			audio.pause();
			audio.muted = false;
			render();
			say( message );
		}

		function next() {
			clearEndTimer();
			retried = false;
			const [ done, following ] = queue.segments.slice( index, index + 2 );
			if ( following ) {
				go( index + 1, undefined, following.url === done.url && following.start === done.end );
			} else {
				stop( config.text.finished );
			}
		}

		// The day's playlist, or null when it cannot be had.
		async function ask() {
			const abort = new AbortController();
			const timer = setTimeout( () => abort.abort(), LOOKUP_MS );
			try {
				const response = await fetch( config.endpoint, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': config.nonce },
					body: JSON.stringify( { payload: config.payload } ),
					signal: abort.signal,
				} );
				const body = response.ok ? await response.json() : null;
				return body?.segments?.length ? body : null;
			} catch {
				return null;
			} finally {
				clearTimeout( timer );
			}
		}

		// Get links, then play: the tapped passage, or the same slice and place again.
		async function fetchAndPlay( target, slice, at ) {
			const mine = ++request;
			state = 'loading';
			showPassage( target );
			render();
			const shared = lookup = lookup ?? ask();
			const body = await shared;
			if ( lookup === shared ) {
				lookup = null;
			}
			if ( mine !== request ) {
				return; // A later tap took over: this answer, good or bad, changes nothing.
			}
			queue = body;
			if ( ! body ) {
				info.hidden = true;
				stop( config.text.failed );
				return;
			}
			fetchedAt = Date.now();
			loadedUrl = null;
			info.querySelector( '.jls-audio-copyright' ).textContent = body.copyright;
			go( slice ?? queue.segments.findIndex( ( s ) => s.passage === target ), at );
		}

		function tap( i ) {
			if ( state === 'playing' ) {
				audio.pause();
				return;
			}
			if ( state === 'loading' ) {
				stop( '' );
				return;
			}
			const resume = state === 'paused' && i === passage;
			say( '' );
			retried = false;
			if ( ! queue || Date.now() - fetchedAt > LINK_LIFE_MS ) {
				// Keep the place before the element is reused (a resume with stale links).
				const slice = resume && queue ? index : undefined;
				const at = slice !== undefined && pendingSeek === null ? audio.currentTime : undefined;
				// Start the element inside the tap; the real source follows.
				loadedUrl = null;
				audio.muted = false;
				audio.src = silence();
				audio.play().catch( () => {} );
				fetchAndPlay( i, slice, at );
			} else if ( resume && audio.error ) {
				fetchAndPlay( i, index, pendingSeek ?? ( audio.currentTime || undefined ) );
			} else if ( resume ) {
				start();
			} else {
				go( queue.segments.findIndex( ( s ) => s.passage === i ) );
			}
		}

		function checkEnd() {
			const slice = queue?.segments[ index ];
			if ( state !== 'playing' || ! slice || slice.end === null || pendingSeek !== null || audio.seeking ) {
				return;
			}
			const left = slice.end - audio.currentTime;
			if ( left <= 0 ) {
				next();
			} else if ( left < 0.6 && ! endTimer ) {
				// timeupdate fires only a few times a second. Look again rather than
				// move on: while it buffers, the clock runs but the reading does not.
				endTimer = setTimeout( () => {
					endTimer = null;
					checkEnd();
				}, Math.max( left * 1000, 20 ) );
			}
		}

		// Events queued by an earlier source can arrive after a new one is set;
		// each handler checks the element's present state first.
		audio.addEventListener( 'loadedmetadata', () => {
			if ( audio.readyState === 0 ) {
				return;
			}
			if ( pendingSeek !== null && Math.abs( audio.currentTime - pendingSeek ) > 0.02 ) {
				audio.currentTime = pendingSeek;
			}
			pendingSeek = null;
			if ( ! audio.seeking ) {
				audio.muted = false;
			}
		} );
		audio.addEventListener( 'seeked', () => {
			if ( pendingSeek === null ) {
				audio.muted = false;
			}
		} );
		audio.addEventListener( 'timeupdate', checkEnd );
		audio.addEventListener( 'ended', () => state === 'playing' && audio.ended && next() );
		// Our own pause and outside interruptions (calls, headphones, other apps).
		audio.addEventListener( 'pause', () => {
			clearEndTimer();
			// A queued pause event can arrive after a new play() has started.
			if ( state === 'playing' && audio.paused && ! audio.ended && ! audio.error ) {
				state = 'paused';
				render();
				say( config.text.paused );
			}
		} );
		audio.addEventListener( 'playing', () => {
			if ( state === 'paused' ) {
				state = 'playing'; // Resumed from outside the page, e.g. the lock screen.
				render();
				say( '' );
			} else if ( state === 'idle' ) {
				audio.pause(); // A media key after the end must not read on past the passage.
			}
		} );
		// An expired link or a lost connection: fresh links once, then stop. While
		// paused, wait for the tap that resumes.
		audio.addEventListener( 'error', () => {
			if ( ! queue || state !== 'playing' || ! audio.error ) {
				return;
			}
			if ( retried ) {
				stop( config.text.failed );
				queue = null;
				return;
			}
			retried = true;
			fetchAndPlay( passage, index, pendingSeek ?? ( audio.currentTime || undefined ) );
		} );

		buttons.forEach( ( button, i ) => {
			button.hidden = false;
			button.addEventListener( 'click', () => tap( i ) );
		} );
		reader.querySelectorAll( '.jls-audio-half' ).forEach( ( note ) => {
			note.hidden = false;
		} );
	}

	document.querySelectorAll( '.jls-reader[data-jls-audio]' ).forEach( setUp );
} )();
