<?php

namespace RoosterLMS\Domain;

use RoosterLMS\Ledger\EventSource;

defined( 'ABSPATH' ) || exit;

final class Actor {

	public function __construct( public readonly int $user_id, public readonly EventSource $source, public readonly int $ref_id = 0 ) {}

	public static function system(): self {
		return new self( 0, EventSource::SYSTEM );
	}

	public static function staff( int $user_id ): self {
		return new self( max( 0, $user_id ), EventSource::SYSTEM );
	}

	public static function learner( int $user_id ): self {
		return new self( $user_id, EventSource::LEARNER );
	}

	public static function manager( int $user_id ): self {
		return new self( $user_id, EventSource::MANAGER );
	}

	public static function admin( int $user_id ): self {
		return new self( $user_id, EventSource::ADMIN );
	}

	public static function job(): self {
		return new self( 0, EventSource::JOB );
	}

	public static function import( int $run_id ): self {
		return new self( 0, EventSource::IMPORT, max( 0, $run_id ) );
	}

	public function is_site_admin(): bool {
		return $this->user_id > 0 && Users::can( $this->user_id, 'rooster_lms_manage_orgs' );
	}

	public function is_trusted(): bool {
		return EventSource::SYSTEM === $this->source || EventSource::JOB === $this->source || EventSource::IMPORT === $this->source;
	}

	public function is_import(): bool {
		return EventSource::IMPORT === $this->source;
	}

	public function is_learner(): bool {
		return EventSource::LEARNER === $this->source;
	}
}
