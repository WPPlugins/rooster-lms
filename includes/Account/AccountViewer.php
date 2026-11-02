<?php

namespace RoosterLMS\Account;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class AccountViewer {

	private static array $memo = array();

	private static ?AccountMode $requested = null;

	private array $badges = array();

	private function __construct(
		public readonly \WP_User $user,
		public readonly OrgScope $scope,
		public readonly int $enrolments,
		public readonly bool $has_attempts,
		public readonly array $staff_courses,
		public readonly bool $member
	) {}

	public static function current(): ?self {
		return self::for_user( get_current_user_id() );
	}

	public static function for_user( int $user_id ): ?self {
		if ( $user_id <= 0 ) {
			return null;
		}
		if ( isset( self::$memo[ $user_id ] ) ) {
			return self::$memo[ $user_id ];
		}
		$current = wp_get_current_user();
		$user    = $current instanceof \WP_User && (int) $current->ID === $user_id ? $current : Users::get( $user_id );
		if ( null === $user ) {
			return null;
		}
		$scope = OrgScope::for_user( $user_id );
		$row = Db::row(

				'SELECT ( SELECT COUNT(*) FROM %i e WHERE e.user_id = %d AND e.status = %d ) AS enrolments,
					EXISTS ( SELECT 1 FROM %i a WHERE a.user_id = %d ) AS attempts,
					( SELECT GROUP_CONCAT( s.course_id, \':\', s.role ORDER BY s.course_id ) FROM %i s WHERE s.user_id = %d ) AS staff_courses,
					@@SESSION.group_concat_max_len AS gcl',
				Db::table( 'enrolments' ),
				$user_id,
				EnrolmentStatus::ACTIVE->value,
				Db::table( 'attempts' ),
				$user_id,
				Db::table( 'course_staff' ),
				$user_id

		) ?? array();
		$joined  = (string) ( $row['staff_courses'] ?? '' );
		$courses = array();
		$roles   = array();
		if ( strlen( $joined ) >= max( 1, (int) ( $row['gcl'] ?? 0 ) ) ) {
			$courses = Services::course_staff()->course_ids_of( $user_id );
		} else {
			foreach ( explode( ',', $joined ) as $pair ) {
				$parts  = explode( ':', $pair );
				$course = (int) $parts[0];
				if ( $course > 0 ) {
					$courses[]        = $course;
					$roles[ $course ] = (int) ( $parts[1] ?? 0 );
				}
			}
			Services::course_staff()->prime( $user_id, $courses, $roles );
		}
		self::$memo[ $user_id ] = new self(
			$user,
			$scope,
			(int) ( $row['enrolments'] ?? 0 ),
			! empty( $row['attempts'] ),
			$courses,
			array() !== $scope->org_ids( MemberRole::mask( ...MemberRole::cases() ) )
		);
		return self::$memo[ $user_id ];
	}

	public static function reset(): void {
		self::$memo      = array();
		self::$requested = null;
	}

	public static function request_mode( ?AccountMode $mode ): void {
		self::$requested = $mode;
	}

	public function id(): int {
		return (int) $this->user->ID;
	}

	public function can( string $cap, ...$args ): bool {
		return user_can( $this->user, $cap, ...$args ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- a Rooster or core capability given by the caller.
	}

	public function is_site_wide(): bool {
		return $this->scope->is_site_wide() || $this->scope->can_view_all_reports();
	}

	public function staff_org_ids(): array {
		return $this->scope->org_ids( MemberRole::MANAGER->value | MemberRole::INSTRUCTOR->value | MemberRole::REPORTER->value );
	}

	public function report_org_ids(): array {
		return array_values( array_filter( $this->staff_org_ids(), fn( int $org_id ): bool => null === $this->scope->unit_scope( $org_id, OrgScope::REPORT_MASK ) ) );
	}

	public function managed_org_ids(): array {
		return $this->scope->org_ids( MemberRole::MANAGER->value );
	}

	public function is_staff(): bool {
		return $this->is_site_wide() || array() !== $this->staff_org_ids() || array() !== $this->staff_courses;
	}

	public function sees_learners(): bool {
		return $this->is_site_wide() || array() !== $this->report_org_ids() || array() !== $this->staff_courses;
	}

	public function announces(): bool {
		return $this->scope->is_site_wide() || array() !== $this->managed_org_ids() || array() !== $this->staff_courses;
	}

	public function grades(): bool {
		if ( ! $this->is_staff() && ! $this->can( 'edit_rooster_courses' ) ) {
			return false;
		}
		return ! Services::grade_access()->scope_for( $this->id() )->is_empty();
	}

	public function mode(): AccountMode {
		if ( ! $this->is_staff() ) {
			return AccountMode::LEARNER;
		}
		if ( null !== self::$requested ) {
			return self::$requested;
		}
		$remembered = AccountMode::remembered();
		if ( null !== $remembered ) {
			return $remembered;
		}
		return $this->enrolments > 0 ? AccountMode::LEARNER : AccountMode::STAFF;
	}

	public function badge( string $slug, callable $compute ): ?int {
		if ( ! array_key_exists( $slug, $this->badges ) ) {
			$value                 = $compute();
			$this->badges[ $slug ] = is_int( $value ) ? $value : null;
		}
		return $this->badges[ $slug ];
	}

	public function name(): string {
		$name = trim( (string) $this->user->display_name );
		return '' !== $name ? $name : (string) $this->user->user_login;
	}

	public function first_name(): string {
		$first = trim( (string) $this->user->first_name );
		return '' !== $first ? $first : $this->name();
	}
}
