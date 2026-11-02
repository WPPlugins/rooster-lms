<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Lock;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Slug;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Notify\NotificationKey;
use RoosterLMS\Notify\Notifier;
use RoosterLMS\Orgs\Registration\FieldDef;
use RoosterLMS\Orgs\Registration\FieldSet;
use RoosterLMS\Orgs\Registration\FieldParsers;
use RoosterLMS\Orgs\Registration\FieldValues;

defined( 'ABSPATH' ) || exit;

final class Registration {

	public const SKIP = 'skip';

	public const OVERWRITE = 'overwrite';

	public const MOVE = 'move';

	public const ADD = 'add';

	public const ADD_ALLOW = 'add_allow';

	public const ON_EXISTING = array( self::SKIP, self::OVERWRITE, self::ADD, self::ADD_ALLOW, self::MOVE );

	private const WIDE = 14;

	private const KIND_SELECT = 'sel' . 'ect'; // phpcs:ignore Generic.Strings.UnnecessaryStringConcat.Found -- deliberate (see above).

	private const CHUNK = 500;

	private ?array $batch = null;

	private string $existing_mode = '';

	private ?\WeakMap $option_index = null;

	public function register( int $org_id, StaffRow $row, Actor $actor, string $on_existing = self::OVERWRITE ): RegistrationResult {
		Authorize::members( $actor, $org_id );
		$plan = $this->plan( $org_id, $row, $actor, $on_existing );
		if ( null !== $plan['result'] ) {
			return $plan['result'];
		}
		if ( $plan['q3'] ) {
			return $this->q3_add( $org_id, $plan, $actor );
		}
		if ( $plan['move'] ) {
			return $this->move( $org_id, $plan['user_id'], $row, $plan['roles'], $plan['patch'], $actor, $plan );
		}
		if ( $plan['add'] ) {
			return $this->add_existing( $org_id, $plan['user_id'], $row, $actor, $plan );
		}
		if ( $plan['user_id'] > 0 ) {
			return $this->update( $org_id, $plan['user_id'], $row, $plan['roles'], $plan['patch'], $actor, $plan );
		}
		return $this->create( $org_id, $row, $actor, $plan );
	}

	public function predict( int $org_id, StaffRow $row, Actor $actor, string $on_existing = self::OVERWRITE ): RegistrationResult {
		return $this->predict_rows( $org_id, array( $row ), $actor, $on_existing )[0];
	}

	public function predict_rows( int $org_id, array $rows, Actor $actor, string $on_existing = self::OVERWRITE ): array {
		$needs = self::unit_scoped( $actor, $org_id );
		foreach ( $rows as $row ) {
			$needs = $needs || array() !== $row->manages || array() !== $row->teaches;
		}
		$mode                = $this->existing_mode;
		$this->existing_mode = $on_existing;
		try {
			return $this->predict_within( $org_id, $rows, $actor, $on_existing, $needs );
		} finally {
			$this->existing_mode = $mode;
		}
	}

	private function predict_within( int $org_id, array $rows, Actor $actor, string $on_existing, bool $needs ): array {
		return $this->within(
			$org_id,
			$rows,
			true,
			$needs,
			function () use ( $org_id, $rows, $actor, $on_existing ): array {
				$this->prime_scope( $org_id, $rows, $actor );
				$out   = array();
				$seen  = array();
				$seats = array(
					'org'   => $this->org_free( $org_id ),
					'pools' => $this->pool_free( $org_id, $this->resolver( $org_id )->pools() ),
				);
				foreach ( $rows as $key => $row ) {
					$email = strtolower( trim( $row->email ) );
					if ( isset( $seen[ $email ] ) ) {
						$out[ $key ] = RegistrationResult::typed( 'invalid', 0, array( 'duplicate' ), $row );
						continue;
					}
					$seen[ $email ] = true;
					$out[ $key ]    = $this->take_seat( $this->forecast( $org_id, $row, $actor, $on_existing ), $seats );
				}
				return $out;
			}
		);
	}

	private function prime_scope( int $org_id, array $rows, Actor $actor ): void {
		if ( null === $this->batch || ! self::unit_scoped( $actor, $org_id ) ) {
			return;
		}
		$resolver = $this->batch['resolver'];
		$ids      = array();
		foreach ( $rows as $row ) {
			$ids = array_merge( $ids, $resolver->candidates( RegistrationResult::typed_segments( $row ) ) );
			if ( ! $row->by_id && array() !== $row->cells ) {
				$ids = array_merge( $ids, $resolver->cell_candidates( $row->cells ) );
			}
			foreach ( array_merge( $row->manages, $row->teaches ) as $text ) {
				$ids = array_merge( $ids, $resolver->candidates( array( (string) $text ), true ) );
			}
		}
		foreach ( $this->batch['members'] as $member ) {
			if ( null !== $member ) {
				$ids[] = $member->location_id;
			}
		}
		foreach ( $this->batch['placed'] ?? array() as $units ) {
			$ids = array_merge( $ids, $units );
		}
		foreach ( (array) $this->batch['assignments'] as $list ) {
			foreach ( $list as $assignment ) {
				$ids[] = $assignment->unit_id;
			}
		}
		OrgScope::for_user( $actor->user_id )->prime_units( $ids );
	}

	public function register_rows( int $org_id, array $rows, Actor $actor, string $on_existing = self::OVERWRITE ): array {
		return $this->within(
			$org_id,
			$rows,
			false,
			false,
			function () use ( $org_id, $rows, $actor, $on_existing ): array {
				$out = array();
				foreach ( $rows as $key => $row ) {
					try {
						$out[ $key ] = $this->register( $org_id, $row, $actor, $on_existing );
					} catch ( DomainError $e ) {
						$reason      = (string) ( $e->data['reason'] ?? '' );
						$out[ $key ] = RegistrationResult::typed( 'invalid', 0, array( '' !== $reason ? $reason : $e->error->value ), $row );
					}
				}
				return $out;
			}
		);
	}

