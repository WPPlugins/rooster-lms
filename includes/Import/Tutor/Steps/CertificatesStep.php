<?php

namespace RoosterLMS\Import\Tutor\Steps;

use RoosterLMS\Certificates\CertificateCode;
use RoosterLMS\Certificates\CertificateKind;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Tutor\Reader;
use RoosterLMS\Import\Tutor\Schema;

defined( 'ABSPATH' ) || exit;

final class CertificatesStep extends TutorStep {

	public function key(): string {
		return 'certificates';
	}

	protected function source_type(): string {
		return 'certificate';
	}

	protected function object_type(): ImportObject {
		return ImportObject::CERTIFICATE;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		global $wpdb;
		if ( ! $this->option( $c, 'issue_certificates' ) ) {
			return array();
		}
		$rows = RawReader::comments( array( Schema::C_COMPLETED ), array(), self::after_id( $after ), $limit );
		if ( array() === $rows ) {
			return array();
		}
		$users = RawReader::ids( array_map( static fn( array $r ): int => (int) $r['user_id'], $rows ) );
		$first = array();
		foreach ( Db::rows( 'SELECT comment_ID, comment_post_ID, user_id FROM %i WHERE comment_type = %s AND user_id IN (' . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ') ORDER BY comment_date_gmt, comment_ID', array_merge( array( $wpdb->comments, Schema::C_COMPLETED ), $users ) ) as $r ) {
			$first[ (int) $r['user_id'] . ':' . (int) $r['comment_post_ID'] ] ??= (int) $r['comment_ID'];
		}
		$out = array();
		foreach ( $rows as $r ) {
			$id         = (int) $r['comment_ID'];
			$out[ $id ] = array(
				'user'   => (int) $r['user_id'],
				'course' => (int) $r['comment_post_ID'],
				'at'     => self::utc_or_local( $r['comment_date_gmt'], '' ),
				'hash'   => RawReader::str( $r['comment_content'] ),
				'first'  => ( $first[ (int) $r['user_id'] . ':' . (int) $r['comment_post_ID'] ] ?? 0 ) === $id,
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		unset( $entry );
		if ( ! $data['first'] ) {
			return new LmsWrite( ImportObject::CERTIFICATE, 0 );
		}
		$user   = (int) $data['user'];
		$course = (int) ( Reader::objects( ObjectType::COURSE, array( (int) $data['course'] ) )[ (int) $data['course'] ] ?? 0 );
		$row    = $course > 0 ? Db::row( 'SELECT certificate_tpl_id FROM %i WHERE id = %d', Db::table( 'courses' ), $course ) : null;
		if ( null === $row || null === $row['certificate_tpl_id'] ) {
			return new LmsWrite( ImportObject::CERTIFICATE, 0 );
		}
		$cycle = (int) ( Reader::cycles( array( $user ), array( $course ) )[ $user . ':' . $course ] ?? 0 );
		if ( $cycle <= 0 ) {
			$this->finding( $c, 'certificate_not_enrolled', ImportObject::COURSE, $course, array( 'user' => $user ) );
			return null;
		}
		$own = Db::row( 'SELECT id, code FROM %i WHERE user_id = %d AND course_id = %d AND cycle = %d AND kind = %d AND source_id = 0 FOR UPDATE', Db::table( 'certificates' ), $user, $course, $cycle, CertificateKind::COURSE->value );
		if ( null !== $own ) {
			return new LmsWrite( ImportObject::CERTIFICATE, (int) $own['id'], LedgerMode::ADOPTED );
		}
		$code = CertificateCode::legacy( (string) $data['hash'] );
		if ( null === $code || null !== Db::value( 'SELECT id FROM %i WHERE code = %s', Db::table( 'certificates' ), $code ) ) {
			if ( '' !== (string) $data['hash'] ) {
				$this->finding( $c, 'certificate_code_replaced', ImportObject::COURSE, $course, array( 'user' => $user ) );
			}
			$code = CertificateCode::generate();
		}
		$member = Services::member_repo()->current_for_user( $user );
		Db::query( 'INSERT INTO %i (code, user_id, course_id, cycle, org_id, template_id, issued_at, kind, source_id) VALUES (%s, %d, %d, %d, %d, %d, %s, %d, 0)', Db::table( 'certificates' ), $code, $user, $course, $cycle, null === $member ? 0 : $member->org_id, (int) $row['certificate_tpl_id'], (string) ( $data['at'] ?? \RoosterLMS\Data\Transaction::now() ), CertificateKind::COURSE->value );
		if ( null === $data['at'] ) {
			$this->finding( $c, 'certificate_without_date', ImportObject::COURSE, $course, array( 'user' => $user ) );
		}
		return new LmsWrite( ImportObject::CERTIFICATE, Db::insert_id() );
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		return 0 === $entry->object_id || null !== Db::value( 'SELECT id FROM %i WHERE id = %d', Db::table( 'certificates' ), $entry->object_id );
	}

	protected function unwrite( ImportContext $c, array $entries ): array {
		unset( $c );
		$ids = array();
		foreach ( $entries as $entry ) {
			if ( LedgerMode::COPIED === $entry->mode && $entry->object_id > 0 ) {
				$ids[] = $entry->object_id;
			}
		}
		self::delete_ids( 'certificates', $ids );
		return self::object_ids( $entries );
	}
}
