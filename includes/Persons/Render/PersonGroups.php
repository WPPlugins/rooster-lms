<?php

namespace RoosterLMS\Persons\Render;

use RoosterLMS\Blocks\Markup;
use RoosterLMS\Persons\Cache;
use RoosterLMS\Persons\FrontHooks;
use RoosterLMS\Persons\PersonGroup;
use RoosterLMS\Persons\PersonTarget;

defined( 'ABSPATH' ) || exit;

final class PersonGroups {

	public const NAME = 'person-groups';

	public const SHORTCODE = 'rooster_lms_person_groups';

	public static function attributes( array $attributes ): array {
		return Attributes::normalize( self::NAME, $attributes );
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$a = self::attributes( $attributes );
		FrontHooks::enqueue_style();
		$q       = new Query();
		$preview = Presentation::is_editor_preview();
		$context = 'context' === Query::source( $a, self::NAME ) ? Query::context_post_id( $block ) . ':' . get_queried_object_id() . ':' . \RoosterLMS\Routing\RouteContext::course_id() : '';
		$key     = Cache::key(
			self::NAME,
			$a + array(
				'@raw'     => md5( (string) wp_json_encode( $attributes ) ),
				'@context' => $context,
				'@wrap'    => null !== $block && \WP_Block_Supports::$block_to_render ? 1 : 0,
			),
			$q->lang
		);
		$cached  = $preview || ( '' !== $context && is_user_logged_in() ) ? null : Cache::get( $key );
		if ( is_string( $cached ) ) {
			return Sections::finish( $cached );
		}
		$html = self::build( $a, $attributes, $block, $q, $preview );
		if ( ! $preview && ! ( '' !== $context && is_user_logged_in() ) ) {
			Cache::set( $key, $html );
		}
		return Sections::finish( $html );
	}

	private static function build( array $a, array $attributes, ?\WP_Block $block, Query $q, bool $preview ): string {
		$groups  = $q->committees( $a, $block );
		$members = array() === $groups ? array() : $q->members( $groups, $a );
		if ( ! empty( $a['hideEmpty'] ) ) {
			$groups = array_values( array_filter( $groups, static fn( PersonGroup $g ): bool => array() !== ( $members[ $g->id ] ?? array() ) ) );
		}
		if ( array() === $groups ) {
			if ( '' === $a['emptyText'] ) {
				return $preview ? '<div ' . self::wrapper( $a, $attributes, $block ) . '>' . Presentation::editor_notice( __( 'No committees match these settings yet.', 'rooster-lms' ) ) . '</div>' : '';
			}
			return '<div ' . self::wrapper( $a, $attributes, $block ) . '>' . self::title( $a ) . '<p class="rooster-lms-persons__empty">' . esc_html( $a['emptyText'] ) . '</p></div>';
		}
		$all = array();
		foreach ( $groups as $group ) {
			foreach ( $members[ $group->id ] ?? array() as $entry ) {
				$all[ $entry['person']->id ] = $entry;
			}
		}
		$q->load( array_values( $all ), $a );
		$texts   = $q->group_texts( array_map( static fn( PersonGroup $g ): int => $g->id, $groups ), ! empty( $a['showDescription'] ) );
		$section = ! empty( $a['showHeading'] ) ? min( 6, (int) $a['headingLevel'] + 1 ) : (int) $a['headingLevel'];
		$anchors = self::anchors( $groups );
		$html    = self::title( $a );
		$owners = array();
		$names  = array();
		if ( ! empty( $a['groupByOwner'] ) ) {
			foreach ( $groups as $group ) {
				$owners[ $group->owner_type . ':' . $group->owner_id ][] = $group;
			}
			$names = $q->target_names( array_map( static fn( array $owned ): array => array( $owned[0]->owner(), $owned[0]->owner_id ), array_values( $owners ) ) );
		}
		if ( ! empty( $a['navigation'] ) && count( $groups ) >= 3 && ! empty( $a['showCommitteeHeading'] ) ) {
			$link = static fn( PersonGroup $group ): string => '<li><a href="#' . esc_attr( $anchors[ $group->id ] ) . '"' . Markup::lang_attr( (string) ( $texts[ $group->id ]['lang'] ?? '' ), $q->lang ) . '>' . esc_html( $texts[ $group->id ]['name'] ?? $group->name ) . '</a></li>';
			$items = '';
			if ( array() !== $owners ) {
				foreach ( $owners as $key => $owned ) {
					$inner = implode( '', array_map( $link, $owned ) );
					$label = (string) ( $names[ $key ] ?? '' );
					$items .= '' === $label ? $inner : '<li class="rooster-lms-person-groups__nav-owner"><span class="rooster-lms-person-groups__nav-owner-name">' . esc_html( $label ) . '</span><ul role="list">' . $inner . '</ul></li>';
				}
			} else {
				$items = implode( '', array_map( $link, $groups ) );
			}
			$html .= '<nav class="rooster-lms-person-groups__nav" aria-label="' . esc_attr__( 'Committees', 'rooster-lms' ) . '"><ul role="list">' . $items . '</ul></nav>';
		}
		if ( array() !== $owners ) {
			foreach ( $owners as $key => $owned ) {
				$id    = Sections::ID_TOKEN . '-o' . str_replace( ':', '-', (string) $key );
				$inner = '';
				foreach ( $owned as $group ) {
					$inner .= self::section( $group, $members[ $group->id ] ?? array(), $texts[ $group->id ] ?? array(), $anchors[ $group->id ], min( 6, $section + 1 ), $q, $a );
				}
				$html .= '<section class="rooster-lms-person-groups__owner" aria-labelledby="' . esc_attr( $id ) . '">' . Sections::heading( $section, (string) ( $names[ $key ] ?? '' ), 'rooster-lms-person-groups__owner-title', $id ) . $inner . '</section>';
			}
		} else {
			foreach ( $groups as $group ) {
				$html .= self::section( $group, $members[ $group->id ] ?? array(), $texts[ $group->id ] ?? array(), $anchors[ $group->id ], $section, $q, $a );
			}
		}
		return '<div ' . self::wrapper( $a, $attributes, $block ) . '>' . $html . '</div>';
	}

