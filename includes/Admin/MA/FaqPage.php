<?php

namespace RoosterLMS\Admin\MA;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\BulkOutcome;
use RoosterLMS\Admin\EditLanguage;
use RoosterLMS\Admin\MA\Tables\FaqTable;
use RoosterLMS\Admin\NameFields;
use RoosterLMS\Admin\OrgsPage;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\StateViews;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Faq\Faq;
use RoosterLMS\Faq\FaqGroup;
use RoosterLMS\Faq\FaqLinks;
use RoosterLMS\Faq\FaqService;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class FaqPage {

	public const SLUG = 'rooster-lms-faq';

	public const PAGE = 'faq';

	public const CAP = FaqService::CAP_WRITE;

	public const BULK = 'rooster_lms_w2_faqs_bulk';

	public const ACTIONS = array(
		self::BULK => 'bulk',
	);

	public const FAQ_DIALOG   = 'rooster-lms-faq-dialog';
	public const GROUP_DIALOG = 'rooster-lms-faq-group-dialog';

	public static function url( array $args = array() ): string {
		return AdminModule::page_url( self::SLUG, $args );
	}

	public function render(): void {
		if ( ! FaqService::can_write( get_current_user_id() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage FAQs.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$action = Request::action();
		if ( 'uses' === Request::key( 'action' ) ) {
			$this->render_uses();
			return;
		}
		$open = 0;
		if ( 'edit' === $action ) {
			$faq  = Services::faqs()->get( Request::int( 'faq' ) );
			$open = null === $faq ? 0 : $faq->id;
			$this->render_list( null === $faq ? 0 : $faq->group_id, null !== $faq && 0 === $faq->group_id, $open );
			return;
		}
		$this->render_list( Request::int( 'group' ), Request::flag( 'ungrouped' ), 0 );
	}

	private function render_list( int $group, bool $ungrouped, int $open ): void {
		$user   = get_current_user_id();
		$all    = FaqService::can_edit_all( $user );
		$chosen = $group > 0 ? Services::faqs()->group( $group ) : null;
		$group  = null === $chosen ? 0 : $chosen->id;
		$here   = self::url( $group > 0 ? array( 'group' => $group ) : ( $ungrouped ? array( 'ungrouped' => 1 ) : array() ) );
		$lang   = NameFields::multilingual() ? NameFields::language() : '';
		$extra  = '' !== $lang ? array( 'lang' => $lang ) : array();
		$add    = Ui::button(
			__( 'Add FAQ', 'rooster-lms' ),
			'primary',
			array(
				'type'                => 'button',
				'size'                => 'sm',
				'data-rl-ma-open'     => self::FAQ_DIALOG,
				'data-rl-ma-save'     => 'faqs',
				'data-rl-ma-method'   => 'POST',
				'data-rl-ma-extra'    => (string) wp_json_encode( (object) $extra ),
				'data-rl-ma-values'   => (string) wp_json_encode(
					array(
						'question' => '',
						'answer'   => '',
						'group_id' => (string) $group,
						'state'    => 'published',
					)
				),
				'data-rl-ma-title'    => __( 'Add FAQ', 'rooster-lms' ),
			)
		);
		if ( $all ) {
			$add .= ' ' . Ui::button(
				__( 'Add group', 'rooster-lms' ),
				'outline',
				array(
					'type'              => 'button',
					'size'              => 'sm',
					'data-rl-ma-open'   => self::GROUP_DIALOG,
					'data-rl-ma-save'   => 'faq-groups',
					'data-rl-ma-method' => 'POST',
					'data-rl-ma-extra'  => (string) wp_json_encode( (object) ( $extra + array( 'parent_id' => $group ) ) ),
					'data-rl-ma-values' => (string) wp_json_encode( array( 'name' => '' ) ),
					'data-rl-ma-title'  => __( 'Add group', 'rooster-lms' ),
				)
			);
		}
		Page::open(
			self::PAGE,
			array(
				'class'   => 'rooster-lms-ma-faq',
				'aside'   => NameFields::language_bar( $here, 'list' ),
				'actions' => $add,
				'board'   => false,
			)
		);
		echo '<div class="rooster-lms-ma-split">';
		$this->render_groups( $group, $ungrouped, $all, $extra );
		$this->render_faqs( $group, $ungrouped, null === $chosen ? '' : ( Services::faqs()->group_names( array( $chosen ), $lang )[ $chosen->id ] ?? $chosen->name ) );
		echo '</div>';
		echo wp_kses( self::faq_dialog( $lang ) . ( $all ? self::group_dialog() : '' ), Kses::admin() );
		if ( $open > 0 ) {
			echo wp_kses(
				'<button type="button" hidden data-rl-ma-autoopen="1" data-rl-ma-open="' . esc_attr( self::FAQ_DIALOG ) . '" data-rl-ma-load="' . esc_attr( 'faqs/' . $open . ( '' !== $lang ? '?lang=' . rawurlencode( $lang ) : '' ) ) . '" data-rl-ma-save="' . esc_attr( 'faqs/' . $open ) . '" data-rl-ma-method="PATCH" data-rl-ma-extra="' . esc_attr( (string) wp_json_encode( (object) $extra ) ) . '" data-rl-ma-title="' . esc_attr__( 'Edit FAQ', 'rooster-lms' ) . '"></button>',
				Kses::admin()
			);
		}
		Page::close();
	}

	private function render_groups( int $group, bool $ungrouped, bool $all, array $extra ): void {
		$archived = Request::flag( 'archived_groups' );
		$tree     = Services::faqs()->tree( $archived );
		$counts   = array();
		foreach ( Db::rows( 'SELECT group_id, COUNT(*) AS n FROM %i GROUP BY group_id', Db::table( 'faqs' ) ) as $row ) {
			$counts[ (int) $row['group_id'] ] = (int) $row['n'];
		}
		$uses  = FaqTable::uses_of( FaqLinks::KIND_GROUP, array() );
		$names = Services::faqs()->group_names( array_map( static fn( array $n ): FaqGroup => $n['group'], $tree ), (string) ( $extra['lang'] ?? '' ) );
		Card::open(
			self::PAGE,
			'groups',
			array(
				'meta' => Ui::badge( number_format_i18n( count( $tree ) ), 'secondary' ),
			)
		);
		$link = static function ( string $label, string $url, int $n, bool $current ): string {
			return '<a class="rooster-lms-ma-tree__link' . ( $current ? ' is-current' : '' ) . '" href="' . esc_url( $url ) . '"' . ( $current ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . ' <span class="rooster-lms-ma-count">' . esc_html( number_format_i18n( $n ) ) . '</span></a>';
		};
		$html  = '<ul class="rooster-lms-ma-tree rooster-lms-ma-tree--fixed">';
		$html .= '<li>' . $link( __( 'All FAQs', 'rooster-lms' ), self::url(), array_sum( $counts ), 0 === $group && ! $ungrouped ) . '</li>';
		$html .= '<li>' . $link( __( 'Without a group', 'rooster-lms' ), self::url( array( 'ungrouped' => 1 ) ), $counts[0] ?? 0, $ungrouped ) . '</li></ul>';
		if ( array() === $tree ) {
			$html .= Ui::empty_state( __( 'No FAQ groups yet', 'rooster-lms' ), __( 'Groups gather FAQs by subject; link a whole group to a course and its FAQs follow, in their order.', 'rooster-lms' ) );
		} else {
			$html .= self::tree_html( $tree, $names, $counts, $uses, $group, $all, $extra );
		}
		$html .= '<p class="rooster-lms-ma-tree__foot"><a href="' . esc_url( $archived ? self::url() : self::url( array( 'archived_groups' => 1 ) ) ) . '">' . esc_html( $archived ? __( 'Hide archived groups', 'rooster-lms' ) : __( 'Show archived groups', 'rooster-lms' ) ) . '</a></p>';
		echo wp_kses( $html, Kses::admin() );
		Card::close();
	}

	private static function tree_html( array $tree, array $names, array $counts, array $uses, int $current, bool $all, array $extra ): string {
		$children = array();
		foreach ( $tree as $node ) {
			$children[ $node['group']->parent_id ][] = $node['group'];
		}
		$walk = static function ( int $parent, int $grand ) use ( &$walk, $children, $names, $counts, $uses, $current, $all, $extra ): string {
			$list = $children[ $parent ] ?? array();
			if ( array() === $list ) {
				return '';
			}
			$html = '<ul class="rooster-lms-ma-tree"' . ( $all ? ' data-rl-ma-order="faq-groups/order" data-rl-ma-extra="' . esc_attr( (string) wp_json_encode( $extra + array( 'parent_id' => $parent ) ) ) . '"' : '' ) . '>';
			$prev = 0;
			foreach ( $list as $g ) {
				$name  = $names[ $g->id ] ?? $g->name;
				$used  = FaqTable::uses_text( $uses[ $g->id ] ?? array() );
				$html .= '<li data-rl-ma-id="' . esc_attr( (string) $g->id ) . '" data-faq-group="' . esc_attr( (string) $g->id ) . '"' . ( $g->is_active() ? '' : ' class="is-archived"' ) . '><div class="rooster-lms-ma-tree__row">';
				if ( $all ) {
					$html .= '<span class="rooster-lms-ma-handle" data-rl-ma-handle="1" aria-hidden="true"></span>';
				}
				$html .= '<a class="rooster-lms-ma-tree__link' . ( $g->id === $current ? ' is-current' : '' ) . '" href="' . esc_url( self::url( array( 'group' => $g->id ) ) ) . '"' . ( $g->id === $current ? ' aria-current="page"' : '' ) . '>' . esc_html( $name ) . ' <span class="rooster-lms-ma-count">' . esc_html( number_format_i18n( $counts[ $g->id ] ?? 0 ) ) . '</span></a>';
				if ( ! $g->is_active() ) {
					$html .= ' ' . Ui::badge( __( 'Archived', 'rooster-lms' ), 'secondary' );
				}
				if ( '' !== $used ) {
					$html .= ' <a class="rooster-lms-ma-tree__uses" href="' . esc_url( self::url( array( 'action' => 'uses', 'group' => $g->id ) ) ) . '">' . esc_html( $used ) . '</a>';
				}
				if ( $all ) {
					$html .= self::group_actions( $g, $name, $prev, $grand, $extra );
				}
				$html .= '</div>' . $walk( $g->id, $parent ) . '</li>';
				$prev  = $g->id;
			}
			return $html . '</ul>';
		};
		return $walk( 0, 0 );
	}

	private static function group_actions( FaqGroup $g, string $name, int $prev, int $grand, array $extra ): string {
		$path = 'faq-groups/' . $g->id;
		/* translators: %s: an FAQ group's name. */
		$up = sprintf( __( 'Move “%s” up', 'rooster-lms' ), $name );
		/* translators: %s: an FAQ group's name. */
		$down = sprintf( __( 'Move “%s” down', 'rooster-lms' ), $name );
		$html = '<span class="rooster-lms-ma-tree__actions">'
			. '<button type="button" class="rooster-lms-ma-move" data-rl-ma-move="up" aria-label="' . esc_attr( $up ) . '"><span aria-hidden="true">↑</span></button>'
			. '<button type="button" class="rooster-lms-ma-move" data-rl-ma-move="down" aria-label="' . esc_attr( $down ) . '"><span aria-hidden="true">↓</span></button>'
			. '<button type="button" class="button-link" data-rl-ma-open="' . esc_attr( self::GROUP_DIALOG ) . '" data-rl-ma-save="' . esc_attr( $path ) . '" data-rl-ma-method="PATCH" data-rl-ma-extra="' . esc_attr( (string) wp_json_encode( (object) $extra ) ) . '" data-rl-ma-values="' . esc_attr( (string) wp_json_encode( array( 'name' => $name ) ) ) . '" data-rl-ma-title="' . esc_attr__( 'Rename group', 'rooster-lms' ) . '">' . esc_html__( 'Rename', 'rooster-lms' ) . '</button>'
			. '<button type="button" class="button-link" data-rl-ma-open="' . esc_attr( self::GROUP_DIALOG ) . '" data-rl-ma-save="faq-groups" data-rl-ma-method="POST" data-rl-ma-extra="' . esc_attr( (string) wp_json_encode( $extra + array( 'parent_id' => $g->id ) ) ) . '" data-rl-ma-values="' . esc_attr( (string) wp_json_encode( array( 'name' => '' ) ) ) . '" data-rl-ma-title="' . esc_attr__( 'Add sub-group', 'rooster-lms' ) . '">' . esc_html__( 'Add sub-group', 'rooster-lms' ) . '</button>';
		if ( $prev > 0 ) {
			$html .= Screen::call_button( __( 'Nest under the group above', 'rooster-lms' ), $path, 'PATCH', $extra + array( 'parent_id' => $prev ) );
		}
		if ( $g->parent_id > 0 ) {
			$html .= Screen::call_button( __( 'Move one level up', 'rooster-lms' ), $path, 'PATCH', $extra + array( 'parent_id' => $grand ) );
		}
		$html .= $g->is_active()
			? Screen::call_button( __( 'Archive', 'rooster-lms' ), $path, 'PATCH', $extra + array( 'archived' => true ) )
			: Screen::call_button( __( 'Restore', 'rooster-lms' ), $path, 'PATCH', $extra + array( 'archived' => false ) );
		/* translators: %s: an FAQ group's name. */
		$html .= Screen::call_button( __( 'Delete', 'rooster-lms' ), $path, 'DELETE', $extra, sprintf( __( 'Delete the group “%s”? Its FAQs stay, without a group; its sub-groups move up one level; its links go.', 'rooster-lms' ), $name ), 'is-destructive' );
		return $html . '</span>';
	}

	private function render_faqs( int $group, bool $ungrouped, string $name ): void {
		$context = $group > 0 ? array( 'group' => $group ) : ( $ungrouped ? array( 'ungrouped' => 1 ) : array() );
		$state   = Faq::state_of( Request::key( 'faq_state' ) ) ?? 0;
		$base    = EditLanguage::keep( self::url( $context ) );
		$where   = $group > 0 ? 'group_id = %d' : ( $ungrouped ? 'group_id = %d' : '' );
		$counts  = StateViews::counts( Db::table( 'faqs' ), 'state', $where, '' !== $where ? array( $group ) : array() );
		$views = StateViews::table(
			$base,
			'faq_state',
			array(
				'all'       => array(
					'label' => __( 'All', 'rooster-lms' ),
					'count' => array_sum( $counts ),
				),
				'published' => array(
					'label' => __( 'Published', 'rooster-lms' ),
					'count' => $counts[ Faq::PUBLISHED ] ?? 0,
				),
				'draft'     => array(
					'label' => __( 'Drafts', 'rooster-lms' ),
					'count' => $counts[ Faq::DRAFT ] ?? 0,
				),
				'archived'  => array(
					'label' => __( 'Archived', 'rooster-lms' ),
					'count' => $counts[ Faq::ARCHIVED ] ?? 0,
				),
			),
			$state > 0 ? Faq::state_slug( $state ) : 'all'
		);
		$title = '' !== $name ? $name : ( $ungrouped ? __( 'FAQs without a group', 'rooster-lms' ) : '' );
		$table = ( new FaqTable() )->with_context( $context + ( $state > 0 ? array( 'state' => $state ) : array() ) )->with_views( $views );
		$extra = NameFields::multilingual() && '' !== NameFields::language() ? array( 'lang' => NameFields::language() ) : array();
		Card::open(
			self::PAGE,
			'faqs',
			array(
				'flush' => true,
				'title' => $title,
			)
		);
		$order = $table->ordered() && FaqService::can_edit_all( get_current_user_id() ) && 0 === $state;
		echo '<div class="rooster-lms-ma-sortable"' . ( $order ? ' data-rl-ma-order="faqs/order" data-rl-ma-extra="' . esc_attr( (string) wp_json_encode( $extra + array( 'group_id' => $group ) ) ) . '"' : ' data-rl-ma-noorder="1"' ) . '>';
		DataTable::display( $table );
		echo '</div>';
		Card::close();
	}

	public static function row_actions( Faq $faq, bool $editable, array $extra ): string {
		$path  = 'faqs/' . $faq->id;
		$items = array();
		$load  = $path . ( isset( $extra['lang'] ) ? '?lang=' . rawurlencode( (string) $extra['lang'] ) : '' );
		$items[] = '<button type="button" class="button-link" data-rl-ma-open="' . esc_attr( self::FAQ_DIALOG ) . '" data-rl-ma-load="' . esc_attr( $load ) . '" data-rl-ma-save="' . esc_attr( $path ) . '" data-rl-ma-method="PATCH" data-rl-ma-extra="' . esc_attr( (string) wp_json_encode( (object) $extra ) ) . '" data-rl-ma-title="' . esc_attr__( 'Edit FAQ', 'rooster-lms' ) . '">' . esc_html( $editable ? __( 'Edit answer', 'rooster-lms' ) : __( 'View answer', 'rooster-lms' ) ) . '</button>';
		if ( $editable ) {
			if ( Faq::PUBLISHED !== $faq->state ) {
				$items[] = Screen::call_button( __( 'Publish', 'rooster-lms' ), $path, 'PATCH', $extra + array( 'state' => 'published' ) );
			}
			if ( Faq::DRAFT !== $faq->state ) {
				$items[] = Screen::call_button( __( 'Make draft', 'rooster-lms' ), $path, 'PATCH', $extra + array( 'state' => 'draft' ) );
			}
			if ( Faq::ARCHIVED !== $faq->state ) {
				$items[] = Screen::call_button( __( 'Archive', 'rooster-lms' ), $path, 'PATCH', $extra + array( 'state' => 'archived' ) );
			}
			$items[] = Screen::call_button( __( 'Delete', 'rooster-lms' ), $path, 'DELETE', $extra, __( 'Delete this FAQ? Its links to courses, lessons and other pages go too. This cannot be undone.', 'rooster-lms' ), 'is-destructive' );
		}
		return '<div class="row-actions rooster-lms-row-actions rooster-lms-ma-actions">' . implode( ' <span aria-hidden="true">|</span> ', $items ) . '</div>';
	}

	public static function state_badge( int $state ): string {
		return match ( $state ) {
			Faq::PUBLISHED => Ui::badge( __( 'Published', 'rooster-lms' ), 'success' ),
			Faq::DRAFT => Ui::badge( __( 'Draft', 'rooster-lms' ), 'warning' ),
			default => Ui::badge( __( 'Archived', 'rooster-lms' ), 'secondary' ),
		};
	}

	private static function faq_dialog( string $lang ): string {
		$groups  = array( '0' => __( 'No group', 'rooster-lms' ) );
		$tree    = Services::faqs()->tree();
		$names   = Services::faqs()->group_names( array_map( static fn( array $n ): FaqGroup => $n['group'], $tree ), $lang );
		foreach ( $tree as $node ) {
			$groups[ (string) $node['group']->id ] = str_repeat( '— ', $node['depth'] ) . ( $names[ $node['group']->id ] ?? $node['group']->name );
		}
		$options = '';
		foreach ( $groups as $id => $label ) {
			$options .= '<option value="' . esc_attr( (string) $id ) . '">' . esc_html( $label ) . '</option>';
		}
		/* translators: %s: a language name, e.g. "Ελληνικά". */
		$version = '' !== $lang ? sprintf( __( 'You are editing the %s version.', 'rooster-lms' ), \RoosterLMS\I18n\Names::native_name( $lang ) ) : '';
		$body    = Ui::field( __( 'Question', 'rooster-lms' ), '<input class="' . esc_attr( Ui::input_class() ) . '" type="text" id="rooster-lms-faq-question" name="question" maxlength="' . esc_attr( (string) FaqService::QUESTION_MAX ) . '" required dir="auto" />', array( 'for' => 'rooster-lms-faq-question' ) );
		$body   .= Ui::field( __( 'Group', 'rooster-lms' ), '<select id="rooster-lms-faq-group" name="group_id" data-rl-ma-int="1">' . $options . '</select>', array( 'for' => 'rooster-lms-faq-group' ) );
		$body   .= Ui::field(
			__( 'Status', 'rooster-lms' ),
			'<select id="rooster-lms-faq-state" name="state">'
				. '<option value="published">' . esc_html__( 'Published', 'rooster-lms' ) . '</option><option value="draft">' . esc_html__( 'Draft', 'rooster-lms' ) . '</option><option value="archived">' . esc_html__( 'Archived', 'rooster-lms' ) . '</option></select>',
			array( 'for' => 'rooster-lms-faq-state' )
		);
		$answer  = Ui::kit_field(
			__( 'Answer', 'rooster-lms' ),
			'<textarea class="' . esc_attr( Ui::textarea_class() ) . '" id="rooster-lms-faq-answer" name="answer" rows="10" data-rl-ma-editor="1"' . ( '' !== $version ? ' aria-describedby="rooster-lms-faq-answer-help"' : '' ) . '></textarea>',
			array(
				'for'  => 'rooster-lms-faq-answer',
				'help' => $version,
			)
		);
		if ( null !== $answer ) {
			return Ui::dialog( self::FAQ_DIALOG, __( 'Edit FAQ', 'rooster-lms' ), Ui::kit_fields( $body . $answer ), __( 'Save', 'rooster-lms' ) );
		}
		$body .= '<div class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-faq-answer">' . esc_html__( 'Answer', 'rooster-lms' ) . '</label>'
			. '<textarea class="rooster-lms-input" id="rooster-lms-faq-answer" name="answer" rows="10" data-rl-ma-editor="1"></textarea></div>';
		if ( '' !== $version ) {
			$body .= '<p class="rooster-lms-field__help">' . esc_html( $version ) . '</p>';
		}
		return Ui::dialog( self::FAQ_DIALOG, __( 'Edit FAQ', 'rooster-lms' ), $body, __( 'Save', 'rooster-lms' ) );
	}

	private static function group_dialog(): string {
		$body = Ui::field( __( 'Name', 'rooster-lms' ), '<input class="' . esc_attr( Ui::input_class() ) . '" type="text" id="rooster-lms-faq-group-name" name="name" maxlength="190" required dir="auto" />', array( 'for' => 'rooster-lms-faq-group-name' ) );
		return Ui::dialog( self::GROUP_DIALOG, __( 'FAQ group', 'rooster-lms' ), Ui::kit_fields( $body ), __( 'Save', 'rooster-lms' ) );
	}

	private function render_uses(): void {
		$faq_id   = Request::int( 'faq' );
		$group_id = Request::int( 'group' );
		$faq      = $faq_id > 0 ? Services::faqs()->get( $faq_id ) : null;
		$group    = null === $faq && $group_id > 0 ? Services::faqs()->group( $group_id ) : null;
		$record   = null !== $faq ? $faq->question : ( null !== $group ? $group->name : __( 'Not found', 'rooster-lms' ) );
		Page::open(
			self::PAGE,
			array(
				'record' => $record,
				'back'   => self::url( null !== $faq && $faq->group_id > 0 ? array( 'group' => $faq->group_id ) : array() ),
				'pin'    => false,
			)
		);
		Card::open( self::PAGE, 'uses', array( 'pin' => false ) );
		$places = null === $faq && null === $group ? array() : Services::faq_links()->where_used( null !== $faq ? FaqLinks::KIND_FAQ : FaqLinks::KIND_GROUP, null !== $faq ? $faq->id : $group->id );
		if ( array() === $places ) {
			Card::empty_state( __( 'Not linked anywhere yet', 'rooster-lms' ), __( 'Link FAQs and groups in a course\'s or a lesson\'s FAQ section, a category, an organisation or a plan.', 'rooster-lms' ) );
			Card::close();
			Page::close();
			return;
		}
		$body = '';
		foreach ( self::places( $places ) as $place ) {
			$body .= '<tr><td>' . esc_html( $place['type'] ) . '</td><td>' . ( '' !== $place['url'] ? '<a href="' . esc_url( $place['url'] ) . '">' . esc_html( $place['title'] ) . '</a>' : esc_html( $place['title'] ) ) . '</td></tr>';
		}
		DataTable::display_bare( array( __( 'Where', 'rooster-lms' ), __( 'Name', 'rooster-lms' ) ), $body, 'rooster-lms-ma-uses', __( 'Used in', 'rooster-lms' ) );
		Card::close();
		Page::close();
	}

	public static function places( array $places ): array {
		$by = array();
		foreach ( $places as $p ) {
			$by[ $p['target'] ][] = (int) $p['target_id'];
		}
		$courses = isset( $by['course'] ) ? Services::posts()->titles( ObjectType::COURSE, $by['course'], Switcher::current() ) : array();
		$lessons = isset( $by['lesson'] ) ? Services::posts()->titles( ObjectType::UNIT, $by['lesson'], Switcher::current() ) : array();
		$plans   = isset( $by['plan'] ) ? Services::posts()->titles( ObjectType::PLAN, $by['plan'], Switcher::current() ) : array();
		$orgs    = isset( $by['org'] ) ? Services::org_repo()->names( $by['org'] ) : array();
		$out     = array();
		foreach ( $places as $p ) {
			$id    = (int) $p['target_id'];
			$entry = match ( $p['target'] ) {
				'site' => array( __( 'Site', 'rooster-lms' ), __( 'The whole site', 'rooster-lms' ), '' ),
				'course' => array( __( 'Course', 'rooster-lms' ), (string) ( $courses[ $id ]['title'] ?? '#' . $id ), (string) get_edit_post_link( (int) ( $courses[ $id ]['post_id'] ?? 0 ), 'raw' ) ),
				'lesson' => array( __( 'Lesson', 'rooster-lms' ), (string) ( $lessons[ $id ]['title'] ?? '#' . $id ), (string) get_edit_post_link( (int) ( $lessons[ $id ]['post_id'] ?? 0 ), 'raw' ) ),
				'category' => array( __( 'Category', 'rooster-lms' ), self::term_name( $id ), (string) get_edit_term_link( $id ) ),
				'org' => array( __( 'Organisation', 'rooster-lms' ), (string) ( $orgs[ $id ] ?? '#' . $id ), OrgsPage::tab_url( $id, 'details' ) ),
				/* translators: %d: an organisation unit's ID. */
				'org_unit' => array( __( 'Organisation unit', 'rooster-lms' ), sprintf( __( 'Unit #%d', 'rooster-lms' ), $id ), AdminModule::page_url( AdminModule::UNITS_SLUG ) ),
				'plan' => array( __( 'Plan', 'rooster-lms' ), (string) ( $plans[ $id ]['title'] ?? '#' . $id ), \RoosterLMS\Admin\Plans\PlansPage::edit_url( $id ) ),
				default => array( (string) $p['target'], '#' . $id, '' ),
			};
			$out[] = array(
				'type'  => $entry[0],
				'title' => $entry[1],
				'url'   => $entry[2],
			);
		}
		return $out;
	}

	private static function term_name( int $id ): string {
		$term = get_term( $id );
		return $term instanceof \WP_Term ? $term->name : '#' . $id;
	}

	public function bulk(): void {
		$request = Bulk::read( self::BULK, self::CAP );
		$outcome = new BulkOutcome();
		$actor   = AdminPost::actor();
		$faqs    = Services::faqs();
		$back    = AdminPost::back( self::url() );
		$states  = array(
			'publish'     => Faq::PUBLISHED,
			'draft'       => Faq::DRAFT,
			Bulk::ARCHIVE => Faq::ARCHIVED,
		);
		$op      = $request['op'];
		if ( ( ! isset( $states[ $op ] ) && Bulk::DELETE !== $op ) || array() === $request['ids'] ) {
			AdminPost::redirect( $back, 'nothing_changed' );
		}
		if ( Bulk::DELETE === $op ) {
			foreach ( $request['ids'] as $id ) {
				$outcome->apply( $id, static fn( int $i ) => $faqs->delete( $i, $actor ) );
			}
			$outcome->redirect( $back, 'deleted', '' );
		}
		Screen::bulk_run( $request['ids'], static fn( int $i ) => $faqs->update( $i, null, null, null, $states[ $op ], $actor ), $back );
	}
}
