<?php
/**
 * Ask the Pastors (#249, docs/challenges-engine-design.md §4k): a participant's
 * private Bible question, kept apart from everything else. The rules this file
 * keeps:
 *
 * - Separate storage. One table, no link to SOAP entries, shares, comments or
 *   scores. A question earns no point and makes no share.
 * - One gate. jlife_questions_can_review() is the only reader check: site
 *   administrators (manage_options) today, widened later through its filter.
 *   Every list, detail, write and export goes through it.
 * - Private, not anonymous. Reviewers see who asked; the export never does.
 * - Nothing about a question (text, passage, name) is written to a log or the
 *   audit log. Audit rows hold ids and statuses only.
 * - One notice per new question (#460, amended by the owner Dec 30, 2026): the
 *   Pastor on Record gets the question, its passage and reading-day context and a
 *   link to the queue, for oversight and triage. Nothing else about the asker is
 *   added, and no other email holds any of it. The question is stored first, and
 *   no mail result changes what the participant sees. No retry, cron or queue.
 * - A ticked choice on /ask/ may also send the day's confirmed contributor a
 *   separate notice with nothing about the question or the asker (#462,
 *   questions-contributor.php).
 * - No retention job. A question stays until an administrator deletes it (an
 *   archived one) or the account is deleted.
 * - Off by default: an administrator switches it on from the Bible Questions
 *   screen.
 * - A Pastor on Record (#459) is required: intake is open only when the switch
 *   is on and this site has a complete record, jlife_questions_open(). The
 *   record is site-local, is read by the admin screen and the new-question
 *   notice (which sends to its address) and the contributor check (which only
 *   compares addresses), and its values are never written to a
 *   log, the audit log, an export, a mail subject or body, or a participant page.
 *
 * @package jlife-challenges
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- custom table is this plugin's data layer; every query goes through the gate; WordPress has no API for it.

const JLIFE_QUESTIONS_STATUSES     = array( 'new', 'selected', 'addressed', 'archived' );
const JLIFE_QUESTIONS_MIN_CHARS    = 10;
const JLIFE_QUESTIONS_MAX_CHARS    = 1000;
const JLIFE_QUESTIONS_REF_MAX      = 100;
const JLIFE_QUESTIONS_NOTE_MAX     = 2000;
const JLIFE_QUESTIONS_PER_DAY      = 3;
const JLIFE_QUESTIONS_PER_CAMPAIGN = 15;
const JLIFE_QUESTIONS_LIST_LIMIT   = 500;
const JLIFE_QUESTIONS_OPTION       = 'jlife_questions_enabled';
const JLIFE_QUESTIONS_PASTOR       = 'jlife_questions_pastor';
const JLIFE_QUESTIONS_PASTOR_MAX   = 150;

/**
 * Is the feature switched on? Default off.
 *
 * @return bool
 */
function jlife_questions_enabled() {
	return '1' === (string) get_option( JLIFE_QUESTIONS_OPTION, '0' );
}

/**
 * A complete Pastor on Record from raw values: name and ministry or church
 * (non-blank, plain text) and a valid email address, each at most 150 characters.
 *
 * @param mixed $record Values keyed name, email, ministry.
 * @return array{name:string,email:string,ministry:string}|null Null when any is missing or invalid.
 */
function jlife_questions_pastor_clean( $record ) {
	$out = array();
	foreach ( array( 'name', 'email', 'ministry' ) as $key ) {
		$value = is_array( $record ) && is_string( $record[ $key ] ?? null ) ? trim( $record[ $key ] ) : '';
		$value = 'email' === $key ? $value : trim( sanitize_text_field( $value ) );
		if ( '' === $value || jlife_questions_length( $value ) > JLIFE_QUESTIONS_PASTOR_MAX ) {
			return null;
		}
		$out[ $key ] = $value;
	}
	return is_email( $out['email'] ) && sanitize_email( $out['email'] ) === $out['email'] ? $out : null;
}

/**
 * Which site a record belongs to: a hash of this site's address without the
 * scheme. A database restored or copied to another address does not carry the
 * designation with it, and the installer's URL search-replace cannot rewrite a
 * hash.
 *
 * @return string
 */
