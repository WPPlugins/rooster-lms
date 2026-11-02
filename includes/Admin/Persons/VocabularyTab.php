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
use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Slug;
use RoosterLMS\Persons\PersonCaps;
use RoosterLMS\Persons\VocabItem;
use RoosterLMS\Persons\VocabState;
use RoosterLMS\Persons\Vocabulary;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class VocabularyTab {

	public const VIEW_ARG = 'vocab_status';

	public const SAVE    = 'rooster_lms_person_vocab_save';
	public const ARCHIVE = 'rooster_lms_person_vocab_archive';
	public const RESTORE = 'rooster_lms_person_vocab_restore';
	public const DELETE  = 'rooster_lms_person_vocab_delete';
	public const MOVE    = 'rooster_lms_person_vocab_move';
	public const BULK    = 'rooster_lms_person_vocab_bulk';

	public const ACTIONS = array(
		self::SAVE    => 'save',
		self::ARCHIVE => 'archive',
		self::RESTORE => 'restore',
		self::DELETE  => 'delete',
		self::MOVE    => 'move',
		self::BULK    => 'bulk',
	);

	private const TABLES = array(
		'group_type' => PersonGroupTypesTable::class,
		'role'       => PersonRolesTable::class,
		'tag'        => PersonTagsTable::class,
	);

	public static function url( Vocabulary $vocabulary, array $args = array() ): string {
		return PersonsPage::url( array_merge( array( 'tab' => PersonsPage::tab_of( $vocabulary ) ), $args ) );
	}

	public static function edit_url( Vocabulary $vocabulary, int $id ): string {
		return self::url(
			$vocabulary,
			array(
				'action' => 'edit',
				'item'   => $id,
			)
		);
	}

	private static function vocabulary(): Vocabulary {
		$slug       = Request::posted_has( 'vocab' ) ? Request::posted_key( 'vocab' ) : Request::key( 'vocab' );
		$vocabulary = Vocabulary::from_route( str_replace( '_', '-', $slug ) );
		if ( null === $vocabulary ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 400 ) );
		}
		return $vocabulary;
	}

	private static function help( Vocabulary $vocabulary ): string {
		return match ( $vocabulary ) {
			Vocabulary::ROLE => __( 'The roles a person can have on a committee, an organisation, a unit or a course (Chair, Member, Lecturer…). Their order is the order of "order by role" in the blocks. A role gives no rights.', 'rooster-lms' ),
			Vocabulary::TAG => __( 'The fields of expertise shown on persons\' cards and pages, and offered as a filter of the Persons block.', 'rooster-lms' ),
			Vocabulary::GROUP_TYPE => __( 'The kinds of committees (Scientific committee, Organising committee, Board, Faculty…): a block can show every committee of a type, or the committee of a type an organisation owns.', 'rooster-lms' ),
		};
	}

	public static function render( Vocabulary $vocabulary ): void {
		if ( ! current_user_can( PersonCaps::SITE_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$tab  = PersonsPage::tab_of( $vocabulary );
		$item = 'edit' === Request::key( 'action' ) ? ( Services::person_vocabularies()->get_many( $vocabulary, array( Request::int( 'item' ) ) )[ Request::int( 'item' ) ] ?? null ) : null;
		$list = 'archived' === Request::key( self::VIEW_ARG ) ? self::url( $vocabulary, array( self::VIEW_ARG => 'archived' ) ) : self::url( $vocabulary );
		if ( null !== $item ) {
			PersonsPage::open_page(
				$tab,
				array(
					'record'  => NameFields::value( $vocabulary->text_object(), $item->id, $item->name ),
					'desc'    => '',
					'aside'   => NameFields::language_bar( self::edit_url( $vocabulary, $item->id ) ),
					'actions' => Ui::button(
						__( 'Back to the list', 'rooster-lms' ),
						'outline',
						array(
							'href' => EditLanguage::link( self::url( $vocabulary ) ),
							'size' => 'sm',
						)
					),
				),
				false
			);
			self::render_edit( $vocabulary, $item, $tab );
			Page::close();
			return;
		}
		PersonsPage::open_page( $tab, array( 'aside' => NameFields::language_bar( $list, 'list' ) ) );
		Card::open( PersonsPage::PAGE, $tab . '_add' );
		echo wp_kses( PersonsNotice::current(), Kses::admin() );
		echo wp_kses( AdminPost::form( self::SAVE, 0, array( 'vocab' => $vocabulary->route() ), 'rooster-lms-vocab-add' ), Kses::admin() );
		echo wp_kses( NameFields::hidden(), Kses::admin() );
		if ( Ui::kit_markup() ) {
			echo wp_kses(
				'<div class="rooster-admin-filters rooster-lms-vocab-add__field">'
				. \Rooster\Admin\Ui::filter( __( 'Add new', 'rooster-lms' ), '<input type="text" class="rooster-admin-input" id="rl-vocab-name" name="name" maxlength="190" dir="auto" required />', 'rl-vocab-name' )
				. '<div class="rooster-admin-filters__actions">' . Ui::button( __( 'Add', 'rooster-lms' ), 'primary', array( 'type' => 'submit' ) ) . '</div></div>',
				Kses::admin()
			);
		} else {
			echo '<p class="rooster-lms-field rooster-lms-vocab-add__field"><label for="rl-vocab-name">' . esc_html__( 'Add new', 'rooster-lms' ) . '</label> <input type="text" id="rl-vocab-name" name="name" maxlength="190" class="regular-text" dir="auto" required /> ';
			echo wp_kses( Ui::button( __( 'Add', 'rooster-lms' ), 'primary', array( 'type' => 'submit' ) ), Kses::admin() ) . '</p>';
		}
		echo '</form>';
		Card::close();
		$archived = 'archived' === Request::key( self::VIEW_ARG );
		$counts   = StateViews::counts( Db::table( $vocabulary->table() ) );
		$views    = StateViews::table(
			EditLanguage::keep( self::url( $vocabulary ) ),
			self::VIEW_ARG,
			array(
				'active'   => array(
					'label' => __( 'Active', 'rooster-lms' ),
					'count' => $counts[ VocabState::ACTIVE->value ] ?? 0,
				),
				'archived' => array(
					'label' => __( 'Archived', 'rooster-lms' ),
					'count' => $counts[ VocabState::ARCHIVED->value ] ?? 0,
				),
			),
			$archived ? 'archived' : 'active'
		);
		$class    = self::TABLES[ $vocabulary->value ];
		Card::open( PersonsPage::PAGE, $tab . '_list', array( 'flush' => true ) );
		DataTable::display( ( new $class() )->with_context( $archived ? array( 'archived' => 1 ) : array() )->with_views( $views ) );
		Card::footer();
		Card::note( self::help( $vocabulary ) . ' ' . __( 'Archived items are no longer offered; persons and committees that have them still show them. An item in use cannot be deleted.', 'rooster-lms' ) );
		Card::close();
		Page::close();
	}

	private static function render_edit( Vocabulary $vocabulary, VocabItem $item, string $tab ): void {
		$name = NameFields::value( $vocabulary->text_object(), $item->id, $item->name );
		Card::open( PersonsPage::PAGE, $tab . '_edit', array( 'pin' => false ) );
		echo wp_kses( PersonsNotice::current(), Kses::admin() );
		echo wp_kses( str_replace( '<form ', '<form id="rl-vocab-form" ', AdminPost::form( self::SAVE, $item->id, array( 'vocab' => $vocabulary->route() ) ) ), Kses::admin() );
		echo wp_kses( NameFields::hidden(), Kses::admin() );
		echo wp_kses(
			Card::rows_html(
				array(
					Field::row( __( 'Name', 'rooster-lms' ), '<input type="text" id="rl-vocab-name" name="name" value="' . esc_attr( $name ) . '" maxlength="190" class="regular-text" dir="auto" required />', '', array( 'for' => 'rl-vocab-name' ) ),
					Field::row( __( 'Slug', 'rooster-lms' ), '<input type="text" id="rl-vocab-slug" name="slug" value="' . esc_attr( $item->slug ) . '" maxlength="' . esc_attr( (string) Vocabulary::SLUG_MAX ) . '" class="regular-text code" dir="ltr" />' . NameFields::shared_note(), '', array( 'for' => 'rl-vocab-slug' ) ),
				)
			),
			Kses::admin()
		);
		echo '</form>';
		Card::footer();
		echo wp_kses(
			Ui::button(
				__( 'Save', 'rooster-lms' ),
				'primary',
				array(
					'type' => 'submit',
					'name' => 'submit',
					'form' => 'rl-vocab-form',
				)
			),
			Kses::admin()
		);
		Card::close();
	}

	public static function row_actions( Vocabulary $vocabulary, VocabItem $item, string $name, bool $first, bool $last ): array {
		$args = array( 'vocab' => $vocabulary->route() );
		$out  = array( RowActions::edit( EditLanguage::link( self::edit_url( $vocabulary, $item->id ) ) ) );
		if ( VocabState::ACTIVE === $item->state ) {
			if ( ! $first ) {
				$out[] = RowActions::action( __( 'Move up', 'rooster-lms' ), self::MOVE, $item->id, $args + array( 'dir' => 'up' ) );
			}
			if ( ! $last ) {
				$out[] = RowActions::action( __( 'Move down', 'rooster-lms' ), self::MOVE, $item->id, $args + array( 'dir' => 'down' ) );
			}
			$out[] = RowActions::archive( self::ARCHIVE, $item->id, $args );
		} else {
			$out[] = RowActions::restore( self::RESTORE, $item->id, $args );
		}
		$out[] = RowActions::delete( self::DELETE, $item->id, $name, $args );
		return $out;
	}

	public function save(): void {
		$id         = AdminPost::verify( self::SAVE, PersonCaps::SITE_CAP );
		$vocabulary = self::vocabulary();
		$key        = PersonsPage::attempt(
			static function () use ( $id, $vocabulary ): string {
				return self::save_item( $vocabulary, $id, AdminPost::actor() );
			}
		);
		$url        = $id > 0 && ! in_array( $key, array( 'vocab_saved' ), true ) ? self::edit_url( $vocabulary, $id ) : self::url( $vocabulary );
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( PersonsNotice::url( EditLanguage::back( $url ), $key ) ) );
		exit;
	}

	public static function save_item( Vocabulary $vocabulary, int $id, Actor $actor ): string {
		$name = Request::posted_text( 'name', 190 );
		$lang = NameFields::posted_language();
		if ( '' === $name ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'name' ) );
		}
		$service = Services::person_vocabularies();
		if ( $id <= 0 ) {
			$service->create( $vocabulary, $name, $actor, '', $lang );
			return 'vocab_created';
		}
		$patch = array( 'name' => $name );
		if ( Request::posted_has( 'slug' ) ) {
			$item = $service->get_many( $vocabulary, array( $id ) )[ $id ] ?? null;
			$slug = Slug::clean( Request::posted_text( 'slug', Vocabulary::SLUG_MAX ), Vocabulary::SLUG_MAX, '-' );
			if ( null !== $item && '' !== $slug && $slug !== $item->slug ) {
				$patch['slug'] = $slug;
			}
		}
		$service->update( $vocabulary, $id, $patch, $actor, $lang );
		return 'vocab_saved';
	}

	public function archive(): void {
		$id         = AdminPost::verify( self::ARCHIVE, PersonCaps::SITE_CAP );
		$vocabulary = self::vocabulary();
		$result     = AdminPost::attempt(
			static function () use ( $vocabulary, $id ): string {
				Services::person_vocabularies()->update( $vocabulary, $id, array( 'state' => VocabState::ARCHIVED->slug() ), AdminPost::actor() );
				return 'object_archived';
			}
		);
		AdminPost::redirect( AdminPost::back( self::url( $vocabulary ) ), $result[0] );
	}

	public function restore(): void {
		$id         = AdminPost::verify( self::RESTORE, PersonCaps::SITE_CAP );
		$vocabulary = self::vocabulary();
		$result     = AdminPost::attempt(
			static function () use ( $vocabulary, $id ): string {
				Services::person_vocabularies()->update( $vocabulary, $id, array( 'state' => VocabState::ACTIVE->slug() ), AdminPost::actor() );
				return 'object_restored';
			}
		);
		AdminPost::redirect( AdminPost::back( self::url( $vocabulary ) ), $result[0] );
	}

	public function delete(): void {
		$id         = AdminPost::verify( self::DELETE, PersonCaps::SITE_CAP );
		$vocabulary = self::vocabulary();
		$back       = AdminPost::back( self::url( $vocabulary ) );
		try {
			Services::person_vocabularies()->delete( $vocabulary, $id, AdminPost::actor() );
			$key = 'object_deleted';
		} catch ( DomainError $e ) {
			$key = AdminPost::in_use( $e, RowActions::url( self::ARCHIVE, $id, array( 'vocab' => $vocabulary->route() ) ) );
		} catch ( DbError $e ) {
			unset( $e );
			$key = ErrorCode::DB->value;
		}
		AdminPost::redirect( $back, $key );
	}

	public function move(): void {
		$id         = AdminPost::verify( self::MOVE, PersonCaps::SITE_CAP );
		$vocabulary = self::vocabulary();
		$step       = 'up' === Request::posted_key( 'dir' ) ? -1 : 1;
		$key        = PersonsPage::attempt(
			static function () use ( $vocabulary, $id, $step ): string {
				return self::move_item( $vocabulary, $id, $step, AdminPost::actor() ) ? 'vocab_ordered' : 'nothing';
			}
		);
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( PersonsNotice::url( AdminPost::back( self::url( $vocabulary ) ), $key ) ) );
		exit;
	}

	public static function move_item( Vocabulary $vocabulary, int $id, int $step, Actor $actor ): bool {
		$ids = array_map( static fn( VocabItem $i ): int => $i->id, Services::person_vocabularies()->all( $vocabulary ) );
		$at  = array_search( $id, $ids, true );
		$to  = false === $at ? -1 : $at + $step;
		if ( false === $at || $to < 0 || $to >= count( $ids ) ) {
			return false;
		}
		$ids[ $at ] = $ids[ $to ];
		$ids[ $to ] = $id;
		Services::person_vocabularies()->reorder( $vocabulary, $ids, $actor );
		return true;
	}

	public function bulk(): void {
		$request    = Bulk::read( self::BULK, PersonCaps::SITE_CAP );
		$vocabulary = self::vocabulary();
		$back       = AdminPost::back( self::url( $vocabulary ) );
		$verbs      = array(
			Bulk::ARCHIVE => 'archived',
			Bulk::RESTORE => 'restored',
			Bulk::DELETE  => 'deleted',
		);
		if ( ! isset( $verbs[ $request['op'] ] ) || array() === $request['ids'] ) {
			AdminPost::redirect( $back, 'nothing_changed' );
		}
		$actor   = AdminPost::actor();
		$service = Services::person_vocabularies();
		$outcome = new BulkOutcome( self::BULK );
		$call    = match ( $request['op'] ) {
			Bulk::ARCHIVE => static fn( int $i ) => $service->update( $vocabulary, $i, array( 'state' => VocabState::ARCHIVED->slug() ), $actor ),
			Bulk::RESTORE => static fn( int $i ) => $service->update( $vocabulary, $i, array( 'state' => VocabState::ACTIVE->slug() ), $actor ),
			default => static fn( int $i ) => $service->delete( $vocabulary, $i, $actor ),
		};
		foreach ( $request['ids'] as $id ) {
			$outcome->apply( $id, $call );
		}
		$outcome->redirect( $back, $verbs[ $request['op'] ], '' );
	}
}
