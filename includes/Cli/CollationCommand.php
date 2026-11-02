<?php

namespace RoosterLMS\Cli;

use RoosterLMS\Core\Collation;

defined( 'ABSPATH' ) || exit;

final class CollationCommand {

	public function __construct( private readonly Output $out = new WpCliOutput() ) {}

	/**
	 * The site's collation, the server, the best collation it offers, DB_COLLATE and the Rooster tables that differ.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, json, csv or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function status( array $args, array $assoc_args ): void {
		unset( $args );
		$site = Collation::site();
		$off  = Collation::rooster_tables_off( $site );
		$best = Collation::best_available();
		$rows = array(
			array(
				'site_collation'     => $site,
				'server'             => Collation::server(),
				'best_available'     => (string) $best,
				'db_collate'         => defined( 'DB_COLLATE' ) ? (string) DB_COLLATE : '',
				'rooster_tables'     => count( Collation::rooster_tables() ),
				'rooster_tables_off' => count( $off ),
				'recommendation'     => array() !== $off ? 'align' : ( null !== $best && ! Collation::is_modern( $site ) ? 'convert --to=' . $best . ' --all-tables' : 'none' ),
			),
		);
		$this->out->rows( $rows, array_keys( $rows[0] ), (string) ( $assoc_args['format'] ?? 'table' ) );
		foreach ( $off as $table ) {
			$this->out->line( 'off: ' . $table );
		}
	}

	/**
	 * Converts Rooster's tables to the site's collation (the posts table's), keeping the binary columns binary.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : List the tables that would change.
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function align( array $args, array $assoc_args ): void {
		unset( $args );
		$site = Collation::site();
		$off  = Collation::rooster_tables_off( $site );
		if ( array() === $off ) {
			$this->out->success( 'Every Rooster LMS table uses ' . $site . '.' );
			return;
		}
		foreach ( $off as $table ) {
			$this->out->line( ( isset( $assoc_args['dry-run'] ) ? 'would convert ' : 'converting ' ) . $table . ' -> ' . $site );
		}
		if ( isset( $assoc_args['dry-run'] ) ) {
			return;
		}
		$done = Collation::convert( $off, $site );
		$this->out->success( count( $done ) . ' table(s) converted to ' . $site . '; ' . self::kept( $done ) . ' binary column(s) kept.' );
	}

	/**
	 * Converts Rooster's tables, or every table of the database, to a collation. Set DB_COLLATE in wp-config.php to
	 * the same value first (WordPress creates its next tables and opens its connection with it) and take a backup:
	 * every table is rewritten once.
	 *
	 * ## OPTIONS
	 *
	 * --to=<collation>
	 * : The collation (utf8mb4_uca1400_ai_ci on MariaDB 10.10+, utf8mb4_0900_ai_ci on MySQL 8).
	 *
	 * [--all-tables]
	 * : Every base table of the database (WordPress's, Rooster's, other plugins'), not only Rooster's.
	 *
	 * [--dry-run]
	 * : List the tables that would change.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function convert( array $args, array $assoc_args ): void {
		unset( $args );
		$to = (string) ( $assoc_args['to'] ?? '' );
		if ( ! Collation::exists( $to ) ) {
			$best = Collation::best_available();
			$this->out->error( 'Unknown collation: ' . $to . ' (the server offers ' . ( null === $best ? 'none of ' . implode( ', ', array_keys( Collation::MODERN ) ) : $best ) . ').' );
		}
		$tables = isset( $assoc_args['all-tables'] ) ? Collation::database_tables() : Collation::rooster_tables();
		$todo   = array();
		foreach ( $tables as $table ) {
			if ( Collation::table_collation( $table ) !== $to ) {
				$todo[] = $table;
			}
		}
		if ( array() === $todo ) {
			$this->out->success( 'Every table already uses ' . $to . '.' );
			return;
		}
		foreach ( $todo as $table ) {
			$this->out->line( ( isset( $assoc_args['dry-run'] ) ? 'would convert ' : 'converting ' ) . $table . ' -> ' . $to );
		}
		if ( isset( $assoc_args['dry-run'] ) ) {
			return;
		}
		if ( defined( 'DB_COLLATE' ) && (string) DB_COLLATE !== $to ) {
			$this->out->warning( 'DB_COLLATE in wp-config.php is "' . (string) DB_COLLATE . '": set it to ' . $to . ' too, or WordPress keeps creating tables with the old collation.' );
		}
		if ( ! isset( $assoc_args['yes'] ) ) {
			$this->out->confirm( count( $todo ) . ' table(s) will be rewritten. Backup taken?' );
		}
		$done = Collation::convert( $todo, $to );
		$this->out->success( count( $done ) . ' table(s) converted to ' . $to . '; ' . self::kept( $done ) . ' binary column(s) kept.' );
	}

	private static function kept( array $done ): int {
		$n = 0;
		foreach ( $done as $columns ) {
			$n += count( $columns );
		}
		return $n;
	}
}