	private function plan( int $org_id, StaffRow $row, Actor $actor, string $on_existing = self::OVERWRITE ): array {
		$org = null !== $this->batch && $this->batch['org'] === $org_id && ( $this->batch['org_row'] ?? null ) instanceof Org ? $this->batch['org_row'] : Services::org_repo()->get( $org_id );
		if ( null === $org ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$resolver = $this->resolver( $org_id );
		$scope    = self::restricted( $actor ) ? OrgScope::for_user( $actor->user_id ) : null;
		$scoped   = null !== $scope && ! $scope->can_manage( $org_id );
		$problems = $row->problems;
		$email    = trim( $row->email );
		if ( ! NameUtils::is_valid_email( $email ) || ! is_email( $email ) ) {
			$problems[] = 'email';
		}
		foreach ( array(
			'first_name' => $row->first_name,
			'last_name'  => $row->last_name,
		) as $field => $value ) {
			if ( '' !== $value && ! NameUtils::is_valid_name( $value ) ) {
				$problems[] = $field;
			}
		}
		$job_role = null;
		if ( '' !== trim( $row->job_role ) ) {
			$named_role = $this->jobs( $org_id )->find( $row->job_role );
			if ( $named_role > 0 ) {
				$job_role = $named_role;
			} else {
				$problems[] = JobRoleIndex::AMBIGUOUS === $named_role ? 'job_role_ambiguous' : 'job_role';
			}
		}
		$visible  = $scoped ? $this->visible_to( $scope, $org_id, $resolver ) : null;
		$header   = array() !== $row->unit_path;
		$segments = RegistrationResult::typed_segments( $row );
		$cells = $row->by_id ? array() : self::level_cells( $row->cells );
		if ( array() !== $cells ) {
			$header   = true;
			$found    = $resolver->resolve_cells( $cells, self::present_levels( $row->cells ), $resolver->start(), $visible );
			$segments = array_values( array_filter( array_map( static fn( $s ): string => trim( (string) $s ), $cells ), static fn( string $s ): bool => '' !== $s ) );
		} else {
			$found = $this->resolve_unit( $resolver, $segments, $visible, $row->by_id );
		}
		$unit = $found['unit'];
		$under = 0 === $unit && '' === $found['problem'] && ApparentRoot::filters() ? ApparentRoot::unit_in( $org_id ) : 0;
		if ( $under > 0 && $resolver->allows( $under, Level::ALLOWS_MEMBERS ) ) {
			$unit = $under;
		}
		if ( '' !== $found['problem'] ) {
			$problems[] = $header ? $found['problem'] : 'location';
		}
		$multi  = $org->settings->multi_unit;
		$extras = array();
		if ( $multi ) {
			$named    = $this->named_extras( $resolver, $row, $visible );
			$problems = array_merge( $problems, $named['problems'] );
			$extras   = array_values( array_diff( $named['units'], array( $unit ) ) );
			if ( 0 === $unit && '' === $found['problem'] && array() !== $extras ) {
				$unit = (int) array_shift( $extras );
			}
			foreach ( $extras as $extra ) {
				if ( $scoped && ! $scope->can_manage_unit( $org_id, $extra ) ) {
					$problems[] = 'scope';
				}
			}
			if ( count( $extras ) + ( $unit > 0 ? 1 : 0 ) > PlacementService::MAX ) {
				$problems[] = 'placement';
			}
		}
		if ( $scoped && $unit > 0 && ! $scope->can_manage_unit( $org_id, $unit ) ) {
			$problems[] = 'scope';
		}
		$manages = $this->entries( $resolver, $org_id, $row->manages, $scope, $scoped, $visible, $row->by_id );
		$teaches = $this->entries( $resolver, $org_id, $row->teaches, $scope, false, $visible, $row->by_id );
		if ( ! $manages['ok'] ) {
			$problems[] = 'manages';
		}
		if ( ! $teaches['ok'] ) {
			$problems[] = 'teaches';
		}
		$set    = FieldSet::for_settings( $org->settings );
		$fields = $this->field_cells( $org, $set, $row );
		$who    = null;
		if ( array() !== $fields['retired'] ) {
			$who    = $this->who( $org_id, $email );
			$member = null !== $who['member'] ? (int) $who['member']->user_id : 0;
			$held   = $member > 0 ? ( FieldValues::read( $org_id, array( $member ) )[ $member ] ?? array() ) : array();
			foreach ( $fields['retired'] as $field_id => $value ) {
				if ( ( $held[ $field_id ] ?? null ) !== FieldValues::clean( (string) $value ) ) {
					$fields['problems'][] = 'x' . (int) $field_id . '.kind';
					unset( $fields['values'][ $field_id ], $fields['unique'][ $field_id ] );
				}
			}
		}
		$checks = array_merge( $fields['problems'], $this->missing( $org, $set, $row, $resolver, $unit, $found['problem'] ) );
		$codes  = array();
		foreach ( $checks as $check ) {
			$codes[] = is_array( $check ) ? $check[0] : $check;
		}
		$holders = array() === $problems ? $this->holders( $org_id, $fields['unique'], $email ) : array();
		if ( array() === $problems && ( array() !== $holders || array() !== array_filter( $checks, 'is_array' ) ) ) {
			$who     = $this->who( $org_id, $email );
			$current = null !== $who['member'] && $who['member']->is_current();
			$codes   = array();
			foreach ( $checks as $check ) {
				if ( is_array( $check ) && $current && ( 'unit' !== $check[1] || 0 === $unit || $unit === $who['member']->location_id ) ) {
					continue;
				}
				$codes[] = is_array( $check ) ? $check[0] : $check;
			}
			foreach ( $holders as $field_id => $holder ) {
				if ( $holder !== $who['user'] ) {
					$codes[] = 'x' . $field_id . '.unique';
				}
			}
		}
		$problems = array_values( array_unique( array_merge( $problems, $codes ) ) );
		if ( array() === $problems ) {
			$this->claim( $fields['unique'], $email );
		}
		$roles = MemberRole::LEARNER->value | ( true === $row->is_manager ? MemberRole::MANAGER->value : 0 ) | ( true === $row->is_instructor ? MemberRole::INSTRUCTOR->value : 0 );
		$keep  = MemberRole::REPORTER->value | ( null === $row->is_manager ? MemberRole::MANAGER->value : 0 ) | ( null === $row->is_instructor ? MemberRole::INSTRUCTOR->value : 0 );
		$patch = new MemberPatch(
			'' === trim( $row->job_role ) ? null : ( $job_role ?? 0 ),
			$unit > 0 ? $unit : null,
			$row->status,
			$row->active_until
		);
		$lang   = Switcher::current();
		$usable = $unit > 0 && ! in_array( 'scope', $problems, true );
		$in_scope = array();
		foreach ( $multi ? array_merge( array( $unit ), $extras ) : array() as $named_unit ) {
			if ( $named_unit > 0 && ( ! $scoped || $scope->can_manage_unit( $org_id, $named_unit ) ) && ! in_array( $named_unit, $in_scope, true ) ) {
				$in_scope[] = $named_unit;
			}
		}
		$view = new RegistrationResult(
			'invalid',
			0,
			array(),
			$usable ? $unit : 0,
			$usable ? $resolver->segments( $unit, $lang ) : $segments,
			$usable ? $resolver->label( $unit, $lang ) : RegistrationResult::join( $segments ),
			$manages['view'],
			$teaches['view'],
			0,
			0,
			$in_scope
		);
		$out  = array(
			'result'  => null,
			'user_id' => 0,
			'roles'   => $roles,
			'keep'    => $keep,
			'patch'   => $patch,
			'move'    => false,
			'unit'    => $unit,
			'scoped'  => $scoped,
			'member'  => null,
			'view'    => $view,
			'manages' => $manages['ids'],
			'teaches' => $teaches['ids'],
			'multi'   => $multi,
			'extras'  => $extras,
			'q3'      => false,
			'add'     => false,
			'allow'   => array(),
			'others'  => array(),
			'shared'  => false,
			'values'  => $fields['values'],
			'unique'  => $fields['unique'],
			'lock'    => $set->has_unique() && FieldValues::ready(),
			'org'     => $org,
		);
		if ( array() !== $problems ) {
			$out['result'] = $view->with( 'invalid', 0, $problems );
			return $out;
		}
		$user_id = null !== $who ? $who['user'] : $this->account( $email );
		if ( 0 === $user_id ) {
			if ( $scoped && 0 === $unit ) {
				$out['result'] = $view->with( 'invalid', 0, array( 'scope' ) );
			}
			return $out;
		}
		$member = null !== $who ? $who['member'] : $this->membership( $org_id, $user_id );
		$wide   = $actor->is_trusted() || $actor->is_site_admin();
		if ( $scoped && ( null === $member || ! $member->is_current() ) ) {
			$out['result'] = $view->with( 'invalid', 0, array( 'scope' ) );
			return $out;
		}
		if ( null === $member || ! $member->is_current() ) {
			if ( self::MOVE === $on_existing && $wide ) {
				if ( ProtectedAccounts::is_protected( $user_id ) && ! $actor->is_trusted() && ! user_can( $actor->user_id, 'manage_options' ) ) {
					$out['result'] = $view->with( 'protected', 0, array() );
					return $out;
				}
				$out['user_id'] = $user_id;
				$out['move']    = true;
				$out['member'] = $member;
				$out['others'] = self::other_orgs( $org_id, $user_id );
				return $out;
			}
			if ( ( self::ADD === $on_existing || self::ADD_ALLOW === $on_existing ) && self::may_add_existing( $org_id, $actor ) ) {
				$others = self::other_orgs( $org_id, $user_id );
				$both   = $wide || array() !== array_intersect( $others, OrgScope::for_user( $actor->user_id )->org_ids( MemberRole::MANAGER->value ) );
				if ( $both ) {
					if ( ProtectedAccounts::is_protected( $user_id ) && ! $actor->is_trusted() && ! user_can( $actor->user_id, 'manage_options' ) ) {
						$out['result'] = $view->with( 'protected', 0, array() );
						return $out;
					}
					$out['user_id'] = $user_id;
					$out['add']     = true;
					$out['member']  = $member;
					$out['others']  = $others;
					$out['shared']  = array() !== $others;
					$out['allow']   = self::ADD_ALLOW === $on_existing ? $this->allow_orgs( $org_id, $user_id, $row, $actor, $others ) : array();
					return $out;
				}
			}
			$out['result'] = $view->with( 'exists_elsewhere', 0, array() );
			return $out;
		}
		if ( $scoped && ! $this->covers( $scope, $org_id, $member, $multi ) ) {
			if ( $multi && self::SKIP !== $on_existing && $this->q3_allows( $org_id, $member, $actor, array_merge( array( $unit ), $extras ) ) ) {
				$out['user_id'] = $user_id;
				$out['member']  = $member;
				$out['q3']      = true;
				return $out;
			}
			$out['result'] = $view->with( 'invalid', 0, array( 'scope' ) );
			return $out;
		}
		if ( self::SKIP === $on_existing ) {
			$out['result'] = $view->with( 'skipped', $user_id, array() );
			return $out;
		}
		if ( self::guards_managers( $actor, $scoped, $user_id ) && $member->has( MemberRole::MANAGER ) ) {
			$out['result'] = $view->with( 'protected', 0, array() );
			return $out;
		}
		if ( ProtectedAccounts::is_protected( $user_id ) && ! $wide ) {
			$out['result'] = $view->with( 'protected', 0, array() );
			return $out;
		}
		if ( $actor->user_id === $user_id && false === $row->is_manager && $member->has( MemberRole::MANAGER ) ) {
			$out['result'] = $view->with( 'own_manager', $user_id, array() );
			return $out;
		}
		$out['user_id'] = $user_id;
		$out['member']  = $member;
		$out['shared'] = $org->settings->multi_org && array() !== self::other_orgs( $org_id, $user_id );
		return $out;
	}

	public static function may_add_existing( int $org_id, Actor $actor ): bool {
		if ( $actor->is_trusted() || $actor->is_site_admin() ) {
			return true;
		}
		if ( $actor->is_learner() || $actor->user_id <= 0 || $org_id <= 0 ) {
			return false;
		}
		$ids = OrgScope::for_user( $actor->user_id )->org_ids( MemberRole::MANAGER->value );
		return in_array( $org_id, $ids, true ) && count( $ids ) >= 2;
	}

	private static function other_orgs( int $org_id, int $user_id ): array {
		$out = array();
		foreach ( Services::member_repo()->memberships_of( $user_id ) as $membership ) {
			if ( $membership->org_id !== $org_id ) {
				$out[] = $membership->org_id;
			}
		}
		return $out;
	}

	private function allow_orgs( int $org_id, int $user_id, StaffRow $row, Actor $actor, array $others ): array {
		if ( ! $actor->is_site_admin() || true !== $row->is_manager || array() === $others ) {
			return array();
		}
		foreach ( Services::member_repo()->memberships_of( $user_id ) as $membership ) {
			if ( $membership->org_id !== $org_id && ! $membership->has( MemberRole::MANAGER ) ) {
				return array();
			}
		}
		$ids = array_values( array_unique( array_merge( array( $org_id ), $others ) ) );
		sort( $ids );
		return $ids;
	}

	private static function add_allowed( int $org_id, array $plan ): bool {
		if ( array() === $plan['others'] || array() !== $plan['allow'] ) {
			return true;
		}
		foreach ( array_merge( array( $org_id ), $plan['others'] ) as $id ) {
			$settings = Services::member_repo()->org_settings_seen( (int) $id ) ?? Services::org_repo()->get( (int) $id )?->settings;
			if ( true !== $settings?->multi_org ) {
				return false;
			}
		}
		return true;
	}

	private function add_existing( int $org_id, int $user_id, StaffRow $row, Actor $actor, array $plan ): RegistrationResult {
		$wide     = $actor->is_trusted() || $actor->is_site_admin();
		$roles    = self::roles_after( 0, $plan['roles'], $actor, false, $plan['keep'] );
		$problems = self::dropped( $plan['roles'], $roles, false, $plan['keep'] );
		$adder = $wide ? $actor : Actor::staff( $actor->user_id );
		$patch = $plan['patch'];
		try {
			$done = Transaction::run(
				function () use ( $org_id, $user_id, $roles, $patch, $actor, $adder, $plan ): array {
					self::lock_first( $org_id, $plan );
					Services::people()->sync( $user_id );
					Services::people()->lock( $user_id );
					foreach ( $plan['allow'] as $id ) {
						Services::orgs()->update_settings( (int) $id, array( 'multi_org' => true ), $actor );
					}
					Services::members()->add( $org_id, $user_id, $roles, $adder );
					if ( ! $patch->is_empty() ) {
						Services::members()->update_profile( $org_id, $user_id, $patch, $actor );
					}
					foreach ( $plan['extras'] as $extra ) {
						Services::placements()->add( $org_id, $user_id, $extra, $actor );
					}
					$this->write_values( $org_id, $user_id, $plan, $actor, false );
					if ( ( $roles & MemberRole::LEARNER->value ) !== 0 ) {
						Services::programme()->reconcile_learner( $org_id, $user_id, $actor, false );
					}
					return $this->add_assignments( $org_id, $user_id, $plan, $actor, true );
				}
			);
		} catch ( DomainError $e ) {
			if ( ErrorCode::MEMBER_ELSEWHERE === $e->error ) {
				return $plan['view']->with( 'invalid', 0, array( 'member_elsewhere' ) );
			}
			throw $e;
		}
		$names = $plan['shared'] ? array() : self::names_of( $user_id, $row );
		if ( array() !== $names ) {
			wp_update_user( $names );
		}
		Roles::sync( $user_id );
		return self::with_assignments( $plan['view']->with( 'added', $user_id, array_merge( $problems, self::add_notices( $user_id, $row, $plan ) ) ), $done );
	}

	private static function add_notices( int $user_id, StaffRow $row, array $plan ): array {
		$out = array();
		if ( $plan['shared'] && array() !== self::names_of( $user_id, $row ) ) {
			$out[] = 'shared_person';
		}
		if ( array() !== $plan['allow'] ) {
			$out[] = 'multi_org_allowed';
		}
		return $out;
	}

	private function forecast( int $org_id, StaffRow $row, Actor $actor, string $on_existing ): array {
		$plan = $this->plan( $org_id, $row, $actor, $on_existing );
		$view = $plan['view'];
		$out  = array(
			'result' => $plan['result'] ?? $view,
			'unit'   => $plan['unit'],
			'member' => $plan['member'],
			'roles'  => 0,
			'named'  => array_values( array_filter( array_merge( array( $plan['unit'] ), $plan['extras'] ) ) ),
			'held'   => $plan['multi'] && $plan['user_id'] > 0 && ! $plan['move'] ? $this->placed_units( $org_id, $plan['user_id'] ) : array(),
			'multi'  => $plan['multi'],
		);
		if ( null !== $plan['result'] ) {
			return $out;
		}
		if ( $plan['multi'] && $plan['user_id'] > 0 && ! $plan['move'] && count( array_unique( array_merge( $out['held'], $out['named'] ) ) ) > PlacementService::MAX ) {
			$out['result'] = $view->with( 'invalid', 0, array( 'placement' ) );
			return $out;
		}
		if ( $plan['q3'] ) {
			$out['result'] = $view->with( array() === array_diff( $out['named'], $out['held'] ) ? 'unchanged' : 'updated', $plan['user_id'], array() );
			$out['roles']  = $plan['member']->roles;
			return $out;
		}
		if ( $plan['move'] ) {
			$out['result'] = $view->with( 'moved', 0, array() )->with_ends( count( $plan['others'] ) );
			$out['roles']  = $plan['roles'];
			return $out;
		}
		if ( $plan['add'] ) {
			if ( ! self::add_allowed( $org_id, $plan ) ) {
				$out['result'] = $view->with( 'invalid', 0, array( 'member_elsewhere' ) );
				return $out;
			}
			$out['roles']  = self::roles_after( 0, $plan['roles'], $actor, false, $plan['keep'] );
			$out['result'] = $view->with( 'added', $plan['user_id'], array_merge( self::dropped( $plan['roles'], $out['roles'], false, $plan['keep'] ), self::add_notices( $plan['user_id'], $row, $plan ) ) );
			return $out;
		}
		if ( 0 === $plan['user_id'] ) {
			$out['roles']  = self::roles_after( 0, $plan['roles'], $actor, $plan['scoped'], $plan['keep'] );
			$out['result'] = $view->with( 'created', 0, self::dropped( $plan['roles'], $out['roles'], $plan['scoped'], $plan['keep'] ) );
			return $out;
		}
		$member  = $plan['member'];
		$user    = get_userdata( $plan['user_id'] );
		$granted = null === $member ? $plan['roles'] : self::roles_after( $member->roles, $plan['roles'], $actor, $plan['scoped'], $plan['keep'] );
		$shared = $plan['shared'] && array() !== self::names_of( $plan['user_id'], $row );
		$same   = null !== $member && $user instanceof \WP_User
			&& ( $plan['shared'] || '' === $row->first_name || (string) $user->first_name === $row->first_name )
			&& ( $plan['shared'] || '' === $row->last_name || (string) $user->last_name === $row->last_name )
			&& ( $actor->user_id === $plan['user_id'] || $granted === $member->roles )
			&& ( null === $plan['patch']->job_role_id || $plan['patch']->job_role_id === $member->job_role_id )
			&& ( $plan['multi'] ? array() === array_diff( $out['named'], $out['held'] ) && ( array() === $out['named'] || $out['named'][0] === $member->location_id ) : ( null === $plan['patch']->location_id || $plan['patch']->location_id === $member->location_id ) )
			&& ( null === $plan['patch']->status || $plan['patch']->status === $member->status )
			&& ( null === $plan['patch']->active_until || ( '' === $plan['patch']->active_until ? null : $plan['patch']->active_until ) === $member->active_until )
			&& ! $this->adds_assignments( $org_id, $plan['user_id'], $plan )
			&& ! $this->values_change( $org_id, $plan );
		$out['result'] = $view->with( $same ? 'unchanged' : 'updated', $plan['user_id'], array_merge( self::dropped( $plan['roles'], $granted, $plan['scoped'], $plan['keep'] ), $shared ? array( 'shared_person' ) : array() ) );
		$out['roles']  = null !== $member && $actor->user_id === $plan['user_id'] ? $member->roles : $granted;
		if ( null !== $member ) {
			$out['result'] = $out['result']->with_roles( $member->roles, $out['roles'] );
		}
		return $out;
	}

	private function create( int $org_id, StaffRow $row, Actor $actor, array $plan ): RegistrationResult {
		$roles    = self::roles_after( 0, $plan['roles'], $actor, $plan['scoped'], $plan['keep'] );
		$problems = self::dropped( $plan['roles'], $roles, $plan['scoped'], $plan['keep'] );
		$patch    = $plan['patch'];
		$unit     = $plan['unit'];
		Authorize::member_write( $actor, $org_id, $unit );
		$this->check_seats( $org_id, $unit );
		$email   = strtolower( trim( $row->email ) );
		$display = trim( $row->first_name . ' ' . $row->last_name );
		$login   = NameUtils::username( $email, $row->first_name, $row->last_name );
		$user_id = wp_insert_user(
			array(
				'user_login'   => $login,
				'user_email'   => $email,
				'user_pass'    => wp_generate_password( 24, true, true ),
				'first_name'   => $row->first_name,
				'last_name'    => $row->last_name,
				'display_name' => '' !== $display ? $display : $login,
				'role'         => 'subscriber',
			)
		);
		if ( is_wp_error( $user_id ) ) {
			return $plan['view']->with( 'invalid', 0, array( 'email' ) );
		}
		$user_id = (int) $user_id;
		$this->remember( $email, $user_id );
		Notifier::mark_new_user( $user_id );
		$placer = $plan['scoped'] ? Actor::staff( $actor->user_id ) : $actor;
		try {
			$done = Transaction::run(
				function () use ( $org_id, $user_id, $roles, $patch, $row, $actor, $placer, $plan ): array {
					self::lock_first( $org_id, $plan );
					Services::members()->add( $org_id, $user_id, $roles, Actor::system() );
					$lang = Language::normalize( $row->lang );
					if ( '' !== $lang ) {
						Db::query( 'UPDATE %i SET lang = %s WHERE user_id = %d', Db::table( 'people' ), $lang, $user_id );
					}
					$reconciled = false;
					if ( ! $patch->is_empty() ) {
						$profiled   = Services::members()->update_profile( $org_id, $user_id, $patch, $placer );
						$reconciled = MemberOutcome::UPDATED === $profiled->outcome && null !== $patch->job_role_id && $patch->job_role_id > 0;
					}
					foreach ( $plan['extras'] as $extra ) {
						Services::placements()->add( $org_id, $user_id, $extra, $placer );
						$reconciled = false;
					}
					$this->write_values( $org_id, $user_id, $plan, $actor, false );
					if ( ( $roles & MemberRole::LEARNER->value ) !== 0 ) {
						if ( ! $reconciled ) {
							Services::programme()->reconcile_learner( $org_id, $user_id, $actor, false );
						}
						Services::notifier()->queue( NotificationKey::WELCOME, $user_id, $org_id, array(), $actor );
					}
					return $this->add_assignments( $org_id, $user_id, $plan, $actor, false );
				}
			);
		} catch ( \Throwable $e ) {
			if ( ! function_exists( 'wp_delete_user' ) ) {
				require_once ABSPATH . 'wp-admin/includes/user.php';
			}
			wp_delete_user( $user_id );
			$this->remember( $email, 0 );
			throw $e;
		}
		if ( Transaction::in_transaction() ) {
			Roles::sync( $user_id );
		}
		if ( ( $roles & MemberRole::LEARNER->value ) !== 0 && null !== $this->batch && $this->batch['org'] === $org_id && is_int( $this->batch['free'] ?? null ) ) {
			$this->batch['free'] = max( 0, $this->batch['free'] - 1 );
		}
		return self::with_assignments( $plan['view']->with( 'created', $user_id, $problems ), $done );
	}

	private function update( int $org_id, int $user_id, StaffRow $row, int $roles, MemberPatch $patch, Actor $actor, array $plan ): RegistrationResult {
		$names = self::names_of( $user_id, $row );
		$scope = $plan['scoped'] ? OrgScope::for_user( $actor->user_id ) : null;
		$shared = $plan['shared'] && array() !== $names;
		if ( $plan['shared'] ) {
			$names = array();
		}

		$done    = Transaction::run(
			function () use ( $org_id, $user_id, $roles, $patch, $actor, $plan, $scope ): array {
				self::lock_first( $org_id, $plan );
				Services::people()->lock( $user_id );
				$locked = Db::row( 'SELECT * FROM %i WHERE org_id = %d AND user_id = %d FOR UPDATE', Db::table( 'org_members' ), $org_id, $user_id );
				if ( null === $locked || null !== $locked['left_at'] ) {
					DomainError::raise( ErrorCode::NOT_A_MEMBER );
				}
				$member = Membership::from_row( $locked );
				if ( null !== $scope && ! $this->covers( $scope, $org_id, $member, $plan['multi'] ) ) {
					DomainError::raise( ErrorCode::FORBIDDEN, array( 'reason' => 'scope' ) );
				}
				if ( $plan['multi'] ) {
					$patch = new MemberPatch( $patch->job_role_id, null, $patch->status, $patch->active_until );
				}
				if ( self::guards_managers( $actor, $plan['scoped'], $user_id ) && $member->has( MemberRole::MANAGER ) ) {
					DomainError::raise( ErrorCode::FORBIDDEN );
				}
				$wanted  = self::roles_after( $member->roles, $roles, $actor, $plan['scoped'], $plan['keep'] );
				$set     = $wanted !== $member->roles && $actor->user_id !== $user_id;
				$first   = ( $wanted & MemberRole::LEARNER->value ) !== 0 && ! $member->has( MemberRole::LEARNER );
				$changed = false;
				if ( $first && ! $patch->is_empty() ) {
					$changed = Services::members()->update_profile( $org_id, $user_id, $patch, $actor )->changed();
				}
				if ( $set ) {
					$changed = Services::members()->set_roles( $org_id, $user_id, $wanted, $actor )->changed() || $changed;
				}
				if ( ! $first && ! $patch->is_empty() ) {
					$changed = Services::members()->update_profile( $org_id, $user_id, $patch, $actor )->changed() || $changed;
				}
				if ( $plan['multi'] ) {
					$changed = $this->add_named( $org_id, $user_id, $plan, $actor, true ) || $changed;
				}
				$changed = $this->write_values( $org_id, $user_id, $plan, $actor, true ) || $changed;
				return array( $changed, $wanted, $this->add_assignments( $org_id, $user_id, $plan, $actor, true ) );
			}
		);
		$changed = (bool) $done[0];
		$wanted  = (int) $done[1];
		if ( array() !== $names ) {
			wp_update_user( $names );
			$changed = true;
		}
		if ( $changed ) {
			Roles::sync( $user_id );
		}
		return self::with_assignments( $plan['view']->with( $changed ? 'updated' : 'unchanged', $user_id, array_merge( self::dropped( $roles, $wanted, $plan['scoped'], $plan['keep'] ), $shared ? array( 'shared_person' ) : array() ) ), $done[2] );
	}

	private function move( int $org_id, int $user_id, StaffRow $row, int $roles, MemberPatch $patch, Actor $actor, array $plan ): RegistrationResult {
		Authorize::site_admin( $actor );
		$done  = Transaction::run(
			function () use ( $org_id, $user_id, $roles, $patch, $actor, $plan ): array {
				self::lock_first( $org_id, $plan );
				Services::people()->sync( $user_id );
				Services::people()->lock( $user_id );
				$others = Db::col( 'SELECT org_id FROM %i WHERE user_id = %d AND left_at IS NULL AND org_id <> %d ORDER BY org_id FOR UPDATE', Db::table( 'org_members' ), $user_id, $org_id );
				$left = count( $others );
				foreach ( $others as $other ) {
					Services::members()->remove( (int) $other, $user_id, $actor, $left > 1 );
					--$left;
				}
				Services::members()->add( $org_id, $user_id, $roles, $actor );
				if ( ! $patch->is_empty() ) {
					Services::members()->update_profile( $org_id, $user_id, $patch, $actor );
				}
				foreach ( $plan['extras'] as $extra ) {
					Services::placements()->add( $org_id, $user_id, $extra, $actor );
				}
				$this->write_values( $org_id, $user_id, $plan, $actor, false );
				return $this->add_assignments( $org_id, $user_id, $plan, $actor, true );
			}
		);
		$names = self::names_of( $user_id, $row );
		if ( array() !== $names ) {
			wp_update_user( $names );
		}
		if ( ( $roles & MemberRole::LEARNER->value ) !== 0 ) {
			Services::programme()->reconcile_learner( $org_id, $user_id, $actor, false );
		}
		Roles::sync( $user_id );
		return self::with_assignments( $plan['view']->with( 'moved', $user_id, array() ), $done );
	}

	private function add_assignments( int $org_id, int $user_id, array $plan, Actor $actor, bool $existing ): array {
		$out  = array(
			'added'  => false,
			'failed' => false,
		);
		$want = self::wanted( $plan );
		if ( array() === $want ) {
			return $out;
		}
		$open = array();
		if ( $existing ) {
			Services::role_assignment_repo()->forget( $user_id );
			foreach ( Services::role_assignment_repo()->open_for_user( $user_id ) as $assignment ) {
				if ( $assignment->org_id === $org_id ) {
					$open[ $assignment->unit_id ] = $assignment;
				}
			}
		}
		$today = Clock::org_today( $org_id );
		foreach ( $want as $unit => $bits ) {
			$current  = $open[ $unit ] ?? null;
			$in_force = null !== $current && $current->in_force( $today );
			if ( $in_force && ( $current->roles | $bits ) === $current->roles ) {
				continue;
			}
			try {
				if ( $in_force ) {
					Services::role_assignments()->assign( $org_id, $user_id, (int) $unit, $current->roles | $bits, $actor, $current->starts_on, $current->ends_on );
				} else {
					Services::role_assignments()->assign( $org_id, $user_id, (int) $unit, $bits, $actor );
				}
				$out['added'] = true;
			} catch ( DomainError $e ) {
				unset( $e );
				$out['failed'] = true;
			}
		}
		return $out;
	}

	private static function with_assignments( RegistrationResult $result, array $done ): RegistrationResult {
		if ( ! $done['added'] && ! $done['failed'] ) {
			return $result;
		}
		return $result->with(
			$done['added'] && 'unchanged' === $result->outcome ? 'updated' : $result->outcome,
			$result->user_id,
			$done['failed'] ? array_values( array_unique( array_merge( $result->problems, array( 'assign' ) ) ) ) : $result->problems
		);
	}

	private static function roles_after( int $old, int $want, Actor $actor, bool $scoped = false, int $keep = 0 ): int {
		$want = ( $old & $keep ) | ( $want & ~$keep );
		if ( $actor->is_trusted() || $actor->is_site_admin() ) {
			return $want;
		}
		if ( $scoped ) {
			return ( $old & self::WIDE ) | ( $want & MemberRole::LEARNER->value );
		}
		if ( ( $old & MemberRole::MANAGER->value ) !== 0 ) {
			return $old;
		}
		return $want & ~MemberRole::MANAGER->value;
	}

	private static function dropped( int $want, int $granted, bool $scoped, int $keep = 0 ): array {
		$out = array();
		if ( ( $want & MemberRole::MANAGER->value ) !== 0 && ( $granted & MemberRole::MANAGER->value ) === 0 ) {
			$out[] = 'manager';
		}
		if ( $scoped && ( ( $want ^ $granted ) & ~$keep & ( MemberRole::INSTRUCTOR->value | MemberRole::REPORTER->value ) ) !== 0 ) {
			$out[] = 'scope';
		}
		return $out;
	}

	private static function names_of( int $user_id, StaffRow $row ): array {
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User ) {
			return array();
		}
		$update = array( 'ID' => $user_id );
		if ( '' !== $row->first_name && (string) $user->first_name !== $row->first_name ) {
			$update['first_name'] = $row->first_name;
		}
		if ( '' !== $row->last_name && (string) $user->last_name !== $row->last_name ) {
			$update['last_name'] = $row->last_name;
		}
		if ( count( $update ) < 2 ) {
			return array();
		}
		$update['display_name'] = trim( ( $update['first_name'] ?? (string) $user->first_name ) . ' ' . ( $update['last_name'] ?? (string) $user->last_name ) );
		return $update;
	}

