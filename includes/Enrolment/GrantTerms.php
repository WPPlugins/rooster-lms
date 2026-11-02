<?php

namespace RoosterLMS\Enrolment;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Orgs\CohortService;

defined( 'ABSPATH' ) || exit;

final class GrantTerms {

	public function __construct(
		public readonly int $cohort_id = 0,
		public readonly ?string $due_at = null,
		public readonly ?string $expires_at = null
	) {
		if ( $cohort_id < 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'cohort' ) );
		}
		foreach ( array( $due_at, $expires_at ) as $at ) {
			if ( null !== $at && CohortService::utc( $at ) !== $at ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'dates' ) );
			}
		}
	}

	public static function of( int $cohort_id, ?string $due_at = null, ?string $expires_at = null ): self {
		$norm = static function ( ?string $at ): ?string {
			if ( null === $at || '' === trim( $at ) ) {
				return null;
			}
			return CohortService::utc( $at ) ?? DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'dates' ) );
		};
		return new self( $cohort_id, $norm( $due_at ), $norm( $expires_at ) );
	}

	public function is_empty(): bool {
		return 0 === $this->cohort_id && null === $this->due_at && null === $this->expires_at;
	}
}
