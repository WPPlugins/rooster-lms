<?php

namespace RoosterLMS\Import\LearnPress\Steps;

use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\Enrolment\GrantSource;
use RoosterLMS\Enrolment\ImportedGrant;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnPress\Maps;
use RoosterLMS\Import\LearnPress\Reader;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\TimeRules;

defined( 'ABSPATH' ) || exit;

final class GrantsStep extends LpStep {

	public function key(): string {
		return 'grants';
	}

	protected function source_type(): string {
		return 'enrol';
	}

	protected function object_type(): ImportObject {
		return ImportObject::GRANT;
	}

	public const SCAN_PAGES = 10;

	public static function pairs( string $after, int $limit, ?string &$more = null ): array {
		$more                            = null;
		$limit                           = max( 1, $limit );
		list( $from_user, $from_course ) = array_map( 'intval', array_pad( explode( ':', $after ), 2, 0 ) );
		$next                            = max( 0, $from_user - 1 );
		$pairs                           = array();
		for ( $page = 1; $page <= self::SCAN_PAGES; ++$page ) {
			$users = Reader::users_with_items( array( Reader::COURSE ), $next, $limit );
			if ( array() === $users ) {
				break;
			}
			$next  = (int) end( $users );
			$rows  = Reader::user_items_of( $users, array( Reader::COURSE ) );
			$posts = array();
			foreach ( $rows as $list ) {
				foreach ( $list as $row ) {
					$posts[] = $row['item'];
				}
			}
			$courses = Maps::courses( $posts );
			foreach ( $rows as $user => $list ) {
				foreach ( $list as $row ) {
					$course = $courses[ $row['item'] ] ?? 0;
					if ( $course <= 0 || array( $user, $course ) <= array( $from_user, $from_course ) ) {
						continue;
					}
					$key = $user . ':' . $course;
					if ( ! isset( $pairs[ $key ] ) ) {
						$pairs[ $key ] = array(
							'user'   => (int) $user,
							'course' => $course,
							'rows'   => array(),
						);
					}
					$pairs[ $key ]['rows'][] = $row;
				}
			}
			if ( count( $users ) < $limit || count( $pairs ) >= $limit ) {
				break;
			}
			if ( self::SCAN_PAGES === $page ) {
				$more = $next . ':' . PHP_INT_MAX;
			}
		}
		uksort(
			$pairs,
			static function ( string $a, string $b ): int {
				return array_map( 'intval', explode( ':', $a ) ) <=> array_map( 'intval', explode( ':', $b ) );
			}
		);
		$pairs = array_slice( $pairs, 0, $limit, true );
		foreach ( $pairs as $key => $pair ) {
			$pairs[ $key ]['periods'] = self::periods( $pair['rows'] );
		}
		return $pairs;
	}

	public static function periods( array $rows ): array {
		$cycles = array();
		$posts  = array();
		foreach ( $rows as $row ) {
			$post           = (int) $row['item'];
			$n              = $posts[ $post ] ?? 0;
			$posts[ $post ] = $n + 1;
			$cycles[ $n ][] = $row;
		}
		ksort( $cycles );
		$out = array();
		foreach ( $cycles as $members ) {
			$best  = null;
			$start = null;
			$end   = null;
			foreach ( $members as $row ) {
				if ( null === $best || array( self::rank( $row ), (int) $row['id'] ) > array( self::rank( $best ), (int) $best['id'] ) ) {
					$best = $row;
				}
				$at    = TimeRules::from_utc( $row['start'] );
				$start = null === $at ? $start : ( null === $start ? $at : min( $start, $at ) );
				$done  = 'passed' === $row['graduation'] ? TimeRules::from_utc( $row['end'] ) : null;
				$end   = null === $done ? $end : ( null === $end ? $done : min( $end, $done ) );
			}
			$out[] = array_merge(
				$best,
				array(
					'start' => $start ?? $best['start'],
					'end'   => 'passed' === $best['graduation'] ? $end : $best['end'],
					'ids'   => array_map( static fn( array $r ): int => (int) $r['id'], $members ),
				)
			);
		}
		return $out;
	}

