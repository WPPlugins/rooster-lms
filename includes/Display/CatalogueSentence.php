<?php

namespace RoosterLMS\Display;

use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Categories\Category;
use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\CatalogueGroups;
use RoosterLMS\Content\Delivery;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Words;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class CatalogueSentence {

	public const ARGS = array( 'rl_cat', 'rl_delivery', 'rl_price', 'rl_page' );

	public static function groups(): array {
		return array(
			'category'     => true,
			'format'       => array() !== \RoosterLMS\S1b\Catalogue::choices()['deliveries'],
			'price'        => true,
			'levels'       => false,
			'availability' => false,
		);
	}

	public static function narrow( array $picked, array $chosen, int $cap ): array {
		$format = array_values( array_intersect( (array) ( $chosen['format'] ?? array() ), array_keys( self::formats() ) ) );
		$price  = array_values( array_intersect( (array) ( $chosen['price'] ?? array() ), array_keys( self::prices( $cap ) ) ) );
		$chosen = array_merge(
			$chosen,
			array(
				'format' => array_slice( $format, 0, 1 ),
				'price'  => array_slice( $price, 0, 1 ),
			)
		);
		return array( array_slice( array_values( $picked ), 0, 1 ), $chosen );
	}

	public static function form( int $scope, int $picked, array $chosen, array $groups, int $cap, string $action, string $lang ): string {
		$subjects = self::subjects( $scope, $picked, $lang );
		$subject  = array() === $subjects ? '' : self::select( 'rl_cat', __( 'Subject', 'rooster-lms' ), array( '' => array( _x( 'anything', 'the sentence filter: a subject', 'rooster-lms' ), '' ) ) + $subjects, $picked > 0 ? (string) $picked : '' );
		$format   = $groups['format'] ? self::select( 'rl_delivery', __( 'Format', 'rooster-lms' ), self::labelled( self::formats() ), (string) ( $chosen['format'][0] ?? '' ) ) : '';
		$price    = self::select( 'rl_price', __( 'Price', 'rooster-lms' ), self::labelled( self::prices( $cap ) ), (string) ( $chosen['price'][0] ?? '' ) );
		$answers  = array_values( array_filter( array( $subject, $format ), static fn( string $a ): bool => '' !== $a ) );
		if ( 2 === count( $answers ) ) {
			/* translators: The course grid's sentence filters, each placeholder a select in the sentence: 1: a subject («anything», «nails»), 2: a format («online or in person»), 3: a price («any price», «free», «up to 100,00 €»). */
			$words = sprintf( esc_html__( 'I want to learn %1$s, %2$s, for %3$s.', 'rooster-lms' ), $answers[0], $answers[1], $price );
		} elseif ( 1 === count( $answers ) ) {
			/* translators: The course grid's sentence filters, each placeholder a select in the sentence: 1: a subject («anything», «nails») or a format («online or in person»), 2: a price («any price», «free», «up to 100,00 €»). */
			$words = sprintf( esc_html__( 'I want to learn %1$s, for %2$s.', 'rooster-lms' ), $answers[0], $price );
		} else {
			/* translators: The course grid's sentence filters with the price alone: %s: a select of prices («any price», «free», «up to 100,00 €»). */
			$words = sprintf( esc_html__( 'I want a course for %s.', 'rooster-lms' ), $price );
		}
		return '<form class="rooster-lms-sentence" role="search" method="get" action="' . esc_url( $action ) . '" aria-label="' . esc_attr__( 'Find a course', 'rooster-lms' ) . '">'
			. '<p class="rooster-lms-sentence__words">' . $words . '</p>'
			. '<noscript><p class="rooster-lms-sentence__go"><button type="submit" class="rooster-lms-button rooster-lms-button--outline wp-element-button">' . esc_html__( 'Show the courses', 'rooster-lms' ) . '</button></p></noscript>'
			. '</form>';
	}

	public static function count( int $shown, int $total ): string {
		if ( $shown <= 0 || $total <= 0 ) {
			return '<p class="rooster-lms-sentence__count screen-reader-text" role="status">' . esc_html__( 'No course matches.', 'rooster-lms' ) . '</p>';
		}
		$text = $shown < $total
			/* translators: The count under the course grid's sentence filters, numbers in words: 1: courses shown («Six»), 2: courses found («fourteen»). */
			? sprintf( _n( '%1$s of %2$s course', '%1$s of %2$s courses', $total, 'rooster-lms' ), Words::number( $shown ), Words::number( $total ) )
			/* translators: %s: number of courses. */
			: sprintf( _n( '%s course', '%s courses', $total, 'rooster-lms' ), Words::number( $total ) );
		return '<p class="rooster-lms-sentence__count" role="status">' . esc_html( Words::capitalise( $text ) ) . '</p>';
	}

	public static function empty_state(): string {
		$url = Request::url( array(), self::ARGS );
		return '<div class="rooster-lms-sentence__none rooster-lms-catalogue-reset">'
			. Ui::empty_state(
				__( 'Nothing matches that yet', 'rooster-lms' ),
				__( 'Try another subject, format or price.', 'rooster-lms' ),
				'<a class="rooster-lms-button rooster-lms-button--outline wp-element-button" href="' . esc_url( $url ) . '">' . esc_html__( 'Show every course', 'rooster-lms' ) . '</a>'
			)
			. '</div>';
	}

	public static function action( string $url ): string {
		$url = trim( $url );
		if ( '' !== $url && str_starts_with( $url, '/' ) && ! str_starts_with( $url, '//' ) ) {
			return home_url( $url );
		}
		if ( '' !== $url && 1 === preg_match( '#^https?://#i', $url ) ) {
			$safe = esc_url_raw( $url, array( 'http', 'https' ) );
			if ( '' !== $safe ) {
				return $safe;
			}
		}
		$archive = get_post_type_archive_link( PostTypes::COURSE );
		return is_string( $archive ) && '' !== $archive ? $archive : Request::base();
	}

	private static function subjects( int $scope, int $picked, string $lang ): array {
		$repo = Services::category_repo();
		$ids  = array_map( static fn( Category $c ): int => $c->id, $repo->children( CategoryTaxonomy::COURSE, $scope ) );
		if ( array() === $ids ) {
			return array();
		}
		$counts = Services::category_counts()->for_viewer( Services::visibility()->viewer( get_current_user_id() ), CategoryTaxonomy::COURSE, $ids );
		$ids    = array_values( array_filter( $ids, static fn( int $id ): bool => (int) ( $counts[ $id ]['subtree'] ?? 0 ) > 0 ) );
		if ( $picked > 0 && ! in_array( $picked, $ids, true ) ) {
			$ids[] = $picked;
		}
		if ( array() === $ids ) {
			return array();
		}
		$nodes = Services::category_resolver()->nodes( $ids, $lang );
		$out   = array();
		foreach ( $ids as $id ) {
			if ( isset( $nodes[ $id ] ) ) {
				$out[ (string) $id ] = array( Words::in_sentence( $nodes[ $id ]->name ), Markup::lang_attr( $nodes[ $id ]->lang, $lang ) );
			}
		}
		return $out;
	}

	private static function formats(): array {
		$choices = \RoosterLMS\S1b\Catalogue::choices();
		$city    = 1 === count( $choices['cities'] ) ? (string) $choices['cities'][0] : '';
		$placed  = array() !== array_intersect( array( Delivery::IN_PERSON->slug(), Delivery::HYBRID->slug() ), $choices['deliveries'] );
		$out     = array(
			'' => $placed
				? ( '' !== $city
					/* translators: The course grid's sentence filters, a format: %s: the city the classes meet in. */
					? sprintf( __( 'online or in %s', 'rooster-lms' ), $city )
					: __( 'online or in person', 'rooster-lms' ) )
				: __( 'in any format', 'rooster-lms' ),
		);

		$out[ Delivery::SELF_PACED->slug() ] = __( 'online, at my own pace', 'rooster-lms' );
		foreach ( Delivery::cases() as $case ) {
			if ( ! in_array( $case->slug(), $choices['deliveries'], true ) ) {
				continue;
			}
			$out[ $case->slug() ] = match ( $case ) {
				Delivery::ONLINE => __( 'online, live', 'rooster-lms' ),
				/* translators: The course grid's sentence filters, a format: %s: the city the classes meet in. */
				Delivery::IN_PERSON => '' !== $city ? sprintf( __( 'in person, in %s', 'rooster-lms' ), $city ) : _x( 'in person', 'the sentence filter: a format', 'rooster-lms' ),
				Delivery::HYBRID => __( 'online and in person', 'rooster-lms' ),
				default => '',
			};
		}
		return array_filter( $out, static fn( string $label ): bool => '' !== $label );
	}

	private static function prices( int $cap ): array {
		$out = array(
			''     => __( 'any price', 'rooster-lms' ),
			'free' => _x( 'free', 'the sentence filter: a price', 'rooster-lms' ),
		);
		if ( $cap > 0 && function_exists( 'wc_price' ) ) {
			$amount = html_entity_decode( wp_strip_all_tags( (string) wc_price( $cap ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			/* translators: The course grid's sentence filters, a price: %s: an amount in the shop's format («100,00 €»). */
			$out[ CatalogueGroups::UP_TO . $cap ] = sprintf( __( 'up to %s', 'rooster-lms' ), trim( $amount ) );
		}
		return $out;
	}

	private static function labelled( array $labels ): array {
		return array_map( static fn( string $label ): array => array( $label, '' ), $labels );
	}

	private static function select( string $name, string $label, array $options, string $selected ): string {
		$html = '';
		foreach ( $options as $value => $option ) {
			$html .= '<option value="' . esc_attr( (string) $value ) . '"' . selected( $selected, (string) $value, false ) . $option[1] . '>' . esc_html( $option[0] ) . '</option>';
		}
		return '<label class="rooster-lms-sentence__answer"><span class="screen-reader-text">' . esc_html( $label ) . '</span>'
			. '<select class="rooster-lms-sentence__select" name="' . esc_attr( $name ) . '">' . $html . '</select></label>';
	}
}