function jlife_questions_site_key() {
	return hash( 'sha256', strtolower( untrailingslashit( (string) preg_replace( '#^https?://#i', '', (string) get_option( 'home' ) ) ) ) );
}

/**
 * This site's Pastor on Record. Holds contact details: for the admin screen, the
 * readiness check and the new-question notice's recipient only.
 *
 * Reading never writes. A record counts only when it was stored for this site's
 * address: one with no site key, or another address's, is ignored as it is.
 *
 * @return array{name:string,email:string,ministry:string}|array{} Empty when none is complete for this site.
 */
function jlife_questions_pastor() {
	$stored = get_option( JLIFE_QUESTIONS_PASTOR );
	$record = jlife_questions_pastor_clean( $stored );
	if ( null === $record ) {
		return array();
	}
	return jlife_questions_site_key() === ( $stored['site'] ?? '' ) ? $record : array();
}

/**
 * Is intake open to readers? The switch is on and there is a Pastor on Record.
 * Every reader-side path asks this.
 *
 * @return bool
 */
function jlife_questions_open() {
	return jlife_questions_enabled() && array() !== jlife_questions_pastor();
}

/**
 * An option's value as the database holds it now, not as a cache remembers it.
 * The option's caches are dropped too, so later reads agree with the database.
 *
 * @param string $option Option name.
 * @return string|null|false The stored value, null when there is no row, false when the read failed.
 */
