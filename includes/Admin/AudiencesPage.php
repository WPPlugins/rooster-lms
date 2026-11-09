<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Admin\Tables\StaticTable;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\DbError;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\ChangeResult;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Switcher;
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

final class AudiencesPage {

	public const ACTIONS = array(
		'rooster_lms_audience_add'     => 'add',
		'rooster_lms_audience_save'    => 'save',
		'rooster_lms_audience_archive' => 'archive',
		'rooster_lms_audience_restore' => 'restore',
		'rooster_lms_audience_delete'  => 'delete',
		self::BULK                     => 'bulk',
		self::COURSES                  => 'courses',
	);

	public const COURSES = 'rooster_lms_audience_courses';

	public const COURSES_ID = 'rooster-lms-audience-courses';

	public const ADD_FORM_ID = 'rooster-lms-add-audience';

	private const LIST_LIMIT = 500;

	private const CHOICE_LIMIT = 100;

	public const BULK = 'rooster_lms_audiences_bulk';

	public const VIEW_ARG = 'audience_status';

	public const PAGE = 'audiences';

	public function render(): void {
		AdminPost::require_cap( AdminModule::ORGS_CAP );
		$edit     = Request::int( 'edit' );
		$audience = $edit > 0 ? ( Services::audience_repo()->get_many( array( $edit ) )[ $edit ] ?? null ) : null;
		if ( null !== $audience ) {
			$this->render_edit( $audience );
		} else {
			$this->render_list();
		}
	}

	private function render_list(): void {
		$all       = Services::audience_repo()->all();
		$archived  = 'archived' === Request::key( self::VIEW_ARG );
		$audiences = array_values( array_filter( $all, static fn( Audience $a ): bool => $archived !== $a->is_active() ) );
		$names     = $this->role_names();
		$labels    = Services::audience_repo()->names( array_map( static fn( Audience $a ): int => $a->id, $audiences ), NameFields::language() );
		$list      = AdminModule::page_url( AdminModule::AUDIENCES_SLUG );

		$new = 'new' === Request::action();

		Page::open(
			self::PAGE,
			array(
				'aside'   => NameFields::language_bar( $archived ? add_query_arg( self::VIEW_ARG, 'archived', $list ) : $list, 'list' ),
				'actions' => current_user_can( AdminModule::ORGS_CAP ) // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- AdminModule::ORGS_CAP.
					? Ui::button(
						__( 'Add new audience', 'rooster-lms' ),
						'primary',
						array(
							'href' => self::new_url(),
							'size' => 'sm',
						)
					) : '',
			)
		);
		if ( $new ) {
			$this->render_add( true );
		}
		if ( array() === $all ) {
			Card::open( self::PAGE, 'list' );
			Card::empty_state( __( 'No audiences yet.', 'rooster-lms' ), __( 'Add the first one with its job roles.', 'rooster-lms' ) );
			Card::close();
		} else {
			$counts = array_count_values( array_map( static fn( Audience $a ): int => $a->state, $all ) );
			$views  = StateViews::table(
				EditLanguage::keep( $list ),
				self::VIEW_ARG,
				array(
					'active'   => array(
						'label' => __( 'Active', 'rooster-lms' ),
						'count' => $counts[ Audience::ACTIVE ] ?? 0,
					),
					'archived' => array(
						'label' => __( 'Archived', 'rooster-lms' ),
						'count' => $counts[ Audience::ARCHIVED ] ?? 0,
					),
				),
				$archived ? 'archived' : 'active'
			);
			$rows   = array();
			$state  = array() === $audiences ? array() : EditLanguage::state( TextObject::AUDIENCE, array_combine( array_map( static fn( Audience $a ): int => $a->id, $audiences ), array_map( static fn( Audience $a ): string => $a->name, $audiences ) ) );
			foreach ( $audiences as $audience ) {
				$edit  = AdminModule::page_url( AdminModule::AUDIENCES_SLUG, array( 'edit' => $audience->id ) );
				$label = $labels[ $audience->id ] ?? $audience->name;
				$roles = array();
				foreach ( $audience->job_role_ids as $id ) {
					$roles[] = $names[ $id ] ?? '#' . $id;
				}
				$actions = array(
					RowActions::edit( EditLanguage::link( $edit ) ),
					$audience->is_active() ? RowActions::archive( 'rooster_lms_audience_archive', $audience->id ) : RowActions::restore( 'rooster_lms_audience_restore', $audience->id ),
					RowActions::delete( 'rooster_lms_audience_delete', $audience->id, $label ),
				);
				$rows[]  = StaticTable::row_of(
					sprintf(
						'<tr data-audience="%5$d">%8$s<td><a href="%1$s">%2$s</a>%6$s</td>%7$s<td><code>%3$s</code></td><td>%4$s</td></tr>',
						esc_url( EditLanguage::link( $edit ) ),
						esc_html( $label ),
						esc_html( urldecode( $audience->slug ) ),
						esc_html( array() === $roles ? '—' : implode( ', ', $roles ) ),
						(int) $audience->id,
						RowActions::html( $actions ),
						EditLanguage::cell( $state, $audience->id, $edit ),
						DataTable::check_cell( $audience->id, JobRolesPage::select_label( $label ) )
					),
					array(
						'name' => $label,
						'slug' => urldecode( $audience->slug ),
					)
				);
			}
			Card::open( self::PAGE, 'list', array( 'flush' => true ) );
			DataTable::display(
				( new StaticTable(
					'admin.audiences',
					EditLanguage::with_column(
						array(
							new Column( 'name', __( 'Name', 'rooster-lms' ), true, 'start', false ),
							new Column( 'slug', __( 'Slug', 'rooster-lms' ), true ),
							new Column( 'roles', __( 'Job roles', 'rooster-lms' ) ),
						)
					),
					$rows,
					array(
						'class'       => 'rooster-lms-audience-list',
						'caption'     => __( 'Audiences', 'rooster-lms' ),
						'cap'         => AdminModule::ORGS_CAP,
						'base'        => $archived ? add_query_arg( self::VIEW_ARG, 'archived', $list ) : $list,
						'empty'       => $archived ? __( 'No archived audiences.', 'rooster-lms' ) : __( 'Every audience is archived.', 'rooster-lms' ),
						'bulk'        => Bulk::standard( $archived ? 'archived' : 'active' ),
						'bulk_fields' => Bulk::fields( self::BULK ),
					)
				) )->with_views( $views )
			);
			Card::close();
		}

		if ( ! $new ) {
			$this->render_add( false );
		}
		Page::close();
	}

