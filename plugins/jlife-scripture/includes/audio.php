<?php
/**
 * Listening to the day's passages in the on-page reader (#289), a preview for
 * named testers.
 *
 * Off unless J-Life → Scripture turns it on (audio-admin.php) for chosen
 * testers or, as a beta, for every enrolled participant; or the host's private
 * config lists user IDs, which wins and means testers only:
 *   define( 'JLIFE_SCRIPTURE_AUDIO_USERS', array( 12, 34 ) );
 * Off means no buttons, no script, no style and no provider call.
 *
 * Showing a page never calls the provider. A tap sends back the payload the
 * server signed for that reader and that day; the endpoint answers with the
 * ordered slices of chapter audio to play. Nothing is cached, stored or
 * counted: listening earns nothing and writes nothing.
 *
 * Which recording belongs to which Bible is data/audio-editions.json.
 *
 * @package jlife-scripture
 */

defined( 'ABSPATH' ) || exit;

/**
 * The user IDs that may use audio. Empty means the feature is off.
 *
 * @return int[]
 */
function jlife_scripture_audio_users() {
	if ( defined( 'JLIFE_SCRIPTURE_AUDIO_USERS' ) ) {
		$users = constant( 'JLIFE_SCRIPTURE_AUDIO_USERS' );
	} else {
		$saved = jlife_scripture_audio_saved();
		$users = $saved['on'] ? $saved['users'] : array();
	}
	$users = apply_filters( 'jlife_scripture_audio_users', $users );
	return is_array( $users ) ? array_values( array_filter( array_map( 'intval', $users ), static fn( $id ) => $id > 0 ) ) : array();
}

/**
 * Who may listen: off, testers (the list above) or all (every enrolled
 * participant, and the testers). A host list means testers.
 *
 * @return string off|testers|all
 */
function jlife_scripture_audio_mode() {
	$mode = defined( 'JLIFE_SCRIPTURE_AUDIO_USERS' ) ? 'testers' : jlife_scripture_audio_saved()['mode'];
	/**
	 * Filters who may listen. The QA loader's own tester keeps it to testers.
	 *
	 * @param string $mode off|testers|all.
	 */
	$mode = apply_filters( 'jlife_scripture_audio_mode', $mode );
	return in_array( $mode, array( 'off', 'testers', 'all' ), true ) ? $mode : 'off';
}

/**
 * May this person use audio for this campaign's reading? Checked for the
 * reader and again by the endpoint. A tester may on any reading; in the beta,
 * anyone else only on a campaign they are enrolled in and that is not closed.
 *
 * @param int $user_id     User.
 * @param int $campaign_id The reading's campaign on this site (0 = none).
 * @return bool
 */
function jlife_scripture_audio_allowed( $user_id, $campaign_id = 0 ) {
	$user_id = (int) $user_id;
	if ( $user_id < 1 ) {
		return false;
	}
	if ( in_array( $user_id, jlife_scripture_audio_users(), true ) ) {
		return true;
	}
	/**
	 * Is this person enrolled in this campaign? jlife-challenges answers: an
	 * active enrollment in it, and the campaign not a draft and not closed.
	 * No campaign, or no answer, is no.
	 *
	 * @param bool $eligible    Default false.
	 * @param int  $user_id     User.
	 * @param int  $campaign_id Campaign on this site.
	 */
	return 'all' === jlife_scripture_audio_mode() && (int) $campaign_id > 0
		&& true === apply_filters( 'jlife_scripture_audio_eligible', false, $user_id, (int) $campaign_id );
}

/**
 * This site's Bible Brain key. Never printed, logged or sent to a browser.
 *
 * @return string
 */
function jlife_scripture_audio_key() {
	$key = defined( 'JLIFE_BIBLEBRAIN_KEY' ) ? (string) constant( 'JLIFE_BIBLEBRAIN_KEY' ) : jlife_scripture_audio_saved()['key'];
	return trim( (string) apply_filters( 'jlife_scripture_audio_key', $key ) );
}

/**
 * The audio editions file, filterable for tests.
 *
 * @return array
 */
