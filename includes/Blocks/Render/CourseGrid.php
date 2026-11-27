<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\CategoryArchive;
use RoosterLMS\Blocks\Context;
use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\PathMarkup;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Categories\Category;
use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\CatalogueFacet;
use RoosterLMS\Content\CataloguePage;
use RoosterLMS\Content\CatalogueQuery;
use RoosterLMS\Core\Settings;
use RoosterLMS\Display\Catalogue;
use RoosterLMS\Display\CataloguePanel;
use RoosterLMS\Display\CatalogueProspectus;
use RoosterLMS\Display\CatalogueSentence;
use RoosterLMS\Display\CourseRow;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\UI\Assets;
use RoosterLMS\UI\CardImage;
use RoosterLMS\UI\EarlyScripts;

defined( 'ABSPATH' ) || exit;

final class CourseGrid {

	private const FILTERS_SCRIPT = '(function(){document.querySelectorAll(".rooster-lms-course-grid.has-filters-toggle").forEach(function(g){if(g.rlFilters){return;}g.rlFilters=1;g.addEventListener("click",function(e){var b=e.target.closest("[data-rl-filters-toggle]");if(!b){return;}e.preventDefault();var open=g.classList.toggle("is-filters-open");b.setAttribute("aria-expanded",open?"true":"false");var p=open?document.getElementById(b.getAttribute("aria-controls")):null;if(p){p.scrollIntoView({block:"start"});}});});})();';

	public const STORE = 'rooster-lms/catalogue';

	public const MODULE = 'rooster-lms-course-grid-view-script-module';

	private const ORDERS = array( 'newest', 'oldest', 'title', 'category', 'popularity', 'featured', 'rating', 'arranged', 'code' );

	public const KEY_GROUPS = array( 'category', 'levels', 'format', 'date', 'location', 'price', 'rating', 'instructor', 'badge', 'availability', 'language', 'duration' );

	public const CARD_STYLES = array( 'classic', 'overlay', 'feature', 'plain' );

	public static function attributes( array $attributes ): array {
		return array(
			'perPage'              => max( 1, min( 48, isset( $attributes['perPage'] ) ? (int) $attributes['perPage'] : 12 ) ),
			'columns'              => max( 1, min( 6, isset( $attributes['columns'] ) ? (int) $attributes['columns'] : 3 ) ),
			'layout'               => isset( $attributes['layout'] ) && 'carousel' === $attributes['layout'] ? 'carousel' : 'grid',
			'cardStyle'            => isset( $attributes['cardStyle'] ) && in_array( $attributes['cardStyle'], self::CARD_STYLES, true ) ? (string) $attributes['cardStyle'] : 'classic',
			'centerLastRow'        => ! empty( $attributes['centerLastRow'] ),
			'orderBy'              => isset( $attributes['orderBy'] ) && in_array( $attributes['orderBy'], self::ORDERS, true ) ? (string) $attributes['orderBy'] : 'newest',
			'show'                 => isset( $attributes['show'] ) && in_array( $attributes['show'], array( 'enrolled', 'related', 'saved' ), true ) ? (string) $attributes['show'] : 'all',
			'showProgress'         => ! isset( $attributes['showProgress'] ) || (bool) $attributes['showProgress'],
			'showExcerpt'          => ! isset( $attributes['showExcerpt'] ) || (bool) $attributes['showExcerpt'],
			'showInstructor'       => ! empty( $attributes['showInstructor'] ),
			'categoryTerm'         => isset( $attributes['categoryTerm'] ) ? max( 0, (int) $attributes['categoryTerm'] ) : 0,
			'includeSubcategories' => ! isset( $attributes['includeSubcategories'] ) || (bool) $attributes['includeSubcategories'],
			'showFilters'          => isset( $attributes['showFilters'] ) && (bool) $attributes['showFilters'],
			'showSort'             => isset( $attributes['showSort'] ) && (bool) $attributes['showSort'],
			'showSearch'           => isset( $attributes['showSearch'] ) && (bool) $attributes['showSearch'],
			'filtersLayout'        => isset( $attributes['filtersLayout'] ) && in_array( $attributes['filtersLayout'], array( 'side', 'sentence' ), true ) ? (string) $attributes['filtersLayout'] : 'top',
			'headingLevel'         => max( 2, min( 6, isset( $attributes['headingLevel'] ) ? (int) $attributes['headingLevel'] : 3 ) ),
			'showBadges'           => ! isset( $attributes['showBadges'] ) || (bool) $attributes['showBadges'],
			'showRating'           => ! isset( $attributes['showRating'] ) || (bool) $attributes['showRating'],
			'showWishlist'         => ! isset( $attributes['showWishlist'] ) || (bool) $attributes['showWishlist'],
			'showLevels'           => isset( $attributes['showLevels'] ) && (bool) $attributes['showLevels'],
			'showHeading'          => ! empty( $attributes['showHeading'] ),
			'heading'              => isset( $attributes['heading'] ) && is_string( $attributes['heading'] ) ? sanitize_text_field( $attributes['heading'] ) : '',
			'view'                 => isset( $attributes['view'] ) && 'list' === $attributes['view'] ? 'list' : 'grid',
			'showViewSwitch'       => ! isset( $attributes['showViewSwitch'] ) || (bool) $attributes['showViewSwitch'],
			'showCategory'         => ! isset( $attributes['showCategory'] ) || (bool) $attributes['showCategory'],
			'showSummary'          => ! isset( $attributes['showSummary'] ) || (bool) $attributes['showSummary'],
			'showPager'            => ! isset( $attributes['showPager'] ) || (bool) $attributes['showPager'],
			'intro'                => isset( $attributes['intro'] ) && is_string( $attributes['intro'] ) ? sanitize_textarea_field( $attributes['intro'] ) : '',
			'filterGroups'         => self::filter_groups( $attributes['filterGroups'] ?? array() ),
			'listDensity'          => isset( $attributes['listDensity'] ) && 'compact' === $attributes['listDensity'] ? 'compact' : 'detailed',
			'showLessonGroups'     => ! isset( $attributes['showLessonGroups'] ) || (bool) $attributes['showLessonGroups'],
			'leadCourse'           => ! empty( $attributes['leadCourse'] ),
			'lead'                 => ! empty( $attributes['leadCourse'] ) || ( isset( $attributes['className'] ) && is_string( $attributes['className'] ) && 1 === preg_match( '/(^|\s)is-style-lead(\s|$)/', $attributes['className'] ) ),
			'courses'              => self::course_ids( $attributes['courses'] ?? array() ),
			'kickers'              => isset( $attributes['kickers'] ) && is_array( $attributes['kickers'] ) ? array_values( array_map( static fn( $k ): string => sanitize_text_field( is_scalar( $k ) ? (string) $k : '' ), $attributes['kickers'] ) ) : array(),
			'kickerAccent'         => isset( $attributes['kickerAccent'] ) && 'ends' === $attributes['kickerAccent'] ? 'ends' : '',
			'kickerLang'           => isset( $attributes['kickerLang'] ) && is_string( $attributes['kickerLang'] ) && 1 === preg_match( '/^[a-z]{2,3}(-[a-z0-9]{2,8})*$/i', trim( $attributes['kickerLang'] ) ) ? trim( $attributes['kickerLang'] ) : '',
			'metaPlace'            => isset( $attributes['metaPlace'] ) && in_array( $attributes['metaPlace'], array( 'after', 'inline', 'end' ), true ) ? (string) $attributes['metaPlace'] : '',
			'showStart'            => ! isset( $attributes['showStart'] ) || (bool) $attributes['showStart'],
			'cardFrame'            => isset( $attributes['cardFrame'] ) && in_array( $attributes['cardFrame'], array( 'ruled', 'row' ), true ) ? (string) $attributes['cardFrame'] : '',
			'showMetaLine'         => ! empty( $attributes['showMetaLine'] ),
			'priceInFoot'          => ! empty( $attributes['priceInFoot'] ),
			'catalogueUrl'         => isset( $attributes['catalogueUrl'] ) && is_string( $attributes['catalogueUrl'] ) ? trim( sanitize_text_field( $attributes['catalogueUrl'] ) ) : '',
			'priceUpTo'            => isset( $attributes['priceUpTo'] ) && is_numeric( $attributes['priceUpTo'] ) ? max( 0, min( 9999999, (int) $attributes['priceUpTo'] ) ) : 0,
			'rowPicture'           => ! empty( $attributes['rowPicture'] ),
			'showTeachers'         => ! empty( $attributes['showTeachers'] ),
			'rowColumns'           => ! empty( $attributes['rowColumns'] ),
			'actionByAccess'       => ! empty( $attributes['actionByAccess'] ),
			'plainCategory'        => ! empty( $attributes['plainCategory'] ),
			'plainCategoryFrom'    => isset( $attributes['plainCategoryFrom'] ) && is_scalar( $attributes['plainCategoryFrom'] ) ? mb_substr( trim( sanitize_text_field( (string) $attributes['plainCategoryFrom'] ) ), 0, 200 ) : '',
		);
	}

