<?php

namespace RoosterLMS\Admin\Persons;

use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\BulkOutcome;
use RoosterLMS\Admin\EditLanguage;
use RoosterLMS\Admin\NameFields;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Admin\StateViews;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Slug;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Persons\GroupState;
use RoosterLMS\Persons\LinkService;
use RoosterLMS\Persons\PersonCaps;
use RoosterLMS\Persons\PersonGroup;
use RoosterLMS\Persons\PersonLink;
use RoosterLMS\Persons\PersonService;
use RoosterLMS\Persons\PersonState;
use RoosterLMS\Persons\PersonTarget;
use RoosterLMS\Persons\Urls;
use RoosterLMS\Persons\Vocabulary;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\FormTie;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class GroupPage {

	private const FORM = 'rooster-lms-group-editor-form';

	private static bool $detached = false;

	public const VIEW_ARG = 'group_status';

	public const SLUG_MAX = 60;

	public const NEW_MAX = 20;

	public const SAVE    = 'rooster_lms_person_group_save';
	public const ARCHIVE = 'rooster_lms_person_group_archive';
	public const RESTORE = 'rooster_lms_person_group_restore';
	public const DELETE  = 'rooster_lms_person_group_delete';
	public const MOVE    = 'rooster_lms_person_group_move';
	public const BULK    = 'rooster_lms_person_groups_bulk';

	public const ACTIONS = array(
		self::SAVE    => 'save',
		self::ARCHIVE => 'archive',
		self::RESTORE => 'restore',
		self::DELETE  => 'delete',
		self::MOVE    => 'move',
		self::BULK    => 'bulk',
	);

	public static function edit_url( int $id, array $args = array() ): string {
		return PersonsPage::url(
			array_merge(
				array( 'tab' => 'committees' ),
				$id > 0 ? array(
					'action' => 'edit',
					'group'  => $id,
				) : array( 'action' => 'new' ),
				$args
			)
		);
	}

	public static function list_url(): string {
		return PersonsPage::url( array( 'tab' => 'committees' ) );
	}

	public static function can_add(): bool {
		return current_user_can( PersonCaps::SITE_CAP ) || array() !== self::owner_options( Names::display_language() ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
	}

	public static function render_list(): void {
		$view = GroupState::from_slug( Request::key( self::VIEW_ARG ) ) ?? GroupState::ACTIVE;
		PersonsPage::open_page(
			'committees',
			array(
				'aside'   => NameFields::language_bar( GroupState::ACTIVE === $view ? self::list_url() : add_query_arg( self::VIEW_ARG, $view->slug(), self::list_url() ), 'list' ),
				'actions' => self::can_add() ? Ui::button(
					_x( 'Add committee', 'persons', 'rooster-lms' ),
					'primary',
					array(
						'href' => EditLanguage::link( self::edit_url( 0 ) ),
						'size' => 'sm',
					)
				) : '',
			)
		);
		echo wp_kses( PersonsNotice::current(), Kses::admin() );
		$counts = self::view_counts();
		$views  = array();
		foreach ( GroupState::cases() as $state ) {
			$views[ $state->slug() ] = array(
				'label' => Lookup::group_state_label( $state ),
				'count' => $counts[ $state->value ] ?? 0,
			);
		}
		Card::open( PersonsPage::PAGE, 'committees', array( 'flush' => true ) );
		DataTable::display( ( new GroupsTable() )->with_context( array( 'state' => $view->value ) )->with_views( StateViews::table( EditLanguage::keep( self::list_url() ), self::VIEW_ARG, $views, $view->slug() ) ) );
		Card::footer();
		Card::note( _x( 'Hidden committees are left out of the Committees block\'s lists; a block that names one still shows it. Each owner\'s committees keep their own order (Move up, Move down).', 'persons', 'rooster-lms' ) );
		Card::close();
		Page::close();
	}

	public static function view_counts(): array {
		global $wpdb;
		$out = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT g.state, COUNT(*) AS n FROM %i g WHERE 1 = 1', Db::table( 'person_groups' ) )->add( GroupsTable::scope_sql() )->add( ' GROUP BY g.state' ) ) as $row ) {
			$out[ (int) $row['state'] ] = (int) $row['n'];
		}
		return $out;
	}

	public static function row_actions( PersonGroup $group, string $name, int $members ): array {
		$out    = array( RowActions::edit( EditLanguage::link( self::edit_url( $group->id ) ) ) );
		$out[]  = RowActions::action( __( 'Move up', 'rooster-lms' ), self::MOVE, $group->id, array( 'dir' => 'up' ) );
		$out[]  = RowActions::action( __( 'Move down', 'rooster-lms' ), self::MOVE, $group->id, array( 'dir' => 'down' ) );
		$out[]  = GroupState::ARCHIVED === $group->state ? RowActions::restore( self::RESTORE, $group->id ) : RowActions::archive( self::ARCHIVE, $group->id );
		$delete = RowActions::delete( self::DELETE, $group->id, $name );
		if ( $members > 0 ) {
			/* translators: 1: committee name, 2: number of memberships. */
			$delete['confirm'] = sprintf( _n( 'Delete “%1$s” and its %2$s membership? This cannot be undone. The persons stay.', 'Delete “%1$s” and its %2$s memberships? This cannot be undone. The persons stay.', $members, 'rooster-lms' ), $name, number_format_i18n( $members ) );
		}
		$out[] = $delete;
		return $out;
	}

	public static function owner_options( string $lang ): array {
		$out  = array();
		$site = current_user_can( PersonCaps::SITE_CAP ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
		if ( $site ) {
			$out['site'] = array( __( 'The site', 'rooster-lms' ), array() );
		}
		$orgs = Lookup::org_options( $lang, true );
		if ( array() !== $orgs ) {
			$out[ PersonTarget::ORG->slug() ] = array( PersonTarget::ORG->label(), $orgs );
		}
		$units = Lookup::unit_options( $lang );
		if ( array() !== $units ) {
			$out[ PersonTarget::ORG_UNIT->slug() ] = array( PersonTarget::ORG_UNIT->label(), $units );
		}
		if ( $site ) {
			$courses = Lookup::content_options( PersonTarget::COURSE, $lang );
			if ( array() !== $courses ) {
				$out[ PersonTarget::COURSE->slug() ] = array( PersonTarget::COURSE->label(), $courses );
			}
			$categories = Lookup::category_options( $lang );
			if ( array() !== $categories ) {
				$out[ PersonTarget::CATEGORY->slug() ] = array( PersonTarget::CATEGORY->label(), $categories );
			}
		}
		return $out;
	}

	public function render( int $id ): void {
		$group = $id > 0 ? Services::person_repo()->group( $id ) : null;
		if ( $id > 0 && null === $group ) {
			$back = Ui::button(
				_x( 'Back to the committees', 'persons', 'rooster-lms' ),
				'outline',
				array(
					'href' => self::list_url(),
					'size' => 'sm',
				)
			);
			PersonsPage::open_page(
				'committees',
				array(
					'record'  => _x( 'Edit committee', 'persons', 'rooster-lms' ),
					'desc'    => '',
					'actions' => $back,
				),
				false
			);
			Card::open( PersonsPage::PAGE, 'committee_missing', array( 'pin' => false ) );
			Card::empty_state( _x( 'That committee does not exist (any more).', 'persons', 'rooster-lms' ), '', $back );
			Card::close();
			Page::close();
			return;
		}
		$allowed = null === $group ? self::can_add() : current_user_can( 'rooster_lms_edit_person_group', $group->id ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- PE meta capability (Persons\PersonCaps).
		if ( ! $allowed ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to edit this committee.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$lang  = NameFields::language();
		$url   = EditLanguage::link( self::edit_url( $id ) );
		$name  = null === $group ? '' : NameFields::value( TextObject::PERSON_GROUP, $group->id, $group->name );
		$html  = null === $group ? '' : NameFields::value( TextObject::PERSON_GROUP, $group->id, $group->html, 'html' );
		$links = null === $group ? array() : Services::person_repo()->links_to( PersonTarget::COMMITTEE, array( $group->id ), null );

		$header = array(
			'aside' => NameFields::language_bar( $url ),
			'desc'  => __( 'A committee groups persons under one name, with its members in order, shown on its owner\'s pages through the Committees block.', 'rooster-lms' ),
		);
		if ( null === $group ) {
			$header['entry'] = 'new_person_group';
			$header['pin']   = false;
		} else {
			$header['record'] = '' !== $name ? $name : _x( 'Edit committee', 'persons', 'rooster-lms' );
			$header['meta']   = Ui::badge( Lookup::group_state_label( $group->state ), GroupState::ACTIVE === $group->state ? 'success' : 'secondary' );
		}
		PersonsPage::open_page( 'committees', $header, false );
		self::$detached = Page::on_board() && method_exists( '\Rooster\Admin\Board', 'band_open' );
		echo wp_kses( FormTie::with_id( AdminPost::form( self::SAVE, $id, array( 'members_expect' => LinkService::hash( $links ) ), self::FORM ), self::FORM, self::$detached ), Kses::admin() );
		echo wp_kses( NameFields::hidden(), Kses::admin() );
		if ( self::$detached ) {
			echo '</form>';
			\Rooster\Admin\Board::band_open(
				array(
					'cols' => '2:1',
					'key'  => 'committee-editor',
				)
			);
		} else {
			echo '<div class="rooster-lms-person-editor rooster-lms-group-editor" data-rl-group-editor="' . esc_attr( (string) $id ) . '"><div class="rooster-lms-person-editor__main">';
		}

		$slug    = null === $group ? '' : $group->slug;
		$follows = NameFields::edits_stored() && ( null === $group || Slug::follows( $slug, $group->name, self::SLUG_MAX, '-' ) );
		echo wp_kses( self::open( 'committee_name' ) . PersonsNotice::current() . PersonsPage::apparent_root_notice(), Kses::admin() );
		echo wp_kses( self::in_form( Fields::field( __( 'Name', 'rooster-lms' ), 'rl-group-name', '<input type="text" id="rl-group-name" name="name" value="' . esc_attr( $name ) . '" maxlength="190" class="regular-text" dir="auto" required data-rl-name="name" />' ) ), Kses::admin() );
		echo '<div class="rooster-lms-person-editor__slug" data-rl-slug-box data-rl-slug-max="' . esc_attr( (string) self::SLUG_MAX ) . '" data-rl-slug-follows="' . ( $follows ? '1' : '0' ) . '">';
		echo '<p class="rooster-lms-person-editor__address"><span>' . esc_html_x( 'Anchor on its page:', 'persons', 'rooster-lms' ) . '</span> <code dir="ltr">#<span data-rl-slug-preview>' . esc_html( $slug ) . '</span></code> <button type="button" class="button-link" data-rl-slug-edit aria-controls="rl-group-slug" aria-expanded="false">' . esc_html__( 'Edit', 'rooster-lms' ) . '</button></p>';
		echo wp_kses( self::in_form( Fields::field( __( 'Slug', 'rooster-lms' ), 'rl-group-slug', '<input type="text" id="rl-group-slug" name="slug" value="' . esc_attr( $slug ) . '" maxlength="' . esc_attr( (string) self::SLUG_MAX ) . '" class="regular-text code" dir="ltr" data-rl-slug />', '', array( 'data-rl-slug-field' => '' ) ) ), Kses::admin() ) . '</div>';
		$types = array( 0 => _x( 'No type', 'committee type', 'rooster-lms' ) ) + Lookup::vocab_options( Vocabulary::GROUP_TYPE, $lang, null !== $group && $group->type_id > 0 );
		echo wp_kses( self::in_form( Fields::field( _x( 'Committee type', 'persons', 'rooster-lms' ), 'rl-group-type', Fields::select( 'type_id', 'rl-group-type', $types, null === $group ? 0 : $group->type_id, array( 'aria-describedby' => 'rl-group-type-help' ) ), _x( 'Blocks can show every committee of a type, or the committee of a type an organisation owns (e.g. "the Scientific Committee of an academy").', 'persons', 'rooster-lms' ) ) ), Kses::admin() );
		echo wp_kses( Card::close_html(), Kses::admin() );

		echo wp_kses( self::open( 'committee_html' ), Kses::admin() );
		echo wp_kses( self::in_form( '<input type="hidden" name="html_present" value="1" />' ), Kses::admin() );
		$settings = array(
			'textarea_name' => 'html',
			'textarea_rows' => 6,
			'media_buttons' => false,
			'quicktags'     => array( 'buttons' => 'strong,em,link,ul,ol,li,close' ),
			'tinymce'       => array(
				'toolbar1' => 'bold,italic,bullist,numlist,link,unlink,undo,redo',
				'toolbar2' => '',
			),
		);
		echo '<label for="rooster_lms_group_html" class="screen-reader-text">' . esc_html__( 'Description', 'rooster-lms' ) . '</label>';
		if ( self::$detached ) {
			FormTie::editor( self::FORM, $html, 'rooster_lms_group_html', $settings );
		} else {
			wp_editor( $html, 'rooster_lms_group_html', $settings );
		}
		echo wp_kses( Ui::guidance( _x( 'Optional, shown above the members when the block asks for it.', 'persons', 'rooster-lms' ), array( 'question' => __( 'Where is it shown?', 'rooster-lms' ) ) ), Kses::admin() );
		echo wp_kses( Card::close_html(), Kses::admin() );

		echo wp_kses( self::in_form( self::members_section( $group, $links, $lang ) ), Kses::admin() );
		if ( ! self::$detached ) {
			echo '</div><div class="rooster-lms-person-editor__side">';
		}
		echo wp_kses( self::in_form( self::side( $group, $lang ) ), Kses::admin() );
		if ( self::$detached ) {
			\Rooster\Admin\Board::band_close();
			self::$detached = false;
		} else {
			echo '</div></div></form>';
		}
		Page::close();
	}

	private static function open( string $card ): string {
		$opts = array(
			'pin'   => false,
			'class' => 'rooster-lms-person-editor__section',
		);
		if ( self::$detached ) {
			$opts['col'] = in_array( $card, array( 'committee_publish', 'committee_owner', 'committee_page' ), true ) ? 2 : 1;
		}
		return Card::open_html( PersonsPage::PAGE, $card, $opts );
	}

	private static function in_form( string $html ): string {
		return self::$detached ? FormTie::tie( $html, self::FORM ) : $html;
	}

	private static function side( ?PersonGroup $group, string $lang ): string {
		$state  = null === $group ? GroupState::ACTIVE : $group->state;
		$states = array();
		foreach ( GroupState::cases() as $case ) {
			$states[ $case->slug() ] = Lookup::group_state_label( $case );
		}
		$html  = self::open( 'committee_publish' );
		$html .= Fields::field( __( 'Status', 'rooster-lms' ), 'rl-group-state', Fields::select( 'state', 'rl-group-state', $states, $state->slug() ) );
		if ( null !== $group ) {
			$actions = array_values( array_filter( self::row_actions( $group, $group->name, 0 ), static fn( array $a ): bool => in_array( $a['key'] ?? '', array( 'archive', 'restore' ), true ) ) );
			$html   .= RowActions::buttons( $actions );
		}
		$html .= Card::footer_html() . Ui::button( null === $group ? _x( 'Add committee', 'persons', 'rooster-lms' ) : _x( 'Save committee', 'persons', 'rooster-lms' ), 'primary', array( 'type' => 'submit' ) );
		$html .= Card::close_html();

		$owners = self::owner_options( $lang );
		$type   = null === $group ? Request::key( 'owner_type' ) : $group->owner_slug();
		$owner  = null === $group ? Request::int( 'owner_id' ) : $group->owner_id;
		$target = PersonTarget::from_slug( $type );
		if ( null !== $group && null !== $target && $owner > 0 && isset( $owners[ $type ][1] ) && ! self::has_option( $owners[ $type ][1], $owner ) ) {
			$owners[ $type ][1] = array( $owner => (string) ( Lookup::target_names( $target, array( $owner ), $lang )[ $owner ] ?? '#' . $owner ) ) + $owners[ $type ][1];
		}
		$html .= self::open( 'committee_owner' ) . '<div data-rl-owner>';
		if ( null !== $group && 'site' !== $type && ! isset( $owners[ $type ][1] ) ) {
			$label = Lookup::owner_labels( array( $group->id => $group ), $lang )[ $group->id ] ?? '';
			$html .= '<p>' . esc_html( $label ) . '</p>';
		} else {
			$types = array();
			foreach ( $owners as $slug => $spec ) {
				$types[ $slug ] = $spec[0];
			}
			$html .= Fields::field( __( 'Owned by', 'rooster-lms' ), 'rl-group-owner-type', Fields::select( 'owner_type', 'rl-group-owner-type', $types, '' !== $type ? $type : (string) array_key_first( $types ), array( 'data-rl-owner-type' => '' ) ) );
			foreach ( $owners as $slug => $spec ) {
				if ( 'site' === $slug ) {
					continue;
				}
				$html .= Fields::field( $spec[0], 'rl-group-owner-' . $slug, Fields::select( 'owner_id_' . $slug, 'rl-group-owner-' . $slug, array( '' => __( 'Choose…', 'rooster-lms' ) ) + $spec[1], $slug === $type ? $owner : '' ), '', array( 'data-rl-owner-picker' => $slug ) );
			}
		}
		$html .= Ui::guidance( _x( 'Blocks on the owner\'s pages can list its committees. Deleting a unit, course or category moves its committees to the site, archived.', 'persons', 'rooster-lms' ), array( 'question' => __( 'What happens to its committees?', 'rooster-lms' ) ) ) . '</div>' . Card::close_html();

		$page  = null === $group ? 0 : (int) $group->page_id;
		$pages = array( 0 => __( 'No page', 'rooster-lms' ) );
		foreach ( get_pages(
			array(
				'post_status' => 'publish',
				'number'      => Lookup::OPTIONS_MAX,
				'sort_column' => 'post_title',
			)
		) as $p ) {
			$pages[ (int) $p->ID ] = '' !== $p->post_title ? $p->post_title : __( '(no title)', 'rooster-lms' );
		}
		if ( $page > 0 && ! isset( $pages[ $page ] ) ) {
			$pages[ $page ] = get_the_title( $page );
		}
		$html .= self::open( 'committee_page' );
		$html .= Fields::field( _x( 'The page that shows it', 'persons', 'rooster-lms' ), 'rl-group-page', Fields::select( 'page_id', 'rl-group-page', $pages, $page ) );
		$url   = null === $group ? '' : Urls::committee( $group );
		if ( '' !== $url ) {
			$html .= '<p><a href="' . esc_url( $url ) . '">' . esc_html__( 'View on its page', 'rooster-lms' ) . '</a></p>';
		}
		$html .= Ui::guidance( _x( 'A committee has no address of its own: its members\' pages link to this page, at the committee\'s anchor. Put the Committees block or [rooster_lms_person_groups] on it.', 'persons', 'rooster-lms' ), array( 'question' => __( 'Where is a committee shown?', 'rooster-lms' ) ) );
		return $html . Card::close_html();
	}

	private static function has_option( array $options, int $value ): bool {
		foreach ( $options as $key => $label ) {
			if ( is_array( $label ) ? isset( $label[ $value ] ) : (int) $key === $value ) {
				return true;
			}
		}
		return false;
	}

	private static function members_section( ?PersonGroup $group, array $links, string $lang ): string {
		$html  = self::open( 'committee_members' );
		$html .= '<input type="hidden" name="members_present" value="1" />';
		$html .= TargetPersons::table( 'members', $links, $lang, true );
		if ( current_user_can( PersonCaps::SITE_CAP ) || array() !== Lookup::org_options( $lang, true ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			$html .= Fields::field( __( 'New persons', 'rooster-lms' ), 'rl-group-new', '<textarea id="rl-group-new" name="members_new" rows="2" class="large-text" dir="auto" aria-describedby="rl-group-new-help"></textarea>', __( 'Full names, one per line: each becomes a draft person (family name last) added at the end. Complete and publish them later.', 'rooster-lms' ) );
		}
		unset( $group );
		return $html . Card::close_html();
	}

	public function save(): void {
		$id    = AdminPost::verify( self::SAVE, PersonsPage::CAP );
		$group = $id > 0 ? Services::person_repo()->group( $id ) : null;
		if ( ( $id > 0 && null === $group ) || ( null !== $group && ! current_user_can( 'rooster_lms_edit_person_group', $id ) ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- PE meta capability (Persons\PersonCaps).
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$saved   = $id;
		$created = 0;
		$key     = PersonsPage::attempt(
			static function () use ( $group, &$saved, &$created ): string {
				list( $saved, $created ) = self::save_group( $group, AdminPost::actor() );
				if ( $created > 0 ) {
					return 'members_created';
				}
				return null === $group ? 'group_created' : 'group_saved';
			}
		);
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( PersonsNotice::url( EditLanguage::back( self::edit_url( $saved ) ), $key, $created ) ) );
		exit;
	}

	public static function save_group( ?PersonGroup $group, Actor $actor ): array {
		$lang = NameFields::posted_language();
		$data = self::posted_data( $group );
		if ( null === $group ) {
			if ( ! current_user_can( 'rooster_lms_create_person_group', self::owner_value( $data ), (int) ( $data['owner_id'] ?? 0 ) ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- PE meta capability (Persons\PersonCaps).
				DomainError::raise( ErrorCode::FORBIDDEN );
			}
			$saved = Services::person_groups()->create( $data, $actor, $lang );
		} else {
			$saved = Services::person_groups()->update( $group->id, $data, $actor, $lang );
		}
		$created = 0;
		if ( Request::posted_flag( 'members_present' ) ) {
			$rows = Fields::posted_target_rows( 'members' );
			foreach ( self::new_names() as $full ) {
				list( $given, $family ) = PersonService::split_name( $full );
				$person                 = Services::persons()->create(
					array(
						'given_name'  => $given,
						'family_name' => $family,
						'org_id'      => self::home_org( $saved ),
						'state'       => PersonState::DRAFT->slug(),
					),
					$actor
				);
				$rows[]                 = array(
					'person_id' => $person->id,
					'role_id'   => 0,
					'label'     => '',
					'starts_on' => null,
					'ends_on'   => null,
					'state'     => 'active',
				);
				++$created;
			}
			$current = null === $group ? array() : Services::person_repo()->links_to( PersonTarget::COMMITTEE, array( $group->id ), null );
			if ( ! Fields::same( $rows, $current, false ) ) {
				Services::person_links()->replace_for_target( PersonTarget::COMMITTEE, $saved->id, $rows, $actor, null === $group ? '' : Request::posted_text( 'members_expect', 16 ) );
			}
		}
		return array( $saved->id, $created );
	}

	private static function owner_value( array $data ): int {
		$type = PersonTarget::from_slug( (string) ( $data['owner_type'] ?? 'site' ) );
		return null === $type ? PersonTarget::SITE_OWNER : $type->value;
	}

	private static function home_org( PersonGroup $group ): int {
		if ( PersonTarget::ORG === $group->owner() ) {
			return $group->owner_id;
		}
		if ( PersonTarget::ORG_UNIT === $group->owner() ) {
			return (int) ( Services::org_unit_repo()->get( $group->owner_id )?->org_id ?? 0 );
		}
		return 0;
	}

	public static function posted_data( ?PersonGroup $group ): array {
		$data = array( 'name' => Request::posted_text( 'name', 190 ) );
		$slug = self::posted_slug( $group, $data['name'] );
		if ( null !== $slug ) {
			$data['slug'] = $slug;
		}
		$data['type_id'] = max( 0, Request::posted_int( 'type_id' ) );
		if ( Request::posted_has( 'owner_type' ) ) {
			$type               = Request::posted_key( 'owner_type' );
			$target             = PersonTarget::from_slug( $type );
			$data['owner_type'] = null === $target || ! $target->can_own() ? 'site' : $target->slug();
			$data['owner_id']   = 'site' === $data['owner_type'] ? 0 : max( 0, Request::posted_int( 'owner_id_' . $data['owner_type'] ) );
		} elseif ( null === $group ) {
			$data['owner_type'] = 'site';
			$data['owner_id']   = 0;
		}
		$data['page_id'] = max( 0, Request::posted_int( 'page_id' ) );
		if ( Request::posted_flag( 'html_present' ) ) {
			$data['html'] = Request::posted_html( 'html', 'wp_kses_post' );
		}
		$state = GroupState::from_slug( Request::posted_key( 'state' ) );
		if ( null !== $state ) {
			$data['state'] = $state->slug();
		}
		return $data;
	}

	public static function posted_slug( ?PersonGroup $group, string $name ): ?string {
		$typed   = Request::posted_text( 'slug', self::SLUG_MAX );
		$slug    = '' === $typed ? '' : Slug::clean( $typed, self::SLUG_MAX, '-' );
		$derived = '' === NameFields::posted_language() ? Slug::from_name( $name, self::SLUG_MAX, '-' ) : '';
		if ( null === $group ) {
			return '' === $slug || ( '' !== $derived && Slug::is_form_of( $slug, $derived, self::SLUG_MAX, '-' ) ) ? '' : $slug;
		}
		if ( $slug === $group->slug || ( '' !== $derived && $slug === $derived && Slug::follows( $group->slug, $group->name, self::SLUG_MAX, '-' ) ) ) {
			return null;
		}
		return $slug;
	}

	private static function new_names(): array {
		$out   = array();
		$lines = preg_split( '/\R/u', Request::posted_textarea( 'members_new', 4000 ) );
		foreach ( false === $lines ? array() : $lines as $line ) {
			$line = trim( (string) $line );
			if ( '' !== $line && count( $out ) < self::NEW_MAX ) {
				$out[] = mb_substr( $line, 0, 380 );
			}
		}
		return $out;
	}

	private static function require_group( int $id ): void {
		if ( ! current_user_can( 'rooster_lms_edit_person_group', $id ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- PE meta capability (Persons\PersonCaps).
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
	}

	public function archive(): void {
		$id = AdminPost::verify( self::ARCHIVE, PersonsPage::CAP );
		self::require_group( $id );
		$result = AdminPost::attempt(
			static function () use ( $id ): string {
				Services::person_groups()->set_state( $id, GroupState::ARCHIVED, AdminPost::actor() );
				return 'object_archived';
			}
		);
		AdminPost::redirect( AdminPost::back( self::list_url() ), $result[0] );
	}

	public function restore(): void {
		$id = AdminPost::verify( self::RESTORE, PersonsPage::CAP );
		self::require_group( $id );
		$result = AdminPost::attempt(
			static function () use ( $id ): string {
				Services::person_groups()->set_state( $id, GroupState::ACTIVE, AdminPost::actor() );
				return 'object_restored';
			}
		);
		AdminPost::redirect( AdminPost::back( self::list_url() ), $result[0] );
	}

	public function delete(): void {
		$id = AdminPost::verify( self::DELETE, PersonsPage::CAP );
		self::require_group( $id );
		$back = AdminPost::back( self::list_url() );
		if ( str_contains( $back, 'action=edit' ) ) {
			$back = self::list_url();
		}
		$result = AdminPost::attempt(
			static function () use ( $id ): string {
				Services::person_groups()->delete( $id, AdminPost::actor() );
				return 'object_deleted';
			}
		);
		AdminPost::redirect( $back, $result[0] );
	}

	public function move(): void {
		$id = AdminPost::verify( self::MOVE, PersonsPage::CAP );
		self::require_group( $id );
		$dir  = Request::posted_key( 'dir' );
		$back = AdminPost::back( self::list_url() );
		$key  = PersonsPage::attempt(
			static function () use ( $id, $dir ): string {
				return self::move_group( $id, 'up' === $dir ? -1 : 1, AdminPost::actor() ) ? 'group_ordered' : 'nothing';
			}
		);
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( PersonsNotice::url( $back, $key ) ) );
		exit;
	}

	public static function move_group( int $id, int $step, Actor $actor ): bool {
		$group = Services::person_repo()->group( $id );
		if ( null === $group ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$ids = array_map( static fn( PersonGroup $g ): int => $g->id, Services::person_repo()->groups_of( $group->owner_type, array( $group->owner_id ), GroupState::cases() ) );
		$at  = array_search( $id, $ids, true );
		$to  = false === $at ? -1 : $at + $step;
		if ( false === $at || $to < 0 || $to >= count( $ids ) ) {
			return false;
		}
		$ids[ $at ] = $ids[ $to ];
		$ids[ $to ] = $id;
		Services::person_groups()->reorder( $group->owner_type, $group->owner_id, $ids, $actor );
		return true;
	}

	public function bulk(): void {
		$request = Bulk::read( self::BULK, PersonsPage::CAP );
		$back    = AdminPost::back( self::list_url() );
		$verbs   = array(
			Bulk::ARCHIVE => 'archived',
			Bulk::RESTORE => 'restored',
			Bulk::DELETE  => 'deleted',
		);
		if ( ! isset( $verbs[ $request['op'] ] ) || array() === $request['ids'] ) {
			AdminPost::redirect( $back, 'nothing_changed' );
		}
		$actor   = AdminPost::actor();
		$service = Services::person_groups();
		$outcome = new BulkOutcome( self::BULK );
		$call    = match ( $request['op'] ) {
			Bulk::ARCHIVE => static fn( int $i ) => $service->set_state( $i, GroupState::ARCHIVED, $actor ),
			Bulk::RESTORE => static fn( int $i ) => $service->set_state( $i, GroupState::ACTIVE, $actor ),
			default => static fn( int $i ) => $service->delete( $i, $actor ),
		};
		foreach ( $request['ids'] as $id ) {
			$outcome->apply( $id, $call );
		}
		$outcome->redirect( $back, $verbs[ $request['op'] ], '' );
	}
}
