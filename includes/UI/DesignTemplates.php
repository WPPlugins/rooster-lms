<?php

namespace RoosterLMS\UI;

defined( 'ABSPATH' ) || exit;

final class DesignTemplates {

	public static function archive( bool $category ): string {
		$template = $category ? 'taxonomy-rooster_course_category' : 'archive-rooster_course';
		$parts    = array(
			'breadcrumbs' => array( 'rooster-lms/breadcrumbs', array() ),
			'continue'    => array( 'rooster-lms/continue-learning', array( 'align' => 'full' ) ),
			'masthead'    => array( 'rooster-lms/catalogue-masthead', array() ),
		);
		if ( $category ) {
			$parts['subcategories'] = array(
				'rooster-lms/category-grid',
				array(
					'depth'        => 1,
					'headingLevel' => 2,
				),
			);
		} else {
			$parts['featured'] = array(
				'rooster-lms/course-grid',
				array(
					'perPage'          => 3,
					'columns'          => 3,
					'orderBy'          => 'featured',
					'leadCourse'       => true,
					'showLessonGroups' => true,
					'showPager'        => false,
					'showFilters'      => false,
					'showSort'         => false,
					'showSearch'       => false,
					'showViewSwitch'   => false,
					'showBadges'       => false,
					'showRating'       => false,
					'showWishlist'     => false,
					'showCategory'     => false,
					'showSummary'      => false,
					'showInstructor'   => true,
					'showHeading'      => true,
					'heading'          => __( 'From this term’s list', 'rooster-lms' ),
					'headingLevel'     => 3,
				),
			);
		}
		$parts['index'] = array(
			'rooster-lms/course-grid',
			array(
				'view'                 => 'list',
				'perPage'              => 24,
				'orderBy'              => $category ? 'category' : 'code',
				'includeSubcategories' => true,
				'showFilters'          => true,
				'filtersLayout'        => 'top',
				'filterGroups'         => array( 'category', 'levels', 'format', 'price', 'language', 'duration' ),
				'showSort'             => true,
				'showSearch'           => true,
				'showViewSwitch'       => true,
				'listDensity'          => 'detailed',
				'showBadges'           => true,
				'showLevels'           => true,
				'showInstructor'       => true,
				'showWishlist'         => true,
				'showProgress'         => true,
				'showHeading'          => true,
				'heading'              => __( 'Index of courses', 'rooster-lms' ),
				'headingLevel'         => 3,
			),
		);
		if ( ! $category ) {
			$parts['timetable'] = array(
				'rooster-lms/events',
				array(
					'view'         => 'list',
					'count'        => 5,
					'months'       => 1,
					'showFilters'  => false,
					'showPrice'    => true,
					'showPlaces'   => true,
					'ctaStyle'     => 'link',
					'showPager'    => false,
					'heading'      => __( 'Timetable of live sessions', 'rooster-lms' ),
					'headingLevel' => 2,
				),
			);
			$parts['path']      = array( 'rooster-lms/learning-path', array() );
		}
		$parts['teachers'] = array(
			'rooster-lms/persons',
			array(
				'source'        => $category ? 'context' : 'all',
				'perPage'       => 4,
				'columns'       => 4,
				'columnsTablet' => 2,
				'columnsPhone'  => 1,
				'photoShape'    => 'square',
				'photoRatio'    => '4:5',
				'textAlign'     => 'start',
				'cardStyle'     => 'flat',
				'showSummary'   => true,
				'showHeading'   => true,
				'heading'       => __( 'Teachers', 'rooster-lms' ),
				'headingLevel'  => 2,
			),
		);
		$blocks            = array();
		foreach ( $parts as $slot => $part ) {
			$blocks[ $slot ] = self::block( $part[0], self::attributes( $part[1], $part[0], $slot, $template ) );
		}
		return self::page( $category ? 'rooster-lms-template-course-category' : 'rooster-lms-template-archive', implode( "\n\n", self::blocks( $blocks, $template ) ) );
	}

	public static function blocks( array $blocks, string $template ): array {
		$after = apply_filters( 'rooster_lms_design_blocks', array(), Design::template( $template ), $template );
		$after = is_array( $after ) ? $after : array();
		$out   = array();
		foreach ( $blocks as $slot => $markup ) {
			$out[] = $markup;
			if ( isset( $after[ $slot ] ) && is_string( $after[ $slot ] ) && '' !== trim( $after[ $slot ] ) ) {
				$out[] = trim( $after[ $slot ] );
			}
		}
		return $out;
	}

	public static function attributes( array $attrs, string $name, string $slot, string $template ): array {
		$out = apply_filters( 'rooster_lms_design_block_attributes', $attrs, $name, $slot, Design::template( $template ), $template );
		return is_array( $out ) ? $out : $attrs;
	}

	public static function block( string $name, array $attrs = array() ): string {
		return '<!-- wp:' . $name . ( array() === $attrs ? '' : ' ' . serialize_block_attributes( $attrs ) ) . ' /-->';
	}

	private static function page( string $class, string $blocks ): string {
		$classes = 'rooster-lms-template ' . $class . ' is-design-prospectus';
		$group   = array(
			'tagName'   => 'main',
			'align'     => 'full',
			'className' => $classes,
			'layout'    => array(
				'type'        => 'constrained',
				'contentSize' => 'var(--wp--style--global--wide-size)',
			),
		);
		return self::block(
			'template-part',
			array(
				'slug'    => 'header',
				'area'    => 'header',
				'tagName' => 'header',
			)
		) . "\n\n"
			. '<!-- wp:group ' . serialize_block_attributes( $group ) . ' -->' . "\n"
			. '<main class="wp-block-group alignfull ' . esc_attr( $classes ) . '">' . "\n"
			. $blocks . "\n"
			. '</main>' . "\n" . '<!-- /wp:group -->' . "\n\n"
			. self::block(
				'template-part',
				array(
					'slug'    => 'footer',
					'area'    => 'footer',
					'tagName' => 'footer',
				)
			) . "\n";
	}
}
