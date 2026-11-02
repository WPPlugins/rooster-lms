<?php

namespace RoosterLMS\Admin\Questions;

defined( 'ABSPATH' ) || exit;

final class StaleQuestion extends \RuntimeException {

	public readonly array $attrs;

	private function __construct( array $attrs ) {
		parent::__construct( 'stale' );
		$this->attrs = $attrs;
	}

	public static function of( array $attrs ): self {
		return new self( $attrs );
	}
}
