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
 * - Safe by default (rights): the body of a devotional can hold Scripture quotations,
 *   and the owner has not cleared it for email (docs/content-rights.md). So the body
 *   is left out unless the gate jlife_challenges_reminder_include_devotional_body
 *   (off by default) says otherwise; with it off the mail carries the reading's
 *   references, the questions and the button only. A password-protected or
 *   non-public post is never used.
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
 * Limits for one email, so it stays small for a phone and far below the size at which
 * common mail apps clip it (about 100 KB of HTML): characters of devotional body text,
 * most questions and characters per question, most paragraphs, and bytes of the whole
 * assembled HTML and text parts.
 */
const JLIFE_CHALLENGES_REMINDER_DEVOTIONAL_MAX_CHARS      = 6000;
const JLIFE_CHALLENGES_REMINDER_DEVOTIONAL_MAX_QUESTIONS  = 8;
const JLIFE_CHALLENGES_REMINDER_DEVOTIONAL_QUESTION_CHARS = 300;
const JLIFE_CHALLENGES_REMINDER_DEVOTIONAL_MAX_BLOCKS     = 40;
const JLIFE_CHALLENGES_REMINDER_DEVOTIONAL_MAX_HTML       = 40000;
const JLIFE_CHALLENGES_REMINDER_DEVOTIONAL_MAX_TEXT       = 16000;

/**
 * May the devotional's body go into the email? Off by default: the body can hold
 * Scripture quotations that are cleared for the app but not for email, and that
 * decision is the owner's. Turn it on only with that decision.
 *
 * @return bool
 */
function jlife_challenges_reminder_devotional_body_allowed() {
	/**
	 * Filters whether the daily reminder carries the devotional body (questions, the
	 * reading's references and the button are always carried when a devotional is released).
	 *
	 * @param bool $allowed Default false.
	 */
	return true === apply_filters( 'jlife_challenges_reminder_include_devotional_body', false );
}

/**
 * The fixed credit line under the devotional content: the credit already established on
 * the app's devotional (jlife-mobile routes), verbatim and in every language. It is a
 * proper name, so it is deliberately not translated, and it claims no author or source.
 *
 * @return string
 */
function jlife_challenges_reminder_devotional_credit() {
	return "Bumble's gleaning";
}

/**
 * Versions whose marked Scripture quotations may stay in the email body, with the notice each
 * one requires (docs/bible-quotation-permissions.md). Keys are the short codes of the
 * Scripture registry (plugins/jlife-scripture/data/bible-versions.json). The three
 * publisher notices are verbatim and deliberately not translated; the KT1925 line is our own
 * wording for a public-domain text and is translatable. Any other version, or none, keeps
 * the exclusion.
 *
 * @return array<string,string> Short code => notice.
 */
function jlife_challenges_reminder_quote_notices() {
	return array(
		'NLT'    => 'Scripture quotations are taken from the Holy Bible, New Living Translation, copyright © 1996, 2004, 2015 by Tyndale House Foundation. Used by permission of Tyndale House Publishers, Inc., Carol Stream, Illinois 60188. All rights reserved.',
		'NKJV'   => 'Scripture taken from the New King James Version®. Copyright © 1982 by Thomas Nelson. Used by permission. All rights reserved.',
		'CSB'    => 'Scripture quotations marked CSB have been taken from the Christian Standard Bible, Copyright © 2017 by Holman Bible Publishers. Used by permission. Christian Standard Bible and CSB are federally registered trademarks of Holman Bible Publishers.',
		'KT1925' => __( 'Scripture quotations are from the William Cadman translation (New Testament 1923, Old Testament 1925), public domain. Text: eBible.org.', 'jlife-challenges' ),
	);
}

/**
 * The allowlisted version code of a devotional (post meta _jlife_dev_scripture_version,
 * compared trimmed and case-insensitively), or '' when it is empty or not on the list.
 *
 * @param int $post_id Devotional post id.
 * @return string
 */
function jlife_challenges_reminder_quote_version( $post_id ) {
	$meta = get_post_meta( (int) $post_id, '_jlife_dev_scripture_version', true );
	if ( ! is_string( $meta ) ) { // An array or object value is never a version.
		return '';
	}
	$version = strtoupper( trim( $meta ) );
	return array_key_exists( $version, jlife_challenges_reminder_quote_notices() ) ? $version : '';
}

/**
 * Remove quoted Scripture from saved devotional content (owner decision on #450): quote
 * blocks, verse blocks and any element marked as a quote or as Scripture. Only the
 * author's own text and questions may go into email; Scripture goes by reference and link
 * unless that translation's email rights are verified. Done on the saved markup, before
 * anything else reads it, so the body and the questions share one boundary.
 *
 * @param string $content Saved post content.
 * @return string
 */