	private static function guards_managers( Actor $actor, bool $scoped, int $user_id ): bool {
		return self::restricted( $actor ) && ! $scoped && $actor->user_id !== $user_id;
	}

	private static function restricted( Actor $actor ): bool {
		return ! $actor->is_trusted() && ! $actor->is_site_admin();
	}

	private static function unit_scoped( Actor $actor, int $org_id ): bool {
		return self::restricted( $actor ) && ! OrgScope::for_user( $actor->user_id )->can_manage( $org_id );
	}

	private function covers( OrgScope $scope, int $org_id, Membership $member, bool $multi = false ): bool {
		if ( $member->location_id <= 0 || ! $scope->can_manage_unit( $org_id, $member->location_id ) ) {
			return false;
		}
		foreach ( $multi ? $this->placed_units( $org_id, $member->user_id ) : array() as $unit ) {
			if ( ! $scope->can_manage_unit( $org_id, $unit ) ) {
				return false;
			}
		}
		return $scope->outranks( $org_id, $member->roles, $this->unit_roles_of( $org_id, $member->user_id ) );
	}

	private function named_extras( UnitResolver $resolver, StaffRow $row, ?callable $visible ): array {
		$units    = array();
		$problems = array();
		$take     = static function ( array $found, string $missing ) use ( &$units, &$problems ): void {
			if ( 'unit' === $found['problem'] ) {
				$problems[] = 'placement';
			} elseif ( '' !== $found['problem'] || $found['unit'] <= 0 ) {
				$problems[] = $missing;
			} elseif ( ! in_array( $found['unit'], $units, true ) ) {
				$units[] = (int) $found['unit'];
			}
		};
		$parent   = array_slice( array_values( $row->unit_path ), 0, -1 );
		foreach ( $row->siblings as $sibling ) {
			if ( '' === trim( (string) $sibling ) ) {
				continue;
			}
			$take( $resolver->resolve_path( array_merge( $parent, array( (string) $sibling ) ), $visible ), 'level_' . ( count( $parent ) + 1 ) );
		}
		foreach ( $row->also_at as $path ) {
			$path = array_values( array_filter( array_map( static fn( $s ): string => trim( (string) $s ), (array) $path ), static fn( string $s ): bool => '' !== $s ) );
			if ( array() !== $path ) {
				$take( $resolver->resolve_path( $path, $visible ), 'also_at' );
			}
		}
		foreach ( $row->extra_unit_ids as $id ) {
			$unit = $resolver->id( (int) $id );
			$take(
				array(
					'unit'    => $unit,
					'problem' => $unit <= 0 ? 'location' : ( $resolver->allows( $unit, Level::ALLOWS_MEMBERS ) ? '' : 'unit' ),
				),
				'location'
			);
		}
		return array(
			'units'    => $units,
			'problems' => array_values( array_unique( $problems ) ),
		);
	}

