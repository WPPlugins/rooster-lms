<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\StepCount;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventSource;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\UnitStats;
use RoosterLMS\Ledger\Verb;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\MemberService;
use RoosterLMS\Orgs\MemberStatus;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\OrgService;
use RoosterLMS\Orgs\StaffStatus;

defined( 'ABSPATH' ) || exit;

final class MembersStep extends BaseStep {

	private const META = array(
		Schema::USER_SPECIALTY,
		Schema::USER_LOCATION,
		Schema::USER_MANAGER,
		Schema::USER_INSTRUCTOR,
		Schema::USER_STATUS,
		Schema::USER_ACTIVE_UNTIL,
		Schema::USER_LANG,
	);

	public function key(): string {
		return 'members';
	}

	private static array $several = array();

	private static function users( int $after, int $limit ): array {
		global $wpdb;
		$rows          = Db::rows(

				'SELECT m.user_id, MIN(NULLIF(CAST(m.meta_value AS UNSIGNED), 0)) AS hotel, COUNT(DISTINCT NULLIF(CAST(m.meta_value AS UNSIGNED), 0)) AS hotels FROM %i m JOIN %i u ON u.ID = m.user_id
				WHERE m.meta_key = %s AND m.user_id > %d GROUP BY m.user_id ORDER BY m.user_id LIMIT %d',
				$wpdb->usermeta,
				$wpdb->users,
				Schema::USER_COMPANY,
				$after,
				max( 1, $limit )

		);
		$out           = array();
		self::$several = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['user_id'] ] = Reader::int( $row['hotel'] ?? 0 );
			if ( (int) $row['hotels'] > 1 ) {
				self::$several[ (int) $row['user_id'] ] = (int) $row['hotels'];
			}
		}
		return $out;
	}

	private function describe( array $users, bool $predict = false ): array {
		global $wpdb;
		$homes  = $this->site->hotel_homes();
		$orgs   = $this->site->org_ids( array_values( $users ), $predict );
		$meta   = Reader::user_meta( array_keys( $users ), self::META );
		$hotels = array_values( array_unique( array_filter( array_values( $users ) ) ) );
		$teach  = Reader::post_meta( array_values( array_unique( array_map( static fn( int $h ): int => $homes[ $h ] ?? $h, $hotels ) ) ), array( Schema::HOTEL_INSTRUCTOR ) );
		$joined = array();
		foreach ( Db::rows( 'SELECT ID, user_registered FROM %i WHERE ID IN (' . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ')', array_merge( array( $wpdb->users ), array_keys( $users ) ) ) as $row ) {
			$joined[ (int) $row['ID'] ] = (string) $row['user_registered'];
		}
		$with_rows = array();
		if ( $this->site->has( Schema::USER_COURSES ) && array() !== $hotels ) {
			$all = array();
			foreach ( $hotels as $hotel ) {
				$group = $this->site->hotel_group( $hotel );
				$all   = array_merge( $all, null === $group ? array( $hotel ) : $group->ids() );
			}
			$all  = Reader::ids( $all );
			$rows = Db::rows( 'SELECT DISTINCT user_id, enterprise_id FROM %i WHERE user_id IN (' . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ') AND enterprise_id IN (' . implode( ',', array_fill( 0, count( $all ), '%d' ) ) . ')', array_merge( array( Schema::table( Schema::USER_COURSES ) ), array_keys( $users ), $all ) );
			foreach ( $rows as $row ) {
				$with_rows[ (int) $row['user_id'] ][ $homes[ (int) $row['enterprise_id'] ] ?? (int) $row['enterprise_id'] ] = true;
			}
		}
		$out = array();
		foreach ( $users as $user_id => $hotel ) {
			$home   = $homes[ $hotel ] ?? 0;
			$org_id = $orgs[ $hotel ] ?? 0;
			if ( $hotel <= 0 || $home <= 0 || $org_id <= 0 ) {
				$out[ $user_id ] = 'hotel_missing';
				continue;
			}
			if ( $this->site->placeholder( $hotel ) === $user_id ) {
				$out[ $user_id ] = 'placeholder';
				continue;
			}
			$m          = $meta[ $user_id ] ?? array();
			$manager    = Reader::flag( $m[ Schema::USER_MANAGER ] ?? '' );
			$instructor = Reader::flag( $m[ Schema::USER_INSTRUCTOR ] ?? '' ) || Reader::int( $teach[ $home ][ Schema::HOTEL_INSTRUCTOR ] ?? 0 ) === $user_id;
			$roles      = ( $manager ? MemberRole::MANAGER->value : 0 ) | ( $instructor ? MemberRole::INSTRUCTOR->value : 0 );
			if ( 0 === $roles || isset( $with_rows[ $user_id ][ $home ] ) ) {
				$roles |= MemberRole::LEARNER->value;
			}
			$status = StaffStatus::parse_status( Reader::str( $m[ Schema::USER_STATUS ] ?? '' ) );
			$until  = Reader::str( $m[ Schema::USER_ACTIVE_UNTIL ] ?? '' );
			if ( '' !== $until && ! StaffStatus::is_ymd( $until ) ) {
				$parsed = StaffStatus::parse_date( $until );
				$until  = is_string( $parsed ) ? $parsed : '!';
			}
			$registered = $joined[ $user_id ] ?? '';

			$out[ $user_id ] = array(
				'org'       => $org_id,
				'roles'     => $roles,
				'specialty' => OrgService::slug( Reader::str( $m[ Schema::USER_SPECIALTY ] ?? '' ) ),
				'location'  => sanitize_title( Reader::str( $m[ Schema::USER_LOCATION ] ?? '' ) ),
				'status'    => $status instanceof MemberStatus ? $status->value : ( false === $status ? -1 : MemberStatus::ACTIVE->value ),
				'until'     => $until,
				'lang'      => Language::normalize( Reader::str( $m[ Schema::USER_LANG ] ?? '' ) ),
				'joined'    => '' !== $registered && ! str_starts_with( $registered, '0000' ) ? $registered : '',
			);
		}
		return $out;
	}

	public function count( ImportContext $c ): StepCount {
		$out   = array(
			'create'        => 0,
			'update'        => 0,
			'unchanged'     => 0,
			'managers'      => 0,
			'instructors'   => 0,
			'learners'      => 0,
			'hotel_missing' => 0,
			'placeholder'   => 0,
		);
		$total = 0;
		$after = 0;
		do {
			$users = self::users( $after, 500 );
			if ( array() === $users ) {
				break;
			}
			$after = (int) array_key_last( $users );
			$info  = $this->describe( $users, true );
			$keys  = array();
			foreach ( $info as $user_id => $item ) {
				if ( is_array( $item ) ) {
					$keys[ $user_id ] = $item['org'] . ':' . $user_id;
				}
			}
			$entries = $this->entries( 'member', array_values( $keys ) );
			foreach ( $info as $user_id => $item ) {
				++$total;
				if ( is_string( $item ) ) {
					++$out[ $item ];
					continue;
				}
				$entry               = $entries[ $keys[ $user_id ] ] ?? null;
				$out['managers']    += ( $item['roles'] & MemberRole::MANAGER->value ) ? 1 : 0;
				$out['instructors'] += ( $item['roles'] & MemberRole::INSTRUCTOR->value ) ? 1 : 0;
				$out['learners']    += ( $item['roles'] & MemberRole::LEARNER->value ) ? 1 : 0;
				++$out[ null === $entry ? 'create' : ( self::checksum( $item ) === $entry->checksum ? 'unchanged' : 'update' ) ];
			}
		} while ( true );
		return new StepCount( $total, $out );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		$users = self::users( (int) $after, max( 1, $limit ) );
		if ( array() === $users ) {
			return null;
		}
		$several = self::$several;
		$info    = $this->describe( $users );
		$sum     = array();
		$last    = null;
		foreach ( $info as $user_id => $item ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$last = $user_id;
			if ( isset( $several[ $user_id ] ) ) {
				$this->finding( $c, 'several_orgs', ImportObject::MEMBER, $user_id, array( 'hotels' => $several[ $user_id ] ) );
			}
			if ( is_string( $item ) ) {
				$sum[ $item ] = ( $sum[ $item ] ?? 0 ) + 1;
				if ( 'hotel_missing' === $item ) {
					$this->finding( $c, 'member_hotel_missing', ImportObject::MEMBER, $user_id );
				}
				continue;
			}
			$outcome         = $this->one( $c, $user_id, $item );
			$sum[ $outcome ] = ( $sum[ $outcome ] ?? 0 ) + 1;
		}
		$this->totals( $c, $sum );
		return null === $last ? null : (string) $last;
	}

	private function one( ImportContext $c, int $user_id, array $item ): string {
		$org_id = (int) $item['org'];
		$key    = $org_id . ':' . $user_id;
		$sum    = self::checksum( $item );
		$entry  = $this->entry( 'member', $key );
		$member = Services::member_repo()->get( $org_id, $user_id );
		if ( null !== $entry && $entry->checksum === $sum && null !== $member && $member->is_current() ) {
			return 'unchanged';
		}
		if ( null !== $entry && self::changed_since_import( $org_id, $user_id ) ) {
			$this->finding( $c, 'changed_since_import', ImportObject::MEMBER, $user_id, array( 'org' => $org_id ) );
			return 'changed_since_import';
		}
		$job_role = 0;
		if ( '' !== $item['specialty'] ) {
			$job_role = (int) ( $this->entry( 'specialty', (string) $item['specialty'] )->object_id ?? 0 );
			if ( 0 === $job_role ) {
				$this->finding( $c, 'unknown_specialty', ImportObject::MEMBER, $user_id, array( 'step' => 'members' ) );
			}
		}
		$location = 0;
		if ( '' !== $item['location'] ) {
			$location = (int) ( $this->entry( 'location', $org_id . ':' . $item['location'] )->object_id ?? 0 );
			if ( 0 === $location ) {
				$this->finding( $c, 'unknown_location', ImportObject::MEMBER, $user_id );
			}
		}
		$status = MemberStatus::tryFrom( (int) $item['status'] );
		if ( null === $status ) {
			$this->finding( $c, 'bad_staff_status', ImportObject::MEMBER, $user_id );
			$status = MemberStatus::ACTIVE;
		}
		$until = (string) $item['until'];
		if ( '!' === $until ) {
			$this->finding( $c, 'bad_active_until', ImportObject::MEMBER, $user_id );
			$until = '';
		}
		$joined = '' !== $item['joined'] ? (string) $item['joined'] : null;
		Services::people()->sync( $user_id );
		$unique  = MemberService::needs_unique_lock( $org_id );
		$outcome = (string) Transaction::run(
			function () use ( $c, $user_id, $org_id, $item, $job_role, $location, $status, $until, $joined, $key, $sum, $entry, $unique ): string {
				global $wpdb;
				$park = $unique && MemberService::unique_lock( $org_id );
				Services::people()->lock( $user_id );
				foreach ( Db::col( 'SELECT org_id FROM %i WHERE user_id = %d AND left_at IS NULL ORDER BY org_id FOR UPDATE', Db::table( 'org_members' ), $user_id ) as $other ) {
					if ( (int) $other !== $org_id ) {
						$this->finding( $c, 'member_elsewhere', ImportObject::MEMBER, $user_id, array( 'org' => (int) $other ) );
						return 'skipped';
					}
				}
				$row  = Db::row( 'SELECT * FROM %i WHERE org_id = %d AND user_id = %d FOR UPDATE', Db::table( 'org_members' ), $org_id, $user_id );
				$now  = Transaction::now();
				$cols = array(
					SqlPart::of( 'roles = %d', (int) $item['roles'] ),
					SqlPart::of( 'status = %d', $status->value ),
					'' === $until ? SqlPart::of( 'active_until = NULL' ) : SqlPart::of( 'active_until = %s', $until ),
					0 === $location ? SqlPart::of( 'location_id = NULL' ) : SqlPart::of( 'location_id = %d', $location ),
					0 === $job_role ? SqlPart::of( 'job_role_id = NULL' ) : SqlPart::of( 'job_role_id = %d', $job_role ),
					'left_at = NULL',
					SqlPart::of( 'name_key = COALESCE((SELECT pe.name_key FROM %i pe WHERE pe.user_id = %d), %s)', Db::table( 'people' ), $user_id, '' ),
				);
				$write = static function () use ( $wpdb, $row, $org_id, $user_id, $item, $status, $joined, $now, $c, $cols ): void {
					if ( null === $row ) {
						Db::query( 'INSERT INTO %i (org_id, user_id, roles, status, joined_at, added_by) VALUES (%d, %d, %d, %d, %s, 0)', Db::table( 'org_members' ), $org_id, $user_id, (int) $item['roles'], $status->value, $joined ?? $now );
						( new EventWriter() )->record( new Event( Verb::MEMBER_ADDED, $c->actor, $user_id, 0, 0, $org_id, 0, (float) $item['roles'], $c->actor->ref_id, $joined ) );
					}
					Db::query( SqlPart::of( 'UPDATE %i SET ', Db::table( 'org_members' ) )->add( SqlPart::join( ', ', $cols ) )->add( SqlPart::of( ' WHERE org_id = %d AND user_id = %d', $org_id, $user_id ) ) );
				};
				if ( null === $row || null !== $row['left_at'] ) {
					MemberService::rejoin( $org_id, $user_id, $park, static fn() => UnitStats::track( $org_id, array( $user_id ), $write, UnitStats::JOIN, null === $row ) );
				} else {
					$stats = UnitStats::begin( $org_id, array( $user_id ) );
					$write();
					UnitStats::finish( $stats );
				}
				$prev = null;
				if ( '' !== $item['lang'] ) {
					$lang = (string) Db::value( 'SELECT lang FROM %i WHERE user_id = %d FOR UPDATE', Db::table( 'people' ), $user_id );
					if ( '' === $lang ) {
						Db::query( 'UPDATE %i SET lang = %s WHERE user_id = %d', Db::table( 'people' ), (string) $item['lang'], $user_id );
						$prev = array( 'people_lang' => '' );
					}
				}
				$c->ledger->put( 'member', $key, ImportObject::MEMBER, $user_id, $sum, LedgerMode::COPIED, $prev, $c->run->id );
				Transaction::after_commit(
					static function () use ( $user_id ): void {
						OrgScope::forget( $user_id );
					}
				);
				return null === $entry ? 'created' : 'updated';
			}
		);
		Services::member_repo()->forget( $user_id );
		Services::programme_gate()->forget( $user_id );
		return $outcome;
	}

	public static function changed_since_import( int $org_id, int $user_id ): bool {
		$verbs = array( Verb::MEMBER_ADDED->value, Verb::MEMBER_REMOVED->value, Verb::MEMBER_ROLES_CHANGED->value, Verb::MEMBER_UPDATED->value );
		return null !== Db::value(

				'SELECT id FROM %i WHERE user_id = %d AND course_id = 0 AND org_id = %d AND source <> %d AND verb IN (' . implode( ',', array_fill( 0, count( $verbs ), '%d' ) ) . ') LIMIT 1',
				array_merge( array( Db::table( 'events' ), $user_id, $org_id, EventSource::IMPORT->value ), $verbs )

		);
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return $this->walk(
			$c,
			ImportObject::MEMBER,
			$cursor,
			$deadline,
			static function ( array $entries ): array {
			$ids = array();
				foreach ( $entries as $entry ) {
					$ids[] = $entry->object_id;
					if ( is_array( $entry->prev ) && array_key_exists( 'people_lang', $entry->prev ) ) {
						Db::query( 'UPDATE %i SET lang = %s WHERE user_id = %d', Db::table( 'people' ), (string) $entry->prev['people_lang'], $entry->object_id );
					}
				}
				Services::member_repo()->forget_all();
				return $ids;
			},
			200
		);
	}
}
