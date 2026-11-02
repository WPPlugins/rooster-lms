<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\Levels;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\OrgKind;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\Admin\Tables\OrgMembersTable;
use RoosterLMS\Admin\Tables\OrgsTable;
use RoosterLMS\Admin\Tables\StaticTable;
use RoosterLMS\Admin\Home\Registry;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Admin\Records;
use RoosterLMS\UI\Admin\Tabs;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class OrgsPage {

	public static function status_label( OrgStatus $status ): string {
		return match ( $status ) {
			OrgStatus::ACTIVE => __( 'Active', 'rooster-lms' ),
			OrgStatus::SUSPENDED => __( 'Suspended', 'rooster-lms' ),
			OrgStatus::ARCHIVED => __( 'Archived', 'rooster-lms' ),
			OrgStatus::PENDING => __( 'Pending (sign-up under review)', 'rooster-lms' ),
			OrgStatus::DELETED => __( 'Deleted', 'rooster-lms' ),
		};
	}

	public static function delete_url( array $org_ids ): string {
		$ids = array_values( array_filter( array_map( 'intval', $org_ids ), static fn( int $id ): bool => $id > 0 ) );
		return AdminModule::page_url(
			AdminModule::ORGS_SLUG,
			1 === count( $ids )
				? array(
					'action' => 'delete',
					'org'    => $ids[0],
				)
				: array(
					'action' => 'delete',
					'orgs'   => implode( ',', $ids ),
				)
		);
	}

	public static function list_url( string $view = '' ): string {
		return AdminModule::page_url( AdminModule::ORGS_SLUG, '' === $view ? array() : array( self::VIEW_ARG => $view ) );
	}

	public const VIEW_ARG = 'status';

	public const PAGE = 'orgs';

	public const RECORD = 'org';

	public const DRILL_DOWNS = array(
		'offerings'   => array( 'offering' ),
		'assessments' => array( 'item', 'cohort' ),
		'structure'   => array( 'unit', 'apply_template' ),
	);

	public static function load( \WP_Screen $screen ): void {
		if ( ! AdminModule::is_page( (string) $screen->id, AdminModule::ORGS_SLUG ) || ! current_user_can( AdminModule::ORGS_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			return;
		}
		Records::open_last( self::RECORD, array( self::class, 'last_url' ) );
		$org = Request::org();
		if ( 'edit' === Request::action() && $org > 0 && null !== Services::org_repo()->get( $org ) ) {
			Records::seen( self::RECORD, $org );
		}
	}

	public static function last_url( int $org_id ): string {
		if ( $org_id <= 0 || ! current_user_can( AdminModule::ORGS_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			return '';
		}
		$org = Services::org_repo()->get( $org_id );
		if ( null === $org || OrgStatus::DELETED === $org->status ) {
			return '';
		}
		$args = array(
			'action' => 'edit',
			'org'    => $org->id,
		);
		$tab  = Request::key( 'tab' );
		if ( '' !== $tab ) {
			$args['tab'] = $tab;
		}
		return EditLanguage::link( AdminModule::page_url( AdminModule::ORGS_SLUG, $args ) );
	}

	public static function is_drill_down( string $tab ): bool {
		foreach ( self::DRILL_DOWNS[ $tab ] ?? array() as $arg ) {
			if ( 'apply_template' === $arg ? '' !== Request::key( $arg ) : Request::int( $arg ) > 0 ) {
				return true;
			}
		}
		return false;
	}

	public function render(): void {
		if ( ! current_user_can( AdminModule::ORGS_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			wp_die( esc_html__( 'Sorry, you are not allowed to manage organisations.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$action = Request::action();
		if ( 'delete' === Request::key( 'action' ) ) {
			( new OrgDeletePage() )->render( array_merge( array( Request::org() ), Request::ints( 'orgs' ) ) );
		} elseif ( 'wizard' === $action || ( 'list' === $action && Request::int( 'run' ) > 0 ) ) {
			( new OrgWizardPage() )->render();
		} elseif ( 'new' === $action ) {
			$this->render_new();
		} elseif ( 'edit' === $action ) {
			$this->render_edit( Request::org() );
		} else {
			$this->render_list();
		}
	}

	private function render_list(): void {
		$view = Request::key( self::VIEW_ARG );
		Page::open(
			self::PAGE,
			array(
				'aside'   => NameFields::language_bar( self::list_url( $view ), 'list' ),
				'actions' => Ui::button(
					__( 'Create organisations…', 'rooster-lms' ),
					'secondary',
					array(
						'href' => OrgWizardLinks::url(),
						'size' => 'sm',
					)
				) . ' ' . Ui::button(
					__( 'Add new organisation', 'rooster-lms' ),
					'primary',
					array(
						'href' => AdminModule::page_url( AdminModule::ORGS_SLUG, array( 'action' => 'new' ) ),
						'size' => 'sm',
					)
				),
			)
		);
		$counts = StateViews::counts( Db::table( 'orgs' ), 'status', 'status <> %d', array( OrgStatus::DELETED->value ) );
		$count  = static fn( OrgStatus $s ): int => (int) ( $counts[ $s->value ] ?? 0 );
		if ( 0 === array_sum( array_map( 'intval', $counts ) ) ) {
			echo wp_kses( OrgWizardLinks::no_orgs_html(), Kses::admin() );
		}
		$views  = array(
			'all' => array(
				'label' => __( 'All', 'rooster-lms' ),
				'count' => $count( OrgStatus::ACTIVE ) + $count( OrgStatus::SUSPENDED ) + $count( OrgStatus::ARCHIVED ),
			),
		);
		foreach ( array( OrgStatus::ACTIVE, OrgStatus::SUSPENDED, OrgStatus::PENDING, OrgStatus::ARCHIVED ) as $status ) {
			$views[ $status->slug() ] = array(
				'label' => OrgStatus::PENDING === $status ? __( 'Pending', 'rooster-lms' ) : self::status_label( $status ),
				'count' => $count( $status ),
			);
		}
		Card::open( self::PAGE, 'list', array( 'flush' => true ) );
		$table = ( new OrgsTable() )->with_context( OrgStatus::ARCHIVED->slug() === $view ? array( 'archived' => 1 ) : array() );
		DataTable::display( $table->with_views( StateViews::table( EditLanguage::keep( self::list_url() ), self::VIEW_ARG, $views, $view, __( 'Organisations by status', 'rooster-lms' ) ) ) );
		Card::close();
		Page::close();
	}

	private function render_new(): void {
		Page::open(
			self::PAGE,
			array(
				'entry' => 'new_org',
				'pin'   => false,
			)
		);
		Card::open( self::PAGE, 'details', array( 'pin' => false ) );
		$this->details_form( null );
		Card::close();
		Page::close();
	}

	private function render_edit( int $org_id ): void {
		$org = $org_id > 0 ? Services::org_repo()->get( $org_id ) : null;
		if ( null === $org ) {
			$this->render_not_found();
			return;
		}
		$tabs = OrgTabs::tabs( $org );
		$aliases = array( 'locations' => 'structure' );
		$tab     = Tabs::current(
			$tabs,
			array(
				'aliases' => $aliases,
				'default' => (string) array_key_first( $tabs ),
			)
		);
		$here = AdminModule::page_url(
			AdminModule::ORGS_SLUG,
			array(
				'action' => 'edit',
				'org'    => $org->id,
				'tab'    => $tab,
			)
		);
		$kind = OrgKind::label( $org, NameFields::language() );
		Page::open(
			self::PAGE,
			array(
				'record' => NameFields::value( TextObject::ORG, $org->id, $org->name ),
				'meta'   => self::status_badge( $org->status ) . ( '' !== $kind ? ' ' . Ui::badge( $kind, 'info sm' ) : '' ),
				'entry'  => Registry::tab_id( self::PAGE, $tab ),
				'aside'  => NameFields::language_bar( $here ),
				'board'  => ! OrgTabs::is_builder( $org, $tab ),
			)
		);
		$drill = self::is_drill_down( $tab );
		Tabs::strip(
			self::PAGE,
			$tabs,
			$tab,
			array(
				'base_args' => array(
					'action' => 'edit',
					'org'    => $org->id,
				),
				'url'       => static fn( string $key ): string => self::tab_url( $org->id, $key ),
				'aliases'   => $aliases,
				'label'     => __( 'Organisation sections', 'rooster-lms' ),
				'pin'       => ! $drill,
			)
		);
		try {
			if ( 'members' === $tab ) {
				$this->members_tab( $org );
			} elseif ( 'catalogue' === $tab ) {
				$this->catalogue_tab( $org );
			} elseif ( 'details' === $tab ) {
				Card::open( self::PAGE, 'details' );
				$this->details_form( $org );
				Card::close();
			} else {
				( new OrgTabs() )->render( $org, $tab );
			}
		} catch ( DomainError $e ) {
			echo wp_kses( Notices::html( $e->error->value ), Kses::admin() );
		}
		Page::close();
	}

	public static function footer_submit( string $label, string $form_id, string $variant = 'primary', array $attrs = array() ): void {
		Card::footer();
		echo wp_kses(
			Ui::button(
				$label,
				$variant,
				array(
					'type' => 'submit',
					'form' => $form_id,
				) + $attrs
			),
			Kses::admin()
		);
	}

	public static function footer_form( string $html, string $form_id ): bool {
		if ( 1 !== preg_match( '#^(.*)(<button\b[^>]*\btype="submit"[^>]*>(?:(?!<button\b).)*?</button>)\s*(?:</p>\s*)?</form>\s*$#s', $html, $m ) ) {
			echo wp_kses( $html, Kses::admin() );
			return false;
		}
		$body = (string) preg_replace( '#<p class="submit">\s*$#', '', $m[1] );
		$at   = strrpos( $body, '<form ' );
		if ( false === $at ) {
			echo wp_kses( $html, Kses::admin() );
			return false;
		}
		$tag = substr( $body, $at, (int) strpos( $body, '>', $at ) - $at + 1 );
		if ( 1 === preg_match( '#\bid="([^"]+)"#', $tag, $id ) ) {
			$form_id = $id[1];
		} else {
			$body = substr_replace( $body, '<form id="' . esc_attr( $form_id ) . '" ', $at, strlen( '<form ' ) );
		}
		echo wp_kses( $body . '</form>', Kses::admin() );
		Card::footer();
		echo wp_kses( (string) preg_replace( '#^<button\b#', '<button form="' . esc_attr( $form_id ) . '"', $m[2] ), Kses::admin() );
		return true;
	}

	private function render_not_found(): void {
		Page::open( self::PAGE, array( 'pin' => false ) );
		Card::open( self::PAGE, 'not_found', array( 'pin' => false ) );
		Card::empty_state(
			__( 'Organisation not found.', 'rooster-lms' ),
			'',
			Ui::button(
				__( 'Back to organisations', 'rooster-lms' ),
				'secondary',
				array(
					'href' => self::list_url(),
					'size' => 'sm',
				)
			)
		);
		Card::close();
		Page::close();
	}

	public static function tab_url( int $org_id, string $tab ): string {
		return EditLanguage::link(
			AdminModule::page_url(
				AdminModule::ORGS_SLUG,
				array(
					'action' => 'edit',
					'org'    => $org_id,
					'tab'    => $tab,
				)
			)
		);
	}

	public static function status_badge( OrgStatus $status ): string {
		$tone = match ( $status ) {
			OrgStatus::ACTIVE => 'success',
			OrgStatus::SUSPENDED, OrgStatus::PENDING => 'warning',
			OrgStatus::DELETED => 'destructive',
			default => 'secondary',
		};
		return Ui::badge( self::status_label( $status ), $tone . ' sm' );
	}

	private function details_form( ?Org $org ): void {
		$org_id = null === $org ? 0 : $org->id;
		$status = null === $org ? OrgStatus::ACTIVE : $org->status;
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rooster-lms-org-details" id="rooster-lms-org-details-form">';
		echo wp_kses( OrgHandlers::hidden_fields( 'rooster_lms_org_save', $org_id, 'details' ), Kses::admin() );
		$shared = false;
		echo '<table class="form-table" role="presentation"><tbody>';
		printf(
			'<tr><th scope="row"><label for="rooster-lms-org-name">%1$s</label></th><td><input type="text" id="rooster-lms-org-name" name="name" class="regular-text" maxlength="190"%3$s value="%2$s" /></td></tr>',
			esc_html__( 'Name', 'rooster-lms' ),
			esc_attr( null === $org ? '' : NameFields::value( TextObject::ORG, $org->id, $org->name ) ),
			null === $org || NameFields::edits_stored() ? ' required' : ''
		);
		echo wp_kses( self::kind_row( $org ), Kses::admin() );
		printf(
			'<tr><th scope="row"><label for="rooster-lms-org-slug">%1$s</label></th><td><input type="text" id="rooster-lms-org-slug" name="slug" class="regular-text" maxlength="100" value="%2$s" aria-describedby="rooster-lms-org-slug-help"%4$s /> %5$s<p class="description" id="rooster-lms-org-slug-help">%3$s</p></td></tr>',
			esc_html__( 'Slug', 'rooster-lms' ),
			esc_attr( null === $org ? '' : $org->slug ),
			esc_html__( 'Lowercase letters, numbers and hyphens. Leave empty to build it from the name.', 'rooster-lms' ),
			$shared ? ' disabled' : '',
			$shared ? wp_kses( NameFields::shared_note(), Kses::admin() ) : ''
		);
		printf(
			'<tr><th scope="row"><label for="rooster-lms-org-external-id">%1$s</label></th><td><input type="text" id="rooster-lms-org-external-id" name="external_id" class="regular-text code" maxlength="64" pattern="[A-Za-z0-9._:\-]{1,64}" spellcheck="false" autocomplete="off" value="%2$s" aria-describedby="rooster-lms-org-external-id-help"%4$s /> %5$s<p class="description" id="rooster-lms-org-external-id-help">%3$s</p></td></tr>',
			esc_html__( 'Business ID', 'rooster-lms' ),
			esc_attr( null === $org ? '' : $org->external_id ),
			esc_html__( 'The ID other systems (billing, AI agents) use for this organisation. Up to 64 letters, numbers and . _ : - characters; unique. Leave empty for none.', 'rooster-lms' ),
			$shared ? ' disabled' : '',
			$shared ? wp_kses( NameFields::shared_note(), Kses::admin() ) : ''
		);
		$partly = null !== $org && OrgStatus::ARCHIVED === $org->status ? \RoosterLMS\Orgs\OrgDeletion::partly_deleted( $org->id ) : null;
		echo '<tr><th scope="row"><label for="rooster-lms-org-status">' . esc_html__( 'Status', 'rooster-lms' ) . '</label></th><td>';
		echo '<select id="rooster-lms-org-status" name="status" aria-describedby="rooster-lms-org-status-help"' . ( $shared ? ' disabled' : '' );
		if ( null !== $partly ) {
			\RoosterLMS\UI\Assets::enqueue_row_actions();
			echo ' data-rooster-lms-confirm-change="' . esc_attr( \RoosterLMS\Orgs\OrgDeletion::restore_question( NameFields::value( TextObject::ORG, $org->id, $org->name ), $partly ) ) . '" data-rooster-lms-confirm-flag="rooster-lms-org-partial-restore"';
		}
		echo '>';
		foreach ( OrgStatus::cases() as $case ) {
			if ( OrgStatus::DELETED === $case || ( OrgStatus::PENDING === $case && OrgStatus::PENDING !== $status ) ) {
				continue;
			}
			printf( '<option value="%1$d"%2$s>%3$s</option>', (int) $case->value, selected( $case === $status, true, false ), esc_html( self::status_label( $case ) ) );
		}
		echo '</select> ' . ( $shared ? wp_kses( NameFields::shared_note(), Kses::admin() ) : '' );
		echo '<p class="description" id="rooster-lms-org-status-help">' . esc_html__( 'Suspended and archived organisations keep their learners\' access and progress, but no members, courses or assignments can be added, and their managers lose access to its reports.', 'rooster-lms' ) . '</p>';
		if ( null !== $partly ) {
			$list = \RoosterLMS\Orgs\OrgDeletion::removed_text( $partly );
			$text = '' === $list
				? __( 'An earlier attempt to delete it failed; it may already have ended memberships or removed some of the organisation\'s data.', 'rooster-lms' )
				/* translators: %s: what was removed, e.g. "12 memberships ended and 2 cohorts". */
				: sprintf( __( 'An earlier attempt to delete it had already removed at least %s before it failed.', 'rooster-lms' ), $list );
			echo '<input type="hidden" id="rooster-lms-org-partial-restore" name="confirm_partial_restore" value="0" />';
			echo '<div class="notice notice-warning inline rooster-lms-org-partly-deleted"><p>' . esc_html( $text . ' ' . __( 'Changing its status brings the organisation back without them; you are asked to confirm.', 'rooster-lms' ) ) . '</p></div>';
		}
		echo '</td></tr>';
		if ( null === $org ) {
			echo '<tr><th scope="row"><label for="rooster-lms-org-structure-template">' . esc_html__( 'Structure template', 'rooster-lms' ) . '</label></th><td>';
			echo '<select id="rooster-lms-org-structure-template" name="structure_template" aria-describedby="rooster-lms-org-structure-template-help">';
			foreach ( Levels::templates() as $key => $template ) {
				printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $key ), selected( \RoosterLMS\Orgs\Templates::default_key(), $key, false ), esc_html( \RoosterLMS\Orgs\TemplateMapping::option_label( (string) $key, $template, \RoosterLMS\I18n\Names::display_language() ) ) );
			}
			echo '</select><p class="description" id="rooster-lms-org-structure-template-help">' . esc_html__( 'The levels of its structure. They can be changed later on the Structure tab.', 'rooster-lms' ) . '</p></td></tr>';
		}
		echo '</tbody></table>';
		echo '</form>';
		self::footer_submit( null === $org ? __( 'Create organisation', 'rooster-lms' ) : __( 'Save organisation', 'rooster-lms' ), 'rooster-lms-org-details-form' );
	}

	private static function kind_row( ?Org $org ): string {
		$value   = null === $org ? '' : NameFields::value( TextObject::ORG, $org->id, $org->settings->kind, OrgKind::FIELD );
		$options = '';
		foreach ( OrgKind::suggestions() as $label ) {
			$options .= '<option value="' . esc_attr( $label ) . '"></option>';
		}
		return '<tr><th scope="row"><label for="rooster-lms-org-kind">' . esc_html__( 'Type', 'rooster-lms' ) . '</label></th><td>'
			. '<input type="text" id="rooster-lms-org-kind" name="kind" class="regular-text" maxlength="' . esc_attr( (string) OrgKind::MAX ) . '" list="rooster-lms-org-kinds" autocomplete="off" value="' . esc_attr( $value ) . '" aria-describedby="rooster-lms-org-kind-help" />'
			. '<datalist id="rooster-lms-org-kinds">' . $options . '</datalist>'
			. '<p class="description" id="rooster-lms-org-kind-help">' . esc_html__( 'What kind of organisation this is, in your own words, for example NGO, Patient association or Academy. Shown in the list of organisations and in its portal; leave it empty for none.', 'rooster-lms' ) . '</p></td></tr>';
	}

	private function members_tab( Org $org ): void {
		Card::open( self::PAGE, 'add_member' );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rooster-lms-add-member" id="rooster-lms-add-member-form">';
		echo wp_kses( OrgHandlers::hidden_fields( 'rooster_lms_member_add', $org->id, 'members' ), Kses::admin() );
		$roles = '';
		foreach ( MemberRole::cases() as $role ) {
			$roles .= Ui::check(
				'<input type="checkbox" name="roles[]" value="' . esc_attr( $role->slug() ) . '"' . checked( MemberRole::LEARNER === $role, true, false ) . ' />',
				esc_html( \RoosterLMS\Orgs\ManagerTitles::role_label( $role, $org ) ),
				array( 'class' => 'rooster-lms-role' )
			);
		}
		Card::rows(
			array(
				Field::row(
					__( 'User ID or e-mail address', 'rooster-lms' ),
					'<input type="text" id="rooster-lms-member-identifier" name="identifier" class="regular-text" maxlength="100" required autocomplete="off" aria-describedby="rooster-lms-member-identifier-help" />',
					__( 'A person can belong to one organisation at a time. Accounts with site-level rights can be added by site administrators only.', 'rooster-lms' ),
					array( 'for' => 'rooster-lms-member-identifier' )
				),
				Field::row(
					__( 'Roles', 'rooster-lms' ),
					$roles,
					'',
					array(
						'id'     => 'rooster-lms-member-roles-row',
						'layout' => 'grid',
					)
				),
			)
		);
		echo '</form>';
		self::footer_submit( __( 'Add member', 'rooster-lms' ), 'rooster-lms-add-member-form' );
		Card::close();

		Card::open( self::PAGE, 'members' );
		$table = new OrgMembersTable( $org->id );
		DataTable::display( $table );
		Card::close();
		$assign = $table->assign_form();
		if ( '' !== $assign ) {
			Card::open( self::PAGE, 'assign' );
			echo wp_kses( $assign, Kses::admin() );
			Card::close();
		}
		$units = $table->placement_form();
		if ( '' !== $units ) {
			Card::open( self::PAGE, 'member_units' );
			echo wp_kses( $units, Kses::admin() );
			Card::close();
		}
	}

	private function catalogue_tab( Org $org ): void {
		$scope     = OrgScope::for_user( get_current_user_id() );
		$catalogue = Services::catalogue_repo()->course_ids( $scope, $org->id );
		$active    = Services::course_repo()->active_ids();
		$in        = array_flip( $catalogue );
		$addable   = array_values( array_filter( $active, static fn( int $id ): bool => ! isset( $in[ $id ] ) ) );
		$titles    = Services::posts()->titles( ObjectType::COURSE, array_merge( $catalogue, $addable ), Switcher::current() );

		Card::open( self::PAGE, 'catalogue' );
		if ( array() === $catalogue ) {
			if ( array() === $addable ) {
				$hint = __( 'Publish a course first, then add it here.', 'rooster-lms' );
			} elseif ( array() !== Services::category_repo()->tree( CategoryTaxonomy::COURSE ) ) {
				$hint = __( 'Add courses below, one by one or a whole category at once.', 'rooster-lms' );
			} else {
				$hint = __( 'Add courses below.', 'rooster-lms' );
			}
			Card::empty_state( __( 'The catalogue is empty.', 'rooster-lms' ), $hint );
		} else {
			$rows = array();
			foreach ( $catalogue as $course_id ) {
				$entry = $titles[ $course_id ] ?? array(
					'title'   => '',
					'post_id' => 0,
				);
				$title = esc_html( $entry['title'] );
				if ( $entry['post_id'] > 0 && current_user_can( 'edit_post', $entry['post_id'] ) ) {
					$title = '<a href="' . esc_url( (string) get_edit_post_link( $entry['post_id'] ) ) . '">' . $title . '</a>';
				}
				$html   = '<tr data-course="' . esc_attr( (string) $course_id ) . '"><td>' . $title . '</td><td>';
				$html  .= RowActions::html(
					array(
						array(
							'key'         => 'remove',
							'label'       => __( 'Remove', 'rooster-lms' ),
							'url'         => OrgHandlers::link_url( 'rooster_lms_catalogue_remove', $org->id, 'catalogue', array( 'courses' => array( $course_id ) ) ),
							'confirm'     => __( 'Remove this course from the catalogue? Assignments already made stay.', 'rooster-lms' ),
							'destructive' => true,
						),
					)
				);
				$html  .= '</td></tr>';
				$rows[] = StaticTable::row_of( $html, array( 'title' => $entry['title'] ) );
			}
			DataTable::display(
				new StaticTable(
					'admin.org-catalogue',
					array(
						new Column( 'title', __( 'Course', 'rooster-lms' ), true, 'start', false ),
						new Column( 'actions', __( 'Actions', 'rooster-lms' ), false, 'start', false, true, false, true ),
					),
					$rows,
					array(
						'class'   => 'rooster-lms-catalogue',
						'caption' => __( 'Courses in the catalogue', 'rooster-lms' ),
						'cap'     => AdminModule::ORGS_CAP,
						'base'    => AdminModule::page_url(
							AdminModule::ORGS_SLUG,
							array(
								'action' => 'edit',
								'org'    => $org->id,
								'tab'    => 'catalogue',
							)
						),
					)
				)
			);
		}
		Card::close();

		$this->category_form( $org );

		Card::open( self::PAGE, 'add_courses' );
		if ( array() === $addable ) {
			Card::empty_state( __( 'Every published course is already in the catalogue.', 'rooster-lms' ) );
			Card::close();
			return;
		}
		$sorted = array();
		foreach ( $addable as $course_id ) {
			$sorted[ $course_id ] = $titles[ $course_id ]['title'] ?? '';
		}
		$sorted  = Fold::sort_titles( $sorted );
		$options = '';
		foreach ( $sorted as $course_id => $title ) {
			$options .= '<option value="' . esc_attr( (string) $course_id ) . '">' . esc_html( $title ) . '</option>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rooster-lms-catalogue-add" id="rooster-lms-catalogue-add-form">';
		echo wp_kses( OrgHandlers::hidden_fields( 'rooster_lms_catalogue_add', $org->id, 'catalogue' ), Kses::admin() );
		Card::rows(
			array(
				Field::row(
					__( 'Published courses', 'rooster-lms' ),
					'<select id="rooster-lms-catalogue-courses" name="courses[]" multiple size="' . esc_attr( (string) min( 12, max( 4, count( $sorted ) ) ) ) . '" class="rooster-lms-multiselect">' . $options . '</select>',
					'',
					array(
						'for'    => 'rooster-lms-catalogue-courses',
						'layout' => 'wide',
					)
				),
			)
		);
		echo '</form>';
		self::footer_submit( __( 'Add to catalogue', 'rooster-lms' ), 'rooster-lms-catalogue-add-form' );
		Card::close();
	}

	private function category_form( Org $org ): void {
		$tree = Services::category_repo()->tree( CategoryTaxonomy::COURSE );
		if ( array() === $tree ) {
			return;
		}
		$nodes   = Services::category_resolver()->nodes( array_map( static fn( $c ): int => $c->id, $tree ), Switcher::current() );
		$options = '<option value="">' . esc_html__( 'Choose a category', 'rooster-lms' ) . '</option>';
		foreach ( $tree as $category ) {
			$node = $nodes[ $category->id ] ?? null;
			if ( null === $node ) {
				continue;
			}
			$options .= sprintf(
				'<option value="%1$d">%2$s%3$s</option>',
				(int) $category->id,
				esc_html( str_repeat( '— ', max( 0, $category->depth ) ) ),
				esc_html( $node->name )
			);
		}
		Card::open( self::PAGE, 'add_category' );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rooster-lms-catalogue-category" id="rooster-lms-catalogue-category-form">';
		echo wp_kses( OrgHandlers::hidden_fields( 'rooster_lms_catalogue_category', $org->id, 'catalogue' ), Kses::admin() );
		Card::rows(
			array(
				Field::row(
					__( 'Course category', 'rooster-lms' ),
					'<select id="rooster-lms-catalogue-category" name="category" required aria-describedby="rooster-lms-catalogue-category-help">' . $options . '</select>',
					__( 'Adds the published courses filed in the category now; courses filed later are not added automatically.', 'rooster-lms' ),
					array( 'for' => 'rooster-lms-catalogue-category' )
				),
				Field::row(
					__( 'Subcategories', 'rooster-lms' ),
					Ui::check( '<input type="checkbox" name="subtree" value="1" checked />', esc_html__( 'Include the courses of its subcategories', 'rooster-lms' ) ),
					'',
					array(
						'id'     => 'rooster-lms-catalogue-subtree-row',
						'layout' => 'check',
					)
				),
			)
		);
		echo '</form>';
		self::footer_submit( __( 'Add the category\'s courses', 'rooster-lms' ), 'rooster-lms-catalogue-category-form' );
		Card::close();
	}
}