	private static function course_ids( $ids ): array {
		$list = is_array( $ids ) ? $ids : ( is_string( $ids ) ? explode( ',', $ids ) : array() );
		return array_slice( array_values( array_unique( array_filter( array_map( static fn( $id ): int => is_numeric( $id ) ? (int) $id : 0, $list ), static fn( int $id ): bool => $id > 0 ) ) ), 0, 48 );
	}

	public static function card_columns( int $n ): string {
		$n     = max( 1, $n );
		$found = array();
		for ( $c = intdiv( $n, 2 ); $c >= 2 && count( $found ) < 2; $c-- ) {
			if ( 0 === $n % $c ) {
				$found[] = $c;
			}
		}
		$found += array( 1, 1 );
		return '--rl-cards-c1:' . $n . ';--rl-cards-c2:' . $found[0] . ';--rl-cards-c3:' . $found[1] . ( $n >= 5 ? ';--rl-cards-min1:var(--rl-cards-min-many, 10.625rem)' : '' );
	}

	public static function filter_groups( $groups ): array {
		$out = array();
		foreach ( is_array( $groups ) ? $groups : ( is_string( $groups ) ? explode( ',', $groups ) : array() ) as $group ) {
			$group = is_string( $group ) ? trim( $group ) : $group;
			$group = is_string( $group ) ? sanitize_key( $group ) : '';
			$group = CataloguePanel::PANEL_KEYS[ $group ] ?? $group;
			if ( in_array( $group, self::KEY_GROUPS, true ) && ! in_array( $group, $out, true ) ) {
				$out[] = $group;
			}
		}
		return $out;
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$prospectus = 'prospectus' === \RoosterLMS\UI\Design::block( 'course-grid' );
		$attributes = self::attributes( $attributes );
		if ( array() !== $attributes['courses'] ) {
			$attributes = array_merge(
				$attributes,
				array(
					'perPage'      => count( $attributes['courses'] ),
					'show'         => 'all',
					'categoryTerm' => 0,
					'showFilters'  => false,
					'showSort'     => false,
					'showSearch'   => false,
					'showPager'    => false,
				)
			);
		}
		$user_id    = get_current_user_id();
		$style      = '--rooster-lms-columns:' . $attributes['columns'];
		if ( $user_id <= 0 && ( Settings::get( 'private_catalogue' ) || in_array( $attributes['show'], array( 'enrolled', 'saved' ), true ) ) ) {
			return '<div ' . Markup::wrapper( 'course-grid', $block, array( 'style' => $style ) ) . '>' . Markup::login_prompt( __( 'Log in to see the courses.', 'rooster-lms' ) ) . '</div>';
		}
		if ( $user_id > 0 ) {
			Interactivity::no_page_cache();
		}
		CategoryArchive::prime();
		$lang    = Switcher::current();
		$repo    = Services::category_repo();
		$own     = array() !== $attributes['courses'] ? 0 : Context::category_id( $attributes, $block, CategoryTaxonomy::COURSE, 'categoryTerm' );
		$related = 0;
		if ( 'related' === $attributes['show'] ) {
			$related = Context::course_id( array(), $block );
			$filings = $related > 0 ? $repo->filings( \RoosterLMS\Content\ObjectType::COURSE, array( $related ) ) : array();
			$own     = (int) ( $filings[ $related ][0] ?? 0 );
			if ( $own <= 0 ) {
				return \RoosterLMS\Display\View::editor_empty( 'course-grid', $block, __( 'No related courses.', 'rooster-lms' ) );
			}
			$attributes['showFilters'] = false;
		}
		$category = $own;
		$current  = null;
		$carousel = 'carousel' === $attributes['layout'];
		$panel     = 'side' === $attributes['filtersLayout'] && $attributes['showFilters'] && ! $carousel && $related <= 0;
		$sentence  = 'sentence' === $attributes['filtersLayout'] && $attributes['showFilters'] && ! $carousel && $related <= 0;
		$key       = $prospectus && ! $panel && ! $sentence && $attributes['showFilters'] && ! $carousel && $related <= 0;
		$grouped   = $panel || $key || $sentence;
		$p_cats    = array();
		$p_levels  = array();
		$p_avail   = '';
		$facet_ids = array();
		$groups    = array(
			'levels'       => false,
			'availability' => false,
		);
		$chosen    = array();
		if ( $grouped ) {
			$repo->tree( CategoryTaxonomy::COURSE );
			$groups   = $sentence ? CatalogueSentence::groups() : ( $key && array() !== $attributes['filterGroups'] ? self::key_groups( $attributes['filterGroups'] ) : self::panel_groups( $attributes['showLevels'] ) );
			$p_cats   = CataloguePanel::picked_categories( $own );
			$p_levels = $groups['levels'] ? Catalogue::picked_levels() : array();
			$p_avail  = $groups['availability'] ? Request::availability() : '';
			$chosen   = self::chosen( $groups );
			if ( $sentence ) {
				list( $p_cats, $chosen ) = CatalogueSentence::narrow( $p_cats, $chosen, $attributes['priceUpTo'] );
			}
			$facet_ids = $sentence ? array() : CataloguePanel::candidates( $own, $p_cats );
		} elseif ( $attributes['showFilters'] ) {
			$repo->tree( CategoryTaxonomy::COURSE );
			$picked = self::picked( $own );
			if ( null !== $picked ) {
				$category = $picked->id;
				$current  = $picked;
			}
			$ids = array_map( static fn( Category $c ): int => $c->id, $repo->children( CategoryTaxonomy::COURSE, $category ) );
			if ( null !== $current ) {
				$ids[] = $current->id;
			}
			if ( array() !== $ids ) {
				Services::category_resolver()->nodes( $ids, $lang );
			}
		}
		$order = $attributes['orderBy'];
		if ( $attributes['showSort'] && '' !== Request::sort() ) {
			$order = Request::sort();
		}
		$page = $related > 0 || $carousel ? 1 : Request::page();
		$s1 = $related <= 0 && $attributes['showFilters'] && ! $grouped ? \RoosterLMS\S1b\Catalogue::from_request() : array(
			'delivery' => $chosen['format'] ?? '',
			'month'    => $chosen['date'] ?? '',
			'city'     => $chosen['location'] ?? '',
		);
		$search = $related <= 0 && ( $attributes['showFilters'] || $attributes['showSearch'] ) ? Request::search() : '';
		$levels    = $grouped ? (bool) $groups['levels'] : $related <= 0 && $attributes['showFilters'] && ( $attributes['showLevels'] || in_array( 'level', (array) Settings::get( 'catalogue_filters' ), true ) );
		$level     = $levels && ! $grouped ? Catalogue::picked_level() : 0;
		$effective = CataloguePanel::effective( $p_cats );
		$result    = Services::course_catalogue()->page(
			$user_id,
			new CatalogueQuery(
				$page,
				$attributes['perPage'] + ( $related > 0 ? 1 : 0 ),
				$order,
				'enrolled' === $attributes['show'],
				$lang,
				$category,
				$attributes['includeSubcategories'],
				$attributes['showFilters'] && ! $sentence,
				$search,
				$s1['delivery'],
				$s1['month'],
				$s1['city'],
				$level,
				'saved' === $attributes['show'],
				$levels,
				$effective,
				$p_levels,
				$p_avail,
				$facet_ids,
				$groups['availability'],
				$chosen['price'] ?? array(),
				(int) ( $chosen['rating'] ?? 0 ),
				$chosen['instructor'] ?? array(),
				$chosen['badge'] ?? array(),
				$sentence ? array() : array_keys( array_filter( array_intersect_key( $groups, array_flip( \RoosterLMS\Content\CatalogueGroups::SLUGS ) ) ) ),
				$chosen['language'] ?? array(),
				$chosen['duration'] ?? array(),
				$attributes['courses']
			)
		);
		$extra     = array(
			'style'      => $style,
			'data-order' => $result->order,
		);
		$catalogue = ! $carousel && $related <= 0 && ( $panel || $key || $attributes['showSearch'] || $attributes['showSort'] );
		$switch    = $catalogue && $attributes['showViewSwitch'];
		$view      = $carousel ? 'grid' : ( $switch && ! $prospectus ? CataloguePanel::view( $attributes['view'] ) : $attributes['view'] );
		$own_card  = 'plain' === $attributes['cardStyle'];
		$index     = $prospectus && 'list' === $view && ! $carousel && ! $own_card;
		$plates    = $prospectus && 'grid' === $view && ! $carousel && ! $own_card;
		$density   = $index ? ( $switch ? CatalogueProspectus::density( $attributes['listDensity'] ) : $attributes['listDensity'] ) : '';
		$list_id   = $index ? wp_unique_id( 'rooster-lms-index-' ) : '';
		$dock      = $panel ? \RoosterLMS\UI\Dock::attributes( \RoosterLMS\UI\Dock::NAV ) : array();
		$facets    = '';
		if ( $panel ) {
			$facets = CataloguePanel::panel( $result, $own, $p_cats, $p_levels, $p_avail, $groups, $lang, $chosen, $dock['data-rl-dock-layout'] );
		} elseif ( $key ) {
			$facets = CataloguePanel::key( $result, $own, $p_cats, $p_levels, $p_avail, $groups, $lang, $chosen, function_exists( 'rooster_device_class' ) && 'mobile' === rooster_device_class(), $list_id );
		} elseif ( $sentence ) {
			$facets = CatalogueSentence::form( $own, (int) ( $p_cats[0] ?? 0 ), $chosen, $groups, $attributes['priceUpTo'], CatalogueSentence::action( $attributes['catalogueUrl'] ), $lang )
				. CatalogueSentence::count( count( $result->rows ), $result->total );
		} elseif ( $attributes['showFilters'] ) {
			$facets = self::facets( $result, $current, $lang ) . ( $levels ? Catalogue::level_facet( $result, $level ) : '' ) . \RoosterLMS\S1b\Catalogue::form( $s1 );
		}
		$side    = $panel;
		$classes = array();
		if ( $carousel ) {
			$classes[]                 = 'is-carousel';
			$extra['data-rl-carousel'] = '';
		} elseif ( $side ) {
			$classes[] = 'has-side-filters has-filters-toggle ' . $dock['class'];
			unset( $dock['class'] );
			$extra += $dock;
		}
		if ( 'list' === $view && ! $side ) {
			$classes[] = 'is-view-list';
		}
		if ( $index ) {
			$classes[] = 'is-index';
		}
		if ( $attributes['leadCourse'] && ! $carousel ) {
			$classes[] = 'is-style-lead';
		}
		if ( 'classic' !== $attributes['cardStyle'] ) {
			$classes[] = 'is-card-' . $attributes['cardStyle'];
		}
		if ( 'plain' === $attributes['cardStyle'] ) {
			if ( '' !== $attributes['cardFrame'] ) {
				$classes[] = 'is-frame-' . $attributes['cardFrame'];
			}
			if ( '' !== $attributes['metaPlace'] ) {
				$classes[] = 'is-meta-' . $attributes['metaPlace'];
			}
			if ( 'row' === $attributes['cardFrame'] && $attributes['rowPicture'] ) {
				$classes[] = 'has-row-picture';
			}
			if ( 'row' === $attributes['cardFrame'] && $attributes['rowColumns'] ) {
				$classes[] = 'has-row-columns';
			}
		}
		if ( $attributes['centerLastRow'] && ! $carousel ) {
			$classes[] = 'is-centered';
		}
		if ( array() !== $classes ) {
			$extra['class'] = implode( ' ', $classes );
		}
		if ( '' !== $search ) {
			$extra['data-search'] = $search;
		}
		if ( null !== $result->category ) {
			$extra['data-category'] = $result->category->id;
		} elseif ( 1 === count( $effective ) ) {
			$extra['data-category'] = $effective[0];
		}
		$live   = ! $carousel && $related <= 0;
		$region = $live ? 'rooster-lms-catalogue-' . substr( md5( (string) wp_json_encode( $attributes ) ), 0, 10 ) : '';
		if ( $live ) {
			$extra += array(
				'data-wp-interactive'     => self::STORE,
				'data-wp-init'            => 'callbacks.init',
				'data-wp-on--submit'      => 'actions.submit',
				'data-wp-on--change'      => 'actions.change',
				'data-wp-on--click'       => 'actions.click',
				'data-wp-on--pointerover' => 'actions.intent',
				'data-wp-on--focusin'     => 'actions.intent',
			);
			if ( ! $side ) {
				$extra['data-wp-router-region'] = $region;
			}
			wp_enqueue_script_module( self::MODULE );
		}
		if ( $live && $side ) {
			$facets = (string) preg_replace( '#<form class="rooster-lms-catalogue-filters"#', '<form class="rooster-lms-catalogue-filters" data-wp-interactive="' . self::STORE . '" data-wp-router-region="' . esc_attr( $region ) . '-filters" data-wp-class--is-live="state.live"', $facets, 1 );
			$facets = (string) preg_replace( '#<button type="submit"[^>]*>[^<]*</button>#', '<noscript>$0</noscript>', $facets, 1 );
		}
		$wrapper = Markup::wrapper( 'course-grid', $block, $extra );
		$rows    = $result->rows;
		if ( $related > 0 ) {
			$rows = array_slice( array_values( array_filter( $rows, static fn( $row ): bool => $row->course_id !== $related ) ), 0, $attributes['perPage'] );
		}
		$end = ( $attributes['showSort'] ? self::sort_form( $order, $category > 0, $prospectus ) : '' );
		if ( $prospectus ) {
			$end .= ( $switch && $index ? CatalogueProspectus::density_switch( $density, $attributes['listDensity'] ) : '' ) . ( $catalogue ? CatalogueProspectus::count( $result->total ) : '' );
		} elseif ( $switch ) {
			$end .= CataloguePanel::view_switch( $view, $attributes['view'] );
		}
		if ( $side ) {
			$panel_id = wp_unique_id( 'rooster-lms-filters-' );
			$facets   = (string) preg_replace( '#^<aside\b([^>]*)>#', '<aside$1 id="' . esc_attr( $panel_id ) . '">', $facets, 1 );
			$picked   = count( $p_cats ) + count( $p_levels ) + ( '' !== $p_avail ? 1 : 0 ) + array_sum( array_map( static fn( $v ): int => count( (array) $v ), $chosen ) );
			$end      = '<a href="#' . esc_attr( $panel_id ) . '" class="rooster-lms-button rooster-lms-button--outline rooster-lms-catalogue-toolbar__filters" data-rl-filters-toggle aria-controls="' . esc_attr( $panel_id ) . '" aria-expanded="false">'
				. esc_html(
					$picked > 0
						/* translators: %s: number of filters chosen. */
						? sprintf( __( 'Filters (%s)', 'rooster-lms' ), Format::number( $picked ) )
						: __( 'Filters', 'rooster-lms' )
				) . '</a>' . $end;
		}
		$start   = $attributes['showSearch'] ? self::search_form( $search, $prospectus ) : '';
		$toolbar = '' === $start . $end ? '' : '<div class="rooster-lms-catalogue-toolbar">' . $start . ( '' !== $end ? ( $prospectus ? $end : '<div class="rooster-lms-catalogue-toolbar__end">' . $end . '</div>' ) : '' ) . '</div>';
		if ( '' !== $toolbar ) {
			Assets::enqueue_front();
		}
		$title = $attributes['showHeading'] ? ( '' !== $attributes['heading'] ? $attributes['heading'] : ( $related > 0 ? __( 'Related courses', 'rooster-lms' ) : '' ) ) : '';
		$head  = ( '' !== $title ? '<h2 class="rooster-lms-course-grid__heading">' . esc_html( $title ) . '</h2>' : '' )
			. ( '' !== $attributes['intro'] ? '<p class="rooster-lms-course-grid__intro">' . esc_html( $attributes['intro'] ) . '</p>' : '' );
		if ( $side ) {
			$open = '<div ' . $wrapper . '>' . $facets . '<div class="rooster-lms-course-grid__main' . ( 'list' === $view ? ' is-view-list' : '' ) . '"' . ( $live ? ' data-wp-interactive="' . self::STORE . '" data-wp-router-region="' . esc_attr( $region ) . '-main"' : '' ) . '>' . $toolbar;
		} elseif ( $sentence ) {
			$open = '<div ' . $wrapper . '>' . $head . $toolbar . $facets;
			$head = '';
		} elseif ( $prospectus ) {
			$open = '<div ' . $wrapper . '>' . ( '' !== $head ? '<div class="rooster-lms-course-grid__head">' . $head . '</div>' : '' ) . $facets . $toolbar;
			$head = '';
		} else {
			$open = '<div ' . $wrapper . '>' . $toolbar . $facets;
		}
		$close = $side ? EarlyScripts::after( '</div></div>', self::FILTERS_SCRIPT ) : '</div>';
		if ( array() === $rows && $related > 0 ) {
			return \RoosterLMS\Display\View::editor_empty( 'course-grid', $block, __( 'No related courses.', 'rooster-lms' ) );
		}
		$open .= $head;
		if ( array() === $rows && $sentence ) {
			return $open . CatalogueSentence::empty_state() . $close;
		}
		if ( array() === $rows && $index && $catalogue ) {
			return $open . CatalogueProspectus::empty_state( $search, (int) $attributes['headingLevel'] ) . $close;
		}
		if ( array() === $rows ) {
			$none = '' !== $search
				/* translators: %s: the words searched. */
				? sprintf( __( 'No courses match "%s".', 'rooster-lms' ), $search )
				: ( $related > 0 ? __( 'No related courses.', 'rooster-lms' ) : __( 'No courses found.', 'rooster-lms' ) );
			$saved = '' === $search && 0 === $related && 'saved' === $attributes['show'];
			return $open . ( $saved ? \RoosterLMS\UI\Ui::empty_state( __( 'No saved courses yet', 'rooster-lms' ), __( 'Use the heart on a course to save it.', 'rooster-lms' ) ) : Markup::notice( $none ) ) . $close;
		}
		$paths = array();
		if ( $user_id > 0 ) {
			$with = array();
			foreach ( $rows as $row ) {
				if ( $row->prereq_count > 0 ) {
					$with[] = $row->course_id;
				}
			}
			$paths = array() === $with ? array() : Services::prerequisite_paths()->for_courses( $user_id, $with, $lang );
		}
		$n          = PathMarkup::instance();
		$cards      = '';
		$principals = $attributes['showInstructor'] && ! $index && ! $plates ? self::principals( $rows, ! $prospectus ) : array();
		$teachers   = $attributes['showInstructor'] && ( $index || $plates ) ? CatalogueProspectus::teachers( $rows ) : array();
		$facts      = $index || $plates ? CatalogueProspectus::facts( $rows ) : array();
		$depts      = $index && 'code' === $result->order ? CatalogueProspectus::departments( $rows, $lang ) : array();
		$lead_parts = $plates && $attributes['lead'] && $attributes['showLessonGroups'] && isset( $rows[0] ) && 1 === $page ? CatalogueProspectus::sections( (int) $rows[0]->course_id ) : array();
		$last_dept  = -1;
		$plain = 'plain' === $attributes['cardStyle'] && ! $carousel;
		$meta_line = $attributes['showMetaLine'] && 'list' !== $view && ! $index && ! $plates && ( $plain || 'overlay' === $attributes['cardStyle'] );
		$s1_facts = \RoosterLMS\S1b\Catalogue::facts( array_map( static fn( $row ): int => (int) $row->course_id, $rows ) );
		$badges   = \RoosterLMS\S1b\Catalogue::badges( $s1_facts, ! $meta_line );
		$delivery = $meta_line ? \RoosterLMS\S1b\Catalogue::delivery( $s1_facts ) : array();
		$labels = $attributes['showBadges'] ? Catalogue::badge_labels( $rows ) : array();
		$classic = 'classic' === $attributes['cardStyle'] && ! $carousel;
		$summary = $catalogue && $classic && 'grid' === $view && $attributes['showSummary'];
		$level_l = array();
		$used    = array_values( array_unique( array_filter( array_map( static fn( $row ): int => (int) $row->level_id, $rows ) ) ) );
		if ( ( $summary || 'list' === $view ) && array() !== $used ) {
			$with    = array_values( array_filter( Services::course_levels()->active(), static fn( $l ): bool => in_array( $l->id, $used, true ) ) );
			$level_l = array() === $with ? array() : Services::course_levels()->labels( $with );
		}
		if ( $summary ) {
			Assets::enqueue_front();
		}
		$listing = 'list' === $view;
		$index   = $listing && $prospectus && ! $own_card;
		$overlay_meta = 'overlay' === $attributes['cardStyle'] && $meta_line;
		$prices       = $classic || $listing || $plates || $plain || $overlay_meta ? CataloguePanel::prices( $rows ) : array();
		$bylines = $listing && ! $index ? CataloguePanel::bylines( $rows ) : array();

		$row_frame    = $plain && ! $listing && 'row' === $attributes['cardFrame'];
		$row_teachers = $plain && ! $listing && $attributes['showTeachers'] ? CourseRow::teachers( $rows ) : array();
		$row_cells    = $row_frame && $attributes['rowColumns'] ? CourseRow::cells( $rows ) : array();

		$plain_facts = $plain && ! $listing && ( 'end' === $attributes['metaPlace'] || ( $attributes['actionByAccess'] && $attributes['showStart'] ) ) ? CourseRow::facts( $rows ) : array();
		$plain_tabs  = $plain && ! $listing && $attributes['plainCategory'] && '' !== $attributes['plainCategoryFrom'] ? CourseRow::categories_from( $rows, $attributes['plainCategoryFrom'], $lang, \RoosterLMS\I18n\Providers::current()->default_language() ) : array();
		$scoped = $attributes['showProgress'] ? Services::progress_repo()->scoped()->for_learner( $user_id, array_map( static fn( $row ): int => (int) $row->course_id, array_filter( $rows, static fn( $row ): bool => EnrolmentStatus::ACTIVE === $row->enrolment_status && null !== $row->progress_status ) ) ) : array();
		$first_row = 'related' !== $attributes['show'] && CardImage::lead() ? ( $listing ? 1 : $attributes['columns'] ) : 0;
		$at        = 0;
		foreach ( $rows as $row ) {
			$lock = '';
			$desc = '';
			if ( isset( $paths[ $row->course_id ] ) && $paths[ $row->course_id ]->locked ) {
				$lock_id = 'rooster-lms-lock-' . $n . '-' . $row->course_id;
				$lock    = PathMarkup::compact( $paths[ $row->course_id ], $lang, 'card', $lock_id, $row->url );
				$desc    = '' !== $lock ? ' aria-describedby="' . esc_attr( $lock_id ) . '"' : '';
			}
			$enrolled = EnrolmentStatus::ACTIVE === $row->enrolment_status && null !== $row->progress_status;
			$attrs    = ' data-course="' . esc_attr( (string) $row->course_id ) . '"';
			if ( $enrolled ) {
				$attrs .= ' data-status="' . esc_attr( \RoosterLMS\UI\States::word( $row->progress_status->slug() ) ) . '" data-percent="' . esc_attr( (string) $row->percent ) . '"';
			}
			if ( null !== $row->learners ) {
				$attrs .= ' data-learners="' . esc_attr( (string) $row->learners ) . '"';
			}
			$lead  = $plates && $attributes['lead'] && 0 === $at && 1 === $page;
			$image = $index || $plates || null === $row->thumbnail_id ? '' : '<a class="rooster-lms-card__image" href="' . esc_url( $row->url ) . '" tabindex="-1" aria-hidden="true">'
				. CardImage::html( $row->thumbnail_id, 'medium_large', $at, $first_row ) . '</a>';
			$picture = $plates && null !== $row->thumbnail_id ? CardImage::html( $row->thumbnail_id, $lead ? 'large' : 'medium_large', $at, $first_row ) : '';
			++$at;
			$category = $attributes['showCategory'] && 'feature' !== $attributes['cardStyle'] ? CataloguePanel::category( $row ) : '';
			$title    = '<h' . (int) $attributes['headingLevel'] . ' class="rooster-lms-card__title"><a class="rooster-lms-card__title-link" href="' . esc_url( $row->url ) . '"' . $desc . '>' . esc_html( $row->title ) . '</a></h' . (int) $attributes['headingLevel'] . '>';
			$pills  = ( $badges[ $row->course_id ] ?? '' ) . Catalogue::pills( $row, $labels, $attributes['showBadges'] );
			$rating = $attributes['showRating'] ? Catalogue::rating( $row ) : '';
			$access = $classic || $listing ? CataloguePanel::access( $row, $prices ) : '';
			$excerpt  = $attributes['showExcerpt'] && '' !== $row->excerpt && ( $listing || ! $catalogue || ! $classic ) ? '<p class="rooster-lms-card__excerpt">' . esc_html( $row->excerpt ) . '</p>' : '';
			$meta     = $summary || $listing ? CataloguePanel::meta( $row, $level_l ) : '';
			$learners = null === $row->learners ? '' : '<p class="rooster-lms-card__learners">' . esc_html( Markup::learners_text( $row->learners ) ) . '</p>';
			$bar = $attributes['showProgress'] && $enrolled && ( ! isset( $scoped[ $row->course_id ] ) || $scoped[ $row->course_id ]->counts() )
				? Markup::bar( isset( $scoped[ $row->course_id ] ) ? $scoped[ $row->course_id ]->percent() : $row->percent )
				: '';
			if ( $index ) {
				if ( array() !== $depts || 'code' === $result->order ) {
					$dept = $depts[ $row->course_id ] ?? array(
						'id'   => 0,
						'name' => __( 'Other courses', 'rooster-lms' ),
						'lang' => '',
					);
					if ( $dept['id'] !== $last_dept && ( $dept['id'] > 0 || $last_dept > 0 ) ) {
						$cards .= CatalogueProspectus::department_row( $dept, $row->code, $lang );
					}
					$last_dept = $dept['id'];
				}
				$card = CatalogueProspectus::row( $row, $title, $teachers[ $row->course_id ] ?? '', CatalogueProspectus::flags( $row, $labels, $attributes['showBadges'] ) . $lock, $facts[ $row->course_id ] ?? array(), $level_l, CatalogueProspectus::access( $row, $prices ), $bar, $attributes['showWishlist'] ? Catalogue::heart( $row ) : '' );
			} elseif ( $plates ) {
				$card = CatalogueProspectus::plate( $row, $title, $picture, $teachers[ $row->course_id ] ?? '', $facts[ $row->course_id ] ?? array(), $lead, $lead ? $lead_parts : array(), CatalogueProspectus::access( $row, $prices ), $bar, CatalogueProspectus::flags( $row, $labels, $attributes['showBadges'] ) . $lock );
			} elseif ( $plain && ! $listing ) {
				$place = $at - 1;
				$card  = self::plain_card(
					$row,
					$title,
					$prices,
					$attributes['showExcerpt'],
					array(
						'kicker'   => (string) ( $attributes['kickers'][ $place ] ?? '' ),
						'accent'   => 'ends' === $attributes['kickerAccent'] && ( 0 === $place || count( $rows ) - 1 === $place ),
						'lang'     => $attributes['kickerLang'],
						'after'    => 'after' === $attributes['metaPlace'],
						'inline'   => 'inline' === $attributes['metaPlace'],
						'start'    => $attributes['showStart'],
						'line'     => $meta_line,
						'delivery' => (string) ( $delivery[ $row->course_id ] ?? '' ),
						'foot'     => $attributes['priceInFoot'],
						'picture'  => $row_frame && $attributes['rowPicture'] ? CourseRow::picture( $row, $place, $first_row ) : '',
						'teachers' => (string) ( $row_teachers[ $row->course_id ] ?? '' ),
						'cells'    => (string) ( $row_cells[ $row->course_id ] ?? '' ),
						'words'    => $row_frame && ( $attributes['rowPicture'] || $attributes['showTeachers'] ),
						'category' => ! $attributes['plainCategory'] ? '' : ( isset( $plain_tabs[ $row->course_id ] ) ? '<p class="rooster-lms-card__category">' . esc_html( $plain_tabs[ $row->course_id ] ) . '</p>' : CataloguePanel::category( $row ) ),
						'end'      => 'end' === $attributes['metaPlace'] ? CourseRow::end_line( $row, $plain_facts[ $row->course_id ] ?? null ) : '',
						'action'   => $attributes['actionByAccess'] && $attributes['showStart'] ? CourseRow::action( $row, $plain_facts[ $row->course_id ] ?? null, $prices, $enrolled ) : '',
					)
				) . $lock;
			} elseif ( $listing ) {
				$card = '<div class="rooster-lms-card__media">' . $image
					. '<p class="rooster-lms-card__preview"><a class="rooster-lms-button rooster-lms-button--primary wp-element-button" href="' . esc_url( $row->url ) . '">' . esc_html__( 'Preview this course', 'rooster-lms' ) . '</a></p></div>'
					. '<div class="rooster-lms-card__body">' . $category . $title . $pills . $rating . $meta . $excerpt . $learners . $bar . $lock
					. CataloguePanel::list_footer( $attributes['showWishlist'] ? CataloguePanel::save( $row ) : '', $access, $bylines[ $row->course_id ] ?? '' )
					. '</div>';
			} else {
				$card = $image . $category . $title . $pills . $rating
					. ( $attributes['showWishlist'] ? Catalogue::heart( $row ) : '' )
					. ( $principals[ $row->course_id ] ?? '' )
					. $excerpt . $learners . $bar
					. ( $overlay_meta ? '<p class="rooster-lms-card__meta-line">' . self::meta_line( $row, (string) ( $delivery[ $row->course_id ] ?? '' ), self::price_words( $row, $prices ) ) . '</p>' : '' )
					. ( 'feature' === $attributes['cardStyle'] ? '<p class="rooster-lms-card__cta"><a class="rooster-lms-button rooster-lms-button--primary" href="' . esc_url( $row->url ) . '">' . esc_html__( 'View course', 'rooster-lms' ) . '</a></p>' : '' )
					. $lock
					. ( $classic ? CataloguePanel::footer( $row, $access ) : '' )
					. ( $summary ? CataloguePanel::summary( $row, $meta, $access, $attributes['showWishlist'] ) : '' );
			}
			$kind   = $index ? ' rooster-lms-index__row' : ( $plates ? ' rooster-lms-plate' . ( $lead ? ' rooster-lms-plate--lead' : '' ) : '' );
			$kind  .= ( ( $plain && ! $listing ) || 'overlay' === $attributes['cardStyle'] ) && ! $attributes['showStart'] ? ' is-linked' : '';
			$cards .= '<li class="rooster-lms-card' . $kind . '"' . $attrs . ( '' !== $lock ? ' data-locked="true"' : '' ) . '>' . $card . '</li>';
		}
		if ( $carousel ) {
			Assets::enqueue_front();
			Assets::enqueue_part( Assets::UI_CAROUSEL );
			$list = wp_unique_id( 'rooster-lms-carousel-' );
			return $open
				. '<div class="rooster-lms-carousel__nav">'
				. '<button type="button" class="rooster-lms-carousel__prev" aria-controls="' . esc_attr( $list ) . '" disabled><span aria-hidden="true">&lsaquo;</span><span class="screen-reader-text">' . esc_html__( 'Previous courses', 'rooster-lms' ) . '</span></button>'
				. '<button type="button" class="rooster-lms-carousel__next" aria-controls="' . esc_attr( $list ) . '"><span aria-hidden="true">&rsaquo;</span><span class="screen-reader-text">' . esc_html__( 'Next courses', 'rooster-lms' ) . '</span></button>'
				. '</div><ul class="rooster-lms-course-grid__list rooster-lms-course-grid__list--carousel" id="' . esc_attr( $list ) . '" tabindex="0" aria-label="' . esc_attr__( 'Courses', 'rooster-lms' ) . '">' . $cards . '</ul>' . $close;
		}
		$counted = ! $listing && ! $carousel && ( $plain || ( 'overlay' === $attributes['cardStyle'] && array() !== $attributes['courses'] ) );
		$list    = '<ul class="rooster-lms-course-grid__list' . ( $counted ? ' is-counted' : '' ) . '"' . ( $counted ? ' style="' . esc_attr( self::card_columns( count( $rows ) ) ) . '"' : '' ) . ( $summary ? ' data-rl-summaries' : '' ) . ( $live ? ' data-wp-class--is-busy="state.busy" data-wp-bind--aria-busy="state.busy"' : '' )
			. ( $index ? ' id="' . esc_attr( $list_id ) . '" data-density="' . esc_attr( $density ) . '"' : '' ) . '>' . $cards . '</ul>';
		$pager = $related > 0 || ! $attributes['showPager'] || ( $plates && $attributes['lead'] ) ? '' : ( $index ? CatalogueProspectus::more( count( $rows ), $result->total, $page, $result->pages ) : Markup::pager( $page, $result->pages ) );
		return $open . ( $index ? '<div class="rooster-lms-index__body">' . CatalogueProspectus::columns() . $list . '</div>' : $list ) . $pager . $close;
	}

