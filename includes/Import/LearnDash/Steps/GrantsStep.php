<?php

namespace RoosterLMS\Import\LearnDash\Steps;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\GrantSource;
use RoosterLMS\Enrolment\ImportedGrant;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnDash\LdSite;
use RoosterLMS\Import\LearnDash\LdStep;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\TimeRules;

defined( 'ABSPATH' ) || exit;

final class GrantsStep extends LdStep {

	public function key(): string {
		return 'grants';
	}

	protected function source_type(): string {
		return 'acc';
	}

	protected function object_type(): ImportObject {
		return ImportObject::USER;
	}

	public static function users( LdSite $site, int $after, int $limit ): array {
		global $wpdb;
		$parts = array();
		if ( $site->has( LdSite::ACTIVITY ) ) {
			$parts[] = SqlPart::of( 'SELECT user_id FROM %i WHERE user_id > %d', LdSite::full( LdSite::ACTIVITY ), $after );
		}
		$parts[] = SqlPart::of( 'SELECT user_id FROM %i WHERE user_id > %d AND (meta_key LIKE %s OR meta_key LIKE %s OR meta_key LIKE %s)', $wpdb->usermeta, $after, 'course\_%\_access\_from', 'learndash\_group\_users\_%', 'course\_completed\_%' );
		$ids     = array_map( 'intval', Db::col( SqlPart::of( 'SELECT DISTINCT user_id FROM (' )->add( SqlPart::join( ' UNION ', $parts ) )->add( SqlPart::of( ') u ORDER BY user_id LIMIT %d', max( 1, $limit ) ) ) ) );
		foreach ( $site->access_lists() as $users ) {
			foreach ( $users as $user ) {
				if ( $user > $after ) {
					$ids[] = (int) $user;
				}
			}
		}
		$ids = RawReader::ids( $ids );
		return array_slice( $ids, 0, max( 1, $limit ) );
	}

