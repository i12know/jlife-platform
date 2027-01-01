<?php
/** Real WordPress/PHPMailer dispatch regression, no network mail. GPL-2.0-or-later. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { http_response_code( 404 ); exit; }
$test_host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
if ( ! in_array( $test_host, array( 'localhost', '127.0.0.1' ), true ) && ! str_ends_with( $test_host, '.test' ) ) { WP_CLI::error( 'Synthetic local host required.' ); }
if ( ! class_exists( 'WP_PHPMailer' ) ) {
	require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
	require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
	require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
	require_once ABSPATH . WPINC . '/class-wp-phpmailer.php';
}
class Latoc_Transport_Probe extends WP_PHPMailer {
	public static $smtp_count = 0;
	public static $mail_count = 0;
	public static $fail = false;
	public static $configured = false;
	protected function smtpSend( $header, $body ) {
		++self::$smtp_count;
		self::$configured = $this->Host === 'smtp.example.test' && $this->Port === 465 && $this->SMTPSecure === 'ssl' && $this->Username === 'synthetic';
		if ( self::$fail ) { throw new \PHPMailer\PHPMailer\Exception( 'Synthetic SMTP failure.' ); }
		return true;
	}
	protected function mailSend( $header, $body ) { ++self::$mail_count; return true; }
}
$owned_temp = null;
if ( ! function_exists( 'latoc_operator_mail_guard' ) ) {
	$owned_temp = get_temp_dir() . 'latoc-mail-test-' . bin2hex( random_bytes( 10 ) );
	mkdir( $owned_temp, 0700 );
	define( 'JLIFE_INSTALL_STATE', $owned_temp );
	define( 'JLIFE_INSTALL_MAIL', $owned_temp . '/mail.json' );
	require __DIR__ . '/runtime.php';
}
$saved = is_file( JLIFE_INSTALL_MAIL ) ? file_get_contents( JLIFE_INSTALL_MAIL ) : null;
$write = static function ( $data ) {
	$temp = JLIFE_INSTALL_MAIL . '.test-' . bin2hex( random_bytes( 8 ) );
	file_put_contents( $temp, is_array( $data ) ? wp_json_encode( $data ) : $data );
	chmod( $temp, 0600 );
	rename( $temp, JLIFE_INSTALL_MAIL );
};
$policy = array( 'site_url' => untrailingslashit( home_url() ), 'mode' => 'smtp', 'approved_recipients' => array( 'tester@example.test' ), 'host' => 'smtp.example.test', 'port' => 465, 'encryption' => 'ssl', 'username' => 'synthetic', 'password' => 'synthetic', 'from_email' => 'sender@example.test', 'from_name' => 'Synthetic' );
global $phpmailer;
$saved_mailer = $phpmailer;
$previous = new Latoc_Transport_Probe( true );
$phpmailer = $previous;
// wp-env's localhost default From is not an Internet email address. Supply a
// synthetic valid From so core reaches phpmailer_init before exercising races.
$test_from = static fn() => 'sender@example.test';
add_filter( 'wp_mail_from', $test_from, PHP_INT_MAX );
$checks = 0;
$assert = static function ( $ok, $label ) use ( &$checks ) { if ( ! $ok ) { throw new RuntimeException( $label ); } ++$checks; WP_CLI::log( 'PASS ' . $label ); };
$flip = null;
$failure = null;
try {
	foreach ( array( 'blocked', 'missing', 'malformed', 'wrong-site', 'unencrypted' ) as $race ) {
		$write( $policy );
		$flip = static function () use ( $race, $write, $policy ) {
			if ( $race === 'missing' ) { unlink( JLIFE_INSTALL_MAIL ); return; }
			if ( $race === 'malformed' ) { $write( '{broken' ); return; }
			$changed = $policy;
			if ( $race === 'blocked' ) { $changed['mode'] = 'blocked'; }
			elseif ( $race === 'wrong-site' ) { $changed['site_url'] = 'https://wrong.test'; }
			else { $changed['encryption'] = ''; }
			$write( $changed );
		};
		add_action( 'phpmailer_init', $flip, 5 );
		$before = Latoc_Transport_Probe::$smtp_count;
		$sent = wp_mail( 'tester@example.test', 'Synthetic regression', 'No delivery; transport is instrumented.' );
		remove_action( 'phpmailer_init', $flip, 5 );
		$assert( $sent && Latoc_Transport_Probe::$smtp_count === $before + 1 && Latoc_Transport_Probe::$configured && Latoc_Transport_Probe::$mail_count === 0, 'real wp_mail keeps validated SMTP across ' . $race );
		$assert( $phpmailer === $previous, 'real wp_mail restores prior mailer after ' . $race );
		$assert( false === wp_mail( 'tester@example.test', 'Must refuse', 'Synthetic' ) && Latoc_Transport_Probe::$smtp_count === $before + 1, 'next real wp_mail refuses changed policy after ' . $race );
	}
	$write( $policy );
	Latoc_Transport_Probe::$fail = true;
	$assert( false === wp_mail( 'tester@example.test', 'Synthetic failure', 'Synthetic' ) && Latoc_Transport_Probe::$mail_count === 0, 'real SMTP failure never invokes PHP mail' );
	$assert( $phpmailer === $previous, 'failed real send restores prior mailer' );
	// Delegated (#412) without FluentSMTP owning wp_mail() and its route selected: refused, no transport.
	Latoc_Transport_Probe::$fail = false;
	$write( array( 'site_url' => untrailingslashit( home_url() ), 'mode' => 'delegated', 'approved_recipients' => array( 'tester@example.test' ) ) );
	$before = array( Latoc_Transport_Probe::$smtp_count, Latoc_Transport_Probe::$mail_count );
	$assert( false === wp_mail( 'tester@example.test', 'Delegated must refuse', 'Synthetic' ) && array( Latoc_Transport_Probe::$smtp_count, Latoc_Transport_Probe::$mail_count ) === $before, 'real wp_mail: delegated without a selected, ready FluentSMTP route never reaches SMTP or PHP mail' );
	// The new-question notice to the Pastor on Record (#460): its words, with a made-up question, under this policy.
	$notice_dir = WP_PLUGIN_DIR . '/jlife-challenges/includes';
	if ( ! function_exists( 'jlife_questions_notice_message' ) && is_file( $notice_dir . '/questions.php' ) ) {
		require_once $notice_dir . '/questions.php';
		require_once $notice_dir . '/questions-admin-page.php';
	}
	$assert( function_exists( 'jlife_questions_notice_message' ), 'the new-question notice is available to check' );
	$question = "Made-up question: does 100% of this arrive & stay readable?\nCâu hỏi thử nghiệm.";
	$notice   = jlife_questions_notice_message( $question, 'John 1:14' );
	$assert( false !== strpos( $notice['body'], $question ), 'new-question notice holds the whole made-up question' );
	$write( $policy );
	$before = array( Latoc_Transport_Probe::$smtp_count, Latoc_Transport_Probe::$mail_count );
	$assert( true === wp_mail( 'tester@example.test', $notice['subject'], $notice['body'] ) && array( Latoc_Transport_Probe::$smtp_count, Latoc_Transport_Probe::$mail_count ) === array( $before[0] + 1, $before[1] ), 'new-question notice to an allowed address goes over the validated SMTP route' );
	$assert( false === wp_mail( 'unlisted@example.test', $notice['subject'], $notice['body'] ) && Latoc_Transport_Probe::$smtp_count === $before[0] + 1, 'new-question notice to an address not on the list is refused' );
	// The notice to a devotional's confirmed contributor (#462): its words, under the same policy. The operator lists the address; nothing adds it.
	if ( ! function_exists( 'jlife_questions_contributor_message' ) && is_file( $notice_dir . '/questions-contributor.php' ) ) {
		require_once $notice_dir . '/questions-contributor.php';
	}
	$assert( function_exists( 'jlife_questions_contributor_message' ), 'the contributor notice is available to check' );
	$contributor = jlife_questions_contributor_message( 'en', 'Made-up devotional title', home_url( '/reading/made-up/' ) );
	$assert( false !== strpos( $contributor['body'], 'Made-up devotional title' ) && false === strpos( $contributor['body'], $question ), 'contributor notice names the devotional and holds no question' );
	$send = static function ( $to, $headers = '' ) use ( $contributor ) { return wp_mail( $to, $contributor['subject'], $contributor['body'], $headers ); };
	$write( array_merge( $policy, array( 'approved_recipients' => array( 'tester@example.test', 'contributor@example.test' ) ) ) );
	$before = array( Latoc_Transport_Probe::$smtp_count, Latoc_Transport_Probe::$mail_count );
	$assert( true === $send( 'contributor@example.test' ) && array( Latoc_Transport_Probe::$smtp_count, Latoc_Transport_Probe::$mail_count ) === array( $before[0] + 1, $before[1] ), 'contributor notice to a listed address goes over the validated SMTP route' );
	$assert( false === $send( 'contributor@example.test', 'Cc: tester@example.test' ) && false === $send( 'contributor@example.test', 'Bcc: tester@example.test' ) && Latoc_Transport_Probe::$smtp_count === $before[0] + 1, 'a literal Cc or Bcc is still refused' );
	$write( $policy );
	$assert( false === $send( 'contributor@example.test' ) && Latoc_Transport_Probe::$smtp_count === $before[0] + 1, 'contributor notice to an address not on the list is refused' );
	$assert( true === wp_mail( 'tester@example.test', $notice['subject'], $notice['body'] ) && Latoc_Transport_Probe::$smtp_count === $before[0] + 2, "the pastor's notice still goes when the contributor is not listed" );
	$write( array( 'site_url' => untrailingslashit( home_url() ), 'mode' => 'capture' ) );
	$capture_dir = JLIFE_INSTALL_STATE . '/mail';
	$owned_dir   = ! is_dir( $capture_dir ) && mkdir( $capture_dir, 0700 );
	$capture     = $capture_dir . '/messages.jsonl';
	$offset      = is_file( $capture ) ? filesize( $capture ) : 0;
	$assert( true === wp_mail( 'pastor@example.test', $notice['subject'], $notice['body'] ), 'capture mode accepts the new-question notice to a .test address' );
	clearstatcache();
	$line = json_decode( trim( (string) file_get_contents( $capture, false, null, $offset ) ), true );
	$assert( array( 'pastor@example.test' ) === ( $line['to'] ?? null ) && $notice['subject'] === ( $line['subject'] ?? null ) && $notice['body'] === ( $line['message'] ?? null ) && false !== strpos( (string) ( $line['message'] ?? '' ), $question ), 'captured notice is exactly the built message, question included' );
	$assert( false === wp_mail( 'pastor@example.org', $notice['subject'], $notice['body'] ), 'capture mode refuses the notice to a real domain' );
	clearstatcache();
	$offset = filesize( $capture );
	$assert( true === $send( 'contributor@example.test' ), 'capture mode accepts the contributor notice to a .test address' );
	clearstatcache();
	$line = json_decode( trim( (string) file_get_contents( $capture, false, null, $offset ) ), true );
	$assert( array( 'contributor@example.test' ) === ( $line['to'] ?? null ) && $contributor['subject'] === ( $line['subject'] ?? null ) && $contributor['body'] === ( $line['message'] ?? null ), 'captured contributor notice is exactly the built message, to the contributor only' );
	$assert( false === $send( 'contributor@example.org' ) && false === $send( 'contributor@example.test', 'Bcc: tester@example.test' ), 'capture mode refuses a real domain and a literal Bcc' );
	if ( $owned_dir ) { unlink( $capture ); rmdir( $capture_dir ); }
} catch ( Throwable $error ) { $failure = $error->getMessage(); }
finally {
	if ( $flip ) { remove_action( 'phpmailer_init', $flip, 5 ); }
	remove_filter( 'wp_mail_from', $test_from, PHP_INT_MAX );
	$phpmailer = $saved_mailer;
	if ( $saved !== null ) { $write( $saved ); } elseif ( is_file( JLIFE_INSTALL_MAIL ) ) { unlink( JLIFE_INSTALL_MAIL ); }
	if ( $owned_temp ) { rmdir( $owned_temp ); }
}
if ( $failure ) { WP_CLI::error( $failure ); }
WP_CLI::success( $checks . ' real WordPress transport checks passed; network transport disabled.' );
