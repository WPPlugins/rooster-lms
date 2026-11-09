<?php

namespace RoosterLMS\Enrolment;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Jobs\CallbackHandler;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Jobs\RunHandler;
use RoosterLMS\Notify\NotificationKey;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\OrgUnitRepository;
use RoosterLMS\Orgs\ProtectedAccounts;

defined( 'ABSPATH' ) || exit;

final class BulkEnroller {

	public const ENROL_KIND = 'bulk_enrol';

	public const UNENROL_KIND = 'bulk_unenrol';

	private const BATCH = 50;

	private const CHUNK = 500;

	public function preview_enrol( BulkSelection $s, Actor $actor ): BulkPreview {
		return $this->preview( $s, $actor, true );
	}

	public function enrol( BulkSelection $s, string $token, bool $notify, Actor $actor ): int {
		return $this->start( $s, $token, $notify, $actor, true );
	}

	public function preview_unenrol( BulkSelection $s, Actor $actor ): BulkPreview {
		return $this->preview( $s, $actor, false );
	}

	public function unenrol( BulkSelection $s, string $token, bool $notify, Actor $actor ): int {
		return $this->start( $s, $token, $notify, $actor, false );
	}

	public function handlers(): array {
		return array(
			new CallbackHandler(
				self::ENROL_KIND,
				fn( Run $run, array $cursor, float $deadline ): ?array => $this->batch( $run, $cursor, $deadline, true )
			),
			new CallbackHandler(
				self::UNENROL_KIND,
				fn( Run $run, array $cursor, float $deadline ): ?array => $this->batch( $run, $cursor, $deadline, false )
			),
		);
	}

	private function preview( BulkSelection $s, Actor $actor, bool $enrol ): BulkPreview {
		return $this->preview_resolved( $s, $actor, $enrol )[0];
	}

	private function preview_resolved( BulkSelection $s, Actor $actor, bool $enrol ): array {
		self::authorize( $s, $actor );
		$r = $this->resolve( $s, $actor, $enrol );
		if ( $s->org_id > 0 ) {
			GrantService::authorize_members( $s->org_id, $r['learners'], $actor );
		}
		$pairs     = count( $r['learners'] ) * count( $r['courses'] );
		$have      = $this->holdings( $s->org_id, $r['learners'], $r['courses'] );
		$changes   = 0;
		$programme = 0;
		foreach ( $have as $sources ) {
			if ( $enrol ) {
				$changes += ( $sources & GrantSource::BULK->value ) !== 0 ? 0 : 1;
			} else {
				++$changes;
				$programme += ( $sources & ( GrantSource::MATRIX->value | GrantSource::AUDIENCE->value ) ) !== 0 ? 1 : 0;
			}
		}
		if ( $enrol ) {
			$changes += $pairs - count( $have );
		}
		$token = self::token( $enrol ? 'enrol' : 'unenrol', $s, $actor, $r['learners'], $r['courses'], $changes );
		return array( new BulkPreview( count( $r['learners'] ), count( $r['courses'] ), $pairs, $changes, $pairs - $changes, $r['excluded_catalogue'], $r['excluded_protected'], $programme, $token ), $r );
	}

