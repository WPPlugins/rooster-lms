<?php

namespace RoosterLMS\CourseBuilder\Portal;

use RoosterLMS\Account\AccountViewer;
use RoosterLMS\Assessment\AttemptStatus;
use RoosterLMS\Community\DiscussionState;
use RoosterLMS\Community\ReviewState;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\I18n\Format;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class TeachingList {

	public const LIMIT = 200;

	public static function rows( AccountViewer $viewer ): array {
		$ids = array_values( array_unique( array_map( 'intval', $viewer->staff_courses ) ) );
		rsort( $ids );
		$ids = array_slice( $ids, 0, self::LIMIT );
		if ( array() === $ids ) {
			return array();
		}
		$courses = Services::course_repo()->get_many( $ids );
		$posts   = array();
		foreach ( $courses as $course ) {
			if ( $course->home_post_id > 0 ) {
				$posts[ (int) $course->home_post_id ] = $course->id;
			}
		}
		if ( array() !== $posts ) {
			_prime_post_caches( array_keys( $posts ), false, false );
			Services::course_repo()->remember_posts( $posts );
		}
		$counts = self::counts( array_keys( $courses ), $viewer->id() );
		$staff  = Services::course_staff();
		$out    = array();
		foreach ( $ids as $id ) {
			$course = $courses[ $id ] ?? null;
			$post   = null === $course ? null : get_post( $course->home_post_id );
			if ( null === $course || ! $post instanceof \WP_Post || PostTypes::COURSE !== $post->post_type || 'trash' === $post->post_status ) {
				continue;
			}
			$role  = $staff->role_of( $viewer->id(), $id );
			$out[] = array(
				'course_id' => $id,
				'post_id'   => (int) $post->ID,
				'title'     => trim( wp_strip_all_tags( $post->post_title ) ),
				'status'    => (string) $post->post_status,
				'learners'  => $counts['l'][ $id ] ?? 0,
				'reviews'   => $counts['r'][ $id ] ?? 0,
				'qa'        => $counts['q'][ $id ] ?? 0,
				'grading'   => $counts['g'][ $id ] ?? 0,
				'can_edit'  => $viewer->can( 'edit_post', (int) $post->ID ),
				'role'      => null === $role ? '' : $role->slug(),
			);
		}
		return $out;
	}

	public static function counts( array $ids, int $viewer ): array {
		$out = array(
			'l' => array(),
			'r' => array(),
			'q' => array(),
			'g' => array(),
		);
		$ids = array_values( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) );
		if ( array() === $ids ) {
			return $out;
		}
		global $wpdb;
		$in   = SqlPart::and_in( 'course_id', $ids );
		$sql  = SqlPart::of( "SELECT 'l' AS k, course_id, COUNT(*) AS n FROM %i WHERE status = %d", Db::table( 'enrolments' ), EnrolmentStatus::ACTIVE->value )->add( $in )->add( ' GROUP BY course_id' );
		$sql = $sql->add( SqlPart::of( ' UNION ALL ' )->add( SqlPart::of( "SELECT 'r', course_id, COUNT(*) FROM %i WHERE state = %d", Db::table( 'course_reviews' ), ReviewState::PENDING->value ) )->add( $in )->add( ' GROUP BY course_id' ) );
		$sql = $sql->add( SqlPart::of( ' UNION ALL ' )->add( SqlPart::of( "SELECT 'q', course_id, COUNT(*) FROM %i WHERE state = %d", Db::table( 'discussions' ), DiscussionState::PENDING->value ) )->add( $in )->add( ' GROUP BY course_id' ) );
		$sql = $sql->add( SqlPart::of( ' UNION ALL ' )->add( SqlPart::of( "SELECT 'g', course_id, COUNT(*) FROM %i WHERE status = %d AND user_id <> %d", Db::table( 'attempts' ), AttemptStatus::NEEDS_REVIEW->value, $viewer ) )->add( $in )->add( ' GROUP BY course_id' ) );
		foreach ( Db::rows( $sql ) as $row ) {
			$key = (string) ( $row['k'] ?? '' );
			if ( isset( $out[ $key ] ) ) {
				$out[ $key ][ (int) $row['course_id'] ] = (int) $row['n'];
			}
		}
		return $out;
	}

	public static function render( AccountViewer $viewer ): string {
		$rows   = self::rows( $viewer );
		$create = Teaching::can_create( $viewer->id() );
		$html   = '<div class="rooster-lms-teaching" data-rl-teaching="list">';
		$html  .= '<p class="rooster-lms-teaching__intro">' . esc_html__( 'The courses you teach. Open one in the Rooster LMS Designer to edit its curriculum, settings and pages.', 'rooster-lms' ) . '</p>';
		if ( $create ) {
			$html .= self::new_form();
		}
		if ( array() === $rows ) {
			$html .= Ui::empty_state(
				__( 'You do not teach a course yet', 'rooster-lms' ),
				$create ? __( 'Start a new course above, or ask a course editor to add you to a course\'s staff.', 'rooster-lms' ) : __( 'A course editor adds you to a course\'s staff; it is listed here then.', 'rooster-lms' )
			);
			return $html . self::all_courses_link( $viewer ) . '</div>';
		}
		$body = '';
		foreach ( $rows as $row ) {
			$body .= self::row( $row );
		}
		$html .= Ui::table_scroll( __( 'Courses you teach', 'rooster-lms' ) ) . '<table class="rooster-lms-table rooster-lms-teaching__table" data-rl-num="3 4 5 6"><thead><tr>'
			. '<th scope="col">' . esc_html__( 'Course', 'rooster-lms' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Status', 'rooster-lms' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Learners', 'rooster-lms' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Reviews waiting', 'rooster-lms' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Q&A waiting', 'rooster-lms' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'To grade', 'rooster-lms' ) . '</th>'
			. '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Actions', 'rooster-lms' ) . '</span></th>'
			. '</tr></thead><tbody>' . $body . '</tbody></table></div>';
		return $html . self::all_courses_link( $viewer ) . '</div>';
	}

	private static function row( array $row ): string {
		$id      = (int) $row['course_id'];
		$title   = '' !== $row['title'] ? (string) $row['title'] : __( '(no title)', 'rooster-lms' );
		$edit    = $row['can_edit'] ? Teaching::course_url( $id ) : '';
		$name    = '' !== $edit ? '<a class="rooster-lms-teaching__title" href="' . esc_url( $edit ) . '">' . esc_html( $title ) . '</a>' : '<span class="rooster-lms-teaching__title">' . esc_html( $title ) . '</span>';
		$actions = '';
		if ( '' !== $edit ) {
			$actions .= Ui::button(
				__( 'Edit with Designer', 'rooster-lms' ),
				'primary',
				array(
					'href'       => $edit,
					'size'       => 'sm',
					'aria-label' => sprintf( /* translators: %s: course title. */ __( 'Edit %s with the Designer', 'rooster-lms' ), $title ),
				)
			);
		}
		$view = get_permalink( (int) $row['post_id'] );
		if ( is_string( $view ) && '' !== $view ) {
			$actions .= ' ' . Ui::button(
				'publish' === $row['status'] ? __( 'View', 'rooster-lms' ) : __( 'Preview', 'rooster-lms' ),
				'outline',
				array(
					'href' => 'publish' === $row['status'] ? $view : get_preview_post_link( (int) $row['post_id'] ),
					'size' => 'sm',
				)
			);
		}
		return '<tr data-course="' . esc_attr( (string) $id ) . '"' . ( '' !== $row['role'] ? ' data-role="' . esc_attr( (string) $row['role'] ) . '"' : '' ) . '>'
			. '<th scope="row">' . $name . '</th>'
			. '<td>' . self::status( (string) $row['status'] ) . '</td>'
			. '<td data-count="learners">' . esc_html( Format::number( (int) $row['learners'] ) ) . '</td>'
			. '<td data-count="reviews">' . self::waiting( (int) $row['reviews'] ) . '</td>'
			. '<td data-count="qa">' . self::waiting( (int) $row['qa'] ) . '</td>'
			. '<td data-count="grading">' . self::waiting( (int) $row['grading'] ) . '</td>'
			. '<td class="rooster-lms-teaching__actions">' . $actions . '</td></tr>';
	}

	private static function waiting( int $n ): string {
		return $n > 0 ? Ui::badge( Format::number( $n ), 'warning sm' ) : '<span aria-label="' . esc_attr__( 'None', 'rooster-lms' ) . '">0</span>';
	}

	private static function status( string $status ): string {
		return match ( $status ) {
			'publish' => Ui::badge( __( 'Published', 'rooster-lms' ), 'success sm' ),
			'pending' => Ui::badge( __( 'Pending review', 'rooster-lms' ), 'warning sm' ),
			'private' => Ui::badge( __( 'Private', 'rooster-lms' ), 'secondary sm' ),
			'future' => Ui::badge( __( 'Scheduled', 'rooster-lms' ), 'secondary sm' ),
			default => Ui::badge( __( 'Draft', 'rooster-lms' ), 'secondary sm' ),
		};
	}

	private static function new_form(): string {
		$action = Teaching::list_url();
		if ( '' === $action ) {
			return '';
		}
		$id = 'rooster-lms-teaching-new-title';
		return '<form class="rooster-lms-teaching__new" method="post" action="' . esc_url( $action ) . '">'
			. wp_nonce_field( Teaching::NONCE, '_wpnonce', false, false )
			. '<input type="hidden" name="' . esc_attr( Teaching::NEW_FIELD ) . '" value="1">'
			. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="' . esc_attr( $id ) . '">' . esc_html__( 'New course', 'rooster-lms' ) . '</label>'
			. '<input class="rooster-lms-input" type="text" id="' . esc_attr( $id ) . '" name="title" maxlength="200" placeholder="' . esc_attr__( 'Course name', 'rooster-lms' ) . '"></p>'
			. '<p>' . Ui::button( __( 'Create and open in the Designer', 'rooster-lms' ), 'primary', array( 'type' => 'submit' ) ) . '</p></form>';
	}

	private static function all_courses_link( AccountViewer $viewer ): string {
		if ( ! $viewer->can( 'edit_others_rooster_courses' ) || \RoosterLMS\Orgs\AdminGuard::is_guarded( $viewer->id() ) ) {
			return '';
		}
		return '<p class="rooster-lms-teaching__all"><a href="' . esc_url( admin_url( 'edit.php?post_type=' . PostTypes::COURSE ) ) . '">' . esc_html__( 'All courses of the site', 'rooster-lms' ) . '</a></p>';
	}
}
