<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\Context;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class CatalogueMasthead {

	public const NAME = 'catalogue-masthead';

	public const OPTION = 'rooster_lms_catalogue_masthead';

	public const MAX_FACTS = 8;

	public static function register(): void {
		if ( ! has_action( 'init', array( self::class, 'register_setting' ) ) ) {
			add_action( 'init', array( self::class, 'register_setting' ) );
		}
	}

	public static function register_setting(): void {
		register_setting(
			'rooster_lms',
			self::OPTION,
			array(
				'type'              => 'object',
				'description'       => __( 'The course catalogue’s masthead: its title, lead, facts and photograph.', 'rooster-lms' ),
				'sanitize_callback' => array( self::class, 'sanitize' ),
				'default'           => self::empty(),
				'show_in_rest'      => array(
					'schema' => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'properties'           => array(
							'title' => array( 'type' => 'string' ),
							'lead'  => array( 'type' => 'string' ),
							'facts' => array(
								'type'  => 'array',
								'items' => array(
									'type'                 => 'object',
									'additionalProperties' => false,
									'properties'           => array(
										'label' => array( 'type' => 'string' ),
										'text'  => array( 'type' => 'string' ),
									),
								),
							),
							'image' => array( 'type' => 'integer' ),
						),
					),
				),
			)
		);
	}

	public static function empty(): array {
		return array(
			'title' => '',
			'lead'  => '',
			'facts' => array(),
			'image' => 0,
		);
	}

	public static function sanitize( $value ): array {
		$value = is_array( $value ) ? $value : array();
		$text  = static fn( $raw, int $max ): string => is_scalar( $raw ) ? mb_substr( trim( sanitize_text_field( (string) $raw ) ), 0, $max ) : '';
		$facts = array();
		foreach ( is_array( $value['facts'] ?? null ) ? $value['facts'] : array() as $fact ) {
			$fact  = is_array( $fact ) ? $fact : array();
			$label = $text( $fact['label'] ?? '', 60 );
			$words = $text( $fact['text'] ?? '', 300 );
			if ( '' !== $label && '' !== $words && count( $facts ) < self::MAX_FACTS ) {
				$facts[] = array(
					'label' => $label,
					'text'  => $words,
				);
			}
		}
		return array(
			'title' => $text( $value['title'] ?? '', 200 ),
			'lead'  => mb_substr( trim( sanitize_textarea_field( is_scalar( $value['lead'] ?? null ) ? (string) $value['lead'] : '' ) ), 0, 1000 ),
			'facts' => $facts,
			'image' => max( 0, is_numeric( $value['image'] ?? null ) ? (int) $value['image'] : 0 ),
		);
	}

	public static function content(): array {
		return self::sanitize( get_option( self::OPTION, self::empty() ) );
	}

	public static function attributes( array $attributes ): array {
		return array(
			'headingLevel' => max( 1, min( 3, isset( $attributes['headingLevel'] ) && is_numeric( $attributes['headingLevel'] ) ? (int) $attributes['headingLevel'] : 1 ) ),
			'showLead'     => ! isset( $attributes['showLead'] ) || (bool) $attributes['showLead'],
			'showFacts'    => ! isset( $attributes['showFacts'] ) || (bool) $attributes['showFacts'],
			'showImage'    => ! isset( $attributes['showImage'] ) || (bool) $attributes['showImage'],
		);
	}

	public static function shown(): array {
		$term_id = Context::queried_term( CategoryTaxonomy::COURSE );
		if ( $term_id > 0 ) {
			$term     = get_term( $term_id );
			$category = Services::category_repo()->for_term( $term_id );
			return array(
				'title' => $term instanceof \WP_Term ? (string) $term->name : '',
				'lead'  => $term instanceof \WP_Term ? trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $term->description ) ) ) : '',
				'facts' => array(),
				'image' => null !== $category && null !== $category->image_id ? (int) $category->image_id : 0,
				'kind'  => 'category',
			);
		}
		$out = self::content();
		if ( '' === $out['title'] ) {
			$type         = get_post_type_object( PostTypes::COURSE );
			$out['title'] = $type instanceof \WP_Post_Type ? (string) $type->labels->name : __( 'Courses', 'rooster-lms' );
		}
		return $out + array( 'kind' => 'catalogue' );
	}

	public static function render( array $attributes = array(), string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$a     = self::attributes( $attributes );
		$shown = self::shown();
		$level = $a['headingLevel'];
		$lead  = $a['showLead'] && '' !== $shown['lead'] ? $shown['lead'] : '';
		$facts = $a['showFacts'] ? $shown['facts'] : array();
		$image = $a['showImage'] && $shown['image'] > 0 ? self::image( $shown['image'], 1 === $level ) : '';
		$extra = array( 'data-masthead' => $shown['kind'] );
		$parts = array();
		$has   = array(
			'lead'  => '' !== $lead,
			'image' => '' !== $image,
			'facts' => array() !== $facts,
		);
		foreach ( array_keys( array_filter( $has ) ) as $part ) {
			$parts[] = 'has-' . $part;
		}
		if ( array() !== $parts ) {
			$extra = array( 'class' => implode( ' ', $parts ) ) + $extra;
		}
		$html = '<header ' . Markup::wrapper( self::NAME, $block, $extra ) . '>'
			. '<h' . $level . ' class="rooster-lms-catalogue-masthead__title">' . esc_html( $shown['title'] ) . '</h' . $level . '>';
		if ( '' !== $lead ) {
			$html .= '<p class="rooster-lms-catalogue-masthead__lead">' . esc_html( $lead ) . '</p>';
		}
		$html .= $image;
		if ( array() !== $facts ) {
			$html .= '<dl class="rooster-lms-catalogue-masthead__facts">';
			foreach ( $facts as $fact ) {
				$html .= '<div class="rooster-lms-catalogue-masthead__fact"><dt class="rooster-lms-catalogue-masthead__fact-label">' . esc_html( $fact['label'] ) . '</dt><dd class="rooster-lms-catalogue-masthead__fact-text">' . esc_html( $fact['text'] ) . '</dd></div>';
			}
			$html .= '</dl>';
		}
		return $html . '</header>';
	}

	private static function image( int $id, bool $first ): string {
		$attr = array(
			'class'    => 'rooster-lms-catalogue-masthead__photo',
			'alt'      => trim( (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) ),
			'sizes'    => '(min-width: 1024px) 70vw, 92vw',
			'loading'  => $first ? 'eager' : 'lazy',
			'decoding' => 'async',
		);
		if ( $first ) {
			$attr['fetchpriority'] = 'high';
		}
		$img = wp_get_attachment_image( $id, 'full', false, $attr );
		return '' === $img ? '' : '<figure class="rooster-lms-catalogue-masthead__image">' . $img . '</figure>';
	}
}
