<?php

namespace RoosterLMS\Import\LearnDash\Steps;

use RoosterLMS\Certificates\CertificateCode;
use RoosterLMS\Certificates\CertificateKind;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\DbError;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnDash\LdStep;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class CertificatesStep extends LdStep {

	public function key(): string {
		return 'certificates';
	}

	protected function source_type(): string {
		return 'ecert';
	}

	protected function object_type(): ImportObject {
		return ImportObject::CERTIFICATE;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		if ( ! $this->option( $c, 'issue_certificates' ) ) {
			return array();
		}
		$courses = array_values( array_unique( $this->site( $c )->course_map( $c->options ) ) );
		if ( array() === $courses ) {
			return array();
		}
		global $wpdb;
		[ $user, $course ] = array_map( 'intval', array_pad( explode( ':', $after ), 2, 0 ) );
		$rows              = Db::rows(
			SqlPart::of( 'SELECT p.user_id, p.course_id, p.cycle, p.completed_at, c.certificate_tpl_id FROM %i p JOIN %i c ON c.id = p.course_id AND c.certificate_tpl_id IS NOT NULL WHERE p.status = %d AND (p.user_id > %d OR (p.user_id = %d AND p.course_id > %d))', Db::table( 'progress' ), Db::table( 'courses' ), ProgressStatus::COMPLETED->value, $user, $user, $course )->add( SqlPart::and_in( 'p.course_id', $courses ) )->add( SqlPart::of( ' ORDER BY p.user_id, p.course_id LIMIT %d', max( 1, $limit ) ) )
		);
		$out               = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['user_id'] . ':' . (int) $row['course_id'] ] = array(
				'cycle'     => (int) $row['cycle'],
				'completed' => null === $row['completed_at'] ? null : (string) $row['completed_at'],
				'template'  => (int) $row['certificate_tpl_id'],
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		[ $user, $course ] = array_map( 'intval', explode( ':', $key ) );
		if ( null === $data['completed'] ) {
			$this->finding( $c, 'certificate_date_unknown', ImportObject::COURSE, $course, array( 'user' => $user ) );
			return null;
		}
		$have = Db::value( 'SELECT id FROM %i WHERE user_id = %d AND course_id = %d AND cycle = %d AND kind = %d AND source_id = 0 FOR UPDATE', Db::table( 'certificates' ), $user, $course, (int) $data['cycle'], CertificateKind::COURSE->value );
		if ( null !== $have ) {
			Db::query( 'UPDATE %i SET issued_at = %s, template_id = %d WHERE id = %d', Db::table( 'certificates' ), (string) $data['completed'], (int) $data['template'], (int) $have );
			return new LmsWrite( ImportObject::CERTIFICATE, (int) $have );
		}
		$org = (int) Db::value( 'SELECT COALESCE(MIN(org_id), 0) FROM %i WHERE user_id = %d AND course_id = %d AND revoked_at IS NULL', Db::table( 'grants' ), $user, $course );
		for ( $try = 1; $try <= 3; $try++ ) {
			try {
				Db::query( 'INSERT INTO %i (code, user_id, course_id, cycle, org_id, template_id, issued_at, kind, source_id) VALUES (%s, %d, %d, %d, %d, %d, %s, %d, 0)', Db::table( 'certificates' ), CertificateCode::generate(), $user, $course, (int) $data['cycle'], $org, (int) $data['template'], (string) $data['completed'], CertificateKind::COURSE->value );
				return new LmsWrite( ImportObject::CERTIFICATE, Db::insert_id() );
			} catch ( DbError $e ) {
				if ( 1062 !== $e->errno || 3 === $try ) {
					throw $e;
				}
			}
		}
		return null;
	}

	protected function unwrite( ImportContext $c, array $entries ): array {
		global $wpdb;
		$ids = RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
		if ( array() !== $ids ) {
			Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'certificates' ) )->add( SqlPart::and_in( 'id', $ids ) ) );
		}
		return $ids;
	}
}
