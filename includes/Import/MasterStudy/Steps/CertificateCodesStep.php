<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Certificates\CertificateCode;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ArchiveRepository;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\StepCount;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class CertificateCodesStep extends BaseStep {

	public const META_PREFIX = 'stm_lms_certificate_code_';

	public const ARCHIVE_TABLE = 'usermeta:certificate_code';

	public function key(): string {
		return 'certificate_codes';
	}

	private static function rows( int $after, int $limit ): array {
		global $wpdb;
		return Db::rows(

				'SELECT m.umeta_id, m.user_id, m.meta_key, m.meta_value FROM %i m JOIN %i u ON u.ID = m.user_id WHERE m.meta_key LIKE %s AND m.umeta_id > %d ORDER BY m.umeta_id LIMIT %d',
				$wpdb->usermeta,
				$wpdb->users,
				$wpdb->esc_like( self::META_PREFIX ) . '%',
				$after,
				max( 1, $limit )

		);
	}

	private static function map( array $row, array $courses ): array {
		$user   = (int) $row['user_id'];
		$post   = Reader::int( substr( (string) $row['meta_key'], strlen( self::META_PREFIX ) ) );
		$course = $courses[ $post ] ?? 0;
		$raw    = Reader::str( maybe_unserialize( (string) $row['meta_value'] ) );
		$code   = CertificateCode::normalise( $raw ) ?? CertificateCode::legacy( $raw ) ?? '';
		$out    = array(
			'user'         => $user,
			'course'       => $course,
			'code'         => $code,
			'cycle'        => 0,
			'completed_at' => null,
			'reason'       => '',
		);
		if ( $course <= 0 ) {
			$out['reason'] = 'course_missing';
			return $out;
		}
		if ( '' === $code ) {
			$out['reason'] = 'bad_code';
			return $out;
		}
		$progress = Db::row( 'SELECT cycle, status, completed_at FROM %i WHERE user_id = %d AND course_id = %d ORDER BY cycle DESC LIMIT 1', Db::table( 'progress' ), $user, $course );
		if ( null === $progress || ProgressStatus::COMPLETED->value !== (int) $progress['status'] ) {
			$out['reason'] = 'not_completed';
			return $out;
		}
		$out['cycle']        = (int) $progress['cycle'];
		$out['completed_at'] = null === $progress['completed_at'] ? null : (string) $progress['completed_at'];
		$owner               = Db::row( 'SELECT user_id, course_id, cycle FROM %i WHERE code = %s', Db::table( 'certificates' ), $code );
		if ( null !== $owner && ( (int) $owner['user_id'] !== $user || (int) $owner['course_id'] !== $course || (int) $owner['cycle'] !== $out['cycle'] ) ) {
			$out['reason'] = 'code_taken';
		}
		return $out;
	}

	public function count( ImportContext $c ): StepCount {
		$out   = array();
		$total = 0;
		$after = 0;
		do {
			$rows = self::rows( $after, 500 );
			if ( array() === $rows ) {
				break;
			}
			$after   = (int) end( $rows )['umeta_id'];
			$courses = $this->courses( $rows );
			foreach ( $rows as $row ) {
				++$total;
				$reason       = self::map( $row, $courses )['reason'];
				$slot         = '' === $reason ? 'codes' : 'archive_' . $reason;
				$out[ $slot ] = ( $out[ $slot ] ?? 0 ) + 1;
			}
		} while ( true );
		return new StepCount( $total, $out + array( 'codes' => 0 ) );
	}

	private function courses( array $rows ): array {
		$posts = array();
		foreach ( $rows as $row ) {
			$posts[] = Reader::int( substr( (string) $row['meta_key'], strlen( self::META_PREFIX ) ) );
		}
		return $this->site->course_ids( array_values( array_unique( array_filter( $posts ) ) ), false );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		$rows = self::rows( (int) $after, $limit );
		if ( array() === $rows ) {
			return null;
		}
		$courses = $this->courses( $rows );
		$sum     = array();
		$last    = null;
		foreach ( $rows as $row ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$last = (int) $row['umeta_id'];
			foreach ( $this->one( $c, $row, self::map( $row, $courses ) ) as $slot => $n ) {
				$sum[ $slot ] = ( $sum[ $slot ] ?? 0 ) + $n;
			}
		}
		$this->totals( $c, $sum );
		return null === $last ? null : (string) $last;
	}

	private function one( ImportContext $c, array $row, array $map ): array {
		$key   = (string) (int) $row['umeta_id'];
		$check = self::checksum( array( $map, (string) $row['meta_value'] ) );
		$entry = $this->entry( 'certificate', $key );
		if ( null !== $entry && $entry->checksum === $check ) {
			return array( 'unchanged' => 1 );
		}
		if ( '' !== $map['reason'] ) {
			Transaction::run(
				static function () use ( $c, $key, $map, $row, $check ): void {
					Services::archive()->put(
						$c->run->id,
						Schema::SOURCE,
						self::ARCHIVE_TABLE,
						$key,
						$map['user'],
						max( 0, $map['course'] ),
						ArchiveRepository::ORPHAN,
						array(
							'reason' => $map['reason'],
							'source' => (string) $row['meta_key'],
							'code'   => Reader::str( maybe_unserialize( (string) $row['meta_value'] ) ),
						)
					);
					$c->ledger->put( 'certificate', $key, ImportObject::ARCHIVE, (int) $key, $check, LedgerMode::COPIED, null, $c->run->id );
				}
			);
			return array(
				'archived'                  => 1,
				'archive_' . $map['reason'] => 1,
			);
		}
		$result = Transaction::run(
			static function () use ( $c, $key, $map, $check ): string {
				$own = Db::row( 'SELECT id, code FROM %i WHERE user_id = %d AND course_id = %d AND cycle = %d AND kind = %d AND source_id = 0 FOR UPDATE', Db::table( 'certificates' ), $map['user'], $map['course'], $map['cycle'], \RoosterLMS\Certificates\CertificateKind::COURSE->value );
				if ( null !== $own ) {
					if ( (string) $own['code'] !== $map['code'] ) {
						Db::query( 'UPDATE %i SET code = %s WHERE id = %d', Db::table( 'certificates' ), $map['code'], (int) $own['id'] );
					}
					$c->ledger->put( 'certificate', $key, ImportObject::CERTIFICATE, (int) $own['id'], $check, LedgerMode::ADOPTED, array( 'code' => (string) $own['code'] ), $c->run->id );
					return 'adopted';
				}
				$member = Services::member_repo()->current_for_user( $map['user'] );
				Db::query(

						'INSERT INTO %i (code, user_id, course_id, cycle, org_id, template_id, issued_at, kind, source_id) VALUES (%s, %d, %d, %d, %d, NULL, %s, %d, 0)',
						Db::table( 'certificates' ),
						$map['code'],
						$map['user'],
						$map['course'],
						$map['cycle'],
						null === $member ? 0 : $member->org_id,
						$map['completed_at'] ?? Transaction::now(),
						\RoosterLMS\Certificates\CertificateKind::COURSE->value

				);
				$c->ledger->put( 'certificate', $key, ImportObject::CERTIFICATE, Db::insert_id(), $check, LedgerMode::COPIED, null, $c->run->id );
				return 'created';
			}
		);
		return array( (string) $result => 1 );
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return $this->walk(
			$c,
			ImportObject::CERTIFICATE,
			$cursor,
			$deadline,
			static function ( array $entries ): array {
			$done = array();
				foreach ( $entries as $entry ) {
					if ( LedgerMode::ADOPTED === $entry->mode && is_array( $entry->prev ) && isset( $entry->prev['code'] ) ) {
						Db::query( 'UPDATE %i SET code = %s WHERE id = %d', Db::table( 'certificates' ), (string) $entry->prev['code'], $entry->object_id );
					} else {
						Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( 'certificates' ), $entry->object_id );
					}
					$done[] = $entry->object_id;
				}
				return $done;
			}
		);
	}
}
