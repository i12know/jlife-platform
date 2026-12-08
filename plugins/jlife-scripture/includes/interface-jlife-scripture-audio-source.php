<?php
/**
 * A place chapter audio and its verse timings come from (#289). The real one
 * is Bible Brain; tests and local checks replace it through the
 * `jlife_scripture_audio_source` filter.
 *
 * Rules for every implementation: never cache or store audio or timings,
 * bound the total time of all calls for one lookup, and never put a request
 * URL, a credential or a provider response in a WP_Error.
 *
 * @package jlife-scripture
 */

defined( 'ABSPATH' ) || exit;

interface Jlife_Scripture_Audio_Source {

	/**
	 * One chapter's audio link and where its verses start.
	 *
	 * @param array  $edition Entry from data/audio-editions.json.
	 * @param string $usfm    Book code.
	 * @param int    $chapter Chapter.
	 * @return array|WP_Error array{ url: string, verses: array<int, float> } (verse => seconds).
	 */
	public function chapter( array $edition, $usfm, $chapter );

	/**
	 * The recording's copyright notice, as the provider words it.
	 *
	 * @param array $edition Entry from data/audio-editions.json.
	 * @return string|WP_Error
	 */
	public function copyright( array $edition );
}
