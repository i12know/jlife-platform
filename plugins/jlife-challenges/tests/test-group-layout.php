<?php
/**
 * Responsive group layout keeps the existing gated content intact (#315 PR B).
 *
 * @package jlife-challenges
 */

/**
 * Layout-only regression checks.
 */
class Test_Group_Layout extends Jlife_Challenges_TestCase {

	/**
	 * The feed and all forms remain single copies in their original source order.
	 */
	public function test_phone_source_order_and_controls_are_unchanged() {
		$a = $this->u['a'];
		wp_set_current_user( $a );
		jlife_challenges_save_and_share( $a, $this->campaign, 'd001', $this->soap( 'Layout post A' ), array( $this->g['g1'] ) );
		foreach ( array( false, true ) as $two_groups ) {
			if ( $two_groups ) {
				$this->assertIsInt( jlife_challenges_enroll( $this->u['organizer'], $a, $this->g['g2'] ) );
			}
			$this->assertTrue( jlife_challenges_record_roster_agreement( $a, JLIFE_CHALLENGES_ROSTER_VERSION ) );
			$view              = jlife_challenges_group_view( $a, $this->g['g1'] );
			$view['can_start'] = true; // Exercise the existing form renderer without changing permissions.
			$view['role']      = 'starter';
			$invite            = jlife_challenges_group_invite_html( $view );
			$body              = jlife_challenges_group_body( $view, 'Join error', 'Synthetic joined group', array( 'notice' => 'Synthetic notice' ) );
			$picker            = '';
			$this->assertNotSame( '', $invite );
			if ( $two_groups ) {
				$picker = '<nav class="jl-chips" aria-label="Your groups">';
				foreach ( $view['groups'] as $group ) {
					$picker .= '<a class="jl-chip" href="' . esc_url( add_query_arg( 'g', (int) $group['id'], home_url( '/group/' ) ) ) . '"' . ( $group['selected'] ? ' aria-current="page"' : '' ) . '>' . esc_html( $group['name'] ) . '</a>';
				}
				$picker .= '</nav>';
			}
			$jumps    = count( $view['groups'] ) < jlife_challenges_max_groups() ? '<p class="jl-group-jumps"><a href="#jl-start-group">Start a group</a> · <a href="#jl-join-group">Join with an invitation code</a></p>' : '';
			$expected = '<h1>My Group</h1>' . $jumps . '<p class="jl-ok" role="status">You joined Synthetic joined group. Entries you saved before joining stay private unless you share them.</p><p class="jl-err" role="alert">Synthetic notice</p>'
				. $picker . jlife_challenges_group_head_html( $view, true )
				. '<p>What members chose to share from their daily reading. Only this group can see this. Points are personal and never shown here.</p>'
				. jlife_challenges_group_days_html( $view['posts'] )
				. jlife_challenges_group_controls( $view, $invite )
				. jlife_challenges_join_prompt( 'Join error' ) . jlife_challenges_start_form();
			$plain    = str_replace( array( '<div class="jl-group-layout"><div class="jl-group-main">', '</div><div class="jl-group-side">' ), '', substr( $body, 0, -12 ) );
			// The start form generates a fresh anti-replay token on each render; compare everything except its random value.
			$token = '/(name="jl_start_token" value=")[^"]+/';
			$this->assertSame( preg_replace( $token, '$1TOKEN', $expected ), preg_replace( $token, '$1TOKEN', $plain ), 'removing only wrappers recovers the complete previous phone document, including fields, labels and aria links' );
			$this->assertSame( 1, substr_count( $body, 'class="jl-group-layout"' ) );
			$dom = new DOMDocument();
			@$dom->loadHTML( $body ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- HTML5 elements in the fragment.
			$xpath = new DOMXPath( $dom );
			$this->assertSame( 1, $xpath->query( '//div[@class="jl-group-main"]//div[@class="jl-group-feed"]' )->length );
			$this->assertSame( $two_groups ? 1 : 0, $xpath->query( '//div[@class="jl-group-main"]//nav[@class="jl-chips"]' )->length );
			$line = array();
			foreach ( $xpath->query( '//div[@class="jl-group-main"]/div[@class="jl-group-head"]/*' ) as $element ) {
				$line[] = $element->nodeName; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM property.
			}
			$this->assertSame( array( 'details', 'a' ), $line, 'roster disclosure and separate invite icon' );
			$this->assertSame( 1, $xpath->query( '//details[@class="jl-group-roster" and not(@open)]/summary/span[@class="jl-group-name"]/following-sibling::span[@class="jl-member-count"]' )->length );
			$this->assertSame( 1, $xpath->query( '//div[@class="jl-group-side"]/section[@class="jl-manage"]' )->length );
			$this->assertSame( 2, $xpath->query( '//div[@class="jl-group-side"]//form' )->length );
			$this->assertSame( 0, $xpath->query( '//div[@class="jl-group-main"]//form[not(@class="jl-roster-controls")]' )->length, 'own post has no report or reply form in this fixture' );
			$ids = array();
			foreach ( $xpath->query( '//*[@id]' ) as $element ) {
				$ids[] = $element->getAttribute( 'id' );
			}
			$this->assertSame( $ids, array_values( array_unique( $ids ) ), 'no duplicated IDs' );
			$this->assertSame( 1, $xpath->query( '//article' )->length );
		}
	}

	/**
	 * Membership remains the authority for what reaches the wrapped page.
	 */
	public function test_wrapped_feed_contains_no_other_group_post() {
		jlife_challenges_save_and_share( $this->u['b'], $this->campaign, 'd001', $this->soap( 'GROUP_A_ONLY' ), array( $this->g['g1'] ) );
		jlife_challenges_save_and_share( $this->u['c'], $this->campaign, 'd001', $this->soap( 'GROUP_B_SECRET' ), array( $this->g['g2'] ) );
		$html = jlife_challenges_group_body( jlife_challenges_group_view( $this->u['a'], $this->g['g1'] ) );
		$this->assertStringContainsString( 'jl-group-layout', $html );
		$this->assertStringContainsString( 'GROUP_A_ONLY', $html );
		$this->assertStringNotContainsString( 'GROUP_B_SECRET', $html );
	}

	/**
	 * Early-return states, confirmations and My shares retain their narrow shell.
	 */
	public function test_short_states_and_share_have_no_wrapper() {
		$solo = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		jlife_challenges_enroll_solo( $solo, $this->campaign, 'adult' );
		foreach ( array(
			jlife_challenges_group_view( $solo ),
			jlife_challenges_group_view( $this->u['outsider'] ),
			jlife_challenges_group_view( $this->u['a'], $this->g['g2'] ),
		) as $view ) {
			$this->assertNotSame( 'ok', $view['state'] );
			$this->assertStringNotContainsString( 'jl-group-layout', jlife_challenges_group_body( $view ) );
		}
		$share = jlife_challenges_share_view( $this->u['a'], 'd001' );
		$this->assertStringNotContainsString( 'jl-group-layout', jlife_challenges_share_body( $share ) );
		$view = jlife_challenges_group_view( $this->u['a'], $this->g['g1'] );
		foreach ( array( 'leave', 'reset' ) as $what ) {
			$this->assertStringNotContainsString( 'jl-group-layout', jlife_challenges_group_confirm( $view, $what ) );
		}
	}

	/**
	 * The name line (#372): only the name gives way, the icon is a 44px (2.75rem) target, and the line may wrap
	 * rather than scroll sideways.
	 */
	public function test_group_name_line_css() {
		$css = (string) file_get_contents( dirname( __DIR__ ) . '/assets/screens.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- own stylesheet.
		foreach ( array(
			'.jl-group-head{display:grid;grid-template-columns:minmax(0,max-content) auto;',
			'.jl-group-name{min-width:0;overflow:hidden;',
			'.jl-group-roster[open]>summary{display:flex;flex-wrap:wrap}',
			'text-overflow:ellipsis;white-space:nowrap;',
			'.jl-group-roster[open] .jl-group-name{white-space:normal;overflow-wrap:anywhere}',
			'.jl-group-roster>summary:focus-visible',
			'@media (max-width:16em){.jl-group-head{grid-template-columns:minmax(0,1fr)}',
			'.jl-invite-icon{flex:none;display:inline-flex;align-items:center;justify-content:center;width:2.75rem;height:2.75rem;',
			'.jl-invite [data-share-url][hidden]{display:none}',
		) as $rule ) {
			$this->assertStringContainsString( $rule, $css );
		}
	}

	/**
	 * The open roster's width (#394) follows a class that roster.js sets at load and on every toggle, so it does not rely on
	 * :has() invalidation (iPhone Safari left the column at its closed width). The :has() rule stays as a fallback.
	 */
	public function test_roster_width_follows_class_not_only_has() {
		$css = (string) file_get_contents( dirname( __DIR__ ) . '/assets/screens.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- own stylesheet.
		$js  = (string) file_get_contents( dirname( __DIR__ ) . '/assets/roster.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- own script.
		$this->assertStringContainsString( '.jl-group-head:where(:has(>.jl-group-roster[open] form)){grid-template-columns:minmax(0,1fr) auto;justify-content:stretch}', $css, 'fallback kept' );
		$this->assertStringContainsString( '.jl-group-head:where(.is-roster-open){grid-template-columns:minmax(0,1fr) auto;justify-content:stretch}', $css );
		$this->assertLessThan( (int) strpos( $css, '@media (max-width:16em){.jl-group-head' ), (int) strpos( $css, '.is-roster-open' ), 'the narrow-screen single column still comes later and wins' );
		$this->assertStringContainsString( 'const head = details.parentElement;', $js );
		$this->assertStringContainsString( "head.classList.contains('jl-group-head')", $js );
		$this->assertStringContainsString( "classList.toggle('is-roster-open', details.open)", $js );
		$this->assertLessThan( (int) strpos( $js, 'window.fetch' ), (int) strpos( $js, "addEventListener('toggle', syncOpen)" ), 'the class works without fetch support' );
		$this->assertStringContainsString( "details.addEventListener('toggle', refresh)", $js, 'roster refresh unchanged' );
	}

	/**
	 * All group layout rules require a wide screen and the new wrapper.
	 */
	public function test_group_css_guards() {
		$css  = (string) file_get_contents( dirname( __DIR__ ) . '/assets/screens.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- own stylesheet.
		$tail = substr( $css, (int) strpos( $css, '/* My Group on larger screens (#315 PR B)' ) );
		$this->assertStringContainsString( 'main:has(.jl-group-layout){max-width:42rem}', $tail );
		$this->assertStringContainsString( 'main:has(.jl-group-layout){max-width:72rem}', $tail );
		$this->assertStringContainsString( 'max-width:44rem', $tail );
		$this->assertStringNotContainsString( 'sticky', $tail );
		$this->assertStringNotContainsString( '.jl-screen-group main{', $tail );
		$outer = preg_replace( '#/\*.*?\*/#s', '', $tail );
		$outer = preg_replace( '#@media \(min-width:[0-9.]+rem\)\{.*?\n\}#s', '', (string) $outer );
		$this->assertSame( '', trim( (string) $outer ) );
		preg_match_all( '/^\s*([^@{}]+)\{[^{}]*\}/m', $tail, $rules );
		foreach ( $rules[1] as $selectors ) {
			foreach ( explode( ',', trim( $selectors ) ) as $selector ) {
				$this->assertStringStartsWith( '.jl-screen-group ', $selector );
			}
		}
	}

	/**
	 * The roster consent controls (#422): a smaller label and a larger chevron, both still 44px targets, only inside
	 * .jl-roster-controls, and no second disclosure marker in Safari.
	 */
	public function test_roster_consent_label_and_chevron_css() {
		$css = (string) file_get_contents( dirname( __DIR__ ) . '/assets/screens.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- own stylesheet.
		$this->assertStringContainsString( '.jl-roster-controls .jl-button{margin:0;min-height:44px;padding:.4rem .55rem;font-size:.875rem;font-weight:500;line-height:1.35}', $css );
		$this->assertStringContainsString( '.jl-roster-controls summary{display:grid;place-items:center;min-width:44px;min-height:44px;', $css );
		$this->assertStringContainsString( 'color:var(--ink);list-style:none;font-size:1.5rem;line-height:1}', $css );
		$this->assertStringContainsString( '.jl-roster-controls summary::-webkit-details-marker{display:none}', $css );
		$this->assertStringContainsString( '.jl-button{display:block;width:100%;text-align:center;padding:.8rem 1rem;margin:.5rem 0;border-radius:.6rem;border:1px solid var(--line);background:var(--soft);color:var(--ink);font:inherit;font-weight:600;', $css, 'other buttons keep their size' );
		preg_match_all( '/^[^{}\n]*\{[^{}]*font-size:\.875rem;font-weight:500[^{}]*\}/m', $css, $small );
		$this->assertCount( 1, $small[0], 'the smaller label is scoped to one rule' );
		$this->assertStringStartsWith( '.jl-roster-controls .jl-button{', $small[0][0] );
	}

	/**
	 * The consent markup and wording are unchanged by #422: the same four choices and the chevron's accessible name.
	 */
	public function test_roster_consent_markup_unchanged() {
		$src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/share-screens.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- own source.
		$this->assertStringContainsString( "'<details><summary aria-label=\"' . esc_attr__( 'More roster visibility choices', 'jlife-challenges' ) . '\">▾</summary>'", $src );
		foreach ( array( 'agree_group', 'agree_site', 'remove_group', 'remove_site' ) as $choice ) {
			$this->assertSame( 1, substr_count( $src, 'value="' . $choice . '" class="jl-button"' ), $choice );
		}
	}

	/**
	 * #422 wording: owner-approved short labels, each still on its own choice, in EN and VI.
	 */
	public function test_roster_consent_labels_en_vi() {
		$src     = (string) file_get_contents( dirname( __DIR__ ) . '/includes/share-screens.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- own source.
		$catalog = include dirname( __DIR__ ) . '/languages/jlife-challenges-vi.l10n.php';
		$labels  = array(
			'agree_group'  => array( 'Show my name in this group', 'Đồng ý hiển thị tên trong nhóm này' ),
			'agree_site'   => array( 'Show my name in all my groups', 'Đồng ý hiển thị tên trong mọi nhóm' ),
			'remove_group' => array( 'Hide my name in this group', 'Ẩn tên tôi trong nhóm này' ),
			'remove_site'  => array( 'Hide my name in all my groups', 'Ẩn tên tôi trong mọi nhóm' ),
		);
		foreach ( $labels as $choice => $pair ) {
			$this->assertSame( 1, substr_count( $src, 'value="' . $choice . '" class="jl-button">\' . esc_html__( \'' . $pair[0] . "', 'jlife-challenges' )" ), $choice );
			$this->assertSame( $pair[1], $catalog['messages'][ $pair[0] ] ?? null, $pair[0] );
		}
		foreach ( array( 'Agree to visibility in this group', 'Agree to visibility in all my groups on this site', 'Remove my visibility in this group', 'Remove my visibility in all my groups on this site' ) as $old ) {
			$this->assertStringNotContainsString( $old, $src );
			$this->assertArrayNotHasKey( $old, $catalog['messages'] );
		}
	}
}
