<?php
/**
 * The day's devotional inside the daily reminder email (#444).
 *
 * The existing opted-in reminder (reminder-sends.php) carries the same devotional
 * and questions the participant sees on Today, nothing more: no second email, no
 * new send, no change to consent, the queue or its dedup key. This file only turns
 * a Ready, released, same-language devotional into email-safe HTML and text, within
 * a size budget. When there is no such devotional, the reminder is the one it
 * always was.
 *
 * - The content gate is the one Today uses (jlife_challenges_devotional_for_day()):
 *   published, the day has opened in the campaign, the recipient's language, no
 *   fallback to the other language.
 * - Only saved editorial markup is used (no dynamic blocks or shortcodes), reduced
 *   to a small tag list with no attributes, links, images or scripts.
 * - No reflection, points, group or name data is read here.
 *
 * @package jlife-challenges
 */

defined( 'ABSPATH' ) || exit;

/**
 * Most characters of devotional text one email carries. The whole message stays far
 * below the size at which common mail apps clip it (about 100 KB of HTML).
 */
const JLIFE_CHALLENGES_REMINDER_DEVOTIONAL_MAX_CHARS = 6000;

/**
 * The fixed credit line under the devotional. The wording is the owner's to confirm
 * (docs/content-rights.md); it claims no copyright holder and grants no licence.
 *
 * @return string In the current locale.
 */
function jlife_challenges_reminder_devotional_credit() {
	return __( 'Devotional by Pastor Bumble. Source ministry: SonLife.', 'jlife-challenges' );
}

/**
 * The devotional of one campaign day for the reminder, as safe email parts.
 *
 * @param array  $campaign Campaign row.
 * @param int    $index    Day index.
 * @param string $lang     en or vi.
 * @return array|null { title: string, blocks: string[] (escaped HTML paragraphs and lists, with inline styles), texts: string[] (the same, as plain text), questions: string[], truncated: bool }, or null when there is nothing to show.
 */
function jlife_challenges_reminder_devotional( $campaign, $index, $lang ) {
	$post = jlife_challenges_devotional_for_day( $campaign, jlife_challenges_day_key( (int) $index ), 'vi' === $lang ? 'vi' : 'en' );
	if ( ! $post ) {
		return null;
	}
	$title = trim( wp_strip_all_tags( get_the_title( $post ) ) );
	// Script and style elements go with their contents (wp_kses alone would keep the text).
	$saved = (string) preg_replace( '/<(script|style)\b.*?<\/\1\s*>/is', '', (string) $post->post_content );
	$html  = jlife_challenges_static_devotional_html( $saved );
	// The questions are listed apart, so the marked section is not repeated in the body.
	$html = (string) preg_replace( '/<section\b[^>]*\bjl-reflection-questions\b[^>]*>.*?<\/section>/is', '', $html );
	// Headings become bold lines; every tag loses its attributes.
	$html = (string) preg_replace( '/<h[1-6]\b[^>]*>(.*?)<\/h[1-6]>/is', '<p><strong>$1</strong></p>', $html );
	$tags = array_fill_keys( array( 'p', 'ul', 'ol', 'li', 'blockquote', 'br', 'em', 'strong', 'b', 'i' ), array() );
	$html = trim( wp_kses( $html, $tags ) );

	$blocks    = array();
	$texts     = array();
	$used      = 0;
	$truncated = false;
	foreach ( (array) preg_split( '/(?<=<\/p>|<\/ul>|<\/ol>|<\/blockquote>)/i', $html, -1, PREG_SPLIT_NO_EMPTY ) as $part ) {
		$text = jlife_challenges_reminder_html_to_text( $part );
		if ( '' === $text ) {
			continue;
		}
		$length = mb_strlen( $text );
		if ( $used + $length > JLIFE_CHALLENGES_REMINDER_DEVOTIONAL_MAX_CHARS ) {
			if ( ! $blocks ) { // One long first block: cut it rather than send nothing.
				$text = rtrim( mb_substr( $text, 0, JLIFE_CHALLENGES_REMINDER_DEVOTIONAL_MAX_CHARS ) ) . '…';
				$part = '<p>' . esc_html( $text ) . '</p>';
			} else {
				$truncated = true;
				break;
			}
		}
		$used    += mb_strlen( $text );
		$blocks[] = jlife_challenges_reminder_inline_styles( $part );
		$texts[]  = $text;
	}
	$questions = array();
	$marked    = jlife_challenges_devotional_questions( $post );
	if ( $marked ) {
		$questions = jlife_challenges_extract_questions( $marked['lines'] );
		$questions = $questions ? $questions : array_map( 'trim', $marked['lines'] );
	}
	if ( ! $blocks && ! $questions ) {
		return null;
	}
	return array(
		'title'     => $title,
		'blocks'    => $blocks,
		'texts'     => $texts,
		'questions' => $questions,
		'truncated' => $truncated,
	);
}

