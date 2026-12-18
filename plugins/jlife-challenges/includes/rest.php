<?php
/**
 * REST endpoints for SOAP draft autosave (M6, #61), the daily reading email
 * checkbox (#135), the My Bible choice (#140) and the Language setting (#159).
 * Signed-in users only; nonce-checked by WordPress's REST
 * cookie authentication (without the nonce the request is treated as signed
 * out). Submitting stays a plain form POST so it works without JavaScript. A
 * draft is one text (#98); it is never shared and never scored.
 *
 * @package jlife-challenges
 */

defined( 'ABSPATH' ) || exit;

add_action( 'rest_api_init', 'jlife_challenges_register_rest' );

/**
 * Register routes.
 */
function jlife_challenges_register_rest() {
	register_rest_route(
		'jlife/v1',
		'/group/roster',
		array(
			'methods'             => 'POST', // Read-only. Keep names out of navigable GET responses.
			'permission_callback' => static fn( WP_REST_Request $request ) => is_user_logged_in() && (bool) wp_verify_nonce( (string) $request->get_header( 'X-WP-Nonce' ), 'wp_rest' ),
			'args'                => array(
				'campaign_id' => array(
					'type'     => 'integer',
					'minimum'  => 1,
					'required' => true,
				),
				'group_id'    => array(
					'type'     => 'integer',
					'minimum'  => 1,
					'required' => true,
				),
			),
			'callback'            => 'jlife_challenges_rest_group_roster',
		)
	);
	register_rest_route(
		'jlife/v1',
		'/soap/draft',
		array(
			'methods'             => 'POST',
			'permission_callback' => static fn() => is_user_logged_in(),
			'args'                => array(
				'campaign_id'  => array(
					'type'     => 'integer',
					'required' => true,
				),
				'day_key'      => array(
					'type'     => 'string',
					'required' => true,
				),
				'text'         => array(
					'type'     => 'string',
					'required' => false,
				),
				'fields'       => array(
					'type'     => 'object',
					'required' => false,
				),
				// A carried practice draft (#305): the ticked boxes, and "this text was written without it".
				'share_groups' => array(
					'type'     => 'array',
					'items'    => array( 'type' => 'integer' ),
					'required' => false,
				),
				'fresh'        => array(
					'type'     => 'boolean',
					'required' => false,
				),
				// The saved version this page last saw (entry-lock.php). An older one writes nothing.
				'base'         => array(
					'type'     => 'string',
					'required' => false,
				),
			),
			'callback'            => 'jlife_challenges_rest_save_draft',
		)
	);
	// The photo of a handwritten reflection, saved with the draft as soon as it is chosen (#244). A multipart POST; signed in and nonce-checked like the draft route.
	foreach ( array(
		'/soap/photo'        => 'jlife_challenges_rest_save_photo',
		'/soap/photo/remove' => 'jlife_challenges_rest_remove_photo',
	) as $route => $callback ) {
		register_rest_route(
			'jlife/v1',
			$route,
			array(
				'methods'             => 'POST',
				'permission_callback' => static fn() => is_user_logged_in(),
				'args'                => array(
					'campaign_id' => array(
						'type'     => 'integer',
						'required' => true,
					),
					'day_key'     => array(
						'type'     => 'string',
						'required' => true,
					),
				),
				'callback'            => $callback,
			)
		);
	}
	register_rest_route(
		'jlife/v1',
		'/reminder',
		array(
			'methods'             => 'POST',
			'permission_callback' => static fn() => is_user_logged_in(),
			'args'                => array(
				'on' => array(
					'type'     => 'boolean',
					'required' => false,
				),
			),
			'callback'            => 'jlife_challenges_rest_save_reminder',
		)
	);
	register_rest_route(
		'jlife/v1',
		'/language',
		array(
			'methods'             => 'POST',
			'permission_callback' => static fn() => is_user_logged_in(),
			'args'                => array(
				'locale' => array(
					'type'     => 'string',
					'required' => true,
				),
			),
			'callback'            => 'jlife_challenges_rest_save_language',
		)
	);
	register_rest_route(
		'jlife/v1',
		'/bible',
		array(
			'methods'             => 'POST',
			'permission_callback' => static fn() => is_user_logged_in(),
			'args'                => array(
				'bible_version'   => array(
					'type'     => array( 'string', 'null' ),
					'required' => false,
				),
				'bible_version_2' => array(
					'type'     => array( 'string', 'null' ),
					'required' => false,
				),
			),
			'callback'            => 'jlife_challenges_rest_save_bible',
		)
	);
}

