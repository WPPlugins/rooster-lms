<?php

namespace RoosterLMS\Plans;

defined( 'ABSPATH' ) || exit;

final class Plan {

	public function __construct(
		public readonly int $id,
		public readonly int $home_post_id,
		public readonly PlanKind $kind,
		public readonly PlanStatus $status,
		public readonly ?int $seat_limit,
		public readonly PlanPeriod $period,
		public readonly int $period_count,
		public readonly ?int $display_price_minor,
		public readonly string $currency,
		public readonly int $access_template_id,
		public readonly PlanCta $cta,
		public readonly string $cta_url,
		public readonly int $flow_id,
		public readonly PlanBadge $badge,
		public readonly int $sort,
		public readonly array $settings,
		public readonly string $created_at,
		public readonly string $updated_at
	) {}

	public static function from_row( array $r ): self {
		$settings = json_decode( (string) ( $r['settings'] ?? '' ), true );
		return new self(
			(int) $r['id'],
			(int) ( $r['home_post_id'] ?? 0 ),
			PlanKind::tryFrom( (int) $r['kind'] ) ?? PlanKind::ORGANISATION,
			PlanStatus::tryFrom( (int) $r['status'] ) ?? PlanStatus::HIDDEN,
			null === $r['seat_limit'] ? null : (int) $r['seat_limit'],
			PlanPeriod::tryFrom( (int) $r['period'] ) ?? PlanPeriod::YEAR,
			max( 1, (int) $r['period_count'] ),
			null === $r['display_price_minor'] ? null : (int) $r['display_price_minor'],
			(string) $r['currency'],
			(int) ( $r['access_template_id'] ?? 0 ),
			PlanCta::tryFrom( (int) $r['cta'] ) ?? PlanCta::CONTACT,
			(string) $r['cta_url'],
			(int) ( $r['flow_id'] ?? 0 ),
			PlanBadge::tryFrom( (int) $r['badge'] ) ?? PlanBadge::NONE,
			(int) $r['sort'],
			is_array( $settings ) ? $settings : array(),
			(string) $r['created_at'],
			(string) $r['updated_at']
		);
	}

	public function term_end( string $start ): ?string {
		if ( PlanPeriod::ONE_OFF === $this->period ) {
			return null;
		}
		$unit = PlanPeriod::MONTH === $this->period ? 'month' : 'year';
		return ( new \DateTimeImmutable( $start, new \DateTimeZone( 'UTC' ) ) )->modify( '+' . $this->period_count . ' ' . $unit )->format( 'Y-m-d H:i:s' );
	}

	public function assignable(): bool {
		return PlanStatus::ARCHIVED !== $this->status;
	}
}
