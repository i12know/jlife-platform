<?php
/**
 * Bible Brain (Faith Comes By Hearing, DBP v4) audio (#289). The key is this
 * site's own, in the host's private config as JLIFE_BIBLEBRAIN_KEY. Bible
 * Brain takes it in the URL, so nothing here returns, logs or shows a request
 * URL, an HTTP error message or a raw response. Audio is streamed by the
 * browser from the provider's signed links; nothing is stored.
 *
 * @package jlife-scripture
 */

defined( 'ABSPATH' ) || exit;

/**
 * The Bible Brain audio source.
 */
class Jlife_Scripture_BibleBrain_Audio_Source implements Jlife_Scripture_Audio_Source {

	const BASE = 'https://4.dbt.io/api';

	/**
	 * Seconds all of this source's calls may take together, and any one call.
	 */
	const TOTAL_SECONDS = 12.0;
	const CALL_SECONDS  = 5.0;

	/**
	 * Seconds for all calls together.
	 *
	 * @var float
	 */
	private $total;

	/**
	 * When the first call started (microtime), or null.
	 *
	 * @var float|null
	 */
	private $started = null;

	/**
	 * One source serves one playlist lookup.
	 *
	 * @param float $total Seconds for all calls together.
	 */
	public function __construct( $total = self::TOTAL_SECONDS ) {
		$this->total = (float) $total;
	}

	/**
	 * One chapter's signed link and verse starts.
	 *
	 * @param array  $edition Edition entry.
	 * @param string $usfm    Book code.
	 * @param int    $chapter Chapter.
	 * @return array|WP_Error
	 */
	public function chapter( array $edition, $usfm, $chapter ) {
		$path  = rawurlencode( $edition['fileset'] ) . '/' . rawurlencode( $usfm ) . '/' . (int) $chapter;
		$files = $this->get( '/bibles/filesets/' . $path );
		if ( is_wp_error( $files ) ) {
			return $files;
		}
		$url = $files['data'][0]['path'] ?? '';
		if ( ! is_string( $url ) || 0 !== strpos( $url, 'https://' ) ) {
			return $this->failed();
		}
		$times = $this->get( '/timestamps/' . $path );
		if ( is_wp_error( $times ) ) {
			return $times;
		}
		$verses = array();
		foreach ( (array) ( $times['data'] ?? array() ) as $row ) {
			$verse = (int) ( $row['verse_start'] ?? 0 );
			if ( $verse > 0 && is_numeric( $row['timestamp'] ?? null ) ) {
				$verses[ $verse ] = (float) $row['timestamp'];
			}
		}
		return array(
			'url'    => $url,
			'verses' => $verses,
		);
	}

	/**
	 * The recording's copyright notice.
	 *
	 * @param array $edition Edition entry.
	 * @return string|WP_Error
	 */
	public function copyright( array $edition ) {
		$body = $this->get(
			'/bibles/filesets/' . rawurlencode( $edition['fileset'] ) . '/copyright',
			array(
				'iso'  => 'eng',
				'type' => 'audio',
			)
		);
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$text = $body['copyright']['copyright'] ?? '';
		return is_string( $text ) ? $text : $this->failed();
	}

	/**
	 * One read-only API call.
	 *
	 * @param string $path  Path under the API base.
	 * @param array  $query Extra query arguments.
	 * @return array|WP_Error
	 */
	private function get( $path, $query = array() ) {
		$key = jlife_scripture_audio_key();
		if ( '' === $key ) {
			return $this->failed();
		}
		$this->started = $this->started ?? microtime( true );
		$left          = $this->total - ( microtime( true ) - $this->started );
		if ( $left < 1 ) { // WordPress's HTTP client waits at least a second.
			return $this->failed();
		}
		$query['v']   = '4';
		$query['key'] = rawurlencode( $key );
		$response     = wp_remote_get(
			add_query_arg( $query, self::BASE . $path ),
			array(
				'timeout'     => min( self::CALL_SECONDS, $left ),
				'redirection' => 0,
				'headers'     => array( 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return $this->failed();
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		return is_array( $body ) ? $body : $this->failed();
	}

	/**
	 * The one error this source returns: no detail, so nothing can leak.
	 *
	 * @return WP_Error
	 */
	private function failed() {
		return new WP_Error( 'jlife_scripture_audio_unavailable', __( 'Audio is not available right now.', 'jlife-scripture' ) );
	}
}
