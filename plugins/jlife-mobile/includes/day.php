<?php
/**
 * The day payload: one reading day as the signed-in participant may see it.
 *
 * Everything comes from JLife's own day view, in its private read-only form
 * (jlife_mobile_view: no group content is read and no scheduled share is
 * released). It supplies the
 * campaign calendar (America/Los_Angeles), grace, read-ahead (#209), enrollment
 * and the author-only entry gate. `day_result` is read from the official ledger
 * row; `campaign_total` is the ledger total. Devotional prompts and native
 * Scripture text are off unless this site explicitly opts in.
 *
 * @package jlife-mobile
 */

defined( 'ABSPATH' ) || exit;

/**
 * Payload for a day view.
 *
 * @param int   $user_id Participant.
 * @param array $view    jlife_mobile_view() result.
 * @return array|WP_Error
 */
function jlife_mobile_day( $user_id, $view ) {
	if ( 'active' !== $view['state'] ) {
		return 'before' === $view['state']
			? array(
				'state'      => 'before',
				'start_date' => $view['start_date'],
			)
			: array( 'state' => $view['state'] );
	}
	$entry = $view['entry'];
	// S5 gate: an app session may read only its participant's own entry and score.
	if ( ! jlife_huddles_app_session_can( 'own_entry' ) || ! jlife_huddles_app_session_can( 'own_score' )
		|| ( $entry && ! jlife_challenges_can_read_entry( $user_id, $entry ) ) ) {
		return jlife_mobile_error( 'entry_denied', __( 'This reflection is not available.', 'jlife-mobile' ), 403 );
	}
	$day      = $view['reading']['day'] ?? array();
	$lang     = jlife_challenges_devotional_user_language( $user_id );
	$passages = array();
	foreach ( array_values( (array) ( $day['passages'] ?? array() ) ) as $i => $passage ) {
		$ref        = (string) ( $passage['display'] ?? '' );
		$passages[] = jlife_mobile_passage( $user_id, $ref, (string) ( $day['i18n'][ $lang ]['passages'][ $i ] ?? $ref ) );
	}
	$links = array();
	foreach ( jlife_challenges_reader_entries( $view ) as $edition ) {
		$candidates = $edition['url'] ? array(
			array(
				'url'   => $edition['url'],
				'label' => $edition['name'],
			),
		) : (array) ( $edition['links']['passages'] ?? array() );
		foreach ( $candidates as $link ) {
			if ( 'https' === wp_parse_url( (string) $link['url'], PHP_URL_SCHEME ) ) {
				$links[] = array(
					'label' => (string) $link['label'],
					'url'   => (string) $link['url'],
				);
			}
		}
	}
	$questions = array();
	if ( defined( 'JLIFE_MOBILE_PROMPTS_APPROVED' ) && true === JLIFE_MOBILE_PROMPTS_APPROVED ) {
		$questions = jlife_challenges_guidance_questions( jlife_challenges_guidance_sources( $view['campaign'], $view['day_key'], $lang, ! empty( $view['ahead'] ) ) );
	}
	$cid    = (int) $view['campaign']['id'];
	$ledger = jlife_challenges_ledger_row( $cid, $user_id, $view['day_key'] );
	$rule   = JLIFE_CHALLENGES_REFLECTION_ENGINE === jlife_challenges_campaign_engine( $view['campaign'] );
	$closed = ! empty( $view['closed'] );
	return array(
		'state'          => 'active',
		'campaign_id'    => $cid,
		'day_key'        => $view['day_key'],
		'date'           => $view['date'],
		'index'          => (int) $view['index'],
		'is_today'       => ! empty( $view['is_today'] ),
		'ahead'          => ! empty( $view['ahead'] ),
		'release_label'  => ! empty( $view['ahead'] ) ? (string) ( $view['release_label'] ?? '' ) : '',
		'title'          => (string) ( $day['i18n'][ $lang ]['title'] ?? $day['title'] ?? '' ),
		'passages'       => $passages,
		'links'          => $links,
		'questions'      => $questions,
		'reflection'     => (string) ( $entry['body'] ?? '' ),
		'version'        => jlife_challenges_entry_version( $entry ),
		'revision'       => (int) ( $entry['revision'] ?? 0 ),
		'entry_status'   => (string) ( $entry['status'] ?? 'none' ),
		// Deprecated (v0.1): `status` is the day's status and `points` the campaign total. Read day_result / campaign_total.
		'status'         => $view['status'],
		'points'         => (int) $view['points'],
		'day_result'     => array(
			'status'  => $ledger['status'] ?? $view['status'],
			'points'  => (int) ( $ledger['points'] ?? 0 ),
			'on_time' => (bool) $view['on_time'],
		),
		'campaign_total' => array(
			'points'    => (int) $view['points'],
			'day_count' => (int) $view['day_count'],
		),
		'practice'       => jlife_challenges_is_pilot_campaign( $view['campaign'] ),
		'minimum_words'  => $rule ? JLIFE_CHALLENGES_REFLECTION_WORDS : null,
		'closed'         => $closed,
		'can_write'      => ! $closed && ! empty( $day ) && jlife_challenges_can_write_entry( $user_id, $cid ),
		'can_save_draft' => ! $closed && 'submitted' !== ( $entry['status'] ?? '' ),
	);
}

/**
 * A passage label, plus native text only for a translation this site approved for native distribution.
 *
 * @param int    $user_id   Participant.
 * @param string $reference English reference.
 * @param string $label     Localized label.
 * @return array
 */
function jlife_mobile_passage( $user_id, $reference, $label ) {
	$out = array( 'label' => $label );
	// Web rendering permission is not native distribution permission.
	if ( ! defined( 'JLIFE_MOBILE_SCRIPTURE_VERSIONS' ) || ! function_exists( 'jlife_scripture_versions_for_user' ) || ! function_exists( 'jlife_scripture_reader_enabled' ) || ! jlife_scripture_reader_enabled() ) {
		return $out;
	}
	$versions = jlife_scripture_versions_for_user( $user_id );
	$version  = $versions[0] ?? null;
	if ( ! is_array( $version ) || ! in_array( $version['key'], (array) JLIFE_MOBILE_SCRIPTURE_VERSIONS, true ) ) {
		return $out;
	}
	$lang     = jlife_scripture_language_for_user( $user_id );
	$choice   = jlife_scripture_reader_choice_for( $version, $lang );
	$segments = jlife_scripture_parse_reference( $reference );
	if ( ! $choice['native'] || is_wp_error( $segments ) ) {
		return $out;
	}
	$entry = jlife_scripture_get_passage_entry( $choice['version'], $segments );
	if ( is_wp_error( $entry ) ) {
		return $out;
	}
	$attribution = jlife_scripture_render_attribution( $choice['version'], $entry['meta'], $lang );
	// Preserve required linked notices by falling back to the approved reader.
	if ( '' === $attribution || preg_match( '/<a\b/i', $attribution ) ) {
		return $out;
	}
	$verses = array();
	foreach ( $entry['segments'] as $segment ) {
		foreach ( $segment as $verse ) {
			$key            = $verse['chapter'] . ':' . $verse['verse'];
			$verses[ $key ] = $key . ' ' . $verse['text'];
		}
	}
	return array_merge(
		$out,
		array(
			'text'        => implode( "\n", $verses ),
			'attribution' => html_entity_decode( wp_strip_all_tags( $attribution ), ENT_QUOTES, 'UTF-8' ),
		)
	);
}