function jlife_scripture_audio_config() {
	static $file = null;
	if ( null === $file ) {
		$raw  = file_get_contents( dirname( JLIFE_SCRIPTURE_FILE ) . '/data/audio-editions.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the plugin's own data file.
		$file = is_string( $raw ) ? json_decode( $raw, true ) : null;
		$file = is_array( $file ) ? $file : array();
	}
	return (array) apply_filters( 'jlife_scripture_audio_config', $file );
}

/**
 * The recording a Bible may play: enabled, with recorded approval.
 *
 * @param string $bible Registry version key.
 * @return array|null
 */
function jlife_scripture_audio_edition( $bible ) {
	foreach ( (array) ( jlife_scripture_audio_config()['editions'] ?? array() ) as $e ) {
		if ( is_array( $e ) && ( $e['bible'] ?? '' ) === $bible && true === ( $e['enabled'] ?? false )
			&& '' !== trim( (string) ( $e['approval_evidence'] ?? '' ) ) && '' !== trim( (string) ( $e['name'] ?? '' ) )
			&& preg_match( '/^[A-Z0-9-]{6,30}$/', (string) ( $e['fileset'] ?? '' ) ) && ! empty( $e['books'] ) ) {
			return $e;
		}
	}
	return null;
}

/**
 * The verse ranges to play for each passage, in order. Half-verses become
 * whole verses, and parts of one verse ("Luke 24:10b, d") play it once.
 *
 * @param string[] $references One reference per passage.
 * @param array    $edition    Edition entry.
 * @return array|null List of { passage, usfm, chapter, from, to } (to null = chapter end);
 *                    null when any passage cannot be played, so none is skipped.
 */
function jlife_scripture_audio_ranges( $references, $edition ) {
	$ranges = array();
	foreach ( array_values( (array) $references ) as $passage => $reference ) {
		$segments = jlife_scripture_parse_reference( (string) $reference );
		if ( is_wp_error( $segments ) ) {
			return null;
		}
		foreach ( $segments as $s ) {
			if ( ! in_array( $s['usfm'], (array) $edition['books'], true ) ) {
				return null;
			}
			for ( $chapter = $s['chapter_start']; $chapter <= $s['chapter_end']; $chapter++ ) {
				$next = array(
					'passage' => $passage,
					'usfm'    => $s['usfm'],
					'chapter' => $chapter,
					'from'    => null !== $s['verse_start'] && $chapter === $s['chapter_start'] ? $s['verse_start'] : 1,
					'to'      => null !== $s['verse_start'] && $chapter === $s['chapter_end'] ? $s['verse_end'] : null,
				);
				$last = count( $ranges ) - 1;
				$prev = $last >= 0 ? $ranges[ $last ] : null;
				if ( $prev && $prev['passage'] === $passage && $prev['usfm'] === $next['usfm'] && $prev['chapter'] === $chapter
					&& null !== $prev['to'] && $next['from'] >= $prev['from'] && $next['from'] <= $prev['to'] + 1 ) {
					$ranges[ $last ]['to'] = null === $next['to'] ? null : max( $prev['to'], $next['to'] );
					continue;
				}
				$ranges[] = $next;
			}
		}
	}
	return $ranges ? $ranges : null;
}

/**
 * The source the endpoint asks.
 *
 * @return Jlife_Scripture_Audio_Source|null
 */
function jlife_scripture_audio_source() {
	$source = apply_filters( 'jlife_scripture_audio_source', new Jlife_Scripture_BibleBrain_Audio_Source() );
	return $source instanceof Jlife_Scripture_Audio_Source ? $source : null;
}

/**
 * Does provider text carry our key, or the address of an authenticated API
 * call? Looks through URL and HTML encoding. Such text never goes to a browser.
 *
 * @param string $text Provider text: a media link or a copyright notice.
 * @return bool
 */
function jlife_scripture_audio_is_unsafe( $text ) {
	$key = jlife_scripture_audio_key();
	for ( $i = 0; $i < 4; $i++ ) {
		if ( ( '' !== $key && false !== stripos( $text, $key ) ) || false !== stripos( $text, '4.dbt.io' ) ) {
			return true;
		}
		$text = rawurldecode( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}
	return false;
}

/**
 * Lookups that may run at once on the whole site, so a slow provider can hold
 * only this many PHP workers.
 */
const JLIFE_SCRIPTURE_AUDIO_LOOKUPS = 2;

/**
 * Take a lookup slot without waiting. A database lock: nothing is stored, and
 * it frees itself if the request dies. It lasts only as long as this database
 * session: after a reconnect, or through a proxy that switches sessions, the
 * limit no longer holds (each lookup's time limit still does).
 *
 * @return string|null The lock's name, or null when every slot is busy.
 */
function jlife_scripture_audio_take_slot() {
	global $wpdb;
	for ( $i = 1; $i <= JLIFE_SCRIPTURE_AUDIO_LOOKUPS; $i++ ) {
		// Lock names are shared by the whole database server.
		$name = 'jls_audio_' . md5( constant( 'DB_NAME' ) . '|' . $wpdb->base_prefix ) . '_' . $i;
		if ( '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a lock, not data.
			return $name;
		}
	}
	return null;
}

/**
 * Give a lookup slot back. A failure is harmless: it goes with the connection.
 *
 * @param string|null $slot The lock's name, or null when none was taken.
 */
function jlife_scripture_audio_free_slot( $slot ) {
	global $wpdb;
	try {
		if ( null !== $slot ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $slot ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a lock, not data.
		}
	} catch ( Throwable $e ) {
		unset( $e );
	}
}

/**
 * What to play for a day: every range as { passage, url, start, end } plus the
 * copyright notice. All or nothing: a missing link, timing or notice fails.
 *
 * @param string[] $references One reference per passage.
 * @param array    $edition    Edition entry.
 * @return array|WP_Error array{ segments: array, copyright: string }.
 */
function jlife_scripture_audio_playlist( $references, $edition ) {
	$failed = new WP_Error( 'jlife_scripture_audio_unavailable', __( 'Audio is not available right now.', 'jlife-scripture' ), array( 'status' => 502 ) );
	$ranges = jlife_scripture_audio_ranges( $references, $edition );
	$source = jlife_scripture_audio_source();
	if ( null === $ranges || null === $source ) {
		return $failed;
	}
	// A notice has no use for a link with a query or a login, so one is refused as if it were signed.
	$copyright = $source->copyright( $edition );
	if ( is_wp_error( $copyright ) || '' === trim( $copyright ) || jlife_scripture_audio_is_unsafe( $copyright )
		|| preg_match( '#://[^\s<>"]*[?@]#', html_entity_decode( rawurldecode( $copyright ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) {
		return $failed;
	}
	$chapters = array();
	$segments = array();
	foreach ( $ranges as $r ) {
		$id = $r['usfm'] . '.' . $r['chapter'];
		if ( ! isset( $chapters[ $id ] ) ) {
			$chapters[ $id ] = $source->chapter( $edition, $r['usfm'], $r['chapter'] );
		}
		$audio = $chapters[ $id ];
		if ( is_wp_error( $audio ) || empty( $audio['url'] ) ) {
			return $failed;
		}
		if ( jlife_scripture_audio_is_unsafe( $audio['url'] ) ) {
			return $failed;
		}
		$verses = (array) $audio['verses'];
		if ( ! isset( $verses[ $r['from'] ] ) || ( null !== $r['to'] && ! isset( $verses[ $r['to'] ] ) ) ) {
			return $failed;
		}
		$end = null;
		if ( null !== $r['to'] && jlife_scripture_chapter_length( $r['usfm'], $r['chapter'] ) !== $r['to'] ) {
			// The start of the next timed verse (a Bible may leave a verse number out).
			ksort( $verses );
			foreach ( $verses as $verse => $time ) {
				if ( $verse > $r['to'] ) {
					$end = (float) $time;
					break;
				}
			}
			if ( null === $end || $end <= $verses[ $r['from'] ] ) {
				return $failed;
			}
		}
		$segments[] = array(
			'passage' => $r['passage'],
			'url'     => $audio['url'],
			'start'   => (float) $verses[ $r['from'] ],
			'end'     => $end,
		);
	}
	return array(
		'segments'  => $segments,
		'copyright' => $copyright,
	);
}

/**
 * The payload a rendered day carries: who it is for, which site and campaign,
 * which Bible, which references, signed so the endpoint cannot be asked for
 * anything else.
 *
 * @param int      $user_id     Reader.
 * @param string   $bible       Version key.
 * @param string[] $references  One per passage.
 * @param int      $campaign_id The reading's campaign (0 = none).
 * @return string
 */
function jlife_scripture_audio_payload( $user_id, $bible, $references, $campaign_id = 0 ) {
	$data = base64_encode( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- transport of a signed payload.
		(string) wp_json_encode(
			array(
				'u' => (int) $user_id,
				's' => get_current_blog_id(),
				'c' => (int) $campaign_id,
				'v' => (string) $bible,
				'p' => array_values( $references ),
			)
		)
	);
	return $data . '.' . wp_hash( 'jlife-scripture-audio|' . $data );
}

/**
 * A signed payload's contents, when the signature holds and it was issued by
 * this site. Sites of one network can share salts, so the site is checked too.
 *
 * @param string $payload As sent back by the page.
 * @return array|null
 */
function jlife_scripture_audio_open_payload( $payload ) {
	$parts = explode( '.', (string) $payload );
	if ( 2 !== count( $parts ) || ! hash_equals( wp_hash( 'jlife-scripture-audio|' . $parts[0] ), $parts[1] ) ) {
		return null;
	}
	$data = json_decode( (string) base64_decode( $parts[0], true ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- reading our own signed payload.
	return is_array( $data ) && isset( $data['u'], $data['s'], $data['c'], $data['v'], $data['p'] ) && is_array( $data['p'] )
		&& get_current_blog_id() === (int) $data['s'] ? $data : null;
}

add_action( 'rest_api_init', 'jlife_scripture_audio_register_route' );
add_filter( 'rest_post_dispatch', 'jlife_scripture_audio_no_store', 10, 3 );

/**
 * POST jlife/v1/scripture-audio.
 */
function jlife_scripture_audio_register_route() {
	register_rest_route(
		'jlife/v1',
		'/scripture-audio',
		array(
			'methods'             => 'POST',
			'callback'            => 'jlife_scripture_audio_rest',
			'permission_callback' => 'jlife_scripture_audio_permission',
			'args'                => array(
				'payload' => array(
					'type'      => 'string',
					'required'  => true,
					'maxLength' => 4000,
				),
			),
		)
	);
}

/**
 * Signed in, with a REST nonce, a payload this site signed for this person, and
 * allowed now for its campaign: enrollment and campaign are checked again here,
 * not taken from when the page was shown.
 *
 * @param WP_REST_Request $request Request.
 * @return true|WP_Error
 */
function jlife_scripture_audio_permission( $request ) {
	$user_id = get_current_user_id();
	$data    = $user_id > 0 ? jlife_scripture_audio_open_payload( (string) $request->get_param( 'payload' ) ) : null;
	if ( $data && (int) $data['u'] === $user_id && jlife_scripture_audio_allowed( $user_id, (int) $data['c'] )
		&& wp_verify_nonce( (string) $request->get_header( 'x_wp_nonce' ), 'wp_rest' ) ) {
		return true;
	}
	return new WP_Error( 'jlife_scripture_audio_refused', __( 'Audio is not available right now.', 'jlife-scripture' ), array( 'status' => $user_id > 0 ? 403 : 401 ) );
}

/**
 * The playlist for a signed day.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function jlife_scripture_audio_rest( $request ) {
	$data    = jlife_scripture_audio_open_payload( (string) $request->get_param( 'payload' ) );
	$edition = $data && get_current_user_id() === (int) $data['u'] ? jlife_scripture_audio_edition( (string) $data['v'] ) : null;
	if ( null === $edition ) {
		return new WP_Error( 'jlife_scripture_audio_refused', __( 'Audio is not available right now.', 'jlife-scripture' ), array( 'status' => 403 ) );
	}
	$slot    = null;
	$started = microtime( true );
	try {
		$slot = jlife_scripture_audio_take_slot();
		if ( null === $slot ) {
			return new WP_Error( 'jlife_scripture_audio_busy', __( 'Audio is not available right now.', 'jlife-scripture' ), array( 'status' => 503 ) );
		}
		$playlist = jlife_scripture_audio_playlist( $data['p'], $edition );
	} catch ( Throwable $e ) {
		// Dropped unread: its message or stack trace could hold the request URL, so it must not reach PHP's log.
		$playlist = new WP_Error( 'jlife_scripture_audio_unavailable', __( 'Audio is not available right now.', 'jlife-scripture' ), array( 'status' => 502 ) );
	} finally {
		jlife_scripture_audio_free_slot( $slot );
	}
	if ( is_wp_error( $playlist ) ) {
		return $playlist;
	}
	// How much of the wait was the provider's, for the browser's network panel. A number only.
	$took = (int) round( 1000 * ( microtime( true ) - $started ) );
	return new WP_REST_Response( $playlist, 200, array( 'Server-Timing' => 'lookup;dur=' . $took ) );
}

/**
 * Links are signed and short-lived: no answer from this route is cached.
 *
 * @param WP_HTTP_Response $response Response.
 * @param WP_REST_Server   $server   Server.
 * @param WP_REST_Request  $request  Request.
 * @return WP_HTTP_Response
 */
function jlife_scripture_audio_no_store( $response, $server, $request ) {
	if ( '/jlife/v1/scripture-audio' === $request->get_route() ) {
		$response->header( 'Cache-Control', 'no-store' );
	}
	return $response;
}

/**
 * What the reader needs to offer audio for a day, or null: only the signed-in
 * tester's own reader, following their first Bible, never another edition.
 *
 * @param int    $user_id     Participant the reader is rendered for.
 * @param string $forced      Forced language (the public pages), or ''.
 * @param array  $choice      The first Bible's jlife_scripture_reader_choice_for().
 * @param array  $passages    Plan day passages.
 * @param int    $campaign_id The reading's campaign (0 = none).
 * @return array|null array{ edition: array, references: string[], payload: string }.
 */
function jlife_scripture_audio_for_reader( $user_id, $forced, $choice, $passages, $campaign_id = 0 ) {
	if ( '' !== $forced || get_current_user_id() !== (int) $user_id || ! jlife_scripture_audio_allowed( $user_id, $campaign_id ) || ! $choice['native'] ) {
		return null;
	}
	$bible      = (string) $choice['version']['key'];
	$edition    = jlife_scripture_audio_edition( $bible );
	$references = array_map(
		static fn( $p ) => (string) ( is_array( $p ) ? ( $p['display'] ?? '' ) : $p ),
		array_values( $passages )
	);
	if ( null === $edition || null === jlife_scripture_audio_ranges( $references, $edition ) ) {
		return null;
	}
	return array(
		'edition'    => $edition,
		'references' => $references,
		'payload'    => jlife_scripture_audio_payload( $user_id, $bible, $references, $campaign_id ),
	);
}

/**
 * The reader element's data for the script, escaped as an attribute.
 *
 * @param array $audio jlife_scripture_audio_for_reader().
 * @return string
 */
function jlife_scripture_audio_attribute( $audio ) {
	return ' data-jls-audio="' . esc_attr(
		(string) wp_json_encode(
			array(
				'endpoint' => rest_url( 'jlife/v1/scripture-audio' ),
				'nonce'    => wp_create_nonce( 'wp_rest' ),
				'payload'  => $audio['payload'],
				'text'     => array(
					'loading'  => __( 'Loading audio…', 'jlife-scripture' ),
					'paused'   => __( 'Paused.', 'jlife-scripture' ),
					'finished' => __( 'Finished the reading.', 'jlife-scripture' ),
					'failed'   => __( 'Audio is not available right now.', 'jlife-scripture' ),
					'again'    => __( 'Tap again to listen.', 'jlife-scripture' ),
				),
			)
		)
	) . '"';
}

/**
 * A passage heading with its speaker button beside it (outside the h3, so the
 * heading text stays clean), the whole-verse note for a half-verse, and the
 * place for this passage's announcements. The button shows once the script runs.
 *
 * @param string         $heading  The h3.
 * @param string         $label    The passage as shown.
 * @param array|WP_Error $segments Parsed reference.
 * @return string
 */
function jlife_scripture_audio_heading( $heading, $label, $segments ) {
	$icons = '<svg class="jls-icon-listen" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M4 9h4l5-4v14l-5-4H4z" fill="currentColor"/><path d="M16.5 8.5a5 5 0 0 1 0 7M19 6a8.5 8.5 0 0 1 0 12" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>'
		. '<svg class="jls-icon-pause" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M7 5h4v14H7zm6 0h4v14h-4z" fill="currentColor"/></svg>'
		. '<svg class="jls-icon-play" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M8 5v14l11-7z" fill="currentColor"/></svg>';
	/* translators: %s: Scripture reference, e.g. "Luke 4:14b-15". */
	$listen = sprintf( __( 'Listen to %s', 'jlife-scripture' ), $label );
	/* translators: %s: Scripture reference. */
	$pause = sprintf( __( 'Pause %s', 'jlife-scripture' ), $label );
	/* translators: %s: Scripture reference. */
	$resume = sprintf( __( 'Resume %s', 'jlife-scripture' ), $label );
	/* translators: %s: Scripture reference. */
	$loading = sprintf( __( 'Loading %s', 'jlife-scripture' ), $label );
	$half    = ! is_wp_error( $segments ) && array_filter( $segments, static fn( $s ) => $s['verse_start_part'] || $s['verse_end_part'] );
	return '<div class="jls-head">' . $heading
		. '<button type="button" class="jls-listen" hidden aria-label="' . esc_attr( $listen ) . '" data-listen="' . esc_attr( $listen )
		. '" data-pause="' . esc_attr( $pause ) . '" data-resume="' . esc_attr( $resume ) . '" data-loading="' . esc_attr( $loading ) . '">' . $icons . '</button></div>'
		. ( $half ? '<p class="jls-note jls-audio-half" hidden><small>' . esc_html__( 'Audio reads the whole verse.', 'jlife-scripture' ) . '</small></p>' : '' )
		. '<p class="jls-note jls-audio-status" role="status"></p>';
}

/**
 * One line above the day's passages: the recording's short name and "Copyright
 * and terms", which opens its full name, the provider's whole notice (filled by
 * the script) and the terms link. Bible Brain's license (section 4) asks that
 * copyright information be "readily accessible" and gives a button that opens
 * it as its example.
 *
 * @param array $audio jlife_scripture_audio_for_reader().
 * @return string
 */
function jlife_scripture_audio_info( $audio ) {
	$locale  = str_replace( '_', '-', determine_locale() );
	$edition = $audio['edition'];
	$name    = (string) ( 0 === strpos( $locale, 'vi' ) && ! empty( $edition['name_vi'] ) ? $edition['name_vi'] : $edition['name'] );
	$short   = (string) ( ! empty( $edition['short'] ) ? $edition['short'] : $name );
	return '<details class="jls-audio-info" hidden lang="' . esc_attr( $locale ) . '"><summary>'
		/* translators: %s: name of the audio recording. */
		. esc_html( sprintf( __( 'Recording: %s', 'jlife-scripture' ), $short ) )
		. ' · <span>' . esc_html__( 'Copyright and terms', 'jlife-scripture' ) . '</span></summary>'
		. ( $short === $name ? '' : '<p>' . esc_html( $name ) . '</p>' )
		. '<p class="jls-audio-copyright" lang="en"></p>'
		. '<p><a href="' . esc_url( (string) ( jlife_scripture_audio_config()['terms_url'] ?? '' ) ) . '" target="_blank" rel="noopener">'
		. esc_html__( 'Audio terms and conditions (opens in a new tab)', 'jlife-scripture' ) . '</a></p></details>';
}

/**
 * The script, and the buttons' style on the reader's own stylesheet handle (so
 * pages that print that handle print it too). Only called when audio is on.
 */
function jlife_scripture_audio_enqueue() {
	wp_enqueue_script( 'jlife-scripture-audio', plugins_url( 'assets/audio.js', JLIFE_SCRIPTURE_FILE ), array(), '0.1.5', true );
	if ( ! wp_styles()->get_data( 'jlife-scripture', 'after' ) ) {
		wp_add_inline_style( 'jlife-scripture', (string) file_get_contents( dirname( JLIFE_SCRIPTURE_FILE ) . '/assets/audio.css' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the plugin's own stylesheet.
	}
}