function jlife_questions_stored_option( $option ) {
	global $wpdb;
	jlife_questions_forget_option( $option );
	// The alias tells this read apart from get_option()'s.
	$ok = $wpdb->query( $wpdb->prepare( "SELECT option_value AS jl_stored FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $option ) );
	if ( false === $ok ) {
		return false;
	}
	return $wpdb->last_result ? (string) $wpdb->last_result[0]->jl_stored : null;
}

/**
 * Drop every cached answer about an option, "it does not exist" included.
 *
 * @param string $option Option name.
 */
function jlife_questions_forget_option( $option ) {
	foreach ( array( $option, 'alloptions', 'notoptions' ) as $key ) {
		wp_cache_delete( $key, 'options' );
	}
}

/**
 * The one reviewer check. Site administrators only (network super admins count).
 *
 * @param int $user_id User ID.
 * @return bool
 */
function jlife_questions_can_review( $user_id ) {
	$user_id = (int) $user_id;
	$allowed = $user_id > 0 && user_can( $user_id, 'manage_options' );
	/**
	 * Filters who may read and manage Bible questions. Add a reviewer here later
	 * without touching any call site. A reviewer is a staff account, never a
	 * participant account.
	 *
	 * @param bool $allowed Default: manage_options.
	 * @param int  $user_id User ID.
	 */
	return (bool) apply_filters( 'jlife_questions_can_review', $allowed, $user_id );
}

/**
 * Plain text from a form field: no tags, trimmed, line breaks kept.
 *
 * @param mixed $text Raw text.
 * @return string
 */
function jlife_questions_clean( $text ) {
	$text = wp_strip_all_tags( (string) $text );
	$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
	return trim( (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text ) );
}

/**
 * Number of characters (not bytes).
 *
 * @param string $text Text.
 * @return int
 */
function jlife_questions_length( $text ) {
	return function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
}

/**
 * Store a participant's question.
 *
 * Needs intake open (switch and Pastor on Record), an active enrollment, a campaign that takes writes and
 * (when a day is given) a day that has opened. A repeat of the same text for the
 * same day within 24 hours returns the first row's ID instead of a second row.
 *
 * @param int    $user_id   Asker.
 * @param string $day_key   Reading day (d###), or '' for a question about no particular day (the /ask/ screen passes the day it was opened for, which defaults to today).
 * @param string $reference Scripture passage the asker typed or accepted.
 * @param string $body      The question.
 * @param array  $contributor What the ticked contributor box showed (jlife_questions_contributor_choice()), or null: pastor only.
 * @return int|WP_Error New or existing question ID.
 */
function jlife_questions_submit( $user_id, $day_key, $reference, $body, $contributor = null ) {
	global $wpdb;
	$user_id = (int) $user_id;
	if ( ! jlife_questions_open() ) {
		return new WP_Error( 'jlife_questions_off', __( 'Questions are not open right now.', 'jlife-challenges' ) );
	}
	$pc = $user_id > 0 ? jlife_challenges_participant_campaign( $user_id ) : null;
	if ( ! $pc ) {
		return jlife_challenges_denied();
	}
	$campaign = $pc['campaign'];
	if ( ! jlife_challenges_campaign_accepts_writes( $campaign ) ) {
		return jlife_challenges_campaign_closed_error();
	}
	$day_key = sanitize_key( (string) $day_key );
	if ( '' !== $day_key ) {
		$index = jlife_challenges_day_index( $campaign, $day_key );
		if ( $index < 1 || ! jlife_challenges_day_is_open( $campaign, $index ) ) {
			return jlife_challenges_denied();
		}
	}
	$reference = jlife_questions_clean( $reference );
	$body      = jlife_questions_clean( $body );
	$length    = jlife_questions_length( $body );
	if ( $length < JLIFE_QUESTIONS_MIN_CHARS ) {
		return new WP_Error( 'jlife_question_short', __( 'Please write a question of 10 to 1,000 characters.', 'jlife-challenges' ) );
	}
	if ( $length > JLIFE_QUESTIONS_MAX_CHARS ) {
		return new WP_Error( 'jlife_question_long', __( 'Please write a question of 10 to 1,000 characters.', 'jlife-challenges' ) );
	}
	if ( jlife_questions_length( $reference ) > JLIFE_QUESTIONS_REF_MAX ) {
		return new WP_Error( 'jlife_question_long', __( 'The passage is too long. Please shorten it.', 'jlife-challenges' ) );
	}

	$table       = jlife_challenges_table( 'bible_questions' );
	$campaign_id = (int) $campaign['id'];
	$now         = jlife_challenges_now();
	$cutoff      = $now->modify( '-24 hours' )->format( 'Y-m-d H:i:s' );
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
	$same = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE user_id = %d AND campaign_id = %d AND day_key = %s AND body = %s AND created > %s ORDER BY id LIMIT 1", $user_id, $campaign_id, $day_key, $body, $cutoff ) );
	if ( $same ) {
		return (int) $same;
	}
	$today = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE user_id = %d AND campaign_id = %d AND created > %s", $user_id, $campaign_id, $cutoff ) );
	if ( $today >= JLIFE_QUESTIONS_PER_DAY ) {
		return new WP_Error( 'jlife_question_rate_day', __( 'You have asked several questions today; please try again tomorrow.', 'jlife-challenges' ) );
	}
	$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE user_id = %d AND campaign_id = %d", $user_id, $campaign_id ) );
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	if ( $total >= JLIFE_QUESTIONS_PER_CAMPAIGN ) {
		return new WP_Error( 'jlife_question_rate_campaign', __( 'You have reached the limit of questions for this reading period.', 'jlife-challenges' ) );
	}
	$created = $now->format( 'Y-m-d H:i:s' );
	$ok      = $wpdb->insert(
		$table,
		array(
			'user_id'        => $user_id,
			'campaign_id'    => $campaign_id,
			'day_key'        => $day_key,
			'reference'      => $reference,
			'body'           => $body,
			'minor'          => 'minor' === ( $pc['enrollment']['age_band'] ?? '' ) ? 1 : 0,
			'status'         => 'new',
			'pastor_note'    => '',
			'created'        => $created,
			'status_changed' => $created,
			'status_by'      => 0,
		),
		array( '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%d' )
	);
	if ( ! $ok ) {
		return new WP_Error( 'jlife_question_failed', __( 'Sorry, that did not go through. Please try again.', 'jlife-challenges' ) );
	}
	$id = (int) $wpdb->insert_id;
	jlife_challenges_audit( $user_id, 'question_submitted', 'question', $id, $campaign_id, array() ); // Ids only: never the text, the passage or the name.
	$pastor_to = jlife_questions_notify( $id, $campaign_id, $day_key, $reference, $body ); // Only here: a stored new row. A repeat or a refusal returned above.
	if ( is_array( $contributor ) ) {
		jlife_questions_notify_contributor( $id, $user_id, $campaign_id, $day_key, $contributor, $pastor_to ); // After the pastor's notice is completely done (#462).
	}
	return $id;
}

/**
 * The language of the site itself, never the asker's: the WPLANG setting (the
 * network's when a site has none of its own). get_locale() can answer for the
 * request instead.
 *
 * @return string Locale.
 */
function jlife_questions_site_locale() {
	$locale = get_option( 'WPLANG' );
	if ( false === $locale && is_multisite() ) {
		$locale = get_site_option( 'WPLANG' );
	}
	return is_string( $locale ) && '' !== $locale ? $locale : 'en_US';
}

/**
 * Text from the site's own content as one line of plain text.
 *
 * @param string $text Text, possibly with entities.
 * @return string
 */
function jlife_questions_notice_line( $text ) {
	$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	return trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', $text ) );
}

/**
 * The reading day a question was asked about, from the data the site already
 * has: day number, the published devotional's title (the given language, else
 * the other one) and the public address of that day's reading page. A general
 * question has none; an unopened day is not named; a Draft devotional gives no
 * title or address. Never fails: what could not be looked up is left empty.
 *
 * @param int    $campaign_id Campaign ID.
 * @param string $day_key     Day key (d001), or ''.
 * @param string $lang        en or vi.
 * @return array{day:int,title:string,url:string}
 */
function jlife_questions_notice_context( $campaign_id, $day_key, $lang ) {
	$context = array(
		'day'   => 0,
		'title' => '',
		'url'   => '',
	);
	if ( '' === $day_key ) {
		return $context;
	}
	try {
		$campaign = jlife_challenges_get_campaign( $campaign_id );
		$index    = $campaign ? jlife_challenges_day_index( $campaign, $day_key ) : 0;
		if ( $index < 1 || ! jlife_challenges_day_is_open( $campaign, $index ) ) {
			return $context;
		}
		$context['day'] = $index;
		$post           = jlife_challenges_devotional_for_day( $campaign, $day_key, $lang )
			?? jlife_challenges_devotional_for_day( $campaign, $day_key, 'vi' === $lang ? 'en' : 'vi' );
		if ( ! $post ) {
			return $context;
		}
		$context['title'] = jlife_questions_notice_line( $post->post_title );
		// The devotional is shown on the day's reading page; it has no page of its own.
		$page = jlife_studies_find_reading_day( (string) $campaign['plan_id'], $day_key );
		if ( $page && 'publish' === $page->post_status ) {
			$context['url'] = (string) get_permalink( $page );
		}
	} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement -- the notice goes without what could not be looked up.
	}
	return $context;
}

/**
 * Write a mail's words in a given language. The request may run in another, so
 * the plugin's strings are reloaded for that one while the callback runs, and put
 * back afterwards. Before WordPress 6.5 (no WP_Translation_Controller) they are
 * left as loaded.
 *
 * @param string   $locale Locale of the mail.
 * @param callable $write  Builds the mail.
 * @return mixed What the callback returned.
 */
function jlife_questions_in_locale( $locale, callable $write ) {
	$force      = static fn() => $locale;
	$controller = class_exists( 'WP_Translation_Controller' ) ? WP_Translation_Controller::get_instance() : null;
	$previous   = null;
	if ( $controller ) {
		$previous = $controller->get_locale();
		add_filter( 'determine_locale', $force, PHP_INT_MAX );
		unload_textdomain( 'jlife-challenges', true );
	}
	try {
		return $write();
	} finally {
		if ( $controller ) {
			remove_filter( 'determine_locale', $force, PHP_INT_MAX );
			unload_textdomain( 'jlife-challenges', true );
			$controller->set_locale( $previous ); // Loading a catalog moved it; other plugins' strings stay in the request's language.
		}
	}
}

/**
 * The new-question notice, in the site's language: the question, its passage and
 * reading day, and a link to the queue. It takes nothing about the asker or the
 * pastor. Plain text; the question is as stored.
 *
 * @param string $question    The stored question.
 * @param string $reference   The stored passage, or ''.
 * @param int    $campaign_id Campaign ID, for the reading day.
 * @param string $day_key     Day key, or '' for a general question.
 * @return array{subject:string,body:string}
 */
function jlife_questions_notice_message( $question, $reference = '', $campaign_id = 0, $day_key = '' ) {
	$locale = jlife_questions_site_locale();
	return jlife_questions_in_locale(
		$locale,
		static function () use ( $locale, $question, $reference, $campaign_id, $day_key ) {
			// The same site name sign-in emails use, as one line of plain text.
			$site      = jlife_questions_notice_line( (string) apply_filters( 'jlife_auth_email_site_name', get_bloginfo( 'name' ) ) );
			$language  = 0 === strpos( $locale, 'vi' ) ? 'vi' : 'en';
			$context   = jlife_questions_notice_context( (int) $campaign_id, (string) $day_key, $language );
			$reference = trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', (string) $reference ) );
			$details   = array();
			if ( $context['day'] ) {
				/* translators: %d: day number. */
				$details[] = sprintf( __( 'Reading day: Day %d', 'jlife-challenges' ), $context['day'] );
			}
			if ( '' !== $context['title'] ) {
				/* translators: %s: devotional title. */
				$details[] = sprintf( __( 'Devotional: %s', 'jlife-challenges' ), $context['title'] );
			}
			if ( '' !== $context['url'] ) {
				/* translators: %s: address of the day's devotional page. */
				$details[] = sprintf( __( 'Devotional page: %s', 'jlife-challenges' ), $context['url'] );
			}
			if ( '' !== $reference ) {
				/* translators: %s: Scripture reference. */
				$details[] = sprintf( __( 'Scripture: %s', 'jlife-challenges' ), $reference );
			}
			/* translators: %s: site name. */
			$lines = array( sprintf( __( 'A new Bible question on %s.', 'jlife-challenges' ), $site ), '' );
			if ( $details ) {
				$lines = array_merge( $lines, $details, array( '' ) );
			}
			array_push(
				$lines,
				__( 'Question:', 'jlife-challenges' ),
				(string) $question,
				'',
				__( 'Bible Questions queue (an administrator sign-in is needed):', 'jlife-challenges' ),
				jlife_questions_admin_url( array( 'status' => 'new' ) ),
				'',
				__( 'For pastoral oversight and triage; no individual reply is required. This is an automatic notice.', 'jlife-challenges' )
			);
			return array(
				/* translators: %s: site name. */
				'subject' => sprintf( __( '%s: a new Bible question is waiting', 'jlife-challenges' ), $site ),
				'body'    => implode( "\n", $lines ),
			);
		}
	);
}

/**
 * Send the Pastor on Record a new question: one wp_mail() call,
 * to that address only, with no headers (the sender is the site's transport's
 * business) and under the site's own mail rules. Records the outcome as ids and a
 * result only. "accepted" means wp_mail() accepted it for sending, not that it
 * arrived; "not_accepted" covers blocked, held and failed, which look alike.
 *
 * Never throws and never logs: an exception message can hold the address or the
 * question.
 *
 * @param int    $id          Question ID, already stored.
 * @param int    $campaign_id Campaign ID.
 * @param string $day_key     Stored day key, or ''.
 * @param string $reference   Stored passage, or ''.
 * @param string $body        Stored question.
 * @return string The address given to wp_mail(), or ''; for the contributor step only, never to be stored or shown.
 */
function jlife_questions_notify( $id, $campaign_id, $day_key, $reference, $body ) {
	$result = 'not_attempted';
	$to     = '';
	try {
		$pastor = jlife_questions_pastor(); // Read now: it may have changed since intake opened.
		if ( $pastor ) {
			$message = jlife_questions_notice_message( $body, $reference, (int) $campaign_id, $day_key );
			$result  = 'not_accepted';
			$to      = (string) $pastor['email'];
			if ( true === wp_mail( $to, $message['subject'], $message['body'] ) ) {
				$result = 'accepted';
			}
		}
	} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement -- the question is stored; the result below says what is known.
	}
	try {
		jlife_challenges_audit( 0, 'question_notice', 'question', (int) $id, (int) $campaign_id, array( 'result' => $result ) ); // Actor 0: the system, not the asker.
	} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement -- the screen then says that no notice is recorded.
	}
	return $to;
}

