<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\OrgOfferings;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\Offering;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

final class OfferingCandidatesTable extends AdminTable {

	public const ID = 'admin.offering-candidates';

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

	public function arg_prefix(): string {
		return 'add_';
	}

	public function form_id(): string {
		return 'rooster-lms-offering-add-' . $this->ctx( 'offering' );
	}

	public function columns(): array {
		return array(
			new Column( 'select', __( 'Select', 'rooster-lms' ), false, 'start', false, true, false, true ),
			new Column( 'name', __( 'Learner', 'rooster-lms' ), true, 'start', false ),
			new Column( 'email', __( 'E-mail', 'rooster-lms' ) ),
			new Column( 'cycle', __( 'Current cycle', 'rooster-lms' ) ),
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
		return __( 'Learners who could join', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return $filtered ? parent::empty_text( true ) : __( 'Nobody else can join: enrol members in the course first.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-offering-candidates';
	}

	private function offering(): ?Offering {
		$o = Services::offering_repo()->get( $this->ctx( 'offering' ) );
		return null !== $o && $o->org_id === $this->ctx( 'org' ) ? $o : null;
	}

	public function can_view( int $user_id, array $context ): bool {
		$org      = (int) ( $context['org'] ?? 0 );
		$offering = Services::offering_repo()->get( (int) ( $context['offering'] ?? 0 ) );
		return $org > 0 && self::user_can( $user_id, AdminModule::ORGS_CAP ) && null !== $offering && $offering->org_id === $org;
	}

	public function page( TableQuery $q ): TablePage {
		$o = $this->offering();
		if ( null === $o ) {
			return new TablePage( array(), 0 );
		}
		$repo = Services::offering_repo();
		$rows = $repo->candidates( $o, $q->per_page, $q->offset(), $q->search, true, 'desc' === $q->order );
		return new TablePage( $rows, $this->counted( $q, count( $rows ), static fn(): int => $repo->candidates_total( $o, $q->search ) ) );
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		return sprintf(
			'<tr data-user="%1$d"><td><input type="checkbox" form="%2$s" name="users[]" value="%1$d" aria-label="%3$s" /></td><td>%4$s</td><td>%5$s</td><td>%6$s</td></tr>',
			(int) $row['user_id'],
			esc_attr( $this->form_id() ),
			/* translators: %s: learner name. */
			esc_attr( sprintf( __( 'Select %s', 'rooster-lms' ), (string) $row['name'] ) ),
			esc_html( (string) $row['name'] ),
			esc_html( (string) $row['email'] ),
			esc_html( number_format_i18n( (int) $row['cycle'] ) )
		);
	}
}
