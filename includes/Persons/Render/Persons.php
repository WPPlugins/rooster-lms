<?php

namespace RoosterLMS\Persons\Render;

use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Persons\Cache;
use RoosterLMS\Persons\FrontHooks;

defined( 'ABSPATH' ) || exit;

final class Persons {

	public const NAME = 'persons';

	public const SHORTCODE = 'rooster_lms_persons';

	public static function attributes( array $attributes ): array {
		$a = Attributes::normalize( self::NAME, $attributes );
		if ( 'board' === $a['layout'] ) {
			$a = array_merge(
				$a,
				array(
					'showPhoto'        => false,
					'showRole'         => true,
					'showHeadline'     => false,
					'showSummary'      => false,
					'showLinks'        => false,
					'showSpecialities' => false,
					'showOrganisation' => false,
					'showCommittees'   => false,
					'showCourses'      => false,
					'detailsOnHover'   => false,
					'readMoreText'     => '',
					'linkPhoto'        => false,
				)
			);
		}
		return $a;
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$a = self::attributes( $attributes );
		FrontHooks::enqueue_style();
		if ( 'carousel' === $a['layout'] ) {
			\RoosterLMS\UI\Assets::enqueue_front();
			\RoosterLMS\UI\Assets::enqueue_part( \RoosterLMS\UI\Assets::UI_CAROUSEL );
		}
		if ( ! empty( $a['detailsOnHover'] ) ) {
			\RoosterLMS\UI\Assets::enqueue_tip();
		}
		$q       = new Query();
		$preview = Presentation::is_editor_preview();
		$page    = (int) $a['perPage'] > 0 ? max( 1, Request::int( 'rl_page' ) ) : 1;
		$context = 'context' === Query::source( $a, self::NAME ) ? $q->context_targets( $block, ! empty( $a['withCategories'] ) ) : null;
		$key     = Cache::key(
			self::NAME,
			$a + array(
				'@raw'     => md5( (string) wp_json_encode( $attributes ) ),
				'@page'    => $page,
				'@context' => null === $context ? '' : implode( ',', array_map( static fn( array $r ): string => $r[0]->value . ':' . $r[1], $context ) ),
				'@wrap'    => null !== $block && \WP_Block_Supports::$block_to_render ? 1 : 0,
			),
			$q->lang
		);
		$cached  = $preview ? null : Cache::get( $key );
		if ( is_string( $cached ) ) {
			return Sections::finish( $cached );
		}
		$html = self::build( $a, $attributes, $block, $q, $page, $preview );
		if ( ! $preview ) {
			Cache::set( $key, $html );
		}
		return Sections::finish( $html );
	}

