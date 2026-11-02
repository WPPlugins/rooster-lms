<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Certificates\CertificateCode;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\GrantSource;
use RoosterLMS\Enrolment\ImportedGrant;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\MasterStudy\Site;
use RoosterLMS\Import\StepCount;

defined( 'ABSPATH' ) || exit;

final class GrantsStep extends BaseStep {

	public function key(): string {
		return 'grants';
	}

	public static function users( int $after, int $limit, ?Site $site = null ): array {
		global $wpdb;
		$parts = array( SqlPart::of( 'SELECT user_id FROM %i WHERE user_id > %d', Schema::table( Schema::USER_COURSES ), $after ) );
		if ( null !== $site ) {
			foreach ( array( Schema::USER_LESSONS, Schema::USER_QUIZZES ) as $table ) {
				if ( $site->has( $table ) ) {
					$parts[] = SqlPart::of( 'SELECT user_id FROM %i WHERE user_id > %d', Schema::table( $table ), $after );
				}
			}
			$parts[] = SqlPart::of( 'SELECT user_id FROM %i WHERE meta_key LIKE %s AND user_id > %d', $wpdb->usermeta, $wpdb->esc_like( CertificateCodesStep::META_PREFIX ) . '%', $after );
		}
		return array_map( 'intval', Db::col( SqlPart::of( 'SELECT DISTINCT user_id FROM (' )->add( SqlPart::join( ' UNION ', $parts ) )->add( SqlPart::of( ') u ORDER BY user_id LIMIT %d', max( 1, $limit ) ) ) ) );
	}

	public static function activity( Site $site, array $users ): array {
		global $wpdb;
		$users = Reader::ids( $users );
		$out   = array();
		if ( array() === $users ) {
			return $out;
		}
		$add = static function ( int $user, int $post, ?string $first, ?string $last, string $kind, int $n ) use ( &$out ): void {
			if ( $user <= 0 || $post <= 0 ) {
				return;
			}
			$cur = $out[ $user ][ $post ] ?? array(
				'first'       => null,
				'last'        => null,
				'lessons'     => 0,
				'attempts'    => 0,
				'submissions' => 0,
				'certificate' => false,
			);
			if ( null !== $first && ( null === $cur['first'] || $first < $cur['first'] ) ) {
				$cur['first'] = $first;
			}
			if ( null !== $last && ( null === $cur['last'] || $last > $cur['last'] ) ) {
				$cur['last'] = $last;
			}
			if ( 'certificate' === $kind ) {
				$cur['certificate'] = true;
			} else {
				$cur[ $kind ] += $n;
			}
			$out[ $user ][ $post ] = $cur;
		};
		if ( $site->has( Schema::USER_LESSONS ) ) {
			foreach ( Db::rows( 'SELECT user_id, course_id, COUNT(*) AS n, MIN(NULLIF(start_time, 0)) AS s, MIN(NULLIF(end_time, 0)) AS e, MAX(GREATEST(COALESCE(start_time, 0), COALESCE(end_time, 0))) AS l FROM %i WHERE user_id IN (' . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ') GROUP BY user_id, course_id', array_merge( array( Schema::table( Schema::USER_LESSONS ) ), $users ) ) as $row ) {
				$s = Reader::int( $row['s'] );
				$e = Reader::int( $row['e'] );
				$add( (int) $row['user_id'], (int) $row['course_id'], Reader::utc( $s > 0 && ( 0 === $e || $s < $e ) ? $s : $e ), Reader::utc( $row['l'] ), 'lessons', (int) $row['n'] );
			}
		}
		if ( $site->has( Schema::USER_QUIZZES ) ) {
			foreach ( Db::rows( 'SELECT user_id, course_id, COUNT(*) AS n, MIN(created_at) AS f, MAX(created_at) AS l FROM %i WHERE user_id IN (' . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ') GROUP BY user_id, course_id', array_merge( array( Schema::table( Schema::USER_QUIZZES ) ), $users ) ) as $row ) {
				$add( (int) $row['user_id'], (int) $row['course_id'], QuizzesStep::utc( $row['f'] ), QuizzesStep::utc( $row['l'] ), 'attempts', (int) $row['n'] );
			}
		}
		foreach ( Db::rows( "SELECT p.ID, p.post_author, p.post_date_gmt, s.meta_value AS student_id, c.meta_value AS course_id FROM %i p LEFT JOIN %i s ON s.post_id = p.ID AND s.meta_key = 'student_id' LEFT JOIN %i c ON c.post_id = p.ID AND c.meta_key = 'course_id' WHERE p.post_type = %s AND p.post_status NOT IN ('auto-draft', 'inherit', 'trash') AND COALESCE(NULLIF(s.meta_value, ''), p.post_author) IN (" . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ')', array_merge( array( $wpdb->posts, $wpdb->postmeta, $wpdb->postmeta, AssignmentsStep::USER_TYPE ), $users ) ) as $row ) {
			$user = Reader::int( $row['student_id'] ?? 0 );
			$user = $user > 0 ? $user : (int) $row['post_author'];
			$at   = Reader::str( $row['post_date_gmt'] ?? '' );
			$at   = '' !== $at && ! str_starts_with( $at, '0000' ) ? $at : null;
			$add( $user, Reader::int( $row['course_id'] ?? 0 ), $at, $at, 'submissions', 1 );
		}
		foreach ( Db::rows( 'SELECT user_id, meta_key, meta_value FROM %i WHERE meta_key LIKE %s AND user_id IN (' . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ')', array_merge( array( $wpdb->usermeta, $wpdb->esc_like( CertificateCodesStep::META_PREFIX ) . '%' ), $users ) ) as $row ) {
			$raw = Reader::str( maybe_unserialize( (string) $row['meta_value'] ) );
			if ( null !== ( CertificateCode::normalise( $raw ) ?? CertificateCode::legacy( $raw ) ) ) {
				$add( (int) $row['user_id'], Reader::int( substr( (string) $row['meta_key'], strlen( CertificateCodesStep::META_PREFIX ) ) ), null, null, 'certificate', 1 );
			}
		}
		return $out;
	}

