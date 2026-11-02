<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Admin\Structure\Pickers;
use RoosterLMS\Admin\Structure\ScreenScope;
use RoosterLMS\Admin\Structure\UnitPaths;
use RoosterLMS\Core\Migrator;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\Level;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\OrgRepository;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\OrgUnit;
use RoosterLMS\Orgs\OrgUnitRepository;
use RoosterLMS\Orgs\OrgUnitService;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

final class UnitsTable extends AdminTable {

	public const ID = 'admin.units';

	public const BULK_ACTION = 'rooster_lms_units_bulk';

	private ?array $counts = null;

	private array $orgs = array();

	private string $lang = '';

	private array $names = array();

	private array $addresses = array();

	private array $paths = array();

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return AdminModule::UNITS_SLUG;
	}

	protected function page_args(): array {
		return $this->archived() ? array( 'status' => 'archived' ) : array();
	}

	public function mode(): string {
		return 'none';
	}

	public function search_live(): bool {
		return true;
	}

	public function archived(): bool {
		return $this->ctx( 'archived' ) > 0;
	}

	private function org_context(): int {
		$org = $this->ctx( 'org' );
		return $org > 0 && isset( Pickers::org_options( false )[ $org ] ) ? $org : 0;
	}

	private function several_orgs(): bool {
		return 0 === Pickers::only_org();
	}

	public function columns(): array {
		$columns = array(
			new Column( 'name', __( 'Name', 'rooster-lms' ), true, 'start', false ),
			new Column( 'path', __( 'Inside', 'rooster-lms' ) ),
			new Column( 'level', __( 'Level or type', 'rooster-lms' ) ),
		);
		if ( $this->several_orgs() ) {
			$columns[] = new Column( 'organisation', __( 'Organisation', 'rooster-lms' ), true );
		}
		$columns[] = new Column( 'address', __( 'Address', 'rooster-lms' ) );
		$columns[] = new Column( 'members', __( 'Members', 'rooster-lms' ), true, 'end' );
		$columns[] = new Column( 'seats', __( 'Seat pool', 'rooster-lms' ), false, 'end' );
		$columns[] = new Column( 'id', __( 'ID', 'rooster-lms' ), true, 'end', true, false );
		return $columns;
	}

	public function filters(): array {
		$filters = array();
		if ( $this->several_orgs() ) {
			$filters[] = new Filter( 'org', __( 'Organisation', 'rooster-lms' ), array( '' => __( 'Any organisation', 'rooster-lms' ) ) + self::string_keys( Pickers::org_options( false ) ) );
		}
		$org_id = $this->org_context() > 0 ? $this->org_context() : Pickers::only_org();
		$org    = $org_id > 0 ? Services::org_repo()->get( $org_id ) : null;
		if ( null !== $org ) {
			$units = Pickers::unit_options( $org );
			if ( array() !== $units ) {
				$filters[] = new Filter( 'unit', UnitLabels::unit_word( $org ), array( '' => UnitLabels::units_phrase( $org, 'any' ) ) + self::string_keys( $units ) );
			}
		}
		return $filters;
	}

	private static function string_keys( array $options ): array {
		$out = array();
		foreach ( $options as $id => $label ) {
			$out[ (string) $id ] = $label;
		}
		return $out;
	}

	public function search_label(): string {
		return __( 'Search units', 'rooster-lms' );
	}

	public function default_order(): array {
		return array( 'organisation', 'asc' );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Units of every organisation', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		if ( $filtered ) {
			return parent::empty_text( true );
		}
		return $this->archived() ? __( 'No archived units.', 'rooster-lms' ) : __( 'No units yet.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-units-list';
	}

	public function bulk(): array {
		return Bulk::standard( $this->archived() ? 'archived' : 'active' );
	}

	public function bulk_fields(): array {
		return Bulk::fields( self::BULK_ACTION );
	}

	public function can_view( int $user_id, array $context ): bool {
		return self::user_can( $user_id, AdminModule::ORGS_CAP );
	}

	private function base_where(): SqlPart {
		global $wpdb;
		return SqlPart::of( 'u.depth > 0 AND o.status NOT IN (%d, %d)', OrgStatus::DELETED->value, OrgStatus::PENDING->value )->add( ScreenScope::unit_where( 'u.org_id', 'u.id' ) );
	}

	public function view_counts(): array {
		if ( null === $this->counts ) {
			global $wpdb;
			$this->counts = array();
			foreach ( Db::rows( SqlPart::of( 'SELECT u.state, COUNT(*) AS n FROM %i u JOIN %i o ON o.id = u.org_id WHERE ', Db::table( 'org_units' ), Db::table( 'orgs' ) )->add( $this->base_where() )->add( ' GROUP BY u.state' ) ) as $row ) {
				$this->counts[ (int) $row['state'] ] = (int) $row['n'];
			}
		}
		return $this->counts;
	}

	private static function name_sql( string $lang ): array {
		$none = array(
			'join'       => SqlPart::of( '' ),
			'label'      => 'u.name',
			'translated' => '',
		);
		if ( Strings::writes_stored( $lang ) ) {
			return $none;
		}
		$sql = Providers::current()->string_sql( Strings::group( TextObject::LOCATION ), Strings::string_name_sql( TextObject::LOCATION, 'u.id' ), $lang, 'rlu' );
		if ( $sql['join']->is_empty() ) {
			return $none;
		}
		return array(
			'join'       => $sql['join'],
			'label'      => 'COALESCE(' . $sql['value'] . ', u.name)',
			'translated' => $sql['value'],
		);
	}

	public function page( TableQuery $q ): TablePage {
		global $wpdb;
		$this->lang = Names::display_language();
		$orgs       = OrgRepository::name_sql( $this->lang );
		$units      = self::name_sql( $this->lang );
		$state      = $this->archived() ? OrgUnit::ARCHIVED : OrgUnit::ACTIVE;
		$from       = SqlPart::of( '%i u JOIN %i o ON o.id = u.org_id', Db::table( 'org_units' ), Db::table( 'orgs' ) )->add( $orgs['join']->add( $units['join'] ) );
		$where      = $this->base_where()->add( SqlPart::of( ' AND u.state = %d', $state ) );
		$org        = (int) $q->filter( 'org' );
		if ( $org > 0 ) {
			$where = $where->add( SqlPart::of( ' AND u.org_id = %d', $org ) );
		}
		$unit = (int) $q->filter( 'unit' );
		if ( $unit > 0 ) {
			$where = $where->add( OrgUnitRepository::subtree_where( 'u.id', array( $unit ) ) );
		}
		if ( '' !== $q->search ) {
			$like   = '%' . $wpdb->esc_like( $q->search ) . '%';
			$where = $where->add( '' !== $units['translated']
				? SqlPart::of( ' AND ( u.name LIKE %s OR u.address LIKE %s OR ', $like, $like )->add( $units['translated'] )->add( SqlPart::of( ' LIKE %s )', $like ) )
				: SqlPart::of( ' AND ( u.name LIKE %s OR u.address LIKE %s )', $like, $like ) );
		}
		$members = SqlPart::of( '( SELECT COUNT(*) FROM %i m WHERE m.org_id = u.org_id AND m.left_at IS NULL AND m.location_id = u.id )', Db::table( 'org_members' ) );
		if ( Migrator::placements_ready() ) {
			$members = SqlPart::of( '( ' )->add( $members )->add( ' + ' )->add( Services::placement_repo()->open_extras_at_sql( 'u.id' ) )->add( ' )' );
		}
		$select = SqlPart::of( 'u.*, ' . $orgs['label'] . ' AS rl_org, ' . $units['label'] . ' AS rl_name, ' )->add( $members )->add( ' AS rl_members, ' )->add( SqlPart::of( '( SELECT p.state FROM %i p WHERE p.id = u.parent_id ) AS rl_parent_state, ( SELECT COUNT(*) FROM %i c WHERE c.parent_id = u.id AND c.state = %d ) AS rl_children, ', Db::table( 'org_units' ), Db::table( 'org_units' ), OrgUnit::ACTIVE ) )->add( UnitPaths::select( 'u.id' ) );
		$dir    = 'desc' === $q->order ? 'DESC' : 'ASC';
		$tree  = SqlPart::of( "( SELECT GROUP_CONCAT( LPAD( a.position, 5, '0' ), '.', LPAD( a.id, 20, '0' ) ORDER BY pp.depth DESC SEPARATOR '/' ) FROM %i pp JOIN %i a ON a.id = pp.ancestor_id WHERE pp.descendant_id = u.id )", Db::table( 'org_unit_paths' ), Db::table( 'org_units' ) );
		$order = match ( $q->orderby ) {
			'name' => SqlPart::of( 'rl_name ' . $dir . ', u.id ' . $dir ),
			'members' => SqlPart::of( 'rl_members ' . $dir . ', u.id ' . $dir ),
			'id' => SqlPart::of( 'u.id ' . $dir ),
			default => SqlPart::of( 'rl_org ' . $dir . ', u.org_id ' . $dir . ', ' )->add( $tree )->add( ' ASC' ),
		};
		$rows  = Db::rows( SqlPart::of( 'SELECT ' )->add( $select )->add( ' FROM ' )->add( $from )->add( ' WHERE ' )->add( $where )->add( ' ORDER BY ' )->add( $order )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) ) );
		$total = $q->filtered()
			? $this->counted( $q, count( $rows ), static fn(): int => (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM ' )->add( $from )->add( ' WHERE ' )->add( $where ) ) )
			: (int) ( $this->view_counts()[ $state ] ?? 0 );
		$this->read_page( $rows );
		return new TablePage( $rows, $total );
	}

	private function read_page( array $rows ): void {
		$org_ids = array();
		$chains  = array();
		$parents = array();
		$all     = array();
		foreach ( $rows as $row ) {
			$id                              = (int) $row['id'];
			$org_ids[ (int) $row['org_id'] ] = true;
			$chain                           = array_values( array_filter( array_map( 'intval', explode( ',', (string) ( $row['rl_chain'] ?? '' ) ) ) ) );
			$chains[ $id ]                   = $chain;
			$parents[ $id ]                  = implode( ',', array_slice( $chain, 0, -1 ) );
			foreach ( $chain as $unit_id ) {
				$all[ $unit_id ] = true;
			}
		}
		$this->orgs = array() === $org_ids ? array() : Services::org_repo()->get_many( array_keys( $org_ids ) );
		$repo       = Services::org_unit_repo();
		$units      = array() === $all ? array() : $repo->get_many( array_keys( $all ) );
		if ( ! ScreenScope::site_wide() ) {
			OrgScope::for_user( get_current_user_id() )->prime_units( array_keys( $all ) );
		}
		$plain = array_values( array_filter( $units, static fn( OrgUnit $u ): bool => ! $u->is_root() ) );
		$names       = UnitLabels::names( $plain, $this->lang );
		$this->paths = UnitPaths::labels( $parents, $this->lang );
		$this->names = array();
		$addresses   = array();
		foreach ( array_keys( $chains ) as $id ) {
			$this->names[ $id ] = (string) ( $names[ $id ] ?? '' );
			$addresses[ $id ]   = (string) ( $units[ $id ]->address ?? '' );
		}
		$this->addresses = Strings::writes_stored( $this->lang ) || array() === $addresses
			? $addresses
			: Services::strings()->translate_many( TextObject::LOCATION, $addresses, $this->lang, 'address' );
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) || ! isset( $row['id'] ) ) {
			return '';
		}
		$unit = OrgUnit::from_row( $row );
		$org  = $this->orgs[ $unit->org_id ] ?? null;
		if ( null === $org ) {
			return '';
		}
		$name   = (string) ( $this->names[ $unit->id ] ?? '' );
		$name   = '' !== $name ? $name : (string) ( $row['rl_name'] ?? $unit->name );
		$under  = null !== ( $row['rl_parent_state'] ?? null ) && OrgUnit::ACTIVE !== (int) $row['rl_parent_state'];
		$edit   = AdminModule::page_url(
			AdminModule::UNITS_SLUG,
			array(
				'action' => 'edit',
				'id'     => $unit->id,
			)
		);
		$path   = (string) ( $this->paths[ $unit->id ] ?? '' );
		$cells  = '<td>' . esc_html( '' !== $path ? $path : '—' ) . '</td>';
		$cells .= '<td>' . self::level_cell( $org, $unit, $this->lang ) . '</td>';
		if ( $this->several_orgs() ) {
			$cells .= '<td><a href="' . esc_url( self::tab( $org->id, array() ) ) . '">' . esc_html( (string) ( $row['rl_org'] ?? $org->name ) ) . '</a></td>';
		}
		$address = (string) ( $this->addresses[ $unit->id ] ?? $unit->address );
		$cells  .= '<td>' . esc_html( '' !== $address ? $address : '—' ) . '</td>';
		$cells  .= '<td>' . esc_html( Format::number( (int) ( $row['rl_members'] ?? 0 ) ) ) . '</td>';
		$cells  .= '<td>' . esc_html( null === $unit->seat_limit ? '—' : Format::number( $unit->seat_limit ) ) . '</td>';
		$cells  .= '<td>' . (int) $unit->id . '</td>';
		$actions = self::actions( $org, $unit, $name, $edit, $under, (int) ( $row['rl_children'] ?? 0 ) > 0, (string) ( $row['rl_org'] ?? $org->name ), $this->lang, (int) ( $row['rl_members'] ?? 0 ) );
		return sprintf(
			'<tr data-unit="%1$d" data-org="%2$d" data-state="%3$s">%4$s<td><strong>%5$s</strong>%6$s%7$s</td>%8$s</tr>',
			(int) $unit->id,
			(int) $org->id,
			esc_attr( $unit->is_active() ? 'active' : 'archived' ),
			/* translators: %s: the name of a unit of an organisation's structure. */
			array() === $actions ? '<td class="rooster-lms-table__check"></td>' : DataTable::check_cell( $unit->id, sprintf( __( 'Select %s', 'rooster-lms' ), $name ) ),
			$unit->is_active() ? '<a class="row-title" href="' . esc_url( $edit ) . '">' . esc_html( $name ) . '</a>' : esc_html( $name ),
			$under ? ' <span class="rooster-lms-muted">' . esc_html__( '(the unit above it is archived)', 'rooster-lms' ) . '</span>' : '',
			RowActions::html( $actions ),
			$cells
		);
	}

	public static function level_cell( Org $org, OrgUnit $unit, string $lang ): string {
		$type = UnitLabels::type_of( $org, $unit );
		$icon = $org->settings->type_mode() ? (string) ( $org->settings->type( $type )?->icon ?? '' ) : (string) ( $org->settings->level( $unit->depth )?->icon ?? '' );
		return ( '' !== $icon ? \RoosterLMS\UI\UnitIcon::svg( $icon ) . ' ' : '' ) . esc_html( UnitLabels::label( $org, $unit, false, $lang ) );
	}

	public static function tab( int $org_id, array $args ): string {
		return AdminModule::page_url(
			AdminModule::ORGS_SLUG,
			array(
				'action' => 'edit',
				'org'    => $org_id,
				'tab'    => 'structure',
			) + $args
		);
	}

	public static function actions( Org $org, OrgUnit $unit, string $name, string $edit, bool $under, bool $children, string $org_name, string $lang, int $members = -1 ): array {
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster capabilities (Core\Capabilities::SITE, UNIT_META).
		if ( ! current_user_can( AdminModule::ORGS_CAP ) && ! current_user_can( 'rooster_lms_manage_unit', $org->id, $unit->parent_id ) ) {
			return array();
		}
		/* translators: %s: an organisation's name. */
		$open = RowActions::link( sprintf( __( 'Open in %s', 'rooster-lms' ), $org_name ), self::tab( $org->id, $unit->is_active() ? array( 'unit' => $unit->id ) : array() ) . ( $unit->is_active() ? '#rooster-lms-unit-panel' : '#rooster-lms-units-archived' ), false, 'view' );
		$out  = array();
		if ( ! $unit->is_active() ) {
			if ( ! $under ) {
				$above  = Services::org_unit_repo()->get( $unit->parent_id );
				$retype = OrgUnitService::restore_types( $org, $unit, $above );
				foreach ( $retype as $type ) {
					/* translators: %s: the name of a unit type, already in quotes. */
					$out[] = array( 'key' => 'restore' ) + RowActions::action( sprintf( __( 'Restore as %s', 'rooster-lms' ), '“' . UnitLabels::label( $org, $type->id, false, $lang ) . '”' ), 'rooster_lms_unit_restore', $unit->id, array( 'type_id' => $type->id ) );
				}
				if ( array() === $retype ) {
					$out[] = RowActions::restore( 'rooster_lms_unit_restore', $unit->id );
				}
			}
			$out[] = RowActions::delete( 'rooster_lms_unit_delete', $unit->id, $name );
			$out[] = $open;
			return $out;
		}
		$type  = UnitLabels::type_of( $org, $unit );
		$out[] = RowActions::edit( $edit );
		if ( $unit->depth < OrgUnitService::MAX_DEPTH && UnitLabels::has_children_types( $org, $unit ) ) {
			$out[] = RowActions::link(
				__( 'Add below', 'rooster-lms' ),
				AdminModule::page_url(
					AdminModule::UNITS_SLUG,
					array(
						'action' => 'new',
						'org'    => $org->id,
						'unit'   => $unit->id,
					)
				),
				false,
				'add'
			);
		}
		if ( UnitLabels::allows_type( $org, $type, Level::ALLOWS_WALLET ) ) {
			$out[] = RowActions::link(
				__( 'Seat pool', 'rooster-lms' ),
				AdminModule::page_url(
					AdminModule::SEAT_POOLS_SLUG,
					array(
						'action' => 'edit',
						'id'     => $unit->id,
					)
				),
				false,
				'pool'
			);
		}
		if ( UnitLabels::allows_type( $org, $type, Level::ALLOWS_MANAGERS ) ) {
			$out[] = RowActions::link(
				__( 'Roles', 'rooster-lms' ),
				AdminModule::page_url(
					AdminModule::UNIT_ROLES_SLUG,
					array(
						'unit' => $unit->id,
						'org'  => $org->id,
					)
				),
				false,
				'roles'
			);
		}
		if ( ! $children ) {
			$ask = UnitLabels::phrase_for( $org, 'confirm_archive', $type, $lang );
			if ( $members >= 0 ) {
				/* translators: %s: the number of people placed at a unit. */
				$ask .= ' ' . sprintf( __( 'Members placed here: %s.', 'rooster-lms' ), Format::number( $members ) );
			}
			$out[] = array( 'key' => 'archive' ) + RowActions::action( __( 'Archive', 'rooster-lms' ), 'rooster_lms_unit_archive', $unit->id, array(), $ask );
		}
		$out[] = RowActions::delete( 'rooster_lms_unit_delete', $unit->id, $name );
		$out[] = $open;
		return $out;
	}
}
