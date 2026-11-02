<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Content\CourseStaffService;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\StaffRole;
use RoosterLMS\Core\InstructorCaps;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class InstructorsBox {

	public const ID = 'rooster-lms-instructors';

	private const FIELD = 'rooster_lms_staff';
	private const NONCE = 'rooster_lms_staff_nonce';

	public function add(): void {
		add_meta_box( self::ID, __( 'Instructors', 'rooster-lms' ), array( $this, 'render' ), PostTypes::COURSE, 'side', 'high' );
	}

	public function render( $post ): void {
		$post_id   = $post instanceof \WP_Post ? (int) $post->ID : 0;
		$course_id = Services::course_repo()->id_for_post( $post_id );
		if ( $course_id <= 0 ) {
			echo '<p class="description">' . esc_html__( 'Save the course first; its author becomes the principal instructor.', 'rooster-lms' ) . '</p>';
			return;
		}
		$editable = current_user_can( InstructorCaps::MANAGE_STAFF, $course_id ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster meta capability (map_meta_cap).
		$staff    = Services::course_staff()->for_course( $course_id );
		wp_nonce_field( self::NONCE . $course_id, self::NONCE );
		echo '<div class="rooster-lms-instructors" data-rl-instructors data-editable="' . ( $editable ? '1' : '0' ) . '">';
		echo '<ol class="rooster-lms-instructors__list" data-rl-instructors-list>';
		$principal_shown = false;
		$i               = 0;
		foreach ( $staff as $user_id => $role ) {
			$user = get_userdata( (int) $user_id );
			if ( ! $user instanceof \WP_User ) {
				continue;
			}
			$is_principal    = ! $principal_shown && $role->is_instructor();
			$principal_shown = $principal_shown || $is_principal;
			echo wp_kses( self::row( $i++, (int) $user_id, (string) $user->display_name, \RoosterLMS\UI\Avatar::url( (int) (int) $user_id, 48 ), StaffRole::PRINCIPAL === $role ? StaffRole::INSTRUCTOR : $role, $is_principal, $editable ), Kses::admin() );
		}
		echo '</ol>';
		if ( array() === $staff ) {
			echo '<p class="description" data-rl-instructors-empty>' . esc_html__( 'No instructors yet.', 'rooster-lms' ) . '</p>';
		}
		if ( $editable ) {
			$url = add_query_arg( 'search', '{q}', rest_url( 'rooster-lms/v1/courses/' . $course_id . '/staff-candidates' ) );
			printf(
				'<p class="rooster-lms-instructors__add"><label class="screen-reader-text" for="rooster-lms-instructors-add">%1$s</label><select id="rooster-lms-instructors-add" data-rl-instructors-add data-rl-search="%2$s" data-rl-nonce="%3$s" data-rl-search-items="items" data-rl-search-value="user_id" data-rl-search-label="display_name" data-rl-search-meta="email" data-placeholder="%4$s"><option value="">%4$s</option></select></p>',
				esc_html__( 'Add an instructor', 'rooster-lms' ),
				esc_attr( str_replace( '%7Bq%7D', '{q}', $url ) ),
				esc_attr( wp_create_nonce( 'wp_rest' ) ),
				esc_attr__( 'Add a person: type a name or e-mail…', 'rooster-lms' )
			);
			echo wp_kses( '<template data-rl-instructors-template>' . self::row( -1, 0, '', '', StaffRole::INSTRUCTOR, false, true ) . '</template>', Kses::admin() );
			echo '<p class="description">' . esc_html__( 'The first instructor is the principal: shown first on the course and allowed to manage this list. Instructors may edit the course and its lessons; assistants and graders grade.', 'rooster-lms' ) . '</p>';
		}
		echo '</div>';
	}

	private static function row( int $i, int $user_id, string $name, string $avatar, StaffRole $role, bool $is_principal, bool $editable ): string {
		$base    = self::FIELD . '[' . ( $i < 0 ? '__i__' : (string) $i ) . ']';
		$options = '';
		foreach ( StaffRole::assignable() as $choice ) {
			$options .= '<option value="' . esc_attr( $choice->slug() ) . '"' . selected( $choice->slug(), $role->slug(), false ) . '>' . esc_html( $choice->label() ) . '</option>';
		}
		$html  = '<li class="rooster-lms-instructors__item" data-user="' . esc_attr( (string) $user_id ) . '">';
		$html .= '<img class="rooster-lms-instructors__avatar" src="' . esc_url( $avatar ) . '" alt="" width="32" height="32" data-rl-avatar>';
		$html .= '<span class="rooster-lms-instructors__who"><span class="rooster-lms-instructors__name" data-rl-name>' . esc_html( $name ) . '</span>'
			. '<span class="rooster-lms-badge rooster-lms-badge--primary rooster-lms-instructors__principal" data-rl-principal' . ( $is_principal ? '' : ' hidden' ) . '>' . esc_html__( 'Principal', 'rooster-lms' ) . '</span></span>';
		$html .= '<input type="hidden" name="' . esc_attr( $base . '[user]' ) . '" value="' . esc_attr( (string) $user_id ) . '" data-rl-user>';
		if ( $editable ) {
			$html .= '<span class="rooster-lms-instructors__tools">'
				. '<label class="screen-reader-text" for="rl-staff-role-' . esc_attr( (string) max( 0, $i ) ) . '">' . esc_html__( 'Role', 'rooster-lms' ) . '</label>'
				. '<select name="' . esc_attr( $base . '[role]' ) . '" data-rl-native data-rl-role>' . $options . '</select>'
				. '<button type="button" class="button-link" data-rl-move="-1" aria-label="' . esc_attr__( 'Move up', 'rooster-lms' ) . '"><span class="dashicons dashicons-arrow-up-alt2" aria-hidden="true"></span></button>'
				. '<button type="button" class="button-link" data-rl-move="1" aria-label="' . esc_attr__( 'Move down', 'rooster-lms' ) . '"><span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span></button>'
				. '<button type="button" class="button-link button-link-delete" data-rl-remove aria-label="' . esc_attr__( 'Remove', 'rooster-lms' ) . '"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button>'
				. '</span>';
		} else {
			$html .= '<input type="hidden" name="' . esc_attr( $base . '[role]' ) . '" value="' . esc_attr( $role->slug() ) . '"><span class="rooster-lms-instructors__role">' . esc_html( $role->label() ) . '</span>';
		}
		return $html . '</li>';
	}

	public function save( $post_id ): void {
		$post_id = (int) $post_id;
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		$course_id = Services::course_repo()->id_for_post( $post_id );
		if ( $course_id <= 0 || ! Request::posted_nonce_valid( self::NONCE, self::NONCE . $course_id ) || ! current_user_can( InstructorCaps::MANAGE_STAFF, $course_id ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster meta capability (map_meta_cap).
			return;
		}
		$members = array();
		foreach ( Request::posted_array( self::FIELD ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$user_id = absint( $row['user'] ?? 0 );
			$role    = StaffRole::from_slug( sanitize_key( (string) ( $row['role'] ?? '' ) ) );
			if ( $user_id > 0 && null !== $role && in_array( $role, StaffRole::assignable(), true ) ) {
				$members[] = array( $user_id, $role );
			}
		}
		if ( count( $members ) > CourseStaffService::MAX_STAFF ) {
			return;
		}
		try {
			Services::course_staff()->replace( $course_id, $members, Actor::admin( get_current_user_id() ) );
		} catch ( DomainError $e ) {
			unset( $e );
		}
	}
}
