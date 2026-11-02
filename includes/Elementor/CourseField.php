<?php

namespace RoosterLMS\Elementor;

use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\Taxonomies;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\Routing\RouteContext;

defined( 'ABSPATH' ) || exit;

final class CourseField {

	public static function options(): array {
		return array(
			'title'      => __( 'Title', 'rooster-lms' ),
			'image'      => __( 'Featured image', 'rooster-lms' ),
			'excerpt'    => __( 'Excerpt', 'rooster-lms' ),
			'content'    => __( 'Description', 'rooster-lms' ),
			'categories' => __( 'Categories', 'rooster-lms' ),
			'updated'    => __( 'Last updated', 'rooster-lms' ),
			'learners'   => __( 'Learners', 'rooster-lms' ),
			'facts'      => __( 'Facts (lessons, quizzes, learners, last update)', 'rooster-lms' ),
		);
	}

	public static function post( int $post_id ): ?\WP_Post {
		if ( $post_id <= 0 ) {
			$current = get_post();
			if ( $current instanceof \WP_Post && PostTypes::COURSE === $current->post_type ) {
				return $current;
			}
			$course = RouteContext::course_id();
			if ( $course > 0 ) {
				$post_id = (int) ( Services::posts()->for_objects( \RoosterLMS\Content\ObjectType::COURSE, array( $course ) )[ $course ] ?? 0 );
			}
		}
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		return $post instanceof \WP_Post && PostTypes::COURSE === $post->post_type && is_post_publicly_viewable( $post ) ? $post : null;
	}

	public static function render( array $settings ): string {
		$field = isset( $settings['field'] ) && is_string( $settings['field'] ) && isset( self::options()[ $settings['field'] ] ) ? $settings['field'] : 'title';
		$post  = self::post( isset( $settings['course'] ) && is_numeric( $settings['course'] ) ? (int) $settings['course'] : 0 );
		if ( null === $post ) {
			return '';
		}
		$html = '';
		switch ( $field ) {
			case 'title':
				$html = '<h2 class="rooster-lms-course-field__title">' . esc_html( get_the_title( $post ) ) . '</h2>';
				break;
			case 'image':
				$html = (string) get_the_post_thumbnail( $post, 'large', array( 'class' => 'rooster-lms-course-field__image' ) );
				break;
			case 'excerpt':
				$html = '<p class="rooster-lms-course-field__excerpt">' . esc_html( (string) get_the_excerpt( $post ) ) . '</p>';
				break;
			case 'content':
				$html = '<div class="rooster-lms-course-field__content">' . wp_kses_post( (string) apply_filters( 'the_content', (string) $post->post_content ) ) . '</div>'; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
				break;
			case 'categories':
				$list = get_the_term_list( $post->ID, Taxonomies::COURSE_CATEGORY, '', ', ' );
				$html = is_string( $list ) ? '<p class="rooster-lms-course-field__categories">' . wp_kses_post( $list ) . '</p>' : '';
				break;
			case 'updated':
				$html = '<p class="rooster-lms-course-field__updated">' . esc_html( sprintf( /* translators: %s: a date. */ __( 'Last updated: %s', 'rooster-lms' ), (string) get_the_modified_date( '', $post ) ) ) . '</p>';
				break;
			case 'learners':
				$html = '<p class="rooster-lms-course-field__learners">' . esc_html( \RoosterLMS\Blocks\Markup::learners_text( self::learners( $post ) ) ) . '</p>';
				break;
			default:
				$html = self::facts( $post );
		}
		if ( '' === $html ) {
			return '';
		}
		return '<div class="rooster-lms rooster-lms-course-field rooster-lms-course-field--' . esc_attr( $field ) . '">' . $html . '</div>';
	}

	private static function facts( \WP_Post $post ): string {
		$course = Services::courses()->resolve_post( (int) $post->ID );
		$types  = array();
		if ( $course > 0 ) {
			foreach ( Db::rows( 'SELECT u.unit_type AS type, COUNT(*) AS n FROM %i i JOIN %i u ON u.id = i.unit_id AND u.state = 1 WHERE i.course_id = %d AND i.state = 1 GROUP BY u.unit_type', Db::table( 'items' ), Db::table( 'units' ), $course ) as $row ) {
				$types[ (int) $row['type'] ] = (int) $row['n'];
			}
		}
		$lessons = $types[ \RoosterLMS\Content\UnitType::LESSON->value ] ?? 0;
		$quizzes = $types[ \RoosterLMS\Content\UnitType::QUIZ->value ] ?? 0;
		$items   = array(
			/* translators: %s: number of lessons. */
			sprintf( _n( '%s lesson', '%s lessons', $lessons, 'rooster-lms' ), Format::number( $lessons ) ),
			/* translators: %s: number of quizzes. */
			sprintf( _n( '%s quiz', '%s quizzes', $quizzes, 'rooster-lms' ), Format::number( $quizzes ) ),
			\RoosterLMS\Blocks\Markup::learners_text( self::learners( $post ) ),
			/* translators: %s: a date. */
			sprintf( __( 'Last updated: %s', 'rooster-lms' ), (string) get_the_modified_date( '', $post ) ),
		);
		$html    = '';
		foreach ( $items as $item ) {
			$html .= '<li>' . esc_html( $item ) . '</li>';
		}
		return '<ul class="rooster-lms-course-field__facts">' . $html . '</ul>';
	}

	private static function learners( \WP_Post $post ): int {
		$course = Services::courses()->resolve_post( (int) $post->ID );
		if ( $course <= 0 ) {
			return 0;
		}
		return (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE course_id = %d AND status = %d', Db::table( 'enrolments' ), $course, \RoosterLMS\Enrolment\EnrolmentStatus::ACTIVE->value );
	}
}
