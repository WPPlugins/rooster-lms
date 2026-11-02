<?php

// phpcs:disable WordPress.WP.AlternativeFunctions -- streams to php://output, not the WordPress filesystem.

namespace RoosterLMS\Reports\Export;

use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\ApparentRoot;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\Registration\FieldDef;
use RoosterLMS\Orgs\Registration\FieldSet;
use RoosterLMS\Orgs\Registration\FieldValues;
use RoosterLMS\Orgs\StaffStatus;
use RoosterLMS\Reports\ReportQuery;
use RoosterLMS\Reports\ReportRow;
use RoosterLMS\Spreadsheet\CsvWriter;
use RoosterLMS\Spreadsheet\XlsxWriter;

defined( 'ABSPATH' ) || exit;

final class ReportExport {

	private const CHUNK = 200;

	public static function filename( int $org_id, ExportFormat $f ): string {
		$org  = Services::org_repo()->get( $org_id );
		$slug = null === $org ? (string) $org_id : $org->slug;
		if ( null !== $org && null !== ApparentRoot::org_label( $org->id ) ) {
			$slug = ApparentRoot::slug();
		}
		return sanitize_file_name( 'progress-' . $slug . '-' . gmdate( 'Y-m-d' ) . '.' . $f->value );
	}

	public function stream( OrgScope $scope, ReportQuery $q, ExportFormat $f, $out = null ): int {
		$scope->require_reports( $q->org_id );
		$report  = Services::org_report();
		$columns = self::columns( $q->org_id );
		$fields  = self::field_columns( $q->org_id, $q->lang );
		$fields  = array() !== $fields && self::fields_allowed( $scope, $q->org_id ) ? $fields : array();
		$columns = self::with_fields( $columns, $fields );
		$own     = null === $out;
		if ( $own ) {
			$out = fopen( 'php://output', 'wb' );
			if ( ! headers_sent() ) {
				$name = self::filename( $q->org_id, $f );
				nocache_headers();
				header( 'Content-Type: ' . $f->content_type() );
				header( 'Content-Disposition: attachment; filename="' . $name . '"' );
				header( 'X-Content-Type-Options: nosniff' );
			}
		}
		$xlsx  = ExportFormat::XLSX === $f ? new XlsxWriter( __( 'Progress', 'rooster-lms' ), array_values( $columns ) ) : null;
		$csv   = ExportFormat::CSV === $f ? new CsvWriter( $out, array_values( $columns ) ) : null;
		$after = null;
		$count = 0;
		$multi = isset( $columns['location'] ) && $scope->multi_unit( $q->org_id );
		do {
			$chunk = $report->learner_chunk( $scope, $q, $after, self::CHUNK );
			$held  = $multi ? self::chunk_units( $chunk['rows'] ) : array();
			$names = $this->names( $q->org_id, $chunk['rows'], $q->lang, $held );
			$values = array() === $fields || array() === $chunk['rows'] ? array() : FieldValues::read_current( $q->org_id, array_values( array_unique( array_map( static fn( ReportRow $r ): int => $r->user_id, $chunk['rows'] ) ) ) );
			foreach ( $chunk['rows'] as $row ) {
				$cells = $this->cells( $row, array_keys( $columns ), $names, $held[ $row->user_id ] ?? null, $fields, $values[ $row->user_id ] ?? array() );
				if ( null !== $xlsx ) {
					$xlsx->add_row( $cells );
				} else {
					$csv->add_row( $cells );
				}
				++$count;
			}
			$after = $chunk['next'];
			Services::posts()->forget();
		} while ( null !== $after );
		if ( null !== $xlsx ) {
			$xlsx->write_to( $out );
		}
		if ( $own ) {
			fclose( $out );
		}
		return $count;
	}