	public static function new_url(): string {
		return AdminModule::page_url( AdminModule::AUDIENCES_SLUG, array( 'action' => 'new' ) );
	}

	private function render_add( bool $focus ): void {
		Card::open( self::PAGE, 'add' );
		OrgsPage::footer_form(
			'<form id="' . esc_attr( self::ADD_FORM_ID ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . AdminPost::fields( 'rooster_lms_audience_add' ) . NameFields::hidden()
			. Card::rows_html(
				array(
					Field::row( __( 'Name', 'rooster-lms' ), '<input type="text" id="rooster-lms-audience-name" name="name" class="' . esc_attr( Ui::input_class( 'regular-text', array( 'medium' => true ) ) ) . '" maxlength="190" required' . ( $focus ? ' autofocus' : '' ) . ' />', '', array( 'for' => 'rooster-lms-audience-name' ) ),
					Field::row( __( 'Slug', 'rooster-lms' ), '<input type="text" id="rooster-lms-audience-slug" name="slug" class="' . esc_attr( Ui::input_class( 'regular-text', array( 'medium' => true ) ) ) . '" maxlength="100" />', __( 'Left empty, it is made from the name. No two audiences share one; an import finds an audience by it.', 'rooster-lms' ), array( 'for' => 'rooster-lms-audience-slug' ) ),
					$this->role_checklist( array(), __( 'Learners with one of these job roles get the courses addressed to the audience, in each catalogue.', 'rooster-lms' ) ),
				)
			)
			. '<p class="submit">' . Ui::button( __( 'Add audience', 'rooster-lms' ), 'secondary', array( 'type' => 'submit' ) ) . '</p></form>',
			self::ADD_FORM_ID
		);
		Card::close();
	}

	private function render_edit( Audience $audience ): void {
		$name = NameFields::value( TextObject::AUDIENCE, $audience->id, $audience->name );
		Page::open(
			self::PAGE,
			array(
				'record'  => $name,
				'meta'    => $audience->is_active() ? '' : Ui::badge( __( 'Archived', 'rooster-lms' ), 'secondary sm' ),
				'aside'   => NameFields::language_bar( AdminModule::page_url( AdminModule::AUDIENCES_SLUG, array( 'edit' => $audience->id ) ) ),
				'actions' => Ui::button(
					__( 'Back to audiences', 'rooster-lms' ),
					'outline',
					array(
						'href' => EditLanguage::keep( AdminModule::page_url( AdminModule::AUDIENCES_SLUG ) ),
						'size' => 'sm',
					)
				),
			)
		);
		Card::open( self::PAGE, 'details', array( 'pin' => false ) );
		OrgsPage::footer_form(
			AdminPost::form( 'rooster_lms_audience_save', $audience->id ) . NameFields::hidden()
			. Card::rows_html(
				array(
					Field::row( __( 'Name', 'rooster-lms' ), '<input type="text" id="rooster-lms-audience-name" name="name" class="' . esc_attr( Ui::input_class( 'regular-text', array( 'medium' => true ) ) ) . '" maxlength="190"' . ( NameFields::edits_stored() ? ' required' : '' ) . ' value="' . esc_attr( $name ) . '" />', '', array( 'for' => 'rooster-lms-audience-name' ) ),
					$this->role_checklist( $audience->job_role_ids, __( 'Learners of a job role you remove lose the audience\'s courses, unless another audience or their organisation\'s access template gives them the course too.', 'rooster-lms' ) ),
				)
			)
			. '<p class="submit">' . Ui::button(
				__( 'Save audience', 'rooster-lms' ),
				'primary',
				array(
					'type' => 'submit',
					'name' => 'submit',
				)
			) . '</p></form>',
			'rooster-lms-audience-form'
		);
		Card::close();

		$this->render_courses( $audience );

		Card::open( self::PAGE, 'archive', array( 'pin' => false ) );
		echo wp_kses(
			RowActions::buttons(
				array(
					$audience->is_active() ? RowActions::archive( 'rooster_lms_audience_archive', $audience->id ) : RowActions::restore( 'rooster_lms_audience_restore', $audience->id ),
					array( 'label' => __( 'Delete audience', 'rooster-lms' ) ) + RowActions::delete( 'rooster_lms_audience_delete', $audience->id, $name ),
				)
			),
			Kses::admin()
		);
		Card::footer();
		Card::note( __( 'An archived audience stays on the courses it addresses and keeps giving them to their learners; it is no longer offered for other courses. An audience can be deleted only when no course is addressed to it.', 'rooster-lms' ) );
		Card::close();
		Page::close();
	}

	private function render_courses( Audience $audience ): void {
		$listed  = self::addressed( $audience->id, self::LIST_LIMIT + 1 );
		$more    = count( $listed ) > self::LIST_LIMIT;
		$listed  = array_slice( $listed, 0, self::LIST_LIMIT, true );
		$choices = $audience->is_active() ? self::choices( $audience->id ) : array();
		$titles  = array();
		foreach ( Services::posts()->titles( ObjectType::COURSE, array_merge( array_keys( $listed ), array_keys( $choices ) ), Switcher::current() ) as $course_id => $entry ) {
			$titles[ (int) $course_id ] = $entry['title'];
		}

		Card::open( self::PAGE, 'courses', array( 'pin' => false ) );
		echo wp_kses( str_replace( '<form ', '<form id="rooster-lms-audience-courses-form" ', AdminPost::form( self::COURSES, $audience->id ) ), Kses::admin() );
		$editable = false;
		if ( array() === $listed ) {
			Card::empty_state( __( 'No course is addressed to this audience yet.', 'rooster-lms' ) );
		} else {
			$rows = '';
			foreach ( array_keys( Fold::sort_titles( array_intersect_key( $titles, $listed ) ) ) as $course_id ) {
				$home     = $listed[ $course_id ]['home'];
				$title    = $titles[ $course_id ] ?? '';
				$can      = current_user_can( 'edit_post', $home );
				$editable = $editable || $can;
				$link     = $can ? (string) get_edit_post_link( $home, 'raw' ) : '';
				$label    = '' !== $link ? '<a href="' . esc_url( $link . '#' . CurriculumMetaBox::AUDIENCES_ID ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title );
				if ( ObjectState::ARCHIVED->value === $listed[ $course_id ]['state'] ) {
					$label .= ' <span class="rooster-lms-muted">' . esc_html__( '(archived)', 'rooster-lms' ) . '</span>';
				}
				$remove = '<span aria-hidden="true">—</span>';
				if ( $can ) {
					$remove = sprintf(
						'<input type="checkbox" name="remove[]" value="%1$d" aria-label="%2$s" />',
						(int) $course_id,
						esc_attr(
							sprintf(
								/* translators: %s: course title. */
								__( 'Stop addressing %s to this audience', 'rooster-lms' ),
								$title
							)
						)
					);
				}
				$rows .= '<tr data-course="' . esc_attr( (string) $course_id ) . '"><td>' . $label . '</td><td>' . $remove . '</td></tr>';
			}
			DataTable::display_bare(
				array( __( 'Course', 'rooster-lms' ), new Column( 'remove', __( 'Remove', 'rooster-lms' ), false, 'center' ) ),
				$rows,
				'rooster-lms-audience-courses',
				__( 'Courses addressed to this audience', 'rooster-lms' )
			);
		}
		if ( $audience->is_active() && array() !== $choices ) {
			$select = '<select id="rooster-lms-audience-add-course" class="' . esc_attr( \RoosterLMS\UI\Ui::select_class() ) . '" name="add_course"><option value="0">' . esc_html__( '— Choose a course —', 'rooster-lms' ) . '</option>';
			foreach ( Fold::sort_titles( array_intersect_key( $titles, $choices ) ) as $course_id => $title ) {
				$select .= '<option value="' . esc_attr( (string) $course_id ) . '">' . esc_html( $title ) . '</option>';
			}
			$select  .= '</select>';
			$editable = true;
			echo wp_kses( Card::rows_html( array( Field::row( __( 'Address another course…', 'rooster-lms' ), $select, '', array( 'for' => 'rooster-lms-audience-add-course' ) ) ) ), Kses::admin() );
		}
		echo '</form>';
		$notes = array();
		if ( $more ) {
			$rest    = max( 0, self::count_addressed( $audience->id ) - self::LIST_LIMIT );
			$notes[] = sprintf(
				/* translators: %s: number of courses not listed. */
				_n( 'And %s more course.', 'And %s more courses.', $rest, 'rooster-lms' ),
				number_format_i18n( $rest )
			);
		}
		if ( ! $audience->is_active() ) {
			$notes[] = __( 'An archived audience is not offered for other courses. Restore it to address another course to it.', 'rooster-lms' );
		} elseif ( array() === $choices ) {
			$notes[] = __( 'No other courses you can edit.', 'rooster-lms' );
		}
		if ( $editable || array() !== $notes ) {
			Card::footer();
			if ( $editable ) {
				echo wp_kses(
					Ui::button(
						__( 'Save courses', 'rooster-lms' ),
						'secondary',
						array(
							'type' => 'submit',
							'form' => 'rooster-lms-audience-courses-form',
						)
					),
					Kses::admin()
				);
			}
			foreach ( $notes as $note ) {
				Card::note( $note );
			}
		}
		Card::close();
	}

	private static function addressed( int $audience_id, int $limit ): array {
		global $wpdb;
		return self::cache_course_posts(
			Db::rows(

					'SELECT p.*, c.id AS rl_course, c.state AS rl_state FROM %i ca
					JOIN %i c ON c.id = ca.course_id AND c.state <> %d
					JOIN %i p ON p.ID = c.home_post_id
					WHERE ca.audience_id = %d ORDER BY c.id DESC LIMIT %d',
					Db::table( 'course_audiences' ),
					Db::table( 'courses' ),
					ObjectState::TRASHED->value,
					$wpdb->posts,
					$audience_id,
					$limit

			)
		);
	}

	private static function count_addressed( int $audience_id ): int {
		return (int) Db::value(

				'SELECT COUNT(*) FROM %i ca JOIN %i c ON c.id = ca.course_id AND c.state <> %d WHERE ca.audience_id = %d',
				Db::table( 'course_audiences' ),
				Db::table( 'courses' ),
				ObjectState::TRASHED->value,
				$audience_id

		);
	}

	private static function choices( int $audience_id ): array {
		global $wpdb;
		$author = SqlPart::of( '' );
		if ( ! current_user_can( 'edit_others_rooster_courses' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- a Rooster post-type capability (Core\Capabilities::post_type_capabilities()).
			$author = SqlPart::of( ' AND p.post_author = %d', get_current_user_id() );
		}
		$rows = Db::rows(
			SqlPart::of(
				"SELECT p.*, c.id AS rl_course, c.state AS rl_state FROM %i p
				JOIN %i c ON c.home_post_id = p.ID AND c.state NOT IN (%d, %d)
				WHERE p.post_type = %s AND p.post_status IN ('publish', 'draft', 'pending', 'future', 'private')
				AND NOT EXISTS (SELECT 1 FROM %i ca WHERE ca.course_id = c.id AND ca.audience_id = %d)",
				$wpdb->posts,
				Db::table( 'courses' ),
				ObjectState::TRASHED->value,
				ObjectState::ARCHIVED->value,
				PostTypes::COURSE,
				Db::table( 'course_audiences' ),
				$audience_id
			)->add( $author )->add( SqlPart::of( ' ORDER BY p.post_date DESC, p.ID DESC LIMIT %d', self::CHOICE_LIMIT ) )
		);
		$out  = array();
		foreach ( self::cache_course_posts( $rows ) as $course_id => $course ) {
			if ( current_user_can( 'edit_post', $course['home'] ) ) {
				$out[ $course_id ] = $course;
			}
		}
		return $out;
	}

	private static function cache_course_posts( array $rows ): array {
		$out   = array();
		$posts = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['rl_course'] ] = array(
				'home'  => (int) $row['ID'],
				'state' => (int) $row['rl_state'],
			);
			unset( $row['rl_course'], $row['rl_state'] );
			$posts[] = (object) $row;
		}
		if ( array() !== $posts ) {
			update_post_cache( $posts );
		}
		return $out;
	}

