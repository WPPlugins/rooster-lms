<?php

namespace RoosterLMS\Display\Render;

use RoosterLMS\Blocks\Context;
use RoosterLMS\Core\Settings;
use RoosterLMS\Display\CoursePage;
use RoosterLMS\Display\FaqQuery;
use RoosterLMS\Display\View;
use RoosterLMS\Domain\Services;
use RoosterLMS\Faq\Faq as FaqItem;
use RoosterLMS\Faq\FaqGroup;
use RoosterLMS\Faq\FaqTarget;

defined( 'ABSPATH' ) || exit;

final class Faq {

	public const NAME = 'faq';

	public const SHORTCODE = 'rooster_lms_faq';

	public const SOURCES = array( 'course', 'lesson', 'site', 'group', 'ids' );

	public const LAYOUTS = array( 'accordion', 'list', 'sectioned' );

	public const SHORTCODE_ATTRS = array(
		'source'        => array( 'source', 'key' ),
		'course'        => array( 'coursePost', 'int' ),
		'group'         => array( 'groupId', 'int' ),
		'ids'           => array( 'faqIds', 'text' ),
		'layout'        => array( 'layout', 'key' ),
		'open_first'    => array( 'openFirst', 'bool' ),
		'heading'       => array( 'heading', 'text' ),
		'show_heading'  => array( 'showHeading', 'bool' ),
		'heading_level' => array( 'headingLevel', 'int' ),
	);

	public static function attributes( array $raw ): array {
		$ids = array();
		foreach ( preg_split( '/[\s,]+/', isset( $raw['faqIds'] ) && is_scalar( $raw['faqIds'] ) ? (string) $raw['faqIds'] : '', -1, PREG_SPLIT_NO_EMPTY ) ?: array() as $one ) {
			$n = absint( $one );
			if ( $n > 0 && ! in_array( $n, $ids, true ) && count( $ids ) < 100 ) {
				$ids[] = $n;
			}
		}
		return array(
			'source'     => View::choice( $raw, 'source', self::SOURCES ),
			'coursePost' => View::course_post( $raw ),
			'groupId'    => isset( $raw['groupId'] ) ? max( 0, (int) $raw['groupId'] ) : 0,
			'faqIds'     => implode( ',', $ids ),
			'layout'     => View::choice( $raw, 'layout', self::LAYOUTS ),
			'openFirst'  => View::flag( $raw, 'openFirst', false ),
		) + View::heading_attributes( $raw );
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$a    = self::attributes( $attributes );
		$faqs = self::faqs( $a, $block );
		if ( null === $faqs ) {
			return View::editor_empty( self::NAME, $block, __( 'The FAQ shows here: pick its source (this course, a group or chosen questions).', 'rooster-lms' ) );
		}
		if ( array() === $faqs ) {
			return View::editor_empty( self::NAME, $block, __( 'No published questions in this FAQ yet.', 'rooster-lms' ) );
		}
		$texts = Services::faqs()->texts( $faqs );
		$level = (int) $a['headingLevel'];
		if ( 'sectioned' === $a['layout'] ) {
			$body = self::sectioned( $faqs, $texts, $a, $level );
		} elseif ( 'list' === $a['layout'] ) {
			$body = self::items_list( $faqs, $texts, min( 6, $level + 1 ) );
		} else {
			$body = self::accordion( $faqs, $texts, $a['openFirst'] );
		}
		return View::section( self::NAME, $block, $a, __( 'Frequently asked questions', 'rooster-lms' ), $body, array( 'data-source' => $a['source'], 'data-layout' => $a['layout'] ) );
	}

	public static function faqs( array $a, ?\WP_Block $block ): ?array {
		$viewer = get_current_user_id();
		switch ( $a['source'] ) {
			case 'course':
				$id = Context::course_id( $a, $block );
				if ( $id <= 0 || ! Services::gate()->can_view_course( $viewer, $id )->allowed ) {
					return null;
				}
				$page = CoursePage::for( $id );
				return null === $page || 0 === $page->faq_links || $page->hides_details( $viewer ) ? array() : FaqQuery::for_target( FaqTarget::COURSE, $id );
			case 'lesson':
				$unit = self::unit_of_page( $block );
				if ( $unit <= 0 ) {
					return null;
				}
				return $viewer > 0 && Services::gate()->can_open_unit( $viewer, $unit )->allowed ? FaqQuery::for_target( FaqTarget::LESSON, $unit ) : array();
			case 'site':
				return $viewer <= 0 && Settings::get( 'private_catalogue' ) ? array() : FaqQuery::for_target( FaqTarget::SITE, 0 );
			case 'group':
				$group = $a['groupId'] > 0 ? Services::faqs()->group( (int) $a['groupId'] ) : null;
				if ( null === $group ) {
					return null;
				}
				return FaqGroup::ACTIVE === $group->state ? Services::faqs()->in_group( $group->id, FaqItem::PUBLISHED ) : array();
			case 'ids':
				$ids = array_map( 'intval', array_filter( explode( ',', (string) $a['faqIds'] ) ) );
				if ( array() === $ids ) {
					return null;
				}
				$found = Services::faqs()->get_many( $ids );
				$out   = array();
				foreach ( $ids as $id ) {
					if ( isset( $found[ $id ] ) && FaqItem::PUBLISHED === $found[ $id ]->state ) {
						$out[] = $found[ $id ];
					}
				}
				return $out;
		}
		return null;
	}

