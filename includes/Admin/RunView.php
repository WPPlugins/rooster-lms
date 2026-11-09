<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\Import\PreviewLabels;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Jobs\RunControl;
use RoosterLMS\Jobs\RunStatus;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class RunView {

	public const ACTIONS = array(
		'rooster_lms_run_control' => 'control',
	);

	private const PAGES = array(
		AdminModule::BULK_SLUG         => AdminModule::ORGS_CAP,
		AdminModule::IMPORT_SLUG       => AdminModule::IMPORT_CAP,
		AdminModule::REGRADE_SLUG      => QuizScreens::CAP,
		AdminModule::REEVALUATE_SLUG   => QuizScreens::CAP,
		AdminModule::CERTIFICATES_SLUG => AdminModule::ORGS_CAP,
		AdminModule::PRIVACY_SLUG      => AdminModule::SETTINGS_CAP,
		AdminModule::RELEASE_SLUG      => QuizScreens::CAP,
		AdminModule::ORGS_SLUG         => AdminModule::ORGS_CAP,
	);

	private const BACK_ARGS = array( 'quiz', 'course', 'item', 'org', 'cohort' );

	private const TOTALS_MAX = 60;

	public static function status_label( RunStatus $status ): string {
		return match ( $status ) {
			RunStatus::QUEUED => __( 'Waiting to start', 'rooster-lms' ),
			RunStatus::RUNNING => __( 'Running', 'rooster-lms' ),
			RunStatus::DONE => __( 'Done', 'rooster-lms' ),
			RunStatus::PAUSED => __( 'Paused', 'rooster-lms' ),
			RunStatus::FAILED => __( 'Failed', 'rooster-lms' ),
			RunStatus::UNDONE => __( 'Undone', 'rooster-lms' ),
			RunStatus::CANCELLED => __( 'Cancelled', 'rooster-lms' ),
		};
	}

	public static function label( Run $run ): string {
		return $run->ended_with_errors() ? __( 'Finished with errors', 'rooster-lms' ) : self::status_label( $run->status );
	}

	public static function errors_notice( Run $run ): string {
		if ( ! $run->ended_with_errors() ) {
			return '';
		}
		return Ui::notice(
			sprintf(
				/* translators: %s: number of items. */
				_n( 'The run went to the end, but %s item could not be done. What it did stays done.', 'The run went to the end, but %s items could not be done. What it did stays done.', $run->errors(), 'rooster-lms' ),
				Format::number( $run->errors() )
			),
			'warning'
		);
	}

	public static function html( Run $run, string $slug, array $back = array() ): string {
		$final = $run->status->is_final();
		$html  = sprintf(
			'<div class="rooster-lms-run" data-rooster-lms-run="%1$d" data-url="%2$s" data-nonce="%3$s" data-status="%4$s" data-totals="%5$s" data-final="%6$s">',
			(int) $run->id,
			esc_url( rest_url( 'rooster-lms/v1/runs/' . $run->id ) ),
			esc_attr( wp_create_nonce( 'wp_rest' ) ),
			esc_attr( $run->status->slug() ),
			esc_attr( (string) wp_json_encode( $run->totals ) ),
			$final ? '1' : '0'
		);
		$rows  = array(
			__( 'Run', 'rooster-lms' )      => '#' . $run->id,
			__( 'Kind', 'rooster-lms' )     => $run->kind,
			__( 'Status', 'rooster-lms' )   => self::label( $run ),
			__( 'Started', 'rooster-lms' )  => null === $run->started_at ? '—' : Format::datetime( $run->started_at ),
			__( 'Finished', 'rooster-lms' ) => null === $run->finished_at ? '—' : Format::datetime( $run->finished_at ),
		);
		$body  = '';
		foreach ( $rows as $label => $value ) {
			$body .= '<tr><th scope="row">' . esc_html( $label ) . '</th><td' . ( __( 'Status', 'rooster-lms' ) === $label ? ' data-rooster-lms-run-status' : '' ) . '>' . esc_html( $value ) . '</td></tr>';
		}
		$html .= DataTable::bare( self::heads(), $body, 'rooster-lms-run-table' );
		$html .= self::errors_notice( $run );

		$totals = self::flatten( array_diff_key( $run->totals, array( Run::ERRORS => true ) ) );
		if ( array() !== $totals ) {
			$body   = '';
			$import = str_starts_with( $run->handler_kind(), 'import' );
			foreach ( $totals as $key => $value ) {
				$body .= $import
					? '<tr><th scope="row" title="' . esc_attr( $key ) . '">' . esc_html( PreviewLabels::total( $key ) ) . '</th><td>' . esc_html( $value ) . '</td></tr>'
					: '<tr><th scope="row"><code>' . esc_html( $key ) . '</code></th><td>' . esc_html( $value ) . '</td></tr>';
			}
			$html .= '<h3>' . esc_html__( 'Counts', 'rooster-lms' ) . '</h3>' . DataTable::bare( self::heads(), $body, 'rooster-lms-run-totals' );
		}
		if ( ! $final ) {
			$html .= '<p class="description" data-rooster-lms-run-note>' . esc_html__( 'This page updates itself while the run is in progress.', 'rooster-lms' ) . '</p>';
			$html .= '<p>';
			if ( RunStatus::PAUSED === $run->status ) {
				$html .= self::button( $run, $slug, 'resume', __( 'Resume', 'rooster-lms' ), '', $back );
			} elseif ( RunControl::NONE === $run->control ) {
				$html .= self::button( $run, $slug, 'pause', __( 'Pause', 'rooster-lms' ), '', $back );
			}
			$html .= ' ' . self::button( $run, $slug, 'cancel', __( 'Cancel the run', 'rooster-lms' ), __( 'Stop this run? What it has done so far stays done.', 'rooster-lms' ), $back );
			$html .= '</p>';
		}
		return $html . '</div>';
	}

	private static function heads(): array {
		return array(
			new Column( 'field', __( 'Field', 'rooster-lms' ), false, 'start', false, true, false, true ),
			new Column( 'value', __( 'Value', 'rooster-lms' ), false, 'start', false, true, false, true ),
		);
	}

	public static function flatten( array $totals, string $prefix = '' ): array {
		$out = array();
		foreach ( $totals as $key => $value ) {
			$name = '' === $prefix ? (string) $key : $prefix . '.' . $key;
			if ( is_array( $value ) ) {
				$out = array_merge( $out, self::flatten( $value, $name ) );
			} elseif ( is_int( $value ) || is_float( $value ) ) {
				$out[ $name ] = Format::number( (int) $value );
			} elseif ( is_bool( $value ) ) {
				$out[ $name ] = $value ? '1' : '0';
			} elseif ( is_string( $value ) && strlen( $value ) <= 64 ) {
				$out[ $name ] = $value;
			}
			if ( count( $out ) >= self::TOTALS_MAX ) {
				return array_slice( $out, 0, self::TOTALS_MAX, true );
			}
		}
		return $out;
	}

	private static function button( Run $run, string $slug, string $control, string $label, string $confirm, array $back = array() ): string {
		$extra = array(
			'control' => $control,
			'back'    => $slug,
		);
		foreach ( self::BACK_ARGS as $arg ) {
			if ( isset( $back[ $arg ] ) && (int) $back[ $arg ] > 0 ) {
				$extra[ 'back_' . $arg ] = (int) $back[ $arg ];
			}
		}
		$html  = AdminPost::form( 'rooster_lms_run_control', $run->id, $extra, 'rooster-lms-inline-form' );
		$html .= '<button type="submit" class="button"' . ( '' !== $confirm ? ' data-rooster-lms-confirm="' . esc_attr( $confirm ) . '"' : '' ) . '>' . esc_html( $label ) . '</button>';
		return $html . '</form>';
	}

	public function control(): void {
		$id   = AdminPost::verify( 'rooster_lms_run_control', 'read' );
		$back = Request::posted_key( 'back' );
		$back = isset( self::PAGES[ $back ] ) ? $back : AdminModule::BULK_SLUG;
		AdminPost::require_cap( self::PAGES[ $back ] );
		$raw  = Request::posted_key( 'control' );
		$what = match ( $raw ) {
			'pause' => RunControl::PAUSE,
			'cancel' => RunControl::CANCEL,
			default => RunControl::NONE,
		};
		$result = AdminPost::attempt(
			static function () use ( $id, $what ): string {
				Services::runs()->control( $id, $what, AdminPost::actor() );
				return match ( $what ) {
					RunControl::PAUSE => 'run_paused',
					RunControl::CANCEL => 'run_cancelled',
					RunControl::NONE => 'run_resumed',
				};
			}
		);
		$args   = array( 'run' => $id );
		foreach ( self::BACK_ARGS as $arg ) {
			$value = Request::posted_int( 'back_' . $arg );
			if ( $value > 0 ) {
				$args[ $arg ] = $value;
			}
		}
		AdminPost::redirect( AdminModule::page_url( $back, $args ), $result[0] );
	}
}
