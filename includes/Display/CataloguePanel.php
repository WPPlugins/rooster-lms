<?php

namespace RoosterLMS\Display;

use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Categories\Category;
use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\CatalogueFacet;
use RoosterLMS\Content\CatalogueGroups;
use RoosterLMS\Content\CataloguePage;
use RoosterLMS\Content\CatalogueRow;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\UI\Dock;

defined( 'ABSPATH' ) || exit;

final class CataloguePanel {

	public const ARGS = array( 'rl_cat', 'rl_level', 'rl_avail', 'rl_delivery', 'rl_month', 'rl_city', 'rl_price', 'rl_rating', 'rl_instructor', 'rl_badge', 'rl_lang', 'rl_length', 'rl_page', 'availability', 'category', 'subcategory', 'terms', 'level', 'levels', 'is_lms_filter', 'current_page' );

	public const PANEL_KEYS = array(
		'level'  => 'levels',
		'status' => 'badge',
	);

	public const GROUP_ARGS = array(
		'format'     => 'rl_delivery',
		'date'       => 'rl_month',
		'location'   => 'rl_city',
		'price'      => 'rl_price',
		'rating'     => 'rl_rating',
		'instructor' => 'rl_instructor',
		'badge'      => 'rl_badge',
		'language'   => 'rl_lang',
		'duration'   => 'rl_length',
	);

	private static string $shape = 'panel';

	public const VIEW_ARG = 'rl_view';

	public static function picked_categories( int $scope ): array {
		$repo = Services::category_repo();
		$out  = array();
		$ids  = Request::categories();
		if ( array() === $ids ) {
			return array();
		}
		$chains = $repo->ancestor_ids_many( $ids );
		foreach ( $ids as $id ) {
			$category = $repo->get( $id );
			if ( null === $category || ! $category->is_active() || CategoryTaxonomy::COURSE !== $category->taxonomy || $id === $scope ) {
				continue;
			}
			if ( $scope > 0 && ! in_array( $scope, $chains[ $id ] ?? array(), true ) ) {
				continue;
			}
			$out[] = $id;
		}
		return $out;
	}

