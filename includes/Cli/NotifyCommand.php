<?php

namespace RoosterLMS\Cli;

use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class NotifyCommand {

	public function __construct( private readonly Output $out = new WpCliOutput() ) {}

	/**
	 * Sends the notifications that are due (counts only).
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<n>]
	 * : Most notifications.
	 * ---
	 * default: 50
	 * ---
	 *
	 * @subcommand send-due
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function send_due( array $args, array $assoc_args ): void {
		unset( $args );
		$result = Services::notifier()->send_due( max( 1, absint( $assoc_args['limit'] ?? 50 ) ) );
		$this->out->rows(
			array(
				array(
					'sent'    => (int) ( $result['sent'] ?? 0 ),
					'skipped' => (int) ( $result['skipped'] ?? 0 ),
					'failed'  => (int) ( $result['failed'] ?? 0 ),
				),
			),
			array( 'sent', 'skipped', 'failed' ),
			'table'
		);
		$this->out->success( 'Done.' );
	}
}
