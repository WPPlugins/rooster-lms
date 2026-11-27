<?php

namespace RoosterLMS\Learn;

use RoosterLMS\Blocks\Context;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Community\CourseFacts;
use RoosterLMS\Community\Discussions;
use RoosterLMS\Content\Item;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\I18n\Format;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class QaView {

	public const NAME = 'lesson-qa';

	public const SHORTCODE = 'rooster_lms_lesson_qa';

	public const PAGE_SIZE = 10;

	private static array $staff = array();

	private static array $panels = array();

	public static function attributes( array $attributes ): array {
		return array( 'lessonPost' => isset( $attributes['lessonPost'] ) ? max( 0, (int) $attributes['lessonPost'] ) : 0 );
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$item_id = Context::item_id( self::attributes( $attributes ), $block );
		LessonExtras::rendered( self::NAME, $item_id );
		$user = get_current_user_id();
		if ( $item_id <= 0 || $user <= 0 ) {
			return '';
		}
		$raw   = $block instanceof \WP_Block ? (array) ( $block->parsed_block['attrs'] ?? array() ) : $attributes;
		$panel = ! empty( $raw['panel'] ) || self::panel_by_setting( $raw, $item_id );
		return $panel ? self::panel( $item_id, $block ) : self::shell( $item_id, $block );
	}

	private static function panel_by_setting( array $attributes, int $item_id ): bool {
		return ! isset( $attributes['panel'] ) && 'end' !== \RoosterLMS\Community\CommunitySettings::get( 'qa_place' ) && ! is_admin() && ! wp_is_json_request() && self::own_page( $item_id );
	}

	private static function own_page( int $item_id ): bool {
		if ( $item_id <= 0 ) {
			return false;
		}
		if ( \RoosterLMS\Routing\RouteContext::item_id() > 0 ) {
			return \RoosterLMS\Routing\RouteContext::item_id() === $item_id;
		}
		$queried = is_singular() ? get_queried_object() : null;
		return $queried instanceof \WP_Post && Context::is_unit_post( $queried ) && Context::item_id( array( 'lessonPost' => (int) $queried->ID ), null ) === $item_id;
	}

	public static function deferred( $deferred, $block = array() ) {
		if ( ! is_array( $block ) || 'rooster-lms/' . self::NAME !== ( $block['blockName'] ?? '' ) ) {
			return $deferred;
		}
		$attributes = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		return ! empty( $attributes['panel'] ) || self::panel_by_setting( $attributes, Context::item_id( self::attributes( $attributes ), null ) ) ? false : $deferred;
	}

	public static function panel( int $item_id, ?\WP_Block $block ): string {
		if ( isset( self::$panels[ $item_id ] ) ) {
			return '';
		}
		self::$panels[ $item_id ] = true;
		$id                       = 'rl-qa-panel-' . $item_id;
		$place                    = 'corner' === \RoosterLMS\Community\CommunitySettings::get( 'qa_place' ) ? 'corner' : 'side';
		return '<div class="rooster-lms rooster-lms-qa-panel rooster-lms-qa-panel--' . $place . '" data-rl-qa-panel' . Markup::ui_attr( 'lesson-qa/panel' ) . '>'
			. '<button type="button" class="rooster-lms-qa-panel__open" aria-haspopup="dialog" aria-expanded="false" aria-controls="' . esc_attr( $id ) . '" data-rl-qa-open>'
			. '<span class="rooster-lms-qa-panel__icon" aria-hidden="true">' . self::icon() . '</span><span class="rooster-lms-qa-panel__label">' . esc_html__( 'Questions and answers', 'rooster-lms' ) . '</span>'
			. '<span class="rooster-lms-qa-panel__count" data-rl-qa-count hidden></span></button>'
			. '<div class="rooster-lms-qa-panel__backdrop" data-rl-qa-close hidden></div>'
			. '<div class="rooster-lms-qa-panel__drawer" id="' . esc_attr( $id ) . '" role="dialog" aria-modal="true" aria-label="' . esc_attr__( 'Questions and answers', 'rooster-lms' ) . '" tabindex="-1" hidden>'
			. '<button type="button" class="rooster-lms-qa-panel__close" data-rl-qa-close>' . \RoosterLMS\Elementor\CourseSearch::icon( 'close' ) . '<span class="screen-reader-text">' . esc_html__( 'Close', 'rooster-lms' ) . '</span></button>'
			. self::shell( $item_id, $block ) . '</div></div>';
	}

	private static function icon(): string {
		if ( function_exists( 'rooster_icon' ) && \RoosterLMS\UI\Theme::declares( 'C11' ) ) {
			$icon = (string) rooster_icon(
				'circle-question-mark',
				array(
					'width'  => 20,
					'height' => 20,
				)
			);
			if ( '' !== $icon ) {
				return $icon;
			}
		}
		return '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><path d="M12 17h.01"/></svg>';
	}

	public static function shell( int $item_id, ?\WP_Block $block ): string {
		Front::enqueue( self::NAME );
		$config = Front::config(
			array(
				'item' => $item_id,
				'i18n' => self::texts(),
			)
		);
		$prefix = 'rl-qa-' . $item_id;
		return '<section ' . Markup::wrapper( self::NAME, $block, array( 'data-rl-qa' => (string) wp_json_encode( $config ), 'aria-labelledby' => $prefix . '-h', 'aria-busy' => 'true' ) ) . '>'
			. '<h2 class="rooster-lms-lesson-qa__heading" id="' . esc_attr( $prefix . '-h' ) . '">' . esc_html__( 'Questions and answers', 'rooster-lms' ) . '</h2>'
			. '<div data-rl-qa-body><p class="rooster-lms-lesson-qa__loading">' . esc_html__( 'Loading…', 'rooster-lms' ) . '</p></div>'
			. '<span class="screen-reader-text" aria-live="polite" data-rl-qa-say></span></section>';
	}

	public static function may_read( int $user, Item $item ): bool {
		if ( ! CourseFacts::is_member( $user, $item->course_id ) ) {
			return false;
		}
		return 1 !== CourseFacts::qa_mode( $item->course_id ) || CourseFacts::is_staff( $user, $item->course_id );
	}

	public static function tab( Item $item, int $user, ?array $page = null ): string {
		$mode   = CourseFacts::qa_mode( $item->course_id );
		$staff  = CourseFacts::is_staff( $user, $item->course_id );
		$page   = $page ?? self::page( $item, $user, 1 );
		$prefix = 'rl-qa-' . $item->id;
		$asks   = 1 !== $mode && ( $staff || Discussions::LED !== $mode );
		$meta   = array(
			'course' => $item->course_id,
			'unit'   => $item->unit_id,
			'item'   => $item->id,
			'staff'  => $staff,
			'held'   => ! $staff && in_array( Discussions::hold_mode( $mode ), array( 3, 4 ), true ),
		);
		$tabs  = '<div class="rooster-lms-lesson-qa__tabs" role="tablist" aria-label="' . esc_attr__( 'Questions and answers', 'rooster-lms' ) . '">'
			. '<button type="button" role="tab" id="' . esc_attr( $prefix . '-t1' ) . '" aria-controls="' . esc_attr( $prefix . '-list' ) . '" aria-selected="true" data-rl-qa-tab="list">'
			. esc_html__( 'Questions', 'rooster-lms' ) . ' <span class="rooster-lms-tabs__count" data-rl-qa-total>' . esc_html( Format::number( $page['total'] ) ) . '</span></button>'
			. ( $asks ? '<button type="button" role="tab" id="' . esc_attr( $prefix . '-t2' ) . '" aria-controls="' . esc_attr( $prefix . '-ask' ) . '" aria-selected="false" tabindex="-1" data-rl-qa-tab="ask">' . esc_html__( 'Ask a question', 'rooster-lms' ) . '</button>' : '' )
			. '</div>';
		$list  = '<div role="tabpanel" id="' . esc_attr( $prefix . '-list' ) . '" aria-labelledby="' . esc_attr( $prefix . '-t1' ) . '" class="rooster-lms-lesson-qa__panel" data-rl-qa-panel="list">'
			. ( 1 === $mode ? Ui::notice( __( 'Q&A is switched off for this course: learners do not see these posts and cannot write.', 'rooster-lms' ), 'warning' ) : '' )
			. ( Discussions::LED === $mode && ! $staff ? '<p class="rooster-lms-lesson-qa__note">' . esc_html__( 'The course staff start the questions here; you can reply to them.', 'rooster-lms' ) . '</p>' : '' )
			. '<div data-rl-qa-list>' . $page['html'] . '</div></div>';
		$ask   = ! $asks ? '' : '<div role="tabpanel" id="' . esc_attr( $prefix . '-ask' ) . '" aria-labelledby="' . esc_attr( $prefix . '-t2' ) . '" class="rooster-lms-lesson-qa__panel" data-rl-qa-panel="ask" hidden>'
			. self::form( $prefix . '-new', 0, __( 'Your question', 'rooster-lms' ), __( 'Post question', 'rooster-lms' ), ! $staff && ( 3 === $mode || 4 === $mode ), ! $staff && CourseFacts::qa_private( $item->course_id ) ) . '</div>';
		return '<div hidden data-rl-qa-meta="' . esc_attr( (string) wp_json_encode( $meta ) ) . '"></div>' . $tabs . $list . $ask;
	}

	public static function page( Item $item, int $user, int $page ): array {
		$out   = Services::discussions()->questions( $user, $item->course_id, $item->unit_id, max( 1, $page ), self::PAGE_SIZE );
		$total = (int) $out['total'];
		$pages = max( 1, (int) ceil( $total / self::PAGE_SIZE ) );
		if ( array() === $out['items'] ) {
			$led = Discussions::LED === CourseFacts::qa_mode( $item->course_id ) && ! CourseFacts::is_staff( $user, $item->course_id );
			return array(
				'html'  => Ui::empty_state( __( 'No questions yet', 'rooster-lms' ), $led ? __( 'The course staff have not started a question about this lesson yet.', 'rooster-lms' ) : __( 'Ask the first question about this lesson.', 'rooster-lms' ) ),
				'total' => $total,
				'pages' => $pages,
			);
		}
		$staff = self::staff_ids( $item->course_id, $out['items'] );
		$html  = '<ol class="rooster-lms-lesson-qa__list">';
		foreach ( $out['items'] as $q ) {
			$html .= '<li>' . self::post( $q, $user, $staff, $item->course_id ) . '</li>';
		}
		$html .= '</ol>';
		if ( $pages > 1 ) {
			$page  = max( 1, min( $pages, $page ) );
			$html .= '<nav class="rooster-lms-pager rooster-lms-lesson-qa__pager" aria-label="' . esc_attr__( 'Pages of questions', 'rooster-lms' ) . '">'
				. Ui::button( __( 'Previous', 'rooster-lms' ), 'outline', array( 'size' => 'sm', 'data-rl-qa-page' => (string) ( $page - 1 ), 'disabled' => $page <= 1 ) )
				/* translators: 1: page number, 2: number of pages. */
				. ' <span>' . esc_html( sprintf( __( 'Page %1$s of %2$s', 'rooster-lms' ), Format::number( $page ), Format::number( $pages ) ) ) . '</span> '
				. Ui::button( __( 'Next', 'rooster-lms' ), 'outline', array( 'size' => 'sm', 'data-rl-qa-page' => (string) ( $page + 1 ), 'disabled' => $page >= $pages ) )
				. '</nav>';
		}
		return array(
			'html'  => $html,
			'total' => $total,
			'pages' => $pages,
		);
	}

	public static function thread( int $user, int $id ): string {
		$thread = Services::discussions()->thread( $user, $id );
		if ( null === $thread ) {
			return '';
		}
		$course  = (int) $thread['question']['course_id'];
		$replies = $thread['replies'];
		usort(
			$replies,
			static fn( array $a, array $b ): int => array( $a['is_answer'] ? 0 : 1, $a['created_at'], $a['id'] ) <=> array( $b['is_answer'] ? 0 : 1, $b['created_at'], $b['id'] )
		);
		$staff = self::staff_ids( $course, array_merge( array( $thread['question'] ), $replies ) );
		$html  = '<ol class="rooster-lms-lesson-qa__replies" aria-label="' . esc_attr__( 'Replies', 'rooster-lms' ) . '">';
		foreach ( $replies as $r ) {
			$html .= '<li>' . self::post( $r, $user, $staff, $course ) . '</li>';
		}
		$html .= '</ol>';
		if ( array() === $replies ) {
			$html = '<p class="rooster-lms-lesson-qa__none">' . esc_html__( 'No replies yet.', 'rooster-lms' ) . '</p>';
		}
		$mode   = CourseFacts::qa_mode( $course );
		$is_mgr = CourseFacts::is_staff( $user, $course );
		if ( 1 !== $mode && 'visible' === $thread['question']['state'] ) {
			$held  = ! $is_mgr && ! $thread['question']['private'] && in_array( Discussions::hold_mode( $mode ), array( 3, 4 ), true );
			$html .= self::form( 'rl-qa-reply-' . (int) $thread['question']['id'], (int) $thread['question']['id'], __( 'Your reply', 'rooster-lms' ), __( 'Post reply', 'rooster-lms' ), $held );
		}
		return $html;
	}

	public static function post( array $p, int $user, array $staff, int $course ): string {
		$question = 0 === (int) $p['parent_id'];
		$manager  = CourseFacts::is_staff( $user, $course );
		$badges   = '';
		if ( isset( $staff[ (int) $p['user_id'] ] ) ) {
			$badges .= Ui::badge( __( 'Staff', 'rooster-lms' ), 'primary sm' );
		}
		if ( $question && $p['pinned'] ) {
			$badges .= Ui::badge( __( 'Pinned', 'rooster-lms' ), 'info sm' );
		}
		if ( $question && ! empty( $p['private'] ) ) {
			$badges .= Ui::badge( __( 'Private', 'rooster-lms' ), 'secondary sm' );
		}
		if ( ! $question && $p['is_answer'] ) {
			$badges .= Ui::badge( __( 'Answer', 'rooster-lms' ), 'success sm' );
		}
		if ( 'pending' === $p['state'] ) {
			$badges .= Ui::badge( $p['own'] ? __( 'Waiting for approval', 'rooster-lms' ) : __( 'Held for approval', 'rooster-lms' ), 'warning sm' );
		} elseif ( 'hidden' === $p['state'] ) {
			$badges .= Ui::badge( __( 'Hidden', 'rooster-lms' ), 'secondary sm' );
		}
		$author  = '' !== (string) $p['author'] ? (string) $p['author'] : __( 'Former member', 'rooster-lms' );
		$id      = (int) $p['id'];
		$actions = '';
		if ( $question ) {
			/* translators: %s: number of replies. */
			$label    = sprintf( _n( '%s reply', '%s replies', (int) $p['reply_count'], 'rooster-lms' ), Format::number( (int) $p['reply_count'] ) );
			$actions .= Ui::button(
				$label,
				'ghost',
				array(
					'size'               => 'sm',
					'aria-expanded'      => 'false',
					'aria-controls'      => 'rl-qa-thread-' . $id,
					'data-rl-qa-replies' => (string) $id,
				)
			);
		}
		$editable = ( $p['own'] && in_array( $p['state'], array( 'visible', 'pending' ), true ) ) || $manager;
		if ( $editable ) {
			$actions .= Ui::button( __( 'Edit', 'rooster-lms' ), 'ghost', array( 'size' => 'sm', 'data-rl-qa-edit' => (string) $id ) );
		}
		if ( $p['own'] || $manager ) {
			$actions .= Ui::button( __( 'Delete', 'rooster-lms' ), 'ghost', array( 'size' => 'sm', 'data-rl-qa-delete' => (string) $id ) );
		}
		if ( $manager ) {
			if ( 'pending' === $p['state'] || 'hidden' === $p['state'] ) {
				$actions .= Ui::button( __( 'Approve', 'rooster-lms' ), 'outline', array( 'size' => 'sm', 'data-rl-qa-set' => $id . ':state:visible' ) );
			}
			if ( 'visible' === $p['state'] ) {
				$actions .= Ui::button( __( 'Hide', 'rooster-lms' ), 'ghost', array( 'size' => 'sm', 'data-rl-qa-set' => $id . ':state:hidden' ) );
			}
			if ( $question ) {
				$actions .= Ui::button( $p['pinned'] ? __( 'Unpin', 'rooster-lms' ) : __( 'Pin', 'rooster-lms' ), 'ghost', array( 'size' => 'sm', 'data-rl-qa-set' => $id . ':pinned:' . ( $p['pinned'] ? '0' : '1' ) ) );
			} else {
				$actions .= Ui::button( $p['is_answer'] ? __( 'Not the answer', 'rooster-lms' ) : __( 'Mark as the answer', 'rooster-lms' ), 'ghost', array( 'size' => 'sm', 'data-rl-qa-set' => $id . ':is_answer:' . ( $p['is_answer'] ? '0' : '1' ) ) );
			}
		}
		$time = Format::date( (string) $p['created_at'] );
		$body = wp_kses( (string) $p['body'], Discussions::KSES_TAGS );
		$html = '<article class="rooster-lms-lesson-qa__post' . ( $question ? ' is-question' : ' is-reply' ) . ( $p['is_answer'] ? ' is-answer' : '' ) . ( $p['pinned'] ? ' is-pinned' : '' ) . '" data-rl-qa-post="' . esc_attr( (string) $id ) . '" data-state="' . esc_attr( (string) $p['state'] ) . '"' . \RoosterLMS\UI\States::state_beside( (string) $p['state'] ) . '>'
			. '<header class="rooster-lms-lesson-qa__meta"><span class="rooster-lms-lesson-qa__author">' . esc_html( $author ) . '</span> ' . $badges
			. ' <time datetime="' . esc_attr( gmdate( 'c', (int) strtotime( (string) $p['created_at'] . ' UTC' ) ) ) . '">' . esc_html( $time ) . '</time></header>'
			. '<div class="rooster-lms-lesson-qa__body" data-rl-qa-body>' . $body . '</div>'
			. ( $editable ? '<textarea hidden data-rl-qa-raw>' . esc_textarea( (string) $p['body'] ) . '</textarea>' : '' )
			. ( '' !== $actions ? '<div class="rooster-lms-lesson-qa__actions">' . $actions . '</div>' : '' );
		if ( $question ) {
			$html .= '<div class="rooster-lms-lesson-qa__thread" id="rl-qa-thread-' . esc_attr( (string) $id ) . '" data-rl-qa-thread hidden></div>';
		}
		return $html . '</article>';
	}

	private static function form( string $id, int $parent, string $label, string $submit, bool $held, bool $offer = false ): string {
		return '<form class="rooster-lms-lesson-qa__form" data-rl-qa-form="' . esc_attr( (string) $parent ) . '" novalidate>'
			. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>'
			. '<textarea class="rooster-lms-textarea" id="' . esc_attr( $id ) . '" name="body" rows="4" maxlength="' . esc_attr( (string) Discussions::MAX_BODY ) . '" required></textarea></p>'
			. ( $offer ? '<p class="rooster-lms-field rooster-lms-lesson-qa__private">' . Ui::check( '<input type="checkbox" name="private" value="1" />', esc_html__( 'Only the course staff see this question', 'rooster-lms' ) ) . '</p>' : '' )
			. ( $held ? '<p class="rooster-lms-field__help">' . esc_html__( 'The course staff approve posts before other learners see them.', 'rooster-lms' ) . ( $offer ? ' ' . esc_html__( 'A private question needs no approval.', 'rooster-lms' ) : '' ) . '</p>' : '' )
			. '<p class="rooster-lms-lesson-qa__submit">' . Ui::button( $submit, 'primary', array( 'type' => 'submit', 'size' => 'sm' ) ) . '</p>'
			. '<p class="rooster-lms-message" role="alert" data-rl-qa-msg></p></form>';
	}

	public static function staff_ids( int $course, array $posts ): array {
		if ( ! isset( self::$staff[ $course ] ) ) {
			$ids  = array_fill_keys( array_keys( Services::course_staff()->for_course( $course ) ), true );
			$home = (int) ( CourseFacts::course( $course )['home_post_id'] ?? 0 );
			$auth = $home > 0 ? (int) get_post_field( 'post_author', $home ) : 0;
			if ( $auth > 0 ) {
				$ids[ $auth ] = true;
			}
			self::$staff[ $course ] = $ids;
		}
		$out = self::$staff[ $course ];
		foreach ( $posts as $p ) {
			$u = (int) ( $p['user_id'] ?? 0 );
			if ( $u > 0 && ! isset( $out[ $u ] ) && ( Users::can( $u, 'manage_options' ) || Users::can( $u, 'rooster_lms_manage_orgs' ) ) ) {
				$out[ $u ] = true;
			}
		}
		return $out;
	}

	public static function forget(): void {
		self::$staff  = array();
		self::$panels = array();
	}

	public static function texts(): array {
		return array(
			'posted'   => __( 'Your post is published.', 'rooster-lms' ),
			'pending'  => __( 'Thank you. Your post is waiting for approval by the course staff.', 'rooster-lms' ),
			'private'  => __( 'Your question is sent. Only you and the course staff can read it.', 'rooster-lms' ),
			'edited'   => __( 'Your changes are saved.', 'rooster-lms' ),
			'reheld'   => __( 'Your changes are saved. The course staff check edited posts again before others see them.', 'rooster-lms' ),
			'confirm'  => __( 'Delete this post?', 'rooster-lms' ),
			'delete'   => __( 'Delete', 'rooster-lms' ),
			'deleted'  => __( 'The post is deleted.', 'rooster-lms' ),
			'empty'    => __( 'Write something first.', 'rooster-lms' ),
			'failed'   => __( 'Something went wrong. Please try again.', 'rooster-lms' ),
			'save'     => __( 'Save', 'rooster-lms' ),
			'cancel'   => __( 'Cancel', 'rooster-lms' ),
			'editHelp' => __( 'The course staff check edited posts again before others see them.', 'rooster-lms' ),
			'loading'  => __( 'Loading…', 'rooster-lms' ),
		);
	}
}