	private function q3_allows( int $org_id, Membership $member, Actor $actor, array $named ): bool {
		return ( $member->roles & self::WIDE ) === 0
			&& $member->user_id !== $actor->user_id
			&& array() !== array_filter( $named )
			&& ! ProtectedAccounts::is_protected( $member->user_id )
			&& array() !== $this->placed_units( $org_id, $member->user_id );
	}

	private function q3_add( int $org_id, array $plan, Actor $actor ): RegistrationResult {
		$user_id = (int) $plan['user_id'];
		try {
			$added = (bool) Transaction::run( fn(): bool => $this->add_named( $org_id, $user_id, $plan, $actor, false ) );
		} catch ( DomainError $e ) {
			if ( ErrorCode::FORBIDDEN === $e->error || ErrorCode::NOT_A_MEMBER === $e->error ) {
				return $plan['view']->with( 'invalid', 0, array( 'scope' ) );
			}
			throw $e;
		}
		return $plan['view']->with( $added ? 'updated' : 'unchanged', $user_id, array() );
	}

	private function add_named( int $org_id, int $user_id, array $plan, Actor $actor, bool $primary ): bool {
		$named = array_values( array_filter( array_merge( array( (int) $plan['unit'] ), $plan['extras'] ) ) );
		if ( array() === $named || $actor->user_id === $user_id ) {
			return false;
		}
		Services::placement_repo()->forget( $user_id );
		$held    = Services::placement_repo()->units_of( $org_id, $user_id );
		$changed = false;
		foreach ( $named as $unit ) {
			if ( ! in_array( $unit, $held, true ) ) {
				$held    = Services::placements()->add( $org_id, $user_id, $unit, $actor );
				$changed = true;
			}
		}
		if ( $primary && ( $held[0] ?? 0 ) !== $named[0] ) {
			Services::placements()->make_primary( $org_id, $user_id, $named[0], $actor );
			$changed = true;
		}
		return $changed;
	}

