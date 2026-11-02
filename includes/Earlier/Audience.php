<?php

namespace RoosterLMS\Earlier;

use RoosterLMS\Consent\ConsentService;
use RoosterLMS\Consent\OffersConsent;
use RoosterLMS\Content\CourseLinks;
use RoosterLMS\Core\Clock;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\GrantScope;
use RoosterLMS\Enrolment\ScopeKind;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class Audience {

	public const CAP_DAYS = 7;

	public static function courses( Target $target, ?Actor $actor = null ): array {
		$ids = Services::course_links()->earlier_courses( $target->course_id() );
		if ( $target->is_lesson() ) {
			$ids[] = $target->course_id();
		}
		$ids = apply_filters( 'rooster_lms_earlier_learners_courses', $ids, $target->course_id(), $target->unit_id );
		$ids = array_values( array_unique( array_filter( array_map( 'intval', is_array( $ids ) ? $ids : array() ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( null !== $actor && array() !== $ids && ! $actor->is_trusted() ) {
			Services::course_repo()->get_many( $ids );
			$own = $target->course_id();
			$ids = array_values( array_filter( $ids, static fn( int $id ): bool => $id === $own || CourseLinks::may_link_to( $id, $actor ) ) );
		}
		sort( $ids );
		return $ids;
	}

	public static function count( Target $target, array $courses, array $options = array() ): int {
		$where = self::where( $target, $courses, $options );
		if ( $where->is_empty() ) {
			return 0;
		}
		global $wpdb;
		$sql = SqlPart::of( 'SELECT /* outside-tx */ COUNT(DISTINCT e.user_id) FROM %i e LEFT JOIN %i p ON p.user_id = e.user_id WHERE ', Db::table( 'enrolments' ), Db::table( 'people' ) )->add( $where );
		return (int) Db::value( $sql );
	}

	public static function batch( Target $target, array $courses, array $options, int $after, int $limit ): array {
		$where = self::where( $target, $courses, $options );
		if ( $where->is_empty() ) {
			return array();
		}
		global $wpdb;
		$sql = SqlPart::of( 'SELECT /* outside-tx */ DISTINCT e.user_id FROM %i e LEFT JOIN %i p ON p.user_id = e.user_id WHERE e.user_id > %d AND ', Db::table( 'enrolments' ), Db::table( 'people' ), max( 0, $after ) )->add( $where )->add( SqlPart::of( ' ORDER BY e.user_id LIMIT %d', max( 1, $limit ) ) );
		return array_map( 'intval', Db::col( $sql ) );
	}

	public static function includes( Target $target, array $courses, array $options, int $user_id ): bool {
		$where = self::where( $target, $courses, $options );
		if ( $where->is_empty() || $user_id <= 0 ) {
			return false;
		}
		global $wpdb;
		$sql = SqlPart::of( 'SELECT /* outside-tx */ e.user_id FROM %i e LEFT JOIN %i p ON p.user_id = e.user_id WHERE e.user_id = %d AND ', Db::table( 'enrolments' ), Db::table( 'people' ), $user_id )->add( $where )->add( ' LIMIT 1' );
		return null !== Db::value( $sql );
	}

	public static function holds( Target $target, int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		return null !== Db::value( self::holds_sql( $target, (string) $user_id )->add( ' LIMIT 1 /* outside-tx */' ) );
	}

	private static function where( Target $target, array $courses, array $options ): SqlPart {
		$courses = array_values( array_unique( array_filter( array_map( 'intval', $courses ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $courses ) {
			return SqlPart::of( '' );
		}
		global $wpdb;
		$verb  = Verb::OFFER_NOTICE_SENT->value;
		$parts = array(
			SqlPart::of( 'e.course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ')', $courses ),
			SqlPart::of( 'NOT EXISTS ( SELECT 1 FROM %i cs WHERE cs.course_id = e.course_id AND cs.user_id = e.user_id )', Db::table( 'course_staff' ) ),
			self::consent_sql(),
			SqlPart::of( 'NOT EXISTS ( ' )->add( self::holds_sql( $target, 'e.user_id' ) )->add( ' )' ),
			SqlPart::of( 'NOT EXISTS ( SELECT 1 FROM %i n WHERE n.user_id = e.user_id AND n.course_id = %d AND n.verb = %d AND n.item_id = %d )', Db::table( 'events' ), $target->course_id(), $verb, $target->unit_id ),
		);
		if ( self::weekly_cap() > 0 ) {
			$since   = gmdate( 'Y-m-d H:i:s', Clock::timestamp() - self::CAP_DAYS * DAY_IN_SECONDS );
			$parts[] = SqlPart::of( '( ( SELECT COUNT(*) FROM %i w WHERE w.user_id = e.user_id AND w.verb = %d AND w.occurred_at >= %s ) + ( SELECT COUNT(*) FROM %i iv WHERE iv.user_id = e.user_id AND iv.sent_at >= %s ) ) < %d', Db::table( 'events' ), $verb, $since, Db::table( 'invitees' ), $since, self::weekly_cap() );
		}
		$extra = apply_filters( 'rooster_lms_earlier_learners_where', array(), $target->course_id(), $target->unit_id, $options );
		foreach ( is_array( $extra ) ? $extra : array() as $condition ) {
			if ( is_string( $condition ) && '' !== trim( $condition ) ) {
				$parts[] = SqlPart::of( '( ' . $condition . ' )' );
			}
		}
		return SqlPart::join( ' AND ', $parts );
	}

	private static function consent_sql(): SqlPart {
		global $wpdb;
		if ( ! ConsentService::soft_optin() ) {
			return SqlPart::of( 'p.notify_offers = %d', OffersConsent::YES->value );
		}
		return SqlPart::of(
			'( p.notify_offers IN (%d, %d) OR ( COALESCE( p.notify_offers, %d ) = %d AND EXISTS ( SELECT 1 FROM %i s WHERE s.user_id = e.user_id ) ) )',
			OffersConsent::YES->value,
			OffersConsent::SOFT->value,
			OffersConsent::NOT_ASKED->value,
			OffersConsent::NOT_ASKED->value,
			Db::table( 'sales' )
		);
	}

	private static function holds_sql( Target $target, string $user_column ): SqlPart {
		global $wpdb;
		$sql = SqlPart::of( 'SELECT 1 FROM ' )->add( SqlPart::of( '%i', Db::table( 'grants' ) ) )->add( ' h WHERE h.user_id = ' . $user_column )->add( SqlPart::of( ' AND h.course_id = %d AND h.revoked_at IS NULL', $target->course_id() ) );
		if ( ! $target->is_lesson() ) {
			return $sql;
		}
		return $sql->add( SqlPart::of(
			' AND ( ( h.sources & %d ) <> 0 OR NOT EXISTS ( SELECT 1 FROM %i g0 WHERE g0.grant_id = h.id ) OR EXISTS ( SELECT 1 FROM %i g1 WHERE g1.grant_id = h.id AND ( ( g1.kind = %d AND g1.scope_id = %d ) OR ( g1.kind = %d AND g1.scope_id = %d ) ) ) )',
			GrantScope::WHOLE_SOURCES,
			Db::table( 'grant_scope' ),
			Db::table( 'grant_scope' ),
			ScopeKind::ITEM->value,
			$target->item_id,
			ScopeKind::SECTION->value,
			$target->section_id
		) );
	}

	public static function weekly_cap(): int {
		return max( 0, (int) Settings::get( 'offers_weekly_cap' ) );
	}
}
