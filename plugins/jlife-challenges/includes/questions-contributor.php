<?php
/**
 * The optional notice to a devotional's confirmed contributor (#462,
 * docs/challenges-engine-design.md §4k): that a Bible question came in, never
 * the question or who asked. The rules this file keeps:
 *
 * - One resolver decides both whether /ask/ shows the choice and whether
 *   anything is sent, and it is asked again at send time. Any doubt means no.
 * - The asker's tick is the only start. The values posted with it are compared
 *   with what the resolver finds; they never choose a devotional or a recipient.
 * - One separate mail to the contributor only, after the pastor's notice is done,
 *   with no headers, under the site's own mail rules. No retry, cron or queue.
 * - The contributor's address is never shown, logged or put in the audit log.
 *   A contributor gets no access to anything.
 *
 * @package jlife-challenges
 */

defined( 'ABSPATH' ) || exit;

/**
 * May this person's question about this day also notify the day's contributor?
 *
 * All of: intake open; an opened day of the asker's own campaign, which is not
 * closed; the published devotional of that day in the asker's reading language
 * (no other language); a confirmed contributor, read from the database now, whose
 * address is not the Pastor on Record's; and an asker known to be an adult in
 * every enrollment.
 *
 * @param int    $user_id Asker.
 * @param string $day_key Reading day (d###); '' (a general question) is never offered.
 * @return array{campaign:array,post_id:int,lang:string,title:string,email:string}|null
 */
function jlife_questions_contributor_offer( $user_id, $day_key ) {
	$user_id = (int) $user_id;
	$day_key = sanitize_key( (string) $day_key );
	try {
		if ( $user_id < 1 || '' === $day_key || ! jlife_questions_open() ) {
			return null;
		}
		$pc = jlife_challenges_participant_campaign( $user_id );
		if ( ! $pc || ! jlife_challenges_campaign_accepts_writes( $pc['campaign'] ) ) {
			return null;
		}
		// Adult, said plainly by this enrollment and by every other one. Missing or unknown is no.
		if ( 'adult' !== ( $pc['enrollment']['age_band'] ?? '' ) || 'minor' === jlife_challenges_waiting_age_band( $user_id ) ) {
			return null;
		}
		$enrollments = jlife_challenges_user_enrollments_any_status( $user_id );
		if ( ! $enrollments || array_diff( array_column( $enrollments, 'age_band' ), array( 'adult' ) ) ) {
			return null;
		}
		$lang = jlife_challenges_devotional_user_language( $user_id );
		// Never read ahead: the day must have opened. No other language's devotional.
		$post  = jlife_challenges_devotional_for_day( $pc['campaign'], $day_key, $lang );
		$title = $post ? jlife_questions_notice_line( $post->post_title ) : '';
		if ( '' === $title ) {
			return null;
		}
		wp_cache_delete( (int) $post->ID, 'post_meta' ); // As the database has it now.
		$contributor = jlife_challenges_devotional_contributor( $post->ID );
		$pastor      = jlife_questions_pastor();
		if ( ! $contributor['confirmed'] || ! $pastor || ! jlife_challenges_devotional_is_address( $contributor['email'] )
			|| strtolower( trim( $contributor['email'] ) ) === strtolower( trim( $pastor['email'] ) ) ) {
			return null;
		}
		return array(
			'campaign' => $pc['campaign'],
			'post_id'  => (int) $post->ID,
			'lang'     => $lang,
			'title'    => $title,
			'email'    => $contributor['email'],
		);
	} catch ( Throwable $e ) { // The form and the question go on without the choice.
		return null;
	}
}

/**
 * What the form carries about an offer: plain values, no address.
 *
 * @param array $offer jlife_questions_contributor_offer().
 * @return array{campaign:string,post:string,lang:string}
 */
function jlife_questions_contributor_shown( array $offer ) {
	return array(
		'campaign' => (string) (int) $offer['campaign']['id'],
		'post'     => (string) $offer['post_id'],
		'lang'     => $offer['lang'],
	);
}

/**
 * The choice in a posted form.
 *
 * @param array $post Posted fields: jl_contrib, jl_contrib_campaign, jl_contrib_post, jl_contrib_lang.
 * @return array{campaign:string,post:string,lang:string}|null Null unless the box is ticked.
 */