/**
 * What is recorded about the email notice of each listed question, for a reviewer.
 *
 * @param int    $actor  Viewer.
 * @param int[]  $ids    Question IDs.
 * @param string $action question_notice (the pastor's) or question_contributor_notice.
 * @return array<int,string>|WP_Error ID => accepted|not_accepted|not_attempted; a question without a record is absent. Denied unless the viewer is a reviewer.
 */
function jlife_questions_notices( $actor, array $ids, $action = 'question_notice' ) {
	if ( ! jlife_questions_can_review( $actor ) ) {
		return jlife_challenges_denied();
	}
	$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
	if ( ! $ids ) {
		return array();
	}
	global $wpdb;
	$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
	$rows  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT object_id, detail FROM ' . jlife_challenges_table( 'audit_log' ) . " WHERE object_type = 'question' AND object_id IN (" . $marks . ') AND action = %s ORDER BY id', array_merge( $ids, array( (string) $action ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the placeholders are built from a count; table name from $wpdb->prefix.
	$out   = array();
	foreach ( $rows as $row ) {
		$detail                         = json_decode( (string) $row['detail'], true );
		$out[ (int) $row['object_id'] ] = (string) ( $detail['result'] ?? '' );
	}
	return $out;
}

/**
 * Questions for a reviewer, newest first.
 *
 * @param int   $actor Viewer.
 * @param array $args  status, day_key, s (text in the question or the passage).
 * @return array[]|WP_Error Rows with display_name; denied unless the viewer is a reviewer.
 */
