<?php
/**
 * Appearance: Light, Dark or System (#420).
 *
 * @package jlife-challenges
 */

/**
 * The setting lives only in My Marathon > Settings, the choice stays in the browser,
 * and every screen applies it before the first paint.
 */
class Test_Appearance extends Jlife_Challenges_TestCase {

	/**
	 * The plugin's stylesheet.
	 *
	 * @return string
	 */
	private function css() {
		return (string) file_get_contents( dirname( __DIR__ ) . '/assets/screens.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- own stylesheet.
	}

	/**
	 * The head script reads only the one key and only accepts light or dark.
	 */
	public function test_head_script_is_static_and_strict() {
		$script = jlife_challenges_appearance_head_script();
		$this->assertSame( 'jlife-appearance', JLIFE_CHALLENGES_APPEARANCE_KEY );
		$this->assertStringStartsWith( '<script>try{', $script );
		$this->assertStringEndsWith( '}catch(e){}</script>', $script );
		$this->assertStringContainsString( 'localStorage.getItem("jlife-appearance")', $script );
		$this->assertStringContainsString( 't==="light"||t==="dark"', $script );
		$this->assertStringContainsString( 'document.documentElement.setAttribute("data-theme",t)', $script );
		$this->assertStringNotContainsString( 'setItem', $script, 'the head only reads' );
	}

	/**
	 * Every signed-in screen carries the script once, in the head, before the stylesheet.
	 */
	public function test_every_signed_in_screen_applies_the_choice_before_the_stylesheet() {
		wp_set_current_user( $this->u['a'] );
		$script = jlife_challenges_appearance_head_script();
		foreach ( array( 'today', 'group', 'marathon', '' ) as $active ) {
			$html = jlife_challenges_page_html( 'X', '<p>x</p>', $active );
			$this->assertSame( 1, substr_count( $html, $script ), $active );
			$this->assertLessThan( strpos( $html, 'screens.css?v=' ), strpos( $html, $script ), $active . ': before the stylesheet' );
			$this->assertLessThan( strpos( $html, '</head>' ), strpos( $html, $script ), $active . ': in the head' );
		}
	}

	/**
	 * The public reading page and the unsubscribe page stay script-free and follow the device (System).
	 */
	public function test_public_pages_stay_script_free() {
		foreach ( array( 0, $this->u['a'] ) as $viewer ) {
			wp_set_current_user( $viewer );
			$html = jlife_challenges_page_html( 'X', '<p>x</p>', 'public' );
			$this->assertStringNotContainsString( '<script', $html, "viewer {$viewer}" );
			$this->assertStringNotContainsString( 'data-theme', $html );
			$this->assertStringContainsString( 'screens.css?v=', $html, 'the same stylesheet, so System still applies' );
		}
		$src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/reminders.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- own source.
		$this->assertStringNotContainsString( 'jlife_challenges_appearance_head_script', $src, 'the unsubscribe page prints no head script' );
	}

	/**
	 * System follows the device unless data-theme says otherwise; both explicit themes set color-scheme.
	 */
	public function test_palette_follows_device_unless_overridden() {
		$css  = $this->css();
		$dark = '--ink:#ececec;--muted:#a8a8a8;--line:#3c3c3c;--bg:#151515;--soft:#222;--accent:#8ab4f8;--ok:#81c995;--okbg:#1e3324;--late:#bcaaa4;--draft:#fdd663;--err:#f2b8b5';
		$this->assertStringContainsString( ':root{color-scheme:light dark;--ink:#1d1d1f;', $css );
		$this->assertStringContainsString( '@media (prefers-color-scheme:dark){:root:not([data-theme=light]){' . $dark . '}}', $css );
		$this->assertStringContainsString( ':root[data-theme=dark]{color-scheme:dark;' . $dark . '}', $css );
		$this->assertStringContainsString( ':root[data-theme=light]{color-scheme:light}', $css );
		$this->assertSame( 1, substr_count( $css, 'prefers-color-scheme' ), 'one device rule' );
		$this->assertSame( 2, substr_count( $css, $dark ), 'one dark palette for the device and one for the choice' );
	}

	/**
	 * Settings > Appearance: after Language and before the reading email, three radios with System checked,
	 * hidden until the script runs, nothing posted to the server.
	 */
	public function test_setting_sits_under_language_in_settings() {
		update_option( 'jlife_reminders_mode', 'live' );
		$html = jlife_challenges_render_reminder_settings( $this->u['a'], $this->campaign );
		$this->assertStringStartsWith( '<details class="jl-settings">', $html );
		$this->assertSame( 1, substr_count( $html, '<section class="jl-reminders jl-appearance"' ) );
		$language   = (int) strpos( $html, 'class="jl-reminders jl-language"' );
		$appearance = (int) strpos( $html, 'class="jl-reminders jl-appearance"' );
		$email      = (int) strpos( $html, '<section class="jl-reminders"><h2>Daily reading email</h2>' );
		$this->assertGreaterThan( $language, $appearance );
		$this->assertGreaterThan( $appearance, $email );
		$section = jlife_challenges_render_appearance_setting();
		$this->assertStringContainsString( ' hidden><fieldset><legend>Appearance</legend>', $section );
		$this->assertSame( 3, substr_count( $section, 'type="radio" name="jl_appearance"' ) );
		$this->assertSame( 1, substr_count( $section, "checked='checked'" ) );
		$this->assertStringContainsString( 'value="system"' . " checked='checked'" . '> System (same as this device)</label>', $section );
		$this->assertStringContainsString( 'value="light"> Light</label>', $section );
		$this->assertStringContainsString( 'value="dark"> Dark</label>', $section );
		$this->assertStringContainsString( 'role="status" aria-live="polite"', $section );
		$this->assertStringNotContainsString( '<form', $section, 'no server save' );
		$this->assertStringNotContainsString( 'nonce', $section );
	}

	/**
	 * Only My Marathon loads appearance.js; no other screen offers the control.
	 */
	public function test_only_my_marathon_has_the_control() {
		wp_set_current_user( $this->u['a'] );
		$marathon = jlife_challenges_page_html( 'My Marathon', '<p>x</p>', 'marathon', array( 'language', 'reminder', 'bible', 'appearance' ) );
		$this->assertStringContainsString( 'assets/appearance.js?v=1"', $marathon );
		foreach ( array( 'today', 'group', 'public' ) as $active ) {
			$this->assertStringNotContainsString( 'appearance.js', jlife_challenges_page_html( 'X', '<p>x</p>', $active ), $active );
		}
		$src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/screens.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- own source.
		$this->assertSame( 2, substr_count( $src, "'appearance'" ), 'its version entry and the one screen that asks for it' );
		$this->assertStringContainsString( "'marathon', array( 'language', 'reminder', 'bible', 'appearance' ) );", $src );
	}

	/**
	 * The choice never reaches the server: no option, meta, REST route or audit in the feature.
	 */
	public function test_nothing_is_stored_on_the_server() {
		$src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/appearance.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- own source.
		foreach ( array( 'update_user_meta', 'update_option', 'register_rest_route', 'jlife_challenges_audit', '$_POST', '$wpdb' ) as $needle ) {
			$this->assertStringNotContainsString( $needle, $src, $needle );
		}
	}

	/**
	 * The Vietnamese draft covers the new strings.
	 */
	public function test_vietnamese_strings() {
		$catalog = include dirname( __DIR__ ) . '/languages/jlife-challenges-vi.l10n.php';
		foreach ( array(
			'Appearance'                                => 'Giao diện',
			'System (same as this device)'              => 'Hệ thống (giống thiết bị này)',
			'Light'                                     => 'Sáng',
			'Dark'                                      => 'Tối',
			'Kept only in this browser on this device.' => 'Chỉ lưu trong trình duyệt này trên thiết bị này.',
			'Saved.'                                    => 'Đã lưu.',
		) as $en => $vi ) {
			$this->assertSame( $vi, $catalog['messages'][ $en ] ?? null, $en );
		}
	}
}
