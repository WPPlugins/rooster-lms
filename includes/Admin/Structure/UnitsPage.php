<?php

namespace RoosterLMS\Admin\Structure;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\NameFields;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Admin\StateViews;
use RoosterLMS\Admin\Tables\UnitsTable;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\Level;
use RoosterLMS\Orgs\OrgUnit;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class UnitsPage {

	public const ACTIONS = array();

	public const VIEW_ARG = 'status';

	public const PAGE = 'org_structure';

	public function render(): void {
		AdminPost::require_cap( AdminModule::ORGS_CAP );
		$action = Request::action();
		if ( 1 === Request::int( 'builder' ) ) {
			$this->render_builder();
		} elseif ( 'new' === $action ) {
			$this->render_new();
		} elseif ( 'edit' === $action ) {
			$this->render_edit( Request::int( 'id' ) );
		} else {
			$this->render_list();
		}
	}

	public static function url( array $args = array() ): string {
		return AdminModule::page_url( AdminModule::UNITS_SLUG, $args );
	}

	private function render_list(): void {
		$org = Request::int( 'org' );
		$org = isset( Pickers::org_options( false )[ $org ] ) ? $org : 0;
		Page::open(
			self::PAGE,
			array(
				'actions' => ScreenCards::add_html( __( 'Add new unit', 'rooster-lms' ), self::url( array( 'action' => 'new' ) + ( $org > 0 ? array( 'org' => $org ) : array() ) ) )
					. ScreenCards::builder_html( $org ),
			)
		);
		$view   = 'archived' === Request::key( self::VIEW_ARG ) ? 'archived' : '';
		$table  = ( new UnitsTable() )->with_context(
			array(
				'archived' => 'archived' === $view ? 1 : 0,
				'org'      => $org,
			)
		);
		$counts = $table->view_counts();
		$views  = array(
			'active'   => array(
				'label' => __( 'Active', 'rooster-lms' ),
				'count' => (int) ( $counts[ OrgUnit::ACTIVE ] ?? 0 ),
			),
			'archived' => array(
				'label' => __( 'Archived', 'rooster-lms' ),
				'count' => (int) ( $counts[ OrgUnit::ARCHIVED ] ?? 0 ),
			),
		);
		Card::open( self::PAGE, 'list', array( 'flush' => true ) );
		DataTable::display( $table->with_views( StateViews::table( self::url( $org > 0 ? array( 'org' => $org ) : array() ), self::VIEW_ARG, $views, $view ) ) );
		Card::close();
		Page::close();
	}

	private function render_builder(): void {
		Page::open(
			self::PAGE,
			array(
				'entry'   => 'new_org_builder',
				'pin'     => false,
				'actions' => ScreenCards::link_html( __( 'All units', 'rooster-lms' ), self::url() ),
			)
		);
		$orgs = Pickers::org_options( true );
		Card::open( self::PAGE, 'builder', array( 'pin' => false ) );
		if ( Request::int( 'org' ) > 0 ) {
			echo wp_kses( Ui::notice( __( 'The structure builder cannot open this organisation for you. Choose another one, or use the lists.', 'rooster-lms' ), 'destructive' ), Kses::admin() );
		}
		if ( array() === $orgs ) {
			Card::empty_state( __( 'There is no active organisation to build.', 'rooster-lms' ) );
		} else {
			$options = '';
			foreach ( $orgs as $org_id => $name ) {
				$options .= '<option value="' . esc_attr( (string) $org_id ) . '">' . esc_html( $name ) . '</option>';
			}
			$html = '<form method="get" action="' . esc_url( admin_url( 'edit.php' ) ) . '" class="rooster-lms-org-step" id="rooster-lms-builder-org-form">'
				. AdminPost::hidden_get( AdminModule::UNITS_SLUG, array( 'builder' => 1 ) )
				. Card::rows_html( array( Field::row( __( 'Organisation', 'rooster-lms' ), '<select id="rooster-lms-builder-org" name="org" required>' . $options . '</select>', '', array( 'for' => 'rooster-lms-builder-org' ) ) ) )
				. '</form>';
			echo wp_kses( $html, Kses::admin() );
			Card::footer();
			echo wp_kses(
				Ui::button(
					__( 'Open in the builder', 'rooster-lms' ),
					'primary',
					array(
						'type' => 'submit',
						'form' => 'rooster-lms-builder-org-form',
					)
				),
				Kses::admin()
			);
		}
		Card::close();
		Page::close();
	}

	private function render_new(): void {
		$org_id = Request::int( 'org' );
		$org_id = $org_id > 0 ? $org_id : Pickers::only_org();
		$org    = $org_id > 0 && isset( Pickers::org_options( true )[ $org_id ] ) ? Services::org_repo()->get( $org_id ) : null;
		$back   = ScreenCards::link_html( __( 'All units', 'rooster-lms' ), self::url() );
		if ( null === $org ) {
			Page::open(
				self::PAGE,
				array(
					'entry'   => 'new_unit',
					'pin'     => false,
					'actions' => $back,
				)
			);
			ScreenCards::org_step( self::PAGE, 'choose_org', AdminModule::UNITS_SLUG, array(), '', $org_id > 0 ? Ui::notice( __( 'Units can be added to active organisations only. Choose one.', 'rooster-lms' ), 'destructive' ) : '' );
			Page::close();
			return;
		}
		Page::open(
			self::PAGE,
			array(
				'entry'   => 'new_unit',
				'pin'     => false,
				/* translators: %s: an organisation's name. */
				'desc'    => sprintf( __( 'Organisation: %s', 'rooster-lms' ), Pickers::org_options( true )[ $org->id ] ),
				'actions' => $back,
			)
		);
		$options = UnitForms::parent_options( $org, UnitForms::parents( $org ), Names::display_language() );
		$parent  = Request::has( 'unit' ) ? Request::int( 'unit' ) : -1;
		$step    = self::url(
			array(
				'action' => 'new',
				'org'    => $org->id,
			)
		);
		if ( count( $options ) > 1 && ! isset( $options[ $parent ] ) ) {
			Card::open( self::PAGE, 'parent', array( 'pin' => false ) );
			echo wp_kses( self::parent_step( $org->id, $options ), Kses::admin() );
			Card::footer();
			echo wp_kses(
				Ui::button(
					__( 'Continue', 'rooster-lms' ),
					'primary',
					array(
						'type' => 'submit',
						'form' => 'rooster-lms-unit-step-form',
					)
				),
				Kses::admin()
			);
			Card::close();
		} else {
			$submit = UnitForms::add(
				$org,
				max( 0, $parent ),
				Request::int( 'type_id' ),
				self::url( array( 'org' => $org->id ) ),
				count( $options ) > 1 ? $step : '',
				static function ( string $heading ): void {
					Card::open(
						self::PAGE,
						'add_unit',
						array(
							'pin'   => false,
							'title' => $heading,
						)
					);
				},
				true
			);
			if ( '' !== $submit ) {
				Card::footer();
				echo wp_kses( $submit, Kses::admin() );
			}
			Card::close();
		}
		Page::close();
	}

	private static function parent_step( int $org_id, array $options ): string {
		$html   = '<form method="get" action="' . esc_url( admin_url( 'edit.php' ) ) . '" class="rooster-lms-unit-step" id="rooster-lms-unit-step-form">';
		$html  .= AdminPost::hidden_get(
			AdminModule::UNITS_SLUG,
			array(
				'action' => 'new',
				'org'    => $org_id,
			)
		);
		$select = '<select id="rooster-lms-unit-parent-step" name="unit" required aria-describedby="rooster-lms-unit-parent-step-help">';
		foreach ( $options as $id => $label ) {
			$select .= '<option value="' . esc_attr( (string) $id ) . '">' . esc_html( $label ) . '</option>';
		}
		$select .= '</select>';
		$html   .= Card::rows_html(
			array(
				Field::row(
					__( 'Add under', 'rooster-lms' ),
					$select,
					__( 'Choose where the new unit goes: the kinds of unit it can be and whether it can have a seat pool depend on it.', 'rooster-lms' ),
					array( 'for' => 'rooster-lms-unit-parent-step' )
				),
			)
		);
		return $html . '</form>';
	}

	private function render_edit( int $unit_id ): void {
		$unit = $unit_id > 0 ? Services::org_unit_repo()->get( $unit_id ) : null;
		$org  = null === $unit || $unit->is_root() ? null : Services::org_repo()->get( $unit->org_id );
		if ( null === $unit || null === $org || ! isset( Pickers::org_options( false )[ $org->id ] ) || ! UnitLabels::in_scope( $unit->id, ScreenScope::unit_scope( $org->id ) ) ) {
			ScreenCards::not_found( self::PAGE, __( 'Unit not found', 'rooster-lms' ), __( 'Unit not found.', 'rooster-lms' ), __( 'All units', 'rooster-lms' ), self::url() );
			return;
		}
		$lang = Names::display_language();
		$here = self::url(
			array(
				'action' => 'edit',
				'id'     => $unit->id,
			)
		);
		$name = (string) ( UnitLabels::names( array( $unit ), $lang )[ $unit->id ] ?? $unit->name );
		$path = UnitLabels::path( $unit->parent_id, $lang );
		$type = UnitLabels::type_of( $org, $unit );

		$org_name = (string) ( Services::org_repo()->names( array( $org->id ), $lang )[ $org->id ] ?? $org->name );
		/* translators: %s: an organisation's name. */
		$where = sprintf( __( 'Organisation: %s', 'rooster-lms' ), $org_name );
		if ( '' !== $path ) {
			/* translators: %s: the units above a unit, e.g. "Hotel Blue / Kitchen". */
			$where .= ' · ' . sprintf( __( 'Inside: %s', 'rooster-lms' ), $path );
		}
		$links = array(
			RowActions::link( __( 'Open in the Structure tab', 'rooster-lms' ), UnitsTable::tab( $org->id, $unit->is_active() ? array( 'unit' => $unit->id ) : array() ) . ( $unit->is_active() ? '#rooster-lms-unit-panel' : '#rooster-lms-units-archived' ), false, 'view' ),
		);
		if ( $unit->is_active() && UnitLabels::allows_type( $org, $type, Level::ALLOWS_WALLET ) ) {
			$links[] = RowActions::link(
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
		if ( $unit->is_active() && UnitLabels::allows_type( $org, $type, Level::ALLOWS_MANAGERS ) ) {
			$links[] = RowActions::link(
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
		Page::open(
			self::PAGE,
			array(
				'record'  => $unit->is_active() ? NameFields::value( TextObject::LOCATION, $unit->id, $unit->name, 'name' ) : $name,
				'meta'    => Ui::kit_badge( UnitLabels::label( $org, $unit, false, $lang ), 'secondary sm', array( 'html' => UnitsTable::level_cell( $org, $unit, $lang ) ) )
					?? '<span class="rooster-lms-badge rooster-lms-badge--secondary rooster-lms-badge--sm">' . UnitsTable::level_cell( $org, $unit, $lang ) . '</span>',
				'desc'    => $where,
				'aside'   => $unit->is_active() ? NameFields::language_bar( $here ) : '',
				'actions' => ScreenCards::builder_html( $org->id, $unit->is_active() ? $unit->id : 0 ) . ScreenCards::actions_html( $links )
					. ScreenCards::link_html( __( 'All units', 'rooster-lms' ), self::url( $unit->is_active() ? array() : array( self::VIEW_ARG => 'archived' ) ) ),
			)
		);

		if ( ! $unit->is_active() ) {
			$parent  = Services::org_unit_repo()->get( $unit->parent_id );
			$notice  = Ui::notice( __( 'This unit is archived. Restore it to change it.', 'rooster-lms' ), 'info' );
			$items   = array_filter(
				UnitsTable::actions( $org, $unit, $name, $here, null === $parent || ! $parent->is_active(), false, $org_name, $lang ),
				static fn( array $item ): bool => 'view' !== ( $item['key'] ?? '' )
			);
			$buttons = ScreenCards::buttons_html( array_values( $items ) );
			Card::open( self::PAGE, 'archived', array( 'pin' => false ) );
			echo wp_kses( $notice . $buttons, Kses::admin() );
			Card::close();
			Page::close();
			return;
		}

		Card::open( self::PAGE, 'details', array( 'pin' => false ) );
		$save = UnitForms::names( $org, $unit, $here, true );
		Card::footer();
		echo wp_kses( $save, Kses::admin() );
		Card::close();
		Card::open( self::PAGE, 'move', array( 'pin' => false ) );
		$submits = UnitForms::move( $org, $unit, $lang, $here, true );
		if ( $org->settings->type_mode() ) {
			$type     = UnitForms::type( $org, $unit, $lang, $here, true );
			$submits .= '' !== $type ? ' ' . $type : '';
		}
		Card::footer();
		echo wp_kses( $submits, Kses::admin() );
		Card::close();
		$children = array() !== Services::org_unit_repo()->children( $unit->id );
		$items    = array_filter(
			UnitsTable::actions( $org, $unit, $name, $here, false, $children, $org_name, $lang, (int) ( Services::placement_repo()->counts_by_unit( $org->id )[ $unit->id ] ?? 0 ) ),
			static fn( array $item ): bool => in_array( $item['key'] ?? '', array( 'archive', 'delete' ), true )
		);
		$buttons  = ScreenCards::buttons_html( array_values( $items ) );
		if ( '' !== $buttons ) {
			Card::open( self::PAGE, 'archive', array( 'pin' => false ) );
			echo wp_kses( $buttons, Kses::admin() );
			Card::close();
		}
		Page::close();
	}
}