function jlife_questions_list( $actor, $args = array() ) {
	if ( ! jlife_questions_can_review( $actor ) ) {
		return jlife_challenges_denied();
	}
	global $wpdb;
	$table = jlife_challenges_table( 'bible_questions' );
	$where = array( '1=1' );
	$vals  = array();
	$args  = (array) $args;
	if ( ! empty( $args['status'] ) && in_array( (string) $args['status'], JLIFE_QUESTIONS_STATUSES, true ) ) {
		$where[] = 'q.status = %s';
		$vals[]  = (string) $args['status'];
	}
	if ( ! empty( $args['day_key'] ) ) {
		$where[] = 'q.day_key = %s';
		$vals[]  = sanitize_key( (string) $args['day_key'] );
	}
	if ( isset( $args['s'] ) && '' !== trim( (string) $args['s'] ) ) {
		$like    = '%' . $wpdb->esc_like( trim( (string) $args['s'] ) ) . '%';
		$where[] = '(q.body LIKE %s OR q.reference LIKE %s)';
		$vals[]  = $like;
		$vals[]  = $like;
	}
	$sql  = 'SELECT q.*, u.display_name FROM ' . $table . ' q LEFT JOIN ' . $wpdb->users . ' u ON u.ID = q.user_id WHERE ' . implode( ' AND ', $where ) . ' ORDER BY q.id DESC LIMIT ' . (int) JLIFE_QUESTIONS_LIST_LIMIT;
	$rows = $vals ? $wpdb->get_results( $wpdb->prepare( $sql, $vals ), ARRAY_A ) : $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names from $wpdb; values prepared.
	return (array) $rows;
}