	private static function build( array $a, array $attributes, ?\WP_Block $block, Query $q, int $page, bool $preview ): string {
		$entries = $q->persons_block( $a, $block );
		$total   = count( $entries );
		if ( 0 === $total ) {
			if ( '' === $a['emptyText'] ) {
				return $preview ? '<div ' . self::wrapper( $a, $attributes, $block ) . '>' . Presentation::editor_notice( __( 'No persons match these settings yet.', 'rooster-lms' ) ) . '</div>' : '';
			}
			return '<div ' . self::wrapper( $a, $attributes, $block ) . '>' . self::title( $a ) . '<p class="rooster-lms-persons__empty">' . esc_html( $a['emptyText'] ) . '</p></div>';
		}
		$carousel = 'carousel' === $a['layout'];
		if ( $carousel ) {
			$a['groupBy']    = 'none';
			$a['showFormer'] = 'section' === $a['showFormer'] ? 'mixed' : $a['showFormer'];
		}
		$per   = (int) $a['perPage'] > 0 && ! $carousel ? (int) $a['perPage'] : Query::MAX_RENDER;
		$pages = (int) ceil( $total / $per );
		$page  = min( $page, $pages );
		$shown = array_slice( $entries, ( $page - 1 ) * $per, $per );
		$q->load( $shown, $a );
		if ( ! empty( $a['showCourses'] ) ) {
			$q->load_course_counts( array_map( static fn( array $e ): int => $e['person']->id, $shown ) );
		}
		$html = self::title( $a );
		if ( ! empty( $a['showCount'] ) ) {
			$html .= '<p class="rooster-lms-persons__count">' . esc_html( Sections::count_text( $total ) ) . '</p>';
		}
		$current = 'section' === $a['showFormer'] ? array_values( array_filter( $shown, static fn( array $e ): bool => ! $e['former'] ) ) : $shown;
		$former  = 'section' === $a['showFormer'] ? array_values( array_filter( $shown, static fn( array $e ): bool => $e['former'] ) ) : array();
		$groups  = Sections::group( $current, $q, (string) $a['groupBy'] );
		$titled  = 'none' !== $a['groupBy'];
		$level   = $titled ? (int) $a['groupHeadingLevel'] : ( ! empty( $a['showHeading'] ) ? min( 6, (int) $a['headingLevel'] + 1 ) : (int) $a['groupHeadingLevel'] );
		$nearest = $titled ? $level : ( ! empty( $a['showHeading'] ) ? (int) $a['headingLevel'] : 0 );
		foreach ( $groups as $i => $group ) {
			if ( array() === $group['entries'] ) {
				continue;
			}
			if ( $titled ) {
				$id    = Sections::ID_TOKEN . '-g' . $i;
				$html .= '<section class="rooster-lms-persons__group" aria-labelledby="' . esc_attr( $id ) . '">' . Sections::heading( $level, $group['title'], 'rooster-lms-persons__group-title', $id ) . Sections::cards( $group['entries'], $q, $a, $nearest ) . '</section>';
			} else {
				$html .= Sections::cards( $group['entries'], $q, $a, $nearest );
			}
		}
		if ( array() !== $former ) {
			$id    = Sections::ID_TOKEN . '-former';
			$html .= '<section class="rooster-lms-persons__group rooster-lms-persons__group--former" aria-labelledby="' . esc_attr( $id ) . '">' . Sections::heading( $level, __( 'Former members', 'rooster-lms' ), 'rooster-lms-persons__group-title', $id ) . Sections::cards( $former, $q, $a, $level ) . '</section>';
		}
		if ( $carousel ) {
			$list  = Sections::ID_TOKEN . '-slides';
			$html  = (string) preg_replace( '/<ul class="rooster-lms-persons__list"/', '<ul class="rooster-lms-persons__list rooster-lms-carousel__list" id="' . esc_attr( $list ) . '" tabindex="0" aria-label="' . esc_attr__( 'Persons', 'rooster-lms' ) . '"', $html, 1 );
			$html .= '<div class="rooster-lms-carousel__nav">'
				. '<button type="button" class="rooster-lms-carousel__prev" aria-controls="' . esc_attr( $list ) . '" disabled><span aria-hidden="true">&lsaquo;</span><span class="screen-reader-text">' . esc_html__( 'Previous persons', 'rooster-lms' ) . '</span></button>'
				. '<button type="button" class="rooster-lms-carousel__next" aria-controls="' . esc_attr( $list ) . '"><span aria-hidden="true">&rsaquo;</span><span class="screen-reader-text">' . esc_html__( 'Next persons', 'rooster-lms' ) . '</span></button>'
				. '</div>';
		} elseif ( $pages > 1 ) {
			$html .= Markup::pager( $page, $pages );
		}
		return '<div ' . self::wrapper( $a, $attributes, $block ) . '>' . $html . '</div>';
	}

	private static function title( array $a ): string {
		$intro = (string) ( $a['intro'] ?? '' );
		$title = empty( $a['showHeading'] ) ? '' : Sections::heading( (int) $a['headingLevel'], '' !== $a['heading'] ? (string) $a['heading'] : __( 'Persons', 'rooster-lms' ), 'rooster-lms-persons__title' );
		if ( '' === $intro ) {
			return $title;
		}
		return '<div class="rooster-lms-persons__head">' . $title . '<p class="rooster-lms-persons__intro">' . esc_html( $intro ) . '</p></div>';
	}

	public static function wrapper( array $a, array $attributes, ?\WP_Block $block ): string {
		$p     = Presentation::wrapper( 'rooster-lms-persons', $a, $attributes );
		$extra = array();
		if ( '' !== $p['class'] ) {
			$extra['class'] = $p['class'];
		}
		if ( '' !== $p['style'] ) {
			$extra['style'] = $p['style'];
		}
		if ( ! isset( $attributes['align'] ) && ( 'wide' === $a['align'] || 'full' === $a['align'] ) ) {
			$extra['class'] = trim( ( $extra['class'] ?? '' ) . ' align' . $a['align'] );
		}
		if ( 'carousel' === $a['layout'] ) {
			$extra['data-rl-carousel'] = '';
		}
		return Markup::wrapper( self::NAME, $block, $extra );
	}

	public static function shortcode( $atts = array() ): string {
		return Attributes::render_shortcode( self::NAME, $atts, array( self::class, 'render' ) );
	}
}
