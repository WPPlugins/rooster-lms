<?php

namespace RoosterLMS\Cli;

defined( 'ABSPATH' ) || exit;

final class WpCliOutput implements Output {

	public function line( string $text ): void {
		\WP_CLI::line( $text );
	}

	public function rows( array $rows, array $fields, string $format ): void {
		\WP_CLI\Utils\format_items( in_array( $format, array( 'table', 'json', 'csv', 'yaml' ), true ) ? $format : 'table', $rows, $fields );
	}

	public function success( string $text ): void {
		\WP_CLI::success( $text );
	}

	public function warning( string $text ): void {
		\WP_CLI::warning( $text );
	}

	public function error( string $text ): never {
		\WP_CLI::error( $text );
		exit( 1 );
	}

	public function halt( int $code ): never {
		\WP_CLI::halt( $code );
		exit( (int) $code );
	}

	public function confirm( string $question ): void {
		\WP_CLI::confirm( $question );
	}
}