/**
 * One question for a reviewer.
 *
 * @param int $actor Viewer.
 * @param int $id    Question ID.
 * @return array|WP_Error Row with display_name; denied the same way as "not found".
 */
function jlife_questions_get( $actor, $id ) {
	if ( ! jlife_questions_can_review( $actor ) || (int) $id < 1 ) {
		return jlife_challenges_denied();
	}
	global $wpdb;
	$table = jlife_challenges_table( 'bible_questions' );
	$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT q.*, u.display_name FROM ' . $table . ' q LEFT JOIN ' . $wpdb->users . ' u ON u.ID = q.user_id WHERE q.id = %d', (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names from $wpdb.
	return $row ? $row : jlife_challenges_denied();
}

/**
 * The nonce action of one admin operation on one question (0 = not about one).
 *
 * @param string $op Operation.
 * @param int    $id Question ID.
 * @return string
 */
function jlife_questions_nonce_action( $op, $id = 0 ) {
	return 'jlife_questions_' . sanitize_key( (string) $op ) . '_' . (int) $id;
}

/**
 * The plain-text export of chosen questions: passage and question only. No
 * name, id, date, status, age marker or pastor note.
 *
 * @param array[] $rows Question rows.
 * @return string
 */
function jlife_questions_export_text( array $rows ) {
	usort(
		$rows,
		static function ( $a, $b ) {
			return strcmp( (string) $a['reference'], (string) $b['reference'] ) ? strcmp( (string) $a['reference'], (string) $b['reference'] ) : (int) $a['id'] - (int) $b['id'];
		}
	);
	$out = '';
	$n   = 0;
	foreach ( $rows as $row ) {
		++$n;
		$ref  = '' !== (string) $row['reference'] ? '(' . $row['reference'] . ') ' : '';
		$out .= $n . '. ' . $ref . str_replace( "\n", "\n   ", (string) $row['body'] ) . "\n\n";
	}
	return rtrim( $out ) . "\n";
}

