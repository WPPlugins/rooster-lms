<?php

namespace RoosterLMS\Import\MasterStudy;

defined( 'ABSPATH' ) || exit;

final class ElementorMap {

	public const DROP = 'drop';

	public const PREFIXES = array( 'ms_lms_', 'stm_lms_', 'masterstudy_', 'stm_' );

	public const HTML = 'html';

	public static function defaults(): array {
		$field = static fn( string $field ): array => array(
			'target' => 'rooster-lms-course-field',
			'rule'   => 'field',
			'field'  => $field,
		);
		$drop  = static fn( string $reason ): array => array(
			'target' => self::HTML,
			'rule'   => self::DROP,
			'reason' => $reason,
		);
		return array(
			'ms_lms_courses_categories'            => array(
				'target' => 'rooster-lms-category-grid',
				'rule'   => 'categories',
			),
			'ms_lms_mega_menu'                     => array(
				'target' => 'rooster-lms-menu',
				'rule'   => 'nav_menu',
			),
			'ms_lms_icon_box'                      => array(
				'target' => 'icon-box',
				'rule'   => 'icon_box',
			),
			'ms_lms_courses_searchbox'             => array(
				'target' => 'rooster-lms-course-search',
				'rule'   => 'search',
			),
			'ms_lms_course_curriculum'             => array(
				'target' => 'rooster-lms-course-outline',
				'rule'   => 'course_post',
			),
			'stm_lms_pro_site_authorization_links' => array(
				'target' => 'rooster-lms-account-links',
				'rule'   => 'account_links',
			),
			'ms_lms_courses'                       => array(
				'target' => 'rooster-lms-course-grid',
				'rule'   => 'courses',
			),
			'stm_lms_courses_carousel'             => array(
				'target' => 'rooster-lms-course-grid',
				'rule'   => 'carousel',
			),
			'stm_lms_single_course_carousel'       => array(
				'target' => 'rooster-lms-course-grid',
				'rule'   => 'single_carousel',
			),
			'stm_lms_courses_grid'                 => array(
				'target' => 'rooster-lms-course-grid',
				'rule'   => 'legacy_grid',
			),
			'stm_lms_recent_courses'               => array(
				'target' => 'rooster-lms-course-grid',
				'rule'   => 'legacy_grid',
			),
			'stm_lms_courses_categories'           => array(
				'target' => 'rooster-lms-category-grid',
				'rule'   => 'legacy_categories',
			),
			'ms_lms_course_info'                   => $field( 'facts' ),
			'ms_lms_course_details'                => $field( 'facts' ),
			'ms_lms_course_buy_button'             => array(
				'target' => 'rooster-lms-enrol-button',
				'rule'   => 'course_post',
			),
			'masterstudy_lms_faq'                  => array(
				'target' => 'rooster-lms-faq',
				'rule'   => 'faq',
			),
			'stm_lms_pro_testimonials'             => array(
				'target' => 'testimonial',
				'rule'   => 'testimonials',
			),
			'ms_lms_course_title'                  => $field( 'title' ),
			'ms_lms_course_thumbnail'              => $field( 'image' ),
			'ms_lms_course_excerpt'                => $field( 'excerpt' ),
			'ms_lms_course_description'            => $field( 'content' ),
			'ms_lms_course_categories'             => $field( 'categories' ),
			'ms_lms_course_updated'                => $field( 'updated' ),
			'ms_lms_course_current_students'       => $field( 'learners' ),
			'ms_lms_course_popular_courses'        => array(
				'target' => 'rooster-lms-course-grid',
				'rule'   => 'popular',
			),
			'ms_lms_course_related_courses'        => array(
				'target' => 'rooster-lms-course-grid',
				'rule'   => 'related',
			),
			'ms_lms_course_enrolled'               => array(
				'target' => 'rooster-lms-progress-bar',
				'rule'   => 'course_post',
			),
			'ms_lms_blog'                          => array(
				'target' => 'wp-widget-recent-posts',
				'rule'   => 'blog',
			),
			'ms_lms_course_rating'                 => array(
				'target' => 'rooster-lms-course-reviews',
				'rule'   => 'rating',
			),
			'ms_lms_course_reviews'                => array(
				'target' => 'rooster-lms-course-reviews',
				'rule'   => 'reviews',
			),
			'ms_lms_mailchimp'                     => $drop( 'newsletter: use its own plugin' ),
			'ms_lms_course_faq'                    => array(
				'target' => 'rooster-lms-faq',
				'rule'   => 'course_faq',
			),
			'ms_lms_course_wishlist'               => $drop( 'no wishlist' ),
			'ms_lms_course_materials'              => array(
				'target' => 'rooster-lms-course-files',
				'rule'   => 'course_post',
			),
			'ms_lms_countdown'                     => array(
				'target' => 'rooster-lms-course-coming-soon',
				'rule'   => 'countdown',
			),
			'stm_membership_levels'                => $drop( 'memberships are not part of Rooster LMS' ),
			'ms_lms_instructors_grid'              => $drop( 'no instructor directory' ),
			'ms_lms_course_share_button'           => $drop( 'share buttons are an Elementor Pro widget' ),
		);
	}

	public static function map(): array {
		$map = apply_filters( 'rooster_lms_elementor_widget_map', self::defaults() );
		$out = array();
		foreach ( is_array( $map ) ? $map : array() as $type => $row ) {
			if ( is_string( $type ) && is_array( $row ) && is_string( $row['target'] ?? null ) && is_string( $row['rule'] ?? null ) && '' !== $row['target'] ) {
				$out[ $type ] = array_filter( $row, 'is_string' );
			}
		}
		return $out;
	}

	public static function is_masterstudy( string $type ): bool {
		foreach ( self::PREFIXES as $prefix ) {
			if ( str_starts_with( $type, $prefix ) ) {
				return true;
			}
		}
		return false;
	}
}
