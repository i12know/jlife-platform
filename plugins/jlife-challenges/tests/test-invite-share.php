<?php
/**
 * Invite reveal share button (#330 PR 1a).
 *
 * @package jlife-challenges
 */

/**
 * Invite share tests.
 */
class Test_Invite_Share extends Jlife_Challenges_TestCase {

	/**
	 * Locale filter callback.
	 *
	 * @var callable|null
	 */
	private $force = null;

	/**
	 * Tear down: back to English.
	 */
	public function tear_down() {
		if ( $this->force ) {
			remove_filter( 'determine_locale', $this->force, 99 );
		}
		unload_textdomain( 'jlife-challenges', true );
		parent::tear_down();
	}

	/**
	 * Render in Vietnamese.
	 */
	private function go_vietnamese() {
		$this->force = static fn() => 'vi';
		add_filter( 'determine_locale', $this->force, 99 );
		add_filter(
			'lang_dir_for_domain',
			static fn( $path, $domain ) => 'jlife-challenges' === $domain ? dirname( __DIR__ ) . '/languages/' : $path,
			10,
			2
		);
		unload_textdomain( 'jlife-challenges', true );
	}

	/**
	 * The share button is hidden until JS and carries the text and link.
	 */
	public function test_share_button_and_data_attributes() {
		$html = jlife_challenges_invite_reveal_html( 'Friends', 'ABCDEFGH' );
		$this->assertMatchesRegularExpression( '#<button[^>]*data-share-text="[^"]*Friends[^"]*ABCDEFGH"[^>]*data-share-url="[^"]*/join/\?code=ABCDEFGH"[^>]*hidden>Invite someone</button>#', $html );
		$this->assertStringContainsString( 'invite.js?v=5', $html );
		$this->assertStringNotContainsString( 'The invitation code works', $html, 'no promise without a stored expiry' );
		$this->assertStringContainsString( 'This is the only time we show the invitation code.', $html );
	}

	/**
	 * Quotes and tags in a group name cannot break out of attributes or text.
	 */
	public function test_group_name_is_escaped() {
		$name = '"><script>alert(1)</script> O\'Neil';
		$html = jlife_challenges_invite_reveal_html( $name, 'ABCDEFGH' );
		$this->assertStringNotContainsString( '<script>alert', $html );
		$this->assertStringNotContainsString( 'data-share-text=""><', $html );
		$this->assertSame( 1, preg_match( '#data-share-text="([^"]*)"#', $html, $m ) );
		$this->assertStringContainsString( '&quot;&gt;&lt;script&gt;', $m[1] );
		$this->assertStringContainsString( '<h2>Invite people to &quot;&gt;&lt;script&gt;', $html );
	}

	/**
	 * A member with no shareable invitation gets a note to copy (#443): visible text and a
	 * button that script reveals, with only the group's name in it, escaped.
	 */
	public function test_ask_block_for_member_without_an_invitation() {
		$html = jlife_challenges_invite_ask_html( '"><b>Ours' );
		$this->assertStringNotContainsString( '<b>Ours', $html );
		$this->assertStringContainsString( 'You can send them this message:', $html );
		$this->assertStringContainsString( 'class="jl-ask-note"', $html );
		$this->assertSame( 1, preg_match( '#<button[^>]*data-copy="([^"]*)"[^>]*hidden>Copy a message asking for the invitation</button>#', $html, $m ) );
		$this->assertStringContainsString( 'Could you send me the invitation link for our group &quot;&quot;&gt;&lt;b&gt;', $m[1] );
		$this->assertStringNotContainsString( '/join/', $html, 'no link' );
		$this->assertStringNotContainsString( 'data-share-url', $html );
		$this->assertStringContainsString( 'id="jl-copied"', $html );
		$this->assertStringContainsString( 'invite.js?v=5', $html );
	}