	private function placed_units( int $org_id, int $user_id ): array {
		if ( null !== $this->batch && $this->batch['org'] === $org_id && isset( $this->batch['placed'] ) && array_key_exists( $user_id, $this->batch['placed'] ) ) {
			return $this->batch['placed'][ $user_id ];
		}
		return Services::placement_repo()->units_of( $org_id, $user_id );
	}

	private function entries( UnitResolver $resolver, int $org_id, array $typed, ?OrgScope $scope, bool $above, ?callable $visible = null, bool $by_id = false ): array {
		$out  = array(
			'ok'   => true,
			'ids'  => array(),
			'view' => array(),
		);
		$lang = Switcher::current();
		foreach ( $typed as $text ) {
			$text = trim( (string) $text );
			if ( '' === $text ) {
				continue;
			}
			$unit   = $by_id ? ( ctype_digit( $text ) ? $resolver->id( (int) $text ) : 0 ) : $resolver->resolve_free( $text, $visible );
			$unit   = $unit > 0 && ( null === $visible || $visible( $unit ) ) ? $unit : 0;
			$usable = $unit > 0 && $resolver->allows( $unit, Level::ALLOWS_MANAGERS )
				&& ( null === $scope || $scope->can_manage_unit( $org_id, $unit ) )
				&& ( ! $above || null === $scope || ( $scope->roles_above( $org_id, $unit ) & MemberRole::MANAGER->value ) !== 0 );
			if ( ! $usable ) {
				$out['ok']     = false;
				$out['view'][] = array(
					'id'    => 0,
					'label' => $text,
				);
				continue;
			}
			if ( in_array( $unit, $out['ids'], true ) ) {
				continue;
			}
			$out['ids'][]  = $unit;
			$out['view'][] = array(
				'id'    => $unit,
				'label' => $resolver->label( $unit, $lang ),
			);
		}
		return $out;
	}

	private static function wanted( array $plan ): array {
		$want = array();
		foreach ( $plan['manages'] as $unit ) {
			$want[ $unit ] = ( $want[ $unit ] ?? 0 ) | MemberRole::MANAGER->value;
		}
		foreach ( $plan['teaches'] as $unit ) {
			$want[ $unit ] = ( $want[ $unit ] ?? 0 ) | MemberRole::INSTRUCTOR->value;
		}
		return $want;
	}

	private function adds_assignments( int $org_id, int $user_id, array $plan ): bool {
		$want = self::wanted( $plan );
		if ( array() === $want ) {
			return false;
		}
		$open  = $this->open_assignments( $org_id, $user_id );
		$today = Clock::org_today( $org_id );
		foreach ( $want as $unit => $bits ) {
			$have = isset( $open[ $unit ] ) && $open[ $unit ]->in_force( $today ) ? $open[ $unit ]->roles : 0;
			if ( ( $have | $bits ) !== $have ) {
				return true;
			}
		}
		return false;
	}

	private function open_assignments( int $org_id, int $user_id ): array {
		$list = null !== $this->batch && $this->batch['org'] === $org_id && null !== $this->batch['assignments'] && isset( $this->batch['assignments'][ $user_id ] )
			? $this->batch['assignments'][ $user_id ]
			: Services::role_assignment_repo()->open_for_user( $user_id );
		$out  = array();
		foreach ( $list as $assignment ) {
			if ( $assignment->org_id === $org_id ) {
				$out[ $assignment->unit_id ] = $assignment;
			}
		}
		return $out;
	}

