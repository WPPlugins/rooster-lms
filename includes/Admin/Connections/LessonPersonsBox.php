<?php

namespace RoosterLMS\Admin\Connections;

use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\Notices;
use RoosterLMS\Admin\Persons\PersonsNotice;
use RoosterLMS\Admin\Persons\PersonsPage;
use RoosterLMS\Admin\Persons\TargetPersons;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Domain\Services;
use RoosterLMS\Persons\PersonTarget;
use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class LessonPersonsBox {

	public const ID = 'rooster-lms-lesson-persons';

	private static array $notices = array();

	public static function add(): void {
		if ( current_user_can( PersonsPage::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- PE meta capability (Persons\PersonCaps).
			add_meta_box( self::ID, _x( 'Persons', 'post type general name', 'rooster-lms' ), array( self::class, 'render' ), PostTypes::LESSON, 'normal', 'default' );
		}
	}

	public static function render( $post ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$result = BoxResult::take( (int) $post->ID, self::ID );
		if ( is_string( $result ) && '' !== $result ) {
			echo wp_kses( null !== \RoosterLMS\Domain\ErrorCode::tryFrom( $result ) ? Notices::html( $result ) : PersonsNotice::html( $result ), Kses::admin() );
		}
		$unit = Services::unit_repo()->id_for_post( (int) $post->ID );
		if ( $unit <= 0 ) {
			echo '<p class="description">' . esc_html__( 'Save the lesson to choose the persons shown with it.', 'rooster-lms' ) . '</p>';
			return;
		}
		echo wp_kses( '<div class="rooster-lms rooster-lms-lesson-persons">' . TargetPersons::part( PersonTarget::LESSON, $unit, __( 'Lecturers, guests and advisors shown with this lesson (the lesson\'s Persons block), in this order. Showing a person gives them no rights.', 'rooster-lms' ) ) . '</div>', Kses::admin() );
	}

	public static function save( $post_id ): void {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 || wp_is_post_revision( $post_id ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
			return;
		}
		$unit = Services::unit_repo()->id_for_post( $post_id );
		if ( $unit <= 0 ) {
			return;
		}
		$key = TargetPersons::save( PersonTarget::LESSON, $unit, AdminPost::actor() );
		if ( null !== $key && 'tile_saved' !== $key ) {
			self::$notices[ $post_id ] = $key;
			BoxResult::keep( $post_id, self::ID, $key );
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
}
