<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Admin\Structure\Pickers;
use RoosterLMS\Admin\Structure\ScreenScope;
use RoosterLMS\Admin\Structure\SeatPoolsPage;
use RoosterLMS\Admin\Structure\UnitPaths;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Names;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\OrgRepository;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\Orgs\OrgUnit;
use RoosterLMS\UI\BulkAction;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class SeatPoolsTable extends AdminTable {

	public const ID = 'admin.seat-pools';

	public const CLEAR = 'clear';

	private array $labels = array();

	private array $learners = array();

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return AdminModule::SEAT_POOLS_SLUG;
	}

	private function many_orgs(): bool {
		return 0 === Pickers::only_org();
	}

	public function columns(): array {
		$out = array(
			new Column( 'unit', __( 'Unit', 'rooster-lms' ), true, 'start', false ),
			new Column( 'path', __( 'Path', 'rooster-lms' ) ),
		);
		if ( $this->many_orgs() ) {
			$out[] = new Column( 'org', __( 'Organisation', 'rooster-lms' ), true );
		}
		$out[] = new Column( 'seats', __( 'Seats', 'rooster-lms' ), true, 'end' );
		$out[] = new Column( 'learners', __( 'Learners', 'rooster-lms' ), false, 'end' );
		$out[] = new Column( 'free', _x( 'Free', 'free seats of a seat pool', 'rooster-lms' ), true, 'end' );
		$out[] = new Column( 'nested', __( 'Nested in', 'rooster-lms' ) );
		$out[] = new Column( 'id', __( 'ID', 'rooster-lms' ), true, 'end', true, false );
		return $out;
	}

	public function filters(): array {
		return $this->many_orgs()
			? array( new Filter( 'org', __( 'Organisation', 'rooster-lms' ), array( '' => __( 'Any organisation', 'rooster-lms' ) ) + Pickers::org_options( false ) ) )
			: array();
	}

	public function local_filters(): array {
		return $this->many_orgs() ? array( 'org' => array() ) : array();
	}

	public function filter_values( mixed $row ): array {
		return is_array( $row ) ? array( 'org' => array( (string) (int) ( $row['org_id'] ?? 0 ) ) ) : array();
	}

	public function local_sorts(): array {
		$number = array(
			'type' => 'number',
			'tie'  => 'dir',
		);
		return array(
			'unit'  => array(
				'type' => 'text',
				'tie'  => 'dir',
			),
			'seats' => $number,
			'free'  => $number,
			'id'    => array(
				'type' => 'number',
				'tie'  => '',
			),
		);
	}

	public function sort_values( mixed $row ): array {
		if ( ! is_array( $row ) ) {
			return array();
		}
		$id = (int) $row['id'];
		return array(
			'_id'   => $id,
			'unit'  => (string) $row['name'],
			'seats' => (int) $row['seat_limit'],
			'free'  => max( 0, (int) $row['seat_limit'] - ( $this->learners[ $id ] ?? 0 ) ),
			'id'    => $id,
		);
	}

	public function search_label(): string {
		return __( 'Search units', 'rooster-lms' );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Seat pools', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return $filtered ? __( 'No seat pool matches these filters.', 'rooster-lms' ) : __( 'No unit has a seat pool yet.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-seat-pools-table';
	}

	public function bulk(): array {
		return array( new BulkAction( self::CLEAR, _x( 'Clear', 'remove a seat pool', 'rooster-lms' ), 'destructive', __( 'Remove the selected seat pools? The units\' learners then count only against the pools above them.', 'rooster-lms' ) ) );
	}

	public function bulk_fields(): array {
		return Bulk::fields( SeatPoolsPage::BULK );
	}

	public function can_view( int $user_id, array $context ): bool {
		return self::user_can( $user_id, AdminModule::ORGS_CAP );
	}

	public function where( TableQuery $q ): SqlPart {
		global $wpdb;
		$where = SqlPart::of( 'u.state = %d AND u.depth > 0 AND u.seat_limit IS NOT NULL AND o.status NOT IN (%d, %d)', OrgUnit::ACTIVE, OrgStatus::DELETED->value, OrgStatus::PENDING->value )->add( ScreenScope::unit_where( 'u.org_id', 'u.id' ) );
		$org   = $this->many_orgs() ? (int) $q->filter( 'org' ) : Pickers::only_org();
		if ( $org > 0 ) {
			$where = $where->add( SqlPart::of( ' AND u.org_id = %d', $org ) );
		}
		if ( '' !== $q->search ) {
			$where = $where->add( SqlPart::of( ' AND u.name LIKE %s', '%' . $wpdb->esc_like( $q->search ) . '%' ) );
		}
		return $where;
	}

	private static function learners_sql(): SqlPart {
		global $wpdb;
		$extras = Services::placement_repo()->pool_extras_only_sql( 'u.id', 'u.org_id', MemberRole::LEARNER->value );
		return SqlPart::of( '( ( SELECT COUNT(*) FROM ' )->add( SqlPart::of( '%i m WHERE m.org_id = u.org_id AND m.left_at IS NULL AND ( m.roles & %d ) <> 0 AND m.location_id IN ( SELECT pm.descendant_id FROM %i pm WHERE pm.ancestor_id = u.id )', Db::table( 'org_members' ), MemberRole::LEARNER->value, Db::table( 'org_unit_paths' ) ) )->add( ' ) + ' )->add( $extras )->add( ' )' );
	}

	public function page( TableQuery $q ): TablePage {
		global $wpdb;
		$lang  = Names::display_language();
		$names = OrgRepository::name_sql( $lang );
		$from  = SqlPart::of( '%i u JOIN %i o ON o.id = u.org_id', Db::table( 'org_units' ), Db::table( 'orgs' ) )->add( $names['join'] );
		$where = $this->where( $q );
		$dir   = 'desc' === $q->order ? 'DESC' : 'ASC';
		$order = match ( $q->orderby ) {
			'unit' => 'u.name ' . $dir . ', u.id ' . $dir,
			'org' => 'rl_org ' . $dir . ', u.org_id ' . $dir . ', u.name ' . $dir . ', u.id ' . $dir,
			'seats' => 'u.seat_limit ' . $dir . ', u.id ' . $dir,
			'free' => 'GREATEST( 0, u.seat_limit - rl_learners ) ' . $dir . ', u.id ' . $dir,
			'id' => 'u.id ' . $dir,
			default => 'rl_org ASC, u.org_id ASC, u.depth ASC, u.position ASC, u.id ASC',
		};
		$rows  = Db::rows(
			SqlPart::of( 'SELECT u.*, ' . $names['label'] . ' AS rl_org, o.seat_limit AS rl_org_seats, ' )->add( self::learners_sql() )->add( ' AS rl_learners, ' )->add( UnitPaths::select( 'u.id' ) )->add( ' FROM ' )->add( $from )->add( ' WHERE ' )->add( $where )->add( ' ORDER BY ' . $order )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) )
		);
		$total = $this->counted( $q, count( $rows ), static fn(): int => (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM ' )->add( $from )->add( ' WHERE ' )->add( $where ) ) );
		$chains         = array();
		$this->learners = array();
		foreach ( $rows as $row ) {
			$id            = (int) $row['id'];
			$chain         = isset( $row['rl_chain'] ) ? (string) $row['rl_chain'] : '';
			$chains[ $id ] = $chain;
			foreach ( explode( ',', $chain ) as $unit ) {
				if ( (int) $unit > 0 ) {
					$chains[ 'u' . (int) $unit ] = (string) (int) $unit;
				}
			}
			$this->learners[ $id ] = (int) ( $row['rl_learners'] ?? 0 );
		}
		$this->labels = array() === $chains ? array() : UnitPaths::labels( $chains, $lang );
		return new TablePage( $rows, $total );
	}

	public function search_text( mixed $row ): string {
		return is_array( $row ) ? self::search_text_of( array( $row['name'] ?? '' ) ) : '';
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		$id       = (int) $row['id'];
		$org_id   = (int) $row['org_id'];
		$seats    = (int) $row['seat_limit'];
		$learners = $this->learners[ $id ] ?? 0;
		$free     = max( 0, $seats - $learners );
		$name     = (string) ( $this->labels[ 'u' . $id ] ?? '' );
		$name     = '' !== $name ? $name : (string) $row['name'];
		$org      = (string) ( $row['rl_org'] ?? '' );
		$edit     = SeatPoolsPage::url(
			array(
				'action' => 'edit',
				'id'     => $id,
			)
		);
		$cells    = '<td><strong><a class="row-title" href="' . esc_url( $edit ) . '">' . esc_html( $name ) . '</a></strong>'
			. RowActions::html( self::actions( $id, $org_id, $org ) ) . '</td>';
		$cells   .= '<td>' . esc_html( (string) ( $this->labels[ $id ] ?? '' ) ) . '</td>';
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
		$cells .= '<td>' . esc_html( Format::number( $seats ) ) . '</td>';
		$cells .= '<td>' . esc_html( Format::number( $learners ) ) . '</td>';
		$cells .= '<td>' . esc_html( Format::number( $free ) ) . ( 0 === $free ? ' ' . Ui::badge( __( 'Full', 'rooster-lms' ), 'destructive sm' ) : '' ) . '</td>';
		$cells .= '<td>' . esc_html( $this->nested_in( (string) ( $row['rl_chain'] ?? '' ), $id, isset( $row['rl_org_seats'] ) ? (int) $row['rl_org_seats'] : null ) ) . '</td>';
		$cells .= '<td>' . esc_html( (string) $id ) . '</td>';
		return '<tr data-unit="' . esc_attr( (string) $id ) . '" data-org="' . esc_attr( (string) $org_id ) . '"' . ( 0 === $free ? ' data-full="1"' : '' ) . ' data-rl-text="' . esc_attr( $this->search_text( $row ) ) . '">'
			/* translators: %s: a unit's name. */
			. DataTable::check_cell( $id, sprintf( __( 'Select %s', 'rooster-lms' ), $name ) ) . $cells . '</tr>';
	}

	private function nested_in( string $chain, int $unit_id, ?int $org_seats ): string {
		$ids   = array_reverse( array_values( array_filter( array_map( 'intval', explode( ',', $chain ) ), static fn( int $id ): bool => $id > 0 && $id !== $unit_id ) ) );
		$units = array() === $ids ? array() : Services::org_unit_repo()->get_many( $ids );
		foreach ( $ids as $id ) {
			$unit = $units[ $id ] ?? null;
			if ( null !== $unit && ! $unit->is_root() && $unit->is_active() && null !== $unit->seat_limit ) {
				$name = (string) ( $this->labels[ 'u' . $id ] ?? $unit->name );
				return self::seats_text( '' !== $name ? $name : $unit->name, $unit->seat_limit );
			}
		}
		return null === $org_seats ? '—' : self::seats_text( __( 'Organisation', 'rooster-lms' ), $org_seats );
	}

	public static function seats_text( string $holder, int $seats ): string {
		/* translators: 1: a unit's name, or "Organisation"; 2: number of seats. */
		return sprintf( _n( '%1$s: %2$s seat', '%1$s: %2$s seats', $seats, 'rooster-lms' ), $holder, Format::number( $seats ) );
	}

	public static function actions( int $id, int $org_id, string $org_name ): array {
		return array(
			RowActions::edit(
				SeatPoolsPage::url(
					array(
						'action' => 'edit',
						'id'     => $id,
					)
				)
			),
			RowActions::action( _x( 'Clear', 'remove a seat pool', 'rooster-lms' ), SeatPoolsPage::CLEAR, $id, array(), __( 'Remove this seat pool? The unit\'s learners then count only against the pools above it.', 'rooster-lms' ), true ),
			RowActions::link(
				__( 'Open unit', 'rooster-lms' ),
				AdminModule::page_url(
					AdminModule::UNITS_SLUG,
					array(
						'action' => 'edit',
						'id'     => $id,
					)
				),
				false,
				'unit'
			),
			RowActions::link(
				/* translators: %s: organisation name. */
				sprintf( __( 'Open in %s', 'rooster-lms' ), '' !== $org_name ? $org_name : __( 'the organisation', 'rooster-lms' ) ),
				SeatPoolsPage::tab_url( $org_id, $id ),
				false,
				'tab'
			),
		);
	}
}
