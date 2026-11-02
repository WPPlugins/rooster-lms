<?php

namespace RoosterLMS\Cli;

use RoosterLMS\Persons\StaffPersons;

defined( 'ABSPATH' ) || exit;

final class PersonsCommand {

	/**
	 * Gives every instructor and organisation manager a person record: an unlinked person with the account's e-mail
	 * address (else its name) is linked when exactly one matches, several matches are skipped, no match creates a
	 * draft. Counts only, unless --yes.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Write. Without it the command only counts what it would do.
	 *
	 * ## EXAMPLES
	 *
	 *     wp rooster-lms persons sync-staff
	 *     wp rooster-lms persons sync-staff --yes
	 *
	 * @subcommand sync-staff
	 *
	 * @param array<int, string>    $args       Positional arguments (none).
	 * @param array<string, string> $assoc_args Options.
	 */
	public function sync_staff( array $args, array $assoc_args ): void {
		unset( $args );
		$write = isset( $assoc_args['yes'] );
		$ids   = StaffPersons::candidates();
		$out   = StaffPersons::ensure( $ids, ! $write );
		\WP_CLI::log( sprintf( 'Accounts that teach or manage: %d.', count( $ids ) ) );
		\WP_CLI::log( sprintf( '%s %d, %s %d, skipped %d (no family name, or several unlinked persons with the same name or e-mail).', $write ? 'Created' : 'Would create', $out['created'], $write ? 'linked' : 'would link', $out['linked'], $out['skipped'] ) );
		if ( ! $write ) {
			\WP_CLI::log( 'Nothing written: run again with --yes.' );
		}
	}
}
