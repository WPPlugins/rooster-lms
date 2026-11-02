<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\OrgOfferings;
use RoosterLMS\Admin\PolicyForm;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\OfferingEnrolment;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

final class OfferingRosterTable extends AdminTable {

	public const ID = 'admin.offering-roster';

	private ?\DateTimeZone $zone = null;

	public function __construct( int $org = 0, int $offering = 0 ) {
		if ( $org > 0 && $offering > 0 ) {
			$this->context = array(
				'offering' => $offering,
				'org'      => $org,
			);
		}
	}

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return AdminModule::ORGS_SLUG;
	}

	protected function page_args(): array {
		return array(
			'action'   => 'edit',
			'org'      => $this->ctx( 'org' ),
			'tab'      => OrgOfferings::TAB,
			'offering' => $this->ctx( 'offering' ),
		);
	}

	public function form_id(): string {
		return 'rooster-lms-offering-roster-' . $this->ctx( 'offering' );
	}

	public function columns(): array {
		return array(
			new Column( 'select', __( 'Select', 'rooster-lms' ), false, 'start', false, true, false, true ),
			new Column( 'name', __( 'Learner', 'rooster-lms' ), true, 'start', false ),
			new Column( 'email', __( 'E-mail', 'rooster-lms' ) ),
			new Column( 'cycle', __( 'Cycle', 'rooster-lms' ) ),
			new Column( 'status', __( 'Status', 'rooster-lms' ) ),
			new Column( 'joined', __( 'Joined', 'rooster-lms' ) ),
			new Column( 'progress', __( 'Progress', 'rooster-lms' ), true ),
		);
	}

	public function filters(): array {
		return array(
			new Filter(
				'status',
				__( 'Status', 'rooster-lms' ),
				array(
					''          => __( 'Everyone', 'rooster-lms' ),
					'active'    => __( 'Active', 'rooster-lms' ),
					'withdrawn' => __( 'Withdrawn', 'rooster-lms' ),
				)
			),
		);
	}

	public function local_filters(): array {
		return array( 'status' => array() );
	}

	public function filter_values( mixed $row ): array {
		if ( ! is_array( $row ) || ! ( $row['enrolment'] ?? null ) instanceof OfferingEnrolment ) {
			return array();
		}
		return array(
			'status' => match ( $row['enrolment']->status ) {
				OfferingEnrolment::ACTIVE => array( 'active' ),
				OfferingEnrolment::WITHDRAWN => array( 'withdrawn' ),
				default => array(),
			},
		);
	}

	public function search_label(): string {
		return __( 'Search learners', 'rooster-lms' );
	}

	public function default_order(): array {
		return array( 'name', 'asc' );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Learners', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return $filtered ? parent::empty_text( true ) : __( 'Nobody is in this offering yet.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-offering-roster';
	}

	public function can_view( int $user_id, array $context ): bool {
		$org      = (int) ( $context['org'] ?? 0 );
		$offering = Services::offering_repo()->get( (int) ( $context['offering'] ?? 0 ) );
		return $org > 0 && self::user_can( $user_id, AdminModule::ORGS_CAP ) && null !== $offering && $offering->org_id === $org;
	}

	public function page( TableQuery $q ): TablePage {
		$offering = $this->ctx( 'offering' );
		$status   = match ( (string) $q->filter( 'status' ) ) {
			'active' => OfferingEnrolment::ACTIVE,
			'withdrawn' => OfferingEnrolment::WITHDRAWN,
			default => 0,
		};
		$repo = Services::offering_repo();
		$rows = $repo->roster_page( $offering, $status, $q->search, $q->orderby, 'desc' === $q->order, $q->per_page, $q->offset() );
		return new TablePage( $rows, $this->counted( $q, count( $rows ), static fn(): int => $repo->roster_total( $offering, $status, $q->search ) ) );
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) || ! ( $row['enrolment'] ?? null ) instanceof OfferingEnrolment ) {
			return '';
		}
		$e            = $row['enrolment'];
		$this->zone ??= PolicyForm::org_zone( Services::org_repo()->get( $this->ctx( 'org' ) ) );
		return sprintf(
			'<tr data-user="%1$d"><td><input type="checkbox" form="%2$s" name="users[]" value="%1$d" aria-label="%3$s"%4$s /></td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td><td>%9$s</td><td>%10$s</td></tr>',
			$e->user_id,
			esc_attr( $this->form_id() ),
			/* translators: %s: learner name. */
			esc_attr( sprintf( __( 'Select %s', 'rooster-lms' ), $row['name'] ) ),
			$e->is_active() ? '' : ' disabled',
			esc_html( $row['name'] ),
			esc_html( $row['email'] ),
			esc_html( number_format_i18n( $e->cycle ) ),
			esc_html( $e->is_active() ? __( 'Active', 'rooster-lms' ) : __( 'Withdrawn', 'rooster-lms' ) ),
			esc_html( PolicyForm::local_text( $e->joined_at, $this->zone ) ),
			esc_html( $row['progress']['status']->label() . ' · ' . number_format_i18n( (int) $row['progress']['percent'] ) . '%' )
		);
	}
}