	public function stream_rows( string $kind, iterable $rows, ExportFormat $f, $out = null ): int {
		$own = null === $out;
		if ( $own ) {
			$out = fopen( 'php://output', 'wb' );
			if ( ! headers_sent() ) {
				nocache_headers();
				header( 'Content-Type: ' . $f->content_type() );
				header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $kind . '-' . gmdate( 'Y-m-d' ) . '.' . $f->value ) . '"' );
				header( 'X-Content-Type-Options: nosniff' );
			}
		}
		$xlsx  = null;
		$csv   = null;
		$keys  = null;
		$count = 0;
		foreach ( $rows as $row ) {
			$row = (array) $row;
			if ( null === $keys ) {
				$keys   = array_keys( $row );
				$labels = array_map( array( self::class, 'label' ), $keys );
				$title  = self::title( $kind );
				$xlsx   = ExportFormat::XLSX === $f ? new XlsxWriter( $title, $labels ) : null;
				$csv    = ExportFormat::CSV === $f ? new CsvWriter( $out, $labels ) : null;
			}
			$cells = array();
			foreach ( $keys as $key ) {
				$value   = $row[ $key ] ?? null;
				$cells[] = is_bool( $value ) ? ( $value ? 1 : 0 ) : ( is_scalar( $value ) || null === $value ? $value : (string) wp_json_encode( $value ) );
			}
			if ( null !== $xlsx ) {
				$xlsx->add_row( $cells );
			} else {
				$csv->add_row( $cells );
			}
			++$count;
		}
		if ( null === $keys ) {
			$xlsx = ExportFormat::XLSX === $f ? new XlsxWriter( self::title( $kind ), array( __( 'No data', 'rooster-lms' ) ) ) : null;
			if ( null === $xlsx ) {
				new CsvWriter( $out, array( __( 'No data', 'rooster-lms' ) ) );
			}
		}
		if ( null !== $xlsx ) {
			$xlsx->write_to( $out );
		}
		if ( $own ) {
			fclose( $out );
		}
		return $count;
	}

	public static function title( string $kind ): string {
		return match ( $kind ) {
			'timing' => __( 'Timing', 'rooster-lms' ),
			'answers' => __( 'Quiz answers', 'rooster-lms' ),
			'favourites' => __( 'Favourites and ratings', 'rooster-lms' ),
			'course_learners' => __( 'Learners', 'rooster-lms' ),
			default => __( 'Feedback', 'rooster-lms' ),
		};
	}

	public function stream_sheets( string $name, array $sheets, ExportFormat $f, $out = null ): int {
		$own = null === $out;
		if ( $own ) {
			$out = fopen( 'php://output', 'wb' );
			if ( ! headers_sent() ) {
				nocache_headers();
				header( 'Content-Type: ' . $f->content_type() );
				header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $name . '.' . $f->value ) . '"' );
				header( 'X-Content-Type-Options: nosniff' );
			}
		}
		$count = 0;
		$cells = static function ( array $row, array $keys ): array {
			$out = array();
			foreach ( $keys as $key ) {
				$value = $row[ $key ] ?? null;
				$out[] = is_bool( $value ) ? ( $value ? 1 : 0 ) : ( is_scalar( $value ) || null === $value ? $value : (string) wp_json_encode( $value ) );
			}
			return $out;
		};
		if ( ExportFormat::CSV === $f ) {
			$sheet = $sheets[0] ?? array(
				'columns' => array( 'none' => __( 'No data', 'rooster-lms' ) ),
				'rows'    => array(),
			);
			$csv   = new CsvWriter( $out, array_values( $sheet['columns'] ) );
			foreach ( $sheet['rows'] as $row ) {
				$csv->add_row( $cells( (array) $row, array_keys( $sheet['columns'] ) ) );
				++$count;
			}
		} else {
			$xlsx = null;
			foreach ( $sheets as $sheet ) {
				$keys = array_keys( $sheet['columns'] );
				if ( null === $xlsx ) {
					$xlsx  = new XlsxWriter( $sheet['name'], array_values( $sheet['columns'] ) );
					$index = 0;
				} else {
					$index = $xlsx->add_sheet( $sheet['name'] );
					$xlsx->add_header_to( $index, array_values( $sheet['columns'] ) );
				}
				foreach ( $sheet['rows'] as $row ) {
					$xlsx->add_row_to( $index, $cells( (array) $row, $keys ) );
					++$count;
				}
			}
			( $xlsx ?? new XlsxWriter( __( 'No data', 'rooster-lms' ), array( __( 'No data', 'rooster-lms' ) ) ) )->write_to( $out );
		}
		if ( $own ) {
			fclose( $out );
		}
		return $count;
	}

	public static function label( string $key ): string {
		$labels = array(
			'kind'          => __( 'Row', 'rooster-lms' ),
			'course_id'     => __( 'Course', 'rooster-lms' ),
			'section_id'    => __( 'Chapter', 'rooster-lms' ),
			'form_id'       => __( 'Form', 'rooster-lms' ),
			'item_id'       => __( 'Quiz', 'rooster-lms' ),
			'cohort_id'     => __( 'Cohort', 'rooster-lms' ),
			'org_id'        => __( 'Organisation', 'rooster-lms' ),
			'question_id'   => __( 'Question', 'rooster-lms' ),
			'question_uuid' => __( 'Question UUID', 'rooster-lms' ),
			'question_type' => __( 'Question type', 'rooster-lms' ),
			'question'      => __( 'Question text', 'rooster-lms' ),
			'user_id'       => __( 'Learner', 'rooster-lms' ),
			'submitted_at'  => __( 'Submitted', 'rooster-lms' ),
			'value'         => __( 'Value', 'rooster-lms' ),
			'label'         => __( 'Answer', 'rooster-lms' ),
			'count'         => __( 'Count', 'rooster-lms' ),
			'n'             => __( 'Responses', 'rooster-lms' ),
			'mean'          => __( 'Mean', 'rooster-lms' ),
			'text'          => __( 'Comment', 'rooster-lms' ),
			'outcome'       => __( 'Outcome', 'rooster-lms' ),
			'response_ms'   => __( 'Response time (ms)', 'rooster-lms' ),
			'mean_ms'       => __( 'Mean time (ms)', 'rooster-lms' ),
			'min_ms'        => __( 'Shortest (ms)', 'rooster-lms' ),
			'max_ms'        => __( 'Longest (ms)', 'rooster-lms' ),
			'withheld'      => __( 'Not released to the learner', 'rooster-lms' ),
			'org_name'      => __( 'Organisation name', 'rooster-lms' ),
			'course_title'  => __( 'Course title', 'rooster-lms' ),
			'saves'         => __( 'Saves', 'rooster-lms' ),
			'savers'        => __( 'Learners who saved it', 'rooster-lms' ),
			'reviews'       => __( 'Approved reviews', 'rooster-lms' ),
			'n1'            => __( '1 star', 'rooster-lms' ),
			'n2'            => __( '2 stars', 'rooster-lms' ),
			'n3'            => __( '3 stars', 'rooster-lms' ),
			'n4'            => __( '4 stars', 'rooster-lms' ),
			'n5'            => __( '5 stars', 'rooster-lms' ),
			'average'       => __( 'Average rating', 'rooster-lms' ),
			'learner_name'  => __( 'Learner', 'rooster-lms' ),
			'learner_email' => __( 'E-mail', 'rooster-lms' ),
			'account_id'    => __( 'Account ID', 'rooster-lms' ),
			'enrolled_at'   => __( 'Enrolled', 'rooster-lms' ),
			'last_activity' => __( 'Last activity', 'rooster-lms' ),
			'percent'       => __( 'Progress (%)', 'rooster-lms' ),
			'status'        => __( 'Status', 'rooster-lms' ),
			'completed_at'  => __( 'Completed', 'rooster-lms' ),
			'certificate'   => __( 'Certificate code', 'rooster-lms' ),
		);
		return $labels[ $key ] ?? $key;
	}

	public static function columns( int $org_id ): array {
		$out = array();
		foreach ( Services::org_report()->columns( $org_id ) as $key => $label ) {
			if ( 'items' === $key ) {
				$out['items_done']  = $label;
				$out['items_total'] = __( 'Items total', 'rooster-lms' );
				continue;
			}
			if ( 'location' === $key && __( 'Location', 'rooster-lms' ) === $label ) {
				$label = \RoosterLMS\Orgs\UnitLabels::member_column( $org_id )[0];
			}
			$out[ $key ] = $label;
			if ( 'percent' === $key && \RoosterLMS\Enrolment\GrantScope::in_use() ) {
				$out['scope_percent'] = __( 'In scope (%)', 'rooster-lms' );
			}
		}
		return $out;
	}

	public static function field_columns( int $org_id, string $lang ): array {
		$org = FieldValues::ready() ? Services::org_repo()->get( $org_id ) : null;
		if ( null === $org || ! FieldSet::for_settings( $org->settings )->has_fields() ) {
			return array();
		}
		$out = array();
		foreach ( FieldSet::of( $org, $lang )->fields() as $def ) {
			if ( $def->asked() ) {
				$out[ 'rl_field_' . $def->id ] = $def;
			}
		}
		return $out;
	}

	public static function fields_allowed( OrgScope $scope, int $org_id ): bool {
		if ( ! $scope->can_manage_members( $org_id ) ) {
			return false;
		}
		$manage = $scope->unit_scope( $org_id, OrgScope::MANAGE_MASK );
		if ( null === $manage ) {
			return true;
		}
		$report = $scope->unit_scope( $org_id, OrgScope::REPORT_MASK );
		if ( null === $report ) {
			return false;
		}
		$tree = Services::org_unit_repo();
		foreach ( $report as $unit ) {
			if ( array() === array_intersect( $tree->ancestor_ids( (int) $unit ), $manage ) ) {
				return false;
			}
		}
		return true;
	}

	private static function with_fields( array $columns, array $fields ): array {
		if ( array() === $fields ) {
			return $columns;
		}
		$labels = array_map( static fn( FieldDef $d ): string => $d->shown(), $fields );
		if ( ! isset( $columns['location'] ) ) {
			return $columns + $labels;
		}
		$out = array();
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'location' === $key ) {
				$out += $labels;
			}
		}
		return $out;
	}

	private static function chunk_units( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			if ( '' !== $row->staff_status && null !== $row->units ) {
				$out[ $row->user_id ] = array_map( static fn( array $u ): int => (int) $u['unit'], $row->units );
			}
		}
		return $out;
	}

	private function names( int $org_id, array $rows, string $lang, array $held = array() ): array {
		$roles = array();
		$units = array();
		foreach ( $rows as $row ) {
			$roles[] = $row->job_role_id;
			if ( $row->unit_id() > 0 ) {
				$units[ $row->unit_id() ] = $row->unit_id();
			}
		}
		foreach ( $held as $ids ) {
			foreach ( $ids as $id ) {
				$units[ $id ] = $id;
			}
		}
		if ( array() !== $units ) {
			Services::org_unit_repo()->for_org( $org_id, true );
		}
		return array(
			'job_roles' => Services::job_role_repo()->names( $roles, $lang ),
			'locations' => array() === $units ? array() : Services::org_unit_repo()->path_labels( array_values( $units ), $lang ),
		);
	}

	private function cells( ReportRow $row, array $keys, array $names, ?array $held = null, array $fields = array(), array $values = array() ): array {
		$out = array();
		foreach ( $keys as $key ) {
			if ( isset( $fields[ $key ] ) ) {
				$out[] = FieldValues::display( $fields[ $key ], (string) ( $values[ $fields[ $key ]->id ] ?? '' ) );
				continue;
			}
			$out[] = match ( $key ) {
				'name' => $row->display_name,
				'email' => $row->email,
				'job_role' => $names['job_roles'][ $row->job_role_id ] ?? '',
				'location' => null === $held ? ( $names['locations'][ $row->location_id ] ?? '' ) : implode( ' | ', array_filter( array_map( static fn( int $id ): string => (string) ( $names['locations'][ $id ] ?? '' ), $held ), 'strlen' ) ),
				'staff_status' => '' === $row->staff_status ? '' : StaffStatus::label( $row->staff_status ),
				'course' => $row->course_title,
				'status' => $row->former ? sprintf( /* translators: %s: the learner's last status. */ __( 'Former learner (%s)', 'rooster-lms' ), $row->status->label() ) : ( $row->assigned ? $row->status->label() : __( 'Not assigned', 'rooster-lms' ) ),
				'percent' => $row->percent,
				'scope_percent' => null === $row->scope ? '' : $row->scope->percent(),
				'items_done' => $row->items_done ?? '',
				'items_total' => $row->items_total ?? '',
				'enrolled_at' => self::date( $row->enrolled_at ),
				'started_at' => self::date( $row->started_at ),
				'completed_at' => self::date( $row->completed_at ),
				'last_activity' => self::date( $row->last_activity_at ),
				default => self::extra( $row->extra[ $key ] ?? '' ),
			};
		}
		return $out;
	}

	private static function date( ?string $utc ): string {
		if ( null === $utc || '' === $utc ) {
			return '';
		}
		$time = strtotime( $utc . ' UTC' );
		return false === $time ? '' : (string) wp_date( 'Y-m-d H:i', $time );
	}

	private static function extra( $value ) {
		if ( is_int( $value ) || is_float( $value ) ) {
			return $value;
		}
		return is_scalar( $value ) ? wp_strip_all_tags( (string) $value ) : '';
	}
}
