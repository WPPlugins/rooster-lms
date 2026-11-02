<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\LmsRm;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\StepCount;
use RoosterLMS\Notify\NotificationKey;
use RoosterLMS\Notify\NotificationStatus;

defined( 'ABSPATH' ) || exit;

final class EmailHistoryStep extends BaseStep {

	private const KEYS = array( Schema::USER_WELCOME_SENT, Schema::USER_SPECIALTY_SENT, Schema::USER_SYLLABUS, Schema::USER_SPECIALTY_CHG );

	public function key(): string {
		return 'email_history';
	}

	private static function users( int $after, int $limit ): array {
		global $wpdb;
		return array_map(
			'intval',
			Db::col(

					'SELECT DISTINCT m.user_id FROM %i m JOIN %i u ON u.ID = m.user_id WHERE m.meta_key IN (' . implode( ',', array_fill( 0, count( self::KEYS ), '%s' ) ) . ') AND m.user_id > %d ORDER BY m.user_id LIMIT %d',
					array_merge( array( $wpdb->usermeta, $wpdb->users ), self::KEYS, array( $after, max( 1, $limit ) ) )

			)
		);
	}

	private static function records( array $users ): array {
		$meta = Reader::user_meta( $users, self::KEYS );
		$out  = array();
		foreach ( $users as $user ) {
			$m    = $meta[ $user ] ?? array();
			$list = array();
			$at   = Reader::utc( $m[ Schema::USER_WELCOME_SENT ] ?? 0 );
			if ( null !== $at ) {
				$list[] = array(
					'slot'   => 'welcome',
					'key'    => NotificationKey::WELCOME,
					'status' => NotificationStatus::SENT,
					'at'     => $at,
				);
			}
			$at = Reader::utc( $m[ Schema::USER_SPECIALTY_SENT ] ?? 0 );
			if ( null !== $at ) {
				$list[] = array(
					'slot'   => 'job_role_sent',
					'key'    => NotificationKey::JOB_ROLE_CHANGED,
					'status' => NotificationStatus::SENT,
					'at'     => $at,
				);
			}
			$pending = $m[ Schema::USER_SYLLABUS ] ?? null;
			if ( is_array( $pending ) && array() !== $pending ) {
				$times  = array_filter( array_map( array( Reader::class, 'int' ), array_values( $pending ) ) );
				$list[] = array(
					'slot'   => 'programme_pending',
					'key'    => NotificationKey::PROGRAMME_CHANGED,
					'status' => NotificationStatus::SKIPPED,
					'at'     => Reader::utc( array() === $times ? 0 : min( $times ) ) ?? gmdate( 'Y-m-d H:i:s', 0 ),
				);
			}
			$change = $m[ Schema::USER_SPECIALTY_CHG ] ?? null;
			if ( is_array( $change ) && array() !== $change ) {
				$list[] = array(
					'slot'   => 'job_role_pending',
					'key'    => NotificationKey::JOB_ROLE_CHANGED,
					'status' => NotificationStatus::SKIPPED,
					'at'     => Reader::utc( $change['at'] ?? 0 ) ?? gmdate( 'Y-m-d H:i:s', 0 ),
				);
			}
			if ( array() !== $list ) {
				$out[ $user ] = $list;
			}
		}
		return $out;
	}

	public function count( ImportContext $c ): StepCount {
		$out   = array(
			'sent'    => 0,
			'skipped' => 0,
		);
		$total = 0;
		$after = 0;
		do {
			$users = self::users( $after, 500 );
			if ( array() === $users ) {
				break;
			}
			$after = (int) end( $users );
			foreach ( self::records( $users ) as $list ) {
				foreach ( $list as $record ) {
					++$total;
					++$out[ NotificationStatus::SENT === $record['status'] ? 'sent' : 'skipped' ];
				}
			}
		} while ( true );
		return new StepCount( $total, $out );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		global $wpdb;
		if ( $c->dry_run ) {
			return null;
		}
		$users = self::users( (int) $after, max( 1, $limit ) );
		if ( array() === $users ) {
			return null;
		}
		$records = self::records( $users );
		$company = LmsRm::company_of( $users );
		$orgs    = $this->site->orgs_of( array_values( $company ) );
		$sum     = array();
		$last    = null;
		foreach ( $users as $user ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$last = $user;
			$org  = $orgs[ $company[ $user ] ?? 0 ] ?? 0;
			if ( $org <= 0 ) {
				$sum['no_org'] = ( $sum['no_org'] ?? 0 ) + 1;
				continue;
			}
			foreach ( $records[ $user ] ?? array() as $record ) {
				$key   = $record['slot'] . ':' . $user;
				$check = self::checksum( array( $org, $record['key']->value, $record['status']->value, $record['at'] ) );
				$entry = $this->entry( 'email', $key );
				if ( null !== $entry && $entry->checksum === $check ) {
					$sum['unchanged'] = ( $sum['unchanged'] ?? 0 ) + 1;
					continue;
				}
				Transaction::run(
					static function () use ( $c, $user, $org, $record, $key, $check, $wpdb ): void {
						Services::notifier()->record_history( $record['key'], $user, $org, $record['at'], $record['status'], $c->actor );
						$id = (int) Db::value( 'SELECT id FROM %i WHERE recipient_id = %d AND notif_key = %s AND org_id = %d AND open_slot IS NULL AND status = %d AND first_change_at = %s ORDER BY id LIMIT 1 FOR UPDATE', Db::table( 'notifications' ), $user, $record['key']->value, $org, $record['status']->value, $record['at'] );
						$c->ledger->put( 'email', $key, ImportObject::NOTIFICATION, $id, $check, LedgerMode::COPIED, null, $c->run->id );
					}
				);
				$slot         = NotificationStatus::SENT === $record['status'] ? 'sent' : 'skipped';
				$sum[ $slot ] = ( $sum[ $slot ] ?? 0 ) + 1;
			}
		}
		$this->totals( $c, $sum );
		return null === $last ? null : (string) $last;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return $this->walk(
			$c,
			ImportObject::NOTIFICATION,
			$cursor,
			$deadline,
			static function ( array $entries ): array {
			$ids = Reader::ids( array_map( static fn( $e ): int => $e->object_id, $entries ) );
				if ( array() !== $ids ) {
					Db::query( 'DELETE FROM %i WHERE open_slot IS NULL AND id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'notifications' ) ), $ids ) );
				}
				return array_map( static fn( $e ): int => $e->object_id, $entries );
			},
			500
		);
	}
}
