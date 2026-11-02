<?php

namespace RoosterLMS\Import\LearnDash\Steps;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnDash\LdSite;
use RoosterLMS\Import\LearnDash\LdStep;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Points\PointsEvent;
use RoosterLMS\Points\PointsObject;
use RoosterLMS\Points\PointsService;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class PointsStep extends LdStep {

	public function key(): string {
		return 'points';
	}

	protected function source_type(): string {
		return 'pts';
	}

	protected function object_type(): ImportObject {
		return ImportObject::POINTS;
	}

	private function amounts( ImportContext $c ): array {
		$site = $this->site( $c );
		$map  = $site->course_map( $c->options );
		$out  = array();
		foreach ( $site->course_settings( array_keys( $map ) ) as $post => $s ) {
			$points = (int) round( (float) RawReader::str( $s['course_points'] ?? '' ) );
			if ( LdSite::on( $s['course_points_enabled'] ?? '' ) && $points > 0 && isset( $map[ $post ] ) ) {
				$out[ (int) $map[ $post ] ] = max( $out[ (int) $map[ $post ] ] ?? 0, $points );
			}
		}
		return $out;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$amounts = $this->amounts( $c );
		if ( array() === $amounts ) {
			return array();
		}
		global $wpdb;
		[ $user, $course ] = array_map( 'intval', array_pad( explode( ':', $after ), 2, 0 ) );
		$rows              = Db::rows(
			SqlPart::of( 'SELECT user_id, course_id, completed_at FROM %i WHERE status = %d AND (user_id > %d OR (user_id = %d AND course_id > %d))', Db::table( 'progress' ), ProgressStatus::COMPLETED->value, $user, $user, $course )->add( SqlPart::and_in( 'course_id', array_keys( $amounts ) ) )->add( SqlPart::of( ' ORDER BY user_id, course_id LIMIT %d', max( 1, $limit ) ) )
		);
		$out               = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['user_id'] . ':' . (int) $row['course_id'] ] = array(
				'points' => $amounts[ (int) $row['course_id'] ],
				'at'     => null === $row['completed_at'] ? null : (string) $row['completed_at'],
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		[ $user, $course ] = array_map( 'intval', explode( ':', $key ) );
		if ( null === $data['at'] ) {
			$this->finding( $c, 'points_date_unknown', ImportObject::COURSE, $course, array( 'user' => $user ) );
			return null;
		}
		$have = null !== $entry ? Db::value( 'SELECT id FROM %i WHERE id = %d', Db::table( 'points_ledger' ), $entry->object_id ) : null;
		if ( null !== $have ) {
			Db::query( 'UPDATE %i SET points = %d, created_at = %s WHERE id = %d', Db::table( 'points_ledger' ), (int) $data['points'], (string) $data['at'], (int) $have );
			$id = (int) $have;
		} else {
			$id = PointsService::record( $user, PointsEvent::COURSE_COMPLETED, PointsObject::COURSE, $course, (int) $data['points'], (string) $data['at'] );
		}
		PointsService::recount( array( $user ) );
		return new LmsWrite( ImportObject::POINTS, $id );
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		unset( $cursor, $deadline );
		if ( $c->dry_run ) {
			return null;
		}
		global $wpdb;
		$n = (int) Db::value( "SELECT COUNT(*) FROM %i WHERE meta_key = %s AND meta_value NOT IN ('', '0')", $wpdb->usermeta, 'course_points' );
		if ( $n > 0 ) {
			$this->finding( $c, 'points_given_by_hand', ImportObject::POINTS, 0, array( 'count' => $n ) );
		}
		return null;
	}

	protected function unwrite( ImportContext $c, array $entries ): array {
		$ids = RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
		if ( array() !== $ids ) {
			Transaction::run(
				static function () use ( $ids ): void {
					global $wpdb;
					$users = array_map( 'intval', Db::col( SqlPart::of( 'SELECT DISTINCT user_id FROM %i WHERE 1 = 1', Db::table( 'points_ledger' ) )->add( SqlPart::and_in( 'id', $ids ) ) ) );
					Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'points_ledger' ) )->add( SqlPart::and_in( 'id', $ids ) ) );
					PointsService::recount( $users );
				}
			);
		}
		return $ids;
	}
}
