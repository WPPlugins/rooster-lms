<?php

namespace RoosterLMS\Content;

use RoosterLMS\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class Taxonomies {

	public const COURSE_CATEGORY = 'rooster_course_category';
	public const LESSON_CATEGORY = 'rooster_lesson_category';
	public const COURSE_TAG      = 'rooster_course_tag';

	public function register(): void {
		add_action( 'init', array( $this, 'register_taxonomies' ), 5 );
	}

	public function register_taxonomies(): void {
		$category_caps = array(
			'manage_terms' => 'manage_rooster_lms_categories',
			'edit_terms'   => 'manage_rooster_lms_categories',
			'delete_terms' => 'manage_rooster_lms_categories',
			'assign_terms' => 'edit_rooster_courses',
		);

		register_taxonomy(
			self::COURSE_CATEGORY,
			array( PostTypes::COURSE ),
			array(
				'labels'            => array(
					'name'          => _x( 'Course categories', 'taxonomy general name', 'rooster-lms' ),
					'singular_name' => _x( 'Course category', 'taxonomy singular name', 'rooster-lms' ),
					'menu_name'     => _x( 'Categories', 'admin menu', 'rooster-lms' ),
					'add_new_item'  => __( 'Add new course category', 'rooster-lms' ),
					'edit_item'     => __( 'Edit course category', 'rooster-lms' ),
					'parent_item'   => __( 'Parent category', 'rooster-lms' ),
				),
				'hierarchical'      => true,
				'public'            => true,
				'show_in_rest'      => true,
				'show_admin_column' => true,
				'rewrite'           => array(
					'slug'         => Settings::base( 'category_base' ),
					'with_front'   => false,
					'hierarchical' => true,
				),
				'capabilities'      => $category_caps,
			)
		);

		register_taxonomy(
			self::LESSON_CATEGORY,
			array( PostTypes::LESSON ),
			array(
				'labels'            => array(
					'name'          => _x( 'Lesson categories', 'taxonomy general name', 'rooster-lms' ),
					'singular_name' => _x( 'Lesson category', 'taxonomy singular name', 'rooster-lms' ),
					'menu_name'     => __( 'Lesson categories', 'rooster-lms' ),
					'add_new_item'  => __( 'Add new lesson category', 'rooster-lms' ),
					'parent_item'   => __( 'Parent category', 'rooster-lms' ),
				),
				'hierarchical'      => true,
				'public'            => true,
				'show_in_rest'      => true,
				'show_admin_column' => true,
				'rewrite'           => array(
					'slug'         => Settings::base( 'lesson_category_base' ),
					'with_front'   => false,
					'hierarchical' => true,
				),
				'capabilities'      => array_merge( $category_caps, array( 'assign_terms' => 'edit_rooster_lessons' ) ),
			)
		);

		register_taxonomy(
			self::COURSE_TAG,
			array( PostTypes::COURSE ),
			array(
				'labels'       => array(
					'name'          => _x( 'Course tags', 'taxonomy general name', 'rooster-lms' ),
					'singular_name' => _x( 'Course tag', 'taxonomy singular name', 'rooster-lms' ),
					'menu_name'     => __( 'Tags', 'rooster-lms' ),
					'add_new_item'  => __( 'Add new course tag', 'rooster-lms' ),
				),
				'hierarchical' => false,
				'public'       => true,
				'show_in_rest' => true,
				'rewrite'      => array(
					'slug'       => 'course-tag',
					'with_front' => false,
				),
				'capabilities' => $category_caps,
			)
		);
	}

	public static function all(): array {
		return array( self::COURSE_CATEGORY, self::LESSON_CATEGORY, self::COURSE_TAG );
	}
}
