<?php

namespace RoosterLMS\Admin\Connections;

use RoosterLMS\Admin\LiveCourseBox;
use RoosterLMS\Admin\LivePage;
use RoosterLMS\Admin\Notices;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class LessonLiveBox {

	public const ID = 'rooster-lms-lesson-live';

	public function register(): void {
		add_action( 'add_meta_boxes_' . PostTypes::LESSON, array( $this, 'add' ), 10, 0 );
	}

	public function add(): void {
		add_meta_box( self::ID, __( 'Live sessions', 'rooster-lms' ), array( $this, 'render' ), PostTypes::LESSON, 'normal', 'default' );
	}

	public function render( $post ): void {
		if ( $post instanceof \WP_Post ) {
			echo wp_kses( self::html( $post ), Kses::admin() );
		}
	}

	public static function html( \WP_Post $post ): string {
		$units   = Services::unit_repo();
		$unit_id = $units->id_for_post( (int) $post->ID );
		$unit    = $unit_id > 0 ? ( $units->get_many( array( $unit_id ) )[ $unit_id ] ?? null ) : null;
		$open    = '<div class="rooster-lms rooster-lms-live-course rooster-lms-lesson-live" data-rl-live-url="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		if ( null === $unit ) {
			return $open . '<p class="rooster-lms-muted">' . esc_html__( 'Save the lesson and add it to a course to add live activities to it.', 'rooster-lms' ) . '</p></div>';
		}
		try {
			$sessions = Services::live_session_repo()->for_unit( $unit->id );
			$courses  = self::placing_courses( $unit->id );
		} catch ( DbError $e ) {
			unset( $e );
			return $open . Notices::html( ErrorCode::DB->value ) . '</div>';
		}
		$user       = get_current_user_id();
		$visibility = Services::live_visibility();
		$editable   = array_values( array_filter( $courses, static fn( int $id ): bool => $visibility->can_edit_course( $id, $user ) ) );
		if ( array() !== $sessions || array() !== $editable ) {
			LivePage::enqueue();
		}
		$html = $open . LiveCourseBox::sessions_html( $sessions, (int) $post->ID, true );
		if ( UnitType::LIVE === $unit->type ) {
			return $html . '<p class="description">' . esc_html__( 'This lesson is a live session of its own: change its meeting with Edit.', 'rooster-lms' ) . '</p></div>';
		}
		if ( array() === $courses ) {
			return $html . '<p class="rooster-lms-muted">' . esc_html__( 'Add this lesson to a course to add live activities to it.', 'rooster-lms' ) . '</p></div>';
		}
		if ( array() === $editable ) {
			return $html . '<p class="rooster-lms-muted">' . esc_html__( 'Only those who may edit one of this lesson\'s courses can add live activities to it.', 'rooster-lms' ) . '</p></div>';
		}
		return $html . self::add_html( $editable, $unit->id, (int) $post->ID ) . '<p class="description">' . esc_html__( 'A live activity is shown on this lesson to the learners of its course.', 'rooster-lms' ) . '</p></div>';
	}

	private static function placing_courses( int $unit_id ): array {
		$out = array();
		foreach ( Services::curriculum_repo()->placements_of_unit( $unit_id ) as $row ) {
			$out[ $row['item']->course_id ] = $row['item']->course_id;
		}
		return array_values( $out );
	}

	private static function add_html( array $courses, int $unit_id, int $post ): string {
		$url = static fn( int $course ): string => LivePage::new_url(
			array(
				'placement'   => 'activity',
				'course'      => $course,
				'unit'        => $unit_id,
				'return_post' => $post,
			)
		);
		if ( 1 === count( $courses ) ) {
			return '<p class="rooster-lms-live-course__add">' . \RoosterLMS\UI\Ui::button( __( 'Add live activity to this lesson', 'rooster-lms' ), 'secondary', array( 'href' => $url( $courses[0] ) ) ) . '</p>';
		}
		$titles = Services::posts()->titles( ObjectType::COURSE, $courses, Switcher::current() );
		$html   = '<p class="rooster-lms-live-course__add"><strong>' . esc_html__( 'Add live activity to this lesson', 'rooster-lms' ) . '</strong></p><ul class="rooster-lms-live-course__add-list">';
		foreach ( $courses as $course ) {
			$html .= '<li>' . \RoosterLMS\UI\Ui::button(
				sprintf(
					/* translators: %s: course title. */
					__( 'In «%s»', 'rooster-lms' ),
					$titles[ $course ]['title'] ?? ''
				),
				'secondary',
				array(
					'href' => $url( $course ),
					'size' => 'sm',
				)
			) . '</li>';
		}
		return $html . '</ul>';
	}
}
