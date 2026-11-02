<?php

namespace RoosterLMS\Cli;

defined( 'ABSPATH' ) || exit;

final class Commands {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered || ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( 'WP_CLI' ) ) {
			return;
		}
		self::$registered = true;
		\WP_CLI::add_command( 'rooster-lms import', new ImportCommand() );
		\WP_CLI::add_command( 'rooster-lms notifications', new NotifyCommand() );
		\WP_CLI::add_command( 'rooster-lms users', new UsersCommand() );
		\WP_CLI::add_command( 'rooster-lms persons', new PersonsCommand() );
		\WP_CLI::add_command( 'rooster-lms quizzes', new QuizCommand() );
		\WP_CLI::add_command( 'rooster-lms stats', new StatsCommand() );
		\WP_CLI::add_command( 'rooster-lms collation', new CollationCommand() );
		\WP_CLI::add_command( 'rooster-lms h5p', new H5PCommand() );
		\WP_CLI::add_command( 'rooster-lms demo', new DemoCommand() );
	}
}