	private static function section( PersonGroup $group, array $entries, array $text, string $anchor, int $level, Query $q, array $a ): string {
		$name    = (string) ( $text['name'] ?? $group->name );
		$heading = ! empty( $a['showCommitteeHeading'] );
		$title   = $anchor . '-title';
		$html    = $heading ? Sections::heading( $level, $name, 'rooster-lms-person-groups__title', $title, Markup::lang_attr( (string) ( $text['lang'] ?? '' ), $q->lang ) ) : '';
		if ( ! empty( $a['showCount'] ) ) {
			$html .= '<p class="rooster-lms-person-groups__count">' . esc_html( Sections::members_text( count( array_filter( $entries, static fn( array $e ): bool => ! $e['former'] ) ) ) ) . '</p>';
		}
		if ( ! empty( $a['showDescription'] ) && '' !== trim( (string) ( $text['html'] ?? '' ) ) ) {
			$html .= '<div class="rooster-lms-person-groups__description"' . Markup::lang_attr( (string) ( $text['html_lang'] ?? '' ), $q->lang ) . '>' . wp_kses_post( wpautop( (string) $text['html'] ) ) . '</div>';
		}
		$current = 'section' === $a['showFormer'] ? array_values( array_filter( $entries, static fn( array $e ): bool => ! $e['former'] ) ) : $entries;
		$former  = 'section' === $a['showFormer'] ? array_values( array_filter( $entries, static fn( array $e ): bool => $e['former'] ) ) : array();
		$nearest = $heading ? $level : max( 0, $level - 1 );
		if ( array() !== $current ) {
			$html .= Sections::cards( $current, $q, $a, $nearest );
		}
		if ( array() !== $former ) {
			$sub   = min( 6, $nearest + 1 );
			$html .= Sections::heading( $sub, __( 'Former members', 'rooster-lms' ), 'rooster-lms-person-groups__former-title' ) . Sections::cards( $former, $q, $a, $sub );
		}
		$label = $heading ? ' aria-labelledby="' . esc_attr( $title ) . '"' : ' aria-label="' . esc_attr( $name ) . '"';
		return '<section class="rooster-lms-person-groups__section" id="' . esc_attr( $anchor ) . '"' . $label . '>' . $html . '</section>';
	}

	private static function anchors( array $groups ): array {
		$used = array();
		$out  = array();
		foreach ( $groups as $group ) {
			$base = '' !== $group->slug ? $group->slug : 'committee-' . $group->id;
			$slug = $base;
			$n    = 1;
			while ( isset( $used[ $slug ] ) ) {
				$slug = $base . '-' . ( ++$n );
			}
			$used[ $slug ]     = true;
			$out[ $group->id ] = $slug;
		}
		return $out;
	}

	private static function title( array $a ): string {
		if ( empty( $a['showHeading'] ) ) {
			return '';
		}
		return Sections::heading( (int) $a['headingLevel'], '' !== $a['heading'] ? (string) $a['heading'] : _x( 'Committees', 'persons', 'rooster-lms' ), 'rooster-lms-persons__title' );
	}

	private static function wrapper( array $a, array $attributes, ?\WP_Block $block ): string {
		$p     = Presentation::wrapper( 'rooster-lms-persons', $a, $attributes );
		$extra = array( 'class' => trim( 'rooster-lms-persons ' . $p['class'] . ( ! isset( $attributes['align'] ) && in_array( $a['align'], array( 'wide', 'full' ), true ) ? ' align' . $a['align'] : '' ) ) );
		if ( '' !== $p['style'] ) {
			$extra['style'] = $p['style'];
		}
		return Markup::wrapper( self::NAME, $block, $extra );
	}

	public static function shortcode( $atts = array() ): string {
		return Attributes::render_shortcode( self::NAME, $atts, array( self::class, 'render' ) );
	}
}
