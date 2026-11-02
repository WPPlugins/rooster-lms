<?php

namespace RoosterLMS\Content;

use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class ChangeSignals {

	public const ACTION = 'rooster_lms/content_changed';

	private const POST_TYPES = array(
		PostTypes::COURSE => 'course',
		PostTypes::LESSON => 'lesson',
		PostTypes::QUIZ   => 'quiz',
	);

	private static array $sent = array();

	public function register(): void {
		foreach ( array_keys( self::POST_TYPES ) as $type ) {
			add_action( 'save_post_' . $type, array( self::class, 'post_saved' ), 20, 1 );
		}
		add_action( 'before_delete_post', array( self::class, 'post_saved' ), 10, 1 );
		add_action( 'wp_trash_post', array( self::class, 'post_saved' ), 10, 1 );
		add_action( 'untrashed_post', array( self::class, 'post_saved' ), 10, 1 );
		add_action( 'saved_' . Taxonomies::COURSE_CATEGORY, array( self::class, 'term_saved' ), 10, 1 );
		add_action( 'delete_' . Taxonomies::COURSE_CATEGORY, array( self::class, 'term_saved' ), 10, 1 );
		add_action( 'rooster_lms_course_details_changed', array( self::class, 'course_changed' ), 10, 1 );
		add_action( 'rooster_lms_course_state_changed', array( self::class, 'course_changed' ), 10, 1 );
		add_action( 'rooster_lms_course_staff_changed', array( self::class, 'course_changed' ), 10, 1 );
		add_action( 'rooster_lms_course_capacity_changed', array( self::class, 'course_changed' ), 10, 1 );
		add_action( 'rooster_lms_category_changed', array( self::class, 'category_changed' ), 10, 1 );
		add_action( 'rooster_lms_quiz_rules_changed', array( self::class, 'unit_changed' ), 10, 1 );
		add_action( 'rooster_lms_org_branding_changed', array( self::class, 'organisation_changed' ), 10, 1 );
		add_action( 'rooster_lms_org_changed', array( self::class, 'organisation_changed' ), 10, 1 );
	}

	public static function signal( string $type, int $id ): void {
		if ( $id <= 0 || isset( self::$sent[ $type . ':' . $id ] ) ) {
			return;
		}
		self::$sent[ $type . ':' . $id ] = true;
		do_action( 'rooster_lms/content_changed', $type, $id );
	}

	public static function post_saved( $post_id ): void {
		$post_id = (int) $post_id;
		$type    = self::POST_TYPES[ (string) get_post_type( $post_id ) ] ?? '';
		if ( '' === $type || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		self::signal( $type, $post_id );
	}

	public static function term_saved( $term_id ): void {
		self::signal( 'category', (int) $term_id );
	}

	public static function course_changed( $course_id ): void {
		$course = Services::course_repo()->get( (int) $course_id );
		if ( null !== $course && $course->home_post_id > 0 ) {
			self::signal( 'course', (int) $course->home_post_id );
		}
	}

	public static function category_changed( $category_id ): void {
		global $wpdb;
		if ( (int) $category_id <= 0 ) {
			return;
		}
		foreach ( \RoosterLMS\Data\Db::col( SqlPart::of( 'SELECT term_id FROM %i WHERE category_id = %d', \RoosterLMS\Data\Db::table( 'category_terms' ), (int) $category_id ) ) as $term_id ) {
			self::signal( 'category', (int) $term_id );
		}
	}

	public static function unit_changed( $unit_id ): void {
		$unit = Services::unit_repo()->get_many( array( (int) $unit_id ) )[ (int) $unit_id ] ?? null;
		if ( null === $unit || $unit->home_post_id <= 0 ) {
			return;
		}
		$type = self::POST_TYPES[ (string) get_post_type( (int) $unit->home_post_id ) ] ?? '';
		if ( '' !== $type ) {
			self::signal( $type, (int) $unit->home_post_id );
		}
	}

	public static function organisation_changed( $org_id ): void {
		self::signal( 'organisation', (int) $org_id );
	}

	public static function reset(): void {
		self::$sent = array();
	}
}
