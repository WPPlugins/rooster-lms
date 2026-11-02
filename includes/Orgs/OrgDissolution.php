<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Jobs\CallbackHandler;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Jobs\RunStatus;

defined( 'ABSPATH' ) || exit;

final class OrgDissolution {

	public const RUN_KIND = 'org_dissolve';

	private const BATCH = 25;

	private const NAMES = 5;

	public function summary( int $org_id, Actor $actor ): array {
		Authorize::site_admin( $actor );
		$org = Services::org_repo()->get( $org_id );
		if ( null === $org ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$members   = Db::rows(

				'SELECT m.user_id, m.roles, ( SELECT COUNT(*) FROM %i o WHERE o.user_id = m.user_id AND o.left_at IS NULL AND o.org_id <> m.org_id ) AS rl_elsewhere
				FROM %i m WHERE m.org_id = %d AND m.left_at IS NULL ORDER BY m.user_id',
				Db::table( 'org_members' ),
				Db::table( 'org_members' ),
				$org_id

		);
		$deletable = DeletableAccounts::filter( $org_id, array_map( static fn( array $m ): int => (int) $m['user_id'], $members ) );
		$units     = Db::row( 'SELECT SUM(depth = 1) AS first, COUNT(*) AS `all` FROM %i WHERE org_id = %d AND state = %d AND depth > 0', Db::table( 'org_units' ), $org_id, OrgUnit::ACTIVE );
		$kept      = array_values( array_diff( array_map( static fn( array $m ): int => (int) $m['user_id'], $members ), $deletable ) );
		$names     = array();
		foreach ( MemberRepository::users( array_slice( $kept, 0, self::NAMES ) ) as $user ) {
			$names[] = $user['display_name'];
		}
		$time = Db::row(

				'SELECT ( SELECT COUNT(*) FROM %i o WHERE o.org_id = %d AND o.state <> %d ) AS rl_offerings, ( SELECT COUNT(*) FROM %i oe JOIN %i o ON o.id = oe.offering_id WHERE o.org_id = %d AND oe.status = %d ) AS rl_enrolled, ( SELECT COUNT(*) FROM %i cm JOIN %i c ON c.id = cm.cohort_id WHERE c.org_id = %d AND cm.left_at IS NULL ) AS rl_cohort_members',
				Db::table( 'offerings' ),
				$org_id,
				Offering::ARCHIVED,
				Db::table( 'offering_enrolments' ),
				Db::table( 'offerings' ),
				$org_id,
				OfferingEnrolment::ACTIVE,
				Db::table( 'cohort_members' ),
				Db::table( 'cohorts' ),
				$org_id

		);
		return array(
			'org_id'              => $org_id,
			'name'                => $org->name,
			'members'             => count( $members ),
			'learners_only_here'  => count( $deletable ),
			'members_kept'        => array(
				'count' => count( $kept ),
				'names' => $names,
			),
			'grants'              => (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE org_id = %d AND revoked_at IS NULL', Db::table( 'grants' ), $org_id ),
			'templates'           => (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE org_id = %d', Db::table( 'access_templates' ), $org_id ),
			'locations'           => (int) ( $units['first'] ?? 0 ),
			'units'               => (int) ( $units['all'] ?? 0 ),
			'role_assignments'    => (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE org_id = %d AND open_slot = 1', Db::table( 'role_assignments' ), $org_id ),
			'offerings'           => (int) ( $time['rl_offerings'] ?? 0 ),
			'offering_learners'   => (int) ( $time['rl_enrolled'] ?? 0 ),
			'cohort_members'      => (int) ( $time['rl_cohort_members'] ?? 0 ),
			'can_delete_accounts' => DeletableAccounts::allowed( $actor ),
		);
	}

	public function start( int $org_id, string $confirm_name, bool $delete_accounts, Actor $actor ): Run {
		Authorize::site_admin( $actor );
		$org = Services::org_repo()->get( $org_id );
		if ( null === $org ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( mb_strtolower( trim( $confirm_name ) ) !== mb_strtolower( trim( $org->name ) ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'confirm' ) );
		}
		if ( $delete_accounts && ! DeletableAccounts::allowed( $actor ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$run = Transaction::run(
			static function () use ( $org_id, $delete_accounts, $actor ): Run {
			$status = Db::value( 'SELECT status FROM %i WHERE id = %d FOR UPDATE', Db::table( 'orgs' ), $org_id );
				if ( null === $status || OrgStatus::DELETED->value === (int) $status ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( OrgDeletion::in_progress( $org_id ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => OrgDeletion::IN_PROGRESS ) );
				}
				return Services::runs()->create(
					self::RUN_KIND,
					array(
						'org'             => $org_id,
						'delete_accounts' => $delete_accounts,
					),
					$actor
				);
			}
		);
		Services::runs()->enqueue( $run->id );
		return $run;
	}

	public function handler(): CallbackHandler {
		return new CallbackHandler(
			self::RUN_KIND,
			function ( Run $run, array $cursor, float $deadline ): ?array {
				unset( $deadline );
				$org_id  = (int) ( $run->options['org'] ?? 0 );
				$actor   = $run->actor();
				$delete  = ! empty( $run->options['delete_accounts'] ) && DeletableAccounts::allowed( $actor );
				$phase   = (string) ( $cursor['phase'] ?? 'members' );
				$deleted = (int) ( $cursor['deleted'] ?? 0 );
			if ( 'members' === $phase ) {
					$members = Db::rows(

							'SELECT m.user_id, m.roles, ( SELECT COUNT(*) FROM %i o WHERE o.user_id = m.user_id AND o.left_at IS NULL AND o.org_id <> m.org_id ) AS rl_elsewhere
							FROM %i m WHERE m.org_id = %d AND m.left_at IS NULL ORDER BY m.user_id LIMIT %d',
							Db::table( 'org_members' ),
							Db::table( 'org_members' ),
							$org_id,
							self::BATCH

					);
					if ( array() === $members ) {
						return array(
							'phase'   => 'grants',
							'deleted' => $deleted,
						);
					}
					$doomed = $delete ? DeletableAccounts::filter( $org_id, array_map( static fn( array $m ): int => (int) $m['user_id'], $members ) ) : array();
					$ended  = 0;
					foreach ( $members as $member ) {
						Services::members()->remove( $org_id, (int) $member['user_id'], $actor, (int) $member['rl_elsewhere'] > 0 );
						++$ended;
					}
					if ( array() !== $doomed ) {
						foreach ( $doomed as $user_id ) {
							if ( ! function_exists( 'wp_delete_user' ) ) {
								require_once ABSPATH . 'wp-admin/includes/user.php';
							}
							if ( wp_delete_user( $user_id ) ) {
								++$deleted;
							}
						}
					}
					Services::runs()->add_totals(
						$run->id,
						array(
							'members_ended'    => $ended,
							'accounts_deleted' => count( $doomed ),
						)
					);
					return array(
						'phase'   => 'members',
						'deleted' => $deleted,
					);
				}
				if ( 'grants' === $phase ) {
					$users = array_map( 'intval', Db::col( 'SELECT DISTINCT user_id FROM %i WHERE org_id = %d AND revoked_at IS NULL ORDER BY user_id LIMIT %d', Db::table( 'grants' ), $org_id, self::BATCH ) );
					if ( array() === $users ) {
						return array(
							'phase'   => 'archive',
							'deleted' => $deleted,
						);
					}
					$revoked = 0;
					foreach ( $users as $user_id ) {
						$revoked += Services::grants()->revoke_all_in_org( $org_id, $user_id, $actor );
					}
					Services::runs()->add_totals( $run->id, array( 'grants_revoked' => $revoked ) );
					return array(
						'phase'   => 'grants',
						'deleted' => $deleted,
					);
				}
				Services::orgs()->set_status( $org_id, OrgStatus::ARCHIVED, $actor );
				do_action( 'rooster_lms_org_dissolved', $org_id, $deleted, $actor->user_id );
				return null;
			},
			static function ( Run $run, RunStatus $status ): void {
				unset( $run, $status );
				OrgScope::forget();
			}
		);
	}
}