	/**
	 * A group name is free text: one that holds a join link, a code or a web address never reaches
	 * the note a member copies, in the visible text or in the copied value (#443 review).
	 */
	public function test_ask_note_never_carries_a_link_or_code_from_the_group_name() {
		$names = array(
			'Join https://latoc.example.test/join/?code=ABCD2345 now',
			'/join/?code=ABCD2345',
			'ABCD2345',
			'abcd 2345 wxyz',
			'code=ABCD2345',
			'www.example.test',
			'visit example.test today',
			'&#47;join&#47;?code=ABCD2345', // Entity-encoded slashes.
			'&amp;#47;join&amp;#47;?code=ABCD2345', // Double-encoded.
			'&sol;join&sol;?code&equals;ABCD2345', // Named entities.
			'name＠example．test', // Fullwidth @ and full stop.
			'ｃｏｄｅ＝ＡＢＣＤ２３４５', // Fullwidth letters, digits and equals sign.
			'ＡＢＣＤ２３４５', // Fullwidth code.
		);
		foreach ( $names as $name ) {
			$html = jlife_challenges_invite_ask_html( $name );
			$this->assertSame( 1, preg_match( '#data-copy="([^"]*)"#', $html, $m ), $name );
			$this->assertSame( 'Could you send me the invitation link for our group? I would like to invite someone.', $m[1], $name );
			$this->assertStringContainsString( '>Could you send me the invitation link for our group? I would like to invite someone.</p>', $html, $name );
			$this->assertStringNotContainsString( 'ABCD', $html, $name );
			$this->assertStringNotContainsString( 'example.test', $html, $name );
			$this->assertStringNotContainsString( '/join', $html, $name );
			$this->assertStringNotContainsString( '&#47', $html, $name );
			$this->assertStringNotContainsString( '&sol', $html, $name );
		}
		// Ordinary names, also in Vietnamese and with digits, keep their place in the note.
		foreach ( array( 'Friends', 'Nhóm Gia Đình 2026', 'Group 7' ) as $name ) {
			$this->assertStringContainsString( 'for our group &quot;' . $name . '&quot;?', jlife_challenges_invite_ask_html( $name ), $name );
		}
	}

