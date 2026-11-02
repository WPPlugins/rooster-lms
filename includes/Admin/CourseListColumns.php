<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Domain\Services;
use RoosterLMS\Live\Visibility;

defined( 'ABSPATH' ) || exit;

final class CourseListColumns {

	public const COLUMN = 'rooster_lms_visibility';

	public function register(): void {
		add_filter( 'manage_' . PostTypes::COURSE . '_posts_columns', array( $this, 'columns' ) );
		add_action( 'manage_' . PostTypes::COURSE . '_posts_custom_column', array( $this, 'column' ), 10, 2 );
		add_filter( 'the_posts', array( $this, 'prime' ), 10, 2 );
		add_action( 'restrict_manage_posts', array( $this, 'filters' ), 10, 1 );
	}

	public function columns( $columns ) {
		if ( ! is_array( $columns ) ) {
			return $columns;
		}
		$out = array();
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'title' === $key ) {
				$out[ self::COLUMN ] = __( 'Visibility', 'rooster-lms' );
			}
		}
		if ( ! isset( $out[ self::COLUMN ] ) ) {
			$out[ self::COLUMN ] = __( 'Visibility', 'rooster-lms' );
		}
		return $out;
	}

	public function column( $column, $post_id ): void {
		if ( self::COLUMN !== $column ) {
			return;
		}
		$repo      = Services::course_repo();
		$course_id = $repo->id_for_post( (int) $post_id );
		$course    = $course_id > 0 ? $repo->get( $course_id ) : null;
		if ( null === $course ) {
			echo '<span aria-hidden="true">&#8212;</span><span class="screen-reader-text">' . esc_html__( 'Not set', 'rooster-lms' ) . '</span>';
			return;
		}
		$labels = self::labels();
		printf(
			'<span class="rooster-lms-visibility rooster-lms-visibility-%1$s">%2$s</span>',
			esc_attr( $course->visibility->slug() ),
			esc_html( $labels[ $course->visibility->value ] ?? '' )
		);
	}

	private static function labels(): array {
		$out = array();
		foreach ( CurriculumMetaBox::visibility_labels() as $value => $label ) {
			$colon         = mb_strpos( $label, ':' );
			$out[ $value ] = false === $colon ? $label : mb_substr( $label, 0, $colon );
		}
		return $out;
	}

	public function prime( $posts, $query = null ) {
		if ( ! is_admin() || ! is_array( $posts ) || array() === $posts || ! $query instanceof \WP_Query || ! $query->is_main_query() ) {
			return $posts;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || 'edit' !== $screen->base || PostTypes::COURSE !== $screen->post_type ) {
			return $posts;
		}
		self::prime_posts( $posts );
		return $posts;
	}

	public static function prime_posts( array $posts ): void {
		$ids = array();
		foreach ( $posts as $post ) {
			$id = $post instanceof \WP_Post ? (int) $post->ID : ( is_numeric( $post ) ? (int) $post : 0 );
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}
		if ( array() === $ids ) {
			return;
		}
		$repo = Services::course_repo();
		$repo->get_many( array_values( $repo->ids_for_posts( $ids ) ) );
	}

	public function filters( $post_type ): void {
		$taxonomy = match ( $post_type ) {
			PostTypes::COURSE => CategoryTaxonomy::COURSE,
			PostTypes::LESSON => CategoryTaxonomy::LESSON,
			default => null,
		};
		if ( null === $taxonomy ) {
			return;
		}
		$object = get_taxonomy( $taxonomy->taxonomy() );
		if ( ! $object instanceof \WP_Taxonomy ) {
			return;
		}
		$name = $taxonomy->taxonomy();
		printf(
			'<label class="screen-reader-text" for="%1$s">%2$s</label>',
			esc_attr( 'rooster-lms-filter-' . $taxonomy->slug() ),
			esc_html( CategoryTaxonomy::COURSE === $taxonomy ? __( 'Filter by course category', 'rooster-lms' ) : __( 'Filter by lesson category', 'rooster-lms' ) )
		);
		wp_dropdown_categories(
			array(
				'taxonomy'        => $name,
				'hierarchical'    => true,
				'value_field'     => 'slug',
				'name'            => $name,
				'id'              => 'rooster-lms-filter-' . $taxonomy->slug(),
				'selected'        => Request::slug( $name ),
				'show_option_all' => CategoryTaxonomy::COURSE === $taxonomy ? __( 'All course categories', 'rooster-lms' ) : __( 'All lesson categories', 'rooster-lms' ),
				'hide_empty'      => false,
				'hide_if_empty'   => true,
				'orderby'         => 'name',
			)
		);
	}
}
