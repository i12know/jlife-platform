<?php
/**
 * Pastoral content responsibility and the optional contributor email (#461).
 *
 * Three different things, never mixed: the WordPress account that imported the
 * file (post_author, unchanged), the pastor responsible for the content (this
 * site's current Pastor on Record, looked up each time and stored nowhere per
 * devotional) and an optional contributor.
 *
 * The contributor email is private, per-devotional metadata of this site:
 * `_jlife_dev_contributor_email`, and `_jlife_dev_contributor_confirmed`
 * { who, when, fingerprint } once an administrator has confirmed the address,
 * the contributor's consent and their eligibility. The fingerprint covers the
 * address and this site's address, so a changed address or a copied database is
 * unconfirmed. Neither key is registered for REST. Nothing here sends anything;
 * the one use of a confirmed address is the optional notice of
 * questions-contributor.php (#462).
 *
 * The audit log records who changed or confirmed it, never the address.
 *
 * @package jlife-challenges
 */

defined( 'ABSPATH' ) || exit;

add_action( 'add_meta_boxes_' . JLIFE_DEVOTIONAL_CPT, 'jlife_challenges_devotional_add_contributor_box' );
add_action( 'save_post_' . JLIFE_DEVOTIONAL_CPT, 'jlife_challenges_devotional_save_contributor_box', 10, 2 );

/**
 * What a confirmation is a confirmation of: this address on this site.
 *
 * @param string $email Contributor address.
 * @return string
 */
function jlife_challenges_devotional_contributor_fingerprint( $email ) {
	return hash( 'sha256', (string) $email . "\n" . jlife_questions_site_key() );
}

/**
 * A devotional's contributor address and whether it is confirmed. The one reader:
 * anything that ever uses the address must require `confirmed`.
 *
 * @param int $post_id Devotional post.
 * @return array{email:string,confirmed:bool,confirmed_by:int,confirmed_at:string}
 */
function jlife_challenges_devotional_contributor( $post_id ) {
	$email     = (string) get_post_meta( (int) $post_id, '_jlife_dev_contributor_email', true );
	$record    = get_post_meta( (int) $post_id, '_jlife_dev_contributor_confirmed', true );
	$confirmed = '' !== $email && is_array( $record ) && jlife_challenges_devotional_contributor_fingerprint( $email ) === ( $record['fingerprint'] ?? '' );
	return array(
		'email'        => $email,
		'confirmed'    => $confirmed,
		'confirmed_by' => $confirmed ? (int) ( $record['who'] ?? 0 ) : 0,
		'confirmed_at' => $confirmed ? (string) ( $record['when'] ?? '' ) : '',
	);
}

/**
 * An opaque hash of the saved contributor state: the address and the confirmation
 * record. A preview and the edit box keep the one they showed, so that a later
 * write can tell the address or its confirmation has changed since.
 *
 * @param int $post_id Devotional post, or 0 for none yet.
 * @return string
 */
function jlife_challenges_devotional_contributor_state( $post_id ) {
	$saved = array( '', '' );
	if ( (int) $post_id > 0 ) {
		$saved = array(
			get_post_meta( (int) $post_id, '_jlife_dev_contributor_email', true ),
			get_post_meta( (int) $post_id, '_jlife_dev_contributor_confirmed', true ),
		);
	}
	return hash( 'sha256', (string) wp_json_encode( $saved ) );
}

/**
 * The saved state as the database has it now, not as this request remembers it.
 *
 * @param int $post_id Devotional post.
 * @return array{email:string,state:string}
 */
function jlife_challenges_devotional_contributor_now( $post_id ) {
	wp_cache_delete( (int) $post_id, 'post_meta' );
	return array(
		'email' => jlife_challenges_devotional_contributor( $post_id )['email'],
		'state' => jlife_challenges_devotional_contributor_state( $post_id ),
	);
}

/**
 * Write the address an imported item gives, unless the saved state is no longer
 * the one its preview showed. Checked just before the write; not a lock. An item
 * with no stored state only ever saves a first address.
 *
 * @param int   $actor   Administrator.
 * @param int   $post_id Devotional post.
 * @param array $item    Item whose preview said `new` or `replace`.
 * @return bool False when the saved one was kept because it had changed.
 */