	public static function user_meta( array $users ): array {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( RawReader::ids( $users ), RawReader::CHUNK ) as $chunk ) {
			$sql = SqlPart::of( 'SELECT user_id, meta_key, meta_value FROM %i WHERE (meta_key LIKE %s OR meta_key LIKE %s OR meta_key LIKE %s)', $wpdb->usermeta, 'course\_%', 'learndash\_course\_%', 'learndash\_group\_%' );
			foreach ( Db::rows( $sql->add( SqlPart::and_in( 'user_id', $chunk ) )->add( ' ORDER BY umeta_id' ) ) as $row ) {
				$out[ (int) $row['user_id'] ][ (string) $row['meta_key'] ] ??= (string) $row['meta_value'];
			}
		}
		return $out;
	}

	public static function activity( LdSite $site, array $users, array $types = array() ): array {
		global $wpdb;
		$out = array();
		if ( ! $site->has( LdSite::ACTIVITY ) || array() === $users ) {
			return $out;
		}
		foreach ( array_chunk( RawReader::ids( $users ), RawReader::CHUNK ) as $chunk ) {
			$sql = SqlPart::of( 'SELECT activity_id, user_id, post_id, course_id, activity_type, activity_status, activity_started, activity_completed FROM %i WHERE 1 = 1', LdSite::full( LdSite::ACTIVITY ) )->add( SqlPart::and_in( 'user_id', $chunk ) );
			if ( array() !== $types ) {
				$sql = $sql->add( SqlPart::of( ' AND activity_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ')', $types ) );
			}
			foreach ( Db::rows( $sql->add( ' ORDER BY activity_id' ) ) as $row ) {
				$out[ (int) $row['user_id'] ][] = array(
					'id'        => (int) $row['activity_id'],
					'post'      => (int) $row['post_id'],
					'course'    => (int) $row['course_id'],
					'type'      => (string) $row['activity_type'],
					'status'    => (int) $row['activity_status'],
					'started'   => (int) $row['activity_started'],
					'completed' => (int) $row['activity_completed'],
				);
			}
		}
		return $out;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$site  = $this->site( $c );
		$users = self::users( $site, self::after_id( $after ), $limit );
		if ( array() === $users ) {
			return array();
		}
		$map      = $site->course_map( $c->options );
		$open     = array_flip( $site->open_courses( $c->options ) );
		$meta     = self::user_meta( $users );
		$activity = self::activity( $site, $users );
		$lists    = $site->access_lists();
		$all      = $site->groups_all( $c->options );
		$below    = LdSite::descendants( $all );
		$gcourses = $site->group_courses();
		$cohorts  = 'cohorts' === $this->option( $c, 'groups_as' );
		$settings = $site->course_settings( array_keys( $map ) );
		$users_db = self::registered( $users );
		$out      = array();
		foreach ( $users as $user ) {
			$m     = $meta[ $user ] ?? array();
			$paths = array();
			$add   = static function ( int $post, string $org, ?int $at, string $via ) use ( &$paths, $map ): void {
				$course = (int) ( $map[ $post ] ?? 0 );
				if ( $course <= 0 ) {
					return;
				}
				$k = $course . ':' . $org;
				if ( ! isset( $paths[ $k ] ) ) {
					$paths[ $k ] = array(
						'course' => $course,
						'post'   => $post,
						'org'    => $org,
						'at'     => null,
						'via'    => array(),
					);
				}
				if ( null !== $at && $at > 0 && ( null === $paths[ $k ]['at'] || $at < $paths[ $k ]['at'] ) ) {
					$paths[ $k ]['at'] = $at;
				}
				$paths[ $k ]['via'][ $via ] = true;
			};
			$first = array();
			foreach ( $activity[ $user ] ?? array() as $row ) {
				$post = 'access' === $row['type'] ? $row['post'] : ( $row['course'] > 0 ? $row['course'] : $row['post'] );
				if ( 'access' === $row['type'] ) {
					$add( $post, '0', $row['started'], 'activity' );
				} elseif ( $row['started'] > 0 || $row['completed'] > 0 ) {
					$t              = min( array_filter( array( $row['started'], $row['completed'] ) ) );
					$first[ $post ] = isset( $first[ $post ] ) ? min( $first[ $post ], $t ) : $t;
					if ( isset( $open[ $post ] ) ) {
						$add( $post, '0', null, 'open' );
					}
				}
			}
			foreach ( $m as $key => $value ) {
				if ( 1 === preg_match( '/^course_(\d+)_access_from$/', $key, $x ) ) {
					$add( (int) $x[1], '0', RawReader::int( $value ), 'meta' );
				} elseif ( 1 === preg_match( '/^course_completed_(\d+)$/', $key, $x ) && isset( $open[ (int) $x[1] ] ) ) {
					$add( (int) $x[1], '0', null, 'open' );
				}
			}
			foreach ( $lists as $post => $list_users ) {
				if ( in_array( $user, $list_users, true ) ) {
					$add( (int) $post, '0', null, 'list' );
				}
			}
			foreach ( $m as $key => $value ) {
				if ( 1 !== preg_match( '/^learndash_group_users_(\d+)$/', $key, $x ) || ! isset( $all[ (int) $x[1] ] ) ) {
					continue;
				}
				$gid  = (int) $x[1];
				$at   = RawReader::int( $m[ 'learndash_group_' . $gid . '_enrolled_at' ] ?? 0 );
				$root = LdSite::root_of( $gid, $all );
				foreach ( $below[ $gid ] ?? array( $gid ) as $sub ) {
					foreach ( $gcourses[ $sub ] ?? array() as $post ) {
						$add( (int) $post, $cohorts ? 'c:' . $sub : 'g:' . $root, $at > 0 ? $at : null, 'group' );
					}
				}
			}
			$grants = array();
			foreach ( $paths as $k => $p ) {
				$post = (int) $p['post'];
				$at   = RawReader::int( $m[ 'learndash_course_' . $post . '_enrolled_at' ] ?? 0 );
				$at   = $at > 0 ? $at : ( $p['at'] ?? ( $first[ $post ] ?? 0 ) );
				$s    = $settings[ $post ] ?? array();
				$days = LdSite::on( $s['expire_access'] ?? '' ) ? RawReader::int( $s['expire_access_days'] ?? 0 ) : 0;
				$ext  = 0;
				foreach ( array( 'learndash_course_' . $post . '_access_extended_until', 'course_' . $post . '_access_extended_until' ) as $ek ) {
					$ext = max( $ext, RawReader::int( $m[ $ek ] ?? 0 ) );
				}
				$expired = RawReader::int( $m[ 'learndash_course_expired_' . $post ] ?? 0 );
				$until   = null;
				if ( '0' === $p['org'] ) {
					if ( $ext > 0 ) {
						$until = $ext;
					} elseif ( $days > 0 && $at > 0 ) {
						$until = $at + $days * DAY_IN_SECONDS;
					} elseif ( $expired > 1 && ! isset( $m[ 'course_' . $post . '_access_from' ] ) ) {
						$until = $expired;
					}
				}
				$grants[ $k ] = array(
					'course' => (int) $p['course'],
					'post'   => $post,
					'org'    => (string) $p['org'],
					'at'     => $at > 0 ? TimeRules::from_unix( $at ) : null,
					'until'  => null === $until ? null : TimeRules::from_unix( $until ),
					'via'    => array_keys( $p['via'] ),
				);
			}
			ksort( $grants );
			$out[ $user ] = array(
				'grants'     => $grants,
				'registered' => $users_db[ $user ] ?? null,
			);
		}
		return $out;
	}

	private static function registered( array $users ): array {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( RawReader::ids( $users ), RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( SqlPart::of( 'SELECT ID, user_registered FROM %i WHERE 1 = 1', $wpdb->users )->add( SqlPart::and_in( 'ID', $chunk ) ) ) as $row ) {
				$out[ (int) $row['ID'] ] = TimeRules::from_utc( (string) $row['user_registered'] ) ?? '1970-01-01 00:00:01';
			}
		}
		return $out;
	}

	private function org_of( ImportContext $c, string $org, int $post ): ?array {
		if ( '0' === $org ) {
			return array( 0, 0 );
		}
		[ $kind, $gid ] = explode( ':', $org, 2 );
		if ( 'g' === $kind ) {
			$id = (int) ( self::entry( $c, 'group', $gid )->object_id ?? 0 );
			return $id > 0 ? array( $id, 0 ) : null;
		}
		$id = (int) ( self::entry( $c, 'gorg', 'cohorts' )->object_id ?? 0 );
		return $id > 0 ? array( $id, (int) ( self::entry( $c, 'gcohort', $gid . ':' . $post )->object_id ?? 0 ) ) : null;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$user = (int) $key;
		if ( null === $data['registered'] ) {
			$this->finding( $c, 'deleted_user', ImportObject::USER, $user, array( 'grants' => count( (array) $data['grants'] ) ) );
			return null;
		}
		$estimated = 0;
		$by_org    = array();
		foreach ( (array) $data['grants'] as $k => $g ) {
			$org = $this->org_of( $c, (string) $g['org'], (int) $g['post'] );
			if ( null === $org ) {
				$this->finding( $c, 'group_not_imported', ImportObject::GRANT, $user, array( 'course' => (int) $g['course'] ) );
				continue;
			}
			$at = $g['at'];
			if ( null === $at ) {
				$at = (string) $data['registered'];
				++$estimated;
			}
			$by_org[ $org[0] ][ (int) $g['course'] ] = array(
				'grant'  => new ImportedGrant( (int) $g['course'], GrantSource::IMPORT->value, $at ),
				'until'  => $g['until'],
				'cohort' => $org[1],
				'key'    => $user . ':' . (int) $g['course'] . ':' . $org[0],
			);
		}
		if ( $estimated > 0 ) {
			$this->finding( $c, 'enrolment_date_estimated', ImportObject::USER, $user, array( 'count' => $estimated ) );
		}
		$until_of = array();
		foreach ( $by_org as $org => $list ) {
			$results = Services::grants()->import_grants( (int) $org, $user, array_map( static fn( array $x ): ImportedGrant => $x['grant'], array_values( $list ) ), $c->actor );
			foreach ( $list as $course => $x ) {
				$result = $results[ $course ] ?? null;
				if ( null === $result || $result->grant_id <= 0 ) {
					continue;
				}
				Services::grants()->apply_expiry( $result, $x['until'] );
				if ( $x['cohort'] > 0 ) {
					Db::query( 'UPDATE %i SET cohort_id = %d WHERE id = %d', Db::table( 'grants' ), $x['cohort'], $result->grant_id );
				}
				self::put( $c, 'grant', $x['key'], ImportObject::GRANT, $result->grant_id );
				$until_of[ $course ] = 0 === (int) $org && ! array_key_exists( $course, $until_of ) ? $x['until'] : null;
			}
		}
		foreach ( $until_of as $course => $until ) {
			if ( null === $until ) {
				Db::query( 'UPDATE %i SET access_until = NULL WHERE user_id = %d AND course_id = %d', Db::table( 'enrolments' ), $user, $course );
			} else {
				Db::query( 'UPDATE %i SET access_until = %s WHERE user_id = %d AND course_id = %d', Db::table( 'enrolments' ), $until, $user, $course );
			}
		}
		Services::grant_repo()->forget( $user );
		Services::enrolment_repo()->forget( $user );
		return new LmsWrite( ImportObject::USER, $user );
	}

	protected function undo_phases( ImportContext $c ): array {
		return array(
			fn( array $cur, float $deadline ): ?array => $this->walk(
				$c,
				ImportObject::GRANT,
				'grant',
				$cur,
				$deadline,
				static function ( array $entries ): array {
					$ids = RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
					self::delete_grants( $ids );
					return $ids;
				},
				500
			),
			fn( array $cur, float $deadline ): ?array => $this->walk( $c, ImportObject::USER, 'acc', $cur, $deadline, static fn( array $entries ): array => array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ), 1000 ),
		);
	}

	public static function delete_grants( array $ids ): void {
		if ( array() === $ids ) {
			return;
		}
		$users = (array) Transaction::run(
			static function () use ( $ids ): array {
				global $wpdb;
				$pairs = Db::rows( SqlPart::of( 'SELECT DISTINCT user_id, course_id FROM %i WHERE 1 = 1', Db::table( 'grants' ) )->add( SqlPart::and_in( 'id', $ids ) ) );
				Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'grants' ) )->add( SqlPart::and_in( 'id', $ids ) ) );
				foreach ( $pairs as $p ) {
					$left = Db::value( 'SELECT id FROM %i WHERE user_id = %d AND course_id = %d LIMIT 1', Db::table( 'grants' ), (int) $p['user_id'], (int) $p['course_id'] );
					if ( null !== $left ) {
						continue;
					}
					foreach ( array( 'enrolments', 'progress', 'item_progress', 'certificates' ) as $table ) {
						Db::query( 'DELETE FROM %i WHERE user_id = %d AND course_id = %d', Db::table( $table ), (int) $p['user_id'], (int) $p['course_id'] );
					}
				}
				return array_map( static fn( array $p ): int => (int) $p['user_id'], $pairs );
			}
		);
		foreach ( array_unique( $users ) as $user ) {
			Services::grant_repo()->forget( $user );
			Services::enrolment_repo()->forget( $user );
			Services::progress_repo()->forget( $user );
		}
		Services::gate()->forget();
	}
}
