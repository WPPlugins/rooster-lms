<?php

namespace RoosterLMS\Admin\Structure;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\Notices;
use RoosterLMS\Admin\OrgHandlers;
use RoosterLMS\Admin\OrgTabs;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Admin\RowHandlers;
use RoosterLMS\Admin\StateViews;
use RoosterLMS\Admin\Tables\UnitRolesTable;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\Orgs\Level;
use RoosterLMS\Orgs\MemberRepository;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\Orgs\OrgUnit;
use RoosterLMS\Orgs\RoleAssignment;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class UnitRolesPage {

	public const REVOKE = 'rooster_lms_unit_role_revoke';

	public const BULK = 'rooster_lms_unit_roles_bulk';

	public const ACTIONS = array(
		self::REVOKE => 'revoke',
		self::BULK   => 'bulk',
	);

	public static function url( array $args = array() ): string {
		return AdminModule::page_url( AdminModule::UNIT_ROLES_SLUG, $args );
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

	public const PAGE = 'unit_managers';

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

	private static function asked_org( bool $active_only ): int {
		$only = Pickers::only_org();
		$org  = $only > 0 ? $only : Request::int( 'org' );
		return $org > 0 && isset( Pickers::org_options( $active_only )[ $org ] ) ? $org : 0;
	}

	private function render_list(): void {
		$history = 'history' === Request::key( 'status' );
		$org     = self::asked_org( false );
		Page::open(
			self::PAGE,
			array(
				'actions' => ScreenCards::add_html(
					__( 'Give roles', 'rooster-lms' ),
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
		$counts = self::view_counts( $org );
		$views  = StateViews::table(
			self::url( $org > 0 ? array( 'org' => $org ) : array() ),
			'status',
			array(
				'current' => array(
					'label' => __( 'Current', 'rooster-lms' ),
					'count' => $counts['current'],
				),
				'history' => array(
					'label' => __( 'History', 'rooster-lms' ),
					'count' => $counts['history'],
				),
			),
			$history ? 'history' : 'current'
		);
		Card::open( self::PAGE, 'list', array( 'flush' => true ) );
		DataTable::display(
			( new UnitRolesTable() )->with_context(
				array_filter(
					array(
						'org'     => $org,
						'history' => $history ? 1 : 0,
					)
				)
			)->with_views( $views )
		);
		Card::close();
		Page::close();
	}

	private static function view_counts( int $org ): array {
		global $wpdb;
		$rows = Db::rows(
			\RoosterLMS\Data\SqlPart::of( 'SELECT ( ra.open_slot IS NULL ) AS rl_revoked, COUNT(*) AS n FROM %i ra JOIN %i o ON o.id = ra.org_id WHERE o.status NOT IN (%d, %d)', Db::table( 'role_assignments' ), Db::table( 'orgs' ), OrgStatus::DELETED->value, OrgStatus::PENDING->value )->add( ScreenScope::unit_where( 'ra.org_id', 'ra.unit_id' ) )->add( $org > 0 ? \RoosterLMS\Data\SqlPart::of( ' AND ra.org_id = %d', $org ) : \RoosterLMS\Data\SqlPart::of( '' ) )->add( ' GROUP BY rl_revoked' )
		);
		$out  = array(
			'current' => 0,
			'history' => 0,
		);
		foreach ( $rows as $row ) {
			$out[ 1 === (int) $row['rl_revoked'] ? 'history' : 'current' ] = (int) $row['n'];
		}
		return $out;
	}

	private function render_new(): void {
		$org_id = self::asked_org( true );
		$org    = $org_id > 0 ? Services::org_repo()->get( $org_id ) : null;
		$all    = ScreenCards::link_html( __( 'All unit roles', 'rooster-lms' ), self::url() );
		if ( null === $org ) {
			Page::open(
				self::PAGE,
				array(
					'entry'   => 'new_unit_role',
					'pin'     => false,
					'actions' => $all,
				)
			);
			if ( Request::int( 'org' ) > 0 ) {
				echo wp_kses( Ui::notice( __( 'That organisation is not active, or you may not manage it.', 'rooster-lms' ), 'destructive' ), Kses::admin() );
			}
			ScreenCards::org_step( self::PAGE, 'choose_org', AdminModule::UNIT_ROLES_SLUG );
			Page::close();
			return;
		}
		$units = self::unit_choices( $org );
		$unit  = Request::int( 'unit' );
		if ( ! isset( $units[ $unit ] ) && 1 === count( $units ) ) {
			$unit = (int) array_key_first( $units );
		}
		$chosen = isset( $units[ $unit ] );
		/* translators: %s: an organisation's name. */
		$desc    = sprintf( __( 'Organisation: %s', 'rooster-lms' ), Pickers::org_options( true )[ $org->id ] ?? $org->name );
		$actions = '';
		if ( 0 === Pickers::only_org() ) {
			$actions .= ScreenCards::link_html( __( 'Change organisation', 'rooster-lms' ), self::url( array( 'action' => 'new' ) ) );
		}
		if ( $chosen ) {
			/* translators: %s: the path of a unit, e.g. "Hotel Blue / Kitchen". */
			$desc .= ' · ' . sprintf( __( 'Unit: %s', 'rooster-lms' ), self::path_of( $unit ) );
			if ( count( $units ) > 1 ) {
				$actions .= ScreenCards::link_html(
					__( 'Change unit', 'rooster-lms' ),
					self::url(
						array(
							'action' => 'new',
							'org'    => $org->id,
						)
					)
				);
			}
		}
		Page::open(
			self::PAGE,
			array(
				'entry'   => 'new_unit_role',
				'pin'     => false,
				'desc'    => $desc,
				'actions' => $actions . $all,
			)
		);
		if ( array() === $units ) {
			Card::open( self::PAGE, 'give_roles', array( 'pin' => false ) );
			Card::empty_state(
				__( 'No unit of this organisation can have managers.', 'rooster-lms' ),
				__( 'Allow managers for a level or a unit type first.', 'rooster-lms' ),
				Ui::button(
					__( 'Levels and unit types', 'rooster-lms' ),
					'secondary',
					array(
						'href' => AdminModule::page_url(
							AdminModule::LEVELS_SLUG,
							array(
								'action' => 'edit',
								'org'    => $org->id,
							)
						),
						'size' => 'sm',
					)
				)
			);
			Card::close();
			Page::close();
			return;
		}
		if ( ! $chosen ) {
			Card::open( self::PAGE, 'choose_unit', array( 'pin' => false ) );
			\RoosterLMS\Admin\OrgsPage::footer_form( self::unit_step( $org, $units ), 'rooster-lms-unit-role-step-form' );
			Card::close();
			Page::close();
			return;
		}
		Card::open( self::PAGE, 'give_roles', array( 'pin' => false ) );
		\RoosterLMS\Admin\OrgsPage::footer_form( OrgTabs::role_assign_form( $org, $unit, self::url( array( 'org' => $org->id ) ) ), 'rooster-lms-role-assign-form' );
		Card::close();
		Page::close();
	}

	public static function unit_choices( Org $org ): array {
		return Pickers::unit_options( $org, static fn( OrgUnit $u ): bool => UnitLabels::allows_unit( $org, $u, Level::ALLOWS_MANAGERS ) );
	}

	private static function unit_step( Org $org, array $units ): string {
		$html   = '<form method="get" action="' . esc_url( admin_url( 'edit.php' ) ) . '" class="rooster-lms-unit-step">';
		$html  .= AdminPost::hidden_get(
			AdminModule::UNIT_ROLES_SLUG,
			array(
				'action' => 'new',
				'org'    => $org->id,
			)
		);
		$select = '<select id="rooster-lms-unit-role-unit" name="unit" required aria-describedby="rooster-lms-unit-role-unit-help">';
		foreach ( $units as $id => $label ) {
			$select .= '<option value="' . esc_attr( (string) $id ) . '">' . esc_html( $label ) . '</option>';
		}
		$select .= '</select>';
		$html   .= Card::rows_html( array( Field::row( __( 'Unit', 'rooster-lms' ), $select, __( 'The roles cover this unit and every unit below it.', 'rooster-lms' ), array( 'for' => 'rooster-lms-unit-role-unit' ) ) ) );
		return $html . '<p class="submit">' . Ui::button( __( 'Continue', 'rooster-lms' ), 'primary', array( 'type' => 'submit' ) ) . '</p></form>';
	}

	private function render_edit( int $id ): void {
		$ra  = $id > 0 ? Services::role_assignment_repo()->get( $id ) : null;
		$org = null !== $ra && self::in_scope( $ra ) ? Services::org_repo()->get( $ra->org_id ) : null;
		if ( null === $ra || null === $org ) {
			ScreenCards::not_found( self::PAGE, __( 'Role assignment not found', 'rooster-lms' ), __( 'This role assignment does not exist, or you may not manage it.', 'rooster-lms' ), __( 'All unit roles', 'rooster-lms' ), self::url() );
			return;
		}
		$person   = MemberRepository::users( array( $ra->user_id ) )[ $ra->user_id ] ?? array(
			'display_name' => '#' . $ra->user_id,
			'user_email'   => '',
		);
		$today    = UnitRolesTable::day_in( $org->timezone );
		$org_name = Pickers::org_options( false )[ $org->id ] ?? $org->name;
		$actions  = UnitRolesTable::actions( $ra->id, $org->id, $ra->unit_id, $org_name );
		$badge    = UnitRolesTable::state_badge( $ra->open, $ra->starts_on, $ra->ends_on, $today, $ra->revoked_at );
		Page::open(
			self::PAGE,
			array(
				'record'  => (string) $person['display_name'],
				'meta'    => $badge,
				/* translators: 1: an organisation's name; 2: the path of a unit, e.g. "Hotel Blue / Kitchen". */
				'desc'    => sprintf( __( 'Organisation: %1$s · Unit: %2$s', 'rooster-lms' ), $org_name, self::path_of( $ra->unit_id ) ),
				'actions' => ScreenCards::actions_html( array_slice( $actions, 2 ) ) . ScreenCards::link_html( __( 'All unit roles', 'rooster-lms' ), self::url() ),
			)
		);
		Card::open( self::PAGE, 'assignment', array( 'pin' => false ) );
		echo wp_kses(
			Card::rows_html(
				array(
					Field::row( __( 'Person', 'rooster-lms' ), esc_html( (string) $person['display_name'] ) . ( '' !== (string) $person['user_email'] ? '<br /><span class="description">' . esc_html( (string) $person['user_email'] ) . '</span>' : '' ), '', array( 'id' => 'rooster-lms-role-person-row' ) ),
					Field::row( __( 'Organisation', 'rooster-lms' ), esc_html( $org_name ), '', array( 'id' => 'rooster-lms-role-org-row' ) ),
					Field::row( __( 'Unit', 'rooster-lms' ), esc_html( self::path_of( $ra->unit_id ) ), '', array( 'id' => 'rooster-lms-role-unit-row' ) ),
					Field::row( __( 'State', 'rooster-lms' ), $badge, '', array( 'id' => 'rooster-lms-role-state-row' ) ),
				)
			),
			Kses::admin()
		);
		if ( ! $ra->open ) {
			$roles = implode( ', ', \RoosterLMS\Orgs\ManagerTitles::role_labels( $ra->roles, $org, $ra->unit_id ) );
			/* translators: %s: role labels, e.g. "Hotel manager, Reporter". */
			echo '<p class="rooster-lms-role-revoked">' . esc_html( sprintf( __( 'These roles were revoked: %s. The assignment is kept as history; give the roles again to start a new one.', 'rooster-lms' ), $roles ) ) . '</p>';
			Card::close();
			Page::close();
			return;
		}
		Card::close();
		Card::open( self::PAGE, 'roles', array( 'pin' => false ) );
		\RoosterLMS\Admin\OrgsPage::footer_form( self::edit_form( $org, $ra ), 'rooster-lms-role-edit-form' );
		Card::close();
		Card::open( self::PAGE, 'revoke', array( 'pin' => false ) );
		echo wp_kses( ScreenCards::buttons_html( array_slice( $actions, 1, 1 ) ), Kses::admin() );
		Card::close();
		Page::close();
	}

	private static function in_scope( RoleAssignment $ra ): bool {
		if ( ! isset( Pickers::org_options( false )[ $ra->org_id ] ) ) {
			return false;
		}
		$scope = ScreenScope::unit_scope( $ra->org_id );
		return null === $scope || array() !== array_intersect( $scope, Services::org_unit_repo()->ancestor_ids( $ra->unit_id ) );
	}

	public static function edit_form( Org $org, RoleAssignment $ra ): string {
		$html  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rooster-lms-role-assign rooster-lms-role-edit">';
		$html .= OrgHandlers::hidden_fields( 'rooster_lms_role_assign', $org->id, 'structure' );
		$html .= AdminPost::back_field(
			self::url(
				array(
					'action' => 'edit',
					'id'     => $ra->id,
				)
			)
		);
		$html .= '<input type="hidden" name="unit" value="' . esc_attr( (string) $ra->unit_id ) . '" />';
		$html .= '<input type="hidden" name="identifier" value="' . esc_attr( (string) $ra->user_id ) . '" />';
		$roles = '';
		foreach ( array( MemberRole::MANAGER, MemberRole::INSTRUCTOR, MemberRole::REPORTER ) as $role ) {
			$roles .= Ui::check(
				'<input type="checkbox" name="roles[]" value="' . esc_attr( $role->slug() ) . '"' . checked( $ra->has( $role ), true, false ) . ' />',
				esc_html( \RoosterLMS\Orgs\ManagerTitles::role_label( $role, $org, $ra->unit_id ) ),
				array( 'class' => 'rooster-lms-role' )
			);
		}
		$html .= Card::rows_html(
			array(
				Field::row(
					__( 'Roles', 'rooster-lms' ),
					$roles,
					'',
					array(
						'id'     => 'rooster-lms-role-edit-roles',
						'layout' => 'grid',
					)
				),
				Field::row( __( 'From', 'rooster-lms' ), '<input type="date" id="rooster-lms-role-starts" name="starts_on" value="' . esc_attr( (string) $ra->starts_on ) . '" aria-describedby="rooster-lms-role-days-help" />', '', array( 'for' => 'rooster-lms-role-starts' ) ),
				Field::row(
					__( 'Until', 'rooster-lms' ),
					'<input type="date" id="rooster-lms-role-ends" name="ends_on" value="' . esc_attr( (string) $ra->ends_on ) . '" aria-describedby="rooster-lms-role-days-help" />',
					__( 'Days of the organisation\'s calendar; leave them empty for no limit.', 'rooster-lms' ),
					array(
						'for'     => 'rooster-lms-role-ends',
						'help_id' => 'rooster-lms-role-days-help',
					)
				),
			)
		);
		$html .= '<p class="submit">' . Ui::button(
			__( 'Save roles', 'rooster-lms' ),
			'primary',
			array(
				'type' => 'submit',
				'name' => 'submit',
				'id'   => 'rooster-lms-role-edit-submit',
			)
		) . '</p>';
		return $html . '</form>';
	}

	private static function path_of( int $unit_id ): string {
		$path = (string) ( Services::org_unit_repo()->path_labels( array( $unit_id ), Names::display_language() )[ $unit_id ] ?? '' );
		return '' !== $path ? $path : '#' . $unit_id;
	}

	public function revoke(): void {
		RowHandlers::row(
			self::REVOKE,
			AdminModule::ORGS_CAP,
			static fn( int $id ): string => Services::role_assignments()->revoke( $id, AdminPost::actor() ) ? 'role_revoked' : 'nothing_changed',
			self::url()
		);
	}

	public function bulk(): void {
		$request = Bulk::read( self::BULK, AdminModule::ORGS_CAP );
		$back    = AdminPost::back( self::url() );
		if ( UnitRolesTable::REVOKE !== $request['op'] || array() === $request['ids'] ) {
			AdminPost::redirect( $back, 'nothing_changed' );
		}
		$actor   = AdminPost::actor();
		$done    = 0;
		$refused = array();
		foreach ( $request['ids'] as $id ) {
			try {
				if ( Services::role_assignments()->revoke( $id, $actor ) ) {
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
				'role_assignments_revoked',
				array(
					'type'  => 'warning',
					'items' => $refused,
				)
			);
		}
		AdminPost::redirect( $back, 'role_assignments_revoked', array( $done ) );
	}

	private static function item_name( int $id ): string {
		$ra = Services::role_assignment_repo()->get( $id );
		if ( null === $ra ) {
			return '#' . $id;
		}
		$person = (string) ( MemberRepository::users( array( $ra->user_id ) )[ $ra->user_id ]['display_name'] ?? '#' . $ra->user_id );
		/* translators: 1: a person's name; 2: a unit's path. */
		return sprintf( __( '%1$s (%2$s)', 'rooster-lms' ), $person, self::path_of( $ra->unit_id ) );
	}
}
