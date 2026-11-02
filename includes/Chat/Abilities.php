<?php

namespace RoosterLMS\Chat;

use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\DomainError;

defined( 'ABSPATH' ) || exit;

final class Abilities {

	public const CATEGORY = 'rooster-lms';

	public const REPORTS = array(
		Insights\Overview::class,
		Insights\Enrolments::class,
		Insights\Learners::class,
		Insights\Learner::class,
		Insights\CourseCompletion::class,
		Insights\DropPoints::class,
		Insights\QuizResults::class,
		Insights\Certificates::class,
		Insights\LiveSessions::class,
		Insights\CatalogueHealth::class,
		Insights\Revenue::class,
		Insights\Organisations::class,
	);

	public static function register_category(): void {
		if ( function_exists( 'wp_register_ability_category' ) && ! wp_has_ability_category( self::CATEGORY ) ) {
			wp_register_ability_category(
				self::CATEGORY,
				array(
					'label'       => __( 'Rooster LMS', 'rooster-lms' ),
					'description' => __( 'Read-only reports on courses, learners, enrolments, completions, quizzes, certificates, live sessions, revenue and organisations; learners pseudonymised.', 'rooster-lms' ),
				)
			);
		}
	}

	public static function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		foreach ( self::REPORTS as $class ) {
			self::register_report( $class );
		}
	}

	public static function register_report( string $report ): void {
		$name = self::CATEGORY . '/' . $report::name();
		if ( wp_has_ability( $name ) ) {
			return;
		}
		wp_register_ability(
			$name,
			array(
				'label'               => $report::label(),
				'description'         => $report::description(),
				'category'            => self::CATEGORY,
				'input_schema'        => $report::input_schema(),
				'output_schema'       => array(
					'type'                 => 'object',
					'additionalProperties' => true,
				),
				'execute_callback'    => static fn( $input = null ) => self::run( $report, $input ),
				'permission_callback' => array( self::class, 'can_read' ),
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => true,
						'idempotent'  => true,
						'destructive' => false,
					),
					'show_in_rest' => true,
				),
			)
		);
	}

	public static function can_read(): bool {
		return current_user_can( 'manage_options' ) || current_user_can( 'rooster_lms_view_all_reports' );
	}

	public static function run( string $report, $input ) {
		try {
			return ( new $report() )->run( is_array( $input ) ? $input : array() );
		} catch ( DomainError | DbError $e ) {
			return new \WP_Error( 'rooster_lms_report_failed', $e->getMessage() );
		}
	}

	public static function tool_name( string $ability ): string {
		return str_replace( array( '/', '-' ), '_', $ability );
	}
}