	private static function plain_card( $row, string $title, array $prices, bool $excerpt, array $opts = array() ): string {
		$opts    += array(
			'kicker'   => '',
			'accent'   => false,
			'lang'     => '',
			'after'    => false,
			'inline'   => false,
			'start'    => true,
			'line'     => false,
			'delivery' => '',
			'foot'     => false,
			'picture'  => '',
			'teachers' => '',
			'cells'    => '',
			'words'    => false,
			'category' => '',
			'end'      => '',
			'action'   => '',
		);
		$cells    = (string) $opts['cells'];
		$end      = (string) $opts['end'];
		$price    = self::price_words( $row, $prices );
		$in_line  = $opts['line'] && ! $opts['foot'] && '' === $cells && '' === $end;
		$meta     = '' !== $cells || '' !== $end ? '' : ( $opts['line'] ? self::meta_line( $row, (string) $opts['delivery'], $in_line ? $price : '' ) : esc_html( implode( ' · ', self::meta_parts( $row ) ) ) );
		$close = $opts['inline'] && '' !== $meta ? strrpos( $title, '</h' ) : false;
		if ( false !== $close ) {
			$title = substr_replace( $title, '<span class="rooster-lms-card__meta-inline"><span aria-hidden="true"> · </span>' . $meta . '</span>', $close, 0 );
			$meta  = '';
		}
		$line     = ( '' !== $meta ? '<p class="rooster-lms-card__meta-line">' . $meta . '</p>' : '' )
			. ( ! empty( $row->upcoming ) ? '<p class="rooster-lms-card__soon">' . esc_html__( 'Coming soon', 'rooster-lms' ) . '</p>' : '' );
		$kicker   = '' !== $opts['kicker'] ? '<p class="rooster-lms-card__kicker' . ( $opts['accent'] ? ' is-accent' : '' ) . '"' . ( '' !== $opts['lang'] ? ' lang="' . esc_attr( $opts['lang'] ) . '"' : '' ) . '>' . esc_html( $opts['kicker'] ) . '</p>' : '';
		$action   = '' !== (string) $opts['action'] ? (string) $opts['action'] : '<a class="rooster-lms-card__start" href="' . esc_url( $row->url ) . '">' . esc_html__( 'Start course', 'rooster-lms' ) . '</a>';
		$foot     = ( $in_line ? '' : '<span class="rooster-lms-card__price">' . $price . '</span>' )
			. ( $opts['start'] ? $action : '' );
		$words    = $title . $opts['teachers'];
		$under    = $opts['after'] || '' !== $end;
		return $opts['picture']
			. $opts['category']
			. ( $under ? '' : $line )
			. $kicker
			. ( $opts['words'] ? '<div class="rooster-lms-card__words">' . $words . '</div>' : $words )
			. ( $under ? $line : '' )
			. $cells
			. ( $excerpt && '' !== (string) $row->excerpt ? '<p class="rooster-lms-card__excerpt">' . esc_html( (string) $row->excerpt ) . '</p>' : '' )
			. ( '' !== $end ? '<p class="rooster-lms-card__meta-line rooster-lms-card__meta-end">' . $end . '</p>' : '' )
			. ( '' !== $foot ? '<div class="rooster-lms-card__foot">' . $foot . '</div>' : '' );
	}

