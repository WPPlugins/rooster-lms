<?php

namespace RoosterLMS\Persons\Render;

use RoosterLMS\Blocks\Markup;
use RoosterLMS\Domain\Services;
use RoosterLMS\Persons\Cache;
use RoosterLMS\Persons\FrontHooks;
use RoosterLMS\Persons\JsonLd;

defined( 'ABSPATH' ) || exit;

final class Person {

	public const NAME = 'person';

	public const SHORTCODE = 'rooster_lms_person';

	public static function attributes( array $attributes ): array {
		return Attributes::normalize( self::NAME, $attributes );
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$a = self::attributes( $attributes );
		FrontHooks::enqueue_style();
		$preview = Presentation::is_editor_preview();
		$page    = PagePerson::current( $block );
		$person  = (int) $a['person'] > 0 ? Services::person_repo()->get( (int) $a['person'] ) : $page;
		if ( null === $person && 0 === (int) $a['person'] && ! $preview && is_singular( \RoosterLMS\Persons\PersonsModule::POST_TYPE ) ) {
			$content = (string) get_post_field( 'post_content', get_queried_object_id() );
			return '' === trim( $content ) ? '' : '<div ' . self::wrapper( $a, $attributes, $block ) . '>' . wp_kses_post( (string) apply_filters( 'the_content', $content ) ) . '</div>'; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter.
		}
		if ( null === $person || ! $person->is_published() ) {
			return $preview ? '<div ' . self::wrapper( $a, $attributes, $block ) . '>' . Presentation::editor_notice( 0 === (int) $a['person'] ? __( 'The person of the page shows here.', 'rooster-lms' ) : __( 'This person is not published or no longer exists.', 'rooster-lms' ) ) . '</div>' : '';
		}
		$own_page = null !== $page && $page->id === $person->id;
		$q        = new Query();
		$cacheable = ! $preview && ( 'card' === $a['view'] || 0 === get_current_user_id() );
		$key       = Cache::key(
			self::NAME,
			$a + array(
				'@raw'    => md5( (string) wp_json_encode( $attributes ) ),
				'@person' => $person->id,
				'@own'    => $own_page ? 1 : 0,
				'@wrap'   => null !== $block && \WP_Block_Supports::$block_to_render ? 1 : 0,
			),
			$q->lang
		);
		$cached    = $cacheable ? Cache::get( $key ) : null;
		if ( is_array( $cached ) && isset( $cached['html'] ) ) {
			if ( is_array( $cached['graph'] ?? null ) ) {
				JsonLd::queue_graph( $person->id, $cached['graph'] );
			}
			return Sections::finish( (string) $cached['html'] );
		}
		if ( 'profile' === $a['view'] ) {
			$before = JsonLd::queued();
			$inner  = Profile::html( $person, $q, $a, $own_page );
			$graph  = null === $before ? JsonLd::queued() : null;
		} else {
			$card_a = $a + array(
				'showRole'         => false,
				'showOrganisation' => false,
				'showCommittees'   => false,
			);
			if ( 'auto' === ( $card_a['nameTag'] ?? 'auto' ) ) {
				$card_a['nameTag'] = 'h' . max( 1, min( 6, (int) $a['headingLevel'] ) );
			}
			$q->load_person( $person, $card_a );
			$inner = '<ul class="rooster-lms-persons__list" role="list">' . Card::html(
				array(
					'person' => $person,
					'links'  => array(),
					'former' => false,
				),
				$q,
				$card_a,
				max( 1, (int) $a['headingLevel'] - 1 )
			) . '</ul>';
			$graph = null;
		}
		$html = '<div ' . self::wrapper( $a, $attributes, $block ) . '>' . $inner . '</div>';
		if ( $cacheable ) {
			Cache::set(
				$key,
				array(
					'html'  => $html,
					'graph' => $graph,
				)
			);
		}
		return Sections::finish( $html );
	}

	private static function wrapper( array $a, array $attributes, ?\WP_Block $block ): string {
		$p     = Presentation::wrapper( 'rooster-lms-persons', $a, $attributes );
		$extra = array( 'class' => trim( 'rooster-lms-persons rooster-lms-person--' . $a['view'] . ' ' . $p['class'] . ( ! isset( $attributes['align'] ) && in_array( $a['align'], array( 'wide', 'full' ), true ) ? ' align' . $a['align'] : '' ) ) );
		if ( '' !== $p['style'] ) {
			$extra['style'] = $p['style'];
		}
		return Markup::wrapper( self::NAME, $block, $extra );
	}

	public static function shortcode( $atts = array() ): string {
		if ( is_array( $atts ) && isset( $atts['id'] ) && ! isset( $atts['person'] ) ) {
			$atts['person'] = $atts['id'];
		}
		return Attributes::render_shortcode( self::NAME, $atts, array( self::class, 'render' ) );
	}
}
