<?php

namespace RoosterLMS\Cli;

use RoosterLMS\Demo\Demo;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;

defined( 'ABSPATH' ) || exit;

final class DemoCommand {

	public function __construct( private readonly Output $out = new WpCliOutput() ) {}

	/**
	 * Installs the demo course (every question type, plain and interactive; H5P contents; a survey; the demo page) in
	 * the site's language, open to guests.
	 *
	 * ## OPTIONS
	 *
	 * [--hub]
	 * : Also download the H5P content types that do not come with the plugin from the H5P Hub (h5p.org). This turns
	 * the H5P Hub on.
	 *
	 * ## EXAMPLES
	 *
	 *     wp rooster-lms demo install
	 *     wp rooster-lms demo install --hub
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function install( array $args = array(), array $assoc_args = array() ): void {
		unset( $args );
		try {
			$record = Demo::install( Actor::system(), ! empty( $assoc_args['hub'] ) );
		} catch ( DomainError $e ) {
			$this->out->error( 'installed' === ( $e->data['reason'] ?? '' ) ? 'The demo course is installed already (wp rooster-lms demo remove takes it away).' : $e->getMessage() );
		}
		$this->out->success( sprintf( 'Demo course %d installed: %d sections, %d lessons (%d quizzes), %d H5P contents. %s', (int) $record['course'], (int) $record['sections'], count( $record['units'] ), count( $record['quizzes'] ), count( $record['h5p'] ), Demo::course_url() ) );
		if ( array() !== $record['skipped'] ) {
			$this->out->warning( 'Skipped (the H5P engine or a library is missing): ' . implode( ', ', $record['skipped'] ) );
		}
	}

	/**
	 * Removes everything the demo made: its course, lessons, quizzes with their attempts, H5P contents and image.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Remove without asking.
	 *
	 * ## EXAMPLES
	 *
	 *     wp rooster-lms demo remove --yes
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function remove( array $args = array(), array $assoc_args = array() ): void {
		unset( $args );
		if ( array() === Demo::record() ) {
			$this->out->success( 'The demo course is not installed: nothing to remove.' );
			return;
		}
		if ( empty( $assoc_args['yes'] ) ) {
			$this->out->confirm( 'Remove the demo course with its learners\' attempts and results?' );
		}
		$out = Demo::remove( Actor::system() );
		$this->out->success( sprintf( 'Removed: %d course, %d lessons, %d posts, %d H5P contents, %d images.', $out['courses'], $out['units'], $out['posts'], $out['h5p'], $out['attachments'] ) );
	}

	public function status( array $args = array(), array $assoc_args = array() ): void {
		unset( $args, $assoc_args );
		$record = Demo::record();
		if ( ! Demo::installed() ) {
			$this->out->line( array() === $record ? 'Not installed.' : 'Not installed (a partial record is left: wp rooster-lms demo remove cleans it).' );
			return;
		}
		$this->out->line( sprintf( 'Installed on %s (UTC) in "%s": course %d, %d lessons, %d quizzes, %d H5P contents. %s', (string) $record['installed_at'], (string) $record['lang'], (int) $record['course'], count( $record['units'] ), count( $record['quizzes'] ), count( $record['h5p'] ), Demo::course_url() ) );
	}
}