	private static function meta_line( $row, string $delivery, string $price ): string {
		$parts = array_map( 'esc_html', self::meta_parts( $row ) );
		if ( '' !== $delivery ) {
			$parts[] = esc_html( $delivery );
		}
		if ( '' !== $price ) {
			$parts[] = $price;
		}
		return implode( ' · ', $parts );
	}

	private static function meta_parts( $row ): array {
		$meta = array();
		if ( (int) $row->lessons > 0 ) {
			/* translators: %s: number of lessons. */
			$meta[] = sprintf( _n( '%s lesson', '%s lessons', (int) $row->lessons, 'rooster-lms' ), Format::number( (int) $row->lessons ) );
		}
		if ( '' !== (string) $row->duration ) {
			$meta[] = (string) $row->duration;
		}
		return $meta;
	}

	private static function price_words( $row, array $prices ): string {
		if ( isset( $prices[ $row->course_id ] ) ) {
			return wp_kses_post( $prices[ $row->course_id ] );
		}
		return esc_html(
			match ( \RoosterLMS\Content\EnrolPolicy::tryFrom( $row->enrol_policy ) ) {
				\RoosterLMS\Content\EnrolPolicy::OPEN => __( 'Free', 'rooster-lms' ),
				\RoosterLMS\Content\EnrolPolicy::GRANTED => __( 'Members only', 'rooster-lms' ),
				\RoosterLMS\Content\EnrolPolicy::APPROVAL => __( 'On request', 'rooster-lms' ),
				default => '',
			}
		);
	}