add_filter( 'rest_post_dispatch', 'jlife_challenges_roster_no_store', 10, 3 );

/**
 * Prevent HTTP storage for every response to the roster route, including errors.
 *
 * @param WP_REST_Response $response Response.
 * @param WP_REST_Server   $server   REST server.
 * @param WP_REST_Request  $request  Current request.
 * @return WP_REST_Response
 */
function jlife_challenges_roster_no_store( WP_REST_Response $response, WP_REST_Server $server, WP_REST_Request $request ) {
	if ( '/jlife/v1/group/roster' === untrailingslashit( $request->get_route() ) ) {
		$response->header( 'Cache-Control', JLIFE_CHALLENGES_GROUP_CACHE_CONTROL );
	}
	return $response;
}

/**
 * Resolve current roster permission for the selected group in the active campaign.
 *
 * @param WP_REST_Request $request Current request.
 * @return WP_REST_Response|WP_Error
 */
function jlife_challenges_rest_group_roster( WP_REST_Request $request ) {
	$user_id  = get_current_user_id();
	$campaign = jlife_challenges_participant_campaign( $user_id );
	$denied   = jlife_challenges_denied();
	$denied->add_data( array( 'status' => 403 ) );
	if ( ! $campaign || (int) $campaign['campaign']['id'] !== (int) $request['campaign_id'] ||
		( function_exists( 'jlife_auth_needs_consent' ) && jlife_auth_needs_consent( $user_id ) ) ) {
		return $denied;
	}
	$view = jlife_challenges_group_roster( $user_id, (int) $request['campaign_id'], (int) $request['group_id'] );
	if ( 0 === $view['member_count'] ) {
		return $denied;
	}
	return new WP_REST_Response(
		array(
			'html'  => jlife_challenges_group_roster_html( $view ),
			'count' => jlife_challenges_member_count_label( $view['member_count'] ),
		),
		200
	);
}

/**
 * The HTTP status for a refused photo request.
 *
 * @param WP_Error $error Error from the photo functions.
 * @return int
 */
function jlife_challenges_photo_status( $error ) {
	$code = $error->get_error_code();
	if ( 'jlife_denied' === $code ) {
		return 403;
	}
	return 'jlife_photo_big' === $code ? 413 : ( 'jlife_photo_failed' === $code || 'jlife_photo_unsupported' === $code ? 500 : 400 );
}

/**
 * Add or replace the draft photo. Never scores.
 *
 * @param WP_REST_Request $request Request (multipart, file field "photo").
 * @return WP_REST_Response|WP_Error
 */
function jlife_challenges_rest_save_photo( WP_REST_Request $request ) {
	/**
	 * Uploaded files; the stubs type this narrowly, but it is outside input, so stay defensive.
	 *
	 * @var array<string, mixed> $files
	 */
	$files = $request->get_file_params();
	$r     = jlife_challenges_photo_attach(
		get_current_user_id(),
		(int) $request['campaign_id'],
		(string) $request['day_key'],
		isset( $files['photo'] ) && is_array( $files['photo'] ) ? $files['photo'] : array()
	);
	if ( is_wp_error( $r ) ) {
		$r->add_data( array( 'status' => jlife_challenges_photo_status( $r ) ) );
		return $r;
	}
	return new WP_REST_Response(
		array(
			'saved'    => true,
			'replaced' => $r['replaced'],
			'url'      => jlife_challenges_photo_url( $r['photo_id'] ),
			'thumb'    => jlife_challenges_photo_url( $r['photo_id'], true ),
		),
		200
	);
}