function jlife_questions_contributor_choice( array $post ) {
	if ( '1' !== ( $post['jl_contrib'] ?? null ) ) {
		return null;
	}
	$shown = array();
	foreach ( array( 'campaign', 'post', 'lang' ) as $key ) {
		$value         = $post[ 'jl_contrib_' . $key ] ?? '';
		$shown[ $key ] = is_string( $value ) ? $value : '';
	}
	return $shown;
}

/**
 * The public address of the day's reading page, only when that page is published
 * and is this campaign's. A plain permalink.
 *
 * @param array  $campaign Campaign row.
 * @param string $day_key  Day key.
 * @return string URL, or ''.
 */
function jlife_questions_contributor_url( array $campaign, $day_key ) {
	$public = jlife_challenges_devotional_public_campaign( (string) $campaign['plan_id'] );
	if ( ! $public || (int) $public['id'] !== (int) $campaign['id'] || ! function_exists( 'jlife_studies_find_reading_day' ) ) {
		return '';
	}
	$page = jlife_studies_find_reading_day( (string) $campaign['plan_id'], (string) $day_key );
	return $page && 'publish' === $page->post_status ? (string) get_permalink( $page ) : '';
}

/**
 * The notice, in the devotional's language: plain text. It takes nothing about
 * the question, the asker or the pastor.
 *
 * @param string $lang  The devotional's language, en or vi.
 * @param string $title Devotional title, one line.
 * @param string $url   Public reading page, or '' to leave the line out.
 * @return array{subject:string,body:string}
 */
function jlife_questions_contributor_message( $lang, $title, $url = '' ) {
	return jlife_questions_in_locale(
		'vi' === $lang ? 'vi' : 'en_US',
		static function () use ( $title, $url ) {
			// The same site name sign-in emails use, as one line of plain text.
			$site  = jlife_questions_notice_line( (string) apply_filters( 'jlife_auth_email_site_name', get_bloginfo( 'name' ) ) );
			$lines = array(
				$site,
				'',
				__( 'A reader has asked a Bible question about your devotional:', 'jlife-challenges' ),
				(string) $title,
			);
			if ( '' !== $url ) {
				/* translators: %s: address of the day's devotional page. */
				$lines[] = sprintf( __( 'Devotional page: %s', 'jlife-challenges' ), $url );
			}
			array_push(
				$lines,
				'',
				__( 'This notice does not include the question or say who asked. The Pastor on Record is responsible for questions on this site.', 'jlife-challenges' ),
				__( 'You are welcome to contact the Pastor on Record to coordinate.', 'jlife-challenges' ),
				__( 'If you do not want these notices, please tell the ministry.', 'jlife-challenges' ),
				'',
				__( 'This is an automatic notice.', 'jlife-challenges' )
			);
			return array(
				/* translators: %s: site name. */
				'subject' => sprintf( __( '%s: a reader asked about your devotional', 'jlife-challenges' ), $site ),
				'body'    => implode( "\n", $lines ),
			);
		}
	);
}

/**
 * Tell the contributor, if the asker's ticked box still matches what may be sent:
 * one wp_mail() call to that address only, with no headers. Records the result
 * only, as jlife_questions_notify() does for the pastor.
 *
 * Never throws and never logs: an exception message can hold the address.
 *
 * @param int    $id          Question ID, newly stored.
 * @param int    $user_id     Asker.
 * @param int    $campaign_id Campaign the question was stored in.
 * @param string $day_key     Stored day key, or ''.
 * @param array  $shown       What the ticked form showed: campaign, post, lang.
 */
function jlife_questions_notify_contributor( $id, $user_id, $campaign_id, $day_key, array $shown ) {
	$result = 'not_attempted';
	try {
		$offer = jlife_questions_contributor_offer( $user_id, $day_key );
		if ( $offer && (int) $offer['campaign']['id'] === (int) $campaign_id && jlife_questions_contributor_shown( $offer ) === $shown ) {
			$message = jlife_questions_contributor_message( $offer['lang'], $offer['title'], jlife_questions_contributor_url( $offer['campaign'], $day_key ) );
			$result  = 'not_accepted';
			if ( true === wp_mail( $offer['email'], $message['subject'], $message['body'] ) ) {
				$result = 'accepted';
			}
		}
	} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement -- the question and the pastor's notice are done; the result below says what is known.
	}
	try {
		jlife_challenges_audit( 0, 'question_contributor_notice', 'question', (int) $id, (int) $campaign_id, array( 'result' => $result ) ); // Actor 0: the system.
	} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement -- the screen then shows no contributor notice.
	}
}
