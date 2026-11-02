<?php

namespace RoosterLMS\Cli;

defined( 'ABSPATH' ) || exit;

interface Output {

	public function line( string $text ): void;

	public function rows( array $rows, array $fields, string $format ): void;

	public function success( string $text ): void;

	public function warning( string $text ): void;

	public function error( string $text ): never;

	public function halt( int $code ): never;

	public function confirm( string $question ): void;
}