function jlife_challenges_devotional_import_contributor( $actor, $post_id, $item ) {
	$now = jlife_challenges_devotional_contributor_now( $post_id );
	if ( $now['email'] === $item['contributor_email'] ) {
		return true;
	}
	$shown = $item['contributor_state'] ?? null;
	if ( is_string( $shown ) ? ! hash_equals( $now['state'], $shown ) : '' !== $now['email'] ) {
		return false;
	}
	jlife_challenges_devotional_set_contributor( $actor, $post_id, $item['contributor_email'] );
	return true;
}

/**
 * Store, replace or (with '') remove a devotional's contributor address. A change
 * always drops the confirmation; the same address changes nothing. Only the meta
 * is written, never the post.
 *
 * @param int    $actor   Administrator.
 * @param int    $post_id Devotional post.
 * @param string $email   A valid address, or ''.
 * @return bool Whether something changed.
 */
function jlife_challenges_devotional_set_contributor( $actor, $post_id, $email ) {
	$post_id = (int) $post_id;
	$email   = (string) $email;
	if ( ! jlife_challenges_is_organizer( $actor ) || JLIFE_DEVOTIONAL_CPT !== get_post_type( $post_id )
		|| ( '' !== $email && ! jlife_challenges_devotional_is_address( $email ) ) ) {
		return false;
	}
	$current = jlife_challenges_devotional_contributor( $post_id )['email'];
	if ( $current === $email ) {
		return false;
	}
	delete_post_meta( $post_id, '_jlife_dev_contributor_confirmed' );
	if ( '' === $email ) {
		delete_post_meta( $post_id, '_jlife_dev_contributor_email' );
		$change = 'removed';
	} else {
		update_post_meta( $post_id, '_jlife_dev_contributor_email', wp_slash( $email ) );
		$change = '' === $current ? 'set' : 'replaced';
	}
	jlife_challenges_audit( $actor, 'devotional_contributor', 'devotional', $post_id, 0, array( 'change' => $change ) );
	return true;
}

/**
 * Record that an administrator confirms the stored address.
 *
 * @param int $actor   Administrator.
 * @param int $post_id Devotional post.
 * @return bool Whether a confirmation was recorded.
 */
function jlife_challenges_devotional_confirm_contributor( $actor, $post_id ) {
	$post_id = (int) $post_id;
	$now     = jlife_challenges_devotional_contributor( $post_id );
	if ( ! jlife_challenges_is_organizer( $actor ) || JLIFE_DEVOTIONAL_CPT !== get_post_type( $post_id ) || '' === $now['email'] || $now['confirmed'] ) {
		return false;
	}
	update_post_meta(
		$post_id,
		'_jlife_dev_contributor_confirmed',
		array(
			'who'         => (int) $actor,
			'when'        => current_time( 'mysql', true ),
			'fingerprint' => jlife_challenges_devotional_contributor_fingerprint( $now['email'] ),
		)
	);
	jlife_challenges_audit( $actor, 'devotional_contributor', 'devotional', $post_id, 0, array( 'change' => 'confirmed' ) );
	return true;
}

/**
 * What an import of one item would do to the contributor address: '' (nothing to
 * say), new, replace, same, or kept (the file gives none, the stored one stays).
 *
 * @param array $item    Readable item.
 * @param int   $post_id Existing devotional, or 0.
 * @return array{change:string,confirmed:bool,state:string} `confirmed` is about the stored address; `state` is what was looked at.
 */
function jlife_challenges_devotional_contributor_change( $item, $post_id ) {
	$file = (string) ( $item['contributor_email'] ?? '' );
	$now  = $post_id > 0 ? jlife_challenges_devotional_contributor( $post_id ) : array(
		'email'     => '',
		'confirmed' => false,
	);
	if ( '' === $file ) {
		$change = '' === $now['email'] ? '' : 'kept';
	} elseif ( '' === $now['email'] ) {
		$change = 'new';
	} else {
		$change = $now['email'] === $file ? 'same' : 'replace';
	}
	return array(
		'change'    => $change,
		'confirmed' => $now['confirmed'],
		'state'     => jlife_challenges_devotional_contributor_state( $post_id ),
	);
}

/**
 * The notes about the contributor beside a file. The preview shows the address to
 * the administrator; the result table never does.
 *
 * @param array  $item   Preview or result item.
 * @param string $column 'state' (preview) or 'result'.
 * @return string[] Plain text.
 */