/**
 * Plain text of one block of the allowed markup.
 *
 * @param string $html Block HTML.
 * @return string
 */
function jlife_challenges_reminder_html_to_text( $html ) {
	$html = (string) preg_replace( '/<li\b[^>]*>/i', "\n- ", $html );
	$html = (string) preg_replace( '/<\/(?:p|li|blockquote|ul|ol)>|<br\s*\/?>/i', "\n", $html );
	$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' );
	$text = (string) preg_replace( '/[ \t]+/u', ' ', $text );
	return trim( (string) preg_replace( '/\n{3,}/', "\n\n", $text ) );
}

/**
 * Inline styles for mail clients (they drop style sheets).
 *
 * @param string $html Attribute-free block HTML.
 * @return string
 */
function jlife_challenges_reminder_inline_styles( $html ) {
	return strtr(
		$html,
		array(
			'<p>'          => '<p style="margin:0 0 12px">',
			'<ul>'         => '<ul style="margin:0 0 12px;padding-left:22px">',
			'<ol>'         => '<ol style="margin:0 0 12px;padding-left:22px">',
			'<blockquote>' => '<blockquote style="margin:0 0 12px;padding-left:12px;border-left:3px solid #ccc">',
		)
	);
}

/**
 * The devotional part of the reminder, in the current locale: HTML before the
 * button, the button, the credit; and the same as text.
 *
 * @param array  $devotional jlife_challenges_reminder_devotional() result.
 * @param string $today_url  The /today/ link.
 * @return array { html: string, text: string }
 */
function jlife_challenges_reminder_devotional_parts( $devotional, $today_url ) {
	$write  = __( 'Write my reflection', 'jlife-challenges' );
	$ask    = __( 'Reflection questions', 'jlife-challenges' );
	$more   = __( 'Read the rest on the site.', 'jlife-challenges' );
	$credit = jlife_challenges_reminder_devotional_credit();
	$html   = '<h3 style="margin:20px 0 8px;font-size:18px">' . esc_html( $devotional['title'] ) . '</h3>' . implode( '', $devotional['blocks'] );
	$text   = "\n" . $devotional['title'] . "\n\n" . implode( "\n\n", $devotional['texts'] ) . "\n";
	if ( $devotional['truncated'] ) {
		$html .= '<p style="margin:0 0 12px"><em>' . esc_html( $more ) . '</em></p>';
		$text .= "\n" . $more . "\n";
	}
	if ( $devotional['questions'] ) {
		$html .= '<h3 style="margin:20px 0 8px;font-size:18px">' . esc_html( $ask ) . '</h3><ul style="margin:0 0 12px;padding-left:22px">';
		$text .= "\n" . $ask . "\n";
		foreach ( $devotional['questions'] as $question ) {
			$html .= '<li style="margin-bottom:6px">' . esc_html( $question ) . '</li>';
			$text .= '- ' . $question . "\n";
		}
		$html .= '</ul>';
	}
	$html .= '<p style="margin:20px 0"><a href="' . esc_url( $today_url ) . '" style="display:block;background:#1a5fb4;color:#ffffff;text-decoration:none;text-align:center;font-weight:bold;font-size:18px;padding:14px 20px;border-radius:6px">' . esc_html( $write ) . '</a></p>'
		. '<p style="margin:0 0 12px;font-size:13px;color:#555">' . esc_html( $credit ) . '</p>';
	$text .= "\n" . $write . ': ' . $today_url . "\n\n" . $credit . "\n";
	return array(
		'html' => $html,
		'text' => $text,
	);
}
