<?php

namespace RoosterLMS\Admin\Persons;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\BulkOutcome;
use RoosterLMS\Admin\EditLanguage;
use RoosterLMS\Admin\NameFields;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Admin\StateViews;
use RoosterLMS\Admin\Tables\PersonsTable;
use RoosterLMS\Data\DbError;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\Persons\ApparentRoot;
use RoosterLMS\Persons\Person;
use RoosterLMS\Persons\PersonCaps;
use RoosterLMS\Persons\PersonLink;
use RoosterLMS\Persons\PersonsModule;
use RoosterLMS\Persons\PersonState;
use RoosterLMS\Persons\PersonTarget;
use RoosterLMS\Persons\Urls;
use RoosterLMS\Persons\Vocabulary;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class PersonsPage {

	public const SLUG = PersonsModule::ADMIN_SLUG;

	public const PAGE = 'persons';

	public const FROM_POSTS = 'from_posts';

	public const CAP = 'rooster_lms_pick_persons';

	public const VIEW_ARG = 'person_status';

	public const TABS = array( 'persons', 'committees', 'types', 'roles', 'specialities' );

	public const ARCHIVE          = 'rooster_lms_person_archive';
	public const RESTORE          = 'rooster_lms_person_restore';
	public const DELETE           = 'rooster_lms_person_delete';
	public const BULK             = 'rooster_lms_persons_bulk';
	public const ADD_TO_COMMITTEE = 'rooster_lms_persons_add_committee';
	public const ADD_TAG          = 'rooster_lms_persons_add_tag';

	public const BULK_PUBLISH   = 'publish';
	public const BULK_DRAFT     = 'draft';
	public const BULK_COMMITTEE = 'add_committee';
	public const BULK_TAG       = 'add_tag';

	public const ACTIONS = array(
		self::ARCHIVE          => 'archive',
		self::RESTORE          => 'restore',
		self::DELETE           => 'delete',
		self::BULK             => 'bulk',
		self::ADD_TO_COMMITTEE => 'add_to_committee',
		self::ADD_TAG          => 'add_tag',
	);

	public static function url( array $args = array() ): string {
		return AdminModule::page_url( self::SLUG, $args );
	}

	public static function edit_url( int $person_id ): string {
		return self::url(
			$person_id > 0 ? array(
				'action' => 'edit',
				'person' => $person_id,
			) : array( 'action' => 'new' )
		);
	}

	public static function tab(): string {
		$tab = Request::key( 'tab' );
		if ( ! in_array( $tab, self::TABS, true ) ) {
			return 'persons';
		}
		if ( in_array( $tab, array( 'types', 'roles', 'specialities' ), true ) && ! current_user_can( PersonCaps::SITE_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			return 'persons';
		}
		return $tab;
	}

	public static function vocabulary_of( string $tab ): ?Vocabulary {
		return match ( $tab ) {
			'types' => Vocabulary::GROUP_TYPE,
			'roles' => Vocabulary::ROLE,
			'specialities' => Vocabulary::TAG,
			default => null,
		};
	}

	public static function tab_of( Vocabulary $vocabulary ): string {
		return match ( $vocabulary ) {
			Vocabulary::GROUP_TYPE => 'types',
			Vocabulary::ROLE => 'roles',
			Vocabulary::TAG => 'specialities',
		};
	}

	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- PE meta capability (Persons\PersonCaps).
			wp_die( esc_html__( 'Sorry, you are not allowed to manage persons.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$tab    = self::tab();
		$action = Request::key( 'action' );
		if ( 'persons' === $tab && in_array( $action, array( 'new', 'edit' ), true ) ) {
			( new PersonPage() )->render( 'edit' === $action ? Request::int( 'person' ) : 0 );
		} elseif ( 'persons' === $tab && in_array( $action, array( self::BULK_COMMITTEE, self::BULK_TAG ), true ) ) {
			self::render_bulk_form( $action, Request::ints( 'ids' ) );
		} elseif ( 'committees' === $tab && in_array( $action, array( 'new', 'edit' ), true ) ) {
			( new GroupPage() )->render( 'edit' === $action ? Request::int( 'group' ) : 0 );
		} elseif ( 'committees' === $tab ) {
			GroupPage::render_list();
		} elseif ( null !== self::vocabulary_of( $tab ) ) {
			VocabularyTab::render( self::vocabulary_of( $tab ) );
		} elseif ( self::FROM_POSTS === $tab && current_user_can( \RoosterLMS\Admin\AdminModule::IMPORT_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			self::open_page( self::FROM_POSTS, array( 'class' => 'rooster-lms-import rooster-lms-persons-import' ), false );
			( new \RoosterLMS\Import\Posts\PersonsPage() )->cards();
			Page::close();
		} else {
			self::render_list();
		}
	}

	public static function tabs(): array {
		$labels = array(
			'persons'      => _x( 'Persons', 'post type general name', 'rooster-lms' ),
			'committees'   => _x( 'Committees', 'persons', 'rooster-lms' ),
			'types'        => __( 'Committee types', 'rooster-lms' ),
			'roles'        => __( 'Person roles', 'rooster-lms' ),
			'specialities' => __( 'Specialities', 'rooster-lms' ),
		);
		if ( ! current_user_can( PersonCaps::SITE_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			unset( $labels['types'], $labels['roles'], $labels['specialities'] );
		}
		if ( current_user_can( \RoosterLMS\Admin\AdminModule::IMPORT_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			$labels[ self::FROM_POSTS ] = __( 'Persons from posts', 'rooster-lms' );
		}
		return $labels;
	}

	public static function open_page( string $tab, array $opts = array(), bool $tab_pin = true ): void {
		Page::open( self::PAGE, $opts + array( 'class' => 'rooster-lms-persons-admin' ) );
		\RoosterLMS\UI\Admin\Tabs::strip(
			self::PAGE,
			self::tabs(),
			$tab,
			array(
				'label' => __( 'Persons sections', 'rooster-lms' ),
				'url'   => static fn( string $key ): string => EditLanguage::link( self::url( 'persons' === $key ? array() : array( 'tab' => $key ) ) ),
				'pin'   => $tab_pin,
			)
		);
	}

	public static function apparent_root_notice(): string {
		$node = ApparentRoot::node();
		if ( null === $node ) {
			return '';
		}
		$type = 'unit' === ( $node['kind'] ?? '' ) ? PersonTarget::ORG_UNIT : PersonTarget::ORG;
		$name = (string) ( Lookup::target_names( $type, array( (int) ( $node['id'] ?? 0 ) ), Names::display_language() )[ (int) ( $node['id'] ?? 0 ) ] ?? '' );
		/* translators: %s: name of the organisation or unit the site shows as its top. */
		$text = sprintf( __( 'This site shows “%s” as its top. Free texts (headlines, committee names and descriptions, labels) are shown as written: do not name organisations above it.', 'rooster-lms' ), $name );
		return Ui::notice( $text, 'info' );
	}

	public static function can_add_person(): bool {
		return current_user_can( PersonCaps::SITE_CAP ) || array() !== Lookup::org_options( Names::display_language(), true ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
	}

	private static function render_list(): void {
		$view = Request::key( self::VIEW_ARG );
		$view = in_array( $view, array( 'draft', 'archived', 'noconsent' ), true ) ? $view : 'published';
		self::open_page(
			'persons',
			array(
				'aside'   => NameFields::language_bar( self::url( 'published' === $view ? array() : array( self::VIEW_ARG => $view ) ), 'list' ),
				'actions' => self::can_add_person() ? Ui::button(
					__( 'Add person', 'rooster-lms' ),
					'primary',
					array(
						'href' => EditLanguage::link( self::edit_url( 0 ) ),
						'size' => 'sm',
					)
				) : '',
			)
		);
		echo wp_kses( PersonsNotice::current(), Kses::admin() );
		$counts = PersonsTable::view_counts();
		$views  = StateViews::table(
			EditLanguage::keep( self::url() ),
			self::VIEW_ARG,
			array(
				'published' => array(
					'label' => __( 'Published', 'rooster-lms' ),
					'count' => $counts[ PersonState::PUBLISHED->value ] ?? 0,
				),
				'draft'     => array(
					'label' => __( 'Draft', 'rooster-lms' ),
					'count' => $counts[ PersonState::DRAFT->value ] ?? 0,
				),
				'archived'  => array(
					'label' => __( 'Archived', 'rooster-lms' ),
					'count' => $counts[ PersonState::ARCHIVED->value ] ?? 0,
				),
				'noconsent' => array(
					'label' => __( 'No consent', 'rooster-lms' ),
					'count' => $counts['noconsent'] ?? 0,
				),
			),
			$view
		);
		Card::open( self::PAGE, 'list', array( 'flush' => true ) );
		DataTable::display( ( new PersonsTable() )->with_context( PersonsTable::context_of( $view ) )->with_views( $views ) );
		Card::close();
		Page::close();
	}

	public static function row_actions( Person $person, string $name ): array {
		$out = array( RowActions::edit( EditLanguage::link( self::edit_url( $person->id ) ) ) );
		if ( $person->is_published() && $person->has_page() ) {
			$out[] = RowActions::link( __( 'View page', 'rooster-lms' ), Urls::profile( $person->slug ), false, 'view' );
		}
		$out[] = PersonState::ARCHIVED === $person->state ? RowActions::restore( self::RESTORE, $person->id ) : RowActions::archive( self::ARCHIVE, $person->id );
		$out[] = RowActions::delete( self::DELETE, $person->id, $name );
		return $out;
	}

	private static function require_person( int $person_id ): void {
		if ( ! current_user_can( 'rooster_lms_edit_person', $person_id ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- PE meta capability (Persons\PersonCaps).
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
	}

	public function archive(): void {
		$id = AdminPost::verify( self::ARCHIVE, self::CAP );
		self::require_person( $id );
		$result = AdminPost::attempt(
			static function () use ( $id ): string {
				Services::persons()->set_state( $id, PersonState::ARCHIVED, AdminPost::actor() );
				return 'object_archived';
			}
		);
		AdminPost::redirect( AdminPost::back( self::url() ), $result[0] );
	}

	public function restore(): void {
		$id = AdminPost::verify( self::RESTORE, self::CAP );
		self::require_person( $id );
		$result = AdminPost::attempt(
			static function () use ( $id ): string {
				Services::persons()->set_state( $id, PersonState::DRAFT, AdminPost::actor() );
				return 'object_restored';
			}
		);
		AdminPost::redirect( AdminPost::back( self::url() ), $result[0] );
	}

	public function delete(): void {
		$id = AdminPost::verify( self::DELETE, self::CAP );
		self::require_person( $id );
		$back = AdminPost::back( self::url() );
		if ( str_contains( $back, 'action=edit' ) ) {
			$back = self::url();
		}
		$result = AdminPost::attempt(
			static function () use ( $id ): string {
				Services::persons()->delete( $id, AdminPost::actor() );
				return 'object_deleted';
			}
		);
		AdminPost::redirect( $back, $result[0] );
	}

	public function bulk(): void {
		$request = Bulk::read( self::BULK, self::CAP );
		$back    = AdminPost::back( self::url() );
		$ids     = $request['ids'];
		if ( array() === $ids ) {
			AdminPost::redirect( $back, 'nothing_changed' );
		}
		$op = $request['op'];
		if ( in_array( $op, array( self::BULK_COMMITTEE, self::BULK_TAG ), true ) ) {
			$to = self::url(
				array(
					'action' => $op,
					'ids'    => implode( ',', $ids ),
				)
			);
			wp_safe_redirect( \RoosterLMS\Admin\View::sign( $to ) );
			exit;
		}
		$actor   = AdminPost::actor();
		$persons = Services::persons();
		if ( in_array( $op, array( self::BULK_PUBLISH, self::BULK_DRAFT ), true ) ) {
			$state = self::BULK_PUBLISH === $op ? PersonState::PUBLISHED : PersonState::DRAFT;
			$done  = 0;
			$left  = 0;
			foreach ( $ids as $id ) {
				try {
					$persons->set_state( $id, $state, $actor );
					++$done;
				} catch ( DomainError | DbError $e ) {
					unset( $e );
					++$left;
				}
			}
			$key = 0 === $done ? 'nothing' : ( $left > 0 ? 'partly' : ( self::BULK_PUBLISH === $op ? 'persons_published' : 'persons_drafted' ) );
			wp_safe_redirect( \RoosterLMS\Admin\View::sign( PersonsNotice::url( $back, $key, $left > 0 ? $left : $done ) ) );
			exit;
		}
		$verbs = array(
			Bulk::ARCHIVE => 'archived',
			Bulk::RESTORE => 'restored',
			Bulk::DELETE  => 'deleted',
		);
		if ( ! isset( $verbs[ $op ] ) ) {
			AdminPost::redirect( $back, 'nothing_changed' );
		}
		$outcome = new BulkOutcome( self::BULK );
		$call    = match ( $op ) {
			Bulk::ARCHIVE => static fn( int $i ) => $persons->set_state( $i, PersonState::ARCHIVED, $actor ),
			Bulk::RESTORE => static fn( int $i ) => $persons->set_state( $i, PersonState::DRAFT, $actor ),
			default => static fn( int $i ) => $persons->delete( $i, $actor ),
		};
		foreach ( $ids as $id ) {
			$outcome->apply( $id, $call );
		}
		$outcome->redirect( $back, $verbs[ $op ], '' );
	}

	private static function render_bulk_form( string $op, array $ids ): void {
		$lang    = NameFields::language();
		$persons = Services::person_repo()->get_many( array_slice( $ids, 0, Bulk::MAX ) );
		PersonCaps::prime( array_keys( $persons ) );
		$persons = array_filter( $persons, static fn( Person $p ): bool => current_user_can( 'rooster_lms_edit_person', $p->id ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- PE meta capability (Persons\PersonCaps).
		$title   = self::BULK_COMMITTEE === $op ? _x( 'Add to committee', 'persons', 'rooster-lms' ) : __( 'Add speciality', 'rooster-lms' );
		$card    = self::BULK_COMMITTEE === $op ? 'bulk_committee' : 'bulk_tag';
		$back    = Ui::button(
			__( 'Back to the persons', 'rooster-lms' ),
			'outline',
			array(
				'href' => self::url(),
				'size' => 'sm',
			)
		);
		self::open_page( 'persons', array( 'actions' => $back ), false );
		if ( array() === $persons ) {
			Card::open( self::PAGE, $card, array( 'pin' => false ) );
			Card::empty_state( __( 'None of the selected persons can be changed by you.', 'rooster-lms' ), '', $back );
			Card::close();
			Page::close();
			return;
		}
		$names  = Lookup::person_names( $persons, $lang );
		$action = self::BULK_COMMITTEE === $op ? self::ADD_TO_COMMITTEE : self::ADD_TAG;
		echo wp_kses( AdminPost::form( $action, 0, array( 'ids' => implode( ',', array_keys( $persons ) ) ) ), Kses::admin() );
		Card::open( self::PAGE, $card, array( 'pin' => false ) );
		echo wp_kses(
			class_exists( '\Rooster\Admin\Ui' ) ? \Rooster\Admin\Ui::facts(
				array(
					array(
						'label' => __( 'Persons', 'rooster-lms' ),
						'value' => implode( ', ', $names ),
					),
				)
			) : Card::desc_html( __( 'Persons:', 'rooster-lms' ) . ' ' . implode( ', ', $names ) ),
			Kses::admin()
		);
		$rows = array();
		if ( self::BULK_COMMITTEE === $op ) {
			$select = '<select id="rl-bulk-committee" name="committee" required><option value="">' . esc_html__( 'Choose…', 'rooster-lms' ) . '</option>';
			foreach ( Lookup::committee_options( $lang ) as $owner => $groups ) {
				$select .= '<optgroup label="' . esc_attr( $owner ) . '">';
				foreach ( $groups as $gid => $gname ) {
					$select .= '<option value="' . esc_attr( (string) $gid ) . '">' . esc_html( $gname ) . '</option>';
				}
				$select .= '</optgroup>';
			}
			$rows[] = \RoosterLMS\UI\Admin\Field::row( _x( 'Committee', 'persons', 'rooster-lms' ), $select . '</select>', '', array( 'for' => 'rl-bulk-committee' ) );
			$select = '<select id="rl-bulk-role" name="role"><option value="0">' . esc_html__( 'No role', 'rooster-lms' ) . '</option>';
			foreach ( Lookup::vocab_options( Vocabulary::ROLE, $lang ) as $rid => $rname ) {
				$select .= '<option value="' . esc_attr( (string) $rid ) . '">' . esc_html( $rname ) . '</option>';
			}
			$rows[] = \RoosterLMS\UI\Admin\Field::row( _x( 'Role', 'person role', 'rooster-lms' ), $select . '</select>', '', array( 'for' => 'rl-bulk-role' ) );
			$rows[] = \RoosterLMS\UI\Admin\Field::row( __( 'From', 'rooster-lms' ), '<input type="date" id="rl-bulk-from" name="starts_on" />', __( 'Optional: when the membership starts.', 'rooster-lms' ), array( 'for' => 'rl-bulk-from' ) );
		} else {
			$select = '<select id="rl-bulk-tag" name="tag"><option value="0">' . esc_html__( 'Choose…', 'rooster-lms' ) . '</option>';
			foreach ( Lookup::vocab_options( Vocabulary::TAG, $lang ) as $tid => $tname ) {
				$select .= '<option value="' . esc_attr( (string) $tid ) . '">' . esc_html( $tname ) . '</option>';
			}
			$rows[] = \RoosterLMS\UI\Admin\Field::row( __( 'Speciality', 'rooster-lms' ), $select . '</select>', '', array( 'for' => 'rl-bulk-tag' ) );
			if ( current_user_can( PersonCaps::SITE_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
				$rows[] = \RoosterLMS\UI\Admin\Field::row( __( 'New speciality', 'rooster-lms' ), '<input type="text" id="rl-bulk-new-tag" name="new_tag" maxlength="190" class="regular-text" />', __( 'Typed here, it is created and added instead of the speciality chosen above.', 'rooster-lms' ), array( 'for' => 'rl-bulk-new-tag' ) );
			}
		}
		Card::rows( $rows );
		Card::footer();
		echo wp_kses(
			Ui::button(
				$title,
				'primary',
				array(
					'type' => 'submit',
					'name' => 'submit',
				)
			) . ' ' . Ui::button( __( 'Cancel', 'rooster-lms' ), 'secondary', array( 'href' => self::url() ) ),
			Kses::admin()
		);
		Card::close();
		echo '</form>';
		Page::close();
	}

	public function add_to_committee(): void {
		AdminPost::verify( self::ADD_TO_COMMITTEE, self::CAP );
		$ids       = array_values( array_filter( array_map( 'intval', explode( ',', Request::posted_text( 'ids', 4000 ) ) ) ) );
		$committee = Request::posted_int( 'committee' );
		$fields    = array(
			'role_id'   => max( 0, Request::posted_int( 'role' ) ),
			'starts_on' => PersonLink::date( Request::posted_text( 'starts_on', 10 ) ),
		);
		$actor     = AdminPost::actor();
		$done      = 0;
		$left      = 0;
		$error     = '';
		foreach ( array_slice( $ids, 0, Bulk::MAX ) as $id ) {
			if ( ! current_user_can( 'rooster_lms_edit_person', $id ) && ! PersonCaps::pickable( get_current_user_id(), $id ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- PE meta capability (Persons\PersonCaps).
				++$left;
				continue;
			}
			try {
				Services::person_links()->add( $id, PersonTarget::COMMITTEE, $committee, $fields, $actor );
				++$done;
			} catch ( DomainError $e ) {
				$error = PersonsNotice::of_error( $e );
				++$left;
			} catch ( DbError $e ) {
				unset( $e );
				$error = ErrorCode::DB->value;
				++$left;
			}
		}
		$key = $done > 0 ? ( $left > 0 ? 'partly' : 'persons_linked' ) : ( '' !== $error ? $error : 'nothing' );
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( PersonsNotice::url( self::url(), $key, $left > 0 && $done > 0 ? $left : $done ) ) );
		exit;
	}

	public function add_tag(): void {
		AdminPost::verify( self::ADD_TAG, self::CAP );
		$ids   = array_values( array_filter( array_map( 'intval', explode( ',', Request::posted_text( 'ids', 4000 ) ) ) ) );
		$actor = AdminPost::actor();
		$tag   = Request::posted_int( 'tag' );
		$new   = Request::posted_text( 'new_tag', 190 );
		$done  = 0;
		$left  = 0;
		try {
			if ( '' !== $new ) {
				$tag = Services::person_vocabularies()->create( Vocabulary::TAG, $new, $actor, '', NameFields::posted_language() )->id;
			}
		} catch ( DomainError $e ) {
			wp_safe_redirect( \RoosterLMS\Admin\View::sign( PersonsNotice::url( self::url(), PersonsNotice::of_error( $e ) ) ) );
			exit;
		}
		if ( $tag <= 0 ) {
			wp_safe_redirect( \RoosterLMS\Admin\View::sign( PersonsNotice::url( self::url(), 'nothing' ) ) );
			exit;
		}
		$ids  = array_slice( $ids, 0, Bulk::MAX );
		$tags = Services::person_repo()->tags_of( $ids );
		foreach ( $ids as $id ) {
			$current = $tags[ $id ] ?? array();
			if ( in_array( $tag, $current, true ) ) {
				++$done;
				continue;
			}
			try {
				$current[] = $tag;
				Services::persons()->update( $id, array( 'tags' => $current ), $actor );
				++$done;
			} catch ( DomainError | DbError $e ) {
				unset( $e );
				++$left;
			}
		}
		$key = $done > 0 ? ( $left > 0 ? 'partly' : 'persons_tagged' ) : 'nothing';
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( PersonsNotice::url( self::url(), $key, $left > 0 && $done > 0 ? $left : $done ) ) );
		exit;
	}

	public static function attempt( callable $work ): string {
		try {
			return (string) Transaction::run( $work );
		} catch ( DomainError $e ) {
			return PersonsNotice::of_error( $e );
		} catch ( DbError $e ) {
			unset( $e );
			return ErrorCode::DB->value;
		}
	}
}