function jlife_challenges_devotional_contributor_notes( array $item, $column ) {
	$change = (string) ( $item['contributor']['change'] ?? '' );
	if ( '' === $change ) {
		return array();
	}
	$confirmed = ! empty( $item['contributor']['confirmed'] );
	$writes    = in_array( $change, array( 'new', 'replace' ), true );
	if ( 'result' === $column ) {
		if ( 'stale' === $change ) {
			return array( __( 'The saved contributor email or its confirmation changed after the preview, so it was left as it is. Preview the file again.', 'jlife-challenges' ) );
		}
		if ( ! $writes ) {
			return array();
		}
		return array(
			'new' === $change
				? __( 'Contributor email saved, not confirmed.', 'jlife-challenges' )
				: __( 'Contributor email replaced. The new one is not confirmed.', 'jlife-challenges' ),
		);
	}
	$email = (string) ( $item['contributor_email'] ?? '' );
	if ( 'kept' === $change ) {
		$note = $confirmed
			? __( 'The saved contributor email stays (confirmed).', 'jlife-challenges' )
			: __( 'The saved contributor email stays (not confirmed).', 'jlife-challenges' );
	} elseif ( 'new' === $change ) {
		/* translators: %s: email address. */
		$note = sprintf( __( 'Contributor email: %s. It will be saved as not confirmed.', 'jlife-challenges' ), $email );
	} elseif ( 'same' === $change ) {
		/* translators: %s: email address. */
		$note = sprintf( __( 'Contributor email: %s. Same as the saved one; nothing changes.', 'jlife-challenges' ), $email );
	} elseif ( $confirmed ) {
		/* translators: %s: email address. */
		$note = sprintf( __( 'Contributor email: %s. It replaces the current one, which was confirmed. The new one will not be confirmed.', 'jlife-challenges' ), $email );
	} else {
		/* translators: %s: email address. */
		$note = sprintf( __( 'Contributor email: %s. It replaces the current one, which was not confirmed.', 'jlife-challenges' ), $email );
	}
	$notes = array( $note );
	if ( $writes && 'unchanged' === $item['state'] ) {
		$notes[] = __( 'Only the contributor email will be saved; the devotional itself is not changed.', 'jlife-challenges' );
	}
	if ( $writes && 'skipped_edited' === $item['state'] ) {
		$notes[] = __( 'This applies only if you tick Overwrite my edits.', 'jlife-challenges' );
	}
	return $notes;
}

/**
 * Who is responsible for content: the current Pastor on Record, by name and
 * ministry only. Responsibility, not a claim that anything was reviewed.
 *
 * @return string Escaped HTML.
 */
function jlife_challenges_devotional_responsibility_html() {
	$pastor = jlife_questions_pastor();
	if ( $pastor ) {
		/* translators: 1: pastor's name, 2: ministry or church. */
		return '<p class="jl-dev-responsible">' . esc_html( sprintf( __( 'Responsible for content: %1$s, %2$s', 'jlife-challenges' ), $pastor['name'], $pastor['ministry'] ) ) . '</p>';
	}
	return '<p class="jl-dev-responsible">' . esc_html__( 'No Pastor on Record is saved for this site, so nobody is named as responsible for content.', 'jlife-challenges' )
		. ' <a href="' . esc_url( jlife_questions_admin_url() ) . '">' . esc_html__( 'Add the Pastor on Record', 'jlife-challenges' ) . '</a></p>';
}

/**
 * The sentence beside the Mark Ready controls.
 *
 * @return string
 */
function jlife_challenges_devotionals_ready_sentence() {
	return jlife_questions_pastor()
		? __( 'Marking Ready confirms that the pastor responsible for this site\'s content has authorized it.', 'jlife-challenges' )
		: __( 'No Pastor on Record is saved, so marking Ready will not record any pastoral authorization.', 'jlife-challenges' );
}

/**
 * The hidden field that says the confirming sentence was on the screen. Empty
 * without a Pastor on Record, because the sentence then says the opposite.
 *
 * @return string HTML.
 */
function jlife_challenges_devotionals_affirm_marker() {
	return jlife_questions_pastor() ? '<input type="hidden" name="jl_dev_affirm_shown" value="1">' : '';
}

