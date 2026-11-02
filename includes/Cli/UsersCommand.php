<?php

namespace RoosterLMS\Cli;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Privacy\CleanupStatus;

defined( 'ABSPATH' ) || exit;

final class UsersCommand {

	public function __construct( private readonly Output $out = new WpCliOutput() ) {}

	/**
	 * Lists, per Rooster table, the rows that belong to deleted user accounts (counted up to 1,000 per table). Changes
	 * nothing.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp rooster-lms users status
	 *     wp rooster-lms users status --format=json
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function status( array $args, array $assoc_args ): void {
		unset( $args );
		$this->show( Services::user_cleanup()->status(), self::format( $assoc_args ) );
	}

	/**
	 * Removes what deleted user accounts left behind, in passes of 200 accounts, until nothing is left or the budget
	 * is used (the rest goes to the background clean-up). Only user IDs missing from the users table are touched;
	 * user 0 never. Exits with status 1 when rows are still left afterwards. Back up the database first.
	 *
	 * ## OPTIONS
	 *
	 * [--budget=<seconds>]
	 * : Seconds to work.
	 * ---
	 * default: 60
	 * ---
	 *
	 * [--dry-run]
	 * : Show the status only.
	 *
	 * [--format=<format>]
	 * : table or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp rooster-lms users clean
	 *     wp rooster-lms users clean --budget=300
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function clean( array $args, array $assoc_args ): void {
		unset( $args );
		$format = self::format( $assoc_args );
		$before = Services::user_cleanup()->status();
		if ( ! empty( $assoc_args['dry-run'] ) || 0 === $before->total() ) {
			$this->show( $before, $format );
			return;
		}
		$budget = max( 1, min( 3600, absint( $assoc_args['budget'] ?? 60 ) ) );
		try {
			$result = Services::user_cleanup()->clean( (float) $budget, Actor::system() );
		} catch ( DomainError $e ) {
			$this->out->error( $e->error->value );
		}
		$after   = Services::user_cleanup()->status();
		$removed = array_sum( $result['rows'] );
		if ( 'json' === $format ) {
			$this->out->line(
				(string) wp_json_encode(
					array(
						'users'     => (int) $result['users'],
						'rows'      => $result['rows'],
						'removed'   => $removed,
						'done'      => (bool) $result['done'],
						'remaining' => $after->total(),
					)
				)
			);
		} else {
			$rows = array();
			foreach ( $result['rows'] as $table => $n ) {
				if ( $n > 0 ) {
					$rows[] = array(
						'table' => (string) $table,
						'rows'  => (int) $n,
					);
				}
			}
			if ( array() !== $rows ) {
				$this->out->rows( $rows, array( 'table', 'rows' ), 'table' );
			}
			$this->out->line( sprintf( 'Removed %1$d rows of %2$d deleted accounts.', $removed, (int) $result['users'] ) );
		}
		if ( $after->total() > 0 ) {
			$this->out->error( sprintf( '%d rows are still left. The background clean-up continues; run "wp rooster-lms users status" to see where.', $after->total() ) );
		}
		$this->out->success( 'Nothing is left behind by deleted accounts.' );
	}

	private function show( CleanupStatus $status, string $format ): void {
		if ( 'json' === $format ) {
			$this->out->line(
				(string) wp_json_encode(
					array(
						'tables'   => $status->orphans,
						'total'    => $status->total(),
						'users'    => $status->users,
						'last_run' => $status->last_run,
					)
				)
			);
			return;
		}
		if ( 0 === $status->total() ) {
			$this->out->success( 'Nothing is left behind by deleted accounts.' );
			return;
		}
		$rows = array();
		foreach ( $status->orphans as $table => $n ) {
			if ( $n > 0 ) {
				$rows[] = array(
					'table' => (string) $table,
					'rows'  => (int) $n,
				);
			}
		}
		$this->out->rows( $rows, array( 'table', 'rows' ), 'table' );
		$this->out->line( sprintf( '%1$d rows in total; deleted accounts with data: %2$d. Run "wp rooster-lms users clean" to remove them.', $status->total(), $status->users ) );
	}

	private static function format( array $assoc_args ): string {
		return 'json' === ( $assoc_args['format'] ?? 'table' ) ? 'json' : 'table';
	}
}
