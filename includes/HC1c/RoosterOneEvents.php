<?php

namespace RoosterLMS\HC1c;

use RoosterLMS\Domain\Services;
use RoosterLMS\Messages\Events;

defined( 'ABSPATH' ) || exit;

final class RoosterOneEvents {

	private static bool $registered = false;

	public static function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'rooster_lms_unit_changed', array( self::class, 'unit_changed' ), 50, 4 );
		add_action( 'rooster_lms_role_assignment_changed', array( self::class, 'role_changed' ), 50, 6 );
		add_action( 'rooster_lms_offering_opened', array( self::class, 'offering_opened' ), 50, 5 );
		add_action( 'rooster_lms_offering_closed', array( self::class, 'offering_closed' ), 50, 5 );
		add_action( 'rooster_lms_cohort_membership_changed', array( self::class, 'cohort_changed' ), 50, 3 );
		add_action( 'rooster_lms_member_changed', array( self::class, 'member_changed' ), 50, 4 );
	}

	public static function member_changed( $org_id, $user_id = 0, $outcome = '', $actor_id = 0 ): void {
		if ( ! in_array( (string) $outcome, array( 'added', 'rejoined' ), true ) || (int) $user_id <= 0 ) {
			return;
		}
		Events::fire(
			'member_joined',
			array(
				'user_id'  => (int) $user_id,
				'org_id'   => (int) $org_id,
				'outcome'  => (string) $outcome,
				'actor_id' => (int) $actor_id,
			)
		);
	}

	public static function unit_changed( $org_id, $unit_id = 0, $what = '', $actor_id = 0 ): void {
		Events::fire(
			'unit_changed',
			array(
				'org_id'      => (int) $org_id,
				'org_unit_id' => (int) $unit_id,
				'change'      => sanitize_key( (string) $what ),
				'actor_id'    => (int) $actor_id,
			)
		);
	}

	public static function role_changed( $org_id, $user_id = 0, $unit_id = 0, $roles = 0, $what = '', $actor_id = 0 ): void {
		if ( 'assigned' !== $what ) {
			return;
		}
		Events::fire(
			'role_assigned',
			array(
				'user_id'     => (int) $user_id,
				'org_id'      => (int) $org_id,
				'org_unit_id' => (int) $unit_id,
				'roles'       => (int) $roles,
				'actor_id'    => (int) $actor_id,
			)
		);
	}

	public static function offering_opened( $offering_id, $org_id = 0, $course_id = 0, $cohort_id = 0, $period_id = 0 ): void {
		self::offering( 'offering_opened', (int) $offering_id, (int) $org_id, (int) $course_id, (int) $cohort_id, (int) $period_id );
	}

	public static function offering_closed( $offering_id, $org_id = 0, $course_id = 0, $cohort_id = 0, $period_id = 0 ): void {
		self::offering( 'offering_closed', (int) $offering_id, (int) $org_id, (int) $course_id, (int) $cohort_id, (int) $period_id );
	}

	public static function cohort_changed( $cohort_id, $user_ids = array(), $joined = true ): void {
		if ( true !== (bool) $joined ) {
			return;
		}
		$cohort = Services::cohort_repo()->get( (int) $cohort_id );
		if ( null === $cohort ) {
			return;
		}
		foreach ( (array) $user_ids as $user_id ) {
			if ( (int) $user_id <= 0 ) {
				continue;
			}
			Events::fire(
				'cohort_joined',
				array(
					'user_id'     => (int) $user_id,
					'org_id'      => $cohort->org_id,
					'org_unit_id' => $cohort->unit_id,
					'course_id'   => $cohort->course_id,
					'cohort_id'   => $cohort->id,
					'kind'        => $cohort->kind()->slug(),
				)
			);
		}
	}

	private static function offering( string $type, int $offering_id, int $org_id, int $course_id, int $cohort_id, int $period_id ): void {
		Events::fire(
			$type,
			array(
				'org_id'      => $org_id,
				'course_id'   => $course_id,
				'offering_id' => $offering_id,
				'cohort_id'   => $cohort_id,
				'period_id'   => $period_id,
			)
		);
	}
}