	/**
	 * The copy button says what to do when the browser cannot copy, and selects the message (#443 review).
	 */
	public function test_ask_block_has_a_manual_copy_fallback() {
		$html = jlife_challenges_invite_ask_html( 'Friends' );
		$this->assertStringContainsString( 'id="jl-ask-note"', $html );
		$this->assertStringContainsString( 'data-select="jl-ask-note"', $html );
		$this->assertStringContainsString( 'data-fail="Copying did not work. The message is selected: copy it, then paste it in a message to the group starter or an organizer."', $html );
		$js = (string) file_get_contents( dirname( __DIR__ ) . '/assets/invite.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads a local asset in a test.
		$this->assertStringContainsString( "getAttribute('data-fail')", $js );
		$this->assertMatchesRegularExpression( '/\}\s*else\s*\{\s*fail\(\);/', $js, 'no Clipboard API: the same fallback' );
		$this->go_vietnamese();
		$vi = jlife_challenges_invite_ask_html( 'Friends' );
		$this->assertStringContainsString( 'data-fail="Không sao chép được.', $vi );
		$this->assertStringNotContainsString( 'Copying did not work', $vi );
		$this->assertStringContainsString( 'Bạn có thể gửi cho mình liên kết mời vào nhóm của chúng ta', jlife_challenges_invite_ask_html( 'ABCD2345' ) );
	}

	/**
	 * The same block in Vietnamese: every string translated, none left in English.
	 */
	public function test_ask_block_in_vietnamese() {
		$this->go_vietnamese();
		$html = jlife_challenges_invite_ask_html( 'Nhóm Một' );
		$this->assertStringContainsString( 'Bạn có thể gửi họ tin nhắn này:', $html );
		$this->assertStringContainsString( 'Bạn có thể gửi cho mình liên kết mời vào nhóm &quot;Nhóm Một&quot; được không?', $html );
		$this->assertStringContainsString( 'Sao chép tin nhắn xin lời mời', $html );
		$this->assertStringContainsString( 'data-done="Đã sao chép. Hãy dán vào tin nhắn gửi người lập nhóm hoặc ban tổ chức."', $html );
		$this->assertStringNotContainsString( 'Could you send', $html );
		$this->assertStringNotContainsString( 'Copy a message', $html );
	}

	/**
	 * Vietnamese gets Vietnamese share text and the lang=vi link.
	 */
	public function test_vietnamese_share_text_and_link() {
		$this->go_vietnamese();
		$html = jlife_challenges_invite_reveal_html( 'Nhóm Bạn', 'ABCDEFGH' );
		$this->assertStringContainsString( 'Mời bạn tham gia nhóm', $html );
		$this->assertStringContainsString( 'Mã tự mời nhóm (gồm chữ cái và chữ số): ABCDEFGH', $html );
		$this->assertStringContainsString( 'Mời thêm người', $html );
		$this->assertMatchesRegularExpression( '#data-share-url="[^"]*lang=vi#', $html );
	}

	/**
	 * Without JavaScript the code and link are still plain text.
	 */
	public function test_markup_works_without_js() {
		$html = jlife_challenges_invite_reveal_html( 'Friends', 'ABCDEFGH' );
		$this->assertStringContainsString( '<p class="jl-code"', $html );
		$this->assertStringContainsString( '>ABCDEFGH</p>', $html );
		$this->assertMatchesRegularExpression( '#<p class="jl-link"[^>]*>[^<]*/join/\?code=ABCDEFGH</p>#', $html );
		$this->assertSame( 3, substr_count( $html, ' hidden>' ), 'share and two copy buttons, all hidden' );
	}

	/**
	 * The validity line says what is stored: "while this Marathon is open" only for a code that
	 * lasts through the campaign's last day (campaign timezone), otherwise the code's own last day.
	 */
	public function test_validity_line_follows_the_stored_expiry() {
		global $wpdb;
		$t        = jlife_challenges_table( 'groups' );
		$campaign = $this->campaign_row();
		$g        = jlife_challenges_create_group( $this->u['organizer'], $this->campaign, 'Valid line', 30 );
		$end      = ( new DateTimeImmutable( $campaign['end_date'] . ' 23:59:59', new DateTimeZone( $campaign['timezone'] ) ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );

		$wpdb->update( $t, array( 'invite_expires' => $end ), array( 'id' => $g['id'] ) ); // phpcs:ignore WordPress.DB
		$html = jlife_challenges_invite_reveal_html( 'Friends', $g['invite_code'], $g['id'] );
		$this->assertStringContainsString( 'The invitation code works while this Marathon is open, through ' . jlife_challenges_format_date( $campaign['end_date'] ) . '.', $html );

		// A shorter code (e.g. the old 60-day default, or an organizer's explicit days): its own last full day, no Marathon promise.
		$short = ( new DateTimeImmutable( '2027-01-10 17:23:00', new DateTimeZone( $campaign['timezone'] ) ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		$wpdb->update( $t, array( 'invite_expires' => $short ), array( 'id' => $g['id'] ) ); // phpcs:ignore WordPress.DB
		$html = jlife_challenges_invite_reveal_html( 'Friends', $g['invite_code'], $g['id'] );
		$this->assertStringNotContainsString( 'while this Marathon is open', $html );
		$this->assertStringContainsString( 'The invitation code works through ' . jlife_challenges_format_date( '2027-01-09' ) . '.', $html, 'a code ending mid-day works through the day before' );

		// No expiry stored: no line at all.
		$wpdb->update( $t, array( 'invite_expires' => null ), array( 'id' => $g['id'] ) ); // phpcs:ignore WordPress.DB
		$this->assertStringNotContainsString( 'The invitation code works', jlife_challenges_invite_reveal_html( 'Friends', $g['invite_code'], $g['id'] ) );
	}

	/**
	 * Vietnamese validity line.
	 */
	public function test_vietnamese_validity_line() {
		global $wpdb;
		$campaign = $this->campaign_row();
		$g        = jlife_challenges_create_group( $this->u['organizer'], $this->campaign, 'Nhóm', 30 );
		$end      = ( new DateTimeImmutable( $campaign['end_date'] . ' 23:59:59', new DateTimeZone( $campaign['timezone'] ) ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		$wpdb->update( jlife_challenges_table( 'groups' ), array( 'invite_expires' => $end ), array( 'id' => $g['id'] ) ); // phpcs:ignore WordPress.DB
		$this->go_vietnamese();
		$this->assertStringContainsString( 'Mã tự mời này dùng được trong suốt Marathon này, đến hết ngày', jlife_challenges_invite_reveal_html( 'Nhóm', $g['invite_code'], $g['id'] ) );
	}
}