	public static function groups( Site $site, array $users, bool $predict = false ): array {
		$out = array(
			'groups'  => array(),
			'former'  => array(),
			'skipped' => array(
				'deleted_user'          => 0,
				'placeholder_rows'      => 0,
				'course_not_imported'   => 0,
				'enterprise_zero'       => 0,
				'missing_hotel'         => 0,
				'former_deleted_user'   => 0,
				'former_course_missing' => 0,
				'former_placeholder'    => 0,
			),
			'details' => array(
				'deleted_user'          => array(),
				'course_not_imported'   => array(),
				'missing_hotel'         => array(),
				'former_deleted_user'   => array(),
				'former_course_missing' => array(),
			),
		);
		if ( array() === $users ) {
			return $out;
		}
		$rows    = Db::rows( 'SELECT user_course_id, user_id, course_id, enterprise_id, status, progress_percent, start_time, end_time FROM %i WHERE user_id IN (' . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ') ORDER BY user_id, user_course_id', array_merge( array( Schema::table( Schema::USER_COURSES ) ), $users ) );
		$exists  = Reader::existing_users( $users );
		$orgs    = $site->org_ids( array_map( static fn( array $r ): int => (int) $r['enterprise_id'], $rows ), $predict );
		$courses = $site->course_ids( array_map( static fn( array $r ): int => (int) $r['course_id'], $rows ), $predict );
		$held    = array();
		$holders = array();
		foreach ( $rows as $row ) {
			$user       = (int) $row['user_id'];
			$enterprise = (int) $row['enterprise_id'];
			$mapped = $courses[ (int) $row['course_id'] ] ?? 0;

			$held[ $user ][ 0 !== $mapped ? $mapped : 'post:' . (int) $row['course_id'] ] = true;
			if ( ! isset( $exists[ $user ] ) ) {
				++$out['skipped']['deleted_user'];
				$out['details']['deleted_user'][ $user ] = ( $out['details']['deleted_user'][ $user ] ?? 0 ) + 1;
				continue;
			}
			if ( $enterprise > 0 && $site->placeholder( $enterprise ) === $user ) {
				++$out['skipped']['placeholder_rows'];
				$holders[ $user ] = true;
				continue;
			}
			$course = $courses[ (int) $row['course_id'] ] ?? 0;
			if ( 0 === $course ) {
				++$out['skipped']['course_not_imported'];
				$out['details']['course_not_imported'][ (int) $row['course_id'] ] = ( $out['details']['course_not_imported'][ (int) $row['course_id'] ] ?? 0 ) + 1;
				continue;
			}
			$org = 0;
			if ( $enterprise <= 0 ) {
				++$out['skipped']['enterprise_zero'];
			} elseif ( isset( $orgs[ $enterprise ] ) ) {
				$org = $orgs[ $enterprise ];
			} else {
				++$out['skipped']['missing_hotel'];
				$out['details']['missing_hotel'][ $enterprise ] = ( $out['details']['missing_hotel'][ $enterprise ] ?? 0 ) + 1;
			}
			$key = $org . ':' . $course;
			if ( ! isset( $out['groups'][ $user ][ $key ] ) ) {
				$out['groups'][ $user ][ $key ] = array(
					'org'    => $org,
					'course' => $course,
					'rows'   => array(),
				);
			}
			$out['groups'][ $user ][ $key ]['rows'][] = $row;
		}
		$activity = self::activity( $site, $users );
		$posts    = array();
		foreach ( $activity as $by_post ) {
			$posts = array_merge( $posts, array_keys( $by_post ) );
		}
		$canon = array() === $posts ? array() : $site->course_ids( array_values( array_unique( $posts ) ), $predict );
		foreach ( $activity as $user => $by_post ) {
			foreach ( $by_post as $post => $a ) {
				$course = $canon[ $post ] ?? 0;
				if ( isset( $held[ $user ][ 0 !== $course ? $course : 'post:' . $post ] ) ) {
					continue;
				}
				if ( ! isset( $exists[ $user ] ) ) {
					++$out['skipped']['former_deleted_user'];
					$out['details']['former_deleted_user'][ $user ] = ( $out['details']['former_deleted_user'][ $user ] ?? 0 ) + 1;
					continue;
				}
				if ( 0 === $course ) {
					++$out['skipped']['former_course_missing'];
					$out['details']['former_course_missing'][ $post ] = ( $out['details']['former_course_missing'][ $post ] ?? 0 ) + 1;
					continue;
				}
				if ( isset( $holders[ $user ] ) ) {
					++$out['skipped']['former_placeholder'];
					continue;
				}
				$cur = $out['former'][ $user ][ $course ] ?? null;
				if ( null === $cur ) {
					$out['former'][ $user ][ $course ] = $a;
					continue;
				}
				$cur['first']        = null === $cur['first'] || ( null !== $a['first'] && $a['first'] < $cur['first'] ) ? $a['first'] : $cur['first'];
				$cur['last']         = null === $cur['last'] || ( null !== $a['last'] && $a['last'] > $cur['last'] ) ? $a['last'] : $cur['last'];
				$cur['lessons']     += $a['lessons'];
				$cur['attempts']    += $a['attempts'];
				$cur['submissions'] += $a['submissions'] ?? 0;
				$cur['certificate']  = $cur['certificate'] || $a['certificate'];

				$out['former'][ $user ][ $course ] = $cur;
			}
		}
		foreach ( $out['former'] as $user => $list ) {
			ksort( $list );
			$out['former'][ $user ] = $list;
		}
		return $out;
	}