	private function role_checklist( array $chosen, string $help = '' ): string {
		$roles = Services::job_role_repo()->all( true );
		$names = $this->role_names();
		if ( array() === $roles ) {
			return Field::row(
				__( 'Job roles', 'rooster-lms' ),
				'<a href="' . esc_url( AdminModule::page_url( AdminModule::JOB_ROLES_SLUG ) ) . '">' . esc_html__( 'Add job roles', 'rooster-lms' ) . '</a>',
				__( 'There are no job roles yet.', 'rooster-lms' ),
				array( 'id' => 'rooster-lms-audience-roles' )
			);
		}
		$boxes = '';
		foreach ( $roles as $role ) {
			$in = in_array( $role->id, $chosen, true );
			if ( ! $role->is_active() && ! $in ) {
				continue;
			}
			$boxes .= \RoosterLMS\UI\Ui::check(
				sprintf( '<input type="checkbox" name="job_roles[]" value="%1$d"%2$s />', (int) $role->id, checked( $in, true, false ) ),
				esc_html( $names[ $role->id ] ?? $role->name )
			);
		}
		return Field::row(
			__( 'Job roles', 'rooster-lms' ),
			$boxes,
			$help,
			array(
				'id'     => 'rooster-lms-audience-roles',
				'layout' => 'grid',
			)
		);
	}