	private static function principals( array $rows, bool $picture = true ): array {
		$ids = array();
		foreach ( $rows as $row ) {
			$ids[] = (int) $row->course_id;
		}
		$staff = array() === $ids ? array() : Services::course_staff()->instructors( $ids, true );
		$users = array();
		foreach ( $staff as $list ) {
			$users[] = (int) $list[0];
		}
		if ( array() === $users ) {
			return array();
		}
		cache_users( array_values( array_unique( $users ) ) );
		$profiles = \RoosterLMS\Persons\Render\StaffLine::profiles( $users );
		$out      = array();
		foreach ( $staff as $course_id => $list ) {
			$user = get_userdata( (int) $list[0] );
			if ( $user instanceof \WP_User ) {
				$out[ (int) $course_id ] = '<p class="rooster-lms-card__instructor">' . ( $picture ? \RoosterLMS\Persons\Render\StaffLine::picture( $user->ID, 24, 'rooster-lms-card__avatar', $profiles ) : '' )
					. '<span class="rooster-lms-card__instructor-name">' . \RoosterLMS\Persons\Render\StaffLine::name( $user, $profiles ) . '</span></p>';
			}
		}
		return $out;
	}

	private static function picked( int $own ): ?Category {
		$id = Request::category();
		if ( $id <= 0 || $id === $own ) {
			return null;
		}
		$repo     = Services::category_repo();
		$category = $repo->get( $id );
		if ( null === $category || ! $category->is_active() || CategoryTaxonomy::COURSE !== $category->taxonomy ) {
			return null;
		}
		if ( $own > 0 && ! in_array( $own, $repo->ancestor_ids_many( array( $id ) )[ $id ] ?? array(), true ) ) {
			return null;
		}
		return $category;
	}

