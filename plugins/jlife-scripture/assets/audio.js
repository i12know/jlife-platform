/* Listening to the day's passages (#289): one <audio> element playing slices of
 * chapter files in order. Links are asked for only after a tap. Only pause,
 * finish and problems are announced, so nothing talks over the reading. */
( () => {
	'use strict';
	const LINK_LIFE_MS = 23 * 3600 * 1000; // The provider's signed links last about 24 hours.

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

		// Play one slice, from its start or from a saved position.
		function go( i, at ) {
			clearEndTimer();
			index = i;
			const slice = queue.segments[ i ];
			const time = at ?? slice.start;
			showPassage( slice.passage );
			say( '' );
			if ( loadedUrl === slice.url && ! audio.error ) {
				// Same file: no seek when the next slice simply carries on.
				if ( audio.readyState === 0 ) {
					pendingSeek = time;
				} else if ( Math.abs( audio.currentTime - time ) > 0.75 ) {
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
			if ( index + 1 < queue.segments.length ) {
				go( index + 1 );
			} else {
				stop( config.text.finished );
			}
		}

		async function load() {
			const mine = ++request;
			const response = await fetch( config.endpoint, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': config.nonce },
				body: JSON.stringify( { payload: config.payload } ),
			} );
			const body = response.ok ? await response.json() : null;
			if ( mine !== request ) {
				return false;
			}
			if ( ! body?.segments?.length ) {
				throw new Error( 'unavailable' );
			}
			queue = body;
			fetchedAt = Date.now();
			loadedUrl = null;
			info.querySelector( '.jls-audio-copyright' ).textContent = body.copyright;
			return true;
		}

		// Get links, then play: the tapped passage, or the same slice and place again.
		async function fetchAndPlay( target, slice, at ) {
			state = 'loading';
			showPassage( target );
			render();
			try {
				if ( await load() ) {
					go( slice ?? queue.segments.findIndex( ( s ) => s.passage === target ), at );
				}
			} catch {
				queue = null;
				info.hidden = true;
				stop( config.text.failed );
			}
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
				fetchAndPlay( i, index );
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
			if ( left <= 0.05 ) {
				next();
			} else if ( left < 0.6 && ! endTimer ) {
				// timeupdate fires only a few times a second.
				endTimer = setTimeout( () => {
					endTimer = null;
					if ( state === 'playing' ) {
						next();
					}
				}, left * 1000 );
			}
		}

		audio.addEventListener( 'loadedmetadata', () => {
			if ( pendingSeek !== null && Math.abs( audio.currentTime - pendingSeek ) > 0.25 ) {
				audio.currentTime = pendingSeek;
			}
			pendingSeek = null;
			if ( ! audio.seeking ) {
				audio.muted = false;
			}
		} );
		audio.addEventListener( 'seeked', () => {
			audio.muted = false;
		} );
		audio.addEventListener( 'timeupdate', checkEnd );
		audio.addEventListener( 'ended', () => state === 'playing' && next() );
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
		// An expired link or a lost connection: fresh links once, then stop.
		audio.addEventListener( 'error', () => {
			if ( ! queue || ( state !== 'playing' && state !== 'paused' ) ) {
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