	private function role_names(): array {
		return Services::job_role_repo()->names( array_map( static fn( JobRole $r ): int => $r->id, Services::job_role_repo()->all( true ) ), NameFields::language() );
	}

	public function add(): void {
		AdminPost::verify( 'rooster_lms_audience_add', AdminModule::ORGS_CAP );
		$name   = Request::posted_text( 'name', 190 );
		$slug   = Request::posted_text( 'slug', 100 );
		$roles  = Request::posted_ints( 'job_roles' );
		$result = AdminPost::attempt(
			static function () use ( $name, $slug, $roles ): string {
				$audience = Services::audiences()->create( $name, $slug, $roles, AdminPost::actor() );
				NameFields::created( TextObject::AUDIENCE, $audience->id, $audience->name );
				return 'audience_added';
			}
		);
		AdminPost::redirect( AdminModule::page_url( AdminModule::AUDIENCES_SLUG ), $result[0] );
	}

	public function save(): void {
		$id      = AdminPost::verify( 'rooster_lms_audience_save', AdminModule::ORGS_CAP );
		$name    = Request::posted_text( 'name', 190 );
		$roles   = Request::posted_ints( 'job_roles' );
		$confirm = Request::posted_text( 'confirm', 128 );
		$back    = EditLanguage::back( AdminModule::page_url( AdminModule::AUDIENCES_SLUG, array( 'edit' => $id ) ) );
		$result  = AdminPost::attempt(
			static function () use ( $id, $name, $roles, $confirm, $back ): array {
				$old     = Services::audience_repo()->get_many( array( $id ) )[ $id ] ?? null;
				$default = null === $old || '' === NameFields::posted_language();
				$out = self::outcome( Services::audiences()->update( $id, $default ? $name : $old->name, $roles, AdminPost::actor(), $confirm ), 'rooster_lms_audience_save', $id, $back );
				if ( null !== $old ) {
					NameFields::save( TextObject::AUDIENCE, $id, $old->name, $name, static function (): void {} );
				}
				return $out;
			}
		);
		AdminPost::redirect( $back, $result[0], $result[1] );
	}