	private static function facets( CataloguePage $result, ?Category $current, string $lang ): string {
		if ( array() === $result->facets && null === $current ) {
			return '';
		}
		$items = '<li class="rooster-lms-facets__all' . ( null === $current ? ' is-current' : '' ) . '"><a class="rooster-lms-facets__link" href="'
			. esc_url( Request::url( array(), array( 'rl_cat', 'rl_page' ) ) ) . '"' . ( null === $current ? ' aria-current="page"' : '' ) . '>' . esc_html__( 'All courses', 'rooster-lms' ) . '</a></li>';
		if ( null !== $current ) {
			$node = Services::category_resolver()->nodes( array( $current->id ), $lang )[ $current->id ] ?? null;
			if ( null !== $node ) {
				$items .= '<li class="rooster-lms-facets__current is-current" data-category="' . esc_attr( (string) $current->id ) . '" data-count="' . esc_attr( (string) $result->total ) . '">'
					. '<span class="rooster-lms-facets__name" aria-current="page"' . Markup::lang_attr( $node->lang, $lang ) . '>' . esc_html( $node->name ) . '</span> <span class="rooster-lms-facets__count">(' . esc_html( Format::number( $result->total ) ) . ')</span></li>';
			}
		}
		foreach ( $result->facets as $facet ) {
			if ( ! $facet instanceof CatalogueFacet ) {
				continue;
			}
			$items .= '<li class="rooster-lms-facets__item" data-category="' . esc_attr( (string) $facet->category_id ) . '" data-count="' . esc_attr( (string) $facet->count ) . '">'
				. '<a class="rooster-lms-facets__link" href="' . esc_url( Request::url( array( 'rl_cat' => $facet->category_id ), array( 'rl_page' ) ) ) . '"' . Markup::lang_attr( $facet->lang, $lang ) . '>' . esc_html( $facet->name ) . '</a>'
				. ' <span class="rooster-lms-facets__count">(' . esc_html( Format::number( $facet->count ) ) . ')</span></li>';
		}
		return '<nav class="rooster-lms-facets" aria-label="' . esc_attr__( 'Categories', 'rooster-lms' ) . '"><ul class="rooster-lms-facets__list">' . $items . '</ul></nav>';
	}

