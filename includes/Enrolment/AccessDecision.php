<?php

namespace RoosterLMS\Enrolment;

defined( 'ABSPATH' ) || exit;

final class AccessDecision {

	public function __construct(
		public readonly bool $allowed,
		public readonly AccessReason $reason,
		public readonly ?AccessReason $lock = null
	) {}

	public static function allow( AccessReason $reason = AccessReason::OK ): self {
		return new self( true, $reason );
	}

	public static function deny( AccessReason $reason ): self {
		return new self( false, $reason );
	}
}
