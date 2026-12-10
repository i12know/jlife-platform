/* Listening to the day's passages (#289): one <audio> element playing slices of
 * chapter files in order. Links are asked for only after a tap. Only the first
 * wait, pause, finish and problems are announced, so nothing talks over the reading.
 *
 * Each button is its own passage's: it plays, pauses or resumes that passage,
 * and switches to it when another is being read. A tap shows at once, as a
 * turning ring until there is sound.
 *
 * The reader's latest choice wins. A tap sets state, slice and position at
 * once. Media events arrive late and in any order, so a handler looks at the
 * element as it is now and only brings it in line with that choice. Lookups and
 * play() promises are dropped when `intent` has moved on. */
( () => {
	'use strict';
	const LINK_LIFE_MS = 23 * 3600 * 1000; // The provider's signed links last about 24 hours.
	const LOOKUP_MS = 20 * 1000; // The server gives up after about 12 seconds.
	const BUSY_MS = 2 * 1000; // Every lookup slot was taken: ask once more after this.
	const STALL_MS = 15 * 1000; // Playing, but the reading has not moved.
	const DOUBLE_MS = 500; // A second tap this soon is part of the first.
	const PATIENCE_MS = 5 * 1000; // Until there is sound, a tap this soon means "play", not "cancel".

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
		const notice = info.querySelector( '.jls-audio-copyright' );
		const audio = document.createElement( 'audio' );
		audio.preload = 'auto';
		reader.append( audio );

		let state = 'idle'; // idle | loading | playing | paused
		let queue = null;
		let fetchedAt = 0;
		let index = 0; // Current slice.
		let passage = 0; // Current passage (button).
		let loadedUrl = null; // The chapter file in the audio element; null while links are looked up.
		let pendingSeek = null; // Where to read from, until the seek to it has been made and has landed.
		let asked = false; // The one seek to pendingSeek has been made, after playing began.
		let begun = false; // The file in the element has played. Before that Safari reports a seek without sounding it.
		let endTimer = null;
		let retried = false;
		let intent = 0; // Grows with every choice: a tap, or pause and play from outside the page.
		let lookup = null; // The lookup in flight; it covers the whole day, so later taps share it.
		let broken = false; // The current links failed: resuming needs new ones.
		let buffering = false; // Playing, but no sound yet.
		let stallTimer = null;
		let mark = 0; // How far the reading had got by itself, or where the last seek landed.
		let movedAt = 0; // When the reading last moved on by itself.
		let watchedUrl = null;
		// A seek is under way until its seeked has been handled. The element clears
		// `seeking` and sends timeupdate first, so `seeking` alone cannot say.
		let seekBusy = false;
		let tappedAt = 0; // The last tap that started something,
		let heard = false; // and whether it has been heard.

		// Problems are shown. The rest is for screen readers: the button shows it.
		function say( message, problem = false ) {
			buttons.forEach( ( button, i ) => {
				const status = button.closest( '.jls-passage' ).querySelector( '.jls-audio-status' );
				status.className = `jls-note jls-audio-status${ problem ? '' : ' jls-quiet' }`;
				status.textContent = i === passage ? message : '';
			} );
		}

		function render() {
			buttons.forEach( ( button, i ) => {
				const mine = i === passage ? state : 'idle';
				const waiting = mine === 'loading' || ( mine === 'playing' && buffering );
				button.classList.toggle( 'jls-waiting', waiting );
				button.classList.toggle( 'jls-playing', mine === 'playing' && ! waiting );
				button.classList.toggle( 'jls-paused', mine === 'paused' );
				button.setAttribute( 'aria-busy', String( waiting ) );
				button.setAttribute( 'aria-label', button.dataset[ waiting ? 'loading' : { idle: 'listen', paused: 'resume' }[ mine ] ?? 'pause' ] );
			} );
			if ( 'mediaSession' in navigator && state !== 'idle' && window.MediaMetadata ) {
				navigator.mediaSession.metadata = new window.MediaMetadata( {
					title: buttons[ passage ].closest( '.jls-passage' ).querySelector( '.jls-ref' ).textContent,
				} );
			}
		}

		function clearEndTimer() {
			clearTimeout( endTimer );
			endTimer = null;
		}

		// Some stalls send no event at all, so the watch measures how long the
		// reading has not moved on by itself. A seek moves the position too, but is
		// not reading (see 'seeked'). Fifteen seconds with no reading, counted from
		// the last time it moved, is a stall; a short buffer is not.
		function moved() {
			if ( state === 'playing' && loadedUrl === watchedUrl && pendingSeek === null && ! seekBusy && ! audio.seeking && audio.currentTime > mark ) {
				mark = audio.currentTime;
				movedAt = Date.now();
			}
		}

		function check( wait ) {
			clearTimeout( stallTimer );
			stallTimer = setTimeout( () => {
				if ( state !== 'playing' ) {
					return;
				}
				moved();
				const still = Date.now() - movedAt;
				if ( still < STALL_MS ) {
					check( STALL_MS - still );
				} else {
					trouble();
				}
			}, wait );
		}

		// Start counting afresh: play, resume, another passage, fresh links.
		function watch() {
			mark = audio.currentTime;
			movedAt = Date.now();
			watchedUrl = loadedUrl;
			check( STALL_MS );
		}

		function halt( to ) {
			clearEndTimer();
			clearTimeout( stallTimer );
			state = to;
			buffering = false;
			audio.pause();
			render();
		}

		function pause() {
			halt( 'paused' );
			say( config.text.paused );
		}

		// It could not be played: keep the place for the next tap.
		function fail() {
			pendingSeek = place() ?? queue.segments[ index ].start;
			loadedUrl = null;
			broken = true;
			fetchedAt = -Infinity; // The next tap, on any passage, gets fresh links.
			halt( 'paused' );
			say( config.text.failed, true );
		}

		// flowing: the sound is there already, or the next moment.
		function start( flowing = false ) {
			const mine = intent;
			state = 'playing';
			buffering = ! flowing;
			heard = heard || flowing;
			render();
			watch();
			audio.play().catch( ( error ) => {
				// AbortError only means another load or pause replaced this call.
				if ( error.name === 'NotAllowedError' && mine === intent && state === 'playing' ) {
					halt( 'paused' );
					say( config.text.again, true );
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
			passage = slice.passage;
			say( '' );
			if ( loadedUrl === slice.url && ! audio.error ) {
				if ( audio.readyState === 0 || ! begun ) {
					// Not playing yet: the newest place waits for the seek that follows 'playing'.
					pendingSeek = time > 0 || audio.readyState === 0 ? time : null;
					asked = false;
					audio.muted = time > 0;
				} else {
					pendingSeek = null; // A queued loadedmetadata must not go back to an older place.
					asked = false;
					if ( ! carryOn ) {
						audio.muted = true; // The old passage must not be heard during the seek.
						seekBusy = true;
						audio.currentTime = time;
					}
				}
			} else {
				loadedUrl = slice.url;
				pendingSeek = time;
				asked = false;
				begun = false;
				audio.muted = time > 0; // Silent until the seek has happened.
				seekBusy = false; // A new file drops any seek: no seeked will come.
				// No #t= link: iPhone Safari then reports the wanted time while sounding from the start.
				audio.src = slice.url;
			}
			start( carryOn && loadedUrl === slice.url && audio.readyState > 2 );
		}

		function stop( message, problem = false ) {
			index = 0;
			pendingSeek = null;
			halt( 'idle' );
			audio.muted = false;
			say( message, problem );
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
			const send = () => fetch( config.endpoint, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': config.nonce },
				body: JSON.stringify( { payload: config.payload } ),
				signal: abort.signal,
			} );
			try {
				let response = await send();
				if ( response.status === 503 ) {
					await new Promise( ( resolve ) => setTimeout( resolve, BUSY_MS ) );
					response = await send();
				}
				const body = response.ok ? await response.json() : null;
				return body?.segments?.length ? body : null;
			} catch {
				return null;
			} finally {
				clearTimeout( timer );
			}
		}

		// Links and the notice. A good answer is kept even if nobody waits for it any more.
		async function getLinks() {
			const shared = lookup = lookup ?? ask();
			const body = await shared;
			if ( lookup === shared ) {
				lookup = null;
				if ( body ) {
					queue = body;
					fetchedAt = Date.now();
					broken = false;
				}
				notice.textContent = queue?.copyright ?? config.text.failed;
			}
			return body;
		}

		// Get links, then play: the tapped passage, or the same slice and place again.
		async function fetchAndPlay( target, slice, at ) {
			const mine = intent;
			clearEndTimer();
			state = 'loading';
			loadedUrl = null;
			pendingSeek = slice === undefined ? null : at ?? queue.segments[ slice ].start;
			passage = target;
			render();
			say( config.text.loading );
			const body = await getLinks();
			if ( mine !== intent ) {
				return; // A later tap took over: this answer, good or bad, starts and stops nothing.
			}
			if ( ! body ) {
				if ( slice === undefined ) {
					stop( config.text.failed, true );
				} else {
					fail();
				}
				return;
			}
			go( slice ?? queue.segments.findIndex( ( s ) => s.passage === target ), at );
		}

		// The place in the current slice, to come back to.
		function place() {
			return pendingSeek ?? ( audio.currentTime || undefined );
		}

		function tap( i ) {
			if ( i === passage && ( state === 'playing' || state === 'loading' ) ) {
				const since = Date.now() - tappedAt;
				if ( since < DOUBLE_MS || ( ! heard && since < PATIENCE_MS ) ) {
					return;
				}
				intent++;
				// While links are renewed there is a place to keep; before the first reading there is none.
				if ( state === 'playing' || pendingSeek !== null ) {
					pause();
				} else {
					stop( '' );
				}
				return;
			}
			intent++;
			tappedAt = Date.now();
			heard = false;
			const resume = state === 'paused' && i === passage;
			say( '' );
			retried = false;
			if ( ! queue || Date.now() - fetchedAt > LINK_LIFE_MS || ( resume && ( loadedUrl === null ? broken : audio.error ) ) ) {
				// Keep the place before the element is reused.
				const slice = resume && queue ? index : undefined;
				const at = slice === undefined ? undefined : place();
				// Start the element inside the tap; the real source follows.
				loadedUrl = null;
				audio.muted = false;
				seekBusy = false;
				asked = false;
				begun = false;
				audio.src = silence();
				audio.play().catch( () => {} );
				fetchAndPlay( i, slice, at );
			} else if ( resume && loadedUrl === null ) {
				go( index, place() ); // New links came while it was paused.
			} else if ( resume && audio.ended ) {
				next(); // Paused in the moment the file ran out: play() would begin it again.
			} else if ( resume ) {
				start( audio.readyState > 2 && ! audio.seeking );
				checkEnd();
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

		// There is sound: the ring stops turning.
		function sounding() {
			if ( state === 'playing' && buffering && loadedUrl !== null && pendingSeek === null
				&& ! audio.seeking && ! audio.paused && ! audio.muted && audio.readyState > 2 ) {
				buffering = false;
				heard = true;
				render();
			}
		}

		// An expired link, a lost connection or a reading that stands still: fresh
		// links once, then stop and keep the place.
		function trouble() {
			broken = true;
			if ( retried ) {
				fail();
				return;
			}
			retried = true;
			clearTimeout( stallTimer );
			const at = place();
			state = 'loading'; // So this pause is not taken for one from outside.
			audio.pause();
			fetchAndPlay( passage, index, at );
		}

		// Playback has begun, silently, on a file that is to be read from a later
		// place. iPhone Safari may report that place while sounding from the start,
		// so the reported time proves nothing: seek there now, once, whatever it
		// reports. The sound stays off until that seek has landed ('seeked').
		function arrive() {
			if ( state === 'playing' && pendingSeek !== null && ! asked && ! seekBusy && ! audio.seeking
				&& ! audio.paused && loadedUrl !== null && audio.readyState > 0 ) {
				asked = true;
				seekBusy = true;
				// A seek to where the element already says it is may be dropped, with no
				// 'seeked' to unmute on, or be only reported (the original Safari failure).
				// A millisecond on makes it a real seek.
				audio.currentTime = Math.abs( audio.currentTime - pendingSeek ) < 0.001 ? pendingSeek + 0.001 : pendingSeek;
			}
		}

		audio.addEventListener( 'loadedmetadata', () => {
			if ( audio.readyState === 0 || loadedUrl === null ) {
				return;
			}
			if ( pendingSeek === 0 ) {
				pendingSeek = null; // From the very start: there is nothing to seek to.
			}
			if ( pendingSeek === null && ! audio.seeking ) {
				audio.muted = false;
			}
		} );
		// Also the browser's own seeks: a start-time link, the lock screen.
		audio.addEventListener( 'seeking', () => {
			seekBusy = true;
		} );
		audio.addEventListener( 'seeked', () => {
			mark = audio.currentTime; // Arriving at a verse is not reading it: movedAt stays.
			seekBusy = audio.seeking; // Still true if a newer seek has begun.
			if ( asked && ! audio.seeking ) {
				asked = false;
				pendingSeek = null; // The place is reached; from here the reading counts.
			}
			if ( pendingSeek === null && ! audio.seeking ) {
				audio.muted = false;
				sounding();
			}
		} );
		audio.addEventListener( 'waiting', () => {
			if ( state === 'playing' && ! audio.paused && audio.readyState < 3 && ! buffering ) {
				buffering = true;
				render();
			}
		} );
		audio.addEventListener( 'timeupdate', () => {
			moved();
			sounding();
			checkEnd();
		} );
		audio.addEventListener( 'ended', () => state === 'playing' && audio.ended && next() );
		// Outside interruptions (calls, headphones, other apps); a tap has already
		// set the state. Chrome also pauses the element itself when a link fails:
		// that is left to the error handler.
		audio.addEventListener( 'pause', () => {
			if ( state === 'playing' && audio.paused && ! audio.ended && ! audio.error ) {
				intent++;
				pause();
			}
		} );
		audio.addEventListener( 'playing', () => {
			if ( audio.paused ) {
				return;
			}
			begun = begun || ( loadedUrl !== null && audio.readyState > 0 );
			if ( state === 'idle' || ( state === 'paused' && loadedUrl === null ) ) {
				audio.pause(); // A media key after the end must not read on past the passage.
			} else if ( state === 'paused' ) {
				intent++;
				state = 'playing'; // Resumed from outside the page, e.g. the lock screen.
				render();
				say( '' );
				watch();
				arrive();
				checkEnd();
			} else {
				arrive();
				sounding();
			}
		} );
		// While paused, wait for the tap that resumes.
		audio.addEventListener( 'error', () => {
			if ( queue && state === 'playing' && audio.error ) {
				trouble();
			}
		} );

		// The notice can be read without listening first.
		info.hidden = false;
		info.addEventListener( 'toggle', () => {
			if ( info.open && ! queue ) {
				notice.textContent = config.text.loading;
				getLinks();
			}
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
