<?php
/**
 * WP-CLI: `wp jlife campaign close <id> [--dry-run]` (#179) and
 * `wp jlife campaign rollover --from=<id> --to=<id> --preview|--execute|--verify` (#180) and
 * `wp jlife campaign rollover-groups --from=<id> --to=<id> --plan=<file> --preview|--validate|--execute|--verify` (#182) and
 * `wp jlife campaign set-engine <campaign> <engine>` (#210) and
 * `wp jlife campaign set-photos <campaign> on|off` (#244).
 *
 * Prints counts only, never people: deploy logs may be public.
 *
 * @package jlife-challenges
 */

defined( 'ABSPATH' ) || exit;

/**
 * Manage campaigns on this site.
 */
class Jlife_Campaign_Command {

	/**
	 * Close a campaign: no more entries, shares, points, group joins or
	 * reminder emails; queued reminders are cancelled. Everyone keeps reading
	 * what they could read before. Safe to run twice.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : The campaign ID on this site.
	 *
	 * [--dry-run]
	 * : Show the counts and change nothing.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Options.
	 */
	public function close( $args, $assoc_args ) {
		$actor       = jlife_challenges_cli_organizer();
		$campaign_id = (int) ( $args[0] ?? 0 );
		$plan        = jlife_challenges_close_preview( $actor, $campaign_id );
		if ( is_wp_error( $plan ) ) {
			WP_CLI::error( $plan->get_error_message() );
		}
		foreach ( $plan as $what => $n ) {
			WP_CLI::log( sprintf( '  %-20s %d', $what, $n ) );
		}
		if ( ! empty( $assoc_args['dry-run'] ) ) {
			WP_CLI::success( 'Dry run: nothing was changed.' );
			return;
		}
		$r = jlife_challenges_close_campaign( $actor, $campaign_id );
		if ( is_wp_error( $r ) ) {
			WP_CLI::error( $r->get_error_message() );
		}
		WP_CLI::success(
			$r['changed']
				? sprintf( 'Closed campaign %d; cancelled %d queued reminder(s).', $campaign_id, $r['reminders_cancelled'] )
				: sprintf( 'Campaign %d was already closed; cancelled %d queued reminder(s).', $campaign_id, $r['reminders_cancelled'] )
		);
	}

	/**
	 * Change a campaign's scoring engine (soap-regex or reflection-v1). Refused
	 * once Day 1 has started or any entry exists, so no entry is scored under a
	 * rule that later changes. The rollover never changes an engine. Prints the
	 * campaign ID and engine ids only.
	 *
	 * ## OPTIONS
	 *
	 * <campaign>
	 * : The campaign ID on this site.
	 *
	 * <engine>
	 * : The engine id, for example reflection-v1.
	 *
	 * @subcommand set-engine
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Options.
	 */
	public function set_engine( $args, $assoc_args ) {
		unset( $assoc_args ); // WP-CLI always passes it; set-engine takes no options.
		$campaign_id = (int) ( $args[0] ?? 0 );
		$r           = jlife_challenges_set_campaign_engine( jlife_challenges_cli_organizer(), $campaign_id, (string) ( $args[1] ?? '' ) );
		if ( is_wp_error( $r ) ) {
			WP_CLI::error( $r->get_error_message() );
		}
		WP_CLI::success(
			$r['changed']
				? sprintf( 'Campaign %d now uses the %s scoring engine (was %s).', $campaign_id, $r['engine'], $r['previous'] )
				: sprintf( 'Campaign %d already uses the %s scoring engine; nothing changed.', $campaign_id, $r['engine'] )
		);
	}

	/**
	 * Turn photo reflections (a photo of a handwritten page, #244) on or off for a
	 * campaign. Off by default. Refused once Day 1 has started or any entry exists,
	 * with the same lock as set-engine, so nobody is scored under a rule that later
	 * changes. Prints the campaign ID and the setting only.
	 *
	 * ## OPTIONS
	 *
	 * <campaign>
	 * : The campaign ID on this site.
	 *
	 * <setting>
	 * : on or off.
	 *
	 * @subcommand set-photos
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Options.
	 */
	public function set_photos( $args, $assoc_args ) {
		unset( $assoc_args ); // WP-CLI always passes it; set-photos takes no options.
		$campaign_id = (int) ( $args[0] ?? 0 );
		$setting     = strtolower( (string) ( $args[1] ?? '' ) );
		if ( ! in_array( $setting, array( 'on', 'off' ), true ) ) {
			WP_CLI::error( 'Give on or off.' );
		}
		$r = jlife_challenges_set_campaign_photos( jlife_challenges_cli_organizer(), $campaign_id, 'on' === $setting );
		if ( is_wp_error( $r ) ) {
			WP_CLI::error( $r->get_error_message() );
		}
		WP_CLI::success(
			$r['changed']
				? sprintf( 'Campaign %d now accepts photo reflections: %s.', $campaign_id, $r['accepts_photos'] ? 'on' : 'off' )
				: sprintf( 'Campaign %d already has photo reflections %s; nothing changed.', $campaign_id, $r['accepts_photos'] ? 'on' : 'off' )
		);
	}

