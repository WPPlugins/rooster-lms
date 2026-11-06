<?php

namespace RoosterLMS\Admin\CourseLearners;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Progress\CompletedBy;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class LearnerActions {

	public const ITEM_DONE   = 'rooster_lms_course_learners_item_done';
	public const ITEM_UNDO   = 'rooster_lms_course_learners_item_undo';
	public const COURSE_DONE = 'rooster_lms_course_learners_course_done';
	public const RESTART     = 'rooster_lms_course_learners_restart';

	public const ACTIONS = array(
		self::ITEM_DONE   => 'item_done',
		self::ITEM_UNDO   => 'item_undo',
		self::COURSE_DONE => 'course_done',
		self::RESTART     => 'restart',
	);

	public static function register(): void {
		foreach ( self::ACTIONS as $action => $method ) {
			add_action( 'admin_post_' . $action, array( self::class, $method ) );
		}
	}

	public static function may_act( int $course_id ): bool {
		$user = get_current_user_id();
		return CourseLearnersPage::can_manage( $user ) && CourseLearnersPage::can_view( $course_id, $user );
	}

	public static function item_items( int $course_id, int $user_id, int $item_id, ProgressStatus $status, bool $last_required, bool $course_done ): array {
		$args = array(
			'course'  => $course_id,
			'learner' => $user_id,
		);
		if ( ProgressStatus::COMPLETED !== $status ) {
			return array(
				RowActions::action(
					__( 'Mark as completed', 'rooster-lms' ),
					self::ITEM_DONE,
					$item_id,
					$args,
					$last_required && ! $course_done ? __( 'This is the last required lesson left: the course completes too, with its certificate and messages, as when the learner finishes it. Mark it as completed?', 'rooster-lms' ) : ''
				),
			);
		}
		return array(
			RowActions::action(
				__( 'Mark as not completed', 'rooster-lms' ),
				self::ITEM_UNDO,
				$item_id,
				$args,
				$course_done ? __( 'The lesson goes back to in progress. The course stays completed, with its certificate: to take it again, restart the course. Mark the lesson as not completed?', 'rooster-lms' ) : ''
			),
		);
	}

	public static function learner_items( int $course_id, int $user_id, string $name, ProgressStatus $status, int $left ): array {
		$args  = array( 'course' => $course_id );
		$items = array();
		if ( ProgressStatus::COMPLETED !== $status && $left > 0 ) {
			$items[] = RowActions::action(
				__( 'Mark the course completed', 'rooster-lms' ),
				self::COURSE_DONE,
				$user_id,
				$args,
				/* translators: 1: number of lessons, 2: learner name. */
				sprintf( _n( 'Mark the %1$s required lesson left as completed for %2$s? The course completes, with its certificate and messages, as when the learner finishes it.', 'Mark the %1$s required lessons left as completed for %2$s? The course completes, with its certificate and messages, as when the learner finishes it.', $left, 'rooster-lms' ), number_format_i18n( $left ), $name )
			);
		}
		if ( ProgressStatus::NOT_STARTED !== $status ) {
			$items[] = RowActions::action(
				__( 'Restart the course', 'rooster-lms' ),
				self::RESTART,
				$user_id,
				$args,
				__( 'Start a new cycle of this course for the learner? Their progress starts again from zero; the earlier round stays as history.', 'rooster-lms' ),
				true
			);
		}
		return $items;
	}