	private static function unit_of_page( ?\WP_Block $block ): int {
		$post_id = null !== $block && isset( $block->context['postId'] ) ? absint( $block->context['postId'] ) : (int) get_the_ID();
		$post    = $post_id > 0 ? get_post( $post_id ) : null;
		return $post instanceof \WP_Post && Context::is_unit_post( $post ) ? Services::courses()->resolve_unit_post( (int) $post->ID ) : 0;
	}

	private static function accordion( array $faqs, array $texts, bool $open ): string {
		$html = '';
		foreach ( $faqs as $i => $faq ) {
			$t     = $texts[ $faq->id ] ?? array(
				'question' => $faq->question,
				'answer'   => $faq->answer,
			);
			$html .= '<details class="rooster-lms-faq__item rooster-lms-acc rooster-lms-acc--lines" data-faq="' . esc_attr( (string) $faq->id ) . '"' . ( $open && 0 === $i ? ' open' : '' ) . '>'
				. '<summary class="rooster-lms-faq__question">' . esc_html( $t['question'] ) . '</summary>'
				. '<div class="rooster-lms-faq__answer">' . wp_kses_post( wpautop( $t['answer'] ) ) . '</div></details>';
		}
		\RoosterLMS\UI\Assets::enqueue_part( \RoosterLMS\UI\Assets::UI_ACCORDION );
		return '<div class="rooster-lms-faq__accordion">' . $html . '</div>';
	}

	private static function items_list( array $faqs, array $texts, int $level ): string {
		$html = '';
		foreach ( $faqs as $faq ) {
			$t     = $texts[ $faq->id ] ?? array(
				'question' => $faq->question,
				'answer'   => $faq->answer,
			);
			$html .= '<div class="rooster-lms-faq__item" data-faq="' . esc_attr( (string) $faq->id ) . '"><h' . $level . ' class="rooster-lms-faq__question">' . esc_html( $t['question'] ) . '</h' . $level . '>'
				. '<div class="rooster-lms-faq__answer">' . wp_kses_post( wpautop( $t['answer'] ) ) . '</div></div>';
		}
		return '<div class="rooster-lms-faq__list">' . $html . '</div>';
	}

	private static function sectioned( array $faqs, array $texts, array $a, int $level ): string {
		$by     = array();
		$groups = array();
		foreach ( $faqs as $faq ) {
			$by[ $faq->group_id ][] = $faq;
			$group                  = $faq->group_id > 0 ? Services::faqs()->group( $faq->group_id ) : null;
			if ( null !== $group ) {
				$groups[ $group->id ] = $group;
			}
		}
		$names = Services::faqs()->group_names( array_values( $groups ) );
		$sub   = min( 6, $level + 1 );
		$html  = '';
		$first = (bool) $a['openFirst'];
		foreach ( $by as $group_id => $list ) {
			$name  = $group_id > 0 ? (string) ( $names[ $group_id ] ?? '' ) : '';
			$name  = '' !== $name ? $name : __( 'Other questions', 'rooster-lms' );
			$html .= '<div class="rooster-lms-faq__group" data-group="' . esc_attr( (string) $group_id ) . '"><h' . $sub . ' class="rooster-lms-faq__group-title">' . esc_html( $name ) . '</h' . $sub . '>'
				. self::accordion( $list, $texts, $first ) . '</div>';
			$first = false;
		}
		return $html;
	}

	public static function shortcode( $atts = array() ): string {
		$atts = is_array( $atts ) ? $atts : array();
		if ( ! isset( $atts['source'] ) ) {
			if ( ! empty( $atts['ids'] ) ) {
				$atts['source'] = 'ids';
			} elseif ( ! empty( $atts['group'] ) ) {
				$atts['source'] = 'group';
			}
		}
		return \RoosterLMS\Display\DisplayModule::shortcode( self::NAME, self::SHORTCODE, self::SHORTCODE_ATTRS, $atts );
	}
}
