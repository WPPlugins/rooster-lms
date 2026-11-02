<?php

namespace RoosterLMS\Activities;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;

defined( 'ABSPATH' ) || exit;

final class ActivityResult {

	public const PROVIDERS = array( 'quiz', 'assignment', 'h5p', 'scorm', 'cmi5', 'lti' );

	public const PAYLOAD_MAX = 16384;

	public function __construct(
		public readonly int $user_id,
		public readonly int $item_id,
		public readonly int $cycle,
		public readonly string $provider,
		public readonly Origin $origin,
		public readonly ?float $score_raw = null,
		public readonly ?float $score_max = null,
		public readonly ?float $score_scaled = null,
		public readonly ?bool $success = null,
		public readonly bool $completed = false,
		public readonly int $duration_sec = 0,
		public readonly int $attempt_no = 0,
		public readonly string $external_id = '',
		public readonly array $payload = array()
	) {
		if ( ! in_array( $provider, self::PROVIDERS, true ) ) {
			self::invalid( 'provider' );
		}
		if ( $user_id <= 0 ) {
			self::invalid( 'user_id' );
		}
		if ( $item_id <= 0 ) {
			self::invalid( 'item_id' );
		}
		if ( $cycle < 1 ) {
			self::invalid( 'cycle' );
		}
		if ( null !== $score_scaled && ( $score_scaled < 0.0 || $score_scaled > 1.0 ) ) {
			self::invalid( 'score_scaled' );
		}
		if ( ( null !== $score_raw && $score_raw < 0.0 ) || ( null !== $score_max && $score_max < 0.0 ) ) {
			self::invalid( 'score' );
		}
		if ( null !== $score_raw && null !== $score_max && $score_raw > $score_max ) {
			self::invalid( 'score_raw' );
		}
		if ( $duration_sec < 0 || $duration_sec > DAY_IN_SECONDS ) {
			self::invalid( 'duration_sec' );
		}
		if ( $attempt_no < 0 ) {
			self::invalid( 'attempt_no' );
		}
		if ( strlen( $external_id ) > 64 ) {
			self::invalid( 'external_id' );
		}
	}

	public function percent(): ?float {
		if ( null !== $this->score_scaled ) {
			return round( $this->score_scaled * 100.0, 2 );
		}
		if ( null !== $this->score_raw && null !== $this->score_max && $this->score_max > 0.0 ) {
			return round( $this->score_raw / $this->score_max * 100.0, 2 );
		}
		return null;
	}

	public function payload_json(): string {
		$json = array() === $this->payload ? '' : (string) wp_json_encode( $this->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( strlen( $json ) > self::PAYLOAD_MAX ) {
			self::invalid( 'payload' );
		}
		return $json;
	}

	public function event_value(): array {
		return array(
			'provider'     => $this->provider,
			'origin'       => $this->origin->slug(),
			'score_raw'    => $this->score_raw,
			'score_max'    => $this->score_max,
			'score_scaled' => $this->score_scaled,
			'percent'      => $this->percent(),
			'success'      => $this->success,
			'completed'    => $this->completed,
			'duration_sec' => $this->duration_sec,
			'attempt_no'   => $this->attempt_no,
			'external_id'  => $this->external_id,
		);
	}

	private static function invalid( string $reason ): never {
		DomainError::raise( ErrorCode::INVALID, array( 'reason' => $reason ) );
	}
}
