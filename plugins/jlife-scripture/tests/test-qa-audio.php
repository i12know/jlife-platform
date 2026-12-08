<?php
/**
 * The temporary hosted QA audio files (#391) do nothing on any other site
 * except block Bible Brain, and their verse timings cover the chosen day.
 *
 * @package jlife-scripture
 */

/**
 * QA demonstration files.
 */
class Test_Qa_Audio extends Jlife_Scripture_TestCase {

	/**
	 * Anywhere but the QA host: no tester, no key, no recording, no provider request.
	 */
	public function test_both_files_fail_closed_on_another_site() {
		$sent = 0;
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( &$sent ) {
				if ( false === strpos( $url, 'dbt.io' ) ) {
					++$sent;
				}
				return $pre;
			},
			1,
			3
		);
		require __DIR__ . '/qa-audio-settings.php';
		$alone = wp_remote_get( Jlife_Scripture_BibleBrain_Audio_Source::BASE . '/bibles?key=MARKER-test' );
		$this->assertSame( 'jls_qa_audio_blocked', $alone->get_error_code() );

		require __DIR__ . '/qa-audio-fixture.php';
		$both = wp_remote_get( Jlife_Scripture_BibleBrain_Audio_Source::BASE . '/bibles?key=MARKER-test' );
		$this->assertSame( 'jls_qa_audio_blocked', $both->get_error_code() );
		$this->assertSame( 0, $sent, 'Nothing is resent elsewhere.' );
		$this->assertFalse( defined( 'JLS_QA_AUDIO_FIXTURE' ) );
		$this->assertSame( array(), jlife_scripture_audio_users() );
		$this->assertSame( '', jlife_scripture_audio_key() );
		$this->assertNull( jlife_scripture_audio_edition( 'nlt' ) );
		$this->assertNull( jlife_scripture_audio_edition( 'kt1925' ) );
	}

	/**
	 * Every verse of John 1, in rising order, with its audio file, in both languages.
	 */
	public function test_timings_cover_the_chapter() {
		$times = json_decode( (string) file_get_contents( __DIR__ . '/qa-audio/timings.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local test file.
		$this->assertSame( array( 'en-JHN-1', 'vi-JHN-1' ), array_keys( $times ) );
		foreach ( $times as $name => $verses ) {
			$sorted = $verses;
			sort( $sorted );
			$this->assertSame( range( 1, jlife_scripture_chapter_length( 'JHN', 1 ) ), array_keys( $verses ) );
			$this->assertSame( $sorted, array_values( $verses ) );
			$this->assertFileExists( __DIR__ . "/qa-audio/{$name}.mp3" );
		}
	}
}
