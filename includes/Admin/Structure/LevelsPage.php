<?php

namespace RoosterLMS\Admin\Structure;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\NameFields;
use RoosterLMS\Admin\OrgsPage;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Admin\StateViews;
use RoosterLMS\Admin\Tables\LevelsTable;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\DataTable;

defined( 'ABSPATH' ) || exit;

final class LevelsPage {

	public const ACTIONS = array();

	public const VIEW_ARG = 'status';

	public const PAGE = 'org_levels';

	public function render(): void {
		AdminPost::require_cap( AdminModule::ORGS_CAP );
		if ( 'edit' === Request::action() ) {
			$this->render_edit( Request::int( 'org' ) );
		} else {
			$this->render_list();
		}
	}

	private function render_list(): void {
		Page::open(
			self::PAGE,
			array(
				'actions' => ScreenCards::add_html( __( 'Add new organisation', 'rooster-lms' ), AdminModule::page_url( AdminModule::ORGS_SLUG, array( 'action' => 'new' ) ) ),
			)
		);
		$counts  = StateViews::counts( Db::table( 'orgs' ), 'status', SqlPart::of( 'status <> %d', OrgStatus::DELETED->value )->add( ScreenScope::org_where( 'id' ) ) );
		$count   = static fn( OrgStatus $s ): int => (int) ( $counts[ $s->value ] ?? 0 );
		$views   = array(
			'all'      => array(
				'label' => __( 'All', 'rooster-lms' ),
				'count' => $count( OrgStatus::ACTIVE ) + $count( OrgStatus::SUSPENDED ) + $count( OrgStatus::ARCHIVED ),
			),
			'active'   => array(
				'label' => __( 'Active', 'rooster-lms' ),
				'count' => $count( OrgStatus::ACTIVE ),
			),
			'archived' => array(
				'label' => __( 'Archived', 'rooster-lms' ),
				'count' => $count( OrgStatus::ARCHIVED ),
			),
		);
		$view    = Request::key( self::VIEW_ARG );
		$context = match ( $view ) {
			'active' => array( 'view' => LevelsTable::VIEW_ACTIVE ),
			'archived' => array( 'view' => LevelsTable::VIEW_ARCHIVED ),
			default => array(),
		};
		Card::open( self::PAGE, 'list', array( 'flush' => true ) );
		DataTable::display( ( new LevelsTable() )->with_context( $context )->with_views( StateViews::table( AdminModule::page_url( AdminModule::LEVELS_SLUG ), self::VIEW_ARG, $views, $view ) ) );
		Card::close();
		Page::close();
	}

	private function render_edit( int $org_id ): void {
		$org = $org_id > 0 && isset( Pickers::org_options( false )[ $org_id ] ) ? Services::org_repo()->get( $org_id ) : null;
		if ( null === $org ) {
			ScreenCards::not_found( self::PAGE, __( 'Organisation not found', 'rooster-lms' ), __( 'Organisation not found.', 'rooster-lms' ), __( 'All levels and unit types', 'rooster-lms' ), AdminModule::page_url( AdminModule::LEVELS_SLUG ) );
			return;
		}
		$name  = Pickers::org_options( false )[ $org->id ];
		$links = array(
			LevelsTable::actions( $org )[2],
			RowActions::link( __( 'Units of this organisation', 'rooster-lms' ), AdminModule::page_url( AdminModule::UNITS_SLUG, array( 'org' => $org->id ) ), false, 'units' ),
		);
		Page::open(
			self::PAGE,
			array(
				/* translators: %s: an organisation's name. */
				'record'  => sprintf( $org->settings->type_mode() ? __( 'Unit types of %s', 'rooster-lms' ) : __( 'Levels of %s', 'rooster-lms' ), $name ),
				'meta'    => OrgStatus::ACTIVE !== $org->status ? OrgsPage::status_badge( $org->status ) : '',
				'aside'   => NameFields::language_bar( LevelsTable::edit_url( $org->id ) ),
				'actions' => ScreenCards::builder_html( $org->id ) . ScreenCards::actions_html( $links ) . ScreenCards::link_html( __( 'All levels and unit types', 'rooster-lms' ), AdminModule::page_url( AdminModule::LEVELS_SLUG ) ),
			)
		);
		LevelsEditor::render( $org, LevelsTable::edit_url( $org->id ), self::PAGE );
		Page::close();
	}
}
