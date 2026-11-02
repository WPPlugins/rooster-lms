<?php

namespace RoosterLMS\Live\Calendar;

use RoosterLMS\Content\Delivery;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Events\EventQuery;
use RoosterLMS\Events\EventRepository;
use RoosterLMS\Live\ProviderKey;

defined( 'ABSPATH' ) || exit;

final class CalendarFilters {

	public const KEYS = array( 'course', 'courses', 'provider', 'delivery', 'venue', 'category', 'categories', 'city', 'trainer', 'org', 'cancelled' );

	public const MAX_IDS = 50;

	public function __construct(
		public readonly int $course = 0,
		public readonly array $courses = array(),
		public readonly string $provider = '',
		public readonly string $delivery = '',
		public readonly int $venue = 0,
		public readonly int $category = 0,
		public readonly array $categories = array(),
		public readonly string $city = '',
		public readonly int $trainer = 0,
		public readonly int $org = 0,
		public readonly bool $cancelled = false
	) {}

	public static function from_request( \WP_REST_Request $request ): self {
		$values = array();
		foreach ( self::KEYS as $key ) {
			$values[ $key ] = $request->get_param( $key );
		}
		return self::from_array( $values );
	}

	public static function from_array( array $a ): self {
		$ids = static function ( $raw ): array {
			$list = is_array( $raw ) ? $raw : EventQuery::ids( is_scalar( $raw ) ? (string) $raw : '' );
			$out  = array();
			foreach ( $list as $id ) {
				$id = (int) $id;
				if ( $id > 0 && ! in_array( $id, $out, true ) && count( $out ) < self::MAX_IDS ) {
					$out[] = $id;
				}
			}
			return $out;
		};
		$provider = is_scalar( $a['provider'] ?? null ) ? (string) $a['provider'] : '';
		$delivery = is_scalar( $a['delivery'] ?? null ) ? (string) $a['delivery'] : '';
		return new self(
			max( 0, (int) ( $a['course'] ?? 0 ) ),
			$ids( $a['courses'] ?? array() ),
			null !== ProviderKey::from_slug( $provider ) ? $provider : '',
			in_array( $delivery, EventQuery::DELIVERIES, true ) ? $delivery : '',
			max( 0, (int) ( $a['venue'] ?? 0 ) ),
			max( 0, (int) ( $a['category'] ?? 0 ) ),
			$ids( $a['categories'] ?? array() ),
			EventQuery::city( is_scalar( $a['city'] ?? null ) ? (string) $a['city'] : '' ),
			max( 0, (int) ( $a['trainer'] ?? 0 ) ),
			max( 0, (int) ( $a['org'] ?? 0 ) ),
			(bool) filter_var( $a['cancelled'] ?? false, FILTER_VALIDATE_BOOLEAN )
		);
	}

	public function with( array $over ): self {
		return self::from_array( array_merge( $this->to_array( false ), $over ) );
	}

	public function to_array( bool $compact = true ): array {
		$all = array(
			'course'     => $this->course,
			'courses'    => $this->courses,
			'provider'   => $this->provider,
			'delivery'   => $this->delivery,
			'venue'      => $this->venue,
			'category'   => $this->category,
			'categories' => $this->categories,
			'city'       => $this->city,
			'trainer'    => $this->trainer,
			'org'        => $this->org,
			'cancelled'  => $this->cancelled,
		);
		if ( ! $compact ) {
			return $all;
		}
		return array_filter( $all, static fn( $v ): bool => is_bool( $v ) ? $v : ( is_array( $v ) ? array() !== $v : 0 !== $v && '' !== $v ) );
	}

	public function sql( CalendarScope $scope ): SqlPart {
		global $wpdb;
		$sql = SqlPart::of( '' );
		$provider = ProviderKey::from_slug( $this->provider );
		if ( null !== $provider ) {
			$sql = $sql->add( SqlPart::of( ' AND s.provider = %d', $provider->value ) );
		}
		if ( $this->course > 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND s.course_id = %d', $this->course ) );
		}
		if ( array() !== $this->courses ) {
			$sql = $sql->add( SqlPart::of( ' AND s.course_id IN ( SELECT cop.object_id FROM %i cop WHERE cop.object_type = %d AND cop.post_id IN (' . implode( ',', array_fill( 0, count( $this->courses ), '%d' ) ) . ') )', array_merge( array( Db::table( 'object_posts' ), ObjectType::COURSE->value ), $this->courses ) ) );
		}
		$delivery = Delivery::from_slug( $this->delivery );
		if ( '' !== $this->delivery && null !== $delivery ) {
			$sql = $sql->add( SqlPart::of( ' AND s.delivery = %d', $delivery->value ) );
		}
		if ( $this->venue > 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND s.venue_id = %d', $this->venue ) );
		}
		if ( $this->category > 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND ' )->add( EventRepository::terms_sql( array( $this->category ) ) ) );
		}
		if ( array() !== $this->categories ) {
			$sql = $sql->add( SqlPart::of( ' AND ' )->add( EventRepository::terms_sql( $this->categories ) ) );
		}
		if ( '' !== $this->city ) {
			$sql = $sql->add( SqlPart::of( ' AND vn.city = %s', $this->city ) );
		}
		if ( $this->trainer > 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND EXISTS ( SELECT 1 FROM %i stf WHERE stf.course_id = s.course_id AND stf.user_id = %d )', Db::table( 'course_staff' ), $this->trainer ) );
		}
		if ( $this->org > 0 && CalendarScope::ADMIN === $scope->scope ) {
			$sql = $sql->add( SqlPart::of( ' AND EXISTS ( SELECT 1 FROM %i so WHERE so.session_id = s.id AND so.org_id = %d )', Db::table( 'live_session_orgs' ), $this->org ) );
		}
		return $sql;
	}
}
