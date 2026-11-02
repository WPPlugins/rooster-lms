<?php

namespace RoosterLMS\Ledger;

defined( 'ABSPATH' ) || exit;

final class UnitStatsHealth {

	public const TEST = 'rooster_lms_unit_statistics';

	public function register(): void {
		add_filter( 'site_status_tests', array( $this, 'tests' ) );
	}

	public function tests( $tests ) {
		if ( ! is_array( $tests ) ) {
			return $tests;
		}
		$tests['direct'][ self::TEST ] = array(
			'label' => __( 'Organisation statistics', 'rooster-lms' ),
			'test'  => array( $this, 'run' ),
		);
		return $tests;
	}

	public function run(): array {
		$summary = UnitStats::summary();
		$badge   = array(
			'label' => __( 'Rooster LMS', 'rooster-lms' ),
			'color' => 'blue',
		);
		$notes   = '';
		if ( $summary['unfilled'] > 0 ) {
			/* translators: %s: number of organisations. */
			$notes .= '<p>' . esc_html( sprintf( _n( '%s organisation has no stored statistics yet: its reports are counted live until a background task fills them, usually within minutes of an update.', '%s organisations have no stored statistics yet: their reports are counted live until a background task fills them, usually within minutes of an update.', $summary['unfilled'], 'rooster-lms' ), number_format_i18n( $summary['unfilled'] ) ) ) . '</p>';
		}
		if ( array() === $summary['mismatched'] ) {
			return array(
				'label'       => __( 'Organisation statistics are in step', 'rooster-lms' ),
				'status'      => 0 === $summary['unfilled'] ? 'good' : 'recommended',
				'badge'       => $badge,
				'description' => '<p>' . esc_html__( 'The stored per-unit statistics matched a full recount at the last nightly check.', 'rooster-lms' ) . '</p>' . $notes,
				'actions'     => '',
				'test'        => self::TEST,
			);
		}
		$items = '';
		foreach ( $summary['mismatched'] as $org_id => $rows ) {
			/* translators: 1: organisation ID, 2: number of statistics rows repaired. */
			$items .= '<li>' . esc_html( sprintf( _n( 'Organisation #%1$d: %2$s row repaired', 'Organisation #%1$d: %2$s rows repaired', $rows, 'rooster-lms' ), $org_id, number_format_i18n( $rows ) ) ) . '</li>';
		}
		$badge['color'] = 'orange';
		return array(
			'label'       => __( 'Organisation statistics were repaired', 'rooster-lms' ),
			'status'      => 'recommended',
			'badge'       => $badge,
			'description' => '<p>' . esc_html__( 'The last nightly check found stored per-unit statistics that differed from a full recount and repaired them:', 'rooster-lms' ) . '</p><ul>' . $items . '</ul>' . $notes,
			'actions'     => '<p>' . esc_html__( 'A repair means a write path changed the data without updating the statistics. Please report it with the organisation IDs above.', 'rooster-lms' ) . '</p>',
			'test'        => self::TEST,
		);
	}
}