	public static function complete_course( int $course_id, int $user_id, Actor $actor ): array {
		$enrolment = Services::enrolment_repo()->for_user( $user_id, array( $course_id ) )[ $course_id ] ?? null;
		if ( null === $enrolment ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$hidden    = array_merge( Services::programme_gate()->hidden_items( $user_id, $course_id ), Services::grant_scope()->hidden_items( $user_id, $course_id ) );
		$done      = 0;
		$failed    = 0;
		$completed = false;
		foreach ( LearnerProgress::items( $course_id, $user_id, $enrolment->cycle ) as $item ) {
			if ( ! $item['required'] || ProgressStatus::COMPLETED === $item['status'] || in_array( $item['item'], $hidden, true ) ) {
				continue;
			}
			try {
				$result    = Services::progress()->complete_item( $user_id, (int) $item['item'], $actor, CompletedBy::ADMIN );
				$done     += $result->changed ? 1 : 0;
				$completed = $completed || $result->course_completed_now;
			} catch ( DomainError | DbError $e ) {
				unset( $e );
				++$failed;
			}
		}
		return array( $done, $failed, $completed );
	}

	public static function back_url( int $course_id, int $user_id ): string {
		return CourseLearnersPage::url(
			$course_id,
			array(
				'tab'     => 'learners',
				'learner' => $user_id,
			)
		);
	}

	private static function item_request( string $action ): array {
		$item    = AdminPost::verify( $action, AdminModule::ORGS_CAP );
		$course  = self::course_request();
		$learner = Request::posted_int( 'learner' );
		$row     = Services::curriculum_repo()->items( array( $item ) )[ $item ] ?? null;
		if ( null === $row || $row->course_id !== $course || $learner <= 0 ) {
			AdminPost::redirect( null === $row || $learner <= 0 ? CourseLearnersPage::url( $course ) : self::back_url( $course, $learner ), ErrorCode::NOT_FOUND->value );
		}
		return array( $item, $course, $learner );
	}

	private static function course_request(): int {
		$course = Request::posted_int( 'course' );
		if ( $course <= 0 || null === Services::course_repo()->get( $course ) ) {
			wp_die( esc_html__( 'That course does not exist.', 'rooster-lms' ), '', array( 'response' => 404 ) );
		}
		if ( ! self::may_act( $course ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		return $course;
	}

	public static function item_done(): void {
		list( $item, $course, $learner ) = self::item_request( self::ITEM_DONE );
		$result                          = AdminPost::attempt(
			static function () use ( $item, $learner ): string {
				$done = Services::progress()->complete_item( $learner, $item, AdminPost::actor(), CompletedBy::ADMIN );
				if ( ! $done->changed ) {
					return 'cs_item_unchanged';
				}
				return $done->course_completed_now ? 'cs_item_completed_course' : 'cs_item_completed';
			}
		);
		AdminPost::redirect( self::back_url( $course, $learner ), $result[0], $result[1] );
	}

	public static function item_undo(): void {
		list( $item, $course, $learner ) = self::item_request( self::ITEM_UNDO );
		$result                          = AdminPost::attempt(
			static fn(): string => Services::progress()->uncomplete_item( $learner, $item, AdminPost::actor() ) ? 'cs_item_uncompleted' : 'cs_item_unchanged'
		);
		AdminPost::redirect( self::back_url( $course, $learner ), $result[0], $result[1] );
	}

	public static function course_done(): void {
		$learner = AdminPost::verify( self::COURSE_DONE, AdminModule::ORGS_CAP );
		$course  = self::course_request();
		$result  = AdminPost::attempt(
			static function () use ( $course, $learner ): array {
				list( $done, $failed, $completed ) = self::complete_course( $course, $learner, AdminPost::actor() );
				return array( $completed ? 'cs_course_marked_completed' : 'cs_course_marked', array( $done, 0, $failed ) );
			}
		);
		AdminPost::redirect( self::back_url( $course, $learner ), $result[0], $result[1] );
	}

	public static function restart(): void {
		$learner = AdminPost::verify( self::RESTART, AdminModule::ORGS_CAP );
		$course  = self::course_request();
		$result  = AdminPost::attempt(
			static fn(): array => array( 'cycle_started', array( Services::progress()->start_new_cycle( $learner, $course, AdminPost::actor() ) ) )
		);
		AdminPost::redirect( self::back_url( $course, $learner ), $result[0], $result[1] );
	}
}
