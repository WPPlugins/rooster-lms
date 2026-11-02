<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ArchiveRepository;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\MasterStudy\Site;
use RoosterLMS\Import\StepCount;

defined( 'ABSPATH' ) || exit;

final class ScormRuntimeStep extends BaseStep {

	public function key(): string {
		return 'scorm_runtime';
	}

	private static function keys( int $after, int $limit ): array {
		return array_map( 'intval', Db::col( 'SELECT DISTINCT user_course_id FROM %i WHERE user_course_id > %d ORDER BY user_course_id LIMIT %d', Schema::table( Schema::USER_SCORM ), $after, max( 1, $limit ) ) );
	}

	private static function payloads( array $ucs ): array {
		if ( array() === $ucs ) {
			return array();
		}
		$values = Db::rows( 'SELECT id, user_course_id, parameter, value FROM %i WHERE user_course_id IN (' . implode( ',', array_fill( 0, count( $ucs ), '%d' ) ) . ') ORDER BY user_course_id, id', array_merge( array( Schema::table( Schema::USER_SCORM ) ), $ucs ) );
		$rows   = array();
		foreach ( Db::rows( 'SELECT user_course_id, user_id, course_id FROM %i WHERE user_course_id IN (' . implode( ',', array_fill( 0, count( $ucs ), '%d' ) ) . ')', array_merge( array( Schema::table( Schema::USER_COURSES ) ), $ucs ) ) as $row ) {
			$rows[ (int) $row['user_course_id'] ] = $row;
		}
		$exists  = Reader::existing_users( array_map( static fn( array $r ): int => (int) $r['user_id'], $rows ) );
		$courses = Site::objects_of( ObjectType::COURSE, array_map( static fn( array $r ): int => (int) $r['course_id'], $rows ) );
		$out     = array();
		foreach ( $values as $v ) {
			$uc = (int) $v['user_course_id'];
			if ( ! isset( $out[ $uc ] ) ) {
				$row        = $rows[ $uc ] ?? null;
				$user       = null === $row ? 0 : (int) $row['user_id'];
				$out[ $uc ] = array(
					'user'    => isset( $exists[ $user ] ) ? $user : 0,
					'course'  => null === $row ? 0 : ( $courses[ (int) $row['course_id'] ] ?? 0 ),
					'reason'  => null !== $row && isset( $exists[ $user ] ) ? ArchiveRepository::AWAITING_API : ArchiveRepository::ORPHAN,
					'payload' => array(
						'user_course_id' => $uc,
						'course_post'    => null === $row ? 0 : (int) $row['course_id'],
						'values'         => array(),
					),
				);
			}
			$out[ $uc ]['payload']['values'][] = array( (string) $v['parameter'], (string) $v['value'] );
		}
		return $out;
	}

	public function count( ImportContext $c ): StepCount {
		global $wpdb;
		if ( ! $this->site->has( Schema::USER_SCORM ) ) {
			return new StepCount( 0, array() );
		}
		$rows   = (int) Db::value( 'SELECT COUNT(*) FROM %i', Schema::table( Schema::USER_SCORM ) );
		$ucs    = (int) Db::value( 'SELECT COUNT(DISTINCT user_course_id) FROM %i', Schema::table( Schema::USER_SCORM ) );
		$orphan = $this->site->has( Schema::USER_COURSES )
			? (int) Db::value( 'SELECT COUNT(DISTINCT s.user_course_id) FROM %i s LEFT JOIN %i uc ON uc.user_course_id = s.user_course_id LEFT JOIN %i u ON u.ID = uc.user_id WHERE u.ID IS NULL', Schema::table( Schema::USER_SCORM ), Schema::table( Schema::USER_COURSES ), $wpdb->users )
			: $ucs;
		return new StepCount(
			$ucs,
			array(
				'rows'         => $rows,
				'awaiting_api' => $ucs - $orphan,
				'orphan'       => $orphan,
			)
		);
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run || ! $this->site->has( Schema::USER_SCORM ) || ! $this->site->has( Schema::USER_COURSES ) ) {
			return null;
		}
		$ucs = self::keys( (int) $after, max( 1, $limit ) );
		if ( array() === $ucs ) {
			return null;
		}
		$payloads = self::payloads( $ucs );
		$entries  = $this->entries( 'scorm_uc', array_map( 'strval', $ucs ) );
		$sum      = array();
		$last     = null;
		foreach ( $ucs as $uc ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$last = $uc;
			$item = $payloads[ $uc ] ?? null;
			if ( null === $item ) {
				continue;
			}
			$check = self::checksum( $item );
			$entry = $entries[ (string) $uc ] ?? null;
			if ( null !== $entry && $entry->checksum === $check ) {
				$sum['unchanged'] = ( $sum['unchanged'] ?? 0 ) + 1;
				continue;
			}
			Transaction::run(
				static function () use ( $c, $uc, $item, $check ): void {
					Services::archive()->put( $c->run->id, Schema::SOURCE, Schema::USER_SCORM, (string) $uc, $item['user'], $item['course'], $item['reason'], $item['payload'] );
					$c->ledger->put( 'scorm_uc', (string) $uc, ImportObject::ARCHIVE, $uc, $check, LedgerMode::COPIED, null, $c->run->id );
				}
			);
			$reason         = ArchiveRepository::ORPHAN === $item['reason'] ? 'orphan' : 'awaiting_api';
			$sum[ $reason ] = ( $sum[ $reason ] ?? 0 ) + 1;
		}
		$this->totals( $c, $sum );
		return null === $last ? null : (string) $last;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return self::phases(
			$cursor,
			array(
				static function ( array $cur ) use ( $c, $deadline ): ?array {
					do {
						if ( 0 === Services::archive()->delete_run( $c->run->id, 500 ) ) {
							return null;
						}
					} while ( self::in_time( $deadline ) );
					return $cur + array( 'more' => 1 );
				},
				fn( array $cur ): ?array => $this->walk( $c, ImportObject::ARCHIVE, $cur, $deadline, static fn( array $entries ): array => array_map( static fn( $e ): int => $e->object_id, $entries ), 1000 ),
			)
		);
	}
}
