<?php

namespace RoosterLMS\S1b;

use RoosterLMS\Core\Clock;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\ChangeResult;
use RoosterLMS\I18n\Format;
use RoosterLMS\Plans\AssignmentSource;
use RoosterLMS\Plans\AssignmentStatus;
use RoosterLMS\Plans\PlanAssignment;
use RoosterLMS\Plans\PlanKind;
use RoosterLMS\Plans\PlanPeriod;
use RoosterLMS\Plans\PlanStatus;

defined( 'ABSPATH' ) || exit;

final class OrgPlan {

	public const OPS = array( 'assign', 'extend', 'seats', 'cancel' );

	public static function current( int $org_id ): ?PlanAssignment {
		$open = Services::plan_repo()->open_for_org( $org_id );
		if ( null !== $open ) {
			return $open;
		}
		$history = Services::plan_repo()->history( $org_id );
		return isset( $history[0] ) && AssignmentStatus::LAPSED === $history[0]->status ? $history[0] : null;
	}

	public static function summary( int $org_id, string $lang ): array {
		$org = Services::org_repo()->get( $org_id );
		if ( null === $org ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$history = Services::plan_repo()->history( $org_id );
		$current = self::current( $org_id );
		$titles  = self::titles( array_merge( array_map( static fn( PlanAssignment $a ): int => $a->plan_id, $history ), null === $current ? array() : array( $current->plan_id ) ), $lang );
		return array(
			'org_id'     => $org_id,
			'seat_limit' => $org->seat_limit,
			'seats_used' => Services::plan_repo()->seats_in_use( $org_id ),
			'current'    => null === $current ? null : self::assignment( $current, $titles ),
			'history'    => array_map( static fn( PlanAssignment $a ): array => self::assignment( $a, $titles ), $history ),
			'banner'     => null === $current ? '' : self::banner( $current, $titles[ $current->plan_id ] ?? '' ),
		);
	}

	public static function assignment( PlanAssignment $a, array $titles ): array {
		return array(
			'id'            => $a->id,
			'plan_id'       => $a->plan_id,
			'plan'          => (string) ( $titles[ $a->plan_id ] ?? '' ),
			'status'        => $a->status->slug(),
			'status_label'  => self::status_label( $a->status ),
			'seats'         => $a->seats,
			'source'        => $a->source->slug(),
			'starts_at'     => $a->starts_at,
			'ends_at'       => $a->ends_at,
			'grace_ends_at' => $a->grace_ends_at,
		);
	}

	public static function banner( PlanAssignment $a, string $title ): string {
		if ( AssignmentStatus::GRACE === $a->status ) {
			return sprintf(
				/* translators: 1: plan name, 2: date the courses are suspended. */
				__( 'Your plan “%1$s” has ended. Your people keep their courses until %2$s; renew the plan to keep them after that.', 'rooster-lms' ),
				$title,
				Format::date( $a->grace_ends_at )
			);
		}
		if ( AssignmentStatus::LAPSED === $a->status ) {
			return sprintf(
				/* translators: %s: plan name. */
				__( 'Your plan “%s” has lapsed: the courses it gave are suspended. Progress and certificates are kept; renewing the plan restores the courses. Job-role changes do not bring the plan\'s courses back meanwhile.', 'rooster-lms' ),
				$title
			);
		}
		return '';
	}

	public static function status_label( AssignmentStatus $status ): string {
		return match ( $status ) {
			AssignmentStatus::PENDING => __( 'Pending', 'rooster-lms' ),
			AssignmentStatus::ACTIVE => __( 'Active', 'rooster-lms' ),
			AssignmentStatus::GRACE => __( 'In grace', 'rooster-lms' ),
			AssignmentStatus::LAPSED => __( 'Lapsed', 'rooster-lms' ),
			AssignmentStatus::CANCELLED => __( 'Cancelled', 'rooster-lms' ),
		};
	}

	public static function source_label( AssignmentSource $source ): string {
		return match ( $source ) {
			AssignmentSource::MANUAL => __( 'By hand', 'rooster-lms' ),
			AssignmentSource::ORDER => _x( 'Order', 'WooCommerce order', 'rooster-lms' ),
			AssignmentSource::SUBSCRIPTION => __( 'Subscription', 'rooster-lms' ),
			AssignmentSource::APPLICATION => __( 'Application', 'rooster-lms' ),
			AssignmentSource::IMPORT => __( 'Import', 'rooster-lms' ),
		};
	}

	public static function titles( array $plan_ids, string $lang ): array {
		$plan_ids = array_values( array_unique( array_filter( array_map( 'intval', $plan_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $plan_ids ) {
			return array();
		}
		$posts = Services::plan_repo()->posts( $plan_ids, $lang );
		if ( array() !== $posts ) {
			_prime_post_caches( array_values( $posts ), false, false );
		}
		$out = array();
		foreach ( $plan_ids as $id ) {
			$title      = isset( $posts[ $id ] ) ? Services::posts()->title( $posts[ $id ] ) : '';
			$out[ $id ] = '' !== trim( $title ) ? $title : sprintf(
				/* translators: %d: plan ID. */
				__( 'Plan %d', 'rooster-lms' ),
				$id
			);
		}
		return $out;
	}

	public static function choices( string $lang, PlanKind $kind = PlanKind::ORGANISATION ): array {
		$plans = Services::plan_repo()->list( array( PlanStatus::ACTIVE, PlanStatus::HIDDEN ), $kind );
		return self::titles( array_map( static fn( $p ): int => $p->id, $plans ), $lang );
	}

	public static function preview( int $org_id, int $plan_id, string $lang ): array {
		$plan = Services::plan_repo()->get( $plan_id );
		if ( null === $plan || PlanKind::ORGANISATION !== $plan->kind ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'plan' ) );
		}
		$current = Services::plan_repo()->open_for_org( $org_id );
		$before  = null === $current ? array() : Services::plan_repo()->course_ids( $current->plan_id );
		$after   = Services::plan_repo()->course_ids( $plan_id );
		$added   = array_values( array_diff( $after, $before ) );
		$removed = array_values( array_diff( $before, $after ) );
		$live  = Services::course_repo()->get_many( $added );
		$added = array_values( array_filter( $added, static fn( int $id ): bool => isset( $live[ $id ] ) && $live[ $id ]->is_active() ) );
		$titles  = array();
		foreach ( Services::posts()->titles( \RoosterLMS\Content\ObjectType::COURSE, array_merge( $added, $removed ), $lang ) as $id => $entry ) {
			$titles[ (int) $id ] = (string) $entry['title'];
		}
		$used = Services::plan_repo()->seats_in_use( $org_id );
		return array(
			'added'      => array_intersect_key( $titles, array_flip( $added ) ),
			'removed'    => array_intersect_key( $titles, array_flip( $removed ) ),
			'seats'      => $plan->seat_limit,
			'seats_used' => $used,
			'seats_ok'   => null === $plan->seat_limit || $plan->seat_limit >= $used,
		);
	}

	public static function apply( int $org_id, string $op, array $in, Actor $actor ): array {
		if ( null === Services::org_repo()->get( $org_id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$assignments = Services::plan_assignments();
		if ( 'assign' === $op ) {
			$result = $assignments->assign_org(
				(int) ( $in['plan_id'] ?? 0 ),
				$org_id,
				$actor,
				array(
					'source'  => AssignmentSource::MANUAL,
					'confirm' => (string) ( $in['confirm'] ?? '' ),
				)
			);
			return array(
				'op'         => $op,
				'assignment' => $result->assignment,
				'change'     => $result->change,
			);
		}
		if ( ! in_array( $op, self::OPS, true ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'op' ) );
		}
		$current = self::current( $org_id );
		if ( null === $current ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'assignment' ) );
		}
		if ( 'extend' === $op ) {
			$a = $assignments->extend( $current->id, self::end_of( $current, (string) ( $in['ends_at'] ?? '' ) ), $actor );
		} elseif ( 'seats' === $op ) {
			$seats = $in['seats'] ?? null;
			$seats = null === $seats || '' === $seats ? null : (int) $seats;
			$a     = $assignments->set_seats( $current->id, $seats, $actor );
		} else {
			$a = $assignments->cancel( $current->id, $actor );
		}
		return array(
			'op'         => $op,
			'assignment' => $a,
			'change'     => ChangeResult::none(),
		);
	}

	public static function end_of( PlanAssignment $a, string $date ): ?string {
		$date = trim( $date );
		if ( '' !== $date ) {
			if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'ends_at' ) );
			}
			$local = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $date . ' 23:59:59', wp_timezone() );
			if ( false === $local ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'ends_at' ) );
			}
			return $local->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		}
		$plan = Services::plan_repo()->get( $a->plan_id );
		if ( null === $plan || PlanPeriod::ONE_OFF === $plan->period ) {
			return null;
		}
		$now  = Clock::now();
		$from = null !== $a->ends_at && $a->ends_at > $now ? $a->ends_at : $now;
		return $plan->term_end( $from );
	}
}
