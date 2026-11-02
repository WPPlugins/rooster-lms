<?php

namespace RoosterLMS\Messages;

use RoosterLMS\Notify\NotificationKey;

defined( 'ABSPATH' ) || exit;

final class Template {

	public const CUSTOM = 'custom';

	public const LIVE_LESSON = 'live_lesson';

	public const TEXT = 1;

	public const HTML = 2;

	public function __construct(
		public readonly int $id,
		public readonly string $msg_key,
		public readonly Side $side,
		public readonly int $channel,
		public readonly string $slot,
		public readonly int $parent_id,
		public readonly bool $enabled,
		public readonly string $custom_name,
		public readonly string $subject,
		public readonly string $body,
		public readonly int $body_format,
		public readonly string $trigger_key,
		public readonly Timing $timing,
		public readonly int $offset_min,
		public readonly string $at_time,
		public readonly int $min_lead_min,
		public readonly ScopeType $scope_type,
		public readonly array $scope_ids,
		public readonly bool $only_this,
		public readonly int $staff_roles,
		public readonly int $sort,
		public readonly int $updated_by,
		public readonly string $updated_at
	) {}

	public static function from_row( array $row ): self {
		$ids = json_decode( (string) ( $row['scope_ids'] ?? '[]' ), true );
		return new self(
			(int) $row['id'],
			(string) $row['msg_key'],
			Side::tryFrom( (int) $row['side'] ) ?? Side::LEARNER,
			(int) $row['channel'],
			(string) $row['slot'],
			(int) $row['parent_id'],
			(bool) (int) $row['enabled'],
			(string) $row['custom_name'],
			(string) $row['subject'],
			(string) $row['body'],
			self::HTML === (int) $row['body_format'] ? self::HTML : self::TEXT,
			(string) $row['trigger_key'],
			Timing::tryFrom( (int) $row['timing'] ) ?? Timing::ON_EVENT,
			(int) $row['offset_min'],
			(string) $row['at_time'],
			(int) $row['min_lead_min'],
			ScopeType::tryFrom( (int) $row['scope_type'] ) ?? ScopeType::SITE,
			is_array( $ids ) ? array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) ) : array(),
			(bool) (int) $row['only_this'],
			(int) $row['staff_roles'],
			(int) $row['sort'],
			(int) $row['updated_by'],
			(string) $row['updated_at']
		);
	}

	public function is_default(): bool {
		return '' === $this->slot && ScopeType::SITE === $this->scope_type && 0 === $this->parent_id;
	}

	public function is_custom(): bool {
		return self::CUSTOM === $this->msg_key;
	}

	public function is_override(): bool {
		return $this->parent_id > 0;
	}

	public function is_timed(): bool {
		return $this->timing->is_timed();
	}

	public function key(): ?NotificationKey {
		return NotificationKey::tryFrom( $this->msg_key );
	}

	public function trigger(): string {
		return $this->is_custom() ? $this->trigger_key : $this->msg_key;
	}

	public function on_live_lesson(): bool {
		if ( ! $this->is_timed() ) {
			return false;
		}
		if ( $this->is_custom() ) {
			return '' === $this->trigger_key || self::LIVE_LESSON === $this->trigger_key;
		}
		return null !== $this->key() && $this->key()->is_live();
	}

	public function send_at( int $anchor, \DateTimeZone $zone ): ?int {
		switch ( $this->timing ) {
			case Timing::BEFORE:
				return $anchor - max( 0, $this->offset_min ) * MINUTE_IN_SECONDS;
			case Timing::AFTER:
				return $anchor + max( 0, $this->offset_min ) * MINUTE_IN_SECONDS;
			case Timing::AT_TIME:
				$time = 1 === preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', $this->at_time, $m ) ? array( (int) $m[1], (int) $m[2] ) : array( 9, 0 );
				$day  = ( new \DateTimeImmutable( '@' . $anchor ) )->setTimezone( $zone )->setTime( $time[0], $time[1] );
				$days = intdiv( $this->offset_min, 1440 );
				if ( 0 !== $days ) {
					$day = $day->modify( ( $days > 0 ? '+' : '' ) . $days . ' days' );
				}
				return $day->getTimestamp();
			default:
				return null;
		}
	}

	public function to_array(): array {
		return array(
			'id'           => $this->id,
			'msg_key'      => $this->msg_key,
			'side'         => $this->side->slug(),
			'channel'      => $this->channel,
			'is_default'   => $this->is_default(),
			'parent_id'    => $this->parent_id,
			'enabled'      => $this->enabled,
			'custom_name'  => $this->custom_name,
			'subject'      => $this->subject,
			'body'         => $this->body,
			'body_format'  => self::HTML === $this->body_format ? 'html' : 'text',
			'trigger_key'  => $this->trigger_key,
			'timing'       => $this->timing->slug(),
			'offset_min'   => $this->offset_min,
			'at_time'      => $this->at_time,
			'min_lead_min' => $this->min_lead_min,
			'scope_type'   => $this->scope_type->slug(),
			'scope_ids'    => $this->scope_ids,
			'only_this'    => $this->only_this,
			'staff_roles'  => StaffRoles::slugs( $this->staff_roles ),
			'sort'         => $this->sort,
			'updated_at'   => $this->updated_at,
		);
	}
}
