<?php

namespace RoosterLMS\Domain;

defined( 'ABSPATH' ) || exit;

final class DomainError extends \RuntimeException {

	public function __construct( public readonly ErrorCode $error, public readonly array $data = array() ) {
		parent::__construct( $error->value );
	}

	public static function raise( ErrorCode $error, array $data = array() ): never {
		$exception = new self( $error, $data );
		throw $exception;
	}
}