	private static function rank( array $row ): int {
		if ( 'passed' === $row['graduation'] ) {
			return 5;
		}
		if ( in_array( $row['status'], array( 'cancel', 'cancelled' ), true ) ) {
			return 1;
		}
		if ( 'purchased' === $row['status'] && null === TimeRules::from_utc( $row['start'] ) ) {
			return 2;
		}
		return 'failed' === $row['graduation'] ? 3 : 4;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$pairs  = self::pairs( $after, $limit, $this->more );
		$orders = array();
		foreach ( $pairs as $pair ) {
			foreach ( $pair['rows'] as $row ) {
				if ( $row['ref'] > 0 && in_array( $row['ref_type'], array( '', Reader::ORDER ), true ) ) {
					$orders[] = $row['ref'];
				}
			}
		}
		$posts = Reader::posts( $orders );
		foreach ( $pairs as $key => $pair ) {
			$refs = array();
			foreach ( $pair['rows'] as $row ) {
				$order = $posts[ $row['ref'] ] ?? null;
				if ( null !== $order && Reader::ORDER === $order['type'] ) {
					$refs[ $row['ref'] ] = array( $order['status'], $order['date_gmt'] );
				}
			}
			$pairs[ $key ]['orders'] = $refs;
		}
		return $pairs;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		global $wpdb;
		$user   = (int) $data['user'];
		$course = Services::course_repo()->get( (int) $data['course'] );
		if ( array() === RawReader::existing_users( array( $user ) ) ) {
			$this->finding( $c, 'deleted_user', ImportObject::MEMBER, $user, array( 'rows' => count( (array) $data['rows'] ) ) );
			return null;
		}
		if ( null === $course ) {
			return null;
		}
		$rows    = (array) $data['rows'];
		$periods = array_values( (array) ( $data['periods'] ?? self::periods( $rows ) ) );
		$newest  = end( $periods );
		$items   = array_unique( array_map( static fn( array $r ): int => (int) $r['item'], $rows ) );
		$sources = GrantSource::IMPORT->value;
		$start   = null;
		$ordered = null;
		foreach ( $rows as $row ) {
			$at    = TimeRules::from_utc( $row['start'] );
			$start = null === $at ? $start : ( null === $start ? $at : min( $start, $at ) );
			$order = $data['orders'][ $row['ref'] ] ?? null;
			if ( null !== $order ) {
				$ordered = null === $ordered ? TimeRules::from_utc( $order[1] ) : $ordered;
				if ( 'lp-completed' === $order[0] ) {
					$sources |= GrantSource::PURCHASE->value;
				}
			}
		}
		if ( count( $items ) > 1 ) {
			$this->finding( $c, 'translation_conflict', ImportObject::GRANT, $user, array( 'course' => $course->id ) );
		}
		$granted = $start ?? $ordered;
		if ( null === $granted ) {
			$granted = Clock::now();
			$this->finding( $c, 'enrol_date_unknown', ImportObject::GRANT, $user, array( 'course' => $course->id ) );
		}
		$results = Services::grants()->import_grants( 0, $user, array( new ImportedGrant( $course->id, $sources, $granted ) ), $c->actor );
		$result  = $results[ $course->id ] ?? null;
		if ( null === $result ) {
			return null;
		}
		$status = match ( $newest['status'] ) {
			'cancel', 'cancelled' => EnrolmentStatus::ENDED,
			'purchased' => null === TimeRules::from_utc( $newest['start'] ) ? EnrolmentStatus::PENDING : EnrolmentStatus::ACTIVE,
			default => EnrolmentStatus::ACTIVE,
		};
		$latest = TimeRules::from_utc( $newest['start'] ) ?? $granted;
		$days   = (int) Db::value( 'SELECT COALESCE(access_days, 0) FROM %i WHERE id = %d', Db::table( 'courses' ), $course->id );
		$until  = $days > 0 ? gmdate( 'Y-m-d H:i:s', strtotime( $latest . ' UTC' ) + $days * DAY_IN_SECONDS ) : null;
		$ended  = EnrolmentStatus::ENDED === $status ? ( TimeRules::from_utc( $newest['end'] ) ?? $latest ) : null;
		Db::query(
			SqlPart::of( 'UPDATE %i SET status = %d, cycle = %d, enrolled_at = %s, updated_at = %s', Db::table( 'enrolments' ), $status->value, max( 1, min( 65535, count( $periods ) ) ), min( $granted, $latest ), Clock::now() )->add( null === $until ? SqlPart::of( ', access_until = NULL' ) : SqlPart::of( ', access_until = %s', $until ) )->add( null === $ended ? SqlPart::of( ', ended_at = NULL' ) : SqlPart::of( ', ended_at = %s', $ended ) )->add( SqlPart::of( ' WHERE user_id = %d AND course_id = %d', $user, $course->id ) )
		);
		if ( EnrolmentStatus::ACTIVE !== $status ) {
			$this->totals( $c, array( EnrolmentStatus::ENDED === $status ? 'ended' : 'pending' => 1 ) );
		}
		Services::enrolment_repo()->forget( $user );
		return new LmsWrite( ImportObject::GRANT, $result->grant_id );
	}

	protected function unwrite( ImportContext $c, array $entries ): array {
		global $wpdb;
		$ids = RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
		if ( array() === $ids ) {
			return array();
		}
		$pairs = Db::rows( SqlPart::of( 'SELECT DISTINCT user_id, course_id FROM %i WHERE 1 = 1', Db::table( 'grants' ) )->add( SqlPart::and_in( 'id', $ids ) ) );
		Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'grant_scope' ) )->add( SqlPart::and_in( 'grant_id', $ids ) ) );
		Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'grants' ) )->add( SqlPart::and_in( 'id', $ids ) ) );
		foreach ( $pairs as $pair ) {
			$user   = (int) $pair['user_id'];
			$course = (int) $pair['course_id'];
			if ( null !== Db::value( 'SELECT id FROM %i WHERE user_id = %d AND course_id = %d LIMIT 1', Db::table( 'grants' ), $user, $course ) ) {
				continue;
			}
			foreach ( array( 'item_progress', 'progress', 'enrolments' ) as $table ) {
				Db::query( 'DELETE FROM %i WHERE user_id = %d AND course_id = %d', Db::table( $table ), $user, $course );
			}
			Services::enrolment_repo()->forget( $user );
		}
		return $ids;
	}
}
