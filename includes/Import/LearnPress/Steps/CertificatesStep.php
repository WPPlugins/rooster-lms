<?php

namespace RoosterLMS\Import\LearnPress\Steps;

use RoosterLMS\Certificates\CertificateCode;
use RoosterLMS\Certificates\CertificateKind;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnPress\Reader;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class CertificatesStep extends LpStep {

	public const CODE_KEYS = array( '_lp_cert_key', '_lp_certificate_key', '_lp_cert_code', '_lp_certificate_code' );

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
		if ( ! $this->opts( $c )['issue_certificates'] ) {
			return array();
		}
		$out = array();
		for ( $page = 1; ; ++$page ) {
			$more  = null;
			$pairs = GrantsStep::pairs( $after, $limit, $more );
			if ( array() === $pairs ) {
				if ( null === $more || $page >= GrantsStep::SCAN_PAGES ) {
					$this->more = $more;
					break;
				}
				$after = $more;
				continue;
			}
			$courses = array();
			$users   = array();
			foreach ( $pairs as $pair ) {
				$courses[] = (int) $pair['course'];
				$users[]   = (int) $pair['user'];
			}
			$tpl = array();
			foreach ( Db::rows( SqlPart::of( 'SELECT id, certificate_tpl_id FROM %i WHERE certificate_tpl_id IS NOT NULL', Db::table( 'courses' ) )->add( SqlPart::and_in( 'id', RawReader::ids( $courses ) ) ) ) as $row ) {
				$tpl[ (int) $row['id'] ] = (int) $row['certificate_tpl_id'];
			}
			$done = array();
			if ( array() !== $tpl ) {
				foreach ( Db::rows( SqlPart::of( 'SELECT user_id, course_id, cycle, completed_at FROM %i WHERE status = %d', Db::table( 'progress' ), ProgressStatus::COMPLETED->value )->add( SqlPart::and_in( 'user_id', RawReader::ids( $users ) ) )->add( SqlPart::and_in( 'course_id', array_keys( $tpl ) ) )->add( ' ORDER BY cycle' ) ) as $row ) {
					$done[ (int) $row['user_id'] . ':' . (int) $row['course_id'] ][ (int) $row['cycle'] ] = null === $row['completed_at'] ? null : (string) $row['completed_at'];
				}
			}
			$periods = array();
			foreach ( $pairs as $key => $pair ) {
				foreach ( $pair['rows'] as $row ) {
					$periods[] = (int) $row['id'];
				}
			}
			$meta = Reader::user_item_meta( $periods, self::CODE_KEYS );
			foreach ( $pairs as $key => $pair ) {
				$after = (string) $key;
				if ( ! isset( $done[ $key ], $tpl[ (int) $pair['course'] ] ) ) {
					continue;
				}
				$codes = array();
				foreach ( array_values( $pair['periods'] ) as $i => $period ) {
					foreach ( (array) $period['ids'] as $id ) {
						foreach ( self::CODE_KEYS as $code_key ) {
							$value = RawReader::str( $meta[ (int) $id ][ $code_key ] ?? '' );
							if ( '' !== $value ) {
								$codes[ $i + 1 ] = $value;
								break 2;
							}
						}
					}
				}
				$out[ $key ] = array(
					'user'     => (int) $pair['user'],
					'course'   => (int) $pair['course'],
					'template' => $tpl[ (int) $pair['course'] ],
					'cycles'   => $done[ $key ],
					'codes'    => $codes,
				);
				if ( count( $out ) >= $limit ) {
					break 2;
				}
			}
			if ( null === $more && count( $pairs ) < $limit ) {
				break;
			}
			$after = $more ?? $after;
			if ( $page >= GrantsStep::SCAN_PAGES ) {
				$this->more = $after;
				break;
			}
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		global $wpdb;
		$table = Db::table( 'certificates' );
		$last  = 0;
		foreach ( (array) $data['cycles'] as $cycle => $completed ) {
			$own = Db::row( 'SELECT id FROM %i WHERE user_id = %d AND course_id = %d AND cycle = %d AND kind = %d AND source_id = 0 FOR UPDATE', $table, $data['user'], $data['course'], (int) $cycle, CertificateKind::COURSE->value );
			if ( null !== $own ) {
				$last = (int) $own['id'];
				continue;
			}
			$raw  = (string) ( $data['codes'][ (int) $cycle ] ?? '' );
			$code = '' !== $raw && strlen( $raw ) <= 32 ? CertificateCode::lookup( $raw ) : null;
			if ( null !== $code && null !== Db::value( 'SELECT id FROM %i WHERE code = %s', $table, $code ) ) {
				$code = null;
			}
			if ( null === $code ) {
				if ( '' !== $raw ) {
					$this->finding( $c, 'certificate_code_replaced', ImportObject::CERTIFICATE, (int) $data['user'], array( 'course' => (int) $data['course'] ) );
				}
				do {
					$code = CertificateCode::generate();
				} while ( null !== Db::value( 'SELECT id FROM %i WHERE code = %s', $table, $code ) );
			}
			if ( null === $completed ) {
				$this->finding( $c, 'certificate_date_unknown', ImportObject::CERTIFICATE, (int) $data['user'], array( 'course' => (int) $data['course'] ) );
			}
			$tpl = (int) $data['template'];
			Db::query(
				SqlPart::of( 'INSERT INTO %i (code, user_id, course_id, cycle, org_id, template_id, issued_at, kind, source_id) VALUES (%s, %d, %d, %d, 0, ', $table, $code, $data['user'], $data['course'], (int) $cycle )->add( $tpl > 0 ? SqlPart::of( '%d', $tpl ) : SqlPart::of( 'NULL' ) )->add( SqlPart::of( ', %s, %d, 0)', $completed ?? Transaction::now(), CertificateKind::COURSE->value ) )
			);
			$last = Db::insert_id();
			$this->put( $c, 'cert', $key . ':' . $cycle, ImportObject::CERTIFICATE, $last, $code );
		}
		return $last > 0 ? new LmsWrite( ImportObject::CERTIFICATE, $last ) : null;
	}

	protected function undo_plan(): array {
		return array(
			array(
				'cert',
				ImportObject::CERTIFICATE,
				static function ( ImportContext $c, array $entries ): array {
					global $wpdb;
					$ids = RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
					if ( array() !== $ids ) {
						Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'certificates' ) )->add( SqlPart::and_in( 'id', $ids ) ) );
					}
					return $ids;
				},
			),
			array( 'certificate', ImportObject::CERTIFICATE, static fn( ImportContext $c, array $entries ): array => array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) ),
		);
	}
}
