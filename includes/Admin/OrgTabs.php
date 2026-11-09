<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Admin\Tables\StaticTable;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\Render\OrgStructure;
use RoosterLMS\Core\Settings;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\Level;
use RoosterLMS\Orgs\Levels;
use RoosterLMS\Orgs\MemberRepository;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\OrgBranding;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\OrgUnit;
use RoosterLMS\Orgs\OrgUnitService;
use RoosterLMS\Orgs\RoleAssignment;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\Orgs\UnitWallets;
use RoosterLMS\Rest\LevelsController;
use RoosterLMS\Rest\UnitsController;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class OrgTabs {

	private const BUILDER_ORGS = 200;

	public static function tabs( Org $org ): array {
		$out = array();
		foreach ( self::entries( $org ) as $slug => $entry ) {
			$out[ $slug ] = $entry['label'];
		}
		return $out;
	}

	public static function renders_own_form( Org $org, string $slug ): bool {
		return self::entries( $org )[ $slug ]['own_form'] ?? false;
	}

	private static function entries( Org $org ): array {
		$tabs = array();
		foreach ( array(
			'details'      => __( 'Details', 'rooster-lms' ),
			'members'      => __( 'Members', 'rooster-lms' ),
			'catalogue'    => __( 'Catalogue', 'rooster-lms' ),
			'branding'     => __( 'Branding', 'rooster-lms' ),
			'structure'    => __( 'Structure', 'rooster-lms' ),
			'job_roles'    => __( 'Job roles', 'rooster-lms' ),
			'registration' => __( 'Registration fields', 'rooster-lms' ),
			'programme'    => __( 'Programme', 'rooster-lms' ),
			'assessments'  => __( 'Assessments', 'rooster-lms' ),
			'settings'     => __( 'Settings', 'rooster-lms' ),
		) as $slug => $label ) {
			$tabs[ $slug ] = array(
				'label'    => $label,
				'own_form' => false,
			);
		}
		$extra = apply_filters( 'rooster_lms_org_admin_tabs', array(), $org );
		foreach ( is_array( $extra ) ? $extra : array() as $slug => $entry ) {
			$slug  = is_string( $slug ) ? $slug : '';
			$label = is_array( $entry ) ? ( $entry['label'] ?? null ) : $entry;
			if ( '' === $slug || sanitize_key( $slug ) !== $slug || isset( $tabs[ $slug ] ) || in_array( $slug, Request::ORG_TABS, true ) || ! is_string( $label ) || '' === trim( $label ) ) {
				continue;
			}
			$tabs[ $slug ] = array(
				'label'    => wp_strip_all_tags( $label ),
				'own_form' => is_array( $entry ) && true === ( $entry['own_form'] ?? false ),
			);
		}
		return $tabs;
	}

	public static function slugs( Org $org ): array {
		return array_keys( self::tabs( $org ) );
	}

	public static function is_extension( Org $org, string $slug ): bool {
		return '' !== $slug && ! in_array( $slug, Request::ORG_TABS, true ) && in_array( $slug, self::slugs( $org ), true );
	}

	public function render( Org $org, string $tab ): void {
		switch ( $tab ) {
			case 'branding':
				$this->branding( $org );
				break;
			case 'structure':
			case 'locations':
				$this->structure( $org );
				break;
			case 'job_roles':
				$this->job_roles( $org );
				break;
			case 'registration':
				$this->registration( $org );
				break;
			case 'programme':
				$this->programme( $org );
				break;
			case OrgAssessments::TAB:
				( new OrgAssessments() )->render( $org );
				break;
			case 'settings':
				$this->settings( $org );
				break;
			default:
				$this->extension( $org, $tab );
		}
	}

	private function branding( Org $org ): void {
		$stored = NameFields::edits_stored();
		$lang   = NameFields::language();
		$texts  = $stored ? OrgBranding::default_texts( $org ) : Services::strings()->translate_fields( TextObject::ORG, $org->id, OrgBranding::default_texts( $org ), $lang );
		Card::open( OrgsPage::PAGE, 'branding' );
		echo wp_kses( self::open( 'rooster_lms_org_branding', $org, 'branding', '', 'rooster-lms-org-branding-form' ), Kses::admin() );
		$own  = $stored ? $org->logo_id : (int) ( OrgBranding::texts( $org, $lang )['logo_id'] ?? 0 );
		$own  = null !== $own && $own > 0 ? $own : null;
		$show = $own ?? ( $stored ? null : $org->logo_id );
		$logo = null === $own ? '' : (string) $own;
		$preview = null === $show ? '' : self::logo_image( $show );
		$none    = $stored || null !== $own ? __( 'No logo', 'rooster-lms' ) : '';
		$picker  = '<div class="rooster-lms-logo-preview" data-rooster-lms-logo-preview="rooster-lms-logo-id" data-none="' . esc_attr( __( 'No logo', 'rooster-lms' ) ) . '">' . ( '' !== $preview ? $preview : '<span class="rooster-lms-logo-none">' . esc_html( '' !== $none ? $none : __( 'No logo', 'rooster-lms' ) ) . '</span>' ) . '</div>';
		if ( ! $stored && null === $own ) {
			/* translators: %s: language name, e.g. "Ελληνικά". */
			$picker .= '<p class="description rooster-lms-logo-fallback">' . esc_html( sprintf( __( 'Uses the logo of %s.', 'rooster-lms' ), Names::native_name( Names::default_language() ) ) ) . '</p>';
		}
		$picker .= '<input type="hidden" id="rooster-lms-logo-id" name="logo_id" value="' . esc_attr( $logo ) . '" /><p class="rooster-lms-logo-actions">' . Ui::media_buttons( 'rooster-lms-logo-id', '' !== $logo ) . '</p>';
		echo wp_kses(
			Card::rows_html(
				array(
					self::text_row( 'display_name', __( 'Display name', 'rooster-lms' ), $texts['display_name'], 190, __( 'The name shown in e-mails. Leave empty to use the organisation\'s name.', 'rooster-lms' ) ),
					\RoosterLMS\UI\Admin\Field::row(
						__( 'Logo', 'rooster-lms' ),
						$picker,
						$stored ? __( 'An image from the media library. Without one, the site icon is used.', 'rooster-lms' ) : __( 'An image from the media library for this language only. Without one, the logo of the default language is used.', 'rooster-lms' ),
						array( 'id' => 'rooster-lms-logo-row' )
					),
					self::text_row( 'color', __( 'Colour', 'rooster-lms' ), $org->brand_color, 7, $stored ? __( 'A hex colour such as #1d4ed8. Leave empty for the default.', 'rooster-lms' ) : __( 'A hex colour such as #1d4ed8, one for every language. Leave empty for the default.', 'rooster-lms' ), 'code', '#?[0-9a-fA-F]{3}([0-9a-fA-F]{3})?' ),
					self::text_row( 'sender_name', __( 'Sender name', 'rooster-lms' ), $texts['sender_name'], 100, __( 'The "From" name of the e-mails. Leave empty for the site\'s.', 'rooster-lms' ) ),
					\RoosterLMS\UI\Admin\Field::row(
						__( 'E-mail footer', 'rooster-lms' ),
						'<textarea id="rooster-lms-email-footer" name="email_footer" rows="4" class="large-text" maxlength="2000" aria-describedby="rooster-lms-email-footer-help">' . esc_textarea( $texts['email_footer'] ) . '</textarea>',
						__( 'Plain text; line breaks are kept.', 'rooster-lms' ),
						array( 'for' => 'rooster-lms-email-footer' )
					),
				)
			),
			Kses::admin()
		);
		echo '</form>';
		OrgsPage::footer_submit( __( 'Save branding', 'rooster-lms' ), 'rooster-lms-org-branding-form' );
		Card::close();

		Card::open( OrgsPage::PAGE, 'preview' );
		$lang = ! NameFields::edits_stored() ? NameFields::language() : ( '' !== $org->lang ? $org->lang : \RoosterLMS\I18n\Language::site_language() );
		$html = Services::branded_renderer()->render(
			$org->id,
			$lang,
			__( 'Example e-mail', 'rooster-lms' ),
			'<p>' . esc_html__( 'This is how Rooster LMS e-mails to this organisation\'s members look.', 'rooster-lms' ) . '</p>'
		);
		self::preview_frame( $html, __( 'Preview of the branded e-mail', 'rooster-lms' ) );
		Card::close();

		OrgSignaturesCard::render( $org );
	}

	public static function preview_frame( string $html, string $title ): void {
		printf(
			'<iframe class="rooster-lms-mail-preview skip-lazy" data-no-lazy="1" sandbox="" referrerpolicy="no-referrer" title="%1$s" srcdoc="%2$s"></iframe>',
			esc_attr( $title ),
			esc_attr( $html )
		);
	}

	private function structure( Org $org ): void {
		if ( $this->builder( $org ) ) {
			return;
		}
		$lang  = Names::display_language();
		$here  = self::tab_url( $org, 'structure' );
		$units = UnitLabels::units( $org->id, null, false, true );
		$per   = self::per_depth( $org, $lang );

		echo '<div class="rooster-lms-structure-tab">';
		Card::open(
			OrgsPage::PAGE,
			'units',
			array(
				'title'   => UnitLabels::structure_for( $org, $lang ),
				'actions' => self::screen_action( AdminModule::UNITS_SLUG, $org, __( 'Open in the Units list', 'rooster-lms' ) ),
			)
		);
		$classic = UnitLabels::classic_words( $org ) && UnitLabels::depth_count( $org ) < 2;
		Card::desc( self::structure_description( $org, $classic ) );
		$this->units_table( $org, $units, $per, $here, $lang );
		Card::close();
		$this->archived_units( $org, $per, $here, $lang );
		Structure\UnitForms::add(
			$org,
			Request::int( 'parent' ),
			Request::int( 'type_id' ),
			'',
			'',
			static function ( string $heading ): void {
				Card::open( OrgsPage::PAGE, 'add_unit', array( 'title' => $heading ) );
			}
		);
		Card::close();
		$this->unit_panel( $org, $per, $here, $lang );
		Structure\LevelsEditor::render( $org, '', OrgsPage::PAGE );
		echo '</div>';
	}

	public static function is_builder( Org $org, string $tab ): bool {
		if ( 'structure' !== $tab && 'locations' !== $tab ) {
			return false;
		}
		$open = $org->is_active() ? Structure\BuilderLink::available( $org->id ) : \RoosterLMS\Orgs\Builder\Access::OK === \RoosterLMS\Orgs\Builder\Access::check( $org->id, get_current_user_id() );
		return $open && '' !== Builder::register_script();
	}

	private function builder( Org $org ): bool {
		$user = get_current_user_id();
		if ( ! self::is_builder( $org, 'structure' ) ) {
			return false;
		}
		$scope = OrgScope::for_user( $user );
		$actor = $scope->is_site_wide() ? \RoosterLMS\Domain\Actor::admin( $user ) : \RoosterLMS\Domain\Actor::manager( $user );
		$payload = \RoosterLMS\Orgs\Builder\Payload::build( $org, $actor, array( 'lang' => NameFields::language() ) );
		$orgs    = self::builder_orgs( $org, $scope );
		Builder::boot(
			array(
				'api'      => \RoosterLMS\Orgs\Builder\Payload::API,
				'mode'     => 'org',
				'orgId'    => $org->id,
				'surface'  => 'admin',
				'userId'   => $user,
				'payload'  => $payload,
				'orgs'     => $orgs['orgs'],
				'orgsMore' => $orgs['more'],
				'orgsUrl'  => $orgs['more'] ? self::builder_url_template() : '',
				'arBranch' => \RoosterLMS\Orgs\ApparentRoot::filters() && \RoosterLMS\Orgs\ApparentRoot::site_admin(),
				'links'    => array(
					'members'   => EditLanguage::link(
						AdminModule::page_url(
							AdminModule::ORGS_SLUG,
							array(
								'action' => 'edit',
								'org'    => $org->id,
								'tab'    => 'members',
							)
						)
					),
					'offerings' => AdminModule::page_url( AdminModule::OFFERINGS_SLUG, array( 'org' => $org->id ) ),
				),
			)
		);
		wp_enqueue_script( Builder::HANDLE );
		if ( wp_style_is( Builder::HANDLE, 'registered' ) ) {
			wp_enqueue_style( Builder::HANDLE );
		}
		Card::open(
			OrgsPage::PAGE,
			'builder',
			array(
				'title' => UnitLabels::structure_for( $org, NameFields::language() ),
				'flush' => true,
			)
		);
		echo '<div class="rooster-lms-structure-tab rooster-lms-structure-tab--builder">';
		echo wp_kses(
			Builder::mount_html(
				'org',
				array(
					'org'     => $org->id,
					'surface' => 'admin',
				),
				OrgStructure::outline( $payload )
			),
			Kses::admin()
		);
		echo '</div>';
		Card::close();
		return true;
	}

	private static function builder_orgs( Org $org, OrgScope $scope ): array {
		$lang = NameFields::language();
		$more = false;
		if ( $scope->is_site_wide() ) {
			$names = Services::org_repo()->names_page( 0, self::BUILDER_ORGS + 1, $lang );
			$more  = count( $names ) > self::BUILDER_ORGS;
			$names = array_slice( $names, 0, self::BUILDER_ORGS, true );
		} else {
			$ids = array();
			foreach ( $scope->scoped_org_ids( OrgScope::MANAGE_MASK ) as $id ) {
				if ( $scope->can_view_reports( $id ) ) {
					$ids[] = $id;
				}
			}
			$names = array() === $ids ? array() : Services::org_repo()->names( $ids, $lang );
		}
		if ( ! isset( $names[ $org->id ] ) ) {
			$names[ $org->id ] = (string) ( Services::org_repo()->names( array( $org->id ), $lang )[ $org->id ] ?? $org->name );
		}
		if ( count( $names ) < 2 ) {
			return array(
				'orgs' => array(),
				'more' => false,
			);
		}
		$out = array();
		foreach ( $names as $id => $name ) {
			$out[] = array(
				'id'   => (int) $id,
				'name' => (string) $name,
				'url'  => EditLanguage::link( Structure\BuilderLink::url( (int) $id ) ),
			);
		}
		return array(
			'orgs' => \RoosterLMS\I18n\Collate::sort( $out, static fn( array $o ): string => $o['name'], $lang ),
			'more' => $more,
		);
	}

	private static function builder_url_template(): string {
		return AdminModule::page_url(
			AdminModule::ORGS_SLUG,
			array(
				'action' => 'edit',
				'org'    => '%d',
				'tab'    => 'structure',
			) + ( NameFields::multilingual() ? array( NameFields::LANG_ARG => NameFields::language() ) : array() )
		);
	}

	private static function per_type( Org $org, string $lang ): array {
		$out   = array();
		$level = $org->settings->level( 0 );
		$rows  = array( 0 => null === $level ? '' : $level->icon );
		foreach ( $org->settings->types() as $type ) {
			$rows[ $type->id ] = $type->icon;
		}
		$root = Services::org_unit_repo()->root( $org->id );
		foreach ( $rows as $id => $icon ) {
			$children = array();
			if ( 0 === $id ) {
				$children = null === $root ? array() : UnitLabels::child_types( $org, $root );
			} else {
				foreach ( $org->settings->type( $id )?->children ?? array() as $child ) {
					$found = $org->settings->type( $child );
					if ( null !== $found ) {
						$children[] = $found;
					}
				}
			}
			$ids  = array_map( static fn( $t ): int => $t->id, $children );
			$menu = array();
			foreach ( count( $ids ) > 1 ? $ids : array() as $child ) {
				$menu[ $child ] = UnitLabels::phrase_for( $org, 'add', $child, $lang );
			}
			$out[ $id ] = array(
				'label'    => UnitLabels::label( $org, $id, false, $lang ),
				'icon'     => $icon,
				'deeper'   => array() !== $ids,
				'add'      => 1 === count( $ids ) ? UnitLabels::phrase_for( $org, 'add', $ids[0], $lang ) : '',
				'menu'     => $menu,
				'confirm'  => $id > 0 ? UnitLabels::phrase_for( $org, 'confirm_archive', $id, $lang ) : '',
				'name'     => $id > 0 ? UnitLabels::phrase_for( $org, 'name', $id, $lang ) : '',
				'wallet'   => $id > 0 && UnitLabels::allows_type( $org, $id, Level::ALLOWS_WALLET ),
				'managers' => $id > 0 && UnitLabels::allows_type( $org, $id, Level::ALLOWS_MANAGERS ),
			);
		}
		return $out;
	}

	private static function add_menu( array $menu, string $base, string $sr ): string {
		$out = '';
		foreach ( $menu as $type => $text ) {
			$out .= '<li><a href="' . esc_url( add_query_arg( 'type_id', $type, $base ) . '#rooster-lms-unit-add' ) . '">' . esc_html( $text ) . $sr . '</a></li>';
		}
		/* translators: a row's menu listing the kinds of unit that can be added inside the unit ("Add…"). */
		return '<details class="rooster-lms-unit-addmenu"><summary>' . esc_html_x( 'Add…', 'unit types menu', 'rooster-lms' ) . $sr . '</summary><ul>' . $out . '</ul></details>';
	}

	private static function prime( array $units ): void {
		$ids = array();
		foreach ( $units as $unit ) {
			$ids[] = $unit->id;
			$ids[] = $unit->parent_id;
		}
		OrgScope::for_user( get_current_user_id() )->prime_units( $ids );
	}

	private function archived_units( Org $org, array $per, string $here, string $lang ): void {
		$all      = Services::org_unit_repo()->for_org( $org->id, true );
		$archived = array_values( array_filter( $all, static fn( OrgUnit $u ): bool => ! $u->is_root() && ! $u->is_active() ) );
		if ( array() === $archived ) {
			return;
		}
		$active = array();
		foreach ( $all as $unit ) {
			if ( $unit->is_active() ) {
				$active[ $unit->id ] = $unit;
			}
		}
		$labels = UnitLabels::names( $archived, $lang );
		$rows   = array();
		self::prime( $all );
		foreach ( $archived as $unit ) {
			$name    = (string) ( $labels[ $unit->id ] ?? $unit->name );
			$actions = array();
			if ( current_user_can( AdminModule::ORGS_CAP ) || current_user_can( 'rooster_lms_manage_unit', $org->id, $unit->parent_id ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster capabilities (Core\Capabilities::UNIT_META).
				$retype = isset( $active[ $unit->parent_id ] ) ? \RoosterLMS\Orgs\OrgUnitService::restore_types( $org, $unit, $active[ $unit->parent_id ] ) : array();
				foreach ( $retype as $type ) {
					/* translators: %s: the name of a unit type, already in quotes. */
					$actions[] = array( 'key' => 'restore' ) + RowActions::action( sprintf( __( 'Restore as %s', 'rooster-lms' ), '“' . UnitLabels::label( $org, $type->id, false, $lang ) . '”' ), 'rooster_lms_unit_restore', $unit->id, array( 'type_id' => $type->id ) );
				}
				if ( isset( $active[ $unit->parent_id ] ) && array() === $retype ) {
					$actions[] = RowActions::restore( 'rooster_lms_unit_restore', $unit->id );
				}
				$actions[] = RowActions::delete( 'rooster_lms_unit_delete', $unit->id, $name );
			}
			$rows[] = Tables\ScreenTable::row_of(
				'<tr data-unit="' . esc_attr( (string) $unit->id ) . '" data-state="archived">'
					/* translators: %s: the name of a unit of the organisation's structure. */
					. ( array() === $actions ? '<td class="rooster-lms-table__check"></td>' : DataTable::check_cell( $unit->id, sprintf( __( 'Select %s', 'rooster-lms' ), $name ) ) )
					. '<td>' . esc_html( $name ) . ( isset( $active[ $unit->parent_id ] ) ? '' : ' <span class="rooster-lms-muted">' . esc_html__( '(the unit above it is archived)', 'rooster-lms' ) . '</span>' ) . RowActions::html( $actions ) . '</td>'
					. '<td>' . self::level_cell( self::at_depth( $per, UnitLabels::type_of( $org, $unit ) ) ) . '</td></tr>',
				array( 'name' => $name ),
				$name
			);
		}
		Card::open( OrgsPage::PAGE, 'archived_units' );
		DataTable::display(
			new Tables\ScreenTable(
				'admin.org-units-archived',
				array(
					new Column( 'name', __( 'Name', 'rooster-lms' ), true, 'start', false ),
					new Column( 'level', $org->settings->type_mode() ? __( 'Type', 'rooster-lms' ) : __( 'Level', 'rooster-lms' ) ),
				),
				$rows,
				array(
					'class'       => 'rooster-lms-units-archived',
					'caption'     => __( 'Archived units', 'rooster-lms' ),
					'mode'        => 'none',
					'cap'         => AdminModule::ORGS_CAP,
					'base'        => $here,
					'prefix'      => 'archived_',
					'bulk'        => Bulk::standard( 'archived' ),
					'bulk_fields' => Bulk::fields( 'rooster_lms_units_bulk' ),
				)
			)
		);
		Card::close();
	}

	private static function per_depth( Org $org, string $lang ): array {
		if ( $org->settings->type_mode() ) {
			return self::per_type( $org, $lang );
		}
		$out = array();
		foreach ( UnitLabels::levels( $org->id ) as $level ) {
			$d         = $level->depth;
			$deeper    = UnitLabels::has_deeper( $org->id, $d );
			$out[ $d ] = array(
				'label'    => UnitLabels::level( $org->id, $d, false, $lang ),
				'icon'     => $level->icon,
				'deeper'   => $deeper,
				'add'      => $deeper ? UnitLabels::phrase( $org->id, 'add', $d + 1, $lang ) : '',
				'confirm'  => $d > 0 ? UnitLabels::phrase( $org->id, 'confirm_archive', $d, $lang ) : '',
				'name'     => $d > 0 ? UnitLabels::phrase( $org->id, 'name', $d, $lang ) : '',
				'wallet'   => UnitLabels::allows_type( $org, $d, Level::ALLOWS_WALLET ),
				'managers' => UnitLabels::allows_type( $org, $d, Level::ALLOWS_MANAGERS ),
			);
		}
		return $out;
	}

	private static function at_depth( array $per, int $depth ): array {
		return $per[ $depth ] ?? $per[ (int) max( array_keys( $per ) ) ];
	}

	private static function structure_description( Org $org, bool $classic ): string {
		$several = $org->settings->multi_unit;
		if ( $org->settings->type_mode() ) {
			return $several
				? __( 'The units of this organisation and their types. Members can belong to several units (or to the organisation itself); the managers of a unit manage it and every unit below it.', 'rooster-lms' )
				: __( 'The units of this organisation and their types. Each member belongs to one unit (or to the organisation itself); the managers of a unit manage it and every unit below it.', 'rooster-lms' );
		}
		if ( $classic ) {
			return $several
				? __( 'Departments, sites or hotels of this organisation. Members can be given several; reports and the enroller filter by them.', 'rooster-lms' )
				: __( 'Departments, sites or hotels of this organisation. Members can be given one; reports and the enroller filter by it.', 'rooster-lms' );
		}
		return $several
			? __( 'The units of this organisation, level by level. Members can belong to several units (or to the organisation itself); the managers of a unit manage it and every unit below it.', 'rooster-lms' )
			: __( 'The units of this organisation, level by level. Each member belongs to one unit (or to the organisation itself); the managers of a unit manage it and every unit below it.', 'rooster-lms' );
	}

	private function units_table( Org $org, array $units, array $per, string $here, string $lang ): void {
		$stored = NameFields::edits_stored();
		$plain  = array_values( array_filter( $units, static fn( OrgUnit $u ): bool => ! $u->is_root() ) );
		$ids    = array_map( static fn( OrgUnit $u ): int => $u->id, $plain );
		$names  = array() === $plain ? array() : array_combine( $ids, array_map( static fn( OrgUnit $u ): string => $u->name, $plain ) );
		if ( ! $stored && array() !== $plain ) {
			Services::strings()->translate_many( TextObject::LOCATION, $names, NameFields::language(), 'name' );
			Services::strings()->translate_many( TextObject::LOCATION, array_combine( $ids, array_map( static fn( OrgUnit $u ): string => $u->address, $plain ) ), NameFields::language(), 'address' );
		}
		$state  = EditLanguage::state( TextObject::LOCATION, $names );
		$counts = UnitsController::counts( $org->id );
		self::prime( $units );
		$purses = array();
		foreach ( $plain as $unit ) {
			if ( self::at_depth( $per, UnitLabels::type_of( $org, $unit ) )['wallet'] && current_user_can( 'rooster_lms_manage_unit', $org->id, $unit->parent_id ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster unit capability (Core\Capabilities::UNIT_META).
				$purses[] = $unit->id;
			}
		}
		$balances = UnitWallets::own_balances( $purses );
		$kinds    = array() === $balances ? array() : UnitWallets::kinds();
		$position = array();
		$parents  = array();
		$seen     = array();
		foreach ( $plain as $unit ) {
			$seen[ $unit->parent_id ]    = ( $seen[ $unit->parent_id ] ?? 0 ) + 1;
			$position[ $unit->id ]       = $seen[ $unit->parent_id ];
			$parents[ $unit->parent_id ] = true;
		}
		$archivable = array();
		foreach ( $plain as $unit ) {
			if ( ! isset( $parents[ $unit->id ] ) && current_user_can( 'rooster_lms_manage_unit', $org->id, $unit->parent_id ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster unit capability (Core\Capabilities::UNIT_META).
				$archivable[ $unit->id ] = true;
			}
		}
		$rows = array();
		foreach ( $units as $unit ) {
			$rows[] = StaticTable::row_of(
				$unit->is_root()
					? self::root_row( $org, $unit, self::at_depth( $per, 0 ), $counts, $here, $lang )
					: self::unit_row( $unit, self::at_depth( $per, UnitLabels::type_of( $org, $unit ) ), $position[ $unit->id ] ?? 1, isset( $archivable[ $unit->id ] ), $counts, $balances[ $unit->id ] ?? array(), $kinds, $state, $here, $stored )
			);
		}
		$columns   = array(
			new Column( 'order', _x( 'Order', 'sort position', 'rooster-lms' ), false, 'start', false ),
			new Column( 'name', __( 'Name', 'rooster-lms' ), false, 'start', false ),
			new Column( 'address', __( 'Address', 'rooster-lms' ) ),
			new Column( 'level', $org->settings->type_mode() ? __( 'Type', 'rooster-lms' ) : __( 'Level', 'rooster-lms' ) ),
			new Column( 'members', __( 'Members', 'rooster-lms' ), false, 'end' ),
		);
		$columns[] = new Column( 'actions', __( 'Actions', 'rooster-lms' ), false, 'start', false, true, false, true );

		if ( array() === $plain && ( self::at_depth( $per, 0 )['deeper'] ?? false ) ) {
			Card::empty_state( UnitLabels::units_phrase( $org, 'none_yet', $lang ) );
		}
		echo wp_kses( self::open( 'rooster_lms_unit_save', $org, 'structure', 'rooster-lms-units-form' ), Kses::admin() );
		DataTable::display(
			new StaticTable(
				'admin.org-units',
				EditLanguage::with_column( $columns ),
				$rows,
				array(
					'class'   => 'rooster-lms-units',
					'caption' => UnitLabels::structure_for( $org, $lang ),
					'empty'   => UnitLabels::units_phrase( $org, 'none_yet', $lang ),
					'mode'    => 'none',
					'cap'     => AdminModule::ORGS_CAP,
					'base'    => $here,
				)
			)
		);
		if ( array() !== $plain ) {
			echo wp_kses(
				'<p class="submit">' . Ui::button(
					__( 'Save structure', 'rooster-lms' ),
					'secondary',
					array(
						'type' => 'submit',
						'id'   => 'rooster-lms-units-save',
					)
				) . '</p>',
				Kses::admin()
			);
		}
		echo '</form>';
	}

	private static function root_row( Org $org, OrgUnit $root, array $words, array $counts, string $here, string $lang ): string {
		$name    = (string) ( Services::org_repo()->names( array( $org->id ), $lang )[ $org->id ] ?? $org->name );
		$details = OrgStructure::details( $org->seat_limit, 0, array(), array() );
		$html    = '<tr data-unit="' . esc_attr( (string) $root->id ) . '" data-depth="0" class="rooster-lms-unit-root"><td></td>';
		$html   .= '<td><strong>' . esc_html( $name ) . '</strong></td>' . EditLanguage::cell( array(), 0, $here ) . '<td></td>';
		$html   .= '<td>' . self::level_cell( $words ) . ( '' === $details ? '' : '<span class="rooster-lms-unit-details">' . esc_html( $details ) . '</span>' ) . '</td>';
		$html   .= '<td>' . esc_html( Format::number( (int) ( $counts['members'][0] ?? 0 ) ) ) . '</td>';
		$add     = $words['deeper'] ? '<a href="' . esc_url( $here . '#rooster-lms-unit-add' ) . '">' . esc_html( (string) $words['add'] ) . '</a>' : '';
		if ( $words['deeper'] && array() !== ( $words['menu'] ?? array() ) ) {
			$add = self::add_menu( $words['menu'], $here, '' );
		}
		$html .= '<td>' . $add . '</td></tr>';
		return $html;
	}

	private static function unit_row( OrgUnit $unit, array $words, int $position, bool $leaf, array $counts, array $balances, array $kinds, array $state, string $here, bool $stored ): string {
		$id     = (int) $unit->id;
		$shown  = NameFields::value( TextObject::LOCATION, $id, $unit->name, 'name' );
		$indent = $unit->depth > 1 ? ' style="padding-inline-start:' . esc_attr( (string) ( ( $unit->depth - 1 ) * 1.5 ) ) . 'em"' : '';
		$held   = $words['managers'] ? (int) ( $counts['managers'][ $id ] ?? 0 ) : 0;
		$org    = $held > 0 ? Services::org_repo()->get( $unit->org_id ) : null;
		$details = OrgStructure::details( $unit->seat_limit, $held, $balances, $kinds, null === $org ? '' : OrgStructure::managers_title( $org, $unit, Names::display_language() ) );
		$html    = '<tr data-unit="' . esc_attr( (string) $id ) . '" data-depth="' . esc_attr( (string) $unit->depth ) . '">';
		$html   .= sprintf(
			'<td><label class="screen-reader-text" for="rooster-lms-unit-order-%1$d">%2$s</label><input type="number" min="1" step="1" class="small-text" id="rooster-lms-unit-order-%1$d" name="order[%1$d]" value="%3$d" /></td>',
			$id,
			esc_html_x( 'Order', 'sort position', 'rooster-lms' ),
			$position
		);
		$html   .= sprintf(
			'<td><div class="rooster-lms-unit-name rooster-lms-unit-depth-%1$d"%2$s><label class="screen-reader-text" for="rooster-lms-unit-name-%3$d">%4$s</label><input type="text" class="regular-text" maxlength="190" id="rooster-lms-unit-name-%3$d" name="names[%3$d]" value="%5$s"%6$s /></div></td>',
			(int) $unit->depth,
			$indent,
			$id,
			esc_html( (string) $words['name'] ),
			esc_attr( $shown ),
			$stored ? ' required' : ''
		);
		$html   .= EditLanguage::cell( $state, $id, $here );
		$html   .= sprintf(
			'<td><label class="screen-reader-text" for="rooster-lms-unit-address-%1$d">%2$s</label><input type="text" class="regular-text" maxlength="255" id="rooster-lms-unit-address-%1$d" name="addresses[%1$d]" value="%3$s" /></td>',
			$id,
			esc_html__( 'Address', 'rooster-lms' ),
			esc_attr( NameFields::value( TextObject::LOCATION, $id, $unit->address, 'address' ) )
		);
		$html   .= '<td>' . self::level_cell( $words ) . ( '' === $details ? '' : '<span class="rooster-lms-unit-details">' . esc_html( $details ) . '</span>' ) . '</td>';
		$html   .= '<td>' . esc_html( Format::number( (int) ( $counts['members'][ $id ] ?? 0 ) ) ) . '</td>';
		$named   = '<span class="screen-reader-text"> ' . esc_html( $shown ) . '</span>';
		$actions = array();
		if ( $words['deeper'] && $unit->depth < OrgUnitService::MAX_DEPTH ) {
			/* translators: %s: the name of a unit of the organisation's structure, e.g. "Hotel Blue". */
			$below     = '<span class="screen-reader-text"> ' . esc_html( sprintf( __( '(below %s)', 'rooster-lms' ), $shown ) ) . '</span>';
			$actions[] = array() !== ( $words['menu'] ?? array() )
				? self::add_menu( $words['menu'], add_query_arg( 'parent', $id, $here ), $below )
				: '<a href="' . esc_url( add_query_arg( 'parent', $id, $here ) . '#rooster-lms-unit-add' ) . '">' . esc_html( (string) $words['add'] ) . $below . '</a>';
		}
		$actions[] = '<a href="' . esc_url( add_query_arg( 'unit', $id, $here ) . '#rooster-lms-unit-panel' ) . '">' . esc_html__( 'Manage', 'rooster-lms' ) . $named . '</a>';
		if ( $leaf ) {
			$actions[] = '<a href="' . esc_url( RowActions::url( 'rooster_lms_unit_archive', $id ) ) . '" class="button-link button-link-delete rooster-lms-unit-archive" data-rooster-lms-confirm="' . esc_attr( (string) $words['confirm'] ) . '">' . esc_html__( 'Archive', 'rooster-lms' ) . $named . '</a>';
			$actions[] = '<a href="' . esc_url( RowActions::url( 'rooster_lms_unit_delete', $id ) ) . '" class="button-link button-link-delete rooster-lms-unit-delete" data-rooster-lms-confirm="' . esc_attr( RowActions::delete_question( $shown ) ) . '">' . esc_html__( 'Delete', 'rooster-lms' ) . $named . '</a>';
		}
		return $html . '<td class="rooster-lms-unit-actions"><span class="rooster-lms-unit-action">' . implode( '</span> <span class="rooster-lms-unit-action" aria-hidden="true">|</span> <span class="rooster-lms-unit-action">', $actions ) . '</span></td></tr>';
	}

	private static function level_cell( array $words ): string {
		$icon = (string) $words['icon'];
		return ( '' !== $icon ? \RoosterLMS\UI\UnitIcon::svg( $icon ) . ' ' : '' ) . esc_html( (string) $words['label'] );
	}

	private function unit_panel( Org $org, array $per, string $here, string $lang ): void {
		$asked = Request::int( 'unit' );
		$unit  = $asked > 0 ? Services::org_unit_repo()->get( $asked ) : null;
		if ( null === $unit || $unit->org_id !== $org->id || $unit->is_root() || ! $unit->is_active() ) {
			return;
		}
		$words = self::at_depth( $per, UnitLabels::type_of( $org, $unit ) );
		$name  = (string) ( UnitLabels::names( array( $unit ), $lang )[ $unit->id ] ?? $unit->name );
		Card::open(
			OrgsPage::PAGE,
			'unit_panel',
			array(
				'title'   => $name,
				'meta'    => \RoosterLMS\UI\Ui::badge( (string) $words['label'], 'secondary sm' ),
				'actions' => \RoosterLMS\UI\Ui::button(
					__( 'Close', 'rooster-lms' ),
					'secondary',
					array(
						'href' => $here,
						'size' => 'sm',
					)
				),
				'pin'     => false,
			)
		);
		echo '<div class="rooster-lms-unit-panel">';

		echo '<h3>' . esc_html__( 'Move', 'rooster-lms' ) . '</h3>';
		Structure\UnitForms::move( $org, $unit, $lang, '' );

		if ( $words['wallet'] ) {
			echo '<h3>' . esc_html__( 'Seat pool', 'rooster-lms' ) . '</h3>';
			echo wp_kses( self::screen_link( AdminModule::SEAT_POOLS_SLUG, $org, __( 'Open in the Seat pools list', 'rooster-lms' ) ), Kses::admin() );
			echo wp_kses( self::pool_form( $org, $unit ), Kses::admin() );
		}

		if ( $words['managers'] ) {
			$this->unit_roles( $org, $unit, $here );
		}
		if ( $org->settings->type_mode() ) {
			Structure\UnitForms::type( $org, $unit, $lang, '' );
		}
		echo '</div>';
		Card::close();
	}

	public static function move_targets( Org $org, OrgUnit $unit ): array {
		$inside = array( $unit->id => true );
		$height = 0;
		$within = false;
		foreach ( Services::org_unit_repo()->for_org( $org->id, true ) as $u ) {
			if ( $u->id === $unit->id ) {
				$within = true;
				continue;
			}
			if ( ! $within ) {
				continue;
			}
			if ( $u->depth <= $unit->depth ) {
				break;
			}
			$inside[ $u->id ] = true;
			$height           = max( $height, $u->depth - $unit->depth );
		}
		$max = min( OrgUnitService::MAX_DEPTH, UnitLabels::depth_count( $org ) );
		$out = array();
		foreach ( UnitLabels::units( $org->id, null, false, true ) as $u ) {
			if ( ! isset( $inside[ $u->id ] ) && $u->depth + 1 + $height <= $max ) {
				$out[] = $u;
			}
		}
		return $out;
	}

	private function unit_roles( Org $org, OrgUnit $unit, string $here ): void {
		$rows   = Services::role_assignment_repo()->for_org( OrgScope::for_user( get_current_user_id() ), $org->id, $unit->id );
		$people = MemberRepository::users( array_map( static fn( RoleAssignment $r ): int => $r->user_id, $rows ) );
		$out    = array();
		$title = \RoosterLMS\Orgs\ManagerTitles::for_unit( $unit->id );
		foreach ( $rows as $row ) {
			$person = (string) ( $people[ $row->user_id ]['display_name'] ?? '#' . $row->user_id );
			$roles  = implode( ', ', \RoosterLMS\Orgs\ManagerTitles::labels_with( $row->roles, $title ) );
			$html   = '<tr data-assignment="' . esc_attr( (string) $row->id ) . '"><td>' . esc_html( $person ) . '</td><td>' . esc_html( $roles ) . '</td>';
			$html  .= '<td>' . esc_html( null === $row->starts_on ? '—' : Markup::day( $row->starts_on ) ) . '</td><td>' . esc_html( null === $row->ends_on ? '—' : Markup::day( $row->ends_on ) ) . '</td><td>';
			$html  .= self::open( 'rooster_lms_role_revoke', $org, 'structure', 'rooster-lms-inline-form' );
			$html  .= '<input type="hidden" name="assignment" value="' . esc_attr( (string) $row->id ) . '" />';
			$html  .= '<button type="submit" class="button-link button-link-delete" data-rooster-lms-confirm="' . esc_attr__( 'Revoke these roles? The person stays a member of the organisation.', 'rooster-lms' ) . '">' . esc_html__( 'Revoke', 'rooster-lms' ) . '<span class="screen-reader-text"> ' . esc_html( $person ) . '</span></button></form></td></tr>';
			$out[]  = StaticTable::row_of( $html );
		}
		echo '<h3>' . esc_html( $title['plural'] ) . '</h3>';
		echo wp_kses( self::screen_link( AdminModule::UNIT_ROLES_SLUG, $org, __( 'Open in the Unit roles list', 'rooster-lms' ) ), Kses::admin() );
		echo '<p class="description">' . esc_html__( 'The people with roles over this unit and every unit below it: managers, instructors and reporters.', 'rooster-lms' ) . '</p>';
		DataTable::display(
			new StaticTable(
				'admin.org-unit-roles',
				array(
					new Column( 'person', __( 'Person', 'rooster-lms' ), false, 'start', false ),
					new Column( 'roles', __( 'Roles', 'rooster-lms' ) ),
					new Column( 'starts', __( 'From', 'rooster-lms' ) ),
					new Column( 'ends', __( 'Until', 'rooster-lms' ) ),
					new Column( 'actions', __( 'Actions', 'rooster-lms' ), false, 'start', false, true, false, true ),
				),
				$out,
				array(
					'class'   => 'rooster-lms-unit-roles',
					'caption' => $title['plural'],
					'empty'   => __( 'No one has a role here yet.', 'rooster-lms' ),
					'mode'    => 'none',
					'cap'     => AdminModule::ORGS_CAP,
					'base'    => add_query_arg( 'unit', $unit->id, $here ),
				)
			)
		);
		echo wp_kses( self::role_assign_form( $org, $unit->id ), Kses::admin() );
	}

	public static function role_assign_form( Org $org, int $unit_id, string $back = '' ): string {
		$html  = self::open( 'rooster_lms_role_assign', $org, 'structure', 'rooster-lms-role-assign' );
		$html .= '' !== $back ? AdminPost::back_field( $back ) : '';
		$html .= '<input type="hidden" name="unit" value="' . esc_attr( (string) $unit_id ) . '" />';
		$roles = '';
		foreach ( array( MemberRole::MANAGER, MemberRole::INSTRUCTOR, MemberRole::REPORTER ) as $role ) {
			$roles .= Ui::check(
				'<input type="checkbox" name="roles[]" value="' . esc_attr( $role->slug() ) . '"' . checked( MemberRole::MANAGER === $role, true, false ) . ' />',
				esc_html( \RoosterLMS\Orgs\ManagerTitles::role_label( $role, $org, $unit_id ) ),
				array( 'class' => 'rooster-lms-role' )
			);
		}
		$html .= Card::rows_html(
			array(
				\RoosterLMS\UI\Admin\Field::row(
					__( 'User ID or e-mail address', 'rooster-lms' ),
					'<input type="text" id="rooster-lms-role-identifier" name="identifier" class="' . esc_attr( Ui::input_class( 'regular-text', array( 'medium' => true ) ) ) . '" maxlength="100" required autocomplete="off" />',
					__( 'A member of this organisation. The roles cover this unit and every unit below it.', 'rooster-lms' ),
					array( 'for' => 'rooster-lms-role-identifier' )
				),
				\RoosterLMS\UI\Admin\Field::row(
					__( 'Roles', 'rooster-lms' ),
					$roles,
					'',
					array(
						'id'     => 'rooster-lms-role-assign-roles',
						'layout' => 'grid',
					)
				),
				\RoosterLMS\UI\Admin\Field::row( __( 'From', 'rooster-lms' ), '<input type="date" id="rooster-lms-role-starts" name="starts_on" aria-describedby="rooster-lms-role-days-help" />', '', array( 'for' => 'rooster-lms-role-starts' ) ),
				\RoosterLMS\UI\Admin\Field::row(
					__( 'Until', 'rooster-lms' ),
					'<input type="date" id="rooster-lms-role-ends" name="ends_on" aria-describedby="rooster-lms-role-days-help" />',
					__( 'Days of the organisation\'s calendar; leave them empty for no limit.', 'rooster-lms' ),
					array(
						'for'     => 'rooster-lms-role-ends',
						'help_id' => 'rooster-lms-role-days-help',
					)
				),
			)
		);
		$html .= '<p class="submit">' . Ui::button(
			__( 'Give roles', 'rooster-lms' ),
			'secondary',
			array(
				'type' => 'submit',
				'id'   => 'rooster-lms-role-assign-submit',
			)
		) . '</p>';
		return $html . '</form>';
	}

	public static function pool_form( Org $org, ?OrgUnit $unit, string $back = '', string $form_id = '' ): string {
		$choose = '';
		if ( null === $unit ) {
			$options = Structure\Pickers::unit_options( $org, static fn( OrgUnit $u ): bool => null === $u->seat_limit && UnitLabels::allows_unit( $org, $u, Level::ALLOWS_WALLET ) );
			if ( array() === $options ) {
				return self::no_pool_choice( $org );
			}
			$choose = '<select id="rooster-lms-unit-pool-unit" name="unit" class="' . esc_attr( Ui::select_class() ) . '" required>';
			foreach ( $options as $value => $label ) {
				$choose .= '<option value="' . esc_attr( (string) $value ) . '">' . esc_html( $label ) . '</option>';
			}
			$choose .= '</select>';
		}
		$limit = null === $unit || null === $unit->seat_limit ? '' : (string) $unit->seat_limit;
		$html  = self::open( 'rooster_lms_unit_pool', $org, 'structure', 'rooster-lms-unit-pool', $form_id );
		$html .= '' !== $back ? AdminPost::back_field( $back ) : '';
		$html .= null === $unit ? '' : '<input type="hidden" name="unit" value="' . esc_attr( (string) $unit->id ) . '" />';
		$rows = null === $unit ? array( \RoosterLMS\UI\Admin\Field::row( __( 'Unit', 'rooster-lms' ), $choose, '', array( 'for' => 'rooster-lms-unit-pool-unit' ) ) ) : array();
		$rows[] = \RoosterLMS\UI\Admin\Field::row(
			__( 'Seats', 'rooster-lms' ),
			'<input type="number" min="0" step="1" id="rooster-lms-unit-pool-limit" name="seat_limit" value="' . esc_attr( $limit ) . '" class="' . esc_attr( Ui::input_class( 'small-text', array( 'short' => true ) ) ) . '" />',
			__( 'The most current learners in this unit and the units below it; they count against the organisation\'s own limit too. Leave empty for no pool of its own.', 'rooster-lms' ),
			array(
				'for'     => 'rooster-lms-unit-pool-limit',
				'help_id' => 'rooster-lms-unit-pool-help',
			)
		);
		$html .= Card::rows_html( $rows );
		if ( '' !== $form_id ) {
			return $html . '</form>';
		}
		$html .= '<p class="submit">' . Ui::button(
			__( 'Save seat pool', 'rooster-lms' ),
			'secondary',
			array(
				'type' => 'submit',
				'id'   => 'rooster-lms-unit-pool-submit',
			)
		) . '</p>';
		return $html . '</form>';
	}

	public static function pool_submit( string $form_id ): string {
		return Ui::button(
			__( 'Save seat pool', 'rooster-lms' ),
			'secondary',
			array(
				'type' => 'submit',
				'id'   => 'rooster-lms-unit-pool-submit',
				'form' => $form_id,
			)
		);
	}

	private static function no_pool_choice( Org $org ): string {
		$link = static fn( string $slug, array $args, string $label ): string => ' <a href="' . esc_url( AdminModule::page_url( $slug, $args ) ) . '">' . esc_html( $label ) . '</a>';
		if ( array() === Structure\Pickers::unit_options( $org ) ) {
			return '<p class="description">' . esc_html__( 'This organisation has no units yet.', 'rooster-lms' ) . $link(
				AdminModule::UNITS_SLUG,
				array(
					'action' => 'new',
					'org'    => $org->id,
				),
				__( 'Add new unit', 'rooster-lms' )
			) . '</p>';
		}
		if ( array() === Structure\Pickers::unit_options( $org, static fn( OrgUnit $u ): bool => UnitLabels::allows_unit( $org, $u, Level::ALLOWS_WALLET ) ) ) {
			return '<p class="description">' . esc_html__( 'No level or unit type of this organisation allows a seat pool.', 'rooster-lms' ) . $link(
				AdminModule::LEVELS_SLUG,
				array(
					'action' => 'edit',
					'org'    => $org->id,
				),
				__( 'Edit its levels', 'rooster-lms' )
			) . '</p>';
		}
		return '<p class="description">' . esc_html__( 'No unit can get a seat pool here: every unit whose level or type allows one has one already.', 'rooster-lms' )
			. $link( AdminModule::SEAT_POOLS_SLUG, array( 'org' => $org->id ), __( 'Open in the Seat pools list', 'rooster-lms' ) ) . '</p>';
	}

	public static function screen_link( string $slug, Org $org, string $label ): string {
		return '<p class="rooster-lms-screen-link"><a href="' . esc_url( AdminModule::page_url( $slug, array( 'org' => $org->id ) ) ) . '">' . esc_html( $label ) . '</a></p>';
	}

	public static function screen_action( string $slug, Org $org, string $label ): string {
		return \RoosterLMS\UI\Ui::button(
			$label,
			'secondary',
			array(
				'href'  => AdminModule::page_url( $slug, array( 'org' => $org->id ) ),
				'size'  => 'sm',
				'class' => 'rooster-lms-screen-link',
			)
		);
	}

	private function job_roles( Org $org ): void {
		$repo    = Services::job_role_repo();
		$current = $repo->org_ids( $org->id );
		$roles   = $repo->all( true );
		$names   = $repo->names( array_map( static fn( \RoosterLMS\Orgs\JobRole $r ): int => $r->id, $roles ), Names::display_language() );

		Card::open( OrgsPage::PAGE, 'job_roles' );
		if ( array() === $roles ) {
			Card::empty_state(
				__( 'There are no job roles yet.', 'rooster-lms' ),
				'',
				\RoosterLMS\UI\Ui::button(
					__( 'Add job roles', 'rooster-lms' ),
					'secondary',
					array(
						'href' => AdminModule::page_url( AdminModule::JOB_ROLES_SLUG ),
						'size' => 'sm',
					)
				)
			);
			Card::close();
			return;
		}
		echo wp_kses( self::open( 'rooster_lms_org_job_roles', $org, 'job_roles', '', 'rooster-lms-org-job-roles-form' ) . self::shared_open( $org, 'job_roles' ), Kses::admin() );
		$kit = Ui::kit_markup();
		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Job roles', 'rooster-lms' ) . '</legend>' . ( $kit ? '<div class="rooster-admin-checks">' : '<ul class="rooster-lms-checklist">' );
		foreach ( $roles as $role ) {
			$in = in_array( $role->id, $current, true );
			if ( ! $role->is_active() && ! $in ) {
				continue;
			}
			$archived = $role->is_active() ? '' : ' <span class="rooster-lms-muted">' . esc_html__( '(archived)', 'rooster-lms' ) . '</span>';
			if ( $kit ) {
				echo wp_kses( Ui::check( '<input type="checkbox" name="job_roles[]" value="' . (int) $role->id . '"' . checked( $in, true, false ) . ' />', esc_html( $names[ $role->id ] ?? $role->name ) . $archived ), Kses::admin() );
				continue;
			}
			printf(
				'<li><label><input type="checkbox" name="job_roles[]" value="%1$d"%2$s /> %3$s%4$s</label></li>',
				(int) $role->id,
				checked( $in, true, false ),
				esc_html( $names[ $role->id ] ?? $role->name ),
				wp_kses( $archived, Kses::admin() )
			);
		}
		echo ( $kit ? '</div>' : '</ul>' ) . '</fieldset>';
		echo wp_kses( self::shared_close() . '</form>', Kses::admin() );
		OrgsPage::footer_submit( __( 'Save job roles', 'rooster-lms' ), 'rooster-lms-org-job-roles-form' );
		Card::close();
	}

	private function registration( Org $org ): void {
		Card::open( OrgsPage::PAGE, 'registration' );
		echo wp_kses( \RoosterLMS\Blocks\Render\OrgRegistrationFields::editor( $org, NameFields::language(), \RoosterLMS\Blocks\Render\OrgRegistrationFields::ADMIN, OrgHandlers::hidden_fields( 'rooster_lms_org_registration', $org->id, 'registration' ), 'rooster-lms-org-registration-form' ), Kses::admin() );
		OrgsPage::footer_submit( __( 'Save registration fields', 'rooster-lms' ), 'rooster-lms-org-registration-form' );
		Card::close();
		\RoosterLMS\Blocks\BlockRegistry::enqueue_view_module( 'org-registration-fields' );
		foreach ( \WP_Block_Type_Registry::get_instance()->get_registered( 'rooster-lms/org-registration-fields' )?->style_handles ?? array() as $handle ) {
			wp_enqueue_style( (string) $handle );
		}
	}

	private function programme( Org $org ): void {
		$rules     = Services::access_rule_repo();
		$instances = $rules->templates( $org->id );
		$masters   = $rules->templates( 0 );
		$master_of = TemplatesPage::names( $masters );
		$labels    = TemplatesPage::names( $instances );

		Card::open( OrgsPage::PAGE, 'programme' );
		echo wp_kses( self::open( 'rooster_lms_programme_activate', $org, 'programme', '', 'rooster-lms-org-programme-form' ) . self::shared_open( $org, 'programme' ), Kses::admin() );
		$options = '<option value="0">' . esc_html__( 'None (no programme)', 'rooster-lms' ) . '</option>';
		foreach ( $instances as $template ) {
			if ( ! $template->is_active() && $org->access_tpl_id !== $template->id ) {
				continue;
			}
			$options .= sprintf( '<option value="%1$d"%2$s>%3$s</option>', (int) $template->id, selected( $org->access_tpl_id, $template->id, false ), esc_html( $labels[ $template->id ] ?? $template->name ) );
		}
		Card::rows(
			array(
				\RoosterLMS\UI\Admin\Field::row(
					__( 'Active access template', 'rooster-lms' ),
					'<select id="rooster-lms-active-template" name="template" aria-describedby="rooster-lms-active-template-help">' . $options . '</select>',
					__( 'It assigns catalogue courses to members by job role: whole courses or chosen lessons.', 'rooster-lms' ),
					array( 'for' => 'rooster-lms-active-template' )
				),
			)
		);
		echo wp_kses( self::shared_close() . '</form>', Kses::admin() );
		OrgsPage::footer_submit( __( 'Save programme', 'rooster-lms' ), 'rooster-lms-org-programme-form' );
		Card::close();

		Card::open( OrgsPage::PAGE, 'templates' );
		if ( array() === $instances ) {
			Card::empty_state( __( 'This organisation has no access template yet.', 'rooster-lms' ), __( 'Add one below, empty or with the rules of a master template.', 'rooster-lms' ) );
		} else {
			$rows  = array();
			$state = EditLanguage::state( TextObject::TEMPLATE, array_combine( array_map( static fn( $t ): int => $t->id, $instances ), array_map( static fn( $t ): string => $t->name, $instances ) ) );
			foreach ( $instances as $template ) {
				$grid = AdminModule::page_url( AdminModule::TEMPLATES_SLUG, array( 'template' => $template->id ) );
				$html = '<tr data-template="' . esc_attr( (string) $template->id ) . '"><td><a href="' . esc_url( EditLanguage::link( $grid ) ) . '">' . esc_html( $labels[ $template->id ] ?? $template->name ) . '</a>';
				if ( $org->access_tpl_id === $template->id ) {
					$html .= ' <span class="rooster-lms-status">' . esc_html__( 'Active', 'rooster-lms' ) . '</span>';
				}
				$html .= '</td>' . EditLanguage::cell( $state, $template->id, $grid ) . '<td>' . esc_html( null === $template->source_id ? '—' : ( $master_of[ $template->source_id ] ?? '—' ) ) . '</td>';
				$html .= '<td>' . esc_html( \RoosterLMS\I18n\Format::date( $template->updated_at ) ) . '</td><td>';
				$items = array( RowActions::link( __( 'Edit rules', 'rooster-lms' ), $grid, false, 'edit' ) );
				if ( null !== $template->source_id && isset( $master_of[ $template->source_id ] ) ) {
					$items[] = array(
						'key'     => 'resync',
						'label'   => __( 'Update from master', 'rooster-lms' ),
						'url'     => OrgHandlers::link_url( 'rooster_lms_template_resync', $org->id, 'programme', array( 'template' => $template->id ) ),
						'confirm' => __( 'Replace this template\'s rules with those of its master (within this organisation\'s catalogue and job roles)?', 'rooster-lms' ),
					);
				}
				$rows[] = StaticTable::row_of( $html . RowActions::html( $items ) . '</td></tr>' );
			}
			DataTable::display(
				new StaticTable(
					'admin.org-templates',
					EditLanguage::with_column(
						array(
							new Column( 'name', __( 'Name', 'rooster-lms' ), false, 'start', false ),
							new Column( 'source', __( 'Copied from', 'rooster-lms' ) ),
							new Column( 'updated', __( 'Last changed', 'rooster-lms' ) ),
							new Column( 'actions', __( 'Actions', 'rooster-lms' ), false, 'start', false, true, false, true ),
						)
					),
					$rows,
					array(
						'class'   => 'rooster-lms-templates',
						'caption' => __( 'Access templates of this organisation', 'rooster-lms' ),
						'mode'    => 'none',
						'cap'     => AdminModule::ORGS_CAP,
						'base'    => self::tab_url( $org, 'programme' ),
					)
				)
			);
		}

		Card::close();

		Card::open( OrgsPage::PAGE, 'add_template' );
		echo wp_kses( self::open( 'rooster_lms_template_instance_add', $org, 'programme', '', 'rooster-lms-org-add-template-form' ), Kses::admin() );
		$copy = '<option value="0">' . esc_html__( 'Nothing (start empty)', 'rooster-lms' ) . '</option>';
		foreach ( $masters as $master ) {
			if ( $master->is_active() ) {
				$copy .= '<option value="' . esc_attr( (string) $master->id ) . '">' . esc_html( $master_of[ $master->id ] ?? $master->name ) . '</option>';
			}
		}
		Card::rows(
			array(
				\RoosterLMS\UI\Admin\Field::row(
					__( 'Name', 'rooster-lms' ),
					'<input type="text" id="rooster-lms-instance-name" name="name" class="regular-text" maxlength="190" required />',
					'',
					array( 'for' => 'rooster-lms-instance-name' )
				),
				\RoosterLMS\UI\Admin\Field::row(
					__( 'Copy the rules of', 'rooster-lms' ),
					'<select id="rooster-lms-instance-master" name="master" aria-describedby="rooster-lms-instance-master-help">' . $copy . '</select>',
					__( 'Only the courses of this organisation\'s catalogue and its job roles are copied. The new template is not active until you choose it above.', 'rooster-lms' ),
					array( 'for' => 'rooster-lms-instance-master' )
				),
			)
		);
		echo '</form>';
		OrgsPage::footer_submit( __( 'Add access template', 'rooster-lms' ), 'rooster-lms-org-add-template-form' );
		Card::close();
	}

	private function settings( Org $org ): void {
		Card::open( OrgsPage::PAGE, 'settings' );
		echo wp_kses( self::open( 'rooster_lms_org_settings', $org, 'settings', '', 'rooster-lms-org-settings-form' ) . self::shared_open( $org, 'settings' ), Kses::admin() );
		/* translators: %s: the site's time zone. */
		$zones = '<option value="">' . esc_html( sprintf( __( 'The site\'s (%s)', 'rooster-lms' ), wp_timezone_string() ) ) . '</option>';
		foreach ( timezone_identifiers_list() as $zone ) {
			$zones .= '<option value="' . esc_attr( $zone ) . '"' . selected( $org->timezone, $zone, false ) . '>' . esc_html( str_replace( '_', ' ', $zone ) ) . '</option>';
		}
		$langs     = '<option value="">' . esc_html__( 'The site\'s language', 'rooster-lms' ) . '</option>';
		$languages = \RoosterLMS\I18n\Providers::current()->languages();
		if ( '' !== $org->lang && ! in_array( $org->lang, $languages, true ) ) {
			$languages[] = $org->lang;
		}
		foreach ( $languages as $lang ) {
			$langs .= '<option value="' . esc_attr( $lang ) . '"' . selected( $org->lang, $lang, false ) . '>' . esc_html( $lang ) . '</option>';
		}
		$listing = $org->settings->catalogue_listing;
		$site    = true === Settings::get( 'org_catalogue_listing' );
		$listed  = '<option value=""' . selected( null === $listing, true, false ) . '>' . esc_html( $site ? __( 'The site setting (members see the whole catalogue)', 'rooster-lms' ) : __( 'The site setting (members see their assigned courses)', 'rooster-lms' ) ) . '</option>'
			. '<option value="1"' . selected( true === $listing, true, false ) . '>' . esc_html__( 'Members see the whole catalogue', 'rooster-lms' ) . '</option>'
			. '<option value="0"' . selected( false === $listing, true, false ) . '>' . esc_html__( 'Members see only the courses assigned to them', 'rooster-lms' ) . '</option>';
		echo wp_kses(
			Card::rows_html(
				array(
					\RoosterLMS\UI\Admin\Field::row(
						__( 'Seat limit', 'rooster-lms' ),
						'<input type="number" min="0" step="1" id="rooster-lms-seat-limit" name="seat_limit" class="small-text" value="' . esc_attr( null === $org->seat_limit ? '' : (string) $org->seat_limit ) . '" aria-describedby="rooster-lms-seat-limit-help" />',
						__( 'The most learners the organisation may have. Leave empty for no limit.', 'rooster-lms' ),
						array( 'for' => 'rooster-lms-seat-limit' )
					),
					\RoosterLMS\UI\Admin\Field::row(
						__( 'Time zone', 'rooster-lms' ),
						'<select id="rooster-lms-org-timezone" name="timezone" aria-describedby="rooster-lms-org-timezone-help">' . $zones . '</select>',
						__( 'The calendar of "active until" dates and of the staff status.', 'rooster-lms' ),
						array( 'for' => 'rooster-lms-org-timezone' )
					),
					\RoosterLMS\UI\Admin\Field::row(
						__( 'E-mail language', 'rooster-lms' ),
						'<select id="rooster-lms-org-lang" name="lang" aria-describedby="rooster-lms-org-lang-help">' . $langs . '</select>',
						__( 'Used for members who have no language of their own.', 'rooster-lms' ),
						array( 'for' => 'rooster-lms-org-lang' )
					),
					\RoosterLMS\UI\Admin\Field::row( __( 'Catalogue listing', 'rooster-lms' ), '<select id="rooster-lms-org-listing" name="catalogue_listing">' . $listed . '</select>', '', array( 'for' => 'rooster-lms-org-listing' ) ),
					\RoosterLMS\UI\Admin\Field::row(
						__( 'Instructors', 'rooster-lms' ),
						'<input type="hidden" name="instructor_reports_shown" value="1" />' . Ui::check( '<input type="checkbox" id="rooster-lms-org-instructor-reports" name="instructor_reports" value="1"' . checked( self::instructor_reports( $org ), true, false ) . ' aria-describedby="rooster-lms-org-instructor-reports-help" />', esc_html__( 'Instructors see the dashboard and the progress report', 'rooster-lms' ) ),
						__( 'Read-only, in the organisation portal. Off: instructors grade quizzes only.', 'rooster-lms' ),
						array(
							'for'    => 'rooster-lms-org-instructor-reports',
							'layout' => 'check',
						)
					),
					self::notify_above_root_row( $org ),
					self::portal_tabs_row( $org ),
					self::lesson_buttons_row( $org ),
				)
			),
			Kses::admin()
		);
		echo wp_kses( self::shared_close() . '</form>', Kses::admin() );
		OrgsPage::footer_submit( __( 'Save settings', 'rooster-lms' ), 'rooster-lms-org-settings-form' );
		Card::close();
	}

	private function extension( Org $org, string $tab ): void {
		if ( ! self::is_extension( $org, $tab ) ) {
			return;
		}
		$own = self::renders_own_form( $org, $tab );
		$card = ! $own && null !== \RoosterLMS\Admin\Home\Registry::get( \RoosterLMS\Admin\Home\Registry::card_id( OrgsPage::PAGE, $tab ) );
		if ( ! $own ) {
			echo wp_kses( self::open( 'rooster_lms_org_tab_save', $org, $tab, 'rooster-lms-extension-tab' ), Kses::admin() );
		}
		if ( $card ) {
			Card::open( OrgsPage::PAGE, $tab, array( 'host' => true ) );
		}
		do_action( 'rooster_lms_org_admin_tab_' . $tab, $org );
		if ( $card ) {
			Card::footer();
			echo wp_kses(
				'<p class="submit">' . Ui::button(
					__( 'Save changes', 'rooster-lms' ),
					'primary',
					array(
						'type' => 'submit',
						'name' => 'submit',
						'id'   => 'submit',
					)
				) . '</p>',
				Kses::admin()
			);
			Card::close();
		} elseif ( ! $own ) {
			echo wp_kses(
				'<p class="submit">' . Ui::button(
					__( 'Save changes', 'rooster-lms' ),
					'primary',
					array(
						'type' => 'submit',
						'name' => 'submit',
						'id'   => 'submit',
					)
				) . '</p>',
				Kses::admin()
			);
		}
		if ( ! $own ) {
			echo '</form>';
		}
	}

	private static function notify_above_root_row( Org $org ): string {
		return \RoosterLMS\UI\Admin\Field::row(
			__( 'Notifications above the apparent root', 'rooster-lms' ),
			'<input type="hidden" name="notify_above_root_shown" value="1" />' . Ui::check( '<input type="checkbox" id="rooster-lms-org-notify-above-root" name="notify_above_root" value="1"' . checked( $org->settings->notify_above_root, true, false ) . ' aria-describedby="rooster-lms-org-notify-above-root-help" />', esc_html__( 'Also notify the managers above the apparent root', 'rooster-lms' ) ),
			__( 'Applies when the site\'s apparent root is a unit of this organisation. Off: staff notifications stop at that unit; the managers above it are not notified. Their access is the same either way.', 'rooster-lms' ),
			array(
				'for'    => 'rooster-lms-org-notify-above-root',
				'layout' => 'check',
			)
		);
	}

	private static function portal_tabs_row( Org $org ): string {
		$site_hidden = \RoosterLMS\Blocks\PortalTabs::site_hidden();
		$own         = $org->settings->portal_tabs ?? array();
		$tabs        = '';
		foreach ( \RoosterLMS\Blocks\PortalTabs::offered( $org->id ) as $slug => $label ) {
			$id = 'rooster-lms-org-portal-tab-' . $slug;
			if ( in_array( $slug, \RoosterLMS\Blocks\PortalTabs::LOCKED, true ) ) {
				$tabs .= '<div class="rooster-lms-portal-tabs__tab" data-tab="' . esc_attr( $slug ) . '"><span class="rooster-lms-portal-tabs__name">' . esc_html( $label ) . '</span> <span class="description">' . esc_html__( 'Always shown', 'rooster-lms' ) . '</span></div>';
				continue;
			}
			$choice = isset( $own[ $slug ] ) ? ( $own[ $slug ] ? '1' : '0' ) : '';
			$site   = in_array( $slug, $site_hidden, true )
				? __( 'The site setting (hidden)', 'rooster-lms' )
				: __( 'The site setting (shown)', 'rooster-lms' );
			$tabs  .= '<div class="rooster-lms-portal-tabs__tab" data-tab="' . esc_attr( $slug ) . '"><label class="rooster-lms-portal-tabs__name" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label> <select id="' . esc_attr( $id ) . '" name="portal_tabs[' . esc_attr( $slug ) . ']">'
				. '<option value=""' . selected( '' === $choice, true, false ) . '>' . esc_html( $site ) . '</option>'
				. '<option value="1"' . selected( '1' === $choice, true, false ) . '>' . esc_html( _x( 'Shown', 'portal tab', 'rooster-lms' ) ) . '</option>'
				. '<option value="0"' . selected( '0' === $choice, true, false ) . '>' . esc_html( _x( 'Hidden', 'portal tab', 'rooster-lms' ) ) . '</option></select></div>';
		}
		return \RoosterLMS\UI\Admin\Field::row(
			__( 'Portal tabs', 'rooster-lms' ),
			'<input type="hidden" name="portal_tabs_marker" value="1" /><div class="rooster-lms-portal-tabs">' . $tabs . '</div>',
			__( 'Which tabs this organisation\'s portal offers. "The site setting" follows Rooster LMS → Settings → Manager portal; a choice here applies to this organisation only. Rights do not change.', 'rooster-lms' ),
			array( 'id' => 'rooster-lms-org-portal-tabs-row' )
		);
	}

	private static function lesson_buttons_row( Org $org ): string {
		$site   = \RoosterLMS\Learn\LessonButtons::site();
		$own    = $org->settings->lesson_buttons ?? array();
		$labels = array(
			'complete'       => array( __( '"Mark as complete" button', 'rooster-lms' ), _x( 'Shown', 'lesson button', 'rooster-lms' ), _x( 'Hidden', 'lesson button', 'rooster-lms' ) ),
			'nav'            => array( __( 'Previous and Next buttons', 'rooster-lms' ), _x( 'Shown', 'lesson button', 'rooster-lms' ), _x( 'Hidden', 'lesson button', 'rooster-lms' ) ),
			'next_completes' => array( __( 'Next marks the lesson complete', 'rooster-lms' ), __( 'Yes', 'rooster-lms' ), __( 'No', 'rooster-lms' ) ),
		);
		$rows   = '';
		foreach ( $labels as $key => list( $label, $yes, $no ) ) {
			$id     = 'rooster-lms-org-lesson-' . str_replace( '_', '-', $key );
			$choice = isset( $own[ $key ] ) ? ( $own[ $key ] ? '1' : '0' ) : '';
			/* translators: %s: the site's value, e.g. "Shown" or "Yes". */
			$inherit = sprintf( __( 'The site setting (%s)', 'rooster-lms' ), $site[ $key ] ? $yes : $no );
			$rows   .= '<div class="rooster-lms-portal-tabs__tab" data-lesson-button="' . esc_attr( $key ) . '"><label class="rooster-lms-portal-tabs__name" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label> <select id="' . esc_attr( $id ) . '" name="lesson_buttons[' . esc_attr( $key ) . ']">'
				. '<option value=""' . selected( '' === $choice, true, false ) . '>' . esc_html( $inherit ) . '</option>'
				. '<option value="1"' . selected( '1' === $choice, true, false ) . '>' . esc_html( $yes ) . '</option>'
				. '<option value="0"' . selected( '0' === $choice, true, false ) . '>' . esc_html( $no ) . '</option></select></div>';
		}
		return \RoosterLMS\UI\Admin\Field::row(
			__( 'Lesson buttons', 'rooster-lms' ),
			'<input type="hidden" name="lesson_buttons_marker" value="1" /><div class="rooster-lms-portal-tabs">' . $rows . '</div>',
			__( 'What this organisation\'s learners see under a lesson. "The site setting" follows Rooster LMS → Settings → Content and media → Lesson buttons. A learner taking a course through this organisation gets its choices.', 'rooster-lms' ),
			array( 'id' => 'rooster-lms-org-lesson-buttons-row' )
		);
	}

	public static function instructor_reports( Org $org ): bool {
		return (bool) ( $org->settings->to_array()['instructor_reports'] ?? false );
	}

	private static function tab_url( Org $org, string $tab ): string {
		return EditLanguage::link(
			AdminModule::page_url(
				AdminModule::ORGS_SLUG,
				array(
					'action' => 'edit',
					'org'    => $org->id,
					'tab'    => $tab,
				)
			)
		);
	}

	private static function shared_open( Org $org, string $tab ): string {
		unset( $org, $tab );
		return '';
	}

	private static function shared_close(): string {
		return '';
	}

	private static function open( string $action, Org $org, string $tab, string $css = '', string $id = '' ): string {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . ( '' !== $css ? ' class="' . esc_attr( $css ) . '"' : '' ) . '>'
			. OrgHandlers::hidden_fields( $action, $org->id, $tab );
	}

	private static function logo_image( int $id ): string {
		if ( $id <= 0 || ! wp_attachment_is_image( $id ) ) {
			return '';
		}
		$file = get_attached_file( $id );
		if ( is_string( $file ) && '' !== $file && ! file_exists( $file ) ) {
			return '';
		}
		return (string) wp_get_attachment_image( $id, 'thumbnail', false, array( 'alt' => '' ) );
	}

	private static function text_row( string $name, string $label, string $value, int $max, string $help, string $css = '', string $pattern = '' ): string {
		$id = 'rooster-lms-' . str_replace( '_', '-', $name );
		return \RoosterLMS\UI\Admin\Field::row(
			$label,
			'<input type="text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" class="regular-text' . ( '' !== $css ? ' ' . esc_attr( $css ) : '' ) . '" maxlength="' . (int) $max . '" value="' . esc_attr( $value ) . '"' . ( '' !== $pattern ? ' pattern="' . esc_attr( $pattern ) . '"' : '' ) . ' aria-describedby="' . esc_attr( $id . '-help' ) . '" />',
			$help,
			array( 'for' => $id )
		);
	}
}