	/**
	 * Carry the people of one campaign (normally the closed pilot) and everyone
	 * who chose "I'll start Dec 20" into a campaign that has not started yet
	 * (the official Marathon), on this site. Keeps each person's user ID, age
	 * band, consent record and reminder choice (an opt-in only where the recorded
	 * consent covers it); carries no entries, points, shares or groups. Safe to
	 * run again. Prints counts only.
	 *
	 * ## OPTIONS
	 *
	 * --from=<id>
	 * : Source campaign ID on this site.
	 *
	 * --to=<id>
	 * : Destination campaign ID on this site (active, not started, no entries or points).
	 *
	 * [--preview]
	 * : Show the counts and change nothing.
	 *
	 * [--execute]
	 * : Enroll the people the preview counts. Run it again to finish an interrupted run.
	 *
	 * [--verify]
	 * : Check the result. Exits with an error if anything is wrong.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Options.
	 */
	public function rollover( $args, $assoc_args ) {
		unset( $args ); // WP-CLI always passes it; rollover takes no positional arguments.
		$modes = array_values( array_intersect( array( 'preview', 'execute', 'verify' ), array_keys( array_filter( (array) $assoc_args ) ) ) );
		if ( 1 !== count( $modes ) ) {
			WP_CLI::error( 'Give exactly one of --preview, --execute or --verify.' );
		}
		$actor = jlife_challenges_cli_organizer();
		$from  = (int) ( $assoc_args['from'] ?? 0 );
		$to    = (int) ( $assoc_args['to'] ?? 0 );
		$mode  = $modes[0];
		if ( 'preview' === $mode ) {
			$r = jlife_challenges_rollover_preview( $actor, $from, $to );
		} elseif ( 'execute' === $mode ) {
			$r = jlife_challenges_rollover_execute( $actor, $from, $to );
		} else {
			$r = jlife_challenges_rollover_verify( $actor, $from, $to );
		}
		if ( is_wp_error( $r ) ) {
			WP_CLI::error( $r->get_error_message() );
		}
		$this->print_campaigns( $from, $to );
		foreach ( $r as $what => $n ) {
			if ( is_int( $n ) ) {
				WP_CLI::log( sprintf( '  %-32s %d', $what, $n ) );
			}
		}
		if ( 'preview' === $mode ) {
			WP_CLI::success( 'Preview: nothing was changed.' );
		} elseif ( 'execute' === $mode ) {
			WP_CLI::success( sprintf( 'Enrolled %d; %d were already enrolled.', $r['enrolled_now'], $r['already_enrolled'] ) );
		} elseif ( $r['ok'] ) {
			WP_CLI::success( 'Verified: every expected person is enrolled once, the destination has no entries, points or shares, and the run left the source unchanged.' );
		} else {
			WP_CLI::error( 'Verify failed: ' . implode( ', ', $this->verify_problems( $r ) ) . '.' );
		}
	}