function jlife_challenges_reminder_without_quotes( $content ) {
	// One block: null when it is a quote or Scripture block, else the block with its surviving inner blocks.
	$clean = static function ( array $block ) use ( &$clean ) {
		$name = (string) ( $block['blockName'] ?? '' );
		if ( '' !== $name && 1 === preg_match( '/quote|verse|scripture|bible|cite/i', $name ) ) {
			return null;
		}
		if ( 1 === preg_match( '/scripture|verse|bible|quote/i', (string) ( $block['attrs']['className'] ?? '' ) . ' ' . (string) ( $block['attrs']['anchor'] ?? '' ) ) ) {
			return null;
		}
		if ( ! empty( $block['innerBlocks'] ) ) {
			$original = $block['innerBlocks'];
			$inner    = array();
			$content  = array();
			foreach ( $block['innerContent'] as $part ) {
				if ( null !== $part ) {
					$content[] = $part;
					continue;
				}
				$child = $clean( (array) array_shift( $original ) );
				if ( null !== $child ) {
					$inner[]   = $child;
					$content[] = null;
				}
			}
			$block['innerBlocks']  = $inner;
			$block['innerContent'] = $content;
		}
		return $block;
	};
	$kept  = array();
	foreach ( parse_blocks( (string) $content ) as $block ) {
		$block = $clean( $block );
		if ( null !== $block ) {
			$kept[] = $block;
		}
	}
	$content = serialize_blocks( $kept );
	if ( '' === trim( $content ) || ! class_exists( 'DOMDocument' ) ) {
		return jlife_challenges_reminder_quotes_by_pattern( $content );
	}
	$doc  = new DOMDocument();
	$prev = libxml_use_internal_errors( true );
	$doc->loadHTML( '<?xml encoding="utf-8" ?><div id="jl-quote-root">' . $content . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
	libxml_clear_errors();
	libxml_use_internal_errors( $prev );
	$xpath  = new DOMXPath( $doc );
	$marked = $xpath->query( '//blockquote | //q | //cite | //*[@class[contains(translate(., "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "scripture") or contains(translate(., "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "verse") or contains(translate(., "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "bible") or contains(translate(., "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "quote")]]' );
	$remove = array();
	foreach ( $marked ? $marked : array() as $node ) {
		$remove[] = $node;
	}
	foreach ( $remove as $node ) {
		if ( $node->parentNode ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM property.
			$node->parentNode->removeChild( $node ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM property.
		}
	}
	$root = $doc->getElementById( 'jl-quote-root' );
	$out  = '';
	if ( $root ) {
		foreach ( $root->childNodes as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM property.
			$out .= $doc->saveHTML( $child );
		}
	}
	return jlife_challenges_reminder_quotes_by_pattern( $out );
}

/**
 * The same removal by pattern, for what a DOM pass cannot parse (and as a second net).
 *
 * @param string $html Markup.
 * @return string
 */
function jlife_challenges_reminder_quotes_by_pattern( $html ) {
	return (string) preg_replace( '/<(blockquote|q|cite)\b[^>]*>.*?<\/\1\s*>/is', '', (string) $html );
}

/**
 * The questions of a devotional from its saved static markup only (never do_blocks(),
 * so a dynamic block cannot add text): the marked section, else the lines recorded at
 * import. Capped in number and length.
 *
 * @param WP_Post $post  Devotional post.
 * @param string  $saved Its static, script-free HTML.
 * @return string[]
 */
function jlife_challenges_reminder_devotional_questions( $post, $saved ) {
	$marked = jlife_challenges_devotional_marked_section( $saved );
	$lines  = array();
	if ( $marked ) {
		$lines = $marked['lines'];
	} else {
		foreach ( explode( "\n", (string) get_post_meta( $post->ID, '_jlife_dev_questions', true ) ) as $line ) {
			if ( '' !== trim( $line ) ) {
				$lines[] = trim( $line );
			}
		}
	}
	$questions = jlife_challenges_extract_questions( $lines );
	// No recognisable question: no lines at all. A section of other text (a quoted verse) is never mailed.
	$out = array();
	foreach ( $questions as $question ) {
		$question = trim( wp_strip_all_tags( $question ) );
		if ( '' === $question ) {
			continue;
		}
		if ( mb_strlen( $question ) > JLIFE_CHALLENGES_REMINDER_DEVOTIONAL_QUESTION_CHARS ) {
			$question = rtrim( mb_substr( $question, 0, JLIFE_CHALLENGES_REMINDER_DEVOTIONAL_QUESTION_CHARS - 1 ) ) . '…';
		}
		$out[] = $question;
		if ( count( $out ) >= JLIFE_CHALLENGES_REMINDER_DEVOTIONAL_MAX_QUESTIONS ) {
			break;
		}
	}
	return $out;
}

/**
 * The devotional of one campaign day for the reminder, as safe email parts.
 *
 * @param array  $campaign Campaign row.
 * @param int    $index    Day index.
 * @param string $lang     en or vi.
 * @return array|null { notice: string (the allowlisted version's required notice, empty otherwise), title: string, blocks: string[] (escaped HTML paragraphs and lists, with inline styles; empty unless the body gate is on), texts: string[] (the same, as plain text), questions: string[], truncated: bool }, or null when there is nothing to show.
 */
function jlife_challenges_reminder_devotional( $campaign, $index, $lang ) {
	$post = jlife_challenges_devotional_for_day( $campaign, jlife_challenges_day_key( (int) $index ), 'vi' === $lang ? 'vi' : 'en' );
	// Published is not enough: a password-protected post is not public.
	if ( ! $post || '' !== (string) $post->post_password || 'publish' !== $post->post_status ) {
		return null;
	}
	// Script and style elements go with their contents (wp_kses alone would keep the text).
	$raw       = (string) preg_replace( '/<(script|style)\b.*?<\/\1\s*>/is', '', (string) $post->post_content );
	$saved     = jlife_challenges_reminder_without_quotes( $raw );
	$html      = jlife_challenges_static_devotional_html( $saved );
	$questions = jlife_challenges_reminder_devotional_questions( $post, $html );
	// Marked quotations stay in the body only for an allowlisted version, with its notice; the questions never use them.
	$version = jlife_challenges_reminder_devotional_body_allowed() ? jlife_challenges_reminder_quote_version( $post->ID ) : '';
	if ( '' !== $version ) {
		$html = jlife_challenges_static_devotional_html( $raw );
	}

	$blocks    = array();
	$texts     = array();
	$truncated = false;
	if ( jlife_challenges_reminder_devotional_body_allowed() ) {
		// The questions are listed apart, so the marked section is not repeated in the body.
		$html = (string) preg_replace( '/<section\b[^>]*\bjl-reflection-questions\b[^>]*>.*?<\/section>/is', '', $html );
		// Headings become bold lines; every tag loses its attributes.
		$html = (string) preg_replace( '/<h[1-6]\b[^>]*>(.*?)<\/h[1-6]>/is', '<p><strong>$1</strong></p>', $html );
		$tags = array_fill_keys( array( 'p', 'ul', 'ol', 'li', 'blockquote', 'br', 'em', 'strong', 'b', 'i' ), array() );
		if ( '' !== $version ) {
			$tags += array_fill_keys( array( 'q', 'cite' ), array() );
		}
		$html = trim( wp_kses( $html, $tags ) );
		$room = JLIFE_CHALLENGES_REMINDER_DEVOTIONAL_MAX_CHARS;
		foreach ( $questions as $question ) {
			$room -= mb_strlen( $question );
		}
		$used = 0;
		// A quotation (blockquote) stays one block with all its paragraphs; the rest splits after each closing tag.
		$parts = array();
		if ( '' !== $version ) {
			preg_match_all( '/<blockquote\b[^>]*>.*?<\/blockquote>|.+?(?:<\/p>|<\/ul>|<\/ol>|$)/is', $html, $found );
			$parts = array_filter(
				$found[0],
				static function ( $piece ) {
					return '' !== $piece;
				}
			);
		} else {
			$parts = (array) preg_split( '/(?<=<\/p>|<\/ul>|<\/ol>|<\/blockquote>)/i', $html, -1, PREG_SPLIT_NO_EMPTY );
		}
		foreach ( $parts as $part ) {
			$part = force_balance_tags( $part ); // Runs on every gate-on body, allowlisted or not; for plain paragraphs and lists it changes nothing.
			$text = jlife_challenges_reminder_html_to_text( $part );
			if ( '' === $text ) {
				continue;
			}
			if ( count( $blocks ) >= JLIFE_CHALLENGES_REMINDER_DEVOTIONAL_MAX_BLOCKS || $used + mb_strlen( $text ) > $room ) {
				if ( $blocks ) {
					$truncated = true;
					break;
				}
				// One long first block: cut it rather than send nothing.
				$text      = rtrim( mb_substr( $text, 0, max( 200, $room ) ) ) . '…';
				$part      = '<p>' . esc_html( $text ) . '</p>';
				$truncated = true;
			}
			$used    += mb_strlen( $text );
			$blocks[] = jlife_challenges_reminder_inline_styles( $part );
			$texts[]  = $text;
		}
	}
	if ( ! $blocks && ! $questions ) {
		return null;
	}
	return array(
		'title'     => $blocks ? trim( wp_strip_all_tags( get_the_title( $post ) ) ) : '',
		'blocks'    => $blocks,
		'texts'     => $texts,
		'questions' => $questions,
		'truncated' => $truncated,
		'notice'    => $blocks && '' !== $version ? (string) ( jlife_challenges_reminder_quote_notices()[ $version ] ?? '' ) : '',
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
 * @param array  $budget     { html: int, text: int } bytes left for these parts in the whole message.
 * @return array { html: string, text: string }
 */
function jlife_challenges_reminder_devotional_parts( $devotional, $today_url, $budget = array() ) {
	$max_html = (int) ( $budget['html'] ?? JLIFE_CHALLENGES_REMINDER_DEVOTIONAL_MAX_HTML );
	$max_text = (int) ( $budget['text'] ?? JLIFE_CHALLENGES_REMINDER_DEVOTIONAL_MAX_TEXT );
	$write    = __( 'Write my reflection', 'jlife-challenges' );
	$ask      = __( 'Reflection questions', 'jlife-challenges' );
	$more     = __( 'Read the rest on the site.', 'jlife-challenges' );
	$credit   = jlife_challenges_reminder_devotional_credit();
	$blocks   = $devotional['blocks'];
	$texts    = $devotional['texts'];
	$cut      = (bool) $devotional['truncated'];
	$asks     = $devotional['questions'];
	$notice   = (string) ( $devotional['notice'] ?? '' );
	do {
		$html = '';
		$text = '';
		if ( $blocks ) {
			$html .= '<h3 style="margin:20px 0 8px;font-size:18px">' . esc_html( $devotional['title'] ) . '</h3>' . implode( '', $blocks );
			$text .= "\n" . $devotional['title'] . "\n\n" . implode( "\n\n", $texts ) . "\n";
			if ( '' !== $notice ) { // Once, at the end of the body.
				$html .= '<p style="margin:0 0 12px;font-size:13px;color:#555">' . esc_html( $notice ) . '</p>';
				$text .= "\n" . $notice . "\n";
			}
		}
		if ( $cut ) {
			$html .= '<p style="margin:0 0 12px"><em>' . esc_html( $more ) . '</em></p>';
			$text .= "\n" . $more . "\n";
		}
		if ( $asks ) {
			$html .= '<h3 style="margin:20px 0 8px;font-size:18px">' . esc_html( $ask ) . '</h3><ul style="margin:0 0 12px;padding-left:22px">';
			$text .= "\n" . $ask . "\n";
			foreach ( $asks as $question ) {
				$html .= '<li style="margin-bottom:6px">' . esc_html( $question ) . '</li>';
				$text .= '- ' . $question . "\n";
			}
			$html .= '</ul>';
		}
		$html .= '<p style="margin:20px 0"><a href="' . esc_url( $today_url ) . '" style="display:block;background:#1a5fb4;color:#ffffff;text-decoration:none;text-align:center;font-weight:bold;font-size:18px;padding:14px 20px;border-radius:6px">' . esc_html( $write ) . '</a></p>'
			. '<p style="margin:0 0 12px;font-size:13px;color:#555">' . esc_html( $credit ) . '</p>';
		$text .= "\n" . $write . ': ' . $today_url . "\n\n" . $credit . "\n";
		if ( strlen( $html ) <= $max_html && strlen( $text ) <= $max_text ) {
			break;
		}
		// Over the budget of the whole message: shed, in order, trailing paragraphs, then the
		// one remaining paragraph (cut by characters, dropped when little is left), then questions.
		$cut = true;
		if ( count( $blocks ) > 1 ) {
			array_pop( $blocks );
			array_pop( $texts );
			continue;
		}
		if ( $blocks ) {
			$short = rtrim( mb_substr( $texts[0], 0, (int) ( mb_strlen( $texts[0] ) * 0.7 ) ) );
			if ( mb_strlen( $short ) < 80 ) {
				$blocks = array();
				$texts  = array();
			} else {
				$space = mb_strrpos( $short, ' ' ); // A word boundary, when there is one.
				if ( false !== $space && $space > 40 ) {
					$short = mb_substr( $short, 0, $space );
				}
				$short    = rtrim( $short, ' ,;:.-–—·' ) . '…';
				$blocks   = array( jlife_challenges_reminder_inline_styles( '<p>' . esc_html( $short ) . '</p>' ) );
				$texts[0] = $short;
			}
			continue;
		}
		if ( $asks ) {
			array_pop( $asks );
			continue;
		}
		break; // Only the button and the credit are left.
	} while ( true );
	return array(
		'html' => $html,
		'text' => $text,
	);
}
