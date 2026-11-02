<?php

namespace RoosterLMS\Live\Lesson;

use RoosterLMS\Attendance\AttendanceMethod;
use RoosterLMS\Attendance\AttendanceStatus;
use RoosterLMS\Certificates\Certificate;
use RoosterLMS\Certificates\CertificateKind;
use RoosterLMS\Certificates\CertificateRule;
use RoosterLMS\Certificates\CertificateService;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\Session;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class Roster {

	public static function for_viewer( int $occurrence_id, int $viewer ): ?array {
		if ( $viewer <= 0 ) {
			return null;
		}
		$o = Services::live_session_repo()->occurrence( $occurrence_id );
		$s = null === $o ? null : Services::live_session_repo()->get( $o->session_id );
		if ( null === $o || null === $s || $o->is_cancelled() ) {
			return null;
		}
		$scope   = Services::live_visibility()->can_edit( $s, $viewer ) ? 'all' : 'org';
		$managed = 'org' === $scope ? OrgScope::for_user( $viewer )->org_ids( MemberRole::MANAGER->value ) : array();
		if ( 'org' === $scope && array() === $managed ) {
			return null;
		}
		$roster = Services::attendance()->roster( $occurrence_id );
		$ids    = array_map( static fn( array $r ): int => $r['user_id'], $roster );
		if ( 'org' === $scope && array() !== $ids ) {
			$keep  = array();
			$multi = array();
			foreach ( Services::member_repo()->current_for_users( $ids ) as $user_id => $memberships ) {
				foreach ( $memberships as $membership ) {
					if ( in_array( (int) $membership->org_id, $managed, true ) ) {
						if ( count( $memberships ) >= 2 ) {
							$multi[ (int) $user_id ][] = (int) $membership->org_id;
							continue;
						}
						$keep[ (int) $user_id ] = true;
					}
				}
			}
			if ( array() !== $multi ) {
				foreach ( Services::attendance()->viewable_orgs( $s, $multi ) as $user_id => $orgs ) {
					$keep[ (int) $user_id ] = array() !== $orgs || isset( $keep[ (int) $user_id ] );
				}
				$keep = array_filter( $keep );
			}
			$roster = array_values( array_filter( $roster, static fn( array $r ): bool => isset( $keep[ $r['user_id'] ] ) ) );
			$ids    = array_map( static fn( array $r ): int => $r['user_id'], $roster );
		}
		$names = self::names( $ids );
		$certs = array();
		if ( $s->has_certificate() && array() !== $ids ) {
			$series = CertificateRule::SERIES === $s->certificate_rule;
			$certs  = Services::certificate_repo()->by_source( $series ? CertificateKind::SERIES : CertificateKind::OCCURRENCE, $series ? $s->id : $o->id, 2000 );
		}
		$rows = array();
		foreach ( $roster as $r ) {
			$status = $r['mark']['status'] ?? null;
			$cert   = $certs[ $r['user_id'] ] ?? null;
			$rows[] = array(
				'user_id'     => $r['user_id'],
				'name'        => $names[ $r['user_id'] ]['name'] ?? '#' . $r['user_id'],
				'email'       => $names[ $r['user_id'] ]['email'] ?? '',
				'status'      => $status,
				'method'      => $r['mark']['method'] ?? null,
				'marked_at'   => (string) ( $r['mark']['marked_at'] ?? '' ),
				'certificate' => $cert,
				'flag'        => null !== $cert && ! CertificateService::attended( $status?->value ),
			);
		}
		usort(
			$rows,
			static function ( array $a, array $b ): int {
				$by_name = strnatcasecmp( $a['name'], $b['name'] );
				return 0 !== $by_name ? $by_name : $a['user_id'] <=> $b['user_id'];
			}
		);
		return array(
			'session'    => $s,
			'occurrence' => $o,
			'scope'      => $scope,
			'rows'       => $rows,
		);
	}

	public static function save( int $occurrence_id, array $marks, int $viewer, ?Actor $actor = null ): int {
		$roster = self::for_viewer( $occurrence_id, $viewer );
		if ( null === $roster ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$actor   = $actor ?? ( 'all' === $roster['scope'] ? Actor::admin( $viewer ) : Actor::manager( $viewer ) );
		$allowed = array();
		$current = array();
		foreach ( $roster['rows'] as $row ) {
			$allowed[ $row['user_id'] ] = true;
			$current[ $row['user_id'] ] = $row['status'];
		}
		$set     = array();
		$changed = 0;
		foreach ( $marks as $user_id => $slug ) {
			$user_id = (int) $user_id;
			if ( ! isset( $allowed[ $user_id ] ) ) {
				DomainError::raise( ErrorCode::FORBIDDEN );
			}
			$slug = sanitize_key( (string) $slug );
			if ( '' === $slug ) {
				if ( null !== $current[ $user_id ] && Services::attendance()->clear( $occurrence_id, $user_id, $actor ) ) {
					++$changed;
				}
				continue;
			}
			$status = AttendanceStatus::from_slug( $slug );
			if ( null === $status ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'status' ) );
			}
			if ( $current[ $user_id ] !== $status ) {
				$set[ $user_id ] = $status;
			}
		}
		if ( array() !== $set ) {
			$changed += Services::attendance()->mark_many( $occurrence_id, $set, AttendanceMethod::MANUAL, $actor );
		}
		return $changed;
	}

	public static function csv( array $roster ): string {
		$lines = array( array( __( 'Name', 'rooster-lms' ), __( 'E-mail', 'rooster-lms' ), __( 'Status', 'rooster-lms' ), __( 'How', 'rooster-lms' ), __( 'Marked at (UTC)', 'rooster-lms' ) ) );
		foreach ( $roster['rows'] as $row ) {
			$lines[] = array(
				$row['name'],
				$row['email'],
				null === $row['status'] ? '' : self::status_label( $row['status'] ),
				null === $row['method'] ? '' : self::method_label( $row['method'] ),
				$row['marked_at'],
			);
		}
		$out = "\xEF\xBB\xBF";
		foreach ( $lines as $line ) {
			$cells = array();
			foreach ( $line as $cell ) {
				$cell = (string) $cell;
				if ( '' !== $cell && in_array( $cell[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
					$cell = "'" . $cell;
				}
				$cells[] = '"' . str_replace( '"', '""', $cell ) . '"';
			}
			$out .= implode( ',', $cells ) . "\r\n";
		}
		return $out;
	}

	public static function status_label( AttendanceStatus $status ): string {
		return match ( $status ) {
			AttendanceStatus::PRESENT => __( 'Present', 'rooster-lms' ),
			AttendanceStatus::LATE => __( 'Late', 'rooster-lms' ),
			AttendanceStatus::ABSENT => __( 'Absent', 'rooster-lms' ),
			AttendanceStatus::EXCUSED => __( 'Excused', 'rooster-lms' ),
		};
	}

	public static function method_label( AttendanceMethod $method ): string {
		return match ( $method ) {
			AttendanceMethod::QR => __( 'QR check-in', 'rooster-lms' ),
			AttendanceMethod::ZOOM => __( 'Zoom report', 'rooster-lms' ),
			AttendanceMethod::PROVIDER => __( 'Meeting provider report', 'rooster-lms' ),
			AttendanceMethod::DOOR => __( 'Door check-in', 'rooster-lms' ),
			AttendanceMethod::MATERIAL_QR => __( 'Material QR scan', 'rooster-lms' ),
			default => __( 'By hand', 'rooster-lms' ),
		};
	}

	private static function names( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;
		$out = array();
		foreach ( Db::rows( 'SELECT ID, display_name, user_email FROM %i WHERE ID IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $wpdb->users ), $ids ) ) as $row ) {
			$out[ (int) $row['ID'] ] = array(
				'name'  => (string) $row['display_name'],
				'email' => (string) $row['user_email'],
			);
		}
		return $out;
	}
}
