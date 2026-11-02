<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\OrgAssessments;
use RoosterLMS\Admin\PolicyForm;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

final class OrgAccommodationsTable extends AdminTable {

	public const ID = 'admin.org-accommodations';

	private ?array $factors = null;

	public function __construct( int $org = 0 ) {
		if ( $org > 0 ) {
			$this->context = array( 'org' => $org );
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
			'action' => 'edit',
			'org'    => $this->ctx( 'org' ),
			'tab'    => OrgAssessments::TAB,
		);
	}

	public function arg_prefix(): string {
		return 'acc_';
	}

	public function form_id(): string {
		return 'rooster-lms-accommodations-' . $this->ctx( 'org' );
	}

	public function columns(): array {
		return array(
			new Column( 'name', __( 'Learner', 'rooster-lms' ), true, 'start', false ),
			new Column( 'factor', __( 'Time', 'rooster-lms' ), false, 'start', false ),
		);
	}

	public function default_order(): array {
		return array( 'name', 'asc' );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Accommodations', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-accommodations';
	}

	public function can_view( int $user_id, array $context ): bool {
		return (int) ( $context['org'] ?? 0 ) > 0 && self::user_can( $user_id, AdminModule::ORGS_CAP );
	}

	public function page( TableQuery $q ): TablePage {
		global $wpdb;
		$from = SqlPart::of(
			'FROM %i m JOIN %i pe ON pe.user_id = m.user_id LEFT JOIN %i u ON u.ID = m.user_id WHERE m.org_id = %d AND m.left_at IS NULL AND pe.time_factor <> %d',
			Db::table( 'org_members' ),
			Db::table( 'people' ),
			$wpdb->users,
			$this->ctx( 'org' ),
			100
		);
		$dir  = 'desc' === $q->order ? 'DESC' : 'ASC';
		$rows = Db::rows( SqlPart::of( 'SELECT m.user_id, pe.time_factor, u.display_name AS rl_name ' )->add( $from )->add( ' ORDER BY pe.name_key ' . $dir . ', m.user_id ' . $dir )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) ) );
		return new TablePage( $rows, $this->counted( $q, count( $rows ), static fn(): int => (int) Db::value( SqlPart::of( 'SELECT COUNT(*) ' )->add( $from ) ) ) );
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		$user = (int) $row['user_id'];
		/* translators: %d: user ID. */
		$name            = null === $row['rl_name'] ? sprintf( __( 'Deleted user #%d', 'rooster-lms' ), $user ) : (string) $row['rl_name'];
		$select          = '<select form="' . esc_attr( $this->form_id() ) . '" name="factor[' . $user . ']" aria-label="' . esc_attr__( 'Time', 'rooster-lms' ) . '">';
		$this->factors ??= PolicyForm::factor_labels();
		foreach ( $this->factors as $factor => $label ) {
			$select .= '<option value="' . esc_attr( (string) $factor ) . '"' . selected( (int) $row['time_factor'], $factor, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return '<tr data-user="' . esc_attr( (string) $user ) . '"><td>' . esc_html( $name ) . '</td><td>' . $select . '</select></td></tr>';
	}
}
