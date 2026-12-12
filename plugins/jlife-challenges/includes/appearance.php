<?php
/**
 * Appearance: Light, Dark or System (#420).
 *
 * The screens follow the device's light/dark setting (prefers-color-scheme) unless
 * the participant picks Light or Dark under My Marathon > Settings > Appearance.
 * The choice is kept only in this browser (localStorage), never sent to the server:
 * no schema, no user meta, no participant data. A tiny inline script in the head of each
 * signed-in screen applies it before the first paint, so the page does not flash the
 * other theme. The public reading and unsubscribe pages stay script-free and follow the device.
 *
 * @package jlife-challenges
 */

defined( 'ABSPATH' ) || exit;

/**
 * The localStorage key that holds 'light' or 'dark' (no key = System).
 */
const JLIFE_CHALLENGES_APPEARANCE_KEY = 'jlife-appearance';

/**
 * The head script: set data-theme on the html element from the stored choice. Anything
 * but 'light' or 'dark' (or no storage, as in some private modes) leaves System.
 *
 * @return string A complete inline script element (static, nothing user-supplied).
 */
function jlife_challenges_appearance_head_script() {
	return '<script>try{var t=localStorage.getItem("' . JLIFE_CHALLENGES_APPEARANCE_KEY . '");if(t==="light"||t==="dark"){document.documentElement.setAttribute("data-theme",t)}}catch(e){}</script>';
}

/**
 * The Appearance setting: three radios. It is hidden until appearance.js runs, since
 * without the script there is nothing to save the choice.
 *
 * @return string Escaped HTML.
 */
function jlife_challenges_render_appearance_setting() {
	$options = array(
		'system' => __( 'System (same as this device)', 'jlife-challenges' ),
		'light'  => __( 'Light', 'jlife-challenges' ),
		'dark'   => __( 'Dark', 'jlife-challenges' ),
	);
	$radios  = '';
	foreach ( $options as $value => $label ) {
		$radios .= '<label class="jl-appearance-option"><input type="radio" name="jl_appearance" value="' . esc_attr( $value ) . '"' . checked( 'system', $value, false ) . '> ' . esc_html( $label ) . '</label>';
	}
	return '<section class="jl-reminders jl-appearance" data-appearance-key="' . esc_attr( JLIFE_CHALLENGES_APPEARANCE_KEY ) . '" data-saved="' . esc_attr__( 'Saved.', 'jlife-challenges' ) . '" hidden>'
		. '<fieldset><legend>' . esc_html__( 'Appearance', 'jlife-challenges' ) . '</legend>' . $radios . '</fieldset>'
		. '<p class="jl-hint">' . esc_html__( 'Kept only in this browser on this device.', 'jlife-challenges' ) . '</p>'
		. '<p class="jl-reminder-status jl-appearance-status" role="status" aria-live="polite"></p>'
		. '</section>';
}