	private function start( BulkSelection $s, string $token, bool $notify, Actor $actor, bool $enrol ): int {
		list( $fresh, $r ) = $this->preview_resolved( $s, $actor, $enrol );
		if ( ! hash_equals( $fresh->token, $token ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'stale_preview' ) );
		}
		$run = Services::runs()->create(
			$enrol ? self::ENROL_KIND : self::UNENROL_KIND,
			array(
				'selection' => $s->to_array(),
				'users'     => $r['learners'],
				'courses'   => $r['courses'],
				'notify'    => $notify,
			),
			$actor
		);
		Services::runs()->enqueue( $run->id );
		return $run->id;
	}

	private function batch( Run $run, array $cursor, float $deadline, bool $enrol ): ?array {
		$users   = array_values( array_map( 'intval', (array) ( $run->options['users'] ?? array() ) ) );
		$courses = CourseRepository::ids( (array) ( $run->options['courses'] ?? array() ) );
		$org_id  = (int) ( $run->options['selection']['org_id'] ?? 0 );
		$notify  = ! empty( $run->options['notify'] );
		$actor   = $run->actor();
		$at      = max( 0, (int) ( $cursor['at'] ?? 0 ) );
		$end     = min( count( $users ), $at + self::BATCH );
		$sum     = array(
			'learners'  => 0,
			'changed'   => 0,
			'unchanged' => 0,
			'skipped'   => 0,
		);
		for ( ; $at < $end; $at++ ) {
			if ( microtime( true ) >= $deadline ) {
				break;
			}
			$user_id = $users[ $at ];
			try {
				$changed = (int) Transaction::run(
					function () use ( $org_id, $user_id, $courses, $notify, $actor, $enrol, $run ): int {
						$results = $enrol
							? Services::grants()->grant_many( $org_id, $user_id, $courses, GrantSource::BULK, $actor )
							: Services::grants()->revoke_many( $org_id, $user_id, $courses, null, $actor );
						$mail    = array();
						$changed = 0;
						foreach ( $results as $course_id => $result ) {
							if ( $result->changed() ) {
								++$changed;
							}
							$counts = $enrol
								? in_array( $result->outcome, array( GrantOutcome::CREATED, GrantOutcome::REACTIVATED ), true )
								: GrantOutcome::REVOKED === $result->outcome;
							if ( $counts ) {
								$mail[] = (int) $course_id;
							}
						}
						if ( $notify && array() !== $mail ) {
							Services::notifier()->queue(
								$enrol ? NotificationKey::ENROLLED_BULK : NotificationKey::UNENROLLED_BULK,
								$user_id,
								$org_id,
								array(
									'course_ids' => $mail,
									'run_id'     => $run->id,
								),
								$actor
							);
						}
						return $changed;
					}
				);
				++$sum['learners'];
				$sum['changed']   += $changed;
				$sum['unchanged'] += count( $courses ) - $changed;
			} catch ( DomainError $e ) {
				unset( $e );
				++$sum['skipped'];
			}
		}
		Services::runs()->add_totals( $run->id, $sum );
		return $at >= count( $users ) ? null : array( 'at' => $at );
	}

	private function resolve( BulkSelection $s, Actor $actor, bool $enrol = true ): array {
		global $wpdb;
		$sel   = $s->to_array();
		$users = $sel['user_ids'];
		if ( $s->org_id > 0 ) {
			$units = $s->units();
			if ( array() !== $units ) {
				self::check_units( $s->org_id, $units, $actor );
			}
			$viewer      = $actor->is_trusted() ? null : OrgScope::for_user( $actor->user_id );
			$multi       = null === $viewer ? true === Services::org_repo()->get( $s->org_id )?->settings->multi_unit : $viewer->multi_unit( $s->org_id );
			$where       = null === $viewer ? SqlPart::of( '' ) : \RoosterLMS\Orgs\Branch::where( $viewer, $s->org_id, '', OrgScope::MANAGE_MASK );
			$plain_sql   = SqlPart::of( 'SELECT user_id FROM %i WHERE org_id = %d AND left_at IS NULL AND ( roles & %d ) <> 0', Db::table( 'org_members' ), $s->org_id, MemberRole::LEARNER->value );
			$learner_sql = $plain_sql->add( $where );
			$base        = $where->is_empty() ? Services::member_repo()->learner_ids( $s->org_id ) : array_map( 'intval', Db::col( $learner_sql->add( ' ORDER BY user_id' ) ) );
			$sql         = $learner_sql;
			if ( array() !== $sel['job_role_ids'] ) {
				$sql = $sql->add( SqlPart::of( ' AND job_role_id IN (' . implode( ',', array_fill( 0, count( $sel['job_role_ids'] ), '%d' ) ) . ')', $sel['job_role_ids'] ) );
			}
			if ( array() !== $units && $multi ) {
				$sql = $plain_sql->add( null === $viewer ? \RoosterLMS\Orgs\Branch::where_units( $s->org_id, '', null, $units, true ) : \RoosterLMS\Orgs\Branch::where( $viewer, $s->org_id, '', OrgScope::MANAGE_MASK, $units ) );
				if ( array() !== $sel['job_role_ids'] ) {
					$sql = $sql->add( SqlPart::of( ' AND job_role_id IN (' . implode( ',', array_fill( 0, count( $sel['job_role_ids'] ), '%d' ) ) . ')', $sel['job_role_ids'] ) );
				}
			} elseif ( array() !== $units ) {
				$sql = $sql->add( OrgUnitRepository::subtree_where( 'location_id', $units ) );
			}
			$site_wide = null !== $viewer && $viewer->is_site_wide();
			if ( ! $where->is_empty() && array() !== $users && ! $site_wide ) {
				self::check_users( $s->org_id, array_values( array_diff( $users, $base ) ), $where );
			}
			$named    = $site_wide && ! $where->is_empty() && array() !== $users ? Services::member_repo()->learner_ids( $s->org_id ) : $base;
			$filtered = array() !== $sel['job_role_ids'] || array() !== $units || array() !== $sel['wp_roles'];
			$chosen   = $filtered ? array_map( 'intval', Db::col( $sql->add( ' ORDER BY user_id' ) ) ) : ( array() === $users ? $base : array() );
			if ( array() !== $sel['wp_roles'] && array() !== $chosen ) {
				$chosen = self::with_roles( $sel['wp_roles'], $chosen );
			}
			$learners = array_values( array_unique( array_merge( $chosen, array_values( array_intersect( $users, $named ) ) ) ) );
		} else {
			$chosen   = array() === $sel['wp_roles'] ? array() : self::with_roles( $sel['wp_roles'], array() );
			$existing = array() === $users ? array() : array_map( 'intval', Db::col( 'SELECT ID FROM %i WHERE ID IN (' . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ')', array_merge( array( $wpdb->users ), $users ) ) );
			$learners = array_values( array_unique( array_merge( $chosen, $existing ) ) );
		}
		sort( $learners );
		$protected = 0;
		if ( ! $actor->is_trusted() && ! $actor->is_site_admin() ) {
			ProtectedAccounts::prime( $learners );
			$kept = array();
			foreach ( $learners as $user_id ) {
				if ( ProtectedAccounts::is_protected( $user_id ) ) {
					++$protected;
				} else {
					$kept[] = $user_id;
				}
			}
			$learners = $kept;
		}
		$wanted = $sel['course_ids'];
		if ( array() !== $sel['category_ids'] ) {
			$categories = array();
			foreach ( $sel['category_ids'] as $category_id ) {
				$categories = array_merge( $categories, $s->subcategories ? Services::category_repo()->subtree_ids( $category_id ) : array( $category_id ) );
			}
			$categories = CourseRepository::ids( $categories );
			if ( array() !== $categories ) {
				$wanted = array_merge(
					$wanted,
					array_map( 'intval', Db::col( 'SELECT DISTINCT object_id FROM %i WHERE object_type = %d AND category_id IN (' . implode( ',', array_fill( 0, count( $categories ), '%d' ) ) . ')', array_merge( array( Db::table( 'category_objects' ), ObjectType::COURSE->value ), $categories ) ) )
				);
			}
		}
		$wanted  = CourseRepository::ids( $wanted );
		$courses = array();
		foreach ( Services::course_repo()->get_many( $wanted ) as $id => $course ) {
			if ( ObjectState::ACTIVE === $course->state || ( ! $enrol && ObjectState::ARCHIVED === $course->state ) ) {
				$courses[] = $id;
			}
		}
		if ( $s->org_id > 0 && array() !== $courses ) {
			$in      = Services::catalogue_repo()->contains( $s->org_id, $courses );
			$courses = array_values( array_filter( $courses, static fn( int $id ): bool => $in[ $id ] ?? false ) );
		}
		sort( $courses );
		return array(
			'learners'           => $learners,
			'courses'            => $courses,
			'excluded_catalogue' => count( $wanted ) - count( $courses ),
			'excluded_protected' => $protected,
		);
	}

	private function holdings( int $org_id, array $learners, array $courses ): array {
		if ( array() === $learners || array() === $courses ) {
			return array();
		}
		$out = array();
		foreach ( array_chunk( $learners, self::CHUNK ) as $chunk ) {
			$rows = Db::rows(

					'SELECT user_id, course_id, sources FROM %i WHERE org_id = %d AND user_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') AND course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ') AND revoked_at IS NULL',
					array_merge( array( Db::table( 'grants' ), $org_id ), $chunk, $courses )

			);
			foreach ( $rows as $row ) {
				$out[ (int) $row['user_id'] . ':' . (int) $row['course_id'] ] = (int) $row['sources'];
			}
		}
		return $out;
	}

	private static function check_units( int $org_id, array $units, Actor $actor ): void {
		$found = Services::org_unit_repo()->get_many( $units );
		$scope = $actor->is_trusted() ? null : OrgScope::for_user( $actor->user_id );
		$scope?->prime_units( $units );
		foreach ( $units as $unit_id ) {
			$unit = $found[ $unit_id ] ?? null;
			$ok   = null !== $unit && $unit->org_id === $org_id && $unit->is_active() && ( null === $scope || $scope->can_manage_unit( $org_id, $unit_id ) );
			if ( ! $ok ) {
				DomainError::raise( ErrorCode::FORBIDDEN, array( 'reason' => 'scope' ) );
			}
		}
	}

	private static function check_users( int $org_id, array $users, SqlPart $where ): void {
		$users = CourseRepository::ids( $users );
		if ( array() === $users ) {
			return;
		}
		global $wpdb;
		$outside = Db::col(
			SqlPart::of(
				'SELECT user_id FROM %i WHERE org_id = %d AND left_at IS NULL AND user_id IN (' . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ')',
				array_merge( array( Db::table( 'org_members' ), $org_id ), $users )
			)->add( ' AND ( CASE WHEN 1 = 1' )->add( $where )->add( ' THEN 1 ELSE 0 END ) = 0 LIMIT 1' )
		);
		if ( array() !== $outside ) {
			DomainError::raise( ErrorCode::FORBIDDEN, array( 'reason' => 'scope' ) );
		}
	}

	private static function with_roles( array $roles, array $among ): array {
		$args = array(
			'role__in' => $roles,
			'fields'   => 'ID',
			'number'   => -1,
			'orderby'  => 'ID',
		);
		if ( array() !== $among ) {
			$args['include'] = $among;
		}
		return array_map( 'intval', (array) get_users( $args ) );
	}

	private static function authorize( BulkSelection $s, Actor $actor ): void {
		if ( $s->org_id < 0 ) {
			DomainError::raise( ErrorCode::INVALID );
		}
		if ( 0 === $s->org_id ) {
			Authorize::site_admin( $actor );
			return;
		}
		Authorize::members( $actor, $s->org_id );
	}

	private static function token( string $kind, BulkSelection $s, Actor $actor, array $learners, array $courses, int $changes ): string {
		$data = $kind . '|' . wp_json_encode( $s->to_array() ) . '|' . $actor->user_id . '|' . md5( implode( ',', $learners ) ) . '|' . md5( implode( ',', $courses ) ) . '|' . $changes;
		return substr( hash_hmac( 'sha256', 'rooster_lms_bulk|' . $data, wp_salt( 'nonce' ) ), 0, 32 );
	}
}
