<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\OrgsPage;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Admin\Structure\ScreenScope;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Names;
use RoosterLMS\Orgs\Levels;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\OrgRepository;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\Orgs\OrgUnit;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

final class LevelsTable extends AdminTable {

	public const ID = 'admin.levels';

	public const VIEW_ACTIVE = 1;

	public const VIEW_ARCHIVED = 2;

	private array $units = array();

	private array $names = array();

	private array $typed = array();

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return AdminModule::LEVELS_SLUG;
	}

	protected function page_args(): array {
		return match ( $this->view() ) {
			self::VIEW_ACTIVE => array( 'status' => 'active' ),
			self::VIEW_ARCHIVED => array( 'status' => 'archived' ),
			default => array(),
		};
	}

	public function view(): int {
		$view = $this->ctx( 'view' );
		return in_array( $view, array( self::VIEW_ACTIVE, self::VIEW_ARCHIVED ), true ) ? $view : 0;
	}

	public function columns(): array {
		return array(
			new Column( 'name', __( 'Organisation', 'rooster-lms' ), true, 'start', false ),
			new Column( 'mode', __( 'Mode', 'rooster-lms' ) ),
			new Column( 'levels', __( 'Levels or types', 'rooster-lms' ) ),
			new Column( 'unit_word', __( 'Unit word', 'rooster-lms' ) ),
			new Column( 'cohort_word', __( 'Cohort word', 'rooster-lms' ) ),
			new Column( 'units', __( 'Units', 'rooster-lms' ), true, 'end' ),
			new Column( 'id', __( 'ID', 'rooster-lms' ), true, 'end', true, false ),
		);
	}

	public function filters(): array {
		return array(
			new Filter(
				'mode',
				__( 'Mode', 'rooster-lms' ),
				array(
					''       => __( 'Levels and unit types', 'rooster-lms' ),
					'levels' => __( 'Levels', 'rooster-lms' ),
					'types'  => __( 'Unit types', 'rooster-lms' ),
				)
			),
		);
	}

	public function local_filters(): array {
		return array( 'mode' => array() );
	}

	public function filter_values( mixed $row ): array {
		if ( ! $row instanceof Org ) {
			return array();
		}
		return array( 'mode' => array( ( $this->typed[ $row->id ] ?? $row->settings->type_mode() ) ? 'types' : 'levels' ) );
	}

	public function local_sorts(): array {
		return array(
			'name'  => array(
				'type' => 'text',
				'tie'  => 'dir',
			),
			'units' => array(
				'type' => 'number',
				'tie'  => 'dir',
			),
			'id'    => array(
				'type' => 'number',
				'tie'  => '',
			),
		);
	}

	public function sort_values( mixed $row ): array {
		if ( ! $row instanceof Org ) {
			return array();
		}
		return array(
			'_id'   => $row->id,
			'name'  => (string) ( $this->names[ $row->id ] ?? $row->name ),
			'units' => $this->units[ $row->id ] ?? 0,
			'id'    => $row->id,
		);
	}

	public function search_label(): string {
		return __( 'Search organisations', 'rooster-lms' );
	}

	public function default_order(): array {
		return array( 'name', 'asc' );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Levels and unit types', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return __( 'No organisations found.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-levels-list';
	}

	public function can_view( int $user_id, array $context ): bool {
		return self::user_can( $user_id, AdminModule::ORGS_CAP );
	}

	public function page( TableQuery $q ): TablePage {
		global $wpdb;
		$names = OrgRepository::name_sql( Names::display_language() );
		$where = match ( $this->view() ) {
			self::VIEW_ACTIVE => SqlPart::of( 'o.status = %d', OrgStatus::ACTIVE->value ),
			self::VIEW_ARCHIVED => SqlPart::of( 'o.status = %d', OrgStatus::ARCHIVED->value ),
			default => SqlPart::of( 'o.status IN (%d, %d, %d)', OrgStatus::ACTIVE->value, OrgStatus::SUSPENDED->value, OrgStatus::ARCHIVED->value ),
		};
		$where = $where->add( ScreenScope::org_where( 'o.id' ) );
		$mode   = (string) $q->filter( 'mode' );
		if ( '' !== $mode ) {
			$like   = '%' . $wpdb->esc_like( '"types":[' ) . '%';
			$where = $where->add( 'types' === $mode
				? SqlPart::of( ' AND o.settings LIKE %s', $like )
				: SqlPart::of( ' AND ( o.settings IS NULL OR o.settings NOT LIKE %s )', $like ) );
		}
		if ( '' !== $q->search ) {
			$where = $where->add( OrgRepository::search_sql( $q->search, $names['translated'] ) );
		}
		$dir   = 'desc' === $q->order ? 'DESC' : 'ASC';
		$order = match ( $q->orderby ) {
			'units' => 'rl_units ' . $dir . ', o.id ' . $dir,
			'id' => 'o.id ' . $dir,
			default => $names['label'] . ' ' . $dir . ', o.id ' . $dir,
		};
		$from  = SqlPart::of( '%i o', Db::table( 'orgs' ) )->add( $names['join'] );
		$units = SqlPart::of( '( SELECT COUNT(*) FROM %i u WHERE u.org_id = o.id AND u.state = %d AND u.depth > 0 )', Db::table( 'org_units' ), OrgUnit::ACTIVE );
		$rows        = Db::rows( SqlPart::of( 'SELECT o.*, ' . $names['label'] . ' AS rl_label, ' )->add( $units )->add( ' AS rl_units FROM ' )->add( $from )->add( ' WHERE ' )->add( $where )->add( ' ORDER BY ' . $order )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) ) );
		$orgs        = Services::org_repo()->remember( $rows );
		$this->units = array();
		$this->names = array();
		$this->typed = array();
		foreach ( $rows as $row ) {
			$this->units[ (int) $row['id'] ] = (int) $row['rl_units'];
			$this->names[ (int) $row['id'] ] = (string) $row['rl_label'];
			$this->typed[ (int) $row['id'] ] = false !== stripos( (string) ( $row['settings'] ?? '' ), '"types":[' );
		}
		$total = $this->counted( $q, count( $orgs ), static fn(): int => (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM ' )->add( $from )->add( ' WHERE ' )->add( $where ) ) );
		return new TablePage( $orgs, $total );
	}

	public function search_text( mixed $row ): string {
		if ( ! $row instanceof Org ) {
			return '';
		}
		return self::search_text_of( array( $this->names[ $row->id ] ?? $row->name, $row->name, $row->slug, $row->external_id ) );
	}

	public function row( mixed $row ): string {
		if ( ! $row instanceof Org ) {
			return '';
		}
		$name   = (string) ( $this->names[ $row->id ] ?? $row->name );
		$edit   = self::edit_url( $row->id );
		$typed  = $row->settings->type_mode();
		$status = OrgStatus::ACTIVE === $row->status ? '' : ' <span class="rooster-lms-muted">(' . esc_html( OrgsPage::status_label( $row->status ) ) . ')</span>';
		return sprintf(
			'<tr data-org="%1$d" data-mode="%2$s" data-rl-text="%12$s"><td><strong><a class="row-title" href="%3$s">%4$s</a></strong>%5$s%6$s</td><td>%7$s</td><td>%8$s</td><td>%9$s</td><td>%10$s</td><td>%11$s</td><td>%1$d</td></tr>',
			(int) $row->id,
			$typed ? 'types' : 'levels',
			esc_url( $edit ),
			esc_html( $name ),
			$status,
			RowActions::html( self::actions( $row ) ),
			esc_html( $typed ? __( 'Unit types', 'rooster-lms' ) : __( 'Levels', 'rooster-lms' ) ),
			self::level_chips( $row ),
			esc_html( self::word( $row->settings->unit_word( false ), $row->settings->unit_word( true ) ) ),
			esc_html( self::word( $row->settings->cohort_word( false ), $row->settings->cohort_word( true ) ) ),
			esc_html( Format::number( $this->units[ $row->id ] ?? 0 ) ),
			esc_attr( $this->search_text( $row ) )
		);
	}

	public static function edit_url( int $org_id ): string {
		return AdminModule::page_url(
			AdminModule::LEVELS_SLUG,
			array(
				'action' => 'edit',
				'org'    => $org_id,
			)
		);
	}

	public static function actions( Org $org ): array {
		$edit = self::edit_url( $org->id );
		return array(
			RowActions::link( $org->settings->type_mode() ? __( 'Edit types', 'rooster-lms' ) : __( 'Edit levels', 'rooster-lms' ), $edit, false, 'edit' ),
			RowActions::link( __( 'Apply a template', 'rooster-lms' ), $edit . '#rooster-lms-levels-template', false, 'template' ),
			RowActions::link(
				__( 'Open Structure tab', 'rooster-lms' ),
				AdminModule::page_url(
					AdminModule::ORGS_SLUG,
					array(
						'action' => 'edit',
						'org'    => $org->id,
						'tab'    => 'structure',
					)
				),
				false,
				'view'
			),
		);
	}

	private static function level_chips( Org $org ): string {
		$items = array();
		if ( $org->settings->type_mode() ) {
			foreach ( $org->settings->types() as $type ) {
				$items[] = array( $type->icon, $type->singular );
			}
		} else {
			$plugin = null;
			foreach ( $org->settings->levels() as $level ) {
				if ( 0 === $level->depth ) {
					continue;
				}
				$label = $level->label_singular;
				if ( $level->default_labels ) {
					$plugin ??= Levels::default_labels();
					$label    = (string) ( $plugin[ $level->depth ][0] ?? $label );
				}
				$items[] = array( $level->icon, $label );
			}
		}
		if ( array() === $items ) {
			return '<span class="rooster-lms-muted">' . esc_html__( 'No units', 'rooster-lms' ) . '</span>';
		}
		$html = '';
		foreach ( $items as list( $icon, $label ) ) {
			$inner = ( '' !== $icon ? \RoosterLMS\UI\UnitIcon::svg( $icon ) . ' ' : '' ) . esc_html( $label );
			$html .= ( \RoosterLMS\UI\Ui::kit_badge(
				$label,
				'secondary',
				array(
					'class' => 'rooster-lms-level-chip',
					'html'  => $inner,
				)
			) ?? '<span class="rooster-lms-badge rooster-lms-level-chip">' . $inner . '</span>' ) . ' ';
		}
		return rtrim( $html );
	}

	private static function word( ?string $singular, ?string $plural ): string {
		$parts = array_filter( array( (string) $singular, (string) $plural ), static fn( string $w ): bool => '' !== $w );
		return array() === $parts ? '—' : implode( ' / ', $parts );
	}
}
