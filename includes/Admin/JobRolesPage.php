<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Admin\Tables\StaticTable;
use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\Audience;
use RoosterLMS\Orgs\JobRole;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class JobRolesPage {

	public const ACTIONS = array(
		'rooster_lms_job_role_add'     => 'add',
		'rooster_lms_job_role_save'    => 'save',
		'rooster_lms_job_roles_order'  => 'order',
		'rooster_lms_job_role_archive' => 'archive',
		'rooster_lms_job_role_restore' => 'restore',
		'rooster_lms_job_role_delete'  => 'delete',
		self::BULK                     => 'bulk',
	);

	public const BULK = 'rooster_lms_job_roles_bulk';

	public const VIEW_ARG = 'job_role_status';

	public const ARCHIVED_VIEW = 'archived';

	private const ORDER_FORM = 'rooster-lms-job-roles-order';

	public const ADD_FORM_ID = 'rooster-lms-add-job-role';

	public const PAGE = 'job_roles';

	public function render(): void {
		AdminPost::require_cap( AdminModule::ORGS_CAP );
		$edit = Request::int( 'edit' );
		$role = $edit > 0 ? ( Services::job_role_repo()->get_many( array( $edit ) )[ $edit ] ?? null ) : null;
		if ( null !== $role ) {
			$this->render_edit( $role );
		} else {
			$this->render_list();
		}
	}

	public static function other_languages(): array {
		return Names::other_languages();
	}

	private function render_list(): void {
		$roles = Services::job_role_repo()->all( true );
		$names = Services::job_role_repo()->names( array_map( static fn( JobRole $r ): int => $r->id, $roles ), NameFields::language() );

		$here = AdminModule::page_url( AdminModule::JOB_ROLES_SLUG, self::ARCHIVED_VIEW === Request::key( self::VIEW_ARG ) ? array( self::VIEW_ARG => self::ARCHIVED_VIEW ) : array() );
		Page::open(
			self::PAGE,
			array(
				'aside'   => NameFields::language_bar( $here, 'list' ),
				'actions' => current_user_can( AdminModule::ORGS_CAP ) // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- AdminModule::ORGS_CAP.
					? Ui::button(
						__( 'Add new job role', 'rooster-lms' ),
						'primary',
						array(
							'href' => self::new_url(),
							'size' => 'sm',
						)
					) : '',
			)
		);

		Card::open( self::PAGE, 'add' );
		$fields = Card::rows_html(
			array(
				Field::row( __( 'Name', 'rooster-lms' ), '<input type="text" id="rooster-lms-job-role-name" name="name" class="regular-text" maxlength="190" required' . ( 'new' === Request::action() ? ' autofocus' : '' ) . ' />', '', array( 'for' => 'rooster-lms-job-role-name' ) ),
				Field::row( __( 'Slug', 'rooster-lms' ), '<input type="text" id="rooster-lms-job-role-slug" name="slug" class="regular-text" maxlength="100" aria-describedby="rooster-lms-job-role-slug-help" />', __( 'Used in staff imports. Leave empty to build it from the name.', 'rooster-lms' ), array( 'for' => 'rooster-lms-job-role-slug' ) ),
			)
		);
		OrgsPage::footer_form(
			'<form id="' . esc_attr( self::ADD_FORM_ID ) . '" class="rooster-lms-add-job-role" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . AdminPost::fields( 'rooster_lms_job_role_add' ) . NameFields::hidden()
			. $fields . '<p class="submit">' . Ui::button( __( 'Add job role', 'rooster-lms' ), 'secondary', array( 'type' => 'submit' ) ) . '</p></form>',
			self::ADD_FORM_ID
		);
		Card::close();

		if ( array() === $roles ) {
			Card::open( self::PAGE, 'list' );
			Card::empty_state( __( 'No job roles yet.', 'rooster-lms' ), __( 'Add the first one above.', 'rooster-lms' ) );
			Card::close();
			Page::close();
			return;
		}
		$archived = self::ARCHIVED_VIEW === Request::key( self::VIEW_ARG );
		$counts   = array_count_values( array_map( static fn( JobRole $r ): int => $r->state, $roles ) );
		$list     = AdminModule::page_url( AdminModule::JOB_ROLES_SLUG );
		$views    = StateViews::table(
			EditLanguage::keep( $list ),
			self::VIEW_ARG,
			array(
				'active'            => array(
					'label' => __( 'Active', 'rooster-lms' ),
					'count' => $counts[ JobRole::ACTIVE ] ?? 0,
				),
				self::ARCHIVED_VIEW => array(
					'label' => __( 'Archived', 'rooster-lms' ),
					'count' => $counts[ JobRole::ARCHIVED ] ?? 0,
				),
			),
			$archived ? self::ARCHIVED_VIEW : 'active'
		);
		$shown    = array_values( array_filter( $roles, static fn( JobRole $r ): bool => $archived !== $r->is_active() ) );
		Card::open( self::PAGE, 'list', array( 'flush' => true ) );
		if ( ! $archived ) {
			echo '<form id="' . esc_attr( self::ORDER_FORM ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . wp_kses( AdminPost::fields( 'rooster_lms_job_roles_order' ), Kses::admin() ) . '</form>';
		}
		$rows  = array();
		$state = array() === $shown ? array() : EditLanguage::state( TextObject::JOB_ROLE, array_combine( array_map( static fn( JobRole $r ): int => $r->id, $shown ), array_map( static fn( JobRole $r ): string => $r->name, $shown ) ) );
		foreach ( $shown as $i => $role ) {
			$edit    = AdminModule::page_url( AdminModule::JOB_ROLES_SLUG, array( 'edit' => $role->id ) );
			$name    = $names[ $role->id ] ?? $role->name;
			$actions = array(
				RowActions::edit( EditLanguage::link( $edit ) ),
				$role->is_active() ? RowActions::archive( 'rooster_lms_job_role_archive', $role->id ) : RowActions::restore( 'rooster_lms_job_role_restore', $role->id ),
				RowActions::delete( 'rooster_lms_job_role_delete', $role->id, $name ),
			);
			$order   = $archived ? '' : sprintf(
				'<td><label class="screen-reader-text" for="rooster-lms-jr-order-%1$d">%2$s</label><input type="number" min="1" step="1" class="small-text" id="rooster-lms-jr-order-%1$d" name="order[%1$d]" value="%3$d" form="%4$s" /></td>',
				(int) $role->id,
				esc_html_x( 'Order', 'sort position', 'rooster-lms' ),
				(int) ( $i + 1 ),
				esc_attr( self::ORDER_FORM )
			);
			$rows[]  = StaticTable::row_of(
				sprintf(
					'<tr data-job-role="%1$d">%2$s%3$s<td><a href="%4$s">%5$s</a>%6$s</td>%7$s<td><code>%8$s</code></td><td>%9$s</td></tr>',
					(int) $role->id,
					DataTable::check_cell( $role->id, self::select_label( $name ) ),
					$order,
					esc_url( EditLanguage::link( $edit ) ),
					esc_html( $name ),
					RowActions::html( $actions ),
					EditLanguage::cell( $state, $role->id, $edit ),
					esc_html( urldecode( $role->slug ) ),
					$role->is_active() ? esc_html__( 'Active', 'rooster-lms' ) : esc_html__( 'Archived', 'rooster-lms' )
				)
			);
		}
		$columns = array(
			new Column( 'name', __( 'Name', 'rooster-lms' ), false, 'start', false ),
			new Column( 'slug', __( 'Slug', 'rooster-lms' ) ),
			new Column( 'status', __( 'Status', 'rooster-lms' ) ),
		);
		if ( ! $archived ) {
			array_unshift( $columns, new Column( 'order', _x( 'Order', 'sort position', 'rooster-lms' ), false, 'start', false ) );
		}
		DataTable::display(
			( new StaticTable(
				'admin.job-roles',
				EditLanguage::with_column( $columns ),
				$rows,
				array(
					'class'       => 'rooster-lms-job-role-list',
					'caption'     => __( 'Registry', 'rooster-lms' ),
					'mode'        => 'none',
					'cap'         => AdminModule::ORGS_CAP,
					'base'        => $archived ? add_query_arg( self::VIEW_ARG, self::ARCHIVED_VIEW, $list ) : $list,
					'empty'       => $archived ? __( 'No archived job roles.', 'rooster-lms' ) : __( 'Every job role is archived.', 'rooster-lms' ),
					'bulk'        => Bulk::standard( $archived ? 'archived' : 'active' ),
					'bulk_fields' => Bulk::fields( self::BULK ),
				)
			) )->with_views( $views )
		);
		if ( ! $archived && array() !== $shown ) {
			Card::footer();
			echo wp_kses(
				Ui::button(
					__( 'Save order', 'rooster-lms' ),
					'secondary',
					array(
						'type' => 'submit',
						'name' => 'submit',
						'form' => self::ORDER_FORM,
					)
				),
				Kses::admin()
			);
		}
		Card::close();
		Page::close();
	}

	public static function new_url(): string {
		return AdminModule::page_url( AdminModule::JOB_ROLES_SLUG, array( 'action' => 'new' ) );
	}

	public static function select_label( string $name ): string {
		/* translators: %s: the name of a list row. */
		return sprintf( __( 'Select %s', 'rooster-lms' ), $name );
	}

	private function render_edit( JobRole $role ): void {
		$name = NameFields::value( TextObject::JOB_ROLE, $role->id, $role->name );
		Page::open(
			self::PAGE,
			array(
				'record'  => $name,
				'meta'    => $role->is_active() ? '' : Ui::badge( __( 'Archived', 'rooster-lms' ), 'secondary sm' ),
				'aside'   => NameFields::language_bar( AdminModule::page_url( AdminModule::JOB_ROLES_SLUG, array( 'edit' => $role->id ) ) ),
				'actions' => Ui::button(
					__( 'Back to job roles', 'rooster-lms' ),
					'outline',
					array(
						'href' => EditLanguage::keep( AdminModule::page_url( AdminModule::JOB_ROLES_SLUG ) ),
						'size' => 'sm',
					)
				),
			)
		);
		Card::open( self::PAGE, 'details', array( 'pin' => false ) );
		$shared = NameFields::shared_note();
		OrgsPage::footer_form(
			AdminPost::form( 'rooster_lms_job_role_save', $role->id ) . NameFields::hidden()
			. Card::rows_html(
				array(
					Field::row(
						__( 'Name', 'rooster-lms' ),
						'<input type="text" id="rooster-lms-jr-name" name="name" class="regular-text" maxlength="190"' . ( NameFields::edits_stored() ? ' required' : '' ) . ' value="' . esc_attr( $name ) . '" />',
						'',
						array( 'for' => 'rooster-lms-jr-name' )
					),
					Field::row(
						__( 'Slug', 'rooster-lms' ),
						'<code>' . esc_html( urldecode( $role->slug ) ) . '</code>',
						$shared,
						array(
							'id'        => 'rooster-lms-jr-slug-row',
							'help_html' => true,
						)
					),
				)
			)
			. '<p class="submit">' . Ui::button(
				__( 'Save job role', 'rooster-lms' ),
				'primary',
				array(
					'type' => 'submit',
					'name' => 'submit',
				)
			) . '</p></form>',
			'rooster-lms-job-role-form'
		);
		Card::close();

		$this->render_audiences( $role );

		Card::open( self::PAGE, 'archive', array( 'pin' => false ) );
		echo wp_kses(
			RowActions::buttons(
				array(
					$role->is_active() ? RowActions::archive( 'rooster_lms_job_role_archive', $role->id ) : RowActions::restore( 'rooster_lms_job_role_restore', $role->id ),
					RowActions::delete( 'rooster_lms_job_role_delete', $role->id, $name ),
				)
			),
			Kses::admin()
		);
		Card::footer();
		Card::note( __( 'A job role that members, access rules or audiences use can only be archived.', 'rooster-lms' ) );
		Card::close();
		Page::close();
	}

	private function render_audiences( JobRole $role ): void {
		$audiences = array_values( array_filter( Services::audience_repo()->all(), static fn( Audience $a ): bool => in_array( $role->id, $a->job_role_ids, true ) ) );
		Card::open( self::PAGE, 'audiences', array( 'pin' => false ) );
		if ( array() === $audiences ) {
			Card::empty_state(
				__( 'No audience includes this job role.', 'rooster-lms' ),
				'',
				Ui::button(
					__( 'Audiences', 'rooster-lms' ),
					'secondary',
					array(
						'href' => AdminModule::page_url( AdminModule::AUDIENCES_SLUG ),
						'size' => 'sm',
					)
				)
			);
			Card::close();
			return;
		}
		$names = Services::audience_repo()->names( array_map( static fn( Audience $a ): int => $a->id, $audiences ), NameFields::language() );
		$rows  = '';
		foreach ( $audiences as $audience ) {
			$rows .= sprintf(
				'<tr data-audience="%1$d"><td><a href="%2$s">%3$s</a>%4$s</td><td>%5$s</td></tr>',
				(int) $audience->id,
				esc_url( AdminModule::page_url( AdminModule::AUDIENCES_SLUG, array( 'edit' => $audience->id ) ) ),
				esc_html( $names[ $audience->id ] ?? $audience->name ),
				$audience->is_active() ? '' : ' <span class="rooster-lms-muted">' . esc_html__( '(archived)', 'rooster-lms' ) . '</span>',
				esc_html( number_format_i18n( count( $audience->job_role_ids ) ) )
			);
		}
		DataTable::display_bare(
			array( __( 'Audience', 'rooster-lms' ), new Column( 'roles', __( 'Job roles', 'rooster-lms' ), false, 'end' ) ),
			$rows,
			'rooster-lms-job-role-audiences',
			__( 'Audiences with this role', 'rooster-lms' )
		);
		Card::footer();
		Card::note( __( 'Change an audience\'s job roles and courses on its own screen.', 'rooster-lms' ) );
		Card::close();
	}

	public function add(): void {
		AdminPost::verify( 'rooster_lms_job_role_add', AdminModule::ORGS_CAP );
		$name   = Request::posted_text( 'name', 190 );
		$slug   = Request::posted_text( 'slug', 100 );
		$id     = 0;
		$result = AdminPost::attempt(
			static function () use ( $name, $slug, &$id ): string {
				$role = Services::job_roles()->create( $name, $slug, AdminPost::actor() );
				$id   = $role->id;
				NameFields::created( TextObject::JOB_ROLE, $id, $role->name );
				return 'job_role_added';
			}
		);
		AdminPost::redirect( EditLanguage::back( AdminModule::page_url( AdminModule::JOB_ROLES_SLUG, $id > 0 ? array( 'edit' => $id ) : array() ) ), $result[0] );
	}

	public function save(): void {
		$id     = AdminPost::verify( 'rooster_lms_job_role_save', AdminModule::ORGS_CAP );
		$name   = Request::posted_text( 'name', 190 );
		$result = AdminPost::attempt(
			static function () use ( $id, $name ): string {
				$role = Services::job_role_repo()->get_many( array( $id ) )[ $id ] ?? null;
				if ( null === $role ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				NameFields::save(
					TextObject::JOB_ROLE,
					$id,
					$role->name,
					$name,
					static fn( string $text ) => Services::job_roles()->rename( $id, $text, AdminPost::actor() )
				);
				Services::job_role_repo()->forget();
				return 'job_role_saved';
			}
		);
		AdminPost::redirect( EditLanguage::back( AdminModule::page_url( AdminModule::JOB_ROLES_SLUG, array( 'edit' => $id ) ) ), $result[0] );
	}

	public function order(): void {
		AdminPost::verify( 'rooster_lms_job_roles_order', AdminModule::ORGS_CAP );
		$order  = Request::posted_array( 'order' );
		$result = AdminPost::attempt(
			static function () use ( $order ): string {
				$current = array();
				$rank    = array();
				foreach ( Services::job_role_repo()->all( true ) as $i => $role ) {
					$current[] = $role->id;
					if ( isset( $order[ $role->id ] ) && is_scalar( $order[ $role->id ] ) ) {
						$wanted            = absint( $order[ $role->id ] );
						$rank[ $role->id ] = array( $wanted > 0 ? $wanted : PHP_INT_MAX, $i );
					}
				}
				uasort( $rank, static fn( array $a, array $b ): int => $a <=> $b );
				$queue = array_keys( $rank );
				$new   = array();
				foreach ( $current as $id ) {
					$new[] = isset( $rank[ $id ] ) ? (int) array_shift( $queue ) : $id;
				}
				if ( $new === $current ) {
					return 'nothing_changed';
				}
				Services::job_roles()->reorder( $new, AdminPost::actor() );
				return 'job_roles_ordered';
			}
		);
		AdminPost::redirect( AdminModule::page_url( AdminModule::JOB_ROLES_SLUG ), $result[0] );
	}

	public function archive(): void {
		$id     = AdminPost::verify( 'rooster_lms_job_role_archive', AdminModule::ORGS_CAP );
		$result = AdminPost::attempt(
			static function () use ( $id ): string {
				Services::job_roles()->archive( $id, AdminPost::actor() );
				return 'job_role_archived';
			}
		);
		AdminPost::redirect( AdminPost::back( AdminModule::page_url( AdminModule::JOB_ROLES_SLUG, array( 'edit' => $id ) ) ), $result[0] );
	}

	public function restore(): void {
		$id     = AdminPost::verify( 'rooster_lms_job_role_restore', AdminModule::ORGS_CAP );
		$result = AdminPost::attempt(
			static function () use ( $id ): string {
				Services::job_roles()->restore( $id, AdminPost::actor() );
				return 'object_restored';
			}
		);
		AdminPost::redirect( AdminPost::back( AdminModule::page_url( AdminModule::JOB_ROLES_SLUG, array( 'edit' => $id ) ) ), $result[0] );
	}

	public function delete(): void {
		$id   = AdminPost::verify( 'rooster_lms_job_role_delete', AdminModule::ORGS_CAP );
		$back = AdminPost::back( AdminModule::page_url( AdminModule::JOB_ROLES_SLUG, array( 'edit' => $id ) ) );
		try {
			Services::job_roles()->delete( $id, AdminPost::actor() );
			$key  = 'job_role_deleted';
			$back = remove_query_arg( 'edit', $back );
		} catch ( DomainError $e ) {
			$key = AdminPost::in_use( $e, self::archivable( $id ) ? RowActions::url( 'rooster_lms_job_role_archive', $id ) : '' );
		} catch ( DbError $e ) {
			$key = ErrorCode::DB->value;
		}
		AdminPost::redirect( $back, $key );
	}

	public function bulk(): void {
		$request = Bulk::read( self::BULK, AdminModule::ORGS_CAP );
		$outcome = new BulkOutcome( self::BULK );
		$actor   = AdminPost::actor();
		$roles   = Services::job_roles();
		$verbs   = array(
			Bulk::ARCHIVE => 'archived',
			Bulk::RESTORE => 'restored',
			Bulk::DELETE  => 'deleted',
		);
		$back    = AdminPost::back( AdminModule::page_url( AdminModule::JOB_ROLES_SLUG ) );
		if ( ! isset( $verbs[ $request['op'] ] ) || array() === $request['ids'] ) {
			AdminPost::redirect( $back, 'nothing_changed' );
		}
		$call = match ( $request['op'] ) {
			Bulk::ARCHIVE => static fn( int $i ) => $roles->archive( $i, $actor ),
			Bulk::RESTORE => static fn( int $i ) => $roles->restore( $i, $actor ),
			default => static fn( int $i ) => $roles->delete( $i, $actor ),
		};
		foreach ( $request['ids'] as $id ) {
			$outcome->apply( $id, $call );
		}
		$outcome->redirect( $back, $verbs[ $request['op'] ], Bulk::ARCHIVE, static fn( int $i ): bool => self::archivable( $i ) );
	}

	private static function archivable( int $id ): bool {
		return true === ( Services::job_role_repo()->get_many( array( $id ) )[ $id ] ?? null )?->is_active();
	}
}
