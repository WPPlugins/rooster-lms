<?php

namespace RoosterLMS\Display;

use RoosterLMS\Blocks\Request;
use RoosterLMS\Content\CatalogueRow;
use RoosterLMS\Content\CataloguePage;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class Catalogue {

	public const LEVEL_ARG = 'rl_level';

	public static function badge_labels( array $rows ): array {
		$builtin = Services::course_badges()->builtin_labels();
		$own     = array();
		$out     = array();
		foreach ( $rows as $row ) {
			if ( null === $row->badge ) {
				continue;
			}
			$slug = $row->badge['slug'];
			if ( '' === $row->badge['label'] ) {
				$out[ $slug ] = $builtin[ $slug ] ?? $slug;
			} else {
				$own[ $slug ] = $row->badge['label'];
			}
		}
		if ( array() !== $own ) {
			$ids = array();
			foreach ( $rows as $row ) {
				if ( null !== $row->badge && isset( $own[ $row->badge['slug'] ] ) ) {
					$ids[ (int) $row->badge['id'] ] = $row->badge['slug'];
				}
			}
			$texts = Services::strings()->translate_many( TextObject::BADGE, array_map( static fn( string $slug ): string => $own[ $slug ], $ids ), Names::display_language(), 'label' );
			foreach ( $ids as $id => $slug ) {
				$out[ $slug ] = (string) ( $texts[ $id ] ?? $own[ $slug ] );
			}
		}
		return $out;
	}

	public static function pills( CatalogueRow $row, array $labels, bool $badges ): string {
		$html = $row->archived
			? View::badge(
				array(
					'label' => __( 'Archived', 'rooster-lms' ),
					'slug'  => 'archived',
					'color' => '',
				)
			)
			: '';
		if ( ! $badges && '' === $html ) {
			return '';
		}
		if ( $badges && null !== $row->badge ) {
			$html .= View::badge(
				array(
					'label' => $labels[ $row->badge['slug'] ] ?? $row->badge['slug'],
					'slug'  => $row->badge['slug'],
					'color' => $row->badge['color'],
				)
			);
		}
		if ( $badges && $row->is_featured ) {
			$html .= View::featured();
		}
		if ( '' === $html ) {
			return '';
		}
		View::enqueue();
		\RoosterLMS\UI\Assets::enqueue_part( \RoosterLMS\UI\Assets::SCHEDULE );
		return '<p class="rooster-lms-card__badges">' . $html . '</p>';
	}

	public static function rating( CatalogueRow $row ): string {
		$line = View::rating_line( $row->rating_avg, $row->rating_count );
		if ( '' === $line ) {
			return '';
		}
		View::enqueue();
		return '<p class="rooster-lms-card__rating">' . $line . '</p>';
	}

	public static function heart( CatalogueRow $row ): string {
		return null === $row->saved ? '' : View::heart( $row->course_id, $row->saved, $row->title );
	}

	public static function picked_level(): int {
		$id    = Request::int( self::LEVEL_ARG );
		$level = $id > 0 ? Services::course_levels()->get( $id ) : null;
		return null !== $level && $level->is_active() ? $level->id : 0;
	}

	public static function picked_levels(): array {
		$raw = Request::levels();
		if ( array() === $raw ) {
			return array();
		}
		$out = array();
		foreach ( Services::course_levels()->active() as $level ) {
			if ( in_array( $level->id, $raw, true ) || in_array( $level->slug, $raw, true ) ) {
				$out[] = $level->id;
			}
		}
		return $out;
	}

	public static function level_facet( CataloguePage $result, int $current ): string {
		if ( array() === $result->levels ) {
			return '';
		}
		View::enqueue();
		$levels = array_values( array_filter( Services::course_levels()->active(), static fn( $l ): bool => isset( $result->levels[ $l->id ] ) || $l->id === $current ) );
		if ( array() === $levels ) {
			return '';
		}
		$labels = Services::course_levels()->labels( $levels );
		$items  = '<li class="rooster-lms-facets__all' . ( 0 === $current ? ' is-current' : '' ) . '"><a href="' . esc_url( Request::url( array(), array( self::LEVEL_ARG, 'rl_page' ) ) ) . '"' . ( 0 === $current ? ' aria-current="page"' : '' ) . '>' . esc_html__( 'All levels', 'rooster-lms' ) . '</a></li>';
		foreach ( $levels as $level ) {
			$n      = (int) ( $result->levels[ $level->id ] ?? 0 );
			$is     = $level->id === $current;
			$items .= '<li class="rooster-lms-facets__item' . ( $is ? ' is-current' : '' ) . '" data-level="' . esc_attr( (string) $level->id ) . '" data-count="' . esc_attr( (string) $n ) . '">'
				. '<a href="' . esc_url( Request::url( array( self::LEVEL_ARG => $level->id ), array( 'rl_page' ) ) ) . '"' . ( $is ? ' aria-current="page"' : '' ) . '>' . esc_html( (string) ( $labels[ $level->id ] ?? $level->slug ) ) . '</a>'
				. ' <span class="rooster-lms-facets__count">(' . esc_html( Format::number( $n ) ) . ')</span></li>';
		}
		return '<nav class="rooster-lms-facets rooster-lms-facets--levels" aria-label="' . esc_attr__( 'Levels', 'rooster-lms' ) . '"><ul>' . $items . '</ul></nav>';
	}
}