	public static function former_dates( int $user, array $a ): array {
		$first = $a['first'] ?? $a['last'];
		if ( null === $first ) {
			$registered = get_userdata( $user );
			$first      = false !== $registered && '' !== (string) $registered->user_registered && ! str_starts_with( (string) $registered->user_registered, '0000' ) ? (string) $registered->user_registered : Clock::now();
		}
		$last = null !== $a['last'] && $a['last'] > $first ? $a['last'] : $first;
		return array( $first, $last );
	}

	public static function earliest_start( array $rows ): ?string {
		$min = 0;
		foreach ( $rows as $row ) {
			$t   = Reader::int( $row['start_time'] ?? 0 );
			$min = $t > 0 && ( 0 === $min || $t < $min ) ? $t : $min;
		}
		return Reader::utc( $min );
	}

	public function count( ImportContext $c ): StepCount {
		$out = array(
			'rows'         => 0,
			'grants'       => 0,
			'users'        => 0,
			'former'       => 0,
			'former_users' => 0,
		);
		if ( ! $this->site->has( Schema::USER_COURSES ) ) {
			return new StepCount( 0, $out );
		}
		$after = 0;
		do {
			$users = self::users( $after, 500, $this->site );
			if ( array() === $users ) {
				break;
			}
			$after = (int) end( $users );
			$set   = self::groups( $this->site, $users, true );
			foreach ( $set['groups'] as $groups ) {
				++$out['users'];
				foreach ( $groups as $group ) {
					++$out['grants'];
					$out['rows'] += count( $group['rows'] );
				}
			}
			foreach ( $set['former'] as $list ) {
				++$out['former_users'];
				$out['former'] += count( $list );
			}
			foreach ( $set['skipped'] as $k => $n ) {
				$out[ $k ] = ( $out[ $k ] ?? 0 ) + $n;
			}
		} while ( true );
		return new StepCount( $out['rows'] + $out['deleted_user'] + $out['placeholder_rows'] + $out['course_not_imported'] + $out['former'] + $out['former_deleted_user'] + $out['former_course_missing'] + $out['former_placeholder'], $out );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run || ! $this->site->has( Schema::USER_COURSES ) ) {
			return null;
		}
		$users = self::users( (int) $after, max( 1, $limit ), $this->site );
		if ( array() === $users ) {
			return null;
		}
		$set = self::groups( $this->site, $users );
		$sum = array_filter( $set['skipped'] );
		foreach ( $set['details'] as $check => $ids ) {
			foreach ( $ids as $id => $n ) {
				$type = in_array( $check, array( 'deleted_user', 'former_deleted_user' ), true ) ? ImportObject::MEMBER : ( 'missing_hotel' === $check ? ImportObject::ORG : ImportObject::POST );
				$this->finding( $c, $check, $type, (int) $id, str_starts_with( $check, 'former_' ) ? array( 'courses' => $n ) : array( 'rows' => $n ) );
			}
		}
		$last = null;
		foreach ( $users as $user ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$last = $user;
			foreach ( $this->one( $c, $user, $set['groups'][ $user ] ?? array() ) as $outcome => $n ) {
				$sum[ $outcome ] = ( $sum[ $outcome ] ?? 0 ) + $n;
			}
			foreach ( $this->former( $c, $user, $set['former'][ $user ] ?? array() ) as $outcome => $n ) {
				$sum[ $outcome ] = ( $sum[ $outcome ] ?? 0 ) + $n;
			}
		}
		$this->totals( $c, $sum );
		return null === $last ? null : (string) $last;
	}

	private function former( ImportContext $c, int $user, array $activity ): array {
		if ( array() === $activity ) {
			return array();
		}
		$entries = $this->entries( 'former', array_map( static fn( int $course ): string => $user . ':' . $course, array_keys( $activity ) ) );
		$have    = Services::enrolment_repo()->for_user( $user, array_keys( $activity ) );
		$grants  = array();
		$sums    = array();
		$out     = array();
		$detail  = array(
			'courses'      => 0,
			'lessons'      => 0,
			'attempts'     => 0,
			'submissions'  => 0,
			'certificates' => 0,
		);
		foreach ( $activity as $course => $a ) {
			list( $first, $last ) = self::former_dates( $user, $a );
			$key                  = $user . ':' . $course;
			$sum                  = self::checksum( array( $user, $course, $first, $last ) );
			$entry                = $entries[ $key ] ?? null;
			if ( null !== $entry && $entry->checksum === $sum && isset( $have[ (int) $course ] ) ) {
				$out['former_unchanged'] = ( $out['former_unchanged'] ?? 0 ) + 1;
				continue;
			}
			$sums[ $course ]   = $sum;
			$grants[ $course ] = new ImportedGrant( (int) $course, GrantSource::IMPORT->value, $first, $last );
			++$detail['courses'];
			$detail['lessons']      += $a['lessons'];
			$detail['attempts']     += $a['attempts'];
			$detail['submissions']  += $a['submissions'] ?? 0;
			$detail['certificates'] += $a['certificate'] ? 1 : 0;
		}
		if ( array() === $grants ) {
			return $out;
		}
		$results = (array) Transaction::run(
			static function () use ( $c, $user, $grants, $sums ): array {
				$results = Services::grants()->import_grants( 0, $user, array_values( $grants ), $c->actor );
				foreach ( $results as $course => $result ) {
					if ( isset( $sums[ $course ] ) ) {
						$c->ledger->put( 'former', $user . ':' . $course, ImportObject::GRANT, $result->grant_id, $sums[ $course ], LedgerMode::COPIED, null, $c->run->id );
					}
				}
				return $results;
			}
		);
		foreach ( $results as $result ) {
			$outcome         = $result->enrolment_changed ? 'former_enrolment' : 'former_kept';
			$out[ $outcome ] = ( $out[ $outcome ] ?? 0 ) + 1;
		}
		$this->finding( $c, 'former_enrolment', ImportObject::MEMBER, $user, $detail );
		return $out;
	}

	private function one( ImportContext $c, int $user, array $groups ): array {
		if ( array() === $groups ) {
			return array();
		}
		$ids = array();
		foreach ( $groups as $group ) {
			foreach ( $group['rows'] as $row ) {
				$ids[] = (string) (int) $row['user_course_id'];
			}
		}
		$entries = $this->entries( 'user_course', $ids );
		$desired = array();
		$by_org  = array();
		$sums    = array();
		$out     = array();
		$kept    = array();
		foreach ( $groups as $key => $group ) {
			$org = $group['org'];
			if ( $org > 0 && ! isset( $kept[ $org ] ) ) {
				$member       = Services::member_repo()->get( $org, $user );
				$kept[ $org ] = ( null === $member || ! $member->is_current() )
					&& null !== $this->entry( 'member', $org . ':' . $user )
					&& MembersStep::changed_since_import( $org, $user );
			}
			if ( $org > 0 && $kept[ $org ] ) {
				$out['changed_since_import'] = ( $out['changed_since_import'] ?? 0 ) + 1;
				continue;
			}
			if ( $org > 0 && ! isset( $desired[ $org ] ) ) {
				$desired[ $org ] = Services::programme()->desired( $org, $user );
			}
			$bits    = $org > 0 && isset( $desired[ $org ][ $group['course'] ] ) ? (int) $desired[ $org ][ $group['course'] ] : GrantSource::IMPORT->value;
			$start   = self::earliest_start( $group['rows'] ) ?? Clock::now();
			$row_ids = array_map( static fn( array $r ): int => (int) $r['user_course_id'], $group['rows'] );
			$sum     = self::checksum( array( $org, $user, $group['course'], $row_ids, $start, $bits ) );
			$same    = true;
			foreach ( $row_ids as $row_id ) {
				$entry = $entries[ (string) $row_id ] ?? null;
				$same  = $same && null !== $entry && $entry->checksum === $sum;
			}
			if ( $same ) {
				$out['unchanged'] = ( $out['unchanged'] ?? 0 ) + 1;
				continue;
			}
			$sums[ $key ]           = $sum;
			$by_org[ $org ][ $key ] = new ImportedGrant( $group['course'], $bits, $start );
		}
		foreach ( $by_org as $org => $grants ) {
			$results = (array) Transaction::run(
				static function () use ( $c, $org, $user, $grants, $groups, $sums ): array {
					$results = Services::grants()->import_grants( (int) $org, $user, array_values( $grants ), $c->actor );
					foreach ( $grants as $key => $grant ) {
						$result = $results[ $grant->course_id ] ?? null;
						if ( null === $result ) {
							continue;
						}
						foreach ( $groups[ $key ]['rows'] as $row ) {
							$c->ledger->put( 'user_course', (string) (int) $row['user_course_id'], ImportObject::GRANT, $result->grant_id, $sums[ $key ], LedgerMode::COPIED, null, $c->run->id );
						}
					}
					return $results;
				}
			);
			foreach ( $results as $result ) {
				$outcome         = 'grant_' . $result->outcome->value;
				$out[ $outcome ] = ( $out[ $outcome ] ?? 0 ) + 1;
			}
		}
		return $out;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return $this->walk( $c, ImportObject::GRANT, $cursor, $deadline, static fn( array $entries ): array => array_map( static fn( $e ): int => $e->object_id, $entries ), 1000 );
	}
}
