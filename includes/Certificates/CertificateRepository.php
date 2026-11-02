<?php

namespace RoosterLMS\Certificates;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\Session;

defined( 'ABSPATH' ) || exit;

final class CertificateRepository {

	public function get( int $id ): ?Certificate {
		if ( $id <= 0 ) {
			return null;
		}
		$row = Db::row( 'SELECT * FROM %i WHERE id = %d', Db::table( 'certificates' ), $id );
		return null === $row ? null : Certificate::from_row( $row );
	}

	public function by_code( string $code ): ?Certificate {
		$code = CertificateCode::lookup( $code );
		if ( null === $code ) {
			return null;
		}
		$row = Db::row( 'SELECT * FROM %i WHERE code = %s', Db::table( 'certificates' ), $code );
		return null === $row ? null : Certificate::from_row( $row );
	}

	public function for_cycle( int $user_id, int $course_id, int $cycle ): ?Certificate {
		$row = Db::row( 'SELECT * FROM %i WHERE user_id = %d AND course_id = %d AND cycle = %d AND kind = %d AND source_id = 0', Db::table( 'certificates' ), $user_id, $course_id, $cycle, CertificateKind::COURSE->value );
		return null === $row ? null : Certificate::from_row( $row );
	}

	public function for_user( int $user_id, int $after_id = 0, int $limit = 50, ?CertificateKind $kind = null ): array {
		global $wpdb;
		$where = SqlPart::of( 'user_id = %d', $user_id );
		if ( null !== $kind ) {
			$where = $where->add( SqlPart::of( ' AND kind = %d', $kind->value ) );
		}
		if ( $after_id > 0 ) {
			$where = $where->add( SqlPart::of( ' AND id < %d', $after_id ) );
		}
		$sql = SqlPart::of( 'SELECT * FROM %i WHERE ', Db::table( 'certificates' ) )->add( $where )->add( SqlPart::of( ' ORDER BY id DESC LIMIT %d', max( 1, min( 100, $limit ) ) ) );
		return array_map( array( Certificate::class, 'from_row' ), Db::rows( $sql ) );
	}

	public function for_course( int $course_id, int $after_id = 0, int $limit = 50 ): array {
		global $wpdb;
		$sql = $after_id > 0
			? SqlPart::of( 'SELECT * FROM %i WHERE course_id = %d AND kind = %d AND id < %d ORDER BY id DESC LIMIT %d', Db::table( 'certificates' ), $course_id, CertificateKind::COURSE->value, $after_id, max( 1, min( 100, $limit ) ) )
			: SqlPart::of( 'SELECT * FROM %i WHERE course_id = %d AND kind = %d ORDER BY id DESC LIMIT %d', Db::table( 'certificates' ), $course_id, CertificateKind::COURSE->value, max( 1, min( 100, $limit ) ) );
		return array_map( array( Certificate::class, 'from_row' ), Db::rows( $sql ) );
	}

	public function for_source( CertificateKind $kind, int $source_id, int $user_id ): ?Certificate {
		if ( ! $kind->is_attendance() || $source_id <= 0 || $user_id <= 0 ) {
			return null;
		}
		$row = Db::row( 'SELECT * FROM %i WHERE kind = %d AND source_id = %d AND user_id = %d', Db::table( 'certificates' ), $kind->value, $source_id, $user_id );
		return null === $row ? null : Certificate::from_row( $row );
	}

	public function by_source( CertificateKind $kind, int $source_id, int $limit = 1000 ): array {
		if ( ! $kind->is_attendance() || $source_id <= 0 ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT * FROM %i WHERE kind = %d AND source_id = %d ORDER BY user_id LIMIT %d', Db::table( 'certificates' ), $kind->value, $source_id, max( 1, min( 2000, $limit ) ) ) as $row ) {
			$c                  = Certificate::from_row( $row );
			$out[ $c->user_id ] = $c;
		}
		return $out;
	}

	public function count_for_session( int $session_id ): int {
		if ( $session_id <= 0 ) {
			return 0;
		}
		return (int) Db::value(

				'SELECT COUNT(*) FROM %i WHERE ( kind = %d AND source_id = %d ) OR ( kind = %d AND source_id IN (SELECT id FROM %i WHERE session_id = %d) )',
				Db::table( 'certificates' ),
				CertificateKind::SERIES->value,
				$session_id,
				CertificateKind::OCCURRENCE->value,
				Db::table( 'live_occurrences' ),
				$session_id

		);
	}

	public function attendance_sources( array $certificates ): array {
		$by_id = array();
		foreach ( $certificates as $c ) {
			if ( $c instanceof Certificate && $c->is_attendance() && $c->source_id > 0 ) {
				$by_id[ $c->id ] = $c;
			}
		}
		if ( array() === $by_id ) {
			return array();
		}
		$ids  = CourseRepository::ids( array_keys( $by_id ) );
		$rows = Db::rows(

				'SELECT c.id AS rl_certificate_id, o.id AS o_id, o.session_id AS o_session_id, o.starts_at AS o_starts_at, o.ends_at AS o_ends_at, o.provider_ref AS o_provider_ref, o.state AS o_state, o.phase AS o_phase, o.phase_by AS o_phase_by, o.note AS o_note, s.*
				FROM %i c
				LEFT JOIN %i o ON c.kind = %d AND o.id = c.source_id
				JOIN %i s ON s.id = IF( c.kind = %d, o.session_id, c.source_id )
				WHERE c.id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				array_merge(
					array( Db::table( 'certificates' ), Db::table( 'live_occurrences' ), CertificateKind::OCCURRENCE->value, Db::table( 'live_sessions' ), CertificateKind::OCCURRENCE->value ),
					$ids
				)

		);
		$out  = array();
		foreach ( $rows as $row ) {
			$certificate_id = (int) $row['rl_certificate_id'];
			$occurrence     = null;
			if ( null !== $row['o_id'] ) {
				$occurrence = Occurrence::from_row(
					array(
						'id'           => $row['o_id'],
						'session_id'   => $row['o_session_id'],
						'starts_at'    => $row['o_starts_at'],
						'ends_at'      => $row['o_ends_at'],
						'provider_ref' => $row['o_provider_ref'],
						'state'        => $row['o_state'],
						'phase'        => $row['o_phase'],
						'phase_by'     => $row['o_phase_by'],
						'note'         => $row['o_note'],
					)
				);
			}
			unset( $row['rl_certificate_id'], $row['o_id'], $row['o_session_id'], $row['o_starts_at'], $row['o_ends_at'], $row['o_provider_ref'], $row['o_state'], $row['o_phase'], $row['o_phase_by'], $row['o_note'] );
			$session                = Services::live_session_repo()->prime( array( $row ) )[0];
			$out[ $certificate_id ] = array(
				'session'    => $session,
				'occurrence' => $occurrence,
			);
		}
		return $out;
	}
}
