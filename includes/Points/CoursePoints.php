<?php

namespace RoosterLMS\Points;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class CoursePoints {

	public const COLUMNS = array(
		8  => 'certificate_points',
		15 => 'attendance_points',
	);

	private static array $memo = array();

	public static function of( int $course_id ): array {
		if ( ! isset( self::$memo[ $course_id ] ) ) {
			$row = $course_id > 0 ? Db::row( 'SELECT certificate_points, attendance_points FROM %i WHERE id = %d', Db::table( 'courses' ), $course_id ) : null;
			$out = array();
			foreach ( self::COLUMNS as $event => $column ) {
				$out[ $event ] = null === $row || null === $row[ $column ] ? null : (int) $row[ $column ];
			}
			self::$memo[ $course_id ] = $out;
		}
		return self::$memo[ $course_id ];
	}

	public static function points( int $course_id, PointsEvent $event ): int {
		$rule = Services::points_repo()->rules()[ $event->value ];
		if ( 1 !== $rule['state'] ) {
			return 0;
		}
		$own = isset( self::COLUMNS[ $event->value ] ) && $course_id > 0 ? ( self::of( $course_id )[ $event->value ] ?? null ) : null;
		return $own ?? $rule['points'];
	}

	public static function set( int $course_id, array $values, Actor $actor ): bool {
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		Authorize::edit_post( $actor, $course->home_post_id );
		$now = self::of( $course_id );
		$set = array();
		foreach ( $values as $event => $points ) {
			if ( ! isset( self::COLUMNS[ $event ] ) || ( null !== $points && ( ! is_int( $points ) || $points < 0 || $points > PointsService::MAX_POINTS ) ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'points' ) );
			}
			if ( $points !== $now[ $event ] ) {
				$set[ self::COLUMNS[ $event ] ] = $points;
			}
		}
		if ( array() === $set ) {
			return false;
		}
		Transaction::run(
			static function () use ( $course_id, $set ): void {
				foreach ( $set as $column => $points ) {
					if ( null === $points ) {
						Db::query( 'UPDATE %i SET %i = NULL, updated_at = %s WHERE id = %d', Db::table( 'courses' ), $column, Transaction::now(), $course_id );
					} else {
						Db::query( 'UPDATE %i SET %i = %d, updated_at = %s WHERE id = %d', Db::table( 'courses' ), $column, $points, Transaction::now(), $course_id );
					}
				}
			}
		);
		unset( self::$memo[ $course_id ] );
		Services::course_repo()->forget( array( $course_id ) );
		return true;
	}

	public static function copy( int $from, int $to ): void {
		$values = self::of( $from );
		if ( array() !== array_filter( $values, static fn( $v ): bool => null !== $v ) ) {
			self::set( $to, $values, Actor::system() );
		}
	}

	public static function site( PointsEvent $event ): ?int {
		$rule = Services::points_repo()->rules()[ $event->value ];
		return 1 === $rule['state'] ? $rule['points'] : null;
	}

	public static function forget(): void {
		self::$memo = array();
	}
}
