<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\BulkPreview;
use RoosterLMS\Enrolment\BulkSelection;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Format;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Ui;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Notify\NotificationKey;
use RoosterLMS\Notify\Notifier;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class BulkEnrolPage {

	public const ACTIONS = array(
		'rooster_lms_bulk_apply' => 'apply',
	);

	private const ORG_LIMIT = 500;

	public const PAGE = 'bulk_enrol';

	public function render(): void {
		AdminPost::require_cap( AdminModule::ORGS_CAP );
		$runs = array();
		foreach ( array_unique( array_merge( array( Request::int( 'run' ) ), Request::ints( 'runs' ) ) ) as $run_id ) {
			$run = $run_id > 0 ? Services::runs()->get( $run_id ) : null;
			if ( null !== $run && in_array( $run->handler_kind(), array( 'bulk_enrol', 'bulk_unenrol' ), true ) ) {
				$runs[] = $run;
			}
		}
		if ( array() !== $runs ) {
			Page::open(
				self::PAGE,
				array(
					'class'   => 'rooster-lms-bulk',
					'actions' => Ui::button(
						__( 'New bulk enrolment', 'rooster-lms' ),
						'primary',
						array(
							'href' => AdminModule::page_url( AdminModule::BULK_SLUG ),
							'size' => 'sm',
						)
					),
				)
			);
			Card::open( self::PAGE, 'run', array( 'pin' => false ) );
			foreach ( $runs as $run ) {
				echo wp_kses( RunView::html( $run, AdminModule::BULK_SLUG ), Kses::admin() );
			}
			Card::close();
			Page::close();
			return;
		}
		Page::open( self::PAGE, array( 'class' => 'rooster-lms-bulk' ) );
		$orgs       = self::org_ids_from_get();
		$selections = self::selections_from_get();
		$enrol      = 'unenrol' !== Request::key( 'mode' );
		$this->render_form( $selections[0], $enrol, $orgs );
		if ( Request::flag( 'preview' ) ) {
			if ( count( $selections ) > 1 ) {
				$this->render_preview_many( $selections, $enrol );
			} else {
				$this->render_preview( $selections[0], $enrol );
			}
		}
		Page::close();
	}

	public static function org_ids_from_get(): array {
		$ids = Request::ints( 'orgs' );
		if ( Request::org() > 0 ) {
			$ids[] = Request::org();
		}
		return array_values( array_unique( array_filter( $ids, static fn( int $id ): bool => $id > 0 ) ) );
	}

	public static function selections_from_get(): array {
		$orgs = self::org_ids_from_get();
		if ( count( $orgs ) < 2 ) {
			return array( self::selection_from_get() );
		}
		$out = array();
		foreach ( $orgs as $org ) {
			$out[] = new BulkSelection(
				$org,
				array(),
				array(),
				array(),
				Request::ints( 'users' ),
				Request::ints( 'courses' ),
				Request::ints( 'categories' ),
				Request::flag( 'sel' ) ? Request::flag( 'subcategories' ) : true
			);
		}
		return $out;
	}

	public static function selection_from_get(): BulkSelection {
		$orgs = self::org_ids_from_get();
		$org  = $orgs[0] ?? 0;
		return new BulkSelection(
			$org,
			0 === $org ? Request::keys( 'roles' ) : array(),
			$org > 0 ? Request::ints( 'job_roles' ) : array(),
			$org > 0 ? Request::ints( 'locations' ) : array(),
			Request::ints( 'users' ),
			Request::ints( 'courses' ),
			Request::ints( 'categories' ),
			Request::flag( 'sel' ) ? Request::flag( 'subcategories' ) : true
		);
	}

	public static function selection_from_post(): BulkSelection {
		$org = Request::posted_id();
		return new BulkSelection(
			$org,
			0 === $org ? Request::posted_keys( 'roles' ) : array(),
			$org > 0 ? Request::posted_ints( 'job_roles' ) : array(),
			$org > 0 ? Request::posted_ints( 'locations' ) : array(),
			Request::posted_ints( 'users' ),
			Request::posted_ints( 'courses' ),
			Request::posted_ints( 'categories' ),
			Request::posted_flag( 'subcategories' )
		);
	}

	private function render_form( BulkSelection $s, bool $enrol, array $orgs ): void {
		$one = 1 === count( $orgs );
		Card::open( self::PAGE, 'select' );
		echo '<form method="get" action="' . esc_url( admin_url( 'edit.php' ) ) . '" class="rooster-lms-bulk-form" id="rooster-lms-bulk-form">';
		echo wp_kses( AdminPost::hidden_get( AdminModule::BULK_SLUG, array( 'sel' => 1 ) ), Kses::admin() );
		$modes = Ui::checks(
			Ui::check( '<input type="radio" name="mode" value="enrol"' . checked( $enrol, true, false ) . ' />', esc_html__( 'Enrol in courses', 'rooster-lms' ) )
			. Ui::check( '<input type="radio" name="mode" value="unenrol"' . checked( $enrol, false, false ) . ' />', esc_html__( 'Remove from courses', 'rooster-lms' ) )
		);
		$picks = '<select id="rooster-lms-bulk-org" name="orgs[]" multiple class="rooster-lms-multiselect" data-placeholder="' . esc_attr__( 'The whole site (by WordPress role)', 'rooster-lms' ) . '" aria-describedby="rooster-lms-bulk-org-help">';
		foreach ( Services::org_repo()->names_page( 0, self::ORG_LIMIT, \RoosterLMS\I18n\Names::display_language() ) as $id => $name ) {
			$picks .= '<option value="' . (int) $id . '"' . selected( in_array( (int) $id, $orgs, true ), true, false ) . '>' . esc_html( $name ) . '</option>';
		}
		$picks .= '</select>';
		$rows   = array(
			Field::row( __( 'Action', 'rooster-lms' ), $modes, '', array( 'id' => 'rooster-lms-bulk-mode-row' ) ),
			Field::row(
				__( 'Learners of', 'rooster-lms' ),
				$picks,
				__( 'Choose one or more organisations, or none for the whole site by WordPress role. Press Preview to see their job roles, their structure and their catalogue. Each organisation is enrolled separately and its learners get its own branded e-mail.', 'rooster-lms' ),
				array( 'for' => 'rooster-lms-bulk-org' )
			),
		);

		if ( count( $orgs ) > 1 ) {
			$rows[] = Field::row( __( 'Learners', 'rooster-lms' ), '<p class="description">' . esc_html__( 'Every learner of each chosen organisation. Job roles and the units of a structure belong to one organisation: choose a single organisation to filter by them.', 'rooster-lms' ) . '</p>', '', array( 'id' => 'rooster-lms-bulk-learners-row' ) );
		} elseif ( 0 === $s->org_id ) {
			$names = array();
			foreach ( wp_roles()->get_names() as $role => $label ) {
				$names[ (string) $role ] = translate_user_role( (string) $label );
			}
			$rows[] = Field::row(
				__( 'WordPress roles', 'rooster-lms' ),
				self::multi_select( 'rooster-lms-bulk-roles', 'roles[]', $names, $s->wp_roles, __( 'Choose roles…', 'rooster-lms' ), 'rooster-lms-bulk-roles-help' ),
				__( 'Accounts with site-level rights are never changed.', 'rooster-lms' ),
				array( 'for' => 'rooster-lms-bulk-roles' )
			);
		} else {
			$roles   = Services::job_role_repo()->for_org( $s->org_id );
			$names   = Services::job_role_repo()->names( array_map( static fn( $r ): int => $r->id, $roles ), \RoosterLMS\I18n\Names::display_language() );
			$options = array();
			foreach ( $roles as $role ) {
				$options[ (string) $role->id ] = (string) ( $names[ $role->id ] ?? $role->name );
			}
			$rows[] = array() === $roles
				? Field::row( __( 'Job roles', 'rooster-lms' ), '<p>' . esc_html__( 'The organisation uses no job roles.', 'rooster-lms' ) . '</p>', '', array( 'id' => 'rooster-lms-bulk-job-roles-row' ) )
				: Field::row( __( 'Job roles', 'rooster-lms' ), self::multi_select( 'rooster-lms-bulk-job-roles', 'job_roles[]', $options, array_map( 'strval', $s->job_role_ids ), __( 'Any job role', 'rooster-lms' ) ), '', array( 'for' => 'rooster-lms-bulk-job-roles' ) );
			$lang    = \RoosterLMS\I18n\Names::display_language();
			$units   = UnitLabels::units( $s->org_id );
			$options = array();
			foreach ( UnitLabels::options( $s->org_id, $units, $lang ) as $id => $label ) {
				$options[ (string) $id ] = $label;
			}
			$nested = UnitLabels::depth_count( $s->org_id ) > 1;
			$classic = ! $nested && UnitLabels::classic_words( $s->org_id );
			$rows[]  = Field::row(
				UnitLabels::structure_for( $s->org_id, $lang ),
				array() === $units
					? '<p>' . esc_html( $classic ? __( 'The organisation has no locations.', 'rooster-lms' ) : UnitLabels::units_phrase( $s->org_id, 'none_yet', $lang ) ) . '</p>'
					: self::multi_select( 'rooster-lms-bulk-locations', 'locations[]', $options, array_map( 'strval', $s->location_ids ), UnitLabels::units_phrase( $s->org_id, 'any', $lang ), 'rooster-lms-bulk-locations-help' ),
				( $classic ? __( 'No job role and no location chosen: every learner of the organisation.', 'rooster-lms' ) : __( 'No job role and no unit chosen: every learner of the organisation.', 'rooster-lms' ) ) . ( $nested ? ' ' . __( 'A unit chosen includes the units below it.', 'rooster-lms' ) : '' ),
				array() === $units ? array( 'id' => 'rooster-lms-bulk-locations-row' ) : array( 'for' => 'rooster-lms-bulk-locations' )
			);
		}
		$rows[] = Field::row(
			__( 'Also these users', 'rooster-lms' ),
			self::user_picker( $s, $one ),
			__( 'Type a name, username or e-mail (in an organisation: only its learners).', 'rooster-lms' ),
			array( 'for' => 'rooster-lms-bulk-users' )
		);

		$courses = $one
			? Services::catalogue_repo()->course_ids( OrgScope::for_user( get_current_user_id() ), $s->org_id )
			: Services::course_repo()->active_ids( 5000 );
		$titles  = array();
		foreach ( Services::posts()->titles( ObjectType::COURSE, $courses, Switcher::current() ) as $id => $entry ) {
			$titles[ $id ] = $entry['title'];
		}
		$titles = Fold::sort_titles( $titles );
		$select = '<select id="rooster-lms-bulk-courses" name="courses[]" multiple size="' . esc_attr( (string) min( 12, max( 4, count( $titles ) ) ) ) . '" class="rooster-lms-multiselect" data-placeholder="' . esc_attr__( 'Search courses…', 'rooster-lms' ) . '"' . ( array() !== $orgs ? ' aria-describedby="rooster-lms-bulk-courses-help"' : '' ) . '>';
		foreach ( $titles as $id => $title ) {
			$select .= '<option value="' . (int) $id . '"' . selected( in_array( (int) $id, $s->course_ids, true ), true, false ) . '>' . esc_html( $title ) . '</option>';
		}
		$rows[] = Field::row(
			__( 'Courses', 'rooster-lms' ),
			$select . '</select>',
			array() !== $orgs ? __( 'Only courses of each organisation\'s catalogue can be assigned; the preview counts the others as left out.', 'rooster-lms' ) : '',
			array( 'for' => 'rooster-lms-bulk-courses' )
		);

		$tree  = Services::category_repo()->tree( CategoryTaxonomy::COURSE );
		$nodes = array() === $tree ? array() : Services::category_resolver()->nodes( array_map( static fn( $c ): int => $c->id, $tree ), Switcher::current() );
		if ( array() !== $nodes ) {
			$select = '<select id="rooster-lms-bulk-categories" name="categories[]" multiple size="' . esc_attr( (string) min( 10, max( 4, count( $nodes ) ) ) ) . '" class="rooster-lms-multiselect" data-placeholder="' . esc_attr__( 'Search categories…', 'rooster-lms' ) . '">';
			foreach ( $tree as $category ) {
				if ( ! isset( $nodes[ $category->id ] ) ) {
					continue;
				}
				$select .= '<option value="' . (int) $category->id . '" data-depth="' . (int) max( 0, $category->depth ) . '"' . selected( in_array( $category->id, $s->category_ids, true ), true, false ) . '>' . esc_html( str_repeat( '— ', max( 0, $category->depth ) ) ) . esc_html( $nodes[ $category->id ]->name ) . '</option>';
			}
			$rows[] = Field::row(
				__( 'Courses of categories', 'rooster-lms' ),
				$select . '</select>' . Ui::check( '<input type="checkbox" name="subcategories" value="1"' . checked( $s->subcategories, true, false ) . ' />', esc_html__( 'Include subcategories', 'rooster-lms' ) ),
				'',
				array( 'for' => 'rooster-lms-bulk-categories' )
			);
		}
		echo wp_kses( Card::rows_html( $rows ), Kses::admin() );
		echo '</form>';
		Card::footer();
		echo wp_kses(
			Ui::button(
				__( 'Preview', 'rooster-lms' ),
				'primary',
				array(
					'type'  => 'submit',
					'name'  => 'preview',
					'value' => '1',
					'form'  => 'rooster-lms-bulk-form',
				)
			),
			Kses::admin()
		);
		Card::close();
	}

	private static function multi_select( string $id, string $name, array $options, array $chosen, string $placeholder, string $help_id = '' ): string {
		$html = '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" multiple class="rooster-lms-multiselect" data-placeholder="' . esc_attr( $placeholder ) . '"' . ( '' !== $help_id ? ' aria-describedby="' . esc_attr( $help_id ) . '"' : '' ) . '>';
		foreach ( $options as $value => $label ) {
			$html .= '<option value="' . esc_attr( (string) $value ) . '"' . selected( in_array( (string) $value, $chosen, true ), true, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return $html . '</select>';
	}

	private static function user_picker( BulkSelection $s, bool $one ): string {
		if ( $one && $s->org_id > 0 ) {
			$url  = add_query_arg(
				array(
					'per_page' => 20,
					'role'     => 'learner',
					'search'   => '{q}',
				) + ( \RoosterLMS\Orgs\ApparentRoot::filters() && \RoosterLMS\Orgs\ApparentRoot::site_admin() ? array( \RoosterLMS\Orgs\ApparentRoot::WIDEN_ARG => 'branch' ) : array() ),
				rest_url( 'rooster-lms/v1/orgs/' . $s->org_id . '/members' )
			);
			$keys = array( 'items', 'user_id', 'display_name', 'email' );
		} else {
			$url  = add_query_arg(
				array(
					'search'   => '{q}',
					'per_page' => 20,
					'context'  => 'edit',
					'_fields'  => 'id,name,email',
				),
				rest_url( 'wp/v2/users' )
			);
			$keys = array( '', 'id', 'name', 'email' );
		}
		$html = '<select id="rooster-lms-bulk-users" name="users[]" multiple class="rooster-lms-multiselect" aria-describedby="rooster-lms-bulk-users-help"'
			. ' data-placeholder="' . esc_attr__( 'Search users…', 'rooster-lms' ) . '"'
			. ' data-rl-search="' . esc_attr( $url ) . '" data-rl-nonce="' . esc_attr( wp_create_nonce( 'wp_rest' ) ) . '"'
			. ' data-rl-search-items="' . esc_attr( $keys[0] ) . '" data-rl-search-value="' . esc_attr( $keys[1] ) . '"'
			. ' data-rl-search-label="' . esc_attr( $keys[2] ) . '" data-rl-search-meta="' . esc_attr( $keys[3] ) . '">';
		if ( array() !== $s->user_ids ) {
			$users = get_users(
				array(
					'include' => $s->user_ids,
					'fields'  => array( 'ID', 'display_name', 'user_email' ),
					'number'  => 100,
				)
			);
			foreach ( $users as $user ) {
				$html .= '<option value="' . esc_attr( (string) $user->ID ) . '" data-meta="' . esc_attr( (string) $user->user_email ) . '" selected>' . esc_html( (string) $user->display_name ) . '</option>';
			}
		}
		return $html . '</select>';
	}

	private function render_preview( BulkSelection $s, bool $enrol ): void {
		try {
			$p = $enrol ? Services::bulk_enroller()->preview_enrol( $s, AdminPost::actor() ) : Services::bulk_enroller()->preview_unenrol( $s, AdminPost::actor() );
		} catch ( DomainError $e ) {
			echo wp_kses( Notices::html( $e->error->value ), Kses::admin() );
			return;
		}
		Card::open( self::PAGE, 'preview', array( 'pin' => false ) );
		echo wp_kses( self::preview_table( $p, $enrol ), Kses::admin() );
		if ( 0 === $p->changes ) {
			Card::empty_state( __( 'Nothing to change.', 'rooster-lms' ), __( 'Change the selection above and preview again.', 'rooster-lms' ) );
			Card::close();
			return;
		}
		$sel  = $s->to_array();
		$form = AdminPost::form(
			'rooster_lms_bulk_apply',
			$s->org_id,
			array(
				'mode'          => $enrol ? 'enrol' : 'unenrol',
				'token'         => $p->token,
				'subcategories' => $s->subcategories ? '1' : '0',
			),
			'rooster-lms-bulk-apply'
		);
		echo wp_kses( str_replace( '<form ', '<form id="rooster-lms-bulk-apply" ', $form ), Kses::admin() );
		foreach ( array(
			'roles'      => $sel['wp_roles'],
			'job_roles'  => $sel['job_role_ids'],
			'locations'  => $sel['location_ids'],
			'users'      => $sel['user_ids'],
			'courses'    => $sel['course_ids'],
			'categories' => $sel['category_ids'],
		) as $name => $values ) {
			foreach ( (array) $values as $value ) {
				echo '<input type="hidden" name="' . esc_attr( $name ) . '[]" value="' . esc_attr( (string) $value ) . '" />';
			}
		}
		$key = $enrol ? NotificationKey::ENROLLED_BULK : NotificationKey::UNENROLLED_BULK;
		if ( Notifier::enabled( $key ) ) {
			echo wp_kses( '<p>' . Ui::check( '<input type="checkbox" name="notify" value="1" checked />', esc_html__( 'E-mail each learner once with the list of their changed courses', 'rooster-lms' ) ) . '</p>', Kses::admin() );
		} else {
			echo '<p class="description">' . esc_html__( 'No e-mail is sent: the bulk enrolment e-mails are switched off in the settings.', 'rooster-lms' ) . '</p>';
		}
		echo '</form>';
		Card::footer();
		echo wp_kses( self::apply_button( $enrol ), Kses::admin() );
		Card::close();
	}

	private static function apply_button( bool $enrol ): string {
		$asks = $enrol ? array(
			'attrs'  => array( 'data-rooster-lms-confirm' => __( 'Start this enrolment?', 'rooster-lms' ) ),
			'dialog' => '',
		) : Ui::confirm( __( 'Remove these learners from these courses? Their progress is kept.', 'rooster-lms' ), __( 'Remove now', 'rooster-lms' ), true );
		return Ui::button(
			$enrol ? __( 'Enrol now', 'rooster-lms' ) : __( 'Remove now', 'rooster-lms' ),
			$enrol ? 'primary' : 'destructive',
			array(
				'type' => 'submit',
				'name' => 'submit',
				'form' => 'rooster-lms-bulk-apply',
			) + $asks['attrs']
		) . $asks['dialog'];
	}

	private function render_preview_many( array $selections, bool $enrol ): void {
		$names    = Services::org_repo()->names_page( 0, self::ORG_LIMIT, \RoosterLMS\I18n\Names::display_language() );
		$previews = array();
		foreach ( $selections as $s ) {
			try {
				$previews[ $s->org_id ] = $enrol ? Services::bulk_enroller()->preview_enrol( $s, AdminPost::actor() ) : Services::bulk_enroller()->preview_unenrol( $s, AdminPost::actor() );
			} catch ( DomainError $e ) {
				echo wp_kses( Notices::html( $e->error->value ), Kses::admin() );
				return;
			}
		}
		$keys = array( 'learners', 'courses', 'changes', 'unchanged', 'excluded_catalogue', 'excluded_protected' );
		$head = array( __( 'Organisation', 'rooster-lms' ), __( 'Learners', 'rooster-lms' ), __( 'Courses', 'rooster-lms' ), __( 'Changes', 'rooster-lms' ), __( 'Already as wanted', 'rooster-lms' ), __( 'Courses left out (not in the catalogue)', 'rooster-lms' ), __( 'Accounts left out (protected)', 'rooster-lms' ) );
		if ( ! $enrol ) {
			$keys[] = 'programme_sourced';
			$head[] = __( 'Removals the programme may give back', 'rooster-lms' );
		}
		$total = array_fill_keys( $keys, 0 );
		$body  = '';
		foreach ( $previews as $org_id => $p ) {
			$body .= '<tr><th scope="row">' . esc_html( (string) ( $names[ $org_id ] ?? '#' . $org_id ) ) . '</th>';
			foreach ( $keys as $key ) {
				$total[ $key ] += (int) $p->{$key};
				$body          .= '<td>' . esc_html( Format::number( (int) $p->{$key} ) ) . '</td>';
			}
			$body .= '</tr>';
		}
		$body .= '<tr class="rooster-lms-bulk-total"><th scope="row">' . esc_html__( 'Total', 'rooster-lms' ) . '</th>';
		foreach ( $keys as $key ) {
			$body .= '<td><strong>' . esc_html( Format::number( $total[ $key ] ) ) . '</strong></td>';
		}
		$body .= '</tr>';
		Card::open( self::PAGE, 'preview', array( 'pin' => false ) );
		DataTable::display_bare( $head, $body, 'rooster-lms-bulk-preview' );
		if ( 0 === $total['changes'] ) {
			Card::empty_state( __( 'Nothing to change.', 'rooster-lms' ), __( 'Change the selection above and preview again.', 'rooster-lms' ) );
			Card::close();
			return;
		}
		$first = $selections[0]->to_array();
		echo wp_kses(
			str_replace( '<form ', '<form id="rooster-lms-bulk-apply" ', AdminPost::form(
				'rooster_lms_bulk_apply',
				0,
				array(
					'mode'          => $enrol ? 'enrol' : 'unenrol',
					'subcategories' => $selections[0]->subcategories ? '1' : '0',
				),
				'rooster-lms-bulk-apply'
			) ),
			Kses::admin()
		);
		foreach ( $previews as $org_id => $p ) {
			if ( $p->changes > 0 ) {
				echo '<input type="hidden" name="orgs[]" value="' . esc_attr( (string) $org_id ) . '" />';
				echo '<input type="hidden" name="tokens[' . esc_attr( (string) $org_id ) . ']" value="' . esc_attr( $p->token ) . '" />';
			}
		}
		foreach ( array(
			'users'      => $first['user_ids'],
			'courses'    => $first['course_ids'],
			'categories' => $first['category_ids'],
		) as $name => $values ) {
			foreach ( (array) $values as $value ) {
				echo '<input type="hidden" name="' . esc_attr( $name ) . '[]" value="' . esc_attr( (string) $value ) . '" />';
			}
		}
		$key = $enrol ? NotificationKey::ENROLLED_BULK : NotificationKey::UNENROLLED_BULK;
		if ( Notifier::enabled( $key ) ) {
			echo wp_kses( '<p>' . Ui::check( '<input type="checkbox" name="notify" value="1" checked />', esc_html__( 'E-mail each learner once with the list of their changed courses, in their organisation\'s branding', 'rooster-lms' ) ) . '</p>', Kses::admin() );
		} else {
			echo '<p class="description">' . esc_html__( 'No e-mail is sent: the bulk enrolment e-mails are switched off in the settings.', 'rooster-lms' ) . '</p>';
		}
		echo '</form>';
		Card::footer();
		echo wp_kses( self::apply_button( $enrol ), Kses::admin() );
		Card::close();
	}

	public static function preview_table( BulkPreview $p, bool $enrol ): string {
		$rows = array(
			__( 'Learners', 'rooster-lms' )               => $p->learners,
			__( 'Courses', 'rooster-lms' )                => $p->courses,
			__( 'Learner × course pairs', 'rooster-lms' ) => $p->pairs,
			__( 'Changes', 'rooster-lms' )                => $p->changes,
			__( 'Already as wanted', 'rooster-lms' )      => $p->unchanged,
			__( 'Courses left out (not in the catalogue)', 'rooster-lms' ) => $p->excluded_catalogue,
			__( 'Accounts left out (protected)', 'rooster-lms' ) => $p->excluded_protected,
		);
		if ( ! $enrol ) {
			$rows[ __( 'Removals the programme may give back', 'rooster-lms' ) ] = $p->programme_sourced;
		}
		$body = '';
		foreach ( $rows as $label => $value ) {
			$body .= '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( Format::number( $value ) ) . '</td></tr>';
		}
		return DataTable::bare(
			array(
				new Column( 'what', __( 'What', 'rooster-lms' ), false, 'start', false, true, false, true ),
				new Column( 'count', __( 'Count', 'rooster-lms' ), false, 'end', false, true, false, true ),
			),
			$body,
			'rooster-lms-bulk-preview'
		);
	}

	public function apply(): void {
		AdminPost::verify( 'rooster_lms_bulk_apply', AdminModule::ORGS_CAP );
		$orgs = Request::posted_ints( 'orgs' );
		if ( array() !== $orgs ) {
			$this->apply_many( $orgs );
			return;
		}
		$selection = self::selection_from_post();
		$enrol     = 'unenrol' !== Request::posted_key( 'mode' );
		$token     = Request::posted_text( 'token', 128 );
		$notify    = Request::posted_flag( 'notify' );
		$run       = 0;
		$result    = AdminPost::attempt(
			static function () use ( $selection, $enrol, $token, $notify, &$run ): string {
				$enroller = Services::bulk_enroller();
				$run      = $enrol ? $enroller->enrol( $selection, $token, $notify, AdminPost::actor() ) : $enroller->unenrol( $selection, $token, $notify, AdminPost::actor() );
				return 'bulk_started';
			}
		);
		$args      = $run > 0 ? array( 'run' => $run ) : self::query_args( $selection, $enrol );
		AdminPost::redirect( AdminModule::page_url( AdminModule::BULK_SLUG, $args ), $result[0] );
	}

	private function apply_many( array $orgs ): void {
		$enrol  = 'unenrol' !== Request::posted_key( 'mode' );
		$notify = Request::posted_flag( 'notify' );
		$tokens = self::posted_tokens();
		$runs   = array();
		$result = array( 'bulk_started', array() );
		foreach ( $orgs as $org ) {
			$selection = new BulkSelection( $org, array(), array(), array(), Request::posted_ints( 'users' ), Request::posted_ints( 'courses' ), Request::posted_ints( 'categories' ), Request::posted_flag( 'subcategories' ) );
			$token     = $tokens[ $org ] ?? '';
			$run       = 0;
			$result    = AdminPost::attempt(
				static function () use ( $selection, $enrol, $token, $notify, &$run ): string {
					$enroller = Services::bulk_enroller();
					$run      = $enrol ? $enroller->enrol( $selection, $token, $notify, AdminPost::actor() ) : $enroller->unenrol( $selection, $token, $notify, AdminPost::actor() );
					return 'bulk_started';
				}
			);
			if ( $run <= 0 ) {
				break;
			}
			$runs[] = $run;
		}
		if ( array() !== $runs ) {
			$args = array( 'runs' => implode( ',', $runs ) );
		} else {
			$args = array(
				'sel'        => 1,
				'preview'    => 1,
				'mode'       => $enrol ? 'enrol' : 'unenrol',
				'orgs'       => $orgs,
				'users'      => Request::posted_ints( 'users' ),
				'courses'    => Request::posted_ints( 'courses' ),
				'categories' => Request::posted_ints( 'categories' ),
			);
		}
		AdminPost::redirect( AdminModule::page_url( AdminModule::BULK_SLUG, $args ), $result[0] );
	}

	private static function posted_tokens(): array {
		$out = array();
		foreach ( Request::posted_array( 'tokens' ) as $org => $token ) {
			if ( (int) $org > 0 && is_scalar( $token ) ) {
				$out[ (int) $org ] = substr( (string) $token, 0, 128 );
			}
		}
		return $out;
	}

	public static function query_args( BulkSelection $s, bool $enrol ): array {
		$sel = $s->to_array();
		return array_filter(
			array(
				'sel'           => 1,
				'preview'       => 1,
				'mode'          => $enrol ? 'enrol' : 'unenrol',
				'org'           => $s->org_id,
				'roles'         => $sel['wp_roles'],
				'job_roles'     => $sel['job_role_ids'],
				'locations'     => $sel['location_ids'],
				'users'         => implode( ',', $sel['user_ids'] ),
				'courses'       => $sel['course_ids'],
				'categories'    => $sel['category_ids'],
				'subcategories' => $s->subcategories ? 1 : 0,
			),
			static fn( $v ): bool => array() !== $v && '' !== $v && 0 !== $v
		);
	}
}