	/**
	 * Prepare the destination's groups from the source's through a plan file
	 * the organizer can edit (#182). Valid invite codes keep working for the new
	 * groups (#183). The plan (display names and user IDs) and the codes of
	 * groups added to the plan by hand are written only to owner-only files
	 * (mode 0600), never to the screen. Prints counts and error classes only.
	 *
	 * ## OPTIONS
	 *
	 * --from=<id>
	 * : Source campaign ID on this site (the pilot).
	 *
	 * --to=<id>
	 * : Destination campaign ID on this site (the official campaign, after rollover part 1).
	 *
	 * --plan=<file>
	 * : The plan file. --preview creates it (never overwrites); the others read it.
	 *
	 * [--preview]
	 * : Write the plan for review. Changes nothing in the database.
	 *
	 * [--validate]
	 * : Check the edited plan. Writes nothing.
	 *
	 * [--execute]
	 * : Make the planned groups and memberships (the source must be closed). Codes of groups added by hand go to "<file>.codes.csv". Safe to run again.
	 *
	 * [--verify]
	 * : Compare the plan with the database. Exits with an error if anything planned is missing.
	 *
	 * @subcommand rollover-groups
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Options.
	 */
	public function rollover_groups( $args, $assoc_args ) {
		unset( $args ); // WP-CLI always passes it; rollover-groups takes no positional arguments.
		$modes = array_values( array_intersect( array( 'preview', 'validate', 'execute', 'verify' ), array_keys( array_filter( (array) $assoc_args ) ) ) );
		if ( 1 !== count( $modes ) ) {
			WP_CLI::error( 'Give exactly one of --preview, --validate, --execute or --verify.' );
		}
		$actor = jlife_challenges_cli_organizer();
		$from  = (int) ( $assoc_args['from'] ?? 0 );
		$to    = (int) ( $assoc_args['to'] ?? 0 );
		$file  = (string) ( $assoc_args['plan'] ?? '' );
		$mode  = $modes[0];
		if ( 'preview' === $mode ) {
			$r = jlife_challenges_rollover_groups_write_plan( $actor, $from, $to, $file );
		} elseif ( 'validate' === $mode ) {
			$r = jlife_challenges_rollover_groups_validate( $actor, $from, $to, $file );
		} elseif ( 'execute' === $mode ) {
			$r = jlife_challenges_rollover_groups_execute( $actor, $from, $to, $file );
		} else {
			$r = jlife_challenges_rollover_groups_verify( $actor, $from, $to, $file );
		}
		if ( is_wp_error( $r ) ) {
			WP_CLI::error( $r->get_error_message() );
		}
		$this->print_campaigns( $from, $to );
		foreach ( $r as $what => $n ) {
			if ( is_int( $n ) ) {
				WP_CLI::log( sprintf( '  %-24s %d', $what, $n ) );
			}
		}
		foreach ( (array) ( $r['errors'] ?? array() ) as $class => $n ) {
			WP_CLI::log( sprintf( '  error: %-17s %d', $class, $n ) );
		}
		if ( 'preview' === $mode ) {
			WP_CLI::success( 'Plan written (mode 0600; not shown here). Edit it only for exceptions, then run --validate.' );
		} elseif ( 'validate' === $mode ) {
			if ( ! $r['ok'] ) {
				WP_CLI::error( 'The plan has errors (classes above). Nothing was written.' );
			}
			WP_CLI::success( 'The plan is valid. Nothing was written.' );
		} elseif ( 'execute' === $mode ) {
			if ( $r['membership_errors'] > 0 ) {
				WP_CLI::error( 'Some memberships could not be completed. Keep the site closed and rerun the same plan before verifying.' );
			}
			WP_CLI::success( sprintf( 'Created %d group(s); added %d membership(s). Valid invite codes were kept; codes of groups added by hand are in the .codes.csv file next to the plan (mode 0600; not shown here).', $r['groups_created'], $r['memberships_added'] ) );
		} elseif ( $r['ok'] ) {
			WP_CLI::success( 'Verified: every planned group and membership is in place.' );
		} else {
			WP_CLI::error( 'Verify failed: planned groups or memberships are missing or have another role, an invitation is unsettled, or the plan has errors (counts above).' );
		}
	}

	/**
	 * Print the two campaigns (keys, phases and dates only).
	 *
	 * @param int $from Source campaign ID.
	 * @param int $to   Destination campaign ID.
	 */
	private function print_campaigns( $from, $to ) {
		$f = (array) jlife_challenges_get_campaign( $from );
		$t = (array) jlife_challenges_get_campaign( $to );
		WP_CLI::log( sprintf( 'From: %s (id %d), %s.', $f['campaign_key'], $from, jlife_challenges_campaign_phase( $f ) ) );
		WP_CLI::log( sprintf( 'To:   %s (id %d), %s, %s to %s.', $t['campaign_key'], $to, jlife_challenges_campaign_phase( $t ), $t['start_date'], $t['end_date'] ) );
		if ( 'closed' !== jlife_challenges_campaign_phase( $f ) ) {
			WP_CLI::log( 'Note: the source is not closed yet. People who join it later are carried only by another --execute.' );
		}
	}

	/**
	 * What a failed verify found, as short phrases (no people).
	 *
	 * @param array $r Verify result.
	 * @return string[]
	 */
	private function verify_problems( $r ) {
		$checks = array(
			'executed'                => 'no execute has been run for these two campaigns',
			'missing'                 => 'expected people not enrolled',
			'duplicate_enrollments'   => 'duplicate enrollments',
			'destination_ledger_rows' => 'the destination has points',
			'destination_entries'     => 'the destination has SOAP entries',
			'destination_shares'      => 'the destination has shares',
			'source_changed_by_run'   => 'the last run changed the source',
		);
		$out    = array();
		foreach ( $checks as $key => $phrase ) {
			$bad = 'executed' === $key ? 0 === $r[ $key ] : $r[ $key ] > 0;
			if ( $bad ) {
				$out[] = $phrase;
			}
		}
		return $out;
	}
}