/**
 * Remove the draft (or submitted entry's) photo.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function jlife_challenges_rest_remove_photo( WP_REST_Request $request ) {
	$r = jlife_challenges_photo_remove( get_current_user_id(), (int) $request['campaign_id'], (string) $request['day_key'] );
	if ( is_wp_error( $r ) ) {
		$r->add_data( array( 'status' => jlife_challenges_photo_status( $r ) ) );
		return $r;
	}
	return new WP_REST_Response( array( 'removed' => true ), 200 );
}

/**
 * Save a draft.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function jlife_challenges_rest_save_draft( WP_REST_Request $request ) {
	$text = $request['text'];
	if ( ! is_string( $text ) ) {
		// A page open from before #98 still sends the four parts: join them.
		$parts = (array) $request['fields'];
		if ( ! $parts ) {
			return new WP_Error( 'jlife_text_missing', 'Missing text.', array( 'status' => 400 ) );
		}
		$sections = array();
		foreach ( JLIFE_CHALLENGES_LEGACY_COLUMNS as $column => $letter ) {
			$sections[ $letter ] = is_scalar( $parts[ $column ] ?? null ) ? (string) $parts[ $column ] : '';
		}
		$text = jlife_challenges_join_sections( $sections, jlife_challenges_soap_headings_en() );
	}
	$user_id = get_current_user_id();
	$cid     = (int) $request['campaign_id'];
	$day_key = (string) $request['day_key'];
	$fresh   = (bool) $request['fresh'];
	$ticks   = isset( $request['share_groups'] ) ? (array) $request['share_groups'] : null;
	$guard   = jlife_challenges_entry_guard_on( $cid ); // Decided once: the lock and the checks below use the same answer.
	if ( ! $guard ) {
		// Exactly as before the entry guard: the database wins (#436), and no version is read or returned.
		if ( $fresh && jlife_challenges_find_entry( $user_id, $cid, $day_key ) ) {
			return new WP_Error( 'jlife_device_copy_stale', __( 'This reflection was not saved', 'jlife-challenges' ), array( 'status' => 409 ) );
		}
		$id = jlife_challenges_save_draft( $user_id, $cid, $day_key, $text, $ticks );
		if ( is_wp_error( $id ) ) {
			$id->add_data( array( 'status' => 'jlife_denied' === $id->get_error_code() ? 403 : 400 ) );
			return $id;
		}
		return new WP_REST_Response(
			array(
				'saved'    => true,
				'entry_id' => $id,
			),
			200
		);
	}
	// The entry guard is on (entry-lock.php): the #436 rule and the saved-version check ("base"), under the day's
	// lock. Refused: nothing is written. The response carries the new version for the page to adopt.
	$base  = isset( $request['base'] ) && is_string( $request['base'] ) ? $request['base'] : null;
	$saved = jlife_challenges_with_entry_guard(
		true,
		$user_id,
		$cid,
		$day_key,
		static function () use ( $user_id, $cid, $day_key, $text, $ticks, $base, $fresh ) {
			$allowed = jlife_challenges_web_write_allowed( true, $user_id, $cid, $day_key, $base, $fresh );
			if ( true !== $allowed ) {
				return $allowed;
			}
			$id = jlife_challenges_save_draft( $user_id, $cid, $day_key, $text, $ticks );
			if ( is_wp_error( $id ) ) {
				return $id;
			}
			return array(
				'id'      => $id,
				'version' => jlife_challenges_entry_version( jlife_challenges_find_entry( $user_id, $cid, $day_key ) ),
			);
		}
	);
	if ( is_wp_error( $saved ) ) {
		$code = $saved->get_error_code();
		$saved->add_data( array( 'status' => 'jlife_denied' === $code ? 403 : ( in_array( $code, array( 'jlife_device_copy_stale', 'jlife_entry_changed', 'jlife_entry_busy' ), true ) ? 409 : 400 ) ) );
		return $saved;
	}
	return new WP_REST_Response(
		array(
			'saved'    => true,
			'entry_id' => $saved['id'],
			'version'  => $saved['version'],
		),
		200
	);
}
