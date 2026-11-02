<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\Plans\PlansPage;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Plans\AssignmentStatus;
use RoosterLMS\Plans\PlanAssignment;
use RoosterLMS\Plans\PlanService;
use RoosterLMS\S1b\OrgPlan;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

final class PlanAssignmentsTable extends AdminTable {

	public const ID = 'admin.plan-assignments';

	private array $names = array(
		'plans' => array(),
		'orgs'  => array(),
	);

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return PlansPage::SLUG;
	}

	protected function page_args(): array {
		return array( 'view' => 'assignments' );
	}

	public function columns(): array {
		return array(
			new Column( 'who', __( 'Organisation or person', 'rooster-lms' ), false, 'start', false ),
			new Column( 'plan', __( 'Plan', 'rooster-lms' ) ),
			new Column( 'status', __( 'Status', 'rooster-lms' ) ),
			new Column( 'seats', __( 'Seats', 'rooster-lms' ), false, 'end' ),
			new Column( 'starts', __( 'Started', 'rooster-lms' ) ),
			new Column( 'ends', __( 'Ends', 'rooster-lms' ) ),
			new Column( 'actions', __( 'Actions', 'rooster-lms' ), false, 'start', false, true, false, true ),
		);
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Open plan assignments', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return $filtered ? parent::empty_text( true ) : __( 'No organisation or person has a plan yet.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-plan-assignments';
	}

	public function can_view( int $user_id, array $context ): bool {
		unset( $context );
		return self::user_can( $user_id, PlanService::CAP );
	}

	public function page( TableQuery $q ): TablePage {
		global $wpdb;
		$table = Db::table( 'plan_assignments' );
		$from  = SqlPart::of(
			'FROM %i a LEFT JOIN %i u ON a.org_id = 0 AND u.ID = a.user_id WHERE a.open_slot = 1 OR ( a.status = %d AND NOT EXISTS ( SELECT 1 FROM %i b WHERE b.plan_id = a.plan_id AND b.org_id = a.org_id AND b.user_id = a.user_id AND ( b.open_slot = 1 OR ( b.status = %d AND b.id > a.id ) ) ) )',
			$table,
			$wpdb->users,
			AssignmentStatus::LAPSED->value,
			$table,
			AssignmentStatus::LAPSED->value
		);
		$rows  = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT a.*, u.display_name AS rl_name ' )->add( $from )->add( ' ORDER BY a.org_id = 0, a.ends_at IS NULL, a.ends_at, a.id' )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) ) ) as $row ) {
			$rows[] = array(
				'assignment' => PlanAssignment::from_row( $row ),
				'name'       => null === $row['rl_name'] ? '' : (string) $row['rl_name'],
			);
		}
		$total = $this->counted( $q, count( $rows ), static fn(): int => (int) Db::value( SqlPart::of( 'SELECT COUNT(*) ' )->add( $from ) ) );
		$lang  = Switcher::current();
		$list  = array_map( static fn( array $r ): PlanAssignment => $r['assignment'], $rows );
		$orgs  = array_values( array_filter( array_map( static fn( PlanAssignment $a ): int => $a->org_id, $list ) ) );

		$this->names = array(
			'plans' => OrgPlan::titles( array_map( static fn( PlanAssignment $a ): int => $a->plan_id, $list ), $lang ),
			'orgs'  => array() === $orgs ? array() : Services::org_repo()->names( $orgs, $lang ),
		);
		return new TablePage( $rows, $total );
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) || ! ( $row['assignment'] ?? null ) instanceof PlanAssignment ) {
			return '';
		}
		$a = $row['assignment'];
		if ( $a->org_id > 0 ) {
			$tab     = AdminModule::page_url(
				AdminModule::ORGS_SLUG,
				array(
					'action' => 'edit',
					'org'    => $a->org_id,
					'tab'    => 'plan',
				)
			);
			$who     = '<a href="' . esc_url( $tab ) . '">' . esc_html( (string) ( $this->names['orgs'][ $a->org_id ] ?? '#' . $a->org_id ) ) . '</a>';
			$actions = \RoosterLMS\UI\Ui::button(
				__( 'Manage', 'rooster-lms' ),
				'secondary',
				array(
					'href' => $tab,
					'size' => 'sm',
				)
			);
		} else {
			$who     = esc_html( '' !== $row['name'] ? $row['name'] : '#' . $a->user_id );
			$actions = PlansPage::person_actions( $a );
		}
		return sprintf(
			'<tr data-assignment="%1$d"><td>%2$s</td><td>%3$s</td><td>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td></tr>',
			(int) $a->id,
			$who,
			esc_html( $this->names['plans'][ $a->plan_id ] ?? '' ),
			esc_html( OrgPlan::status_label( $a->status ) ),
			esc_html( $a->org_id > 0 ? ( null === $a->seats ? __( 'Unlimited', 'rooster-lms' ) : Format::number( $a->seats ) ) : '—' ),
			esc_html( Format::date( $a->starts_at ) ),
			esc_html( null === $a->ends_at ? __( 'No end', 'rooster-lms' ) : Format::date( $a->ends_at ) ),
			$actions
		);
	}
}
