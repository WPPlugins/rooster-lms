<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Blocks\Render\OrgProgress;
use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Progress\ProgressStatus;
use RoosterLMS\Reports\ReportPage as ReportResult;
use RoosterLMS\Reports\ReportQuery;
use RoosterLMS\Reports\ReportRow;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\ExportLink;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

final class OrgProgressTable extends AdminTable {

	public const ID = 'admin.org-progress';

	private ?array $courses = null;

	private ?ReportResult $result = null;

	private array $ranks = array();

	private bool $by_grant = false;

	public function __construct( int $org = 0 ) {
		if ( $org > 0 ) {
			$this->context = array( 'org' => $org );
		}
	}

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return AdminModule::REPORT_SLUG;
	}

	protected function page_args(): array {
		return array( 'org' => $this->ctx( 'org' ) );
	}

	public function columns(): array {
		return array(
			new Column( 'name', __( 'Learner', 'rooster-lms' ), true, 'start', false ),
			new Column( 'course', __( 'Course', 'rooster-lms' ) ),
			new Column( 'status', __( 'Status', 'rooster-lms' ), true ),
			new Column( 'percent', __( 'Progress', 'rooster-lms' ), true ),
			new Column( 'enrolled_at', __( 'Enrolled', 'rooster-lms' ), true ),
			new Column( 'completed_at', __( 'Completed', 'rooster-lms' ), true ),
			new Column( 'last_activity', __( 'Last activity', 'rooster-lms' ) ),
		);
	}

	public function courses(): array {
		if ( null === $this->courses ) {
			$org           = $this->ctx( 'org' );
			$ids           = $org > 0 ? Services::catalogue_repo()->course_ids( OrgScope::for_user( get_current_user_id() ), $org ) : array();
			$this->courses = array() === $ids ? array() : Services::posts()->titles( ObjectType::COURSE, $ids, Switcher::current() );
		}
		return $this->courses;
	}

	public function filters(): array {
		$courses = array( '' => __( 'All courses', 'rooster-lms' ) );
		foreach ( $this->courses() as $id => $entry ) {
			$courses[ (string) $id ] = $entry['title'];
		}
		$statuses = array( '' => __( 'Any status', 'rooster-lms' ) );
		foreach ( ProgressStatus::cases() as $status ) {
			$statuses[ $status->slug() ] = $status->label();
		}
		$statuses[ OrgProgress::FORMER ] = __( 'Former learners', 'rooster-lms' );
		return array(
			new Filter( 'course', __( 'Course', 'rooster-lms' ), $courses ),
			new Filter( 'status', __( 'Status', 'rooster-lms' ), $statuses ),
		);
	}

	public function local_filters(): array {
		return array(
			'course' => array(),
			'status' => array( OrgProgress::FORMER ),
		);
	}

	public function filter_values( mixed $row ): array {
		if ( ! $row instanceof ReportRow ) {
			return array();
		}
		return array(
			'course' => array( (string) $row->course_id ),
			'status' => array( $row->former ? OrgProgress::FORMER : $row->status->slug() ),
		);
	}

	public function local_sorts(): array {
		$tie = array(
			'type' => 'number',
			'tie'  => 'asc',
		);
		return array(
			'status'      => $tie,
			'percent'     => $tie,
			'enrolled_at' => array(
				'type' => 'date',
				'tie'  => 'asc',
			),
		);
	}

	public function sort_values( mixed $row ): array {
		if ( ! $row instanceof ReportRow ) {
			return array();
		}
		return array(
			'_id'         => $this->ranks[ $row->user_id . ':' . $row->course_id ] ?? 0,
			'status'      => $row->status->value,
			'percent'     => $row->percent,
			'enrolled_at' => $this->by_grant ? $row->granted_at : $row->enrolled_at,
		);
	}

	public function local_cap(): int {
		return min( parent::local_cap(), \RoosterLMS\Reports\OrgProgressReport::FULL_SORT_LIMIT );
	}

	public function search_label(): string {
		return __( 'Learner', 'rooster-lms' );
	}

	public function per_page_options(): array {
		return array( 25, 50, 100 );
	}

	public function default_order(): array {
		return array( 'name', 'asc' );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Progress by organisation', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return __( 'No assignments match these filters.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-report-table';
	}

	public function exports(): array {
		$target = 'orgs/' . $this->ctx( 'org' ) . '/exports';
		$map    = array( 'course' => 'course_id' );
		return array(
			new ExportLink( 'xlsx', __( 'Export to Excel', 'rooster-lms' ), ExportLink::REST_TOKEN, $target, $map ),
			new ExportLink( 'csv', __( 'Export to CSV', 'rooster-lms' ), ExportLink::REST_TOKEN, $target, $map ),
		);
	}

	public function can_view( int $user_id, array $context ): bool {
		$org = (int) ( $context['org'] ?? 0 );
		return $org > 0 && self::user_can( $user_id, AdminModule::REPORT_CAP ) && null !== Services::org_repo()->get( $org );
	}

	public function result(): ?ReportResult {
		return $this->result;
	}

	public function page( TableQuery $q ): TablePage {
		$former       = OrgProgress::FORMER === (string) $q->filter( 'status' );
		$status       = $former ? null : ProgressStatus::from_slug( (string) $q->filter( 'status' ) );
		$query        = new ReportQuery(
			$this->ctx( 'org' ),
			(int) $q->filter( 'course' ),
			$status,
			$q->search,
			'' !== $q->orderby ? $q->orderby : 'name',
			$q->order,
			$q->page,
			$q->per_page,
			Switcher::current(),
			former: $former
		);
		$this->result = Services::org_report()->page( OrgScope::for_user( get_current_user_id() ), $query );
		$pairs = array_map( static fn( ReportRow $r ): array => array( $r->user_id, $r->course_id ), $this->result->rows );
		sort( $pairs );
		$this->ranks = array();
		foreach ( $pairs as $i => $pair ) {
			$this->ranks[ $pair[0] . ':' . $pair[1] ] = $i + 1;
		}
		$this->by_grant = OrgScope::for_user( get_current_user_id() )->multi_org( $this->ctx( 'org' ) );
		return new TablePage( $this->result->rows, $this->result->total );
	}

	public function row( mixed $row ): string {
		if ( ! $row instanceof ReportRow ) {
			return '';
		}
		$cycles = current_user_can( AdminModule::ORGS_CAP ) ? $this->ctx( 'org' ) : 0; // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
		return sprintf(
			'<tr data-user="%1$d" data-course="%2$d" data-status="%3$s" data-percent="%4$d"><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td><td>%9$s</td><td>%10$s</td><td>%11$s</td></tr>',
			(int) $row->user_id,
			(int) $row->course_id,
			esc_attr( $row->former ? 'former' : $row->status->slug() ),
			(int) $row->percent,
			self::learner( $row, $cycles ),
			'' === $row->course_url ? esc_html( $row->course_title ) : '<a href="' . esc_url( $row->course_url ) . '">' . esc_html( $row->course_title ) . '</a>',
			'<span class="rooster-lms-progress-status rooster-lms-progress-' . esc_attr( $row->status->slug() ) . '">' . esc_html( $row->status->label() ) . '</span>'
				. ( $row->former ? ' ' . \RoosterLMS\UI\Ui::badge( __( 'Former learner', 'rooster-lms' ), 'secondary' ) : '' ),
			self::percent( $row ),
			self::date( $row->enrolled_at ),
			self::date( $row->completed_at ),
			self::date( $row->last_activity_at )
		);
	}

	private static function learner( ReportRow $row, int $cycles ): string {
		$html = '<strong>' . esc_html( $row->display_name ) . '</strong>';
		if ( '' !== $row->email ) {
			$html .= '<br /><span class="rooster-lms-muted">' . esc_html( $row->email ) . '</span>';
		}
		if ( $cycles > 0 && ProgressStatus::NOT_STARTED !== $row->status ) {
			$html .= '<div class="row-actions visible">' . AdminPost::form(
				'rooster_lms_start_cycle',
				(int) $row->user_id,
				array(
					'course' => (int) $row->course_id,
					'org'    => $cycles,
				),
				'rooster-lms-inline-form'
			) . '<button type="submit" class="button-link" data-rooster-lms-confirm="' . esc_attr__( 'Start a new cycle of this course for the learner? Their progress starts again from zero; the earlier round stays as history.', 'rooster-lms' ) . '">' . esc_html__( 'Start a new cycle', 'rooster-lms' ) . '</button></form></div>';
		}
		return $html;
	}

	private static function percent( ReportRow $row ): string {
		$percent = max( 0, min( 100, $row->percent ) );
		$html    = \RoosterLMS\UI\Ui::kit_markup()
			? '<span aria-hidden="true">' . \Rooster\Admin\Ui::progress( (float) $percent ) . '</span> '
			: '<span class="rooster-lms-progress" aria-hidden="true"><span class="rooster-lms-progress__fill" style="width:' . esc_attr( (string) $percent ) . '%"></span></span> ';
		$html   .= '<strong>' . esc_html( Format::percent( $percent ) ) . '</strong>';
		if ( null !== $row->scope ) {
			$html .= ' <span class="rooster-lms-muted" data-scope-percent="' . esc_attr( (string) $row->scope->percent() ) . '">(' . esc_html( $row->scope->label() ) . ')</span>';
		}
		if ( null === $row->items_total || null === $row->items_done ) {
			return $html;
		}
		$html .= '<br /><span class="rooster-lms-muted">';
		$html .= esc_html(
			sprintf(
				/* translators: 1: completed items, 2: total items. */
				_n( '%1$s of %2$s lesson', '%1$s of %2$s lessons', $row->items_total, 'rooster-lms' ),
				number_format_i18n( $row->items_done ),
				number_format_i18n( $row->items_total )
			)
		);
		return $html . '</span>';
	}

	private static function date( ?string $utc ): string {
		$date = Format::date( $utc );
		return '' === $date ? '<span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__( 'None', 'rooster-lms' ) . '</span>' : esc_html( $date );
	}
}