	private function unit_roles_of( int $org_id, int $user_id ): array {
		if ( null === $this->batch || $this->batch['org'] !== $org_id || null === $this->batch['assignments'] || ! isset( $this->batch['assignments'][ $user_id ] ) ) {
			return OrgScope::for_user( $user_id )->unit_roles( $org_id );
		}
		$today = Clock::org_today( $org_id );
		$out   = array();
		foreach ( $this->batch['assignments'][ $user_id ] as $assignment ) {
			if ( $assignment->in_force( $today ) && $this->batch['resolver']->id( $assignment->unit_id ) > 0 ) {
				$out[ $assignment->unit_id ] = ( $out[ $assignment->unit_id ] ?? 0 ) | ( $assignment->roles & RoleAssignment::ROLES );
			}
		}
		ksort( $out );
		return $out;
	}

	private function take_seat( array $forecast, array &$seats ): RegistrationResult {
		$result = $forecast['result'];
		$member = $forecast['member'];
		if ( ! in_array( $result->outcome, array( 'created', 'updated', 'moved', 'added' ), true ) || ( $forecast['roles'] & MemberRole::LEARNER->value ) === 0 ) {
			return $result;
		}
		$current = null !== $member && $member->is_current() && $member->has( MemberRole::LEARNER );
		$unit    = $forecast['unit'] > 0 ? $forecast['unit'] : ( null !== $member ? $member->location_id : 0 );
		$from    = $current ? $this->pools_of( $member->location_id ) : array();
		$to      = $this->pools_of( $unit );
		if ( $forecast['multi'] ?? false ) {
			$from = array();
			foreach ( $current ? $forecast['held'] : array() as $held ) {
				$from = array_merge( $from, $this->pools_of( $held ) );
			}
			$units = array_merge( $forecast['held'], $forecast['named'] );
			if ( array() === $units && $unit > 0 ) {
				$units = array( $unit );
			}
			$to = array();
			foreach ( $units as $u ) {
				$to = array_merge( $to, $this->pools_of( $u ) );
			}
			$from = array_values( array_unique( $from ) );
			$to   = array_values( array_unique( $to ) );
		}
		$take = array_values( array_diff( $to, $from ) );
		if ( ! $current && null !== $seats['org'] && $seats['org'] <= 0 ) {
			return $result->with( 'invalid', 0, array( 'seats' ) );
		}
		foreach ( $take as $pool ) {
			if ( ( $seats['pools'][ $pool ] ?? 0 ) <= 0 ) {
				return $result->with( 'invalid', 0, array( 'unit_seats' ) );
			}
		}
		if ( ! $current && null !== $seats['org'] ) {
			--$seats['org'];
		}
		foreach ( $take as $pool ) {
			--$seats['pools'][ $pool ];
		}
		foreach ( ( $forecast['multi'] ?? false ) ? array() : array_diff( $from, $to ) as $pool ) {
			if ( isset( $seats['pools'][ $pool ] ) ) {
				++$seats['pools'][ $pool ];
			}
		}
		return $result;
	}

	private function pools_of( int $unit ): array {
		return $unit > 0 && null !== $this->batch ? $this->batch['resolver']->pools_of( $unit ) : array();
	}

