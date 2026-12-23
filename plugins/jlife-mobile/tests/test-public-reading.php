<?php
/**
 * Public projection checks.
 *
 * @package jlife-mobile
 */

/** The anonymous route must not depend on participant state. */
class Test_Mobile_Public_Reading extends Jlife_Mobile_TestCase {
	/** No registration, disclosure in discovery, or direct dispatch when disabled. */
	public function test_public_reading_off_by_default() {
		$this->assertFalse( jlife_mobile_public_reading_enabled() );
		$this->assertArrayNotHasKey( '/jlife-mobile/v1/public-reading', $this->reset_server()->get_routes() );
		$this->assertSame( 404, $this->api( 'GET', 'public-reading' )->get_status() );
		$this->assertNotContains( 'public_reading', $this->api( 'GET', 'meta' )->get_data()['capabilities'] );
		$this->assertArrayNotHasKey( 'public_reading', $this->api( 'GET', 'meta' )->get_data()['capability_versions'] );
	}

	/**
	 * Check both languages and all database queries during dispatch.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_public_projection() {
		global $wpdb;
		define( 'JLIFE_MOBILE_PUBLIC_READING_ENABLED', true );
		$this->reset_server();
		$this->assertSame( 1, $this->api( 'GET', 'meta' )->get_data()['capability_versions']['public_reading'] );
		$plan = 'rpl-life-and-teachings-of-jesus-2026';
		$post = jlife_studies_find_reading_day( $plan, 'd001' );
		jlife_challenges_register_devotional();
		$this->set_now( '2026-12-20 18:00:00' );
		foreach ( array( 'en', 'vi' ) as $lang ) {
			$id = wp_insert_post(
				array(
					'post_type'    => JLIFE_DEVOTIONAL_CPT,
					'post_status'  => 'publish',
					'post_title'   => 'QA ' . $lang,
					'post_content' => '<!-- wp:group --><div><!-- wp:paragraph --><p>Fixture ' . $lang . '</p><!-- /wp:paragraph -->'
						. '<!-- wp:avatar --><span>Dynamic block fallback</span><!-- /wp:avatar --></div><!-- /wp:group -->'
						. '<section class="jl-reflection-questions"><p>Fixture question?</p></section>',
				)
			);
			update_post_meta( $id, '_jlife_dev_plan', $plan );
			update_post_meta( $id, '_jlife_dev_day', 'd001' );
			update_post_meta( $id, '_jlife_dev_lang', $lang );
			$args    = array(
				'plan'    => $plan,
				'day_key' => 'd001',
				'lang'    => $lang,
			);
			$queries = array();
			$record  = static function ( $sql ) use ( &$queries ) {
				$queries[] = $sql;
				return $sql;
			};
			wp_cache_flush();
			$render_calls = 0;
			$count_render = static function ( $value ) use ( &$render_calls ) {
				++$render_calls;
				return $value;
			};
			add_filter( 'pre_render_block', $count_render );
			add_filter( 'query', $record );
			try {
				$response = $this->api( 'GET', 'public-reading', $args );
			} finally {
				remove_filter( 'query', $record );
				remove_filter( 'pre_render_block', $count_render );
			}
			$this->assertSame( 200, $response->get_status() );
			$data = $response->get_data();
			$view = jlife_challenges_public_reading_view( $post, $lang );
			$this->assertSame( 0, $render_calls );
			$this->assertStringContainsString( '<p>Fixture ' . $lang . '</p>', $data['devotional_html'] );
			$this->assertStringContainsString( 'Fixture question?', $data['devotional_html'] );
			$this->assertStringNotContainsString( 'Dynamic block fallback', $data['devotional_html'] );
			$this->assertSame( array( 'Luke 1:1-4', 'John 1:1-18' ), $data['references'] );
			$this->assertSame( "Bumble's gleaning", $data['devotional_credit'] );
			$this->assertSame( $view['reading']['day']['title'], $data['title'] );
			$this->assertSame( $lang, $data['language'] );
			$this->assertSame( array( 'day_key', 'date', 'language', 'title', 'references', 'reading_url', 'source', 'devotional_html', 'devotional_credit' ), array_keys( $data ) );
			$this->assertSame( $data, $this->api( 'GET', 'public-reading', $args, 'ignored' )->get_data() );
			$this->assertNotEmpty( $queries );
			foreach ( $queries as $sql ) {
				$this->assertMatchesRegularExpression( '/^\s*SELECT\b/i', $sql );
			}
			foreach ( array( $wpdb->users, $wpdb->usermeta, jlife_challenges_table( 'enrollments' ), jlife_challenges_table( 'soap_entries' ), jlife_challenges_table( 'soap_revisions' ), jlife_challenges_table( 'score_ledger' ), jlife_challenges_table( 'groups' ), jlife_challenges_table( 'group_members' ), jlife_challenges_table( 'group_shares' ) ) as $table ) {
				$this->assertStringNotContainsString( $table, implode( "\n", $queries ) );
			}
		}
		$this->set_now( '2027-04-10 18:00:00' );
		foreach ( array( 'en', 'vi' ) as $lang ) {
			$args['lang'] = $lang;
			$past         = $this->api( 'GET', 'public-reading', $args );
			$this->assertSame( 200, $past->get_status() );
			$this->assertSame( 'd001', $past->get_data()['day_key'] );
			$this->assertStringContainsString( 'Fixture ' . $lang, $past->get_data()['devotional_html'] );
			$this->assertSame( "Bumble's gleaning", $past->get_data()['devotional_credit'] );
		}
		$missing            = $args;
		$missing['day_key'] = 'd099';
		$this->assertSame( 404, $this->api( 'GET', 'public-reading', $missing )->get_status() );
		$empty            = $args;
		$empty['day_key'] = 'd038';
		$closed           = $this->api( 'GET', 'public-reading', $empty );
		$this->assertSame( 200, $closed->get_status() );
		$this->assertSame( '', $closed->get_data()['devotional_html'] );
		$this->assertSame( '', $closed->get_data()['devotional_credit'] );
		wp_update_post(
			array(
				'ID'            => $post->ID,
				'post_password' => 'fixture',
			)
		);
		$this->assertSame( 404, $this->api( 'GET', 'public-reading', $args )->get_status() );
		wp_update_post(
			array(
				'ID'            => $post->ID,
				'post_password' => '',
				'post_status'   => 'draft',
			)
		);
		$this->assertSame( 404, $this->api( 'GET', 'public-reading', $args )->get_status() );
	}
}