/**
 * Apply one admin write. Pure: nothing is printed or redirected.
 *
 * Checks in order: reviewer, POST, known operation, nonce for that operation and
 * question. Fields: op, nonce, id, status, note, ids (export), enabled, and for
 * the Pastor on Record: name, email, ministry.
 *
 * @param string $method 'GET' or 'POST' (only POST changes anything).
 * @param array  $fields Request fields.
 * @return array { code, id, text } where code is forbidden|bad_method|bad_op|bad_nonce|bad_status|bad_note|not_found|not_archived|no_selection|bad_value|pastor_invalid|pastor_required or saved|deleted|exported|enabled|disabled|pastor_saved|pastor_saved_off|pastor_not_saved|pastor_not_saved_off.
 */
function jlife_questions_apply( $method, array $fields ) {
	$actor  = get_current_user_id();
	$id     = (int) ( $fields['id'] ?? 0 );
	$result = static function ( $code, $text = '' ) use ( $id ) {
		return array(
			'code' => $code,
			'id'   => $id,
			'text' => $text,
		);
	};
	if ( ! jlife_questions_can_review( $actor ) ) {
		return $result( 'forbidden' );
	}
	if ( 'POST' !== strtoupper( (string) $method ) ) {
		return $result( 'bad_method' );
	}
	$op = (string) ( $fields['op'] ?? '' );
	if ( ! in_array( $op, array( 'status', 'note', 'delete', 'export', 'enable', 'pastor' ), true ) ) {
		return $result( 'bad_op' );
	}
	if ( ! wp_verify_nonce( (string) ( $fields['nonce'] ?? '' ), jlife_questions_nonce_action( $op, $id ) ) ) {
		return $result( 'bad_nonce' );
	}
	global $wpdb;
	$table = jlife_challenges_table( 'bible_questions' );

	if ( 'enable' === $op ) {
		$on = '1' === (string) ( $fields['enabled'] ?? '' );
		if ( $on && ! jlife_questions_pastor() ) {
			return $result( 'pastor_required' );
		}
		update_option( JLIFE_QUESTIONS_OPTION, $on ? '1' : '0', false );
		jlife_challenges_audit( $actor, 'questions_switch', 'questions', 0, 0, array( 'on' => $on ? 1 : 0 ) );
		return $result( $on ? 'enabled' : 'disabled' );
	}

	if ( 'pastor' === $op ) {
		$record = jlife_questions_pastor_clean( $fields );
		if ( null === $record ) {
			return $result( 'pastor_invalid' ); // Any earlier record is kept.
		}
		// A switch left on without a record for this site (a restore, a copy, a new address) does not open intake by saving: it goes off first.
		// Both writes are read back from the database; anything unconfirmed fails closed.
		$switch_off = false;
		jlife_questions_forget_option( JLIFE_QUESTIONS_PASTOR );
		if ( ! jlife_questions_pastor() ) {
			// Written even when it reads as off: a failed read looks the same.
			jlife_questions_forget_option( JLIFE_QUESTIONS_OPTION );
			$was_on = jlife_questions_enabled();
			update_option( JLIFE_QUESTIONS_OPTION, '0', false );
			$stored = jlife_questions_stored_option( JLIFE_QUESTIONS_OPTION );
			if ( false === $stored || '1' === $stored ) {
				return $result( 'pastor_not_saved' );
			}
			if ( $was_on ) {
				$switch_off = true;
				jlife_challenges_audit( $actor, 'questions_switch', 'questions', 0, 0, array( 'on' => 0 ) );
			}
		}
		$record += array( 'site' => jlife_questions_site_key() );
		jlife_questions_forget_option( JLIFE_QUESTIONS_PASTOR );
		$suppressed = $wpdb->suppress_errors( true ); // A failed query would be logged with the contact values in it.
		update_option( JLIFE_QUESTIONS_PASTOR, $record, false ); // False also means "unchanged", so the read back decides.
		$wpdb->suppress_errors( $suppressed );
		$stored = jlife_questions_stored_option( JLIFE_QUESTIONS_PASTOR );
		if ( ! is_string( $stored ) || maybe_unserialize( $stored ) !== $record ) {
			return $result( $switch_off ? 'pastor_not_saved_off' : 'pastor_not_saved' );
		}
		jlife_challenges_audit( $actor, 'questions_pastor', 'questions', 0, 0, array() ); // Who and when only: never the values.
		return $result( $switch_off ? 'pastor_saved_off' : 'pastor_saved' );
	}

	if ( 'export' === $op ) {
		$ids = array_values( array_filter( array_map( 'intval', (array) ( $fields['ids'] ?? array() ) ) ) );
		if ( ! $ids ) {
			return $result( 'no_selection' );
		}
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, reference, body FROM ' . $table . ' WHERE id IN (' . $marks . ')', $ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the placeholders are built from a count; table name from $wpdb->prefix.
		if ( ! $rows ) {
			return $result( 'no_selection' );
		}
		jlife_challenges_audit( $actor, 'questions_exported', 'questions', 0, 0, array( 'count' => count( $rows ) ) ); // A count only.
		return $result( 'exported', jlife_questions_export_text( $rows ) );
	}

	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, status, campaign_id FROM ' . $table . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
	if ( 'status' === $op ) {
		$status = (string) ( $fields['status'] ?? '' );
		if ( ! in_array( $status, JLIFE_QUESTIONS_STATUSES, true ) ) {
			return $result( 'bad_status' );
		}
		if ( ! $row ) {
			return $result( 'not_found' );
		}
		$wpdb->update(
			$table,
			array(
				'status'         => $status,
				'status_changed' => jlife_challenges_now()->format( 'Y-m-d H:i:s' ),
				'status_by'      => $actor,
			),
			array( 'id' => $id ),
			array( '%s', '%s', '%d' ),
			array( '%d' )
		);
		jlife_challenges_audit( $actor, 'question_status', 'question', $id, (int) $row['campaign_id'], array( 'status' => $status ) );
		return $result( 'saved' );
	}
	if ( 'note' === $op ) {
		$note = jlife_questions_clean( $fields['note'] ?? '' );
		if ( jlife_questions_length( $note ) > JLIFE_QUESTIONS_NOTE_MAX ) {
			return $result( 'bad_note' );
		}
		if ( ! $row ) {
			return $result( 'not_found' );
		}
		$wpdb->update( $table, array( 'pastor_note' => $note ), array( 'id' => $id ), array( '%s' ), array( '%d' ) );
		jlife_challenges_audit( $actor, 'question_note', 'question', $id, (int) $row['campaign_id'], array() );
		return $result( 'saved' );
	}
	// delete.
	if ( ! $row ) {
		return $result( 'not_found' );
	}
	if ( 'archived' !== $row['status'] ) {
		return $result( 'not_archived' );
	}
	$wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );
	jlife_challenges_audit( $actor, 'question_deleted', 'question', $id, (int) $row['campaign_id'], array() );
	return $result( 'deleted' );
}

/**
 * Remove every question a person asked (account deletion).
 *
 * @param int $user_id User ID.
 */
function jlife_questions_delete_for_user( $user_id ) {
	global $wpdb;
	$wpdb->delete( jlife_challenges_table( 'bible_questions' ), array( 'user_id' => (int) $user_id ), array( '%d' ) );
}
