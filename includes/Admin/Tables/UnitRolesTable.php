<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Admin\Structure\Pickers;
use RoosterLMS\Admin\Structure\ScreenScope;
use RoosterLMS\Admin\Structure\UnitPaths;
use RoosterLMS\Admin\Structure\UnitRolesPage;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Names;
use RoosterLMS\Orgs\ManagerTitles;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\OrgRepository;
use RoosterLMS\Orgs\OrgSettings;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\Orgs\OrgUnitRepository;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\UI\BulkAction;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class UnitRolesTable extends AdminTable {

	public const ID = 'admin.unit-roles';

	public const REVOKE = 'revoke';

	private const ROLES = array(
		'manager'    => MemberRole::MANAGER,
		'instructor' => MemberRole::INSTRUCTOR,
		'reporter'   => MemberRole::REPORTER,
	);

	private array $paths = array();

	private array $days = array();

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return AdminModule::UNIT_ROLES_SLUG;
	}

	protected function page_args(): array {
		return $this->history() ? array( 'status' => 'history' ) : array();
	}

	public function history(): bool {
		return $this->ctx( 'history' ) > 0;
	}

	private function many_orgs(): bool {
		return 0 === Pickers::only_org();
	}

	public function columns(): array {
		$out = array(
			new Column( 'person', __( 'Person', 'rooster-lms' ), true, 'start', false ),
			new Column( 'roles', __( 'Roles', 'rooster-lms' ) ),
			new Column( 'unit', __( 'Unit', 'rooster-lms' ), true ),
		);
		if ( $this->many_orgs() ) {
			$out[] = new Column( 'org', __( 'Organisation', 'rooster-lms' ) );
		}
		$out[] = new Column( 'from', __( 'From', 'rooster-lms' ), true );
		$out[] = new Column( 'until', __( 'Until', 'rooster-lms' ), true );
		$out[] = new Column( 'state', __( 'State', 'rooster-lms' ) );
		$out[] = new Column( 'id', __( 'ID', 'rooster-lms' ), true, 'end', true, false );
		return $out;
	}

	public function mode(): string {
		return 'none';
	}

	public function search_live(): bool {
		return true;
	}

	public function filters(): array {
		$out = array();
		if ( $this->many_orgs() ) {
			$out[] = new Filter( 'org', __( 'Organisation', 'rooster-lms' ), array( '' => __( 'Any organisation', 'rooster-lms' ) ) + Pickers::org_options( false ) );
		}
		$org = $this->ctx( 'org' ) > 0 ? Services::org_repo()->get( $this->ctx( 'org' ) ) : null;
		if ( null !== $org ) {
			$out[] = new Filter( 'unit', __( 'Unit', 'rooster-lms' ), array( '' => UnitLabels::units_phrase( $org, 'any', Names::display_language() ) ) + Pickers::unit_options( $org ) );
		}
		$roles = array( '' => __( 'Any role', 'rooster-lms' ) );
		foreach ( self::ROLES as $key => $role ) {
			$roles[ $key ] = $role->label();
		}
		$out[] = new Filter( 'role', __( 'Role', 'rooster-lms' ), $roles );
		return $out;
	}

	public function search_label(): string {
		return __( 'Search people', 'rooster-lms' );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Unit roles', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		if ( $filtered ) {
			return __( 'No role assignment matches these filters.', 'rooster-lms' );
		}
		return $this->history() ? __( 'No role has been revoked yet.', 'rooster-lms' ) : __( 'No one has a role on a unit yet.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-unit-roles-table';
	}

	public function bulk(): array {
		return $this->history() ? array() : array( new BulkAction( self::REVOKE, __( 'Revoke', 'rooster-lms' ), 'destructive', __( 'Revoke the selected roles? The people stay members of their organisations.', 'rooster-lms' ) ) );
	}

	public function bulk_fields(): array {
		return Bulk::fields( UnitRolesPage::BULK );
	}

	public function can_view( int $user_id, array $context ): bool {
		return self::user_can( $user_id, AdminModule::ORGS_CAP );
	}

	public function where( TableQuery $q ): SqlPart {
		global $wpdb;
		$where = SqlPart::of( ( $this->history() ? 'ra.open_slot IS NULL' : 'ra.open_slot = 1' ) )->add( SqlPart::of( ' AND o.status NOT IN (%d, %d)', OrgStatus::DELETED->value, OrgStatus::PENDING->value ) )->add( ScreenScope::unit_where( 'ra.org_id', 'ra.unit_id' ) );
		$org   = $this->many_orgs() ? (int) $q->filter( 'org' ) : Pickers::only_org();
		if ( $org > 0 ) {
			$where = $where->add( SqlPart::of( ' AND ra.org_id = %d', $org ) );
		}
		$unit = (int) $q->filter( 'unit' );
		if ( $unit > 0 && $org === $this->ctx( 'org' ) ) {
			$where = $where->add( OrgUnitRepository::subtree_where( 'ra.unit_id', array( $unit ) ) );
		}
		$role = self::ROLES[ (string) $q->filter( 'role' ) ] ?? null;
		if ( null !== $role ) {
			$where = $where->add( SqlPart::of( ' AND ( ra.roles & %d ) <> 0', $role->value ) );
		}
		if ( '' !== $q->search ) {
			$like   = '%' . $wpdb->esc_like( $q->search ) . '%';
			$where = $where->add( SqlPart::of( ' AND ( pu.display_name LIKE %s OR pu.user_email LIKE %s )', $like, $like ) );
		}
		return $where;
	}

	public function page( TableQuery $q ): TablePage {
		global $wpdb;
		$lang  = Names::display_language();
		$names = OrgRepository::name_sql( $lang );
		$from  = SqlPart::of( '%i ra JOIN %i o ON o.id = ra.org_id', Db::table( 'role_assignments' ), Db::table( 'orgs' ) )->add( $names['join'] )->add( SqlPart::of( ' LEFT JOIN %i pu ON pu.ID = ra.user_id LEFT JOIN %i ou ON ou.id = ra.unit_id', $wpdb->users, Db::table( 'org_units' ) ) );
		$where = $this->where( $q );
		$dir   = 'desc' === $q->order ? 'DESC' : 'ASC';
		$order = match ( $q->orderby ) {
			'person' => 'pu.display_name ' . $dir . ', ra.id ' . $dir,
			'unit' => 'ou.name ' . $dir . ', rl_org ' . $dir . ', ra.id ' . $dir,
			'from' => 'ra.starts_on ' . $dir . ', ra.id ' . $dir,
			'until' => 'ra.ends_on ' . $dir . ', ra.id ' . $dir,
			'id' => 'ra.id ' . $dir,
			default => 'rl_org ASC, ra.org_id ASC, ou.name ASC, pu.display_name ASC, ra.id ASC',
		};
		$rows   = Db::rows(
			SqlPart::of( 'SELECT ra.*, pu.display_name AS rl_person, pu.user_email AS rl_email, ' . $names['label'] . ' AS rl_org, o.timezone AS rl_timezone, o.settings AS rl_settings, ou.type_id AS rl_type, ou.depth AS rl_depth, ' )->add( UnitPaths::select( 'ra.unit_id' ) )->add( ' FROM ' )->add( $from )->add( ' WHERE ' )->add( $where )->add( ' ORDER BY ' . $order )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) )
		);
		$total  = $this->counted( $q, count( $rows ), static fn(): int => (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM ' )->add( $from )->add( ' WHERE ' )->add( $where ) ) );
		$chains = array();
		foreach ( $rows as $row ) {
			$chains[ (int) $row['id'] ] = isset( $row['rl_chain'] ) ? (string) $row['rl_chain'] : '';
		}
		$this->paths = array() === $chains ? array() : UnitPaths::labels( $chains, $lang );
		$this->days  = array();
		return new TablePage( $rows, $total );
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		$id     = (int) $row['id'];
		$org_id = (int) $row['org_id'];
		$unit   = (int) $row['unit_id'];
		$person = isset( $row['rl_person'] ) && '' !== (string) $row['rl_person'] ? (string) $row['rl_person'] : '#' . (int) $row['user_id'];
		$email  = (string) ( $row['rl_email'] ?? '' );
		$org    = (string) ( $row['rl_org'] ?? '' );
		$path   = $this->paths[ $id ] ?? '';
		$roles  = implode( ', ', ManagerTitles::labels_with( (int) $row['roles'], ManagerTitles::for_settings( $org_id, OrgSettings::from_json( (string) ( $row['rl_settings'] ?? '' ) ), (int) ( $row['rl_type'] ?? 0 ), (int) ( $row['rl_depth'] ?? 1 ) ) ) );
		$starts = isset( $row['starts_on'] ) && '' !== (string) $row['starts_on'] ? (string) $row['starts_on'] : null;
		$ends   = isset( $row['ends_on'] ) && '' !== (string) $row['ends_on'] ? (string) $row['ends_on'] : null;
		$open   = null !== ( $row['open_slot'] ?? null );
		$people = AdminModule::page_url(
			AdminModule::ORGS_SLUG,
			array_filter(
				array(
					'action' => 'edit',
					'org'    => $org_id,
					'tab'    => 'members',
					's'      => $email,
				)
			)
		);
		$edit   = UnitRolesPage::url(
			array(
				'action' => 'edit',
				'id'     => $id,
			)
		);
		$items  = $open ? self::actions( $id, $org_id, $unit, $org ) : array( RowActions::link( __( 'View', 'rooster-lms' ), $edit, false, 'view' ) );
		array_splice( $items, 1, 0, array( RowActions::link( __( 'Open member', 'rooster-lms' ), $people, false, 'member' ) ) );
		$cells  = '<td><strong><a class="row-title" href="' . esc_url( $edit ) . '">' . esc_html( $person ) . '</a></strong>'
			. ( '' !== $email ? '<br /><span class="description">' . esc_html( $email ) . '</span>' : '' )
			. RowActions::html( $items ) . '</td>';
		$cells .= '<td>' . esc_html( $roles ) . '</td>';
		$cells .= '<td>' . esc_html( '' !== $path ? $path : '#' . $unit ) . '</td>';
		if ( $this->many_orgs() ) {
			$cells .= '<td><a href="' . esc_url(
				AdminModule::page_url(
					AdminModule::ORGS_SLUG,
					array(
						'action' => 'edit',
						'org'    => $org_id,
					)
				)
			) . '">' . esc_html( $org ) . '</a></td>';
		}
		$cells .= '<td>' . esc_html( null === $starts ? '—' : Markup::day( $starts ) ) . '</td>';
		$cells .= '<td>' . esc_html( null === $ends ? '—' : Markup::day( $ends ) ) . '</td>';
		$cells .= '<td>' . self::state_badge( $open, $starts, $ends, $this->today( $org_id, (string) ( $row['rl_timezone'] ?? '' ) ), isset( $row['revoked_at'] ) ? (string) $row['revoked_at'] : null ) . '</td>';
		$cells .= '<td>' . esc_html( (string) $id ) . '</td>';
		$check  = $this->history() ? '' : DataTable::check_cell(
			$id,
			/* translators: %s: a person's name. */
			sprintf( __( 'Select %s', 'rooster-lms' ), $person )
		);
		return '<tr data-assignment="' . esc_attr( (string) $id ) . '" data-org="' . esc_attr( (string) $org_id ) . '">' . $check . $cells . '</tr>';
	}

	public static function actions( int $id, int $org_id, int $unit_id, string $org_name ): array {
		return array(
			RowActions::edit(
				UnitRolesPage::url(
					array(
						'action' => 'edit',
						'id'     => $id,
					)
				)
			),
			RowActions::action( __( 'Revoke', 'rooster-lms' ), UnitRolesPage::REVOKE, $id, array(), __( 'Revoke these roles? The person stays a member of the organisation.', 'rooster-lms' ), true ),
			RowActions::link(
				__( 'Open unit', 'rooster-lms' ),
				AdminModule::page_url(
					AdminModule::UNITS_SLUG,
					array(
						'action' => 'edit',
						'id'     => $unit_id,
					)
				),
				false,
				'unit'
			),
			RowActions::link(
				/* translators: %s: organisation name. */
				sprintf( __( 'Open in %s', 'rooster-lms' ), '' !== $org_name ? $org_name : __( 'the organisation', 'rooster-lms' ) ),
				UnitRolesPage::tab_url( $org_id, $unit_id ),
				false,
				'tab'
			),
		);
	}

	public static function state_badge( bool $open, ?string $starts, ?string $ends, string $today, ?string $revoked_at ): string {
		if ( ! $open ) {
			$day = Format::date( $revoked_at );
			/* translators: %s: a date. */
			return Ui::badge( '' !== $day ? sprintf( __( 'Revoked on %s', 'rooster-lms' ), $day ) : __( 'Revoked', 'rooster-lms' ), 'secondary sm' );
		}
		if ( null !== $ends && $ends < $today ) {
			return Ui::badge( __( 'Ended', 'rooster-lms' ), 'secondary sm' );
		}
		if ( null !== $starts && $starts > $today ) {
			return Ui::badge( __( 'Starts later', 'rooster-lms' ), 'warning sm' );
		}
		return Ui::badge( __( 'In force', 'rooster-lms' ), 'success sm' );
	}

	public function today( int $org_id, string $timezone ): string {
		if ( ! isset( $this->days[ $org_id ] ) ) {
			$this->days[ $org_id ] = self::day_in( $timezone );
		}
		return $this->days[ $org_id ];
	}

	public static function day_in( string $timezone ): string {
		$zone = wp_timezone();
		if ( '' !== $timezone ) {
			try {
				$zone = new \DateTimeZone( $timezone );
			} catch ( \Exception $e ) {
				unset( $e );
			}
		}
		return (string) wp_date( 'Y-m-d', Clock::timestamp(), $zone );
	}
}
