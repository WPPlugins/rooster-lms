<?php

namespace RoosterLMS\Live;

use RoosterLMS\Certificates\CertificateRule;

defined( 'ABSPATH' ) || exit;

final class Session {

	public function __construct(
		public readonly int $id,
		public readonly int $unit_id,
		public readonly Placement $placement,
		public readonly int $course_id,
		public readonly ProviderKey $provider,
		public readonly string $provider_ref,
		public readonly int $eroom_post_id,
		public readonly string $timezone,
		public readonly ?string $starts_local,
		public readonly ?string $starts_at,
		public readonly int $duration_min,
		public readonly string $rrule,
		public readonly ?string $ends_at,
		public readonly string $join_url,
		public readonly string $host_url_sealed,
		public readonly string $password,
		public readonly int $join_before_min,
		public readonly bool $orgs_only,
		public readonly array $options,
		public readonly SessionState $state,
		public readonly int $created_by,
		public readonly string $created_at,
		public readonly string $updated_at,
		public readonly int $venue_id = 0,
		public readonly \RoosterLMS\Content\Delivery $delivery = \RoosterLMS\Content\Delivery::ONLINE,
		public readonly int $capacity = 0,
		public readonly string $stream_url_sealed = '',
		public readonly string $studio_url_sealed = '',
		public readonly ?int $certificate_tpl_id = null,
		public readonly CertificateRule $certificate_rule = CertificateRule::EACH_DATE,
		public readonly int $certificate_min_pct = 100
	) {}

	public static function from_row( array $r ): self {
		$options = json_decode( (string) ( $r['options'] ?? '' ), true );
		return new self(
			(int) $r['id'],
			(int) ( $r['unit_id'] ?? 0 ),
			Placement::tryFrom( (int) $r['placement'] ) ?? Placement::STANDALONE,
			(int) ( $r['course_id'] ?? 0 ),
			ProviderKey::tryFrom( (int) $r['provider'] ) ?? ProviderKey::LINK,
			(string) $r['provider_ref'],
			(int) ( $r['eroom_post_id'] ?? 0 ),
			(string) $r['timezone'],
			null === $r['starts_local'] ? null : (string) $r['starts_local'],
			null === $r['starts_at'] ? null : (string) $r['starts_at'],
			(int) $r['duration_min'],
			(string) $r['rrule'],
			null === $r['ends_at'] ? null : (string) $r['ends_at'],
			(string) ( $r['join_url'] ?? '' ),
			(string) ( $r['host_url'] ?? '' ),
			(string) $r['password'],
			(int) $r['join_before_min'],
			1 === (int) $r['orgs_only'],
			is_array( $options ) ? $options : array(),
			SessionState::tryFrom( (int) $r['state'] ) ?? SessionState::TRASHED,
			(int) $r['created_by'],
			(string) $r['created_at'],
			(string) $r['updated_at'],
			(int) ( $r['venue_id'] ?? 0 ),
			\RoosterLMS\Content\Delivery::tryFrom( (int) ( $r['delivery'] ?? 2 ) ) ?? \RoosterLMS\Content\Delivery::ONLINE,
			(int) ( $r['capacity'] ?? 0 ),
			(string) ( $r['stream_url'] ?? '' ),
			(string) ( $r['studio_url'] ?? '' ),
			isset( $r['certificate_tpl_id'] ) ? (int) $r['certificate_tpl_id'] : null,
			CertificateRule::tryFrom( (int) ( $r['certificate_rule'] ?? 1 ) ) ?? CertificateRule::EACH_DATE,
			max( 1, min( 100, (int) ( $r['certificate_min_pct'] ?? 100 ) ) )
		);
	}

	public function to_row(): array {
		return array(
			'id'              => $this->id,
			'unit_id'         => $this->unit_id > 0 ? $this->unit_id : null,
			'placement'       => $this->placement->value,
			'course_id'       => $this->course_id > 0 ? $this->course_id : null,
			'provider'        => $this->provider->value,
			'provider_ref'    => $this->provider_ref,
			'eroom_post_id'   => $this->eroom_post_id > 0 ? $this->eroom_post_id : null,
			'timezone'        => $this->timezone,
			'starts_local'    => $this->starts_local,
			'starts_at'       => $this->starts_at,
			'duration_min'    => $this->duration_min,
			'rrule'           => $this->rrule,
			'ends_at'         => $this->ends_at,
			'join_url'        => '' === $this->join_url ? null : $this->join_url,
			'host_url'        => '' === $this->host_url_sealed ? null : $this->host_url_sealed,
			'password'        => $this->password,
			'join_before_min' => $this->join_before_min,
			'orgs_only'       => $this->orgs_only ? 1 : 0,
			'options'         => array() === $this->options ? null : (string) wp_json_encode( $this->options ),
			'state'           => $this->state->value,
			'created_by'      => $this->created_by,
			'created_at'      => $this->created_at,
			'updated_at'      => $this->updated_at,
			'venue_id'        => $this->venue_id > 0 ? $this->venue_id : null,
			'delivery'        => $this->delivery->value,
			'capacity'        => $this->capacity,
			'stream_url'      => '' === $this->stream_url_sealed ? null : $this->stream_url_sealed,
			'studio_url'      => '' === $this->studio_url_sealed ? null : $this->studio_url_sealed,
			'certificate_tpl_id'  => $this->certificate_tpl_id,
			'certificate_rule'    => $this->certificate_rule->value,
			'certificate_min_pct' => $this->certificate_min_pct,
		);
	}

	public function has_certificate(): bool {
		return null !== $this->certificate_tpl_id;
	}

	public function with( array $columns ): self {
		return self::from_row( array_merge( $this->to_row(), $columns ) );
	}

	public function is_scheduled(): bool {
		return null !== $this->starts_local && null !== $this->starts_at;
	}

	public function is_recurring(): bool {
		return '' !== $this->rrule;
	}

	public function is_active(): bool {
		return SessionState::ACTIVE === $this->state;
	}

	public function start_utc(): ?\DateTimeImmutable {
		return null === $this->starts_at ? null : new \DateTimeImmutable( $this->starts_at, new \DateTimeZone( 'UTC' ) );
	}

	public function option( string $key, mixed $default_value = null ): mixed {
		return array_key_exists( $key, $this->options ) ? $this->options[ $key ] : $default_value;
	}
}
