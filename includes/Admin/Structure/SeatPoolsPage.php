<?php

namespace RoosterLMS\Admin\Structure;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\Notices;
use RoosterLMS\Admin\OrgTabs;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\RowHandlers;
use RoosterLMS\Admin\Tables\SeatPoolsTable;
use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Names;
use RoosterLMS\Orgs\Level;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\OrgUnit;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\Orgs\UnitWallets;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class SeatPoolsPage {

	public const CLEAR = 'rooster_lms_seat_pool_clear';

	public const BULK = 'rooster_lms_seat_pools_bulk';

	public const ACTIONS = array(
		self::CLEAR => 'clear',
		self::BULK  => 'bulk',
	);

	public static function url( array $args = array() ): string {
		return AdminModule::page_url( AdminModule::SEAT_POOLS_SLUG, $args );
	}

	public static function tab_url( int $org_id, int $unit_id ): string {
		return AdminModule::page_url(
			AdminModule::ORGS_SLUG,
			array(
				'action' => 'edit',
				'org'    => $org_id,
				'tab'    => 'structure',
				'unit'   => $unit_id,
			)
		) . '#rooster-lms-unit-panel';
	}

	public const PAGE = 'seat_pools';

	public function render(): void {
		AdminPost::require_cap( AdminModule::ORGS_CAP );
		$action = Request::action();
		if ( 'new' === $action ) {
			$this->render_new();
		} elseif ( 'edit' === $action ) {
			$this->render_edit( Request::int( 'id' ) );
		} else {
			$this->render_list();
		}
	}

	private function render_list(): void {
		$only = Pickers::only_org();
		$org  = $only > 0 ? $only : Request::int( 'org' );
		$org  = isset( Pickers::org_options( true )[ $org ] ) ? $org : 0;
		Page::open(
			self::PAGE,
			array(
				'actions' => ScreenCards::add_html(
					__( 'Add new seat pool', 'rooster-lms' ),
					self::url(
						array_filter(
							array(
								'action' => 'new',
								'org'    => $org,
							)
						)
					)
				)
					. ScreenCards::builder_html( $org ),
			)
		);
		Card::open( self::PAGE, 'list', array( 'flush' => true ) );
		DataTable::display( new SeatPoolsTable() );
		Card::close();
		Page::close();
	}

	private function render_new(): void {
		$only   = Pickers::only_org();
		$org_id = $only > 0 ? $only : Request::int( 'org' );
		$org    = $org_id > 0 && isset( Pickers::org_options( true )[ $org_id ] ) ? Services::org_repo()->get( $org_id ) : null;
		$all    = ScreenCards::link_html( __( 'All seat pools', 'rooster-lms' ), self::url() );
		if ( null === $org ) {
			Page::open(
				self::PAGE,
				array(
					'entry'   => 'new_seat_pool',
					'pin'     => false,
					'actions' => $all,
				)
			);
			if ( Request::int( 'org' ) > 0 ) {
				echo wp_kses( Ui::notice( __( 'That organisation is not active, or you may not manage it.', 'rooster-lms' ), 'destructive' ), Kses::admin() );
			}
			ScreenCards::org_step( self::PAGE, 'choose_org', AdminModule::SEAT_POOLS_SLUG );
			Page::close();
			return;
		}
		Page::open(
			self::PAGE,
			array(
				'entry'   => 'new_seat_pool',
				'pin'     => false,
				/* translators: %s: an organisation's name. */
				'desc'    => sprintf( __( 'Organisation: %s', 'rooster-lms' ), Pickers::org_options( true )[ $org->id ] ?? $org->name ),
				'actions' => ( 0 === $only ? ScreenCards::link_html( __( 'Change organisation', 'rooster-lms' ), self::url( array( 'action' => 'new' ) ) ) : '' ) . $all,
			)
		);
		Card::open( self::PAGE, 'add_pool', array( 'pin' => false ) );
		if ( ! self::empty_choice( $org ) ) {
			$form = OrgTabs::pool_form( $org, null, self::url( array( 'org' => $org->id ) ), 'rooster-lms-unit-pool-form' );
			echo wp_kses( $form, Kses::admin() );
			if ( str_contains( $form, 'id="rooster-lms-unit-pool-form"' ) ) {
				Card::footer();
				echo wp_kses( OrgTabs::pool_submit( 'rooster-lms-unit-pool-form' ), Kses::admin() );
			}
		}
		Card::close();
		Page::close();
	}

	private static function empty_choice( Org $org ): bool {
		$open = static fn( string $label, string $slug, array $args ): string => Ui::button(
			$label,
			'secondary',
			array(
				'href' => AdminModule::page_url( $slug, $args ),
				'size' => 'sm',
			)
		);
		if ( array() === Pickers::unit_options( $org ) ) {
			Card::empty_state(
				__( 'This organisation has no units yet.', 'rooster-lms' ),
				'',
				$open(
					__( 'Add new unit', 'rooster-lms' ),
					AdminModule::UNITS_SLUG,
					array(
						'action' => 'new',
						'org'    => $org->id,
					)
				)
			);
			return true;
		}
		if ( array() === Pickers::unit_options( $org, static fn( OrgUnit $u ): bool => UnitLabels::allows_unit( $org, $u, Level::ALLOWS_WALLET ) ) ) {
			Card::empty_state(
				__( 'No level or unit type of this organisation allows a seat pool.', 'rooster-lms' ),
				'',
				$open(
					__( 'Edit its levels', 'rooster-lms' ),
					AdminModule::LEVELS_SLUG,
					array(
						'action' => 'edit',
						'org'    => $org->id,
					)
				)
			);
			return true;
		}
		if ( array() === Pickers::unit_options( $org, static fn( OrgUnit $u ): bool => null === $u->seat_limit && UnitLabels::allows_unit( $org, $u, Level::ALLOWS_WALLET ) ) ) {
			Card::empty_state(
				__( 'No unit can get a seat pool here: every unit whose level or type allows one has one already.', 'rooster-lms' ),
				'',
				$open( __( 'Open in the Seat pools list', 'rooster-lms' ), AdminModule::SEAT_POOLS_SLUG, array( 'org' => $org->id ) )
			);
			return true;
		}
		return false;
	}

	private function render_edit( int $id ): void {
		$unit = $id > 0 ? Services::org_unit_repo()->get( $id ) : null;
		$org  = null !== $unit && self::in_scope( $unit ) ? Services::org_repo()->get( $unit->org_id ) : null;
		if ( null === $unit || null === $org ) {
			ScreenCards::not_found( self::PAGE, __( 'Seat pool not found', 'rooster-lms' ), __( 'This unit does not exist, is archived, or you may not manage it.', 'rooster-lms' ), __( 'All seat pools', 'rooster-lms' ), self::url() );
			return;
		}
		$org_name = Pickers::org_options( false )[ $org->id ] ?? $org->name;
		$path     = (string) ( Services::org_unit_repo()->path_labels( array( $unit->id ), Names::display_language() )[ $unit->id ] ?? '' );
		$actions  = SeatPoolsTable::actions( $unit->id, $org->id, $org_name );
		Page::open(
			self::PAGE,
			array(
				'record'  => '' !== $path ? $path : $unit->name,
				'meta'    => null === $unit->seat_limit ? '' : Ui::badge( __( 'Seat pool', 'rooster-lms' ), 'secondary sm' ),
				'actions' => ScreenCards::actions_html( array_slice( $actions, 2 ) ) . ScreenCards::link_html( __( 'All seat pools', 'rooster-lms' ), self::url() ),
			)
		);
		Card::open( self::PAGE, 'figures', array( 'pin' => false ) );
		$learners = UnitWallets::learners_in( $org->id, $unit->id );
		$facts    = array(
			array(
				'label' => __( 'Organisation', 'rooster-lms' ),
				'value' => $org_name,
			),
			array(
				'label' => __( 'Unit', 'rooster-lms' ),
				'value' => '' !== $path ? $path : $unit->name,
			),
		);
		if ( null === $unit->seat_limit ) {
			$facts[] = array(
				'label' => __( 'Seats', 'rooster-lms' ),
				'value' => __( 'No seat pool of its own', 'rooster-lms' ),
			);
			$facts[] = array(
				'label' => __( 'Learners', 'rooster-lms' ),
				'value' => Format::number( $learners ),
			);
		} else {
			$free    = max( 0, $unit->seat_limit - $learners );
			$facts[] = array(
				'label' => __( 'Seats', 'rooster-lms' ),
				'value' => Format::number( $unit->seat_limit ),
			);
			$facts[] = array(
				'label' => __( 'Learners', 'rooster-lms' ),
				'value' => Format::number( $learners ),
			);
			$facts[] = array(
				'label' => _x( 'Free', 'free seats of a seat pool', 'rooster-lms' ),
				'html'  => esc_html( Format::number( $free ) ) . ( 0 === $free ? ' ' . Ui::badge( __( 'Full', 'rooster-lms' ), 'destructive sm' ) : '' ),
			);
		}
		$facts[] = array(
			'label' => __( 'Nested in', 'rooster-lms' ),
			'value' => self::nested_in( $unit, $org->seat_limit ),
		);
		echo wp_kses( self::facts_html( $facts ), Kses::admin() );
		Card::close();
		Card::open( self::PAGE, 'pool', array( 'pin' => false ) );
		$footer = '';
		if ( null !== $unit->seat_limit || UnitLabels::allows_unit( $org, $unit, Level::ALLOWS_WALLET ) ) {
			echo wp_kses(
				OrgTabs::pool_form(
					$org,
					$unit,
					self::url(
						array(
							'action' => 'edit',
							'id'     => $unit->id,
						)
					),
					'rooster-lms-unit-pool-form'
				),
				Kses::admin()
			);
			$footer = OrgTabs::pool_submit( 'rooster-lms-unit-pool-form' );
		} else {
			$text = $org->settings->type_mode()
				? __( 'Units of this type have no seat pool. Allow it in the organisation\'s unit types first.', 'rooster-lms' )
				: __( 'Units of this level have no seat pool. Allow it in the organisation\'s levels first.', 'rooster-lms' );
			Card::empty_state( $text );
		}
		if ( null !== $unit->seat_limit ) {
			$footer .= ' ' . ScreenCards::buttons_html( array_slice( $actions, 1, 1 ) );
		}
		if ( '' !== trim( $footer ) ) {
			Card::footer();
			echo wp_kses( $footer, Kses::admin() );
		}
		Card::close();
		Page::close();
	}

	private static function in_scope( OrgUnit $unit ): bool {
		if ( $unit->is_root() || ! $unit->is_active() || ! isset( Pickers::org_options( false )[ $unit->org_id ] ) ) {
			return false;
		}
		$scope = ScreenScope::unit_scope( $unit->org_id );
		return null === $scope || array() !== array_intersect( $scope, Services::org_unit_repo()->ancestor_ids( $unit->id ) );
	}

	private static function facts_html( array $facts ): string {
		if ( class_exists( '\Rooster\Admin\Ui' ) ) {
			return \Rooster\Admin\Ui::facts( $facts, array( 'class' => 'rooster-lms-seat-pool-figures' ) );
		}
		$html = '';
		foreach ( $facts as $fact ) {
			$html .= '<dt>' . esc_html( $fact['label'] ) . '</dt><dd>' . ( $fact['html'] ?? esc_html( $fact['value'] ?? '' ) ) . '</dd>';
		}
		return '<dl class="rooster-lms-seat-pool-figures">' . $html . '</dl>';
	}

	private static function nested_in( OrgUnit $unit, ?int $org_seats ): string {
		$above = array_values( array_diff( UnitWallets::chain( $unit->id ), array( $unit->id ) ) );
		$pools = UnitWallets::seats_pools( $above );
		if ( array() !== $pools ) {
			$pool = Services::org_unit_repo()->get( $pools[0] );
			$name = (string) ( Services::org_unit_repo()->names( array( $pools[0] ), Names::display_language() )[ $pools[0] ] ?? '' );
			return null === $pool ? '—' : SeatPoolsTable::seats_text( '' !== $name ? $name : $pool->name, (int) $pool->seat_limit );
		}
		return null === $org_seats ? '—' : SeatPoolsTable::seats_text( __( 'Organisation', 'rooster-lms' ), $org_seats );
	}

	private static function clear_pool( int $id ): bool {
		$unit = Services::org_unit_repo()->get( $id );
		if ( null === $unit ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( null === $unit->seat_limit ) {
			return false;
		}
		Services::org_units()->set_seat_limit( $id, null, AdminPost::actor() );
		return true;
	}

	public function clear(): void {
		RowHandlers::row(
			self::CLEAR,
			AdminModule::ORGS_CAP,
			static fn( int $id ): string|array => self::clear_pool( $id ) ? array( 'seat_pools_cleared', array( 1 ) ) : 'nothing_changed',
			self::url()
		);
	}

	public function bulk(): void {
		$request = Bulk::read( self::BULK, AdminModule::ORGS_CAP );
		$back    = AdminPost::back( self::url() );
		if ( SeatPoolsTable::CLEAR !== $request['op'] || array() === $request['ids'] ) {
			AdminPost::redirect( $back, 'nothing_changed' );
		}
		$done    = 0;
		$refused = array();
		foreach ( $request['ids'] as $id ) {
			try {
				if ( self::clear_pool( $id ) ) {
					++$done;
				}
			} catch ( DomainError $e ) {
				$refused[] = array(
					'name'     => self::item_name( $id ),
					'sentence' => $e->error->message(),
				);
			} catch ( DbError $e ) {
				unset( $e );
				$refused[] = array(
					'name'     => self::item_name( $id ),
					'sentence' => ErrorCode::DB->message(),
				);
			}
		}
		if ( array() !== $refused ) {
			Notices::set_detail(
				'seat_pools_cleared',
				array(
					'type'  => 'warning',
					'items' => $refused,
				)
			);
		}
		AdminPost::redirect( $back, 'seat_pools_cleared', array( $done ) );
	}

	private static function item_name( int $id ): string {
		$path = (string) ( Services::org_unit_repo()->path_labels( array( $id ), Names::display_language() )[ $id ] ?? '' );
		return '' !== $path ? $path : '#' . $id;
	}
}