	public static function effective( array $picked ): array {
		$chains = Services::category_repo()->ancestor_ids_many( $picked );
		$out    = array();
		foreach ( $picked as $id ) {
			$narrowed = false;
			foreach ( $picked as $other ) {
				if ( $other !== $id && in_array( $id, $chains[ $other ] ?? array(), true ) ) {
					$narrowed = true;
					break;
				}
			}
			if ( ! $narrowed ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	public static function candidates( int $scope, array $picked ): array {
		$repo = Services::category_repo();
		$ids  = array_map( static fn( Category $c ): int => $c->id, $repo->children( CategoryTaxonomy::COURSE, $scope ) );
		if ( array() !== $picked ) {
			foreach ( $repo->ancestor_ids_many( $picked ) as $id => $chain ) {
				$ids   = array_merge( $ids, self::below( $scope, $chain ) );
				$ids[] = (int) $id;
				foreach ( $repo->children( CategoryTaxonomy::COURSE, $id ) as $child ) {
					$ids[] = $child->id;
				}
			}
		}
		return array_values( array_unique( $ids ) );
	}

	private static function below( int $scope, array $chain ): array {
		if ( 0 === $scope ) {
			return array_map( 'intval', $chain );
		}
		$at = array_search( $scope, $chain, true );
		return false === $at ? array() : array_map( 'intval', array_slice( $chain, (int) $at + 1 ) );
	}

	public static function layout(): array {
		$order = (array) Settings::get( 'catalogue_filter_order' );
		$on    = array_map( static fn( $slug ): string => 'subcategory' === $slug ? 'category' : (string) $slug, (array) Settings::get( 'catalogue_filters' ) );
		$saved = array() !== $order;
		$out   = array();
		foreach ( $saved ? $order : Settings::FILTER_ORDER as $slug ) {
			$out[ (string) $slug ] = in_array( $slug, $on, true ) || ( ! $saved && ( array() === $on || in_array( $slug, array( 'category', 'format', 'date', 'location' ), true ) ) );
		}
		return $out;
	}

	public static function titles(): array {
		return array(
			'category'     => __( 'Category', 'rooster-lms' ),
			'levels'       => __( 'Level', 'rooster-lms' ),
			'format'       => __( 'Format', 'rooster-lms' ),
			'date'         => __( 'Date', 'rooster-lms' ),
			'location'     => __( 'Location', 'rooster-lms' ),
			'price'        => __( 'Price', 'rooster-lms' ),
			'rating'       => __( 'Rating', 'rooster-lms' ),
			'instructor'   => __( 'Instructor', 'rooster-lms' ),
			'badge'        => __( 'Badge', 'rooster-lms' ),
			'availability' => __( 'Availability', 'rooster-lms' ),
			'language'     => __( 'Language', 'rooster-lms' ),
			'duration'     => __( 'Duration', 'rooster-lms' ),
		);
	}

	public static function panel( CataloguePage $result, int $scope, array $picked, array $levels, string $availability, array $groups, string $lang, array $chosen, string $layout ): string {
		$body  = self::groups( $result, $scope, $picked, $levels, $availability, $groups, $lang, $chosen );
		$state = Dock::panel_state( Dock::NAV );
		$html  = '<aside ' . Dock::panel_attributes( Dock::NAV, 'rooster-lms-catalogue-panel' ) . ' aria-label="' . esc_attr__( 'Filters', 'rooster-lms' ) . '"' . Markup::ui_attr( 'course-filters' ) . '>'
			. Dock::head( __( 'Filters', 'rooster-lms' ), $layout, $state['folded'] );
		if ( '' !== $body ) {
			$set   = array() !== $picked || array() !== $levels || '' !== $availability || array() !== array_filter( $chosen );
			$html .= '<form class="rooster-lms-catalogue-filters" method="get" action="' . esc_url( Request::base() ) . '">'
				. Markup::hidden_args( self::ARGS ) . self::hidden_lists( self::ARGS ) . $body
				. '<div class="rooster-lms-catalogue-filters__actions">'
				. '<button type="submit" class="rooster-lms-button rooster-lms-button--primary wp-element-button">' . esc_html__( 'Show results', 'rooster-lms' ) . '</button>'
				. '<a class="rooster-lms-catalogue-filters__reset" href="' . esc_url( Request::url( array(), self::ARGS ) ) . '"' . ( $set ? '' : ' aria-disabled="true"' ) . '>' . esc_html__( 'Reset all', 'rooster-lms' ) . '</a>'
				. '</div></form>';
		}
		return $html . '</aside>';
	}

	private static function groups( CataloguePage $result, int $scope, array $picked, array $levels, string $availability, array $groups, string $lang, array $chosen ): string {
		$body = '';
		foreach ( array_keys( array_filter( $groups ) ) as $key ) {
			$body .= match ( $key ) {
				'category' => self::category_group( $result, $scope, $picked, $lang ),
				'levels' => self::level_group( $result, $levels ),
				'availability' => self::availability_group( $result, $availability ),
				default => in_array( $key, CatalogueGroups::SLUGS, true ) ? self::other_group( $key, (array) ( $result->groups[ $key ] ?? array() ), $chosen[ $key ] ?? array(), (array) ( $result->groups[ $key . '_names' ] ?? array() ) ) : '',
			};
		}
		return $body;
	}

	public static function key( CataloguePage $result, int $scope, array $picked, array $levels, string $availability, array $groups, string $lang, array $chosen, bool $phone, string $results ): string {
		self::$shape = 'key';
		try {
			$body = self::groups( $result, $scope, $picked, $levels, $availability, $groups, $lang, $chosen );
		} finally {
			self::$shape = 'panel';
		}
		$n = count( $picked ) + count( $levels ) + ( '' !== $availability ? 1 : 0 ) + array_sum( array_map( static fn( $v ): int => is_array( $v ) ? count( $v ) : ( empty( $v ) ? 0 : 1 ), $chosen ) );
		if ( '' === $body && 0 === $n ) {
			return '';
		}
		$clear = $n > 0 ? '<a class="rooster-lms-catalogue-filters__reset" href="' . esc_url( Request::url( array(), self::ARGS ) ) . '">' . esc_html__( 'Clear the filters', 'rooster-lms' ) . '</a>' : '';
		$go    = $phone && '' !== $results
			/* translators: %s: number of courses. */
			? '<a class="rooster-lms-catalogue-key__go" href="#' . esc_attr( $results ) . '">' . esc_html( sprintf( _n( 'Show %s course', 'Show %s courses', $result->total, 'rooster-lms' ), Format::number( $result->total ) ) ) . '</a>'
			: '';
		$form  = '<form class="rooster-lms-catalogue-filters rooster-lms-catalogue-key__form" method="get" action="' . esc_url( Request::base() ) . '" aria-label="' . esc_attr__( 'Filter the courses', 'rooster-lms' ) . '">'
			. Markup::hidden_args( self::ARGS ) . self::hidden_lists( self::ARGS ) . $body
			. ( '' !== $clear . $go ? '<div class="rooster-lms-catalogue-filters__actions">' . $clear . $go . '</div>' : '' )
			. '<noscript><button type="submit" class="rooster-lms-button wp-element-button">' . esc_html__( 'Show results', 'rooster-lms' ) . '</button></noscript></form>';
		$ui    = Markup::ui_attr( 'course-filters' );
		if ( $phone ) {
			/* translators: %s: number of filters chosen. */
			$label = $n > 0 ? sprintf( __( 'Filters (%s)', 'rooster-lms' ), Format::number( $n ) ) : __( 'Filters', 'rooster-lms' );
			return '<details class="rooster-lms-catalogue-key is-folded"' . $ui . '><summary class="rooster-lms-catalogue-key__toggle">' . esc_html( $label ) . '</summary>' . $form . '</details>';
		}
		return '<div class="rooster-lms-catalogue-key"' . $ui . '>' . $form . '</div>';
	}

	public static function hidden_lists( array $skip ): string {
		$html = '';
		foreach ( Request::list_args() as $key => $values ) {
			if ( in_array( $key, $skip, true ) ) {
				continue;
			}
			foreach ( $values as $value ) {
				$html .= '<input type="hidden" name="' . esc_attr( $key ) . '[]" value="' . esc_attr( $value ) . '">';
			}
		}
		return $html;
	}

	private static function group( string $slug, string $title, string $items ): string {
		if ( 'key' === self::$shape ) {
			return '<fieldset class="rooster-lms-catalogue-key__group" data-group="' . esc_attr( $slug ) . '"><legend class="rooster-lms-catalogue-key__title">' . esc_html( $title ) . '</legend>'
				. '<ul class="rooster-lms-catalogue-filters__options">' . $items . '</ul></fieldset>';
		}
		\RoosterLMS\UI\Assets::enqueue_part( \RoosterLMS\UI\Assets::UI_ACCORDION );
		return '<details class="rooster-lms-catalogue-filters__group rooster-lms-acc" data-group="' . esc_attr( $slug ) . '" open>'
			. '<summary class="rooster-lms-catalogue-filters__title">' . esc_html( $title ) . '</summary>'
			. '<div class="rooster-lms-catalogue-filters__set" role="group" aria-label="' . esc_attr( $title ) . '"><ul class="rooster-lms-catalogue-filters__options">' . $items . '</ul></div></details>';
	}

	private static function option( string $type, string $name, string $value, bool $checked, string $label, int $count, string $attrs, string $nested = '' ): string {
		return '<li class="rooster-lms-facets__option' . ( $checked ? ' is-current' : '' ) . '"' . $attrs . '>'
			. '<label class="rooster-lms-catalogue-filters__choice"><input type="' . esc_attr( $type ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"' . checked( $checked, true, false ) . '>'
			. '<span class="rooster-lms-catalogue-filters__label">' . esc_html( $label ) . '</span>'
			. ( $count >= 0 ? '<span class="rooster-lms-facets__count">' . esc_html( Format::number( $count ) ) . '</span>' : '' )
			. '</label>' . $nested . '</li>';
	}

	private static function category_group( CataloguePage $result, int $scope, array $picked, string $lang ): string {
		$found = array();
		foreach ( $result->facets as $facet ) {
			if ( $facet instanceof CatalogueFacet ) {
				$found[ $facet->category_id ] = $facet;
			}
		}
		$repo = Services::category_repo();
		$need = $picked;
		foreach ( array() === $picked ? array() : $repo->ancestor_ids_many( $picked ) as $chain ) {
			$need = array_merge( $need, self::below( $scope, $chain ) );
		}
		$missing = array_values( array_diff( array_unique( $need ), array_keys( $found ) ) );
		$names   = array() === $missing ? array() : Services::category_resolver()->nodes( $missing, $lang );
		$rank    = array_flip( array_map( static fn( Category $c ): int => $c->id, $repo->tree( CategoryTaxonomy::COURSE ) ) );
		$kids    = array();
		foreach ( array_merge( array_keys( $found ), array_keys( $names ) ) as $id ) {
			$category = $repo->get( $id );
			if ( null !== $category ) {
				$kids[ $category->parent_id ][] = $id;
			}
		}
		foreach ( $kids as $parent => $list ) {
			usort( $list, static fn( int $a, int $b ): int => ( $rank[ $a ] ?? PHP_INT_MAX ) <=> ( $rank[ $b ] ?? PHP_INT_MAX ) );
			$kids[ $parent ] = $list;
		}
		$walk  = static function ( int $node ) use ( &$walk, $kids, $found, $names, $picked, $lang ): string {
			$items = '';
			foreach ( $kids[ $node ] ?? array() as $id ) {
				$name   = isset( $found[ $id ] ) ? $found[ $id ]->name : ( isset( $names[ $id ] ) ? $names[ $id ]->name : '' );
				$count  = isset( $found[ $id ] ) ? $found[ $id ]->count : 0;
				$lang_a = isset( $found[ $id ] ) ? Markup::lang_attr( $found[ $id ]->lang, $lang ) : '';
				$nested = $walk( $id );
				$items .= self::option(
					'checkbox',
					'rl_cat[]',
					(string) $id,
					in_array( $id, $picked, true ),
					$name,
					$count,
					' data-category="' . esc_attr( (string) $id ) . '" data-count="' . esc_attr( (string) $count ) . '"' . $lang_a,
					'' !== $nested ? '<ul class="rooster-lms-catalogue-filters__nested">' . $nested . '</ul>' : ''
				);
			}
			return $items;
		};
		$items = $walk( $scope );
		return '' === $items ? '' : self::group( 'category', self::titles()['category'], $items );
	}

	private static function level_group( CataloguePage $result, array $picked ): string {
		if ( array() === $result->levels && array() === $picked ) {
			return '';
		}
		$levels = array_values( array_filter( Services::course_levels()->active(), static fn( $l ): bool => ( $result->levels[ $l->id ] ?? 0 ) > 0 || in_array( $l->id, $picked, true ) ) );
		if ( array() === $levels ) {
			return '';
		}
		$labels = Services::course_levels()->labels( $levels );
		$items  = '';
		foreach ( $levels as $level ) {
			$n      = (int) ( $result->levels[ $level->id ] ?? 0 );
			$items .= self::option( 'checkbox', 'rl_level[]', (string) $level->id, in_array( $level->id, $picked, true ), (string) ( $labels[ $level->id ] ?? $level->slug ), $n, ' data-level="' . esc_attr( (string) $level->id ) . '" data-count="' . esc_attr( (string) $n ) . '"' );
		}
		return self::group( 'level', self::titles()['levels'], $items );
	}

	private static function other_group( string $slug, array $counts, array|int $chosen, array $names = array() ): string {
		$name    = self::GROUP_ARGS[ $slug ] . ( 'rating' === $slug ? '' : '[]' );
		$chosen  = 'rating' === $slug ? (int) $chosen : array_map( 'strval', (array) $chosen );
		$choices = self::group_choices( $slug, $counts, $chosen, $names );
		$items   = '';
		foreach ( $choices as $value => $label ) {
			$value = (string) $value;
			$n     = (int) ( $counts[ $value ] ?? 0 );
			$on    = 'rating' === $slug ? (string) $chosen === $value : in_array( $value, (array) $chosen, true );
			if ( $n > 0 || $on ) {
				$own    = 'language' === $slug ? Markup::lang_attr( $value, \RoosterLMS\I18n\Names::display_language() ) : '';
				$items .= self::option( 'rating' === $slug ? 'radio' : 'checkbox', $name, $value, $on, $label, $n, ' data-' . esc_attr( $slug ) . '="' . esc_attr( $value ) . '" data-count="' . esc_attr( (string) $n ) . '"' . $own );
			}
		}
		if ( '' === $items ) {
			return '';
		}
		if ( 'rating' === $slug ) {
			$items = self::option( 'radio', $name, '', 0 === $chosen, __( 'All', 'rooster-lms' ), -1, ' data-rating=""' ) . $items;
		}
		return self::group( $slug, self::titles()[ $slug ], $items );
	}

	private static function group_choices( string $slug, array $counts, array|int $chosen, array $names = array() ): array {
		$out = array();
		switch ( $slug ) {
			case 'format':
				$labels = array(
					'self_paced' => __( 'Self-paced', 'rooster-lms' ),
					'online'     => __( 'Live online', 'rooster-lms' ),
					'in_person'  => __( 'In person', 'rooster-lms' ),
					'hybrid'     => __( 'Hybrid', 'rooster-lms' ),
				);
				foreach ( \RoosterLMS\Content\Delivery::cases() as $case ) {
					$out[ $case->slug() ] = $labels[ $case->slug() ] ?? $case->slug();
				}
				break;
			case 'date':
				$months = array_values( array_unique( array_merge( CatalogueGroups::months(), array_map( 'strval', (array) $chosen ) ) ) );
				sort( $months );
				foreach ( $months as $month ) {
					$start = 1 === preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $month ) ? \DateTimeImmutable::createFromFormat( '!Y-m-d', $month . '-01', wp_timezone() ) : false;
					if ( false !== $start ) {
						$out[ $month ] = (string) wp_date( 'F Y', $start->getTimestamp() );
					}
				}
				break;
			case 'location':
				foreach ( array_merge( array_map( 'strval', array_keys( $counts ) ), array_map( 'strval', (array) $chosen ) ) as $city ) {
					$out[ $city ] = $city;
				}
				uasort( $out, static fn( string $a, string $b ): int => \RoosterLMS\I18n\Collate::compare( $a, $b ) );
				break;
			case 'price':
				$out = array(
					'free'    => __( 'Free', 'rooster-lms' ),
					'paid'    => __( 'Paid', 'rooster-lms' ),
					'members' => __( 'Members only', 'rooster-lms' ),
				);
				break;
			case 'rating':
				foreach ( CatalogueGroups::RATINGS as $stars ) {
					/* translators: %s: a number of stars (1 to 4). */
					$out[ (string) $stars ] = sprintf( _n( '%s star and up', '%s stars and up', $stars, 'rooster-lms' ), Format::number( $stars ) );
				}
				break;
			case 'instructor':
				$ids = array_values( array_unique( array_filter( array_map( 'intval', array_merge( array_keys( $counts ), (array) $chosen ) ) ) ) );
				if ( array() !== $ids ) {
					cache_users( $ids );
					$profiles = \RoosterLMS\Persons\Render\StaffLine::profiles( $ids );
					foreach ( $ids as $id ) {
						$user = get_userdata( $id );
						if ( $user instanceof \WP_User ) {
							$named               = (string) ( $profiles[ $id ]['name'] ?? '' );
							$out[ (string) $id ] = '' !== $named ? $named : $user->display_name;
						}
					}
					uasort( $out, static fn( string $a, string $b ): int => \RoosterLMS\I18n\Collate::compare( $a, $b ) );
				}
				break;
			case 'language':
				$default = \RoosterLMS\I18n\Providers::current()->default_language();
				$codes   = CatalogueGroups::languages( array_merge( array_map( 'strval', array_keys( $counts ) ), array_map( 'strval', (array) $chosen ) ) );
				usort( $codes, static fn( string $a, string $b ): int => array( $a !== $default, \RoosterLMS\I18n\Names::native_name( $a ) ) <=> array( $b !== $default, \RoosterLMS\I18n\Names::native_name( $b ) ) );
				foreach ( $codes as $code ) {
					$out[ $code ] = \RoosterLMS\I18n\Names::native_name( $code );
				}
				break;
			case 'duration':
				$out = array(
					'short'  => __( 'Under 3 hours', 'rooster-lms' ),
					'medium' => __( '3 to 8 hours', 'rooster-lms' ),
					'long'   => __( 'Over 8 hours', 'rooster-lms' ),
				);
				break;
			case 'badge':
				$missing = array_diff( array_map( 'intval', (array) $chosen ), array_map( 'intval', array_keys( $names ) ) );
				foreach ( array() === $missing ? array() : Services::course_badges()->all() as $badge ) {
					if ( in_array( $badge->id, $missing, true ) ) {
						$names[ $badge->id ] = array(
							'slug'  => $badge->slug,
							'label' => $badge->label,
						);
					}
				}
				$builtin = Services::course_badges()->builtin_labels();
				$own     = array();
				foreach ( $names as $id => $name ) {
					if ( '' === (string) $name['label'] ) {
						$out[ (string) $id ] = $builtin[ (string) $name['slug'] ] ?? (string) $name['slug'];
					} else {
						$own[ (int) $id ] = (string) $name['label'];
					}
				}
				if ( array() !== $own ) {
					foreach ( Services::strings()->translate_many( \RoosterLMS\I18n\TextObject::BADGE, $own, \RoosterLMS\I18n\Names::display_language(), 'label' ) + $own as $id => $label ) {
						$out[ (string) $id ] = (string) $label;
					}
				}
				break;
		}
		return $out;
	}

	private static function availability_group( CataloguePage $result, string $current ): string {
		$choices = array(
			'now'      => __( 'Available now', 'rooster-lms' ),
			'upcoming' => _x( 'Upcoming', 'course availability: opens later', 'rooster-lms' ),
		);
		$items   = '';
		foreach ( $choices as $value => $label ) {
			$n = (int) ( $result->availability[ $value ] ?? 0 );
			if ( $n > 0 || $value === $current ) {
				$items .= self::option( 'radio', 'rl_avail', $value, $value === $current, $label, $n, ' data-availability="' . esc_attr( $value ) . '" data-count="' . esc_attr( (string) $n ) . '"' );
			}
		}
		if ( '' === $items ) {
			return '';
		}
		$all = self::option( 'radio', 'rl_avail', '', '' === $current, __( 'All', 'rooster-lms' ), -1, ' data-availability=""' );
		return self::group( 'availability', self::titles()['availability'], $all . $items );
	}

	public static function view_switch( string $view, string $own ): string {
		$icons = array(
			'grid' => array( __( 'Grid', 'rooster-lms' ), 'M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4zM14 14h6v6h-6z' ),
			'list' => array( __( 'List', 'rooster-lms' ), 'M4 5h4v4H4zM11 7h9M4 15h4v4H4zM11 17h9' ),
		);
		$html  = '';
		foreach ( $icons as $value => $parts ) {
			$url   = $value === $own ? Request::url( array(), array( self::VIEW_ARG, 'rl_page' ) ) : Request::url( array( self::VIEW_ARG => $value ), array( 'rl_page' ) );
			$html .= '<a class="rooster-lms-view-switch__btn" href="' . esc_url( $url ) . '" data-view="' . esc_attr( $value ) . '" title="' . esc_attr( $parts[0] ) . '"' . ( $value === $view ? ' aria-current="true"' : '' ) . '>'
				. '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path d="' . $parts[1] . '" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg>'
				. '<span class="screen-reader-text">' . esc_html( $parts[0] ) . '</span></a>';
		}
		return '<div class="rooster-lms-view-switch" role="group" aria-label="' . esc_attr__( 'View', 'rooster-lms' ) . '">' . $html . '</div>';
	}

	public static function view( string $own ): string {
		$view = Request::key( self::VIEW_ARG );
		return in_array( $view, array( 'grid', 'list' ), true ) ? $view : $own;
	}

	public static function category( CatalogueRow $row ): string {
		return '' === $row->category ? '' : '<p class="rooster-lms-card__category">' . esc_html( $row->category ) . '</p>';
	}

	public static function footer( CatalogueRow $row, string $access ): string {
		$duration = '' === $row->duration ? '' : '<span class="rooster-lms-card__duration">' . self::icon( 'clock' ) . '<span class="rooster-lms-card__duration-text">' . esc_html( $row->duration ) . '</span></span>';
		if ( '' === $duration && '' === $access ) {
			return '';
		}
		return '<div class="rooster-lms-card__footer">' . ( '' !== $duration ? $duration : '<span class="rooster-lms-card__footer-gap"></span>' ) . $access . '</div>';
	}

	public static function list_footer( string $save, string $access, string $byline ): string {
		if ( '' === $save . $access . $byline ) {
			return '';
		}
		return '<div class="rooster-lms-card__footer rooster-lms-card__footer--list"><span class="rooster-lms-card__footer-start">' . $save . $access . '</span>' . $byline . '</div>';
	}

	public static function meta( CatalogueRow $row, array $levels ): string {
		$parts = '';
		if ( $row->level_id > 0 && isset( $levels[ $row->level_id ] ) ) {
			$parts .= '<li class="rooster-lms-card__meta-level">' . self::icon( 'bars' ) . '<span class="rooster-lms-card__meta-text">' . esc_html( $levels[ $row->level_id ] ) . '</span></li>';
		}
		if ( $row->lessons > 0 ) {
			/* translators: %s: number of lessons. */
			$parts .= '<li class="rooster-lms-card__meta-lessons">' . self::icon( 'lessons' ) . '<span class="rooster-lms-card__meta-text">' . esc_html( sprintf( _n( '%s lesson', '%s lessons', $row->lessons, 'rooster-lms' ), Format::number( $row->lessons ) ) ) . '</span></li>';
		}
		if ( '' !== $row->duration ) {
			$parts .= '<li class="rooster-lms-card__meta-duration">' . self::icon( 'clock' ) . '<span class="rooster-lms-card__meta-text">' . esc_html( $row->duration ) . '</span></li>';
		}
		return '' === $parts ? '' : '<ul class="rooster-lms-card__meta">' . $parts . '</ul>';
	}

	public static function summary( CatalogueRow $row, string $meta, string $access, bool $hearts ): string {
		$save = $hearts ? self::save( $row, true ) : '';
		return '<div class="rooster-lms-card__summary" aria-hidden="true">'
			. self::category( $row )
			. '<p class="rooster-lms-card__summary-title"><a class="rooster-lms-card__summary-link" href="' . esc_url( $row->url ) . '" tabindex="-1">' . esc_html( $row->title ) . '</a></p>'
			. ( '' !== $row->excerpt ? '<p class="rooster-lms-card__summary-text">' . esc_html( $row->excerpt ) . '</p>' : '' )
			. $meta
			. '<p class="rooster-lms-card__summary-cta"><a class="rooster-lms-button rooster-lms-button--primary wp-element-button" href="' . esc_url( $row->url ) . '" tabindex="-1">' . esc_html__( 'Preview this course', 'rooster-lms' ) . '</a></p>'
			. ( '' !== $save || '' !== $access ? '<div class="rooster-lms-card__summary-foot">' . ( '' !== $save ? $save : '<span class="rooster-lms-card__footer-gap"></span>' ) . $access . '</div>' : '' )
			. '</div>';
	}

	public static function save( CatalogueRow $row, bool $untabbed = false ): string {
		if ( null === $row->saved ) {
			return '';
		}
		$heart = View::heart( $row->course_id, $row->saved, $row->title );
		if ( $untabbed ) {
			$heart = str_replace( '<button type="button" class="rooster-lms-heart"', '<button type="button" tabindex="-1" class="rooster-lms-heart"', $heart );
		}
		return '<span class="rooster-lms-card__save" data-rl-wishlist-wrap="' . esc_attr( (string) $row->course_id ) . '">' . $heart
			. '<span class="rooster-lms-card__save-label" data-rl-when="unsaved" data-rl-wishlist-toggle aria-hidden="true"' . ( $row->saved ? ' hidden' : '' ) . '>' . esc_html__( 'Add to wishlist', 'rooster-lms' ) . '</span>'
			. '<span class="rooster-lms-card__save-label" data-rl-when="saved" data-rl-wishlist-toggle aria-hidden="true"' . ( $row->saved ? '' : ' hidden' ) . '>' . esc_html__( 'Remove from wishlist', 'rooster-lms' ) . '</span></span>';
	}

	public static function prices( array $rows ): array {
		$sold = array();
		foreach ( $rows as $row ) {
			if ( $row->offer_product > 0 ) {
				$sold[ $row->course_id ] = $row->offer_product;
			}
		}
		if ( array() === $sold ) {
			return array();
		}
		$prices = apply_filters( 'rooster_lms_catalogue_prices', array(), $sold );
		$out    = array();
		foreach ( is_array( $prices ) ? $prices : array() as $course_id => $html ) {
			if ( isset( $sold[ (int) $course_id ] ) && is_string( $html ) && '' !== trim( $html ) ) {
				$out[ (int) $course_id ] = $html;
			}
		}
		return $out;
	}

	public static function access( CatalogueRow $row, array $prices ): string {
		if ( isset( $prices[ $row->course_id ] ) ) {
			return '<span class="rooster-lms-access rooster-lms-access--price" data-access="price">' . wp_kses_post( $prices[ $row->course_id ] ) . '</span>';
		}
		$kind = match ( \RoosterLMS\Content\EnrolPolicy::tryFrom( $row->enrol_policy ) ) {
			\RoosterLMS\Content\EnrolPolicy::OPEN => array( 'free', __( 'Free', 'rooster-lms' ) ),
			\RoosterLMS\Content\EnrolPolicy::GRANTED => array( 'members', __( 'Members only', 'rooster-lms' ) ),
			\RoosterLMS\Content\EnrolPolicy::APPROVAL => array( 'approval', __( 'On request', 'rooster-lms' ) ),
			default => null,
		};
		if ( null === $kind ) {
			return '';
		}
		return '<span class="rooster-lms-access rooster-lms-access--' . esc_attr( $kind[0] ) . '" data-access="' . esc_attr( $kind[0] ) . '">' . self::icon( 'badge' ) . '<span class="rooster-lms-access__text">' . esc_html( $kind[1] ) . '</span></span>';
	}

	public static function bylines( array $rows ): array {
		$out = array();
		$ids = array_map( static fn( CatalogueRow $r ): int => $r->course_id, $rows );
		if ( array() === $ids ) {
			return array();
		}
		if ( \RoosterLMS\Core\Settings::get( 'catalogue_org_byline' ) ) {
			global $wpdb;
			$orgs = array();
			foreach ( \RoosterLMS\Data\Db::rows(
				SqlPart::of(
					'SELECT oc.course_id, o.name, o.logo_id FROM %i oc JOIN %i o ON o.id = oc.org_id AND o.status = %d AND o.archived_at IS NULL WHERE oc.course_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY oc.course_id, o.id',
					array_merge( array( \RoosterLMS\Data\Db::table( 'org_catalogue' ), \RoosterLMS\Data\Db::table( 'orgs' ), \RoosterLMS\Orgs\OrgStatus::ACTIVE->value ), $ids )
				)
			) as $org ) {
				$orgs[ (int) $org['course_id'] ] ??= $org;
			}
			$logos = array_values( array_filter( array_map( static fn( array $o ): int => (int) $o['logo_id'], $orgs ) ) );
			if ( array() !== $logos ) {
				_prime_post_caches( $logos, false, true );
			}
			foreach ( $orgs as $course_id => $org ) {
				$logo              = (int) $org['logo_id'] > 0 ? (string) wp_get_attachment_image(
					(int) $org['logo_id'],
					array( 24, 24 ),
					false,
					array(
						'class' => 'rooster-lms-card__avatar rooster-lms-card__logo',
						'alt'   => '',
					)
				) : '';
				$out[ $course_id ] = '<span class="rooster-lms-card__byline" data-byline="organisation">' . $logo . '<span class="rooster-lms-card__byline-name">' . esc_html( (string) $org['name'] ) . '</span></span>';
			}
		}
		$rest = array_values( array_diff( $ids, array_keys( $out ) ) );
		if ( array() === $rest ) {
			return $out;
		}
		$staff = Services::course_staff()->instructors( $rest, true );
		$users = array();
		foreach ( $rows as $row ) {
			if ( in_array( $row->course_id, $rest, true ) ) {
				$user = (int) ( $staff[ $row->course_id ][0] ?? $row->author_id );
				if ( $user > 0 ) {
					$users[ $row->course_id ] = $user;
				}
			}
		}
		if ( array() === $users ) {
			return $out;
		}
		cache_users( array_values( array_unique( $users ) ) );
		$profiles = \RoosterLMS\Persons\Render\StaffLine::profiles( array_values( $users ) );
		foreach ( $users as $course_id => $user_id ) {
			$user = get_userdata( $user_id );
			if ( $user instanceof \WP_User ) {
				$out[ $course_id ] = '<span class="rooster-lms-card__byline" data-byline="instructor">' . \RoosterLMS\Persons\Render\StaffLine::picture( $user_id, 24, 'rooster-lms-card__avatar', $profiles )
					. '<span class="rooster-lms-card__byline-name">' . \RoosterLMS\Persons\Render\StaffLine::name( $user, $profiles ) . '</span></span>';
			}
		}
		return $out;
	}

	private static function icon( string $name ): string {
		$path = match ( $name ) {
			'clock' => 'M12 7v5l3 2M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0z',
			'bars' => 'M6 20v-6M12 20V9M18 20V4',
			'badge' => 'M12 3l2.2 1.6 2.7-.1.9 2.6 2.2 1.6-.8 2.6.8 2.6-2.2 1.6-.9 2.6-2.7-.1L12 21l-2.2-1.6-2.7.1-.9-2.6-2.2-1.6.8-2.6-.8-2.6 2.2-1.6.9-2.6 2.7.1zM8.8 12.2l2.2 2.2 4.2-4.4',
			default => 'M4 5h16M4 12h16M4 19h10',
		};
		return '<svg class="rooster-lms-card__icon" viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><path d="' . $path . '" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';
	}
}
