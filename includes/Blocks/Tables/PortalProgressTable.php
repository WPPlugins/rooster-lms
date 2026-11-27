<?php

namespace RoosterLMS\Blocks\Tables;

use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\OrgUnit;
use RoosterLMS\Orgs\StaffStatus;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\Reports\ReportCounts;
use RoosterLMS\Reports\ReportPage;
use RoosterLMS\Reports\ReportQuery;
use RoosterLMS\Reports\ReportRow;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\TableSource;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class PortalProgressTable extends PortalTable implements TableSource {

	public const ID = 'portal.progress';

	public const OWN_COLUMNS = array( 'name', 'email', 'job_role', 'location', 'staff_status', 'course', 'status', 'percent', 'items', 'enrolled_at', 'started_at', 'completed_at', 'last_activity' );

	private const STATUS_BADGES = array(
		'not_started' => 'secondary',
		'in_progress' => 'primary',
		'completed'   => 'success',
	);

	private array $filter_values = array();

	private int $size = 25;

	private bool $searching = false;

	private array $names = array(
		'job_roles' => array(),
		'locations' => array(),
	);

	private bool $name_only = false;

	private bool $user_links = false;

	private ?ReportPage $report = null;

	private array $known = array( null, null );

	private array $units = array();

	public function id(): string {
		return self::ID;
	}

	public function with_filters( array $filters, int $size, array $names, bool $searching, bool $user_links ): self {
		$copy                = clone $this;
		$copy->filter_values = $filters;
		$copy->size          = max( 1, $size );
		$copy->names         = $names;
		$copy->searching     = $searching;
		$copy->user_links    = $user_links;
		return $copy;
	}

	public function with_known( ?ReportCounts $counts, ?int $total ): self {
		$copy        = clone $this;
		$copy->known = array( $counts, $total );
		return $copy;
	}

	public function live_frame(): bool {
		return false;
	}

	public function live_host( array $attrs, string $token ): ?array {
		return \RoosterLMS\Blocks\Render\OrgProgress::live( $attrs, $this->org_id(), $token );
	}

	public function report(): ?ReportPage {
		return $this->report;
	}

	public function columns(): array {
		$sort    = ! $this->name_only;
		$columns = array(
			new Column( 'name', __( 'Learner', 'rooster-lms' ), true, 'start', false ),
			new Column( 'email', __( 'E-mail', 'rooster-lms' ) ),
			new Column( 'job_role', __( 'Job role', 'rooster-lms' ) ),
			new Column( 'location', $this->unit_label() ),
			new Column( 'staff_status', __( 'Staff status', 'rooster-lms' ) ),
			new Column( 'course', __( 'Course', 'rooster-lms' ) ),
			new Column( 'status', __( 'Status', 'rooster-lms' ), $sort ),
			new Column( 'percent', __( 'Progress', 'rooster-lms' ), $sort ),
			new Column( 'enrolled_at', __( 'Enrolled', 'rooster-lms' ), $sort ),
			new Column( 'completed_at', __( 'Completed', 'rooster-lms' ), $sort ),
		);
		foreach ( array_diff_key( Services::org_report()->columns( $this->org_id() ), array_flip( self::OWN_COLUMNS ) ) as $key => $label ) {
			$columns[] = new Column( (string) $key, (string) $label, false, 'start', true, true, true );
		}
		return $columns;
	}

	private function unit_label(): string {
		return UnitLabels::member_column( $this->org_id(), Switcher::current() )[0];
	}

	public function unit_options(): array {
		$org   = $this->org_id();
		$scope = $this->scope();
		if ( $org <= 0 || ! $scope->can_view_reports( $org ) ) {
			return array();
		}
		$units = UnitLabels::units( $org, $scope->unit_scope( $org, OrgScope::REPORT_MASK ) );
		if ( array() === $units ) {
			return array();
		}
		$top   = min( array_map( static fn( OrgUnit $unit ): int => $unit->depth, $units ) );
		$names = UnitLabels::names( $units, Switcher::current() );
		$out   = array();
		foreach ( $units as $unit ) {
			$out[ $unit->id ] = str_repeat( '— ', max( 0, $unit->depth - $top ) ) . ( $names[ $unit->id ] ?? $unit->name );
		}
		return $out;
	}

	public function default_order(): array {
		return array( 'name', 'asc' );
	}

	public function per_page_options(): array {
		return array( $this->size );
	}

	public function paging(): string {
		return $this->searching ? 'none' : 'offset';
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Progress of the organisation\'s learners', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		unset( $filtered );
		return __( 'No learners match these filters.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-report__table';
	}

	public function source(): TableSource {
		return $this;
	}

	public function query_for( string $search ): TableQuery {
		$base = TableQuery::from_args( $this, \RoosterLMS\UI\TableRequest::args( $this ) );
		$page = '' !== $search ? max( 1, Request::search_page() ) : $base->page;
		return new TableQuery( $page, $this->size, $base->orderby, $base->order, $search, array(), '', $this->context );
	}

	public function can_view( int $user_id, array $context ): bool {
		$org = (int) ( $context['org'] ?? 0 );
		return $user_id > 0 && $org > 0 && \RoosterLMS\Orgs\OrgScope::for_user( $user_id )->can_view_reports( $org );
	}

	public function report_query( TableQuery $q ): ReportQuery {
		$f    = $this->filter_values;
		$list = static fn( string $key ): array => is_array( $f[ $key ] ?? null ) ? $f[ $key ] : array();
		return new ReportQuery(
			$this->org_id(),
			0,
			null,
			$q->search,
			'' !== $q->orderby ? $q->orderby : 'name',
			$q->order,
			$q->page,
			$q->per_page,
			(string) ( $f['lang'] ?? '' ),
			0,
			0,
			'',
			0,
			! empty( $f['not_assigned'] ),
			$this->known[0],
			$this->known[1],
			$list( 'course_ids' ),
			$list( 'statuses' ),
			$list( 'user_ids' ),
			$list( 'job_role_ids' ),
			$list( 'location_ids' ),
			$list( 'staff_statuses' ),
			$list( 'unit_ids' ),
			! empty( $f['former'] )
		);
	}

	public function page( TableQuery $q ): TablePage {
		try {
			$report = Services::org_report()->page( $this->scope(), $this->report_query( $q ) );
		} catch ( DomainError $e ) {
			return new TablePage( array(), 0 );
		}
		$this->report    = $report;
		$this->name_only = $report->course_sorts_only;
		$roles           = array();
		$places          = array();
		foreach ( $report->rows as $row ) {
			if ( $row->job_role_id > 0 && ! isset( $this->names['job_roles'][ $row->job_role_id ] ) ) {
				$roles[] = $row->job_role_id;
			}
			if ( $row->location_id > 0 && ! isset( $this->names['locations'][ $row->location_id ] ) ) {
				$places[] = $row->location_id;
			}
		}
		$this->units = $this->multi_unit() ? self::page_units( $report->rows ) : array();
		foreach ( $this->units as $held ) {
			foreach ( $held as $unit ) {
				if ( ! isset( $this->names['locations'][ $unit['unit'] ] ) ) {
					$places[] = $unit['unit'];
				}
			}
		}
		$places = array_values( array_unique( $places ) );
		$lang = \RoosterLMS\Blocks\PortalData::name_lang( (string) ( $this->filter_values['lang'] ?? '' ) );
		if ( array() !== $roles ) {
			$this->names['job_roles'] += Services::job_role_repo()->names( $roles, $lang );
		}
		if ( array() !== $places ) {
			$this->names['locations'] += \RoosterLMS\Blocks\PortalData::location_names( $this->org_id(), $places, $lang );
		}
		return new TablePage( $report->rows, $report->total );
	}

	public function multi_unit(): bool {
		return $this->scope()->multi_unit( $this->org_id() );
	}

	private static function page_units( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			if ( '' !== $row->staff_status && null !== $row->units ) {
				$out[ $row->user_id ] = $row->units;
			}
		}
		return $out;
	}

	private function units_cell( array $held ): string {
		$out = array();
		foreach ( $held as $unit ) {
			$label = (string) ( $this->names['locations'][ $unit['unit'] ] ?? '' );
			if ( '' === $label ) {
				continue;
			}
			$out[] = $unit['primary']
				? '<span class="rooster-lms-report__unit is-primary" title="' . esc_attr__( 'Main unit', 'rooster-lms' ) . '"><span aria-hidden="true">★ </span>' . esc_html( $label ) . '<span class="screen-reader-text"> ' . esc_html__( '(main unit)', 'rooster-lms' ) . '</span></span>'
				: '<span class="rooster-lms-report__unit">' . esc_html( $label ) . '</span>';
		}
		return implode( '<span class="rooster-lms-report__unit-sep">, </span>', $out );
	}

	public function row( mixed $row ): string {
		if ( ! $row instanceof ReportRow ) {
			return '';
		}
		$course = '' !== $row->course_url ? '<a href="' . esc_url( $row->course_url ) . '">' . esc_html( $row->course_title ) . '</a>' : esc_html( $row->course_title );
		$slug   = $row->former ? 'former' : ( $row->assigned ? $row->status->slug() : 'not_assigned' );
		$status = $row->assigned ? Ui::badge( $row->status->label(), self::STATUS_BADGES[ $slug ] ?? 'secondary' ) : Ui::badge( __( 'Not assigned', 'rooster-lms' ), 'warning' );
		if ( $row->former ) {
			$status .= ' ' . Ui::badge( __( 'Former learner', 'rooster-lms' ), 'secondary' );
		}
		$name = esc_html( $row->display_name );
		if ( $this->user_links ) {
			$name .= ' <a class="rooster-lms-report__only" href="' . esc_url( Request::url( array( 'rl_user' => $row->user_id ), array( 'rl_page' ) ) ) . '">' . esc_html__( 'Only this learner', 'rooster-lms' ) . '</a>';
		}
		$held     = $this->multi_unit() ? ( $this->units[ $row->user_id ] ?? null ) : null;
		$location = null === $held ? $row->location_id : (int) ( $held[0]['unit'] ?? 0 );
		$place    = null === $held
			? esc_html( $row->location_id > 0 ? ( $this->names['locations'][ $row->location_id ] ?? '' ) : '' )
			: $this->units_cell( $held );
		$units    = null === $held ? '' : ' data-units="' . esc_attr( implode( ',', array_map( static fn( array $u ): int => $u['unit'], $held ) ) ) . '"';
		$cells    = '';
		foreach ( array_diff_key( Services::org_report()->columns( $this->org_id() ), array_flip( self::OWN_COLUMNS ) ) as $key => $label ) {
			unset( $label );
			$value  = $row->extra[ $key ] ?? '';
			$cells .= '<td data-column="' . esc_attr( (string) $key ) . '">' . esc_html( is_scalar( $value ) ? (string) $value : '' ) . '</td>';
		}
		return '<tr data-user="' . esc_attr( (string) $row->user_id ) . '" data-course="' . esc_attr( (string) $row->course_id ) . '"'
			. ' data-status="' . esc_attr( \RoosterLMS\UI\States::word( $slug ) ) . '" data-percent="' . esc_attr( (string) $row->percent ) . '"'
			. ' data-job-role="' . esc_attr( (string) $row->job_role_id ) . '" data-location="' . esc_attr( (string) $location ) . '"' . $units . ' data-staff-status="' . esc_attr( $row->staff_status ) . '">'
			. '<th scope="row">' . $name . '</th>'
			. '<td>' . esc_html( $row->email ) . '</td>'
			. '<td>' . esc_html( $row->job_role_id > 0 ? ( $this->names['job_roles'][ $row->job_role_id ] ?? '' ) : '' ) . '</td>'
			. '<td>' . $place . '</td>'
			. '<td>' . esc_html( '' !== $row->staff_status ? StaffStatus::label( $row->staff_status ) : __( 'Not a member', 'rooster-lms' ) ) . '</td>'
			. '<td>' . $course . '</td>'
			. '<td>' . $status . '</td>'
			. '<td>' . ( $row->assigned ? Markup::bar( $row->percent ) . self::scope_cell( $row ) : '' ) . '</td>'
			. '<td>' . esc_html( Format::date( '' !== $row->enrolled_at ? $row->enrolled_at : null ) ) . '</td>'
			. '<td>' . esc_html( Format::date( $row->completed_at ) ) . '</td>'
			. $cells
			. '</tr>';
	}

	private static function scope_cell( ReportRow $row ): string {
		if ( null === $row->scope ) {
			return '';
		}
		return '<span class="rooster-lms-report__scope" data-scope-percent="' . esc_attr( (string) $row->scope->percent() ) . '">' . Ui::badge( $row->scope->label(), 'secondary' ) . '</span>';
	}
}