	private function pool_free( int $org_id, array $limits ): array {
		if ( array() === $limits ) {
			return array();
		}
		global $wpdb;
		$ids   = array_map( 'intval', array_keys( $limits ) );
		$taken = array();
		$sql = true === Services::org_repo()->get( $org_id )?->settings->multi_unit
			? SqlPart::of( 'SELECT /* outside-tx */ p.ancestor_id AS pool, COUNT(DISTINCT t.user_id) AS n FROM ( ' )->add( Services::placement_repo()->unit_people_sql( $org_id, null, MemberRole::LEARNER->value ) )->add( ' ) t' )->add( SqlPart::of( ' JOIN %i p ON p.descendant_id = t.rl_unit WHERE p.ancestor_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') GROUP BY p.ancestor_id', array_merge( array( Db::table( 'org_unit_paths' ) ), $ids ) ) )
			: SqlPart::of( 'SELECT p.ancestor_id AS pool, COUNT(*) AS n FROM %i m JOIN %i p ON p.descendant_id = m.location_id WHERE m.org_id = %d AND m.left_at IS NULL AND ( m.roles & %d ) <> 0 AND p.ancestor_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') GROUP BY p.ancestor_id /* outside-tx */', array_merge( array( Db::table( 'org_members' ), Db::table( 'org_unit_paths' ), $org_id, MemberRole::LEARNER->value ), $ids ) );
		foreach ( Db::rows( $sql ) as $row ) {
			$taken[ (int) $row['pool'] ] = (int) $row['n'];
		}
		$out = array();
		foreach ( $limits as $id => $limit ) {
			$out[ (int) $id ] = max( 0, (int) $limit - ( $taken[ (int) $id ] ?? 0 ) );
		}
		return $out;
	}

	private function chain_free( int $org_id, int $unit_id ): array {
		if ( $unit_id <= 0 ) {
			return array();
		}
		$resolver = $this->resolver( $org_id );
		$limits   = $resolver->pools();
		$chain    = array();
		foreach ( $resolver->pools_of( $unit_id ) as $pool ) {
			$chain[ $pool ] = $limits[ $pool ];
		}
		return $this->pool_free( $org_id, $chain );
	}

	private function check_seats( int $org_id, int $unit_id = 0 ): void {
		if ( null !== $this->batch && $this->batch['org'] === $org_id ) {
			if ( false === ( array_key_exists( 'free', $this->batch ) ? $this->batch['free'] : false ) ) {
				$this->batch['free'] = $this->org_free( $org_id );
			}
			$free = $this->batch['free'];
		} else {
			$free = $this->org_free( $org_id );
		}
		if ( null !== $free && $free <= 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'seats' ) );
		}
		foreach ( $this->chain_free( $org_id, $unit_id ) as $pool => $left ) {
			if ( $left <= 0 ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason'  => 'unit_seats',
						'unit_id' => (int) $pool,
					)
				);
			}
		}
	}

	public function free_seats( int $org_id, int $unit_id = 0 ): ?int {
		$org   = $this->org_free( $org_id );
		$pools = $this->chain_free( $org_id, $unit_id );
		$pool  = array() === $pools ? null : min( $pools );
		if ( null === $org ) {
			return $pool;
		}
		return null === $pool ? $org : min( $org, $pool );
	}

	private function org_free( int $org_id ): ?int {
		$org = Services::org_repo()->get( $org_id );
		if ( null === $org || null === $org->seat_limit ) {
			return null;
		}
		$taken = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE org_id = %d AND left_at IS NULL AND ( roles & %d ) <> 0 /* outside-tx */', Db::table( 'org_members' ), $org_id, MemberRole::LEARNER->value );
		return max( 0, $org->seat_limit - $taken );
	}

	public function job_role( int $org_id, string $value ): ?int {
		$found = '' === trim( $value ) ? 0 : $this->jobs( $org_id )->find( $value );
		return $found > 0 ? $found : null;
	}

	private function jobs( int $org_id ): JobRoleIndex {
		if ( null !== $this->batch && $this->batch['org'] === $org_id ) {
			$this->batch['jobs'] ??= JobRoleIndex::for_org( $org_id );
			return $this->batch['jobs'];
		}
		return JobRoleIndex::for_org( $org_id );
	}

	public function unit( int $org_id, array $segments ): ?int {
		$found = $this->resolve_unit( $this->resolver( $org_id ), $segments );
		return '' === $found['problem'] && $found['unit'] > 0 ? $found['unit'] : null;
	}

	public function location( int $org_id, string $value ): ?int {
		return $this->unit( $org_id, array( $value ) );
	}

	private function visible_to( OrgScope $scope, int $org_id, UnitResolver $resolver ): callable {
		$above = array();
		foreach ( (array) $scope->unit_scope( $org_id, OrgScope::MANAGE_MASK ) as $unit ) {
			foreach ( $resolver->chain( (int) $unit ) as $id ) {
				$above[ $id ] = true;
			}
		}
		return static fn( int $unit ): bool => isset( $above[ $unit ] ) || $scope->can_manage_unit( $org_id, $unit );
	}

	private function resolve_unit( UnitResolver $resolver, array $segments, ?callable $visible = null, bool $by_id = false ): array {
		$segments = array_values( array_map( static fn( $s ): string => trim( (string) $s ), $segments ) );
		while ( array() !== $segments && '' === end( $segments ) ) {
			array_pop( $segments );
		}
		if ( array() === $segments ) {
			return array(
				'unit'    => 0,
				'problem' => '',
			);
		}
		if ( $by_id ) {
			$id = 1 === count( $segments ) && ctype_digit( $segments[0] ) ? $resolver->id( (int) $segments[0] ) : 0;
			if ( $id <= 0 ) {
				return array(
					'unit'    => 0,
					'problem' => 'location',
				);
			}
			return array(
				'unit'    => $resolver->allows( $id, Level::ALLOWS_MEMBERS ) ? $id : 0,
				'problem' => $resolver->allows( $id, Level::ALLOWS_MEMBERS ) ? '' : 'unit',
			);
		}
		$id = 1 === count( $segments ) && ctype_digit( $segments[0] ) ? $resolver->id( (int) $segments[0] ) : 0;
		if ( $id > 0 && ( null === $visible || $visible( $id ) ) ) {
			$top = $resolver->top( $segments[0] );
			if ( 0 !== $top && $id !== $top && ( $top < 0 || null === $visible || $visible( $top ) ) ) {
				return array(
					'unit'    => 0,
					'problem' => 'level_1',
				);
			}
			return array(
				'unit'    => $resolver->allows( $id, Level::ALLOWS_MEMBERS ) ? $id : 0,
				'problem' => $resolver->allows( $id, Level::ALLOWS_MEMBERS ) ? '' : 'unit',
			);
		}
		return $resolver->resolve_path( $segments, $visible );
	}

	private function resolver( int $org_id ): UnitResolver {
		if ( null !== $this->batch && $this->batch['org'] === $org_id ) {
			return $this->batch['resolver'];
		}
		return UnitResolver::for_org( $org_id );
	}

	private function account( string $email ): int {
		$key = mb_strtolower( trim( $email ), 'UTF-8' );
		if ( null !== $this->batch && isset( $this->batch['accounts'][ $key ] ) ) {
			return $this->batch['accounts'][ $key ];
		}
		$user = get_user_by( 'email', trim( $email ) );
		return $user instanceof \WP_User ? (int) $user->ID : 0;
	}

	private function remember( string $email, int $user_id ): void {
		if ( null === $this->batch ) {
			return;
		}
		$key = mb_strtolower( trim( $email ), 'UTF-8' );
		if ( isset( $this->batch['accounts'][ $key ] ) ) {
			$this->batch['accounts'][ $key ] = $user_id;
		}
		if ( $user_id > 0 ) {
			unset( $this->batch['members'][ $user_id ] );
		}
	}

	private function membership( int $org_id, int $user_id ): ?Membership {
		if ( null !== $this->batch && $this->batch['org'] === $org_id && array_key_exists( $user_id, $this->batch['members'] ) ) {
			return $this->batch['members'][ $user_id ];
		}
		return Services::member_repo()->get( $org_id, $user_id );
	}

	private function within( int $org_id, array $rows, bool $reads, bool $assignments, callable $work ): mixed {
		$previous    = $this->batch;
		$this->batch = $this->prime( $org_id, $rows, $reads, $assignments );
		try {
			return $work();
		} finally {
			$this->batch = $previous;
		}
	}

	private function prime( int $org_id, array $rows, bool $reads, bool $assignments ): array {
		$batch = array(
			'org'         => $org_id,
			'org_row'     => Services::org_repo()->get( $org_id ),
			'resolver'    => UnitResolver::for_org( $org_id ),
			'accounts'    => array(),
			'members'     => array(),
			'assignments' => null,
			'jobs'        => null,
			'free'        => false,
			'held'        => array(),
			'claimed'     => array(),
			'values'      => array(),
		);
		$batch['held'] = $this->prime_unique( $org_id, $rows );
		if ( ! $reads ) {
			return $batch;
		}
		global $wpdb;
		foreach ( $rows as $row ) {
			$key = mb_strtolower( trim( $row->email ), 'UTF-8' );
			if ( '' !== $key ) {
				$batch['accounts'][ $key ] = 0;
			}
		}
		foreach ( array_chunk( array_map( 'strval', array_keys( $batch['accounts'] ) ), self::CHUNK ) as $chunk ) {
			$found = Db::rows( 'SELECT ID, user_email FROM %i WHERE user_email IN (' . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ') ORDER BY ID /* outside-tx */', array_merge( array( $wpdb->users ), $chunk ) );
			foreach ( $found as $user ) {
				$key = mb_strtolower( trim( (string) $user['user_email'] ), 'UTF-8' );
				if ( 0 === ( $batch['accounts'][ $key ] ?? -1 ) ) {
					$batch['accounts'][ $key ] = (int) $user['ID'];
				}
			}
		}
		$ids = array_values( array_unique( array_filter( $batch['accounts'] ) ) );
		if ( array() === $ids ) {
			return $batch;
		}
		ProtectedAccounts::prime( $ids );
		foreach ( $ids as $id ) {
			$batch['members'][ $id ] = null;
		}
		if ( $assignments ) {
			$batch['assignments'] = array_fill_keys( $ids, array() );
		}
		foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
			$members = Db::rows( 'SELECT * FROM %i WHERE org_id = %d AND user_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') /* outside-tx */', array_merge( array( Db::table( 'org_members' ), $org_id ), $chunk ) );
			foreach ( $members as $member ) {
				$membership                               = Membership::from_row( $member );
				$batch['members'][ $membership->user_id ] = $membership;
			}
			if ( ! $assignments ) {
				continue;
			}
			$open = Db::rows( 'SELECT * FROM %i WHERE org_id = %d AND open_slot = 1 AND user_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY id /* outside-tx */', array_merge( array( Db::table( 'role_assignments' ), $org_id ), $chunk ) );
			foreach ( $open as $assignment ) {
				$item                                     = RoleAssignment::from_row( $assignment );
				$batch['assignments'][ $item->user_id ][] = $item;
			}
		}
		if ( true === Services::org_repo()->get( $org_id )?->settings->multi_unit ) {
			$batch['placed'] = array();
			foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
				foreach ( Services::placement_repo()->for_members( $org_id, $chunk, null ) as $user => $placed ) {
					$batch['placed'][ (int) $user ] = array_map( static fn( array $u ): int => (int) $u['unit'], $placed['units'] );
				}
			}
			foreach ( $ids as $id ) {
				$batch['placed'][ $id ] = $batch['placed'][ $id ] ?? array();
			}
		}
		if ( in_array( $this->existing_mode, array( self::MOVE, self::ADD, self::ADD_ALLOW ), true ) || true === Services::org_repo()->get( $org_id )?->settings->multi_org ) {
			foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
				Services::member_repo()->current_for_users( $chunk );
			}
		}
		$org = Services::org_repo()->get( $org_id );
		if ( null !== $org && FieldSet::for_settings( $org->settings )->has_fields() && FieldValues::ready() ) {
			$carries = false;
			foreach ( $rows as $row ) {
				$carries = $carries || array() !== self::field_keys( $row->cells );
			}
			if ( $carries ) {
				foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
					$batch['values'] = FieldValues::read( $org_id, $chunk ) + $batch['values'];
				}
			}
		}
		return $batch;
	}

	private static function level_cells( array $cells ): array {
		$out = array();
		foreach ( $cells as $key => $value ) {
			if ( 'path' === $key || 1 === preg_match( '/^[td][1-9][0-9]{0,5}$/', (string) $key ) ) {
				$out[ (string) $key ] = (string) $value;
			}
		}
		return array_filter( $out, static fn( string $v ): bool => '' !== trim( $v ) ) === array() ? array() : $out;
	}

	private static function present_levels( array $cells ): array {
		return array_values( array_filter( array_map( 'strval', array_keys( $cells ) ), static fn( string $k ): bool => 1 === preg_match( '/^[td][1-9][0-9]{0,5}$/', $k ) ) );
	}

	private static function field_keys( array $cells ): array {
		$out = array();
		foreach ( $cells as $key => $value ) {
			$key = (string) $key;
			if ( 'path' === $key || 1 === preg_match( '/^[td][1-9][0-9]{0,5}$/', $key ) || in_array( $key, FieldDef::CORES, true ) ) {
				continue;
			}
			$out[ $key ] = (string) $value;
		}
		return $out;
	}

	private function field_cells( Org $org, FieldSet $set, StaffRow $row ): array {
		$out = array(
			'values'   => array(),
			'unique'   => array(),
			'problems' => array(),
			'retired'  => array(),
		);
		if ( ! $set->has_fields() || array() === $row->cells ) {
			return $out;
		}
		foreach ( self::field_keys( $row->cells ) as $key => $raw ) {
			$def = 1 === preg_match( '/^x([1-9][0-9]{0,4})$/', $key, $m ) ? $set->field( (int) $m[1] ) : $set->by_key( $key );
			$raw = trim( $raw );
			if ( null === $def || FieldDef::FIELD !== $def->entry || ! $def->asked() || '' === $raw || isset( $out['values'][ $def->id ] ) ) {
				continue;
			}
			$value = $this->field_value( $org, $def, $raw, $row->lang );
			if ( null === $value ) {
				$out['problems'][] = 'x' . $def->id . '.kind';
				continue;
			}
			$out['values'][ $def->id ] = $value;
			if ( self::KIND_SELECT === $def->kind && self::retired_option( $def, (int) $value ) ) {
				$out['retired'][ $def->id ] = $value;
			}
			if ( $def->unique ) {
				$out['unique'][ $def->id ] = FieldValues::vkey( $def, $value );
			}
		}
		return $out;
	}

	private function missing( Org $org, FieldSet $set, StaffRow $row, UnitResolver $resolver, int $unit, string $problem ): array {
		$out = array();
		foreach ( array(
			'first_name' => $row->first_name,
			'last_name'  => $row->last_name,
			'job_role'   => $row->job_role,
		) as $core => $value ) {
			if ( '' === trim( $value ) && $set->core_required( $core ) ) {
				$out[] = array( $core, 'value' );
			}
		}
		if ( $set->has_fields() ) {
			$given = array();
			foreach ( self::field_keys( $row->cells ) as $key => $raw ) {
				$def = 1 === preg_match( '/^x([1-9][0-9]{0,4})$/', $key, $m ) ? $set->field( (int) $m[1] ) : $set->by_key( $key );
				if ( null !== $def && FieldDef::FIELD === $def->entry && '' !== trim( $raw ) ) {
					$given[ $def->id ] = true;
				}
			}
			foreach ( $set->fields() as $def ) {
				if ( $def->required() && ! isset( $given[ $def->id ] ) ) {
					$out[] = array( 'x' . $def->id, 'value' );
				}
			}
		}
		if ( '' !== $problem ) {
			return $out;
		}
		foreach ( $this->branch_rule( $org, $set, $resolver, $unit ) as $code ) {
			$out[] = array( $code, 'unit' );
		}
		if ( 0 === $unit && $set->place_required() ) {
			$out[] = array( 'place', 'unit' );
		}
		return $out;
	}

	public function branch_rule( Org $org, FieldSet $set, UnitResolver $resolver, int $unit ): array {
		$out = array();
		if ( array() === array_filter( $set->levels(), static fn( FieldDef $d ): bool => $d->required() ) ) {
			return $out;
		}
		$shown = FieldSet::visible_types( $org, FieldSet::hidden_root( $org->id ) );
		$on    = $unit > 0 ? $resolver->levels_on( $unit ) : array();
		$below = $resolver->levels_below( $unit > 0 ? $unit : $resolver->start() );
		$takes = $unit > 0 && $resolver->allows( $unit, Level::ALLOWS_MEMBERS );
		foreach ( $set->levels() as $def ) {
			if ( ! $def->required() || ( null !== $shown && ! isset( $shown[ $def->type_id ] ) ) || isset( $on[ $def->type_id ] ) || ! isset( $below[ $def->type_id ] ) ) {
				continue;
			}
			if ( ! $def->above || ( $unit > 0 ? ! $takes : $set->place_required() ) ) {
				$out[] = 'level.t' . $def->type_id;
			}
		}
		return $out;
	}

	private function holders( int $org_id, array $unique, string $email ): array {
		$out   = array();
		$email = mb_strtolower( trim( $email ), 'UTF-8' );
		foreach ( $unique as $field_id => $vkey ) {
			if ( null !== $this->batch && $this->batch['org'] === $org_id ) {
				$claim = $this->batch['claimed'][ $field_id ][ $vkey ] ?? null;
				if ( null !== $claim && $claim !== $email ) {
					$out[ $field_id ] = -1;
					continue;
				}
				$holder = (int) ( $this->batch['held'][ $field_id ][ $vkey ] ?? 0 );
			} else {
				$holder = (int) ( FieldValues::probe_unique( $org_id, (int) $field_id, array( $vkey ) )[ $vkey ] ?? 0 );
			}
			if ( $holder > 0 ) {
				$out[ $field_id ] = $holder;
			}
		}
		return $out;
	}

	private function claim( array $unique, string $email ): void {
		if ( null === $this->batch ) {
			return;
		}
		foreach ( $unique as $field_id => $vkey ) {
			$this->batch['claimed'][ $field_id ][ $vkey ] ??= mb_strtolower( trim( $email ), 'UTF-8' );
		}
	}

	private function prime_unique( int $org_id, array $rows ): array {
		$org = Services::org_repo()->get( $org_id );
		$set = null === $org ? null : FieldSet::for_settings( $org->settings );
		if ( null === $set || ! $set->has_unique() || ! FieldValues::ready() ) {
			return array();
		}
		$keys = array();
		foreach ( $rows as $row ) {
			foreach ( $this->field_cells( $org, $set, $row )['unique'] as $field_id => $vkey ) {
				$keys[ $field_id ][] = $vkey;
			}
		}
		$out = array();
		foreach ( $keys as $field_id => $list ) {
			$out[ $field_id ] = FieldValues::probe_unique( $org_id, (int) $field_id, $list );
		}
		return $out;
	}

	private function who( int $org_id, string $email ): array {
		$user = $this->account( $email );
		return array(
			'user'   => $user,
			'member' => $user > 0 ? $this->membership( $org_id, $user ) : null,
		);
	}

	private static function lock_first( int $org_id, array $plan ): void {
		if ( empty( $plan['lock'] ) ) {
			return;
		}
		Lock::exclusive( Lock::regf( $org_id ) );
		MemberService::note_unique_fields();
	}

	private function write_values( int $org_id, int $user_id, array $plan, Actor $actor, bool $compare ): bool {
		$values = (array) ( $plan['values'] ?? array() );
		$org    = array() === $values ? null : ( ( $plan['org'] ?? null ) instanceof Org && $plan['org']->id === $org_id ? $plan['org'] : Services::org_repo()->get( $org_id ) );
		if ( null === $org ) {
			return false;
		}
		foreach ( (array) ( $plan['unique'] ?? array() ) as $field_id => $vkey ) {
			if ( array() !== FieldValues::probe_unique( $org_id, (int) $field_id, array( (string) $vkey ), $user_id ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'x' . (int) $field_id . '.unique' ) );
			}
		}
		if ( $compare ) {
			$stored = FieldValues::read( $org_id, array( $user_id ) )[ $user_id ] ?? array();
			foreach ( $values as $field_id => $value ) {
				if ( ( $stored[ $field_id ] ?? null ) === FieldValues::clean( (string) $value ) ) {
					unset( $values[ $field_id ] );
				}
			}
		}
		if ( array() === $values ) {
			return false;
		}
		FieldValues::write( $org, $user_id, $values, $actor->user_id, true );
		return true;
	}

	private function values_change( int $org_id, array $plan ): bool {
		$values = (array) ( $plan['values'] ?? array() );
		if ( array() === $values || $plan['user_id'] <= 0 ) {
			return false;
		}
		$user   = (int) $plan['user_id'];
		$stored = null !== $this->batch && $this->batch['org'] === $org_id && array_key_exists( $user, $this->batch['values'] )
			? $this->batch['values'][ $user ]
			: ( FieldValues::read( $org_id, array( $user ) )[ $user ] ?? array() );
		foreach ( $values as $field_id => $value ) {
			if ( ( $stored[ $field_id ] ?? null ) !== FieldValues::clean( (string) $value ) ) {
				return true;
			}
		}
		return false;
	}

	private function field_value( Org $org, FieldDef $def, string $raw, string $lang ): ?string {
		switch ( $def->kind ) {
			case 'number':
			case 'date':
			case 'text':
				$value = FieldParsers::canonical( $def, $raw, $lang );
				return is_string( $value ) ? $value : null;
			case self::KIND_SELECT:
				$found = $this->options( $org, $def )[ Fold::fold( $raw ) ] ?? 0;
				return $found > 0 ? (string) $found : null;
			case 'yesno':
				$key = Fold::fold( $raw );
				if ( in_array( $key, array( 'yes', 'y', 'true', '1', 'x', 'ναι', 'ν', Fold::fold( __( 'Yes', 'rooster-lms' ) ) ), true ) ) {
					return '1';
				}
				return in_array( $key, array( 'no', 'n', 'false', '0', 'οχι', 'ο', Fold::fold( __( 'No', 'rooster-lms' ) ) ), true ) ? '0' : null;
			default:
				return null;
		}
	}

	private static function retired_option( FieldDef $def, int $id ): bool {
		foreach ( $def->opts as $opt ) {
			if ( (int) $opt['id'] === $id ) {
				return ! empty( $opt['retired'] );
			}
		}
		return false;
	}

	private function options( Org $org, FieldDef $def ): array {
		$this->option_index ??= new \WeakMap();
		$memo                 = $this->option_index[ $org->settings ] ?? array();
		if ( isset( $memo[ $def->id ] ) ) {
			return $memo[ $def->id ];
		}
		$labels = array();
		foreach ( $def->opts as $opt ) {
			if ( empty( $opt['retired'] ) ) {
				$labels[ (int) $opt['id'] ] = array( (string) $opt['label'] );
			}
		}
		if ( array() !== $labels ) {
			foreach ( Names::other_languages() as $lang ) {
				foreach ( FieldSet::of( $org, $lang )->field( $def->id )?->opts ?? array() as $opt ) {
					if ( isset( $labels[ (int) $opt['id'] ] ) && isset( $opt['shown'] ) ) {
						$labels[ (int) $opt['id'] ][] = (string) $opt['shown'];
					}
				}
			}
		}
		$out  = array();
		$tier = array();
		$add  = static function ( string $key, int $id, int $level ) use ( &$out, &$tier ): void {
			if ( '' === $key ) {
				return;
			}
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ]  = $id;
				$tier[ $key ] = $level;
			} elseif ( $tier[ $key ] === $level && $out[ $key ] !== $id ) {
				$out[ $key ] = -1;
			}
		};
		foreach ( $def->opts as $opt ) {
			if ( isset( $labels[ (int) $opt['id'] ] ) ) {
				$add( (string) (int) $opt['id'], (int) $opt['id'], 0 );
				$add( Fold::fold( (string) $opt['key'] ), (int) $opt['id'], 1 );
			}
		}
		foreach ( $labels as $id => $texts ) {
			foreach ( $texts as $text ) {
				$add( Fold::fold( $text ), $id, 2 );
			}
		}
		foreach ( $labels as $id => $texts ) {
			foreach ( $texts as $text ) {
				$add( Fold::fold( Slug::transliterate( $text ) ), $id, 3 );
			}
		}
		foreach ( $def->opts as $opt ) {
			if ( ! empty( $opt['retired'] ) ) {
				$id = (int) $opt['id'];
				$add( (string) $id, $id, 4 );
				$add( Fold::fold( (string) $opt['key'] ), $id, 4 );
				$add( Fold::fold( (string) $opt['label'] ), $id, 4 );
			}
		}
		$memo[ $def->id ]                     = $out;
		$this->option_index[ $org->settings ] = $memo;
		return $out;
	}
}