	private static function search_form( string $search, bool $prospectus = false ): string {
		$id     = wp_unique_id( 'rooster-lms-archive-search-' );
		$hidden = '';
		foreach ( Request::view_args() as $key => $value ) {
			if ( in_array( $key, array( 'search', 'rl_page' ), true ) ) {
				continue;
			}
			$hidden .= '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '">';
		}
		$hidden .= CataloguePanel::hidden_lists( array( 'rl_page' ) );
		if ( $prospectus ) {
			$clear = '' !== $search ? '<a class="rooster-lms-archive-search__clear rooster-lms-catalogue-reset" href="' . esc_url( Request::url( array(), array( 'search', 'rl_page' ) ) ) . '">' . esc_html__( 'Clear', 'rooster-lms' ) . '<span class="screen-reader-text"> ' . esc_html__( 'the search', 'rooster-lms' ) . '</span></a>' : '';
			return '<form class="rooster-lms-archive-search" role="search" method="get" action="' . esc_url( Request::base() ) . '" aria-label="' . esc_attr__( 'Search courses', 'rooster-lms' ) . '">' . $hidden
				. '<label class="rooster-lms-archive-search__label" for="' . esc_attr( $id ) . '">' . esc_html__( 'Search', 'rooster-lms' ) . '</label>'
				. '<input class="rooster-lms-input" type="search" id="' . esc_attr( $id ) . '" name="search" maxlength="100" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'A course or a code', 'rooster-lms' ) . '" autocomplete="off" enterkeyhint="search">'
				. $clear . '</form>';
		}
		$clear = '';
		if ( '' !== $search ) {
			$clear = '<a class="rooster-lms-button rooster-lms-button--outline rooster-lms-archive-search__clear" href="' . esc_url( Request::url( array(), array( 'search', 'rl_page' ) ) ) . '">'
				. '<span class="rooster-lms-archive-search__x" aria-hidden="true">' . \RoosterLMS\Elementor\CourseSearch::icon( 'close' ) . '</span>'
				. '<span class="rooster-lms-archive-search__clear-label">' . esc_html__( 'Clear the search', 'rooster-lms' ) . '</span></a>';
		}
		return '<form class="rooster-lms-archive-search" role="search" method="get" action="' . esc_url( Request::base() ) . '">' . $hidden
			. '<div class="rooster-lms-input-group">'
			. '<label class="screen-reader-text" for="' . esc_attr( $id ) . '">' . esc_html__( 'Search courses', 'rooster-lms' ) . '</label>'
			. '<input class="rooster-lms-input" type="search" id="' . esc_attr( $id ) . '" name="search" maxlength="100" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'Search courses…', 'rooster-lms' ) . '">'
			. '<button type="submit" class="rooster-lms-button rooster-lms-button--primary wp-element-button rooster-lms-archive-search__go" title="' . esc_attr__( 'Search', 'rooster-lms' ) . '">'
			. '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path d="M11 18a7 7 0 1 0 0-14 7 7 0 0 0 0 14zM20 20l-4-4" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>'
			. '<span class="screen-reader-text">' . esc_html__( 'Search', 'rooster-lms' ) . '</span></button>'
			. '</div>' . $clear
			. '</form>';
	}

