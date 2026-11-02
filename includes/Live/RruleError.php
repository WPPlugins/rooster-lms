<?php

namespace RoosterLMS\Live;

defined( 'ABSPATH' ) || exit;

final class RruleError extends \InvalidArgumentException {

	public const SYNTAX = 'syntax';

	public const UNSUPPORTED = 'unsupported';

	public const DUPLICATE = 'duplicate';

	public const FREQ = 'freq';

	public const INTERVAL = 'interval';

	public const BYDAY = 'byday';

	public const BYMONTHDAY = 'bymonthday';

	public const COUNT = 'count';

	public const UNTIL = 'until';

	public const COUNT_AND_UNTIL = 'count_and_until';

	public function __construct( public readonly string $reason, string $message ) {
		parent::__construct( $message );
	}

	public static function raise( string $reason, string $message ): never {
		$exception = new self( $reason, $message );
		throw $exception;
	}
}
