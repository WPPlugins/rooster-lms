<?php

namespace RoosterLMS\OnlineTests;

use RoosterLMS\Assessment\AttemptStart;
use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Content\CompletionRule;
use RoosterLMS\Content\CourseSettings;
use RoosterLMS\Content\CourseVisibility;
use RoosterLMS\Content\EnrolPolicy;
use RoosterLMS\Content\Item;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Core\Settings;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Enrolment\GrantSource;

defined( 'ABSPATH' ) || exit;

final class OnlineTests {

	public const SETTING = 'online_tests_course';

	private ?int $course = null;

	public function course_id(): int {
		if ( null === $this->course ) {
			$id           = (int) Settings::get( self::SETTING );
			$course       = $id > 0 ? Services::course_repo()->get( $id ) : null;
			$this->course = null !== $course && $course->is_active() ? $id : 0;
		}
		return $this->course;
	}

	public function is_course( int $course_id ): bool {
		return $course_id > 0 && $course_id === $this->course_id();
	}

	public function item_for_unit( int $unit_id ): ?Item {
		$course = $this->course_id();
		if ( $course <= 0 || $unit_id <= 0 ) {
			return null;
		}
		foreach ( Services::curriculum_repo()->placements_for_units( array( $unit_id ) )[ $unit_id ] ?? array() as $item ) {
			if ( $item->course_id === $course ) {
				return $item;
			}
		}
		return null;
	}

	public function is_online( int $unit_id ): bool {
		return null !== $this->item_for_unit( $unit_id );
	}

	public function can_manage( int $unit_id, int $user_id ): bool {
		$unit = $unit_id > 0 ? ( Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null ) : null;
		return null !== $unit && UnitType::QUIZ === $unit->type && $user_id > 0 && (int) $unit->home_post_id > 0
			&& Users::can( $user_id, 'edit_post', (int) $unit->home_post_id );
	}

	public function set( int $unit_id, bool $on, Actor $actor ): ?Item {
		$unit = $unit_id > 0 ? ( Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null ) : null;
		if ( null === $unit || UnitType::QUIZ !== $unit->type ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( ! $actor->is_trusted() && ! $this->can_manage( $unit_id, $actor->user_id ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		if ( QuizMode::BANK->value === $unit->quiz_mode ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'bank' ) );
		}
		$system = Actor::system();
		if ( ! $on ) {
			$item = $this->item_for_unit( $unit_id );
			if ( null !== $item ) {
				Services::curriculum()->remove_item( $item->id, $system );
				$this->forget();
			}
			return null;
		}
		$course = $this->ensure_course();
		$map  = Services::curriculum()->add_units( $course, array( $unit_id ), null, $system );
		$item = (int) ( $map[ $unit_id ] ?? 0 );
		Services::curriculum()->set_item_flags( $item, false, null, $system );
		$this->forget();
		return Services::curriculum_repo()->items( array( $item ) )[ $item ] ?? null;
	}

	public function start( int $user_id, int $unit_id, string $lang = '' ): AttemptStart {
		if ( $user_id <= 0 ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$item = $this->item_for_unit( $unit_id );
		if ( null === $item ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$this->join( $user_id );
		return Services::attempts()->start( $user_id, $item->id, $lang, Actor::learner( $user_id ) );
	}

	public function join( int $user_id ): bool {
		$course = $this->course_id();
		if ( $course <= 0 || $user_id <= 0 || $this->enrolled( $user_id ) ) {
			return false;
		}
		Services::grants()->grant( 0, $user_id, $course, GrantSource::SELF, Actor::learner( $user_id ) );
		Services::enrolment_repo()->forget( $user_id );
		return true;
	}

	public function enrolled( int $user_id ): bool {
		$course = $this->course_id();
		if ( $course <= 0 || $user_id <= 0 ) {
			return false;
		}
		$e = Services::enrolment_repo()->for_user( $user_id, array( $course ) )[ $course ] ?? null;
		return null !== $e && $e->is_active();
	}

	private function ensure_course(): int {
		$id = $this->course_id();
		if ( $id > 0 ) {
			return $id;
		}
		$post_id = wp_insert_post(
			array(
				'post_type'    => PostTypes::COURSE,
				'post_status'  => 'publish',
				'post_title'   => __( 'Online tests', 'rooster-lms' ),
				'post_content' => '',
				'post_author'  => 0,
			),
			true
		);
		if ( is_wp_error( $post_id ) || (int) $post_id <= 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'online_tests_course' ) );
		}
		$post_id = (int) $post_id;
		$course  = Services::courses()->ensure_course_for_post( $post_id );
		Services::courses()->sync_post_state( $post_id );
		if ( $course <= 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'online_tests_course' ) );
		}
		Services::courses()->update_settings( $course, new CourseSettings( CourseVisibility::LINK_ONLY, EnrolPolicy::OPEN, CompletionRule::ALL_REQUIRED, 100, false, -1 ), Actor::system() );
		Settings::update( array( self::SETTING => $course ) );
		$this->course = null;
		Services::course_repo()->forget( array( $course ) );
		return $course;
	}

	public function forget(): void {
		$this->course = null;
		Services::curriculum_repo()->forget();
	}
}