	private static function sort_form( string $order, bool $has_category, bool $codes = false ): string {
		$options = array(
			'newest'     => __( 'Newest first', 'rooster-lms' ),
			'oldest'     => __( 'Oldest first', 'rooster-lms' ),
			'title'      => __( 'Title', 'rooster-lms' ),
			'popularity' => __( 'Most popular', 'rooster-lms' ),
			'featured'   => __( 'Featured first', 'rooster-lms' ),
			'rating'     => __( 'Best rated', 'rooster-lms' ),
		);
		if ( $has_category ) {
			$options = array( 'category' => __( 'Category order', 'rooster-lms' ) ) + $options;
		} elseif ( 'category' === $order ) {
			$order = 'newest';
		}
		if ( 'arranged' === $order ) {
			$options = array( 'arranged' => __( 'By category order', 'rooster-lms' ) ) + $options;
		}
		if ( $codes || 'code' === $order ) {
			$options = array( 'code' => __( 'Course code', 'rooster-lms' ) ) + $options;
		}
		$id     = wp_unique_id( 'rooster-lms-sort-' );
		$hidden = '';
		foreach ( Request::view_args() as $key => $value ) {
			if ( 'rl_sort' === $key || 'rl_page' === $key ) {
				continue;
			}
			$hidden .= '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '">';
		}
		$hidden .= CataloguePanel::hidden_lists( array( 'rl_page' ) );
		$select  = '';
		foreach ( $options as $value => $label ) {
			$select .= '<option value="' . esc_attr( $value ) . '"' . selected( $order, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return '<form class="rooster-lms-sort" method="get" action="' . esc_url( Request::base() ) . '">' . $hidden
			. '<label class="rooster-lms-sort__label" for="' . esc_attr( $id ) . '">' . esc_html__( 'Sort by', 'rooster-lms' ) . '</label> '
			. '<select class="rooster-lms-select" id="' . esc_attr( $id ) . '" name="rl_sort" data-rl-autosubmit>' . $select . '</select>'
			. '<noscript><button type="submit" class="rooster-lms-button wp-element-button">' . esc_html__( 'Sort', 'rooster-lms' ) . '</button></noscript></form>';
	}

	private static function panel_groups( bool $levels ): array {
		$choices = \RoosterLMS\S1b\Catalogue::choices();
		$out     = array();
		foreach ( CataloguePanel::layout() as $slug => $on ) {
			$key         = CataloguePanel::PANEL_KEYS[ $slug ] ?? $slug;
			$out[ $key ] = match ( $key ) {
				'levels' => $on || $levels,
				'format', 'date' => $on && array() !== $choices['deliveries'],
				'location' => $on && array() !== $choices['cities'],
				default => $on,
			};
		}
		return $out;
	}

	private static function key_groups( array $names ): array {
		$out = array_fill_keys( $names, true );
		return $out + array(
			'levels'       => false,
			'availability' => false,
		);
	}

	private static function chosen( array $groups ): array {
		$out = array();
		if ( ! empty( $groups['format'] ) ) {
			$out['format'] = array_values( array_filter( Request::keys( 'rl_delivery' ), static fn( string $slug ): bool => null !== \RoosterLMS\Content\Delivery::from_slug( $slug ) ) );
		}
		if ( ! empty( $groups['date'] ) ) {
			$out['date'] = array_values( array_filter( Request::texts( 'rl_month' ), static fn( string $m ): bool => null !== \RoosterLMS\S1b\Catalogue::month_range( $m ) ) );
		}
		if ( ! empty( $groups['location'] ) ) {
			$out['location'] = Request::texts( 'rl_city' );
		}
		if ( ! empty( $groups['price'] ) ) {
			$out['price'] = \RoosterLMS\Content\CatalogueGroups::price_values( Request::keys( 'rl_price' ) );
		}
		if ( ! empty( $groups['rating'] ) ) {
			$stars         = absint( Request::key( 'rl_rating' ) );
			$out['rating'] = in_array( $stars, \RoosterLMS\Content\CatalogueGroups::RATINGS, true ) ? $stars : 0;
		}
		if ( ! empty( $groups['instructor'] ) ) {
			$out['instructor'] = Request::ints( 'rl_instructor' );
		}
		if ( ! empty( $groups['badge'] ) ) {
			$out['badge'] = Request::ints( 'rl_badge' );
		}
		if ( ! empty( $groups['language'] ) ) {
			$out['language'] = \RoosterLMS\Content\CatalogueGroups::languages( Request::texts( 'rl_lang' ) );
		}
		if ( ! empty( $groups['duration'] ) ) {
			$out['duration'] = \RoosterLMS\Content\CatalogueGroups::lengths( Request::keys( 'rl_length' ) );
		}
		return $out;
	}
}
