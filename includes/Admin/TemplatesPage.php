<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Admin\Tables\StaticTable;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\ChangeResult;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\AccessRule;
use RoosterLMS\Orgs\AccessTemplate;
use RoosterLMS\Orgs\JobRole;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\RuleDiff;
use RoosterLMS\UI\AccessMatrix;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\TableViews;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class TemplatesPage {

	private const COURSE_LIMIT = 5000;

	private const PACKED_MAX = 2000000;

	public const ACTIONS = array(
		'rooster_lms_template_master_add' => 'add_master',
		'rooster_lms_template_rename'     => 'rename',
		'rooster_lms_template_archive'    => 'archive',
		'rooster_lms_template_restore'    => 'restore',
		'rooster_lms_template_delete'     => 'delete',
		'rooster_lms_template_rules'      => 'save_rules',
		self::BULK                        => 'bulk',
	);

	public const BULK = 'rooster_lms_templates_bulk';

	public const MASTERS_VIEW = 'masters_status';

	public const INSTANCES_VIEW = 'instances_status';

	public const ADD_FORM_ID = 'rooster-lms-add-template';

	public const PAGE = 'access_templates';

	public function render(): void {
		AdminPost::require_cap( AdminModule::ORGS_CAP );
		$id       = Request::int( 'template' );
		$template = $id > 0 ? Services::access_rule_repo()->template( $id ) : null;
		if ( null !== $template ) {
			$this->render_grid( $template );
		} else {
			$this->render_list();
		}
	}

	public static function names( array $templates ): array {
		$names = array();
		foreach ( $templates as $template ) {
			$names[ $template->id ] = $template->name;
		}
		return Services::strings()->translate_many( TextObject::TEMPLATE, $names, NameFields::language() );
	}

	private function render_list(): void {
		$new  = 'new' === Request::action();
		$list = AdminModule::page_url( AdminModule::TEMPLATES_SLUG );
		$here = $list;
		foreach ( array( self::MASTERS_VIEW, self::INSTANCES_VIEW ) as $arg ) {
			if ( 'archived' === Request::key( $arg ) ) {
				$here = add_query_arg( $arg, 'archived', $here );
			}
		}
		Page::open(
			self::PAGE,
			array(
				'aside'   => NameFields::language_bar( $here, 'list' ),
				'actions' => current_user_can( AdminModule::ORGS_CAP ) // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- AdminModule::ORGS_CAP.
					? Ui::button(
						__( 'Add new access template', 'rooster-lms' ),
						'primary',
						array(
							'href' => self::new_url(),
							'size' => 'sm',
						)
					) : '',
			)
		);
		if ( $new ) {
			self::render_add( true );
		}

		$all     = Services::access_rule_repo()->templates( 0 );
		$view    = 'archived' === Request::key( self::MASTERS_VIEW ) ? 'archived' : 'active';
		$masters = self::of_view( $all, $view );
		if ( array() === $all ) {
			Card::open( self::PAGE, 'masters' );
			Card::empty_state( __( 'No master templates yet.', 'rooster-lms' ), __( 'Add one, then tick the courses and lessons each job role gets.', 'rooster-lms' ) );
			Card::close();
		} else {
			$views  = self::views( $all, self::MASTERS_VIEW, $view );
			$rows   = array();
			$forms  = '';
			$labels = self::names( $masters );
			$state  = array() === $masters ? array() : EditLanguage::state( TextObject::TEMPLATE, array_combine( array_map( static fn( AccessTemplate $t ): int => $t->id, $masters ), array_map( static fn( AccessTemplate $t ): string => $t->name, $masters ) ) );
			foreach ( $masters as $master ) {
				$grid  = AdminModule::page_url( AdminModule::TEMPLATES_SLUG, array( 'template' => $master->id ) );
				$label = $labels[ $master->id ] ?? $master->name;
				$form  = 'rooster-lms-tpl-rename-form-' . $master->id;
				$html  = '<tr data-template="' . esc_attr( (string) $master->id ) . '">' . DataTable::check_cell( $master->id, JobRolesPage::select_label( $label ) )
					. '<td><a href="' . esc_url( EditLanguage::link( $grid ) ) . '">' . esc_html( $label ) . '</a>' . RowActions::html( self::row_actions( $master, $label ) ) . '</td>' . EditLanguage::cell( $state, $master->id, $grid );
				$html .= '<td>' . esc_html( Format::date( $master->updated_at ) ) . '</td><td>';
				$input = sprintf(
					'<input type="text" id="rooster-lms-tpl-name-%1$d" name="name" maxlength="190" form="%4$s" class="%5$s"%3$s value="%2$s" />',
					(int) $master->id,
					esc_attr( NameFields::value( TextObject::TEMPLATE, $master->id, $master->name ) ),
					NameFields::edits_stored() ? ' required' : '',
					esc_attr( $form ),
					esc_attr( Ui::input_class( 'regular-text', array( 'medium' => true ) ) )
				);
				if ( Ui::kit_markup() && class_exists( '\\Rooster\\Admin\\Ui' ) ) {
					$dialog = $form . '-dialog';
					$forms .= \Rooster\Admin\Ui::dialog(
						$dialog,
						/* translators: %s: the master template's name. */
						sprintf( __( 'Rename %s', 'rooster-lms' ), $label ),
						AdminPost::fields( 'rooster_lms_template_rename', $master->id ) . NameFields::hidden()
							. Card::rows_html( array( Field::row( __( 'Name', 'rooster-lms' ), str_replace( ' form="' . esc_attr( $form ) . '"', '', $input ), '', array( 'for' => 'rooster-lms-tpl-name-' . $master->id ) ) ) ),
						array(
							'confirm' => __( 'Rename', 'rooster-lms' ),
							'form'    => array(
								'action' => admin_url( 'admin-post.php' ),
								'method' => 'post',
							),
						)
					);
					$html .= \Rooster\Admin\Ui::button(
						__( 'Rename', 'rooster-lms' ),
						array(
							'variant' => 'outline',
							'size'    => 'sm',
							'attrs'   => array(
								'data-ra-dialog' => $dialog,
								'aria-haspopup'  => 'dialog',
							),
						)
					);
				} else {
					$forms .= '<form id="' . esc_attr( $form ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . AdminPost::fields( 'rooster_lms_template_rename', $master->id ) . NameFields::hidden() . '</form>';
					$html  .= '<label class="screen-reader-text" for="rooster-lms-tpl-name-' . (int) $master->id . '">' . esc_html__( 'Name', 'rooster-lms' ) . '</label>' . $input . ' ' . Ui::button(
						__( 'Rename', 'rooster-lms' ),
						'secondary',
						array(
							'type' => 'submit',
							'form' => $form,
						)
					);
				}
				$rows[] = StaticTable::row_of(
					$html . '</td></tr>',
					array(
						'name'    => $label,
						'updated' => (string) $master->updated_at,
					)
				);
			}
			Card::open( self::PAGE, 'masters', array( 'flush' => true ) );
			echo wp_kses( $forms, Kses::admin() );
			DataTable::display(
				( new StaticTable(
					'admin.masters',
					EditLanguage::with_column(
						array(
							new Column( 'name', __( 'Name', 'rooster-lms' ), true, 'start', false ),
							new Column( 'updated', __( 'Last changed', 'rooster-lms' ), true ),
							new Column( 'rename', __( 'Rename', 'rooster-lms' ) ),
						)
					),
					$rows,
					array(
						'class'       => 'rooster-lms-template-list',
						'caption'     => __( 'Master templates', 'rooster-lms' ),
						'prefix'      => 'masters_',
						'cap'         => AdminModule::ORGS_CAP,
						'base'        => 'archived' === $view ? add_query_arg( self::MASTERS_VIEW, 'archived', $list ) : $list,
						'empty'       => 'archived' === $view ? __( 'No archived master templates.', 'rooster-lms' ) : __( 'Every master template is archived.', 'rooster-lms' ),
						'bulk'        => Bulk::standard( $view ),
						'bulk_fields' => Bulk::fields( self::BULK ),
					)
				) )->with_views( $views )
			);
			Card::close();
		}

		if ( ! $new ) {
			self::render_add( false );
		}

		$every = self::instances();
		if ( array() === $every ) {
			Card::open( self::PAGE, 'instances' );
			Card::empty_state( __( 'No organisation has an access template yet.', 'rooster-lms' ), __( 'Add one on the organisation\'s Programme tab.', 'rooster-lms' ) );
			Card::close();
			Page::close();
			return;
		}
		$view      = 'archived' === Request::key( self::INSTANCES_VIEW ) ? 'archived' : 'active';
		$instances = self::of_view( $every, $view );
		$views     = self::views( $every, self::INSTANCES_VIEW, $view );
		$orgs      = array() === $instances ? array() : Services::org_repo()->get_many( array_values( array_unique( array_map( static fn( AccessTemplate $t ): int => $t->org_id, $instances ) ) ) );
		$tnames    = self::names( $instances );
		$labels    = array() === $orgs ? array() : Services::org_repo()->names( array_keys( $orgs ), NameFields::language() );
		$rows      = array();
		foreach ( $instances as $template ) {
			$org   = $orgs[ $template->org_id ] ?? null;
			$label = $tnames[ $template->id ] ?? $template->name;
			$html  = '<tr data-template="' . esc_attr( (string) $template->id ) . '">' . DataTable::check_cell( $template->id, JobRolesPage::select_label( $label ) ) . '<td>';
			if ( null === $org ) {
				/* translators: %d: organisation ID. */
				$html .= esc_html( sprintf( __( 'Organisation #%d', 'rooster-lms' ), $template->org_id ) );
			} else {
				$html .= '<a href="' . esc_url(
					AdminModule::page_url(
						AdminModule::ORGS_SLUG,
						array(
							'action' => 'edit',
							'org'    => $org->id,
							'tab'    => 'programme',
						)
					)
				) . '">' . esc_html( $labels[ $org->id ] ?? $org->name ) . '</a>';
			}
			$html .= '</td><td><a href="' . esc_url( EditLanguage::link( AdminModule::page_url( AdminModule::TEMPLATES_SLUG, array( 'template' => $template->id ) ) ) ) . '">' . esc_html( $label ) . '</a>';
			if ( null !== $org && $org->access_tpl_id === $template->id ) {
				$html .= ' <span class="rooster-lms-status">' . esc_html__( 'Active', 'rooster-lms' ) . '</span>';
			}
			$html  .= RowActions::html( self::row_actions( $template, $label ) );
			$rows[] = StaticTable::row_of(
				$html . '</td><td>' . esc_html( Format::date( $template->updated_at ) ) . '</td></tr>',
				array(
					'org'      => null === $org ? '' : ( $labels[ $org->id ] ?? $org->name ),
					'template' => $label,
					'updated'  => (string) $template->updated_at,
				)
			);
		}
		Card::open( self::PAGE, 'instances', array( 'flush' => true ) );
		DataTable::display(
			( new StaticTable(
				'admin.instances',
				array(
					new Column( 'org', __( 'Organisation', 'rooster-lms' ), true, 'start', false ),
					new Column( 'template', __( 'Template', 'rooster-lms' ), true ),
					new Column( 'updated', __( 'Last changed', 'rooster-lms' ), true ),
				),
				$rows,
				array(
					'class'       => 'rooster-lms-instance-list',
					'caption'     => __( 'Templates of organisations', 'rooster-lms' ),
					'prefix'      => 'instances_',
					'cap'         => AdminModule::ORGS_CAP,
					'base'        => 'archived' === $view ? add_query_arg( self::INSTANCES_VIEW, 'archived', $list ) : $list,
					'empty'       => 'archived' === $view ? __( 'No archived templates of organisations.', 'rooster-lms' ) : __( 'Every template of an organisation is archived.', 'rooster-lms' ),
					'paged'       => true,
					'bulk'        => Bulk::standard( $view ),
					'bulk_fields' => Bulk::fields( self::BULK ),
				)
			) )->with_views( $views )
		);
		Card::close();
		Page::close();
	}

	public static function new_url(): string {
		return AdminModule::page_url( AdminModule::TEMPLATES_SLUG, array( 'action' => 'new' ) );
	}

	private static function render_add( bool $focus ): void {
		Card::open( self::PAGE, 'add' );
		OrgsPage::footer_form(
			'<form id="' . esc_attr( self::ADD_FORM_ID ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . AdminPost::fields( 'rooster_lms_template_master_add' ) . NameFields::hidden()
			. Card::rows_html( array( Field::row( __( 'Name', 'rooster-lms' ), '<input type="text" id="rooster-lms-master-name" name="name" class="regular-text" maxlength="190" required' . ( $focus ? ' autofocus' : '' ) . ' />', '', array( 'for' => 'rooster-lms-master-name' ) ) ) )
			. '<p class="submit">' . Ui::button( __( 'Add master template', 'rooster-lms' ), 'secondary', array( 'type' => 'submit' ) ) . '</p></form>',
			self::ADD_FORM_ID
		);
		Card::close();
	}

	private static function of_view( array $templates, string $view ): array {
		return array_values( array_filter( $templates, static fn( AccessTemplate $t ): bool => ( 'archived' === $view ) !== $t->is_active() ) );
	}

	private static function views( array $templates, string $arg, string $current ): TableViews {
		$counts = array_count_values( array_map( static fn( AccessTemplate $t ): int => $t->state, $templates ) );
		$other  = self::MASTERS_VIEW === $arg ? self::INSTANCES_VIEW : self::MASTERS_VIEW;
		$keep   = Request::key( $other );
		return StateViews::table(
			EditLanguage::keep( AdminModule::page_url( AdminModule::TEMPLATES_SLUG, '' !== $keep ? array( $other => $keep ) : array() ) ),
			$arg,
			array(
				'active'   => array(
					'label' => __( 'Active', 'rooster-lms' ),
					'count' => $counts[ AccessTemplate::ACTIVE ] ?? 0,
				),
				'archived' => array(
					'label' => __( 'Archived', 'rooster-lms' ),
					'count' => $counts[ AccessTemplate::ARCHIVED ] ?? 0,
				),
			),
			$current,
			self::MASTERS_VIEW === $arg ? __( 'Master templates by status', 'rooster-lms' ) : __( 'Organisations\' templates by status', 'rooster-lms' )
		);
	}

	private static function row_actions( AccessTemplate $template, string $label ): array {
		return array(
			RowActions::edit( EditLanguage::link( AdminModule::page_url( AdminModule::TEMPLATES_SLUG, array( 'template' => $template->id ) ) ) ),
			$template->is_active() ? RowActions::archive( 'rooster_lms_template_archive', $template->id ) : RowActions::restore( 'rooster_lms_template_restore', $template->id ),
			RowActions::delete( 'rooster_lms_template_delete', $template->id, $label ),
		);
	}

	public static function instances(): array {
		$out = array();
		foreach ( Db::rows( 'SELECT * FROM %i WHERE org_id > 0 ORDER BY org_id, name, id', Db::table( 'access_templates' ) ) as $row ) {
			$out[] = AccessTemplate::from_row( $row );
		}
		return $out;
	}

	public static function grid_roles( AccessTemplate $template ): array {
		return $template->is_master() ? Services::job_role_repo()->all() : Services::job_role_repo()->for_org( $template->org_id );
	}

	public static function grid_courses( AccessTemplate $template ): array {
		$ids = $template->is_master()
			? Services::course_repo()->active_ids( self::COURSE_LIMIT )
			: Services::catalogue_repo()->course_ids( OrgScope::for_user( get_current_user_id() ), $template->org_id );
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		sort( $ids );
		return $ids;
	}

	public static function rules_of( int $template_id, array $course_ids ): array {
		if ( array() === $course_ids ) {
			return array();
		}
		$want  = array_flip( $course_ids );
		$last  = max( $course_ids );
		$after = min( $course_ids ) - 1;
		$out   = array();
		do {
			$page = Services::access_rule_repo()->rules_page( $template_id, $after, 50 );
			foreach ( $page as $course_id => $rules ) {
				$after = $course_id;
				if ( ! isset( $want[ $course_id ] ) ) {
					continue;
				}
				foreach ( $rules as $rule ) {
					$out[ $rule->key() ] = $rule;
				}
			}
			$full = count( $page ) >= 50;
		} while ( $full && $after < $last );
		return $out;
	}

	private function render_grid( AccessTemplate $template ): void {
		$back = $template->is_master()
			? AdminModule::page_url( AdminModule::TEMPLATES_SLUG )
			: AdminModule::page_url(
				AdminModule::ORGS_SLUG,
				array(
					'action' => 'edit',
					'org'    => $template->org_id,
					'tab'    => 'programme',
				)
			);
		$here = AdminModule::page_url( AdminModule::TEMPLATES_SLUG, array( 'template' => $template->id ) );
		$name = NameFields::value( TextObject::TEMPLATE, $template->id, $template->name );
		Page::open(
			self::PAGE,
			array(
				'record'  => $name,
				'meta'    => Ui::badge( $template->is_master() ? __( 'Master template', 'rooster-lms' ) : __( 'Organisation\'s template', 'rooster-lms' ), 'secondary sm' )
					. ( $template->is_active() ? '' : ' ' . Ui::badge( __( 'Archived', 'rooster-lms' ), 'secondary sm' ) ),
				'aside'   => NameFields::language_bar( $here ),
				'actions' => Ui::button(
					$template->is_master() ? __( 'Back to access templates', 'rooster-lms' ) : __( 'Back to the organisation', 'rooster-lms' ),
					'outline',
					array(
						'href' => EditLanguage::link( $back ),
						'size' => 'sm',
					)
				),
			)
		);
		Card::open( self::PAGE, 'name', array( 'pin' => false ) );
		OrgsPage::footer_form(
			AdminPost::form( 'rooster_lms_template_rename', $template->id, array( 'grid' => 1 ), 'rooster-lms-template-name' ) . NameFields::hidden()
			. Card::rows_html(
				array(
					Field::row(
						__( 'Name', 'rooster-lms' ),
						'<input type="text" id="rooster-lms-template-name" name="name" class="regular-text" maxlength="190"' . ( NameFields::edits_stored() ? ' required' : '' ) . ' value="' . esc_attr( $name ) . '" />',
						'',
						array( 'for' => 'rooster-lms-template-name' )
					),
				)
			)
			. '<p class="submit">' . Ui::button( __( 'Save name', 'rooster-lms' ), 'secondary', array( 'type' => 'submit' ) ) . '</p></form>',
			'rooster-lms-template-name-form'
		);
		Card::close();

		$roles   = self::grid_roles( $template );
		$courses = array() === $roles ? array() : self::grid_courses( $template );
		if ( array() === $roles || array() === $courses ) {
			Card::open( self::PAGE, 'grid', array( 'pin' => false ) );
			if ( array() === $roles ) {
				Card::empty_state( $template->is_master() ? __( 'There are no job roles yet.', 'rooster-lms' ) : __( 'The organisation uses no job roles yet: choose them on its Job roles tab.', 'rooster-lms' ) );
			} else {
				Card::empty_state( $template->is_master() ? __( 'There are no published courses.', 'rooster-lms' ) : __( 'The organisation\'s catalogue is empty.', 'rooster-lms' ) );
			}
			Card::close();
			Page::close();
			return;
		}
		$lang  = Switcher::current();
		$names = Services::job_role_repo()->names( array_map( static fn( JobRole $r ): int => $r->id, $roles ), \RoosterLMS\I18n\Names::display_language() );
		$cols  = array();
		foreach ( $roles as $role ) {
			$cols[ $role->id ] = $names[ $role->id ] ?? $role->name;
		}
		$data = AccessMatrix::load( $template->id, $cols, $courses, $lang );

		$fields = array(
			'rules_add'    => '',
			'rules_remove' => '',
		);
		Card::open(
			self::PAGE,
			'grid',
			array(
				'pin'  => false,
				'host' => true,
			)
		);
		$sticky = Ui::kit_markup();
		$form   = 'rooster-lms-grid-form-' . $template->id;
		$save   = Ui::button( __( 'Save changes', 'rooster-lms' ), 'primary', array( 'type' => 'submit' ) + ( $sticky ? array( 'form' => $form ) : array() ) );
		echo wp_kses( str_replace( '<form ', '<form id="' . esc_attr( $form ) . '" ', AdminPost::form( 'rooster_lms_template_rules', $template->id, $fields, 'rooster-lms-grid-form' ) ), Kses::admin() );
		echo wp_kses(
			AccessMatrix::render(
				$data,
				array(
					'post' => true,
					'save' => $save,
					'bar'  => ! $sticky,
				)
			),
			Kses::admin()
		);
		echo '</form>';
		if ( $sticky ) {
			Card::footer( array( 'sticky' => true ) );
			echo wp_kses(
				Ui::button(
					__( 'Discard', 'rooster-lms' ),
					'outline',
					array(
						'type'                   => 'button',
						'data-rl-matrix-discard' => '1',
					)
				) . $save,
				Kses::admin()
			);
		}
		Card::close();
		Page::close();
	}

	public function add_master(): void {
		AdminPost::verify( 'rooster_lms_template_master_add', AdminModule::ORGS_CAP );
		$name   = Request::posted_text( 'name', 190 );
		$id     = 0;
		$result = AdminPost::attempt(
			static function () use ( $name, &$id ): string {
				$template = Services::access_templates()->create_master( $name, AdminPost::actor() );
				$id       = $template->id;
				NameFields::created( TextObject::TEMPLATE, $id, $template->name );
				return 'template_added';
			}
		);
		AdminPost::redirect( AdminModule::page_url( AdminModule::TEMPLATES_SLUG, $id > 0 ? array( 'template' => $id ) : array() ), $result[0] );
	}

	public function rename(): void {
		$id     = AdminPost::verify( 'rooster_lms_template_rename', AdminModule::ORGS_CAP );
		$name   = Request::posted_text( 'name', 190 );
		$grid   = Request::posted_int( 'grid' ) > 0;
		$result = AdminPost::attempt(
			static function () use ( $id, $name ): string {
				$template = Services::access_rule_repo()->template( $id );
				if ( null === $template ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				NameFields::save(
					TextObject::TEMPLATE,
					$id,
					$template->name,
					$name,
					static fn( string $text ) => Services::access_templates()->rename( $id, $text, AdminPost::actor() )
				);
				return 'template_saved';
			}
		);
		AdminPost::redirect( EditLanguage::back( AdminModule::page_url( AdminModule::TEMPLATES_SLUG, $grid ? array( 'template' => $id ) : array() ) ), $result[0] );
	}

	public function archive(): void {
		$id     = AdminPost::verify( 'rooster_lms_template_archive', AdminModule::ORGS_CAP );
		$result = AdminPost::attempt(
			static function () use ( $id ): string {
				Services::access_templates()->archive( $id, AdminPost::actor() );
				return 'object_archived';
			}
		);
		AdminPost::redirect( AdminPost::back( AdminModule::page_url( AdminModule::TEMPLATES_SLUG ) ), $result[0] );
	}

	public function restore(): void {
		$id     = AdminPost::verify( 'rooster_lms_template_restore', AdminModule::ORGS_CAP );
		$result = AdminPost::attempt(
			static function () use ( $id ): string {
				Services::access_templates()->restore( $id, AdminPost::actor() );
				return 'object_restored';
			}
		);
		AdminPost::redirect( AdminPost::back( AdminModule::page_url( AdminModule::TEMPLATES_SLUG ) ), $result[0] );
	}

	public function delete(): void {
		$id   = AdminPost::verify( 'rooster_lms_template_delete', AdminModule::ORGS_CAP );
		$back = AdminPost::back( AdminModule::page_url( AdminModule::TEMPLATES_SLUG ) );
		try {
			Services::access_templates()->delete( $id, AdminPost::actor() );
			$key  = 'template_deleted';
			$back = remove_query_arg( 'template', $back );
		} catch ( DomainError $e ) {
			$key = AdminPost::in_use( $e, self::archivable( $id ) ? RowActions::url( 'rooster_lms_template_archive', $id ) : '' );
		} catch ( DbError $e ) {
			$key = ErrorCode::DB->value;
		}
		AdminPost::redirect( $back, $key );
	}

	public function bulk(): void {
		$request   = Bulk::read( self::BULK, AdminModule::ORGS_CAP );
		$outcome   = new BulkOutcome( self::BULK );
		$actor     = AdminPost::actor();
		$templates = Services::access_templates();
		$verbs     = array(
			Bulk::ARCHIVE => 'archived',
			Bulk::RESTORE => 'restored',
			Bulk::DELETE  => 'deleted',
		);
		$back      = AdminPost::back( AdminModule::page_url( AdminModule::TEMPLATES_SLUG ) );
		if ( ! isset( $verbs[ $request['op'] ] ) || array() === $request['ids'] ) {
			AdminPost::redirect( $back, 'nothing_changed' );
		}
		$call = match ( $request['op'] ) {
			Bulk::ARCHIVE => static fn( int $i ) => $templates->archive( $i, $actor ),
			Bulk::RESTORE => static fn( int $i ) => $templates->restore( $i, $actor ),
			default => static fn( int $i ) => $templates->delete( $i, $actor ),
		};
		foreach ( $request['ids'] as $id ) {
			$outcome->apply( $id, $call );
		}
		$outcome->redirect( $back, $verbs[ $request['op'] ], Bulk::ARCHIVE, static fn( int $i ): bool => self::archivable( $i ) );
	}

	private static function archivable( int $id ): bool {
		return true === Services::access_rule_repo()->template( $id )?->is_active();
	}

	public function save_rules(): void {
		$id      = AdminPost::verify( 'rooster_lms_template_rules', AdminModule::ORGS_CAP );
		$packed  = Request::posted_has( 'rules_add' ) || Request::posted_has( 'rules_remove' );
		$add     = $packed ? Request::posted_text( 'rules_add', self::PACKED_MAX ) : '';
		$remove  = $packed ? Request::posted_text( 'rules_remove', self::PACKED_MAX ) : '';
		$shown   = $packed ? array() : Request::posted_ints( 'shown' );
		$posted  = $packed ? array() : Request::posted_array( 'rules' );
		$confirm = Request::posted_text( 'confirm', 128 );
		$back    = AdminModule::page_url( AdminModule::TEMPLATES_SLUG, array( 'template' => $id ) );
		$result  = AdminPost::attempt(
			static function () use ( $id, $packed, $add, $remove, $shown, $posted, $confirm, $back ): array {
				if ( null === Services::access_rule_repo()->template( $id ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( $packed ) {
					$stored = array();
					foreach ( Services::access_rule_repo()->all_rules( $id ) as $rule ) {
						$stored[ $rule->key() ] = $rule;
					}
					$diff = self::packed_diff( $add, $remove, $stored );
				} else {
					sort( $shown );
					$diff = self::diff( $shown, $posted, self::rules_of( $id, $shown ) );
				}
				if ( $diff->is_empty() ) {
					return array( 'nothing_changed', array() );
				}
				$change = Services::access_templates()->save_rules( $id, $diff, AdminPost::actor(), $confirm );
				if ( $change->needs_confirmation && ! $change->applied ) {
					Confirmation::ask( $change, AdminPost::nonce_action( 'rooster_lms_template_rules' ), $back, array( Request::ID_FIELD, 'rules_add', 'rules_remove', 'shown', 'rules' ) );
				}
				return self::notice( $change, $diff );
			}
		);
		AdminPost::redirect( $back, $result[0], $result[1] );
	}

	public static function packed_diff( string $add, string $remove, array $stored ): RuleDiff {
		$parse = static function ( string $keys ): array {
			$out = array();
			foreach ( explode( ',', $keys ) as $key ) {
				if ( 1 !== preg_match( '/^(\d+):(\d+):(\d+)$/', trim( $key ), $m ) ) {
					continue;
				}
				$rule = new AccessRule( (int) $m[1], (int) $m[2], (int) $m[3] );
				if ( $rule->job_role_id > 0 && $rule->course_id > 0 ) {
					$out[ $rule->key() ] = $rule;
				}
			}
			return $out;
		};
		return new RuleDiff( array_values( array_diff_key( $parse( $add ), $stored ) ), array_values( array_intersect_key( $parse( $remove ), $stored ) ) );
	}

	public static function diff( array $shown, array $posted, array $stored ): RuleDiff {
		$on      = array_flip( $shown );
		$checked = array();
		foreach ( $posted as $value ) {
			if ( ! is_string( $value ) || 1 !== preg_match( '/^(\d+):(\d+):(\d+)$/', $value, $m ) ) {
				continue;
			}
			$rule = new AccessRule( (int) $m[1], (int) $m[2], (int) $m[3] );
			if ( $rule->job_role_id > 0 && isset( $on[ $rule->course_id ] ) ) {
				$checked[ $rule->key() ] = $rule;
			}
		}
		return new RuleDiff( array_values( array_diff_key( $checked, $stored ) ), array_values( array_diff_key( $stored, $checked ) ) );
	}

	private static function notice( ChangeResult $change, RuleDiff $diff ): array {
		if ( $change->run_id > 0 ) {
			return array( 'change_queued', array( $change->learners ) );
		}
		return array( 'rules_saved', array( count( $diff->add ), count( $diff->remove ) ) );
	}
}
