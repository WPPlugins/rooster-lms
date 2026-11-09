<?php

namespace RoosterLMS\Admin\Connections;

use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\Notices;
use RoosterLMS\Admin\Persons\Lookup;
use RoosterLMS\Admin\Persons\PersonsNotice;
use RoosterLMS\Admin\Persons\PersonsPage;
use RoosterLMS\Admin\Persons\TargetPersons;
use RoosterLMS\Content\Course;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\Persons\PersonLink;
use RoosterLMS\Persons\PersonTarget;

defined( 'ABSPATH' ) || exit;

final class PersonsTile {

	public const PART_ID = 'rooster-lms-connections-persons';

	public const NAMES = 5;

	private static array $notices = array();

	public static function tiles( $html, $course = null, $editable = false ) {
		if ( ! is_string( $html ) || ! $course instanceof Course || ! current_user_can( PersonsPage::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- PE meta capability (Persons\PersonCaps).
			return $html;
		}
		return $html . self::tile( $course->id, (bool) $editable && TargetPersons::can_edit( PersonTarget::COURSE, $course->id ) );
	}

	public static function parts( $html, $course = null, $post = null, $editable = false ) {
		unset( $post, $editable );
		if ( ! is_string( $html ) || ! $course instanceof Course || ! current_user_can( PersonsPage::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- PE meta capability (Persons\PersonCaps).
			return $html;
		}
		return $html . '<div class="rooster-lms-connections__part" id="' . esc_attr( self::PART_ID ) . '"><h3>' . esc_html_x( 'Persons', 'post type general name', 'rooster-lms' ) . '</h3>'
			. TargetPersons::part( PersonTarget::COURSE, $course->id, __( 'Committee members, lecturers, advisors and staff shown with this course (the course page\'s Persons block), in this order. Showing a person gives them no rights: instructors are set in the Instructors box.', 'rooster-lms' ) )
			. '</div>';
	}

	public static function tile( int $course_id, bool $editable ): string {
		$lang  = Names::display_language();
		$today = (string) wp_date( 'Y-m-d' );
		$links = array_values( array_filter( Services::person_repo()->links_to( PersonTarget::COURSE, array( $course_id ) ), static fn( PersonLink $l ): bool => ! $l->is_former( $today ) ) );
		$ids   = array_values( array_unique( array_map( static fn( PersonLink $l ): int => $l->person_id, $links ) ) );
		$names = Lookup::person_names( Services::person_repo()->get_many( array_slice( $ids, 0, self::NAMES ) ), $lang );
		$html  = '<li class="rooster-lms-card rooster-lms-connections__tile" data-tile="persons"><div class="rooster-lms-card__header"><h3 class="rooster-lms-card__title">' . esc_html_x( 'Persons', 'post type general name', 'rooster-lms' ) . '</h3>'
			. '<span class="rooster-lms-badge rooster-lms-badge--secondary rooster-lms-connections__count" data-count="' . esc_attr( (string) count( $ids ) ) . '">' . esc_html( number_format_i18n( count( $ids ) ) ) . '</span></div><div class="rooster-lms-card__body">';
		if ( array() === $names ) {
			$html .= '<p class="rooster-lms-muted">' . esc_html__( 'No persons shown with this course.', 'rooster-lms' ) . '</p>';
		} else {
			$html .= '<ul class="rooster-lms-connections__names">';
			foreach ( $names as $id => $name ) {
				$html .= '<li>' . ( current_user_can( 'rooster_lms_edit_person', $id ) ? '<a href="' . esc_url( PersonsPage::edit_url( $id ) ) . '">' . esc_html( $name ) . '</a>' : esc_html( $name ) ) . '</li>'; // phpcs:ignore WordPress.WP.Capabilities.Unknown -- PE meta capability (Persons\PersonCaps).
			}
			$html .= '</ul>';
			if ( count( $ids ) > self::NAMES ) {
				/* translators: %s: number of further persons. */
				$html .= '<p class="rooster-lms-connections__more"><a href="#' . esc_attr( self::PART_ID ) . '">' . esc_html( sprintf( _n( 'and %s other', 'and %s others', count( $ids ) - self::NAMES, 'rooster-lms' ), number_format_i18n( count( $ids ) - self::NAMES ) ) ) . '</a></p>';
			}
		}
		$line = self::instructors_line( $course_id, $lang );
		if ( '' !== $line ) {
			$html .= '<p class="description rooster-lms-connections__hint" data-rl-instructors-line>' . esc_html( $line ) . '</p>';
		}
		$html .= '</div>';
		if ( $editable ) {
			$html .= '<div class="rooster-lms-card__footer rooster-lms-connections__actions">' . \RoosterLMS\UI\Ui::button(
				__( 'Manage', 'rooster-lms' ),
				'secondary',
				array(
					'href' => '#' . self::PART_ID,
					'size' => 'sm',
				)
			) . '</div>';
		}
		return $html . '</li>';
	}

	public static function instructors_line( int $course_id, string $lang ): string {
		$staff = array_map( 'intval', array_keys( Services::course_staff()->for_course( $course_id ) ) );
		if ( array() === $staff ) {
			return '';
		}
		$persons = array();
		foreach ( Services::person_repo()->for_users( $staff ) as $person ) {
			$persons[ $person->id ] = $person;
		}
		if ( array() === $persons ) {
			return '';
		}
		/* translators: %s: comma-separated names. */
		return sprintf( __( 'Instructors with a profile: %s', 'rooster-lms' ), implode( ', ', Lookup::person_names( $persons, $lang, false ) ) );
	}

	public static function save_post( $post_id ): void {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 || wp_is_post_revision( $post_id ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
			return;
		}
		$course = Services::course_repo()->id_for_post( $post_id );
		if ( $course <= 0 ) {
			return;
		}
		$key = TargetPersons::save( PersonTarget::COURSE, $course, AdminPost::actor() );
		if ( null !== $key && 'tile_saved' !== $key ) {
			self::$notices[ $post_id ] = $key;
			BoxResult::keep( $post_id, CourseConnectionsBox::ID, $key );
		}
	}

	public static function redirect_location( $location, $post_id = 0 ): string {
		$location = is_string( $location ) ? $location : '';
		$key      = self::$notices[ (int) $post_id ] ?? '';
		if ( '' === $key || '' === $location ) {
			return $location;
		}
		return null !== \RoosterLMS\Domain\ErrorCode::tryFrom( $key ) ? Notices::url( $location, $key ) : PersonsNotice::url( $location, $key );
	}

	public static function notice( int $post_id ): string {
		return self::$notices[ $post_id ] ?? '';
	}

	public static function forget(): void {
		self::$notices = array();
	}
}
