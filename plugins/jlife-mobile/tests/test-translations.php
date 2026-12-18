<?php
/**
 * Vietnamese-first: every participant-facing message has a Vietnamese line.
 *
 * @package jlife-mobile
 */

/**
 * Translation coverage.
 */
class Test_Mobile_Translations extends Jlife_Mobile_TestCase {

	/**
	 * Each __() string in the plugin is in the Vietnamese catalog.
	 */
	public function test_every_message_has_a_vietnamese_line() {
		$catalog = require dirname( __DIR__ ) . '/languages/jlife-mobile-vi.l10n.php';
		$this->assertSame( 'jlife-mobile', $catalog['domain'] );
		$found = array();
		foreach ( glob( dirname( __DIR__ ) . '/includes/*.php' ) as $file ) {
			preg_match_all( "/__\\(\\s*'((?:[^'\\\\]|\\\\.)+)',\\s*'jlife-mobile'\\s*\\)/", (string) file_get_contents( $file ), $m ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			foreach ( $m[1] as $s ) {
				$found[] = stripslashes( $s );
			}
		}
		$this->assertNotEmpty( $found );
		$this->assertSame( array(), array_values( array_diff( array_unique( $found ), array_keys( $catalog['messages'] ) ) ), 'untranslated' );
	}
}
