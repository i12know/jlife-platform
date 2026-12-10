<?php
/**
 * Synthetic audio for tests and local browser checks (#289): a generated tone,
 * one pitch per chapter, with made-up verse timings. No recording, no network,
 * nothing committed. Never loaded by the plugin itself.
 *
 * @package jlife-scripture
 */

/**
 * Tone source.
 */
class Jlife_Scripture_Tone_Audio_Source implements Jlife_Scripture_Audio_Source {

	const RATE = 8000;

	/**
	 * Calls made, as "copyright" or "BOOK.chapter".
	 *
	 * @var string[]
	 */
	public $calls = array();

	/**
	 * The editions asked for.
	 *
	 * @var string[]
	 */
	public $filesets = array();

	/**
	 * Verse timings to drop, as "BOOK.chapter" => verse numbers.
	 *
	 * @var array<string, int[]>
	 */
	public $missing = array();

	/**
	 * The notice returned.
	 *
	 * @var string
	 */
	public $notice = 'Synthetic test tones. Not a Bible recording.';

	/**
	 * Seconds each made-up verse lasts.
	 *
	 * @var float
	 */
	public $verse_seconds = 1.5;

	/**
	 * Where verse N starts (after a one-second "chapter introduction").
	 *
	 * @param int $verse Verse.
	 * @return float
	 */
	public function start_of( $verse ) {
		return 1 + ( $verse - 1 ) * $this->verse_seconds;
	}

	/**
	 * A chapter of tone.
	 *
	 * @param array  $edition Edition entry.
	 * @param string $usfm    Book code.
	 * @param int    $chapter Chapter.
	 * @return array
	 */
	public function chapter( array $edition, $usfm, $chapter ) {
		$this->calls[]    = "{$usfm}.{$chapter}";
		$this->filesets[] = $edition['fileset'];
		$length           = jlife_scripture_chapter_length( $usfm, $chapter );
		$verses           = array();
		for ( $v = 1; $v <= $length; $v++ ) {
			if ( ! in_array( $v, $this->missing[ "{$usfm}.{$chapter}" ] ?? array(), true ) ) {
				$verses[ $v ] = $this->start_of( $v );
			}
		}
		$pitch   = array(
			'MAT' => 330,
			'MRK' => 440,
			'LUK' => 550,
			'JHN' => 660,
			'ACT' => 770,
		);
		$hz      = ( $pitch[ $usfm ] ?? 220 ) + 10 * (int) $chapter;
		$samples = (int) ( $this->start_of( $length + 1 ) * self::RATE );
		$second  = '';
		for ( $i = 0; $i < self::RATE; $i++ ) {
			$second .= chr( (int) ( 128 + 20 * sin( 2 * M_PI * $hz * $i / self::RATE ) ) );
		}
		$data = substr( str_repeat( $second, (int) ceil( $samples / self::RATE ) ), 0, $samples );
		$wav  = 'RIFF' . pack( 'V', 36 + $samples ) . 'WAVEfmt ' . pack( 'VvvVVvv', 16, 1, 1, self::RATE, self::RATE, 1, 8 ) . 'data' . pack( 'V', $samples ) . $data;
		return array(
			'url'    => 'data:audio/wav;base64,' . base64_encode( $wav ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- a generated test tone.
			'verses' => $verses,
		);
	}

	/**
	 * The notice.
	 *
	 * @param array $edition Edition entry.
	 * @return string
	 */
	public function copyright( array $edition ) {
		$this->calls[] = 'copyright';
		return $this->notice;
	}
}
