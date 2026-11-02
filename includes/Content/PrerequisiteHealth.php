<?php

namespace RoosterLMS\Content;

use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;

defined( 'ABSPATH' ) || exit;

final class PrerequisiteHealth {

	public const TEST = 'rooster_lms_prerequisite_cycles';

	private const LISTED = 10;

	public function register(): void {
		add_filter( 'site_status_tests', array( $this, 'tests' ) );
	}

	public function tests( $tests ) {
		if ( ! is_array( $tests ) ) {
			return $tests;
		}
		$tests['direct'][ self::TEST ] = array(
			'label' => __( 'Prerequisite cycles', 'rooster-lms' ),
			'test'  => array( $this, 'run' ),
		);
		return $tests;
	}

	public function run(): array {
		$paths  = Services::prerequisite_paths();
		$cycles = $paths->cycles();
		$badge  = array(
			'label' => __( 'Rooster LMS', 'rooster-lms' ),
			'color' => 'blue',
		);
		if ( array() === $cycles ) {
			return array(
				'label'       => __( 'No prerequisite cycles', 'rooster-lms' ),
				'status'      => 'good',
				'badge'       => $badge,
				'description' => '<p>' . esc_html__( 'No course requires itself through its prerequisites.', 'rooster-lms' ) . '</p>',
				'actions'     => '',
				'test'        => self::TEST,
			);
		}
		$listed = array_slice( $cycles, 0, self::LISTED );
		$walks  = array();
		$ids    = array();
		foreach ( $listed as $component ) {
			$walk    = $paths->cycle_through( $component[0] );
			$walk    = array() !== $walk ? $walk : array_merge( $component, array( $component[0] ) );
			$walks[] = $walk;
			$ids     = array_merge( $ids, $walk );
		}
		$titles = Services::posts()->titles( ObjectType::COURSE, $ids, Switcher::current() );
		$items  = '';
		foreach ( $walks as $walk ) {
			$parts = array();
			foreach ( $walk as $id ) {
				$parts[] = self::course_html( $titles[ $id ] ?? array(), $id );
			}
			$items .= '<li>' . implode( ' &rarr; ', $parts ) . '</li>';
		}
		$more = count( $cycles ) > self::LISTED
			/* translators: %s: number of further cycles not listed. */
			? '<p>' . esc_html( sprintf( _n( 'And %s more cycle.', 'And %s more cycles.', count( $cycles ) - self::LISTED, 'rooster-lms' ), number_format_i18n( count( $cycles ) - self::LISTED ) ) ) . '</p>'
			: '';
		$badge['color'] = 'red';
		return array(
			'label'       => __( 'Some courses require each other', 'rooster-lms' ),
			'status'      => 'critical',
			'badge'       => $badge,
			'description' => '<p>' . esc_html__( 'These courses are prerequisites of each other, so learners can never unlock them:', 'rooster-lms' ) . '</p><ul>' . $items . '</ul>' . $more,
			'actions'     => '<p>' . esc_html__( 'Remove one prerequisite of each cycle in its course box.', 'rooster-lms' ) . '</p>',
			'test'        => self::TEST,
		);
	}

	private static function course_html( array $row, int $id ): string {
		/* translators: %d: course ID. */
		$title   = (string) ( $row['title'] ?? sprintf( __( 'Unavailable course #%d', 'rooster-lms' ), $id ) );
		$post_id = (int) ( $row['post_id'] ?? 0 );
		$link    = $post_id > 0 && current_user_can( 'edit_post', $post_id ) ? get_edit_post_link( $post_id, 'raw' ) : '';
		return is_string( $link ) && '' !== $link
			? '<a href="' . esc_url( $link ) . '">' . esc_html( $title ) . '</a>'
			: esc_html( $title );
	}
}