	public function courses(): void {
		$id      = AdminPost::verify( self::COURSES, AdminModule::ORGS_CAP );
		$remove  = Request::posted_ints( 'remove' );
		$add     = Request::posted_int( 'add_course' );
		$confirm = Request::posted_text( 'confirm', 128 );
		$back    = AdminModule::page_url( AdminModule::AUDIENCES_SLUG, array( 'edit' => $id ) );
		$result  = AdminPost::attempt(
			static function () use ( $id, $remove, $add, $confirm, $back ): array {
				if ( null === ( Services::audience_repo()->get_many( array( $id ) )[ $id ] ?? null ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$targets = $remove;
				if ( $add > 0 && ! in_array( $add, $remove, true ) ) {
					$targets[] = $add;
				}
				$targets = array_values( array_unique( $targets ) );
				$current = Services::audience_repo()->for_courses( $targets );
				$want_by = array();
				foreach ( $targets as $course_id ) {
					$have = $current[ $course_id ] ?? array();
					$want = in_array( $course_id, $remove, true ) ? array_diff( $have, array( $id ) ) : array_merge( $have, array( $id ) );
					$want = array_values( array_unique( array_map( 'intval', $want ) ) );
					sort( $want );
					$want_by[ $course_id ] = $want;
				}
				$total = Services::audiences()->set_courses_audiences( $want_by, AdminPost::actor(), $confirm );
				if ( $total->needs_confirmation && ! $total->applied ) {
					Confirmation::ask( $total, AdminPost::nonce_action( self::COURSES ), $back . '#' . self::COURSES_ID, array( Request::ID_FIELD, 'remove', 'add_course' ) );
				}
				$changed = false;
				foreach ( $want_by as $course_id => $want ) {
					$changed = $changed || ( $current[ $course_id ] ?? array() ) !== $want;
				}
				$out = Notices::of_change( $total );
				return 'nothing_changed' === $out[0] && $changed ? array( 'audience_saved', array() ) : $out;
			}
		);
		AdminPost::redirect( $back . '#' . self::COURSES_ID, $result[0], $result[1] );
	}

	public function archive(): void {
		$id     = AdminPost::verify( 'rooster_lms_audience_archive', AdminModule::ORGS_CAP );
		$result = AdminPost::attempt(
			static function () use ( $id ): string {
				Services::audiences()->archive( $id, AdminPost::actor() );
				return 'object_archived';
			}
		);
		AdminPost::redirect( AdminPost::back( AdminModule::page_url( AdminModule::AUDIENCES_SLUG, array( 'edit' => $id ) ) ), $result[0] );
	}

	public function restore(): void {
		$id     = AdminPost::verify( 'rooster_lms_audience_restore', AdminModule::ORGS_CAP );
		$result = AdminPost::attempt(
			static function () use ( $id ): string {
				Services::audiences()->restore( $id, AdminPost::actor() );
				return 'object_restored';
			}
		);
		AdminPost::redirect( AdminPost::back( AdminModule::page_url( AdminModule::AUDIENCES_SLUG, array( 'edit' => $id ) ) ), $result[0] );
	}

	public function delete(): void {
		$id   = AdminPost::verify( 'rooster_lms_audience_delete', AdminModule::ORGS_CAP );
		$back = AdminPost::back( AdminModule::page_url( AdminModule::AUDIENCES_SLUG, array( 'edit' => $id ) ) );
		try {
			Services::audiences()->delete( $id, AdminPost::actor() );
			$key  = 'audience_deleted';
			$back = remove_query_arg( 'edit', $back );
		} catch ( DomainError $e ) {
			$key = AdminPost::in_use( $e, self::archivable( $id ) ? RowActions::url( 'rooster_lms_audience_archive', $id ) : '' );
		} catch ( DbError $e ) {
			$key = ErrorCode::DB->value;
		}
		AdminPost::redirect( $back, $key );
	}

	public function bulk(): void {
		$request   = Bulk::read( self::BULK, AdminModule::ORGS_CAP );
		$outcome   = new BulkOutcome( self::BULK );
		$actor     = AdminPost::actor();
		$audiences = Services::audiences();
		$verbs     = array(
			Bulk::ARCHIVE => 'archived',
			Bulk::RESTORE => 'restored',
			Bulk::DELETE  => 'deleted',
		);
		$back      = AdminPost::back( AdminModule::page_url( AdminModule::AUDIENCES_SLUG ) );
		if ( ! isset( $verbs[ $request['op'] ] ) || array() === $request['ids'] ) {
			AdminPost::redirect( $back, 'nothing_changed' );
		}
		$call = match ( $request['op'] ) {
			Bulk::ARCHIVE => static fn( int $i ) => $audiences->archive( $i, $actor ),
			Bulk::RESTORE => static fn( int $i ) => $audiences->restore( $i, $actor ),
			default => static fn( int $i ) => $audiences->delete( $i, $actor ),
		};
		foreach ( $request['ids'] as $id ) {
			$outcome->apply( $id, $call );
		}
		$outcome->redirect( $back, $verbs[ $request['op'] ], Bulk::ARCHIVE, static fn( int $i ): bool => self::archivable( $i ) );
	}

	private static function archivable( int $id ): bool {
		return true === ( Services::audience_repo()->get_many( array( $id ) )[ $id ] ?? null )?->is_active();
	}

	private static function outcome( ChangeResult $result, string $action, int $id, string $back ): array {
		if ( $result->needs_confirmation && ! $result->applied ) {
			Confirmation::ask( $result, AdminPost::nonce_action( $action ), $back, array( Request::ID_FIELD, 'name', 'job_roles', NameFields::LANG_FIELD ) );
		}
		$out = Notices::of_change( $result );
		if ( 'nothing_changed' === $out[0] ) {
			return array( 'rooster_lms_audience_save' === $action ? 'audience_saved' : 'audience_deleted', array() );
		}
		return $out;
	}
}
