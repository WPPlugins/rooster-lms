<?php

namespace RoosterLMS\Admin\CourseLearners;

use RoosterLMS\Admin\Tables\CourseLearnersTable;
use RoosterLMS\Certificates\CertificateKind;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\DbError;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\BulkSelection;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\Enrolment\GrantOutcome;
use RoosterLMS\Enrolment\GrantSource;
use RoosterLMS\Spreadsheet\Sheet;

defined( 'ABSPATH' ) || exit;

final class Learners {

	public const MAX_ADD = 200;

	public const MAX_IMPORT = 2000;

	public static function summary( int $course_id ): array {
		global $wpdb;
		$counted = SqlPart::of( 'e.status = ' . (int) EnrolmentStatus::ACTIVE->value )->add( CourseLearnersTable::counted_sql() );
		$row     = Db::row(
			SqlPart::of( 'SELECT COALESCE(SUM(' )->add( $counted )->add( '), 0) AS learners,
				COALESCE(SUM(' )->add( $counted )->add( ' AND p.status = 2), 0) AS completed,
				COALESCE(SUM(' )->add( $counted )->add( ' AND p.status = 1), 0) AS in_progress, ' )->add( SqlPart::of(
				'COALESCE(SUM(e.status IN (%d, %d)), 0) AS former,
					( SELECT COUNT(*) FROM %i c WHERE c.course_id = %d AND c.kind = %d AND c.revoked_at IS NULL ) AS certificates
				FROM %i e LEFT JOIN %i p ON p.user_id = e.user_id AND p.course_id = e.course_id AND p.cycle = e.cycle
				WHERE e.course_id = %d',
				EnrolmentStatus::ENDED->value,
				EnrolmentStatus::EXPIRED->value,
				Db::table( 'certificates' ),
				$course_id,
				CertificateKind::COURSE->value,
				Db::table( 'enrolments' ),
				Db::table( 'progress' ),
				$course_id
			) )
		);
		$learners  = (int) ( $row['learners'] ?? 0 );
		$completed = (int) ( $row['completed'] ?? 0 );
		$going     = (int) ( $row['in_progress'] ?? 0 );
		return array(
			'learners'     => $learners,
			'completed'    => $completed,
			'in_progress'  => $going,
			'not_started'  => max( 0, $learners - $completed - $going ),
			'former'       => (int) ( $row['former'] ?? 0 ),
			'certificates' => (int) ( $row['certificates'] ?? 0 ),
		);
	}

	public static function add( int $course_id, array $user_ids, Actor $actor ): array {
		$out   = array( 0, 0, 0 );
		$users = array_slice( array_values( array_unique( array_filter( array_map( 'intval', $user_ids ), static fn( int $id ): bool => $id > 0 ) ) ), 0, self::MAX_ADD );
		if ( array() === $users ) {
			return $out;
		}
		$enrolled = array_flip(
			array_map(
				'intval',
				Db::col( 'SELECT user_id FROM %i WHERE course_id = %d AND status = %d AND user_id IN (' . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ')', array_merge( array( Db::table( 'enrolments' ), $course_id, EnrolmentStatus::ACTIVE->value ), $users ) )
			)
		);
		foreach ( $users as $user_id ) {
			if ( isset( $enrolled[ $user_id ] ) ) {
				++$out[1];
				continue;
			}
			try {
				$result = Services::grants()->grant( 0, $user_id, $course_id, GrantSource::MANUAL, $actor );
				++$out[ in_array( $result->outcome, array( GrantOutcome::CREATED, GrantOutcome::REACTIVATED ), true ) ? 0 : 1 ];
			} catch ( DomainError | DbError $e ) {
				unset( $e );
				++$out[2];
			}
		}
		return $out;
	}

	public static function remove( int $course_id, int $user_id, Actor $actor ): int {
		$orgs = array_map( 'intval', Db::col( 'SELECT DISTINCT org_id FROM %i WHERE user_id = %d AND course_id = %d AND revoked_at IS NULL ORDER BY org_id', Db::table( 'grants' ), $user_id, $course_id ) );
		if ( array() === $orgs ) {
			return 0;
		}
		return (int) Transaction::run(
			static function () use ( $orgs, $course_id, $user_id, $actor ): int {
				$done = 0;
				foreach ( $orgs as $org_id ) {
					$result = Services::grants()->revoke( $org_id, $user_id, $course_id, null, $actor );
					$done  += GrantOutcome::REVOKED === $result->outcome ? 1 : 0;
				}
				return $done;
			}
		);
	}

	public static function users_of( Sheet $sheet ): array {
		$values = array();
		$rows   = 0;
		foreach ( $sheet->rows() as $cells ) {
			$first = '';
			foreach ( $cells as $cell ) {
				$text = trim( (string) $cell );
				if ( '' !== $text ) {
					$first = $text;
					break;
				}
			}
			if ( '' === $first ) {
				continue;
			}
			++$rows;
			$values[] = $first;
			if ( $rows >= self::MAX_IMPORT ) {
				break;
			}
		}
		$emails = array();
		$logins = array();
		$ids    = array();
		foreach ( $values as $value ) {
			if ( str_contains( $value, '@' ) ) {
				$emails[] = strtolower( sanitize_email( $value ) );
			} elseif ( ctype_digit( $value ) ) {
				$ids[] = (int) $value;
			} else {
				$logins[] = sanitize_user( $value, true );
			}
		}
		$found = self::lookup( array_values( array_filter( array_unique( $emails ) ) ), array_values( array_filter( array_unique( $logins ) ) ), array_values( array_filter( array_unique( $ids ) ) ) );
		$users = array();
		$miss  = 0;
		foreach ( $values as $value ) {
			$key = str_contains( $value, '@' ) ? 'e:' . strtolower( sanitize_email( $value ) ) : ( ctype_digit( $value ) ? 'i:' . (int) $value : 'l:' . strtolower( sanitize_user( $value, true ) ) );
			if ( isset( $found[ $key ] ) ) {
				$users[ $found[ $key ] ] = $found[ $key ];
			} else {
				++$miss;
			}
		}
		$head = strtolower( $values[0] ?? '' );
		if ( $miss > 0 && in_array( $head, array( 'email', 'e-mail', 'user_email', 'login', 'user_login', 'username', 'user', 'id', 'user_id', 'learner' ), true ) ) {
			--$miss;
			--$rows;
		}
		return array(
			'users'   => array_values( $users ),
			'missing' => $miss,
			'rows'    => $rows,
		);
	}

	private static function lookup( array $emails, array $logins, array $ids ): array {
		if ( array() === $emails && array() === $logins && array() === $ids ) {
			return array();
		}
		global $wpdb;
		$where = array();
		$args  = array( $wpdb->users );
		foreach ( array(
			'user_email' => $emails,
			'user_login' => $logins,
		) as $column => $list ) {
			if ( array() !== $list ) {
				$where[] = $column . ' IN (' . implode( ',', array_fill( 0, count( $list ), '%s' ) ) . ')';
				$args    = array_merge( $args, $list );
			}
		}
		if ( array() !== $ids ) {
			$where[] = 'ID IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';
			$args    = array_merge( $args, $ids );
		}
		$out = array();
		foreach ( Db::rows( 'SELECT ID, user_email, user_login FROM %i WHERE ' . implode( ' OR ', $where ), $args ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the conditions are built above from fixed column names and placeholders; every value is a replacement (one merged array).
			$id = (int) $row['ID'];
			$out[ 'e:' . strtolower( (string) $row['user_email'] ) ] = $id;
			$out[ 'l:' . strtolower( (string) $row['user_login'] ) ] = $id;
			$out[ 'i:' . $id ]                                       = $id;
		}
		return $out;
	}

	public static function enrol_list( int $course_id, array $user_ids, Actor $actor ): int {
		$selection = new BulkSelection( 0, array(), array(), array(), array_values( array_map( 'intval', $user_ids ) ), array( $course_id ) );
		$enroller  = Services::bulk_enroller();
		$preview   = $enroller->preview_enrol( $selection, $actor );
		return $enroller->enrol( $selection, $preview->token, false, $actor );
	}
}
