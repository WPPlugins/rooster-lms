<?php

namespace RoosterLMS\Messages;

use RoosterLMS\Content\PostTypes;
use RoosterLMS\Domain\Services;
use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class RemindersView {

	public const HANDLE = 'rooster-lms-reminders';

	public const BOX = 'rooster-lms-reminders';

	public static function add_box( $post = null ): void {
		unset( $post );
		add_meta_box( self::BOX, __( 'Reminders', 'rooster-lms' ), array( self::class, 'render_box' ), PostTypes::COURSE, 'side', 'default' );
	}

	public static function render_box( $post ): void {
		$post_id = $post instanceof \WP_Post ? (int) $post->ID : 0;
		$course  = $post_id > 0 ? Services::course_repo()->id_for_post( $post_id ) : 0;
		$row     = $course > 0 ? Services::course_repo()->get( $course ) : null;
		if ( null === $row ) {
			echo '<p class="description">' . esc_html__( 'Save the course first: its reminders are set after that.', 'rooster-lms' ) . '</p>';
			return;
		}
		if ( ! current_user_can( 'edit_post', $row->home_post_id ) ) {
			return;
		}
		echo wp_kses( self::html( ScopeType::COURSE, $course ), Kses::admin() );
	}

	public static function trainer_panel( $html, $ctx ): string {
		$html = is_string( $html ) ? $html : '';
		if ( ! $ctx instanceof \RoosterLMS\Live\Lesson\LessonContext || $ctx->unit_id <= 0 || $ctx->course_id <= 0 ) {
			return $html;
		}
		$user   = get_current_user_id();
		$unit   = Services::unit_repo()->get_many( array( $ctx->unit_id ) )[ $ctx->unit_id ] ?? null;
		$course = Services::course_repo()->get( $ctx->course_id );
		$may    = current_user_can( TemplateService::CAP ) // phpcs:ignore WordPress.WP.Capabilities.Unknown -- our capability.
			|| ( null !== $unit && (int) $unit->home_post_id > 0 && current_user_can( 'edit_post', (int) $unit->home_post_id ) )
			|| ( null !== $course && current_user_can( 'edit_post', $course->home_post_id ) );
		if ( $user <= 0 || ! $may ) {
			return $html;
		}
		self::enqueue();
		return $html . '<section class="rooster-lms-card rooster-lms-live-lesson__panel rooster-lms-reminders-panel"><div class="rooster-lms-card__body"><h3 class="rooster-lms-live-lesson__h">' . esc_html__( 'Reminders', 'rooster-lms' ) . '</h3>' . self::html( ScopeType::LESSON, $ctx->unit_id ) . '</div></section>';
	}

	public static function html( ScopeType $type, int $id ): string {
		$config = array(
			'path'  => '/rooster-lms/v1/' . ( ScopeType::COURSE === $type ? 'courses' : 'lessons' ) . '/' . $id . '/reminders',
			'root'  => esc_url_raw( rest_url() ),
			'nonce' => wp_create_nonce( 'wp_rest' ),
			'state' => Reminders::state( $type, $id ),
			'i18n'  => self::strings(),
		);
		$list   = '';
		foreach ( $config['state']['inherited'] as $row ) {
			$list .= '<li>' . esc_html( (string) $row['name'] ) . ': ' . ( $row['enabled'] ? esc_html__( 'on', 'rooster-lms' ) : esc_html__( 'off', 'rooster-lms' ) ) . '</li>';
		}
		return '<div class="rooster-lms-reminders" data-rl-reminders="' . esc_attr( (string) wp_json_encode( $config ) ) . '"><ul class="rooster-lms-reminders__fallback">' . $list . '</ul></div>';
	}

	public static function admin_enqueue( $hook_suffix ): void {
		if ( in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) && PostTypes::COURSE === get_current_screen()?->post_type ) {
			self::enqueue();
		}
	}

	public static function enqueue(): void {
		wp_enqueue_style( self::HANDLE, plugins_url( 'assets/ui/reminders.css', ROOSTER_LMS_FILE ), array(), ROOSTER_LMS_VERSION );
		\RoosterLMS\UI\Assets::enqueue_part( \RoosterLMS\UI\Assets::UI_TOGGLE );
		wp_enqueue_script(
			self::HANDLE,
			plugins_url( 'assets/ui/reminders.js', ROOSTER_LMS_FILE ),
			array(),
			ROOSTER_LMS_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	public static function strings(): array {
		return array(
			'inherited' => __( 'From the site and the course', 'rooster-lms' ),
			'own'       => __( 'Only here', 'rooster-lms' ),
			'none'      => __( 'No reminders.', 'rooster-lms' ),
			'add'       => __( 'Add a reminder', 'rooster-lms' ),
			'learner'   => __( 'Learners', 'rooster-lms' ),
			'staff'     => __( 'Staff', 'rooster-lms' ),
			'before'    => __( 'before', 'rooster-lms' ),
			'after'     => __( 'after the start', 'rooster-lms' ),
			'atTime'    => __( 'days before, at', 'rooster-lms' ),
			'minutes'   => __( 'minutes', 'rooster-lms' ),
			'hours'     => __( 'hours', 'rooster-lms' ),
			'days'      => __( 'days', 'rooster-lms' ),
			'onlyThis'  => __( 'Instead of the inherited reminders', 'rooster-lms' ),
			'remove'    => __( 'Remove', 'rooster-lms' ),
			'save'      => __( 'Save reminders', 'rooster-lms' ),
			'saved'     => __( 'Reminders saved.', 'rooster-lms' ),
			'error'     => __( 'The reminders could not be saved.', 'rooster-lms' ),
			'offHere'   => __( 'off for the whole site', 'rooster-lms' ),
			'note'      => __( 'Texts and translations: Rooster LMS → Notifications.', 'rooster-lms' ),
		);
	}
}
