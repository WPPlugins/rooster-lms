<?php

namespace RoosterLMS\Content;

use RoosterLMS\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class PostTypes {

	public const COURSE = 'rooster_course';
	public const LESSON = 'rooster_lesson';
	public const QUIZ   = 'rooster_quiz';

	public const CERTIFICATE_TPL = 'rooster_cert_tpl';

	public function register(): void {
		add_action( 'init', array( $this, 'register_post_types' ), 5 );
	}

	public function register_post_types(): void {
		$course_base = Settings::base( 'course_base' );

		register_post_type(
			self::COURSE,
			array(
				'labels'           => array(
					'name'               => _x( 'Courses', 'post type general name', 'rooster-lms' ),
					'singular_name'      => _x( 'Course', 'post type singular name', 'rooster-lms' ),
					'add_new'            => __( 'Add new course', 'rooster-lms' ),
					'add_new_item'       => __( 'Add new course', 'rooster-lms' ),
					'new_item'           => __( 'New course', 'rooster-lms' ),
					'edit_item'          => __( 'Edit course', 'rooster-lms' ),
					'view_item'          => __( 'View course', 'rooster-lms' ),
					'search_items'       => __( 'Search courses', 'rooster-lms' ),
					'not_found'          => __( 'No courses found.', 'rooster-lms' ),
					'not_found_in_trash' => __( 'No courses found in the bin.', 'rooster-lms' ),
					'all_items'          => _x( 'Courses', 'admin menu', 'rooster-lms' ),
					'menu_name'          => __( 'Rooster LMS', 'rooster-lms' ),
				),
				'public'           => true,
				'show_in_rest'     => true,
				'has_archive'      => $course_base,
				'rewrite'          => array(
					'slug'       => $course_base,
					'with_front' => false,
				),
				'menu_icon'        => 'dashicons-welcome-learn-more',
				'menu_position'    => 25,
				'supports'         => array( 'title', 'editor', 'excerpt', 'thumbnail', 'revisions', 'author' ),
				'capability_type'  => array( 'rooster_course', 'rooster_courses' ),
				'capabilities'     => array( 'create_posts' => \RoosterLMS\Core\InstructorCaps::CREATE_COURSES ),
				'map_meta_cap'     => true,
				'delete_with_user' => false,
			)
		);

		register_post_type(
			self::LESSON,
			array(
				'labels'           => array(
					'name'          => _x( 'Lessons', 'post type general name', 'rooster-lms' ),
					'singular_name' => _x( 'Lesson', 'post type singular name', 'rooster-lms' ),
					'add_new'       => __( 'Add new lesson', 'rooster-lms' ),
					'add_new_item'  => __( 'Add new lesson', 'rooster-lms' ),
					'new_item'      => __( 'New lesson', 'rooster-lms' ),
					'edit_item'     => __( 'Edit lesson', 'rooster-lms' ),
					'all_items'     => __( 'Lessons', 'rooster-lms' ),
					'not_found'     => __( 'No lessons found.', 'rooster-lms' ),
				),
				'public'           => true,
				'show_in_rest'     => true,
				'show_in_menu'     => 'edit.php?post_type=' . self::COURSE,
				'has_archive'      => false,
				'rewrite'          => array(
					'slug'       => 'lesson',
					'with_front' => false,
				),
				'supports'         => array( 'title', 'editor', 'excerpt', 'thumbnail', 'revisions', 'author' ),
				'capability_type'  => array( 'rooster_lesson', 'rooster_lessons' ),
				'map_meta_cap'     => true,
				'delete_with_user' => false,
			)
		);

		register_post_type(
			self::QUIZ,
			array(
				'labels'              => array(
					'name'          => _x( 'Quizzes', 'post type general name', 'rooster-lms' ),
					'singular_name' => _x( 'Quiz', 'post type singular name', 'rooster-lms' ),
					'add_new'       => __( 'Add new quiz', 'rooster-lms' ),
					'add_new_item'  => __( 'Add new quiz', 'rooster-lms' ),
					'new_item'      => __( 'New quiz', 'rooster-lms' ),
					'edit_item'     => __( 'Edit quiz', 'rooster-lms' ),
					'all_items'     => _x( 'Quizzes', 'admin menu', 'rooster-lms' ),
					'not_found'     => __( 'No quizzes found.', 'rooster-lms' ),
				),
				'public'              => true,
				'exclude_from_search' => true,
				'show_in_rest'        => true,
				'show_ui'             => true,
				'show_in_menu'        => false,
				'has_archive'         => false,
				'rewrite'             => array(
					'slug'       => 'quiz',
					'with_front' => false,
				),
				'supports'            => array( 'title', 'editor', 'revisions', 'author' ),
				'capability_type'     => array( 'rooster_quiz', 'rooster_quizzes' ),
				'map_meta_cap'        => true,
				'delete_with_user'    => false,
			)
		);

		register_post_type(
			self::CERTIFICATE_TPL,
			array(
				'labels'              => array(
					'name'          => _x( 'Certificate templates', 'post type general name', 'rooster-lms' ),
					'singular_name' => _x( 'Certificate template', 'post type singular name', 'rooster-lms' ),
					'add_new'       => __( 'Add new certificate template', 'rooster-lms' ),
					'add_new_item'  => __( 'Add new certificate template', 'rooster-lms' ),
					'new_item'      => __( 'New certificate template', 'rooster-lms' ),
					'edit_item'     => __( 'Edit certificate template', 'rooster-lms' ),
					'all_items'     => __( 'Certificate templates', 'rooster-lms' ),
					'not_found'     => __( 'No certificate templates found.', 'rooster-lms' ),
				),
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => true,
				'show_in_menu'        => false,
				'show_in_nav_menus'   => false,
				'show_in_rest'        => true,
				'has_archive'         => false,
				'rewrite'             => false,
				'query_var'           => false,
				'supports'            => array( 'title', 'editor', 'revisions' ),
				'capability_type'     => array( 'rooster_certificate_tpl', 'rooster_certificate_tpls' ),
				'map_meta_cap'        => true,
				'delete_with_user'    => false,
			)
		);
	}

	public static function all(): array {
		return array( self::COURSE, self::LESSON, self::QUIZ );
	}
}