/**
 * A user's name for the edit box.
 *
 * @param int $user_id User.
 * @return string
 */
function jlife_challenges_devotional_person( $user_id ) {
	$user = get_userdata( (int) $user_id );
	return $user ? (string) $user->display_name : __( 'an unknown user', 'jlife-challenges' );
}

/**
 * A stored UTC time in the site's date and time format.
 *
 * @param string $gmt MySQL time, UTC.
 * @return string
 */
function jlife_challenges_devotional_when( $gmt ) {
	return (string) get_date_from_gmt( $gmt, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
}

/**
 * The last Ready or Draft change made with the Devotionals screen, in words. It
 * says what happened then, not that the current text is approved.
 *
 * @param int $post_id Devotional post.
 * @return string Plain text.
 */
function jlife_challenges_devotional_last_ready_text( $post_id ) {
	global $wpdb;
	$table = jlife_challenges_table( 'audit_log' );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- site-local custom table.
	$row    = $wpdb->get_row( $wpdb->prepare( "SELECT actor_user_id, detail, created FROM {$table} WHERE action = 'devotional_status' AND object_type = 'devotional' AND object_id = %d ORDER BY id DESC LIMIT 1", $post_id ), ARRAY_A );
	$detail = $row ? json_decode( (string) $row['detail'], true ) : null;
	if ( ! is_array( $detail ) ) {
		return __( 'No pastoral authorization is recorded for this devotional.', 'jlife-challenges' );
	}
	if ( empty( $detail['ready'] ) ) {
		/* translators: 1: user name, 2: date and time. */
		$text = __( 'Put back to Draft by %1$s on %2$s. No pastoral authorization is recorded since then.', 'jlife-challenges' );
	} elseif ( ! empty( $detail['pastor_authorized'] ) ) {
		/* translators: 1: user name, 2: date and time. */
		$text = __( 'Marked Ready by %1$s on %2$s, confirming pastoral authorization.', 'jlife-challenges' );
	} else {
		/* translators: 1: user name, 2: date and time. */
		$text = __( 'Marked Ready by %1$s on %2$s. No pastoral authorization was recorded.', 'jlife-challenges' );
	}
	return sprintf( $text, jlife_challenges_devotional_person( (int) $row['actor_user_id'] ), jlife_challenges_devotional_when( (string) $row['created'] ) );
}

/**
 * The edit screen's box (a plain meta box, like the SOAP practice one).
 */
function jlife_challenges_devotional_add_contributor_box() {
	add_meta_box( 'jlife-devotional-contributor', __( 'Responsibility and contributor', 'jlife-challenges' ), 'jlife_challenges_devotional_contributor_meta_box', JLIFE_DEVOTIONAL_CPT, 'side', 'default' );
}

/**
 * The meta box's body. The hidden field holds the address as shown here: the
 * block editor does not reload the box after a save, so it can post old values.
 *
 * @param WP_Post $post The devotional.
 */
function jlife_challenges_devotional_contributor_meta_box( $post ) {
	$id  = (int) $post->ID;
	$now = jlife_challenges_devotional_contributor( $id );
	$bad = 'jlife_dev_contrib_bad_' . get_current_user_id() . '_' . $id;

	wp_nonce_field( 'jlife_devotional_contributor_' . $id, '_jlife_devotional_contributor' );
	echo jlife_challenges_devotional_responsibility_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped there.
	echo '<p>' . esc_html( jlife_challenges_devotional_last_ready_text( $id ) ) . '</p>'
		. '<p class="description">' . esc_html__( 'This is what happened then, not an approval of the current text, which may have changed since. The editor\'s Publish button records nothing.', 'jlife-challenges' ) . '</p>';

	echo '<p><label for="jl-contributor-email">' . esc_html__( 'Contributor email (optional, private)', 'jlife-challenges' ) . '</label><br>'
		. '<input type="email" class="widefat" id="jl-contributor-email" name="jl_contributor_email" autocomplete="off" value="' . esc_attr( $now['email'] ) . '">'
		. '<input type="hidden" name="jl_contributor_email_shown" value="' . esc_attr( $now['email'] ) . '">'
		. '<input type="hidden" name="jl_contributor_state_shown" value="' . esc_attr( jlife_challenges_devotional_contributor_state( $id ) ) . '"></p>';
	$problem = get_transient( $bad );
	if ( $problem ) {
		delete_transient( $bad );
		echo '<p role="alert"><strong>' . esc_html(
			'stale' === $problem
				? __( 'The contributor email or its confirmation changed after this page was loaded, so nothing was changed. Check the address shown here and enter your change again.', 'jlife-challenges' )
				: __( 'The last address entered was not valid, so nothing was changed.', 'jlife-challenges' )
		) . '</strong></p>';
	}
	if ( $now['confirmed'] ) {
		/* translators: 1: user name, 2: date and time. */
		echo '<p>' . esc_html( sprintf( __( 'Confirmed by %1$s on %2$s.', 'jlife-challenges' ), jlife_challenges_devotional_person( $now['confirmed_by'] ), jlife_challenges_devotional_when( $now['confirmed_at'] ) ) ) . '</p>';
	} elseif ( '' !== $now['email'] ) {
		echo '<p>' . esc_html__( 'Not confirmed.', 'jlife-challenges' ) . '</p>'
			. '<p><label><input type="checkbox" name="jl_contributor_confirm" value="1"> '
			. esc_html__( 'I confirm that this address is correct, that the contributor agreed to receive a short notice when a question comes in about this devotional, and that this ministry approves them for that.', 'jlife-challenges' ) . '</label></p>';
	}
	echo '<p class="description">' . esc_html__( 'While Ask the Pastors is open, a confirmed contributor may be sent a short notice that a question came in about this devotional, never the question or who asked. After saving a change, reload this page before changing or confirming it: to confirm, tick the box and save. Leave the address empty and save to remove it.', 'jlife-challenges' ) . '</p>';
}

/**
 * Save the box. The address changes only when it differs from the one the box
 * showed, and only if the saved address and confirmation are still what the box
 * showed; it is confirmed only when the box is ticked and the posted, shown and
 * stored addresses are the same, so a lingering tick never confirms a new one.
 * A refused change or tick is reported when the box is next loaded.
 *
 * @param int     $post_id Post ID.
 * @param WP_Post $post    The post.
 */
function jlife_challenges_devotional_save_contributor_box( $post_id, $post ) {
	if ( JLIFE_DEVOTIONAL_CPT !== $post->post_type || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) ) {
		return;
	}
	if ( ! isset( $_POST['_jlife_devotional_contributor'], $_POST['jl_contributor_email'], $_POST['jl_contributor_email_shown'] )
		|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_jlife_devotional_contributor'] ) ), 'jlife_devotional_contributor_' . (int) $post_id )
		|| ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}
	// Not sanitized first: stripping "<a@b>" to nothing would read as a removal. Only a valid address or '' is ever stored.
	$posted = trim( (string) wp_unslash( $_POST['jl_contributor_email'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	$shown  = trim( (string) wp_unslash( $_POST['jl_contributor_email_shown'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	$state  = isset( $_POST['jl_contributor_state_shown'] ) ? sanitize_text_field( wp_unslash( $_POST['jl_contributor_state_shown'] ) ) : '';
	$actor  = get_current_user_id();
	$now    = jlife_challenges_devotional_contributor_now( $post_id );
	$notice = 'jlife_dev_contrib_bad_' . $actor . '_' . (int) $post_id;
	if ( $posted !== $shown ) {
		// Already saved: the block editor posts the old values again after a save.
		if ( $posted === $now['email'] ) {
			return;
		}
		if ( '' !== $posted && ! jlife_challenges_devotional_is_address( $posted ) ) {
			set_transient( $notice, 'invalid', 5 * MINUTE_IN_SECONDS );
		} elseif ( ! hash_equals( $now['state'], $state ) ) {
			set_transient( $notice, 'stale', 5 * MINUTE_IN_SECONDS );
		} else {
			jlife_challenges_devotional_set_contributor( $actor, $post_id, $posted );
		}
		return;
	}
	if ( empty( $_POST['jl_contributor_confirm'] ) ) {
		return;
	}
	// The state itself may differ after this person's own confirmation, so only its form is checked here.
	if ( $posted === $now['email'] && preg_match( '/^[a-f0-9]{64}$/', $state ) ) {
		jlife_challenges_devotional_confirm_contributor( $actor, $post_id );
	} else {
		set_transient( $notice, 'stale', 5 * MINUTE_IN_SECONDS );
	}
}
