<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\CategoryArchive;
use RoosterLMS\Blocks\Context;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Categories\Category;
use RoosterLMS\Categories\CategoryNode;
use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Routing\RouteContext;
use RoosterLMS\Routing\Urls;

defined( 'ABSPATH' ) || exit;

final class Breadcrumbs {

	public static function attributes( array $attributes ): array {
		return array(
			'showHome'    => ! isset( $attributes['showHome'] ) || (bool) $attributes['showHome'],
			'showArchive' => ! isset( $attributes['showArchive'] ) || (bool) $attributes['showArchive'],
			'showCurrent' => ! isset( $attributes['showCurrent'] ) || (bool) $attributes['showCurrent'],
			'postId'      => isset( $attributes['postId'] ) && is_numeric( $attributes['postId'] ) ? max( 0, (int) $attributes['postId'] ) : 0,
			'taxonomy'    => isset( $attributes['taxonomy'] ) && is_string( $attributes['taxonomy'] ) ? sanitize_key( $attributes['taxonomy'] ) : '',
			'termId'      => isset( $attributes['termId'] ) && is_numeric( $attributes['termId'] ) ? max( 0, (int) $attributes['termId'] ) : 0,
			'homeLabel'   => isset( $attributes['homeLabel'] ) && is_string( $attributes['homeLabel'] ) ? trim( sanitize_text_field( $attributes['homeLabel'] ) ) : '',
			'homeUrl'     => isset( $attributes['homeUrl'] ) && is_string( $attributes['homeUrl'] ) ? esc_url_raw( trim( $attributes['homeUrl'] ) ) : '',
		);
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$attributes = self::attributes( $attributes );
		$named      = $attributes['postId'] > 0 || $attributes['termId'] > 0;
		$crumbs     = $named ? self::named_crumbs( $attributes ) : self::crumbs( $block );
		if ( array() === $crumbs ) {
			return '';
		}
		foreach ( $crumbs as $i => $crumb ) {
			if ( 'home' === $crumb['kind'] ) {
				$crumbs[ $i ]['label'] = '' !== $attributes['homeLabel'] ? $attributes['homeLabel'] : $crumb['label'];
				$crumbs[ $i ]['url']   = '' !== $attributes['homeUrl'] ? $attributes['homeUrl'] : $crumb['url'];
			}
		}
		$last      = count( $crumbs ) - 1;
		$items     = '';
		$page_lang = Switcher::current();
		$here = ! $named || self::is_queried( $attributes );
		foreach ( $crumbs as $i => $crumb ) {
			$is_current = $i === $last && $here;
			if ( ( $i === $last && ! $attributes['showCurrent'] )
				|| ( 'home' === $crumb['kind'] && ! $attributes['showHome'] )
				|| ( 'archive' === $crumb['kind'] && ! $attributes['showArchive'] ) ) {
				continue;
			}
			$attrs = ' data-crumb="' . esc_attr( $crumb['kind'] ) . '"';
			foreach ( $crumb['data'] as $key => $value ) {
				$attrs .= ' data-' . esc_attr( $key ) . '="' . esc_attr( (string) $value ) . '"';
			}
			$lang_attr = Markup::lang_attr( (string) ( $crumb['lang'] ?? '' ), $page_lang );
			if ( $is_current ) {
				$items .= '<li class="rooster-lms-breadcrumbs__item is-current"' . $attrs . ' aria-current="page"><span class="rooster-lms-breadcrumbs__text"' . $lang_attr . '>' . esc_html( $crumb['label'] ) . '</span></li>';
			} elseif ( '' !== $crumb['url'] ) {
				$items .= '<li class="rooster-lms-breadcrumbs__item"' . $attrs . '><a class="rooster-lms-breadcrumbs__link" href="' . esc_url( $crumb['url'] ) . '"' . $lang_attr . '>' . esc_html( $crumb['label'] ) . '</a></li>';
			} else {
				$items .= '<li class="rooster-lms-breadcrumbs__item"' . $attrs . '><span class="rooster-lms-breadcrumbs__text"' . $lang_attr . '>' . esc_html( $crumb['label'] ) . '</span></li>';
			}
		}
		if ( '' === $items ) {
			return '';
		}
		return '<nav ' . Markup::wrapper( 'breadcrumbs', $block, array( 'aria-label' => __( 'Breadcrumb', 'rooster-lms' ) ) ) . '><ol class="rooster-lms-breadcrumbs__list">' . $items . '</ol></nav>';
	}

	public static function crumbs( ?\WP_Block $block ): array {
		$lang = Switcher::current();
		if ( RouteContext::course_id() > 0 && RouteContext::item_id() > 0 ) {
			return self::lesson_crumbs( RouteContext::course_id(), RouteContext::unit_id(), $lang );
		}
		$term = Context::queried_term( CategoryTaxonomy::COURSE );
		if ( $term > 0 ) {
			return self::category_crumbs( CategoryTaxonomy::COURSE, $term, $lang );
		}
		$term = Context::queried_term( CategoryTaxonomy::LESSON );
		if ( $term > 0 ) {
			return self::category_crumbs( CategoryTaxonomy::LESSON, $term, $lang );
		}
		if ( is_post_type_archive( PostTypes::COURSE ) ) {
			$archive = self::archive();
			return null === $archive ? array() : array( self::home(), $archive );
		}
		if ( is_archive() || is_search() || is_home() ) {
			return array();
		}
		$post = self::context_post( $block );
		if ( null === $post ) {
			return array();
		}
		if ( PostTypes::COURSE === $post->post_type ) {
			return self::course_crumbs( $post, $lang );
		}
		if ( Context::is_unit_post( $post ) ) {
			$item = Context::single_placement( (int) $post->ID );
			return null === $item ? array() : self::lesson_crumbs( $item->course_id, $item->unit_id, $lang, (int) $post->ID );
		}
		if ( \RoosterLMS\Persons\PersonsModule::POST_TYPE === $post->post_type ) {
			return self::person_crumbs( $post, $lang );
		}
		CategoryArchive::prime();
		$category = Context::url_category( null );
		if ( null !== $category ) {
			return self::category_trail( $category, $lang );
		}
		return array();
	}

	public static function named_crumbs( array $attributes ): array {
		$lang = Switcher::current();
		if ( $attributes['postId'] > 0 ) {
			$post = get_post( $attributes['postId'] );
			if ( ! $post instanceof \WP_Post || ! ( is_post_publicly_viewable( $post ) || current_user_can( 'read_post', (int) $post->ID ) ) ) {
				return array();
			}
			if ( PostTypes::COURSE === $post->post_type ) {
				$crumbs = self::course_crumbs( $post, $lang );
			} elseif ( Context::is_unit_post( $post ) ) {
				$item   = Context::single_placement( (int) $post->ID );
				$crumbs = null === $item ? array() : self::lesson_crumbs( $item->course_id, $item->unit_id, $lang, (int) $post->ID );
			} elseif ( \RoosterLMS\Persons\PersonsModule::POST_TYPE === $post->post_type ) {
				$crumbs = self::person_crumbs( $post, $lang );
			} else {
				$crumbs = self::post_crumbs( $post );
			}
			return self::link_last( $crumbs, (string) get_permalink( $post ) );
		}
		$term = get_term( $attributes['termId'], $attributes['taxonomy'] );
		if ( ! $term instanceof \WP_Term || ! is_taxonomy_viewable( $term->taxonomy ) ) {
			return array();
		}
		$ours = CategoryTaxonomy::from_taxonomy( $term->taxonomy );
		if ( null !== $ours ) {
			$crumbs = self::category_crumbs( $ours, (int) $term->term_id, $lang );
		} else {
			$crumbs = array_merge( array( self::home() ), self::taxonomy_archive( $term->taxonomy ), self::term_chain( $term ) );
		}
		$link = get_term_link( $term );
		return self::link_last( $crumbs, is_string( $link ) ? $link : '' );
	}

	private static function is_queried( array $attributes ): bool {
		$queried = get_queried_object();
		if ( $attributes['postId'] > 0 ) {
			return $queried instanceof \WP_Post && (int) $queried->ID === $attributes['postId'];
		}
		return $queried instanceof \WP_Term && (int) $queried->term_id === $attributes['termId'];
	}

	private static function link_last( array $crumbs, string $url ): array {
		if ( array() !== $crumbs && '' === $crumbs[ count( $crumbs ) - 1 ]['url'] ) {
			$crumbs[ count( $crumbs ) - 1 ]['url'] = $url;
		}
		return $crumbs;
	}

	private static function post_crumbs( \WP_Post $post ): array {
		$crumbs = array( self::home() );
		if ( 'post' === $post->post_type ) {
			$blog = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_for_posts' ) : 0;
			if ( $blog > 0 ) {
				$crumbs[] = self::post_crumb( 'archive', $blog );
			}
		} else {
			$crumbs = array_merge( $crumbs, self::type_archive( $post->post_type ) );
		}
		foreach ( get_object_taxonomies( $post->post_type, 'objects' ) as $taxonomy ) {
			if ( ! $taxonomy->hierarchical || ! is_taxonomy_viewable( $taxonomy ) ) {
				continue;
			}
			$terms = get_the_terms( $post, $taxonomy->name );
			if ( is_array( $terms ) && array() !== $terms ) {
				usort( $terms, static fn( \WP_Term $a, \WP_Term $b ): int => count( get_ancestors( $b->term_id, $b->taxonomy, 'taxonomy' ) ) <=> count( get_ancestors( $a->term_id, $a->taxonomy, 'taxonomy' ) ) );
				$crumbs = array_merge( $crumbs, self::term_chain( $terms[0] ) );
			}
			break;
		}
		foreach ( array_reverse( get_post_ancestors( $post ) ) as $ancestor ) {
			$crumbs[] = self::post_crumb( 'page', (int) $ancestor );
		}
		$crumbs[] = self::post_crumb( 'post', (int) $post->ID );
		return $crumbs;
	}

	private static function post_crumb( string $kind, int $post_id ): array {
		return array(
			'kind'  => $kind,
			'label' => html_entity_decode( wp_strip_all_tags( get_the_title( $post_id ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			'url'   => (string) get_permalink( $post_id ),
			'data'  => array(),
		);
	}

	private static function type_archive( string $post_type ): array {
		$type = get_post_type_object( $post_type );
		$url  = $type instanceof \WP_Post_Type && $type->has_archive ? get_post_type_archive_link( $post_type ) : false;
		if ( ! is_string( $url ) || ! $type instanceof \WP_Post_Type ) {
			return array();
		}
		$shop  = 'product' === $post_type && function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'shop' ) : 0;
		$label = $shop > 0 ? html_entity_decode( wp_strip_all_tags( get_the_title( $shop ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : (string) $type->labels->name;
		return array(
			array(
				'kind'  => 'archive',
				'label' => $label,
				'url'   => $url,
				'data'  => array(),
			),
		);
	}

	private static function taxonomy_archive( string $taxonomy ): array {
		$object = get_taxonomy( $taxonomy );
		$types  = $object instanceof \WP_Taxonomy ? (array) $object->object_type : array();
		if ( 1 !== count( $types ) ) {
			return array();
		}
		if ( 'post' === $types[0] ) {
			$blog = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_for_posts' ) : 0;
			return $blog > 0 ? array( self::post_crumb( 'archive', $blog ) ) : array();
		}
		return self::type_archive( (string) $types[0] );
	}

	private static function term_chain( \WP_Term $term ): array {
		$out = array();
		foreach ( array_merge( array_reverse( get_ancestors( $term->term_id, $term->taxonomy, 'taxonomy' ) ), array( $term->term_id ) ) as $id ) {
			$node = get_term( (int) $id, $term->taxonomy );
			if ( ! $node instanceof \WP_Term ) {
				continue;
			}
			$link  = get_term_link( $node );
			$out[] = array(
				'kind'  => 'term',
				'label' => html_entity_decode( $node->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'url'   => is_string( $link ) ? $link : '',
				'data'  => array( 'term' => (int) $node->term_id ),
			);
		}
		return $out;
	}

	private static function course_crumbs( \WP_Post $post, string $lang ): array {
		$course_id = Services::courses()->resolve_post( (int) $post->ID );
		if ( $course_id <= 0 || ! Services::gate()->can_view_course( get_current_user_id(), $course_id )->allowed ) {
			return array();
		}
		$crumbs   = self::head();
		$crumbs   = array_merge( $crumbs, self::trail( Services::category_resolver()->trail_for_object( ObjectType::COURSE, $course_id, $lang ) ) );
		$crumbs[] = array(
			'kind'  => 'course',
			'label' => html_entity_decode( (string) $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			'url'   => '',
			'data'  => array( 'course' => $course_id ),
		);
		return $crumbs;
	}

	private static function lesson_crumbs( int $course_id, int $unit_id, string $lang, int $post_id = 0 ): array {
		if ( ! Services::gate()->can_view_course( get_current_user_id(), $course_id )->allowed ) {
			return array();
		}
		$course_post = Services::posts()->for_objects( ObjectType::COURSE, array( $course_id ), $lang )[ $course_id ] ?? 0;
		if ( $post_id <= 0 && $unit_id > 0 ) {
			$post_id = Services::posts()->for_objects( ObjectType::UNIT, array( $unit_id ), $lang )[ $unit_id ] ?? 0;
		}
		if ( $course_post <= 0 || $post_id <= 0 ) {
			return array();
		}
		$crumbs   = self::head();
		$crumbs   = array_merge( $crumbs, self::trail( Services::category_resolver()->trail_for_object( ObjectType::COURSE, $course_id, $lang ) ) );
		$crumbs[] = array(
			'kind'  => 'course',
			'label' => Services::posts()->title( $course_post ),
			'url'   => Urls::course_url( $course_id, $lang ),
			'data'  => array( 'course' => $course_id ),
		);
		$crumbs[] = array(
			'kind'  => 'lesson',
			'label' => Services::posts()->title( $post_id ),
			'url'   => '',
			'data'  => array(),
		);
		return $crumbs;
	}

	private static function category_crumbs( CategoryTaxonomy $taxonomy, int $term_id, string $lang ): array {
		if ( CategoryTaxonomy::COURSE === $taxonomy ) {
			CategoryArchive::prime();
		}
		$category = Services::category_repo()->for_term( $term_id );
		if ( null === $category || ! $category->is_active() ) {
			return array();
		}
		return self::category_trail( $category, $lang );
	}

	private static function category_trail( Category $category, string $lang ): array {
		$trail = self::trail( Services::category_resolver()->trail( $category->id, $lang ) );
		if ( array() === $trail ) {
			return array();
		}
		return array_merge( CategoryTaxonomy::COURSE === $category->taxonomy ? self::head() : array( self::home() ), $trail );
	}

	private static function head(): array {
		$archive = self::archive();
		return null === $archive ? array( self::home() ) : array( self::home(), $archive );
	}

	private static function person_crumbs( \WP_Post $post, string $lang ): array {
		$person = \RoosterLMS\Persons\Render\PagePerson::for_post( (int) $post->ID );
		if ( null === $person || ! $person->is_published() || ! $person->has_page() ) {
			return array();
		}
		$out   = array( self::home() );
		$today = \RoosterLMS\Core\Clock::site_today();
		foreach ( \RoosterLMS\Persons\Render\PagePerson::link_rows( $person->id ) as $row ) {
			if ( \RoosterLMS\Persons\PersonTarget::COMMITTEE->value !== (int) $row['target_type'] || null === $row['g_id'] || null === $row['g_page_id'] || \RoosterLMS\Persons\GroupState::ACTIVE->value !== (int) $row['g_state'] ) {
				continue;
			}
			$start = \RoosterLMS\Persons\PersonLink::date( $row['starts_on'] );
			$end   = \RoosterLMS\Persons\PersonLink::date( $row['ends_on'] );
			if ( ( null !== $start && $start > $today ) || ( null !== $end && $end < $today ) ) {
				continue;
			}
			$group = \RoosterLMS\Persons\PersonGroup::from_row(
				array(
					'id'         => $row['g_id'],
					'slug'       => $row['g_slug'],
					'type_id'    => $row['g_type_id'],
					'owner_type' => $row['g_owner_type'],
					'owner_id'   => $row['g_owner_id'],
					'page_id'    => $row['g_page_id'],
					'name'       => $row['g_name'],
					'html'       => $row['g_html'],
					'position'   => $row['g_position'],
					'state'      => $row['g_state'],
				)
			);
			$owner = $group->owner();
			if ( null !== $owner && \RoosterLMS\Persons\ApparentRoot::above( $owner, $group->owner_id ) ) {
				continue;
			}
			$url = \RoosterLMS\Persons\Urls::committee( $group, $lang );
			if ( '' === $url ) {
				continue;
			}
			$title = wp_strip_all_tags( get_the_title( \RoosterLMS\Persons\Urls::committee_page( $group, $lang ) ) );
			$out[] = array(
				'kind'  => 'committee',
				'label' => '' !== trim( $title ) ? $title : $group->name,
				'url'   => $url,
				'data'  => array( 'committee-id' => $group->id ),
			);
			break;
		}
		$out[] = array(
			'kind'  => 'person',
			'label' => wp_strip_all_tags( get_the_title( $post ) ),
			'url'   => (string) get_permalink( $post ),
			'data'  => array( 'person-id' => $person->id ),
		);
		return $out;
	}

	private static function home(): array {
		return array(
			'kind'  => 'home',
			'label' => __( 'Home', 'rooster-lms' ),
			'url'   => home_url( '/' ),
			'data'  => array(),
		);
	}

	private static function archive(): ?array {
		$type = get_post_type_object( PostTypes::COURSE );
		if ( ! $type instanceof \WP_Post_Type ) {
			return null;
		}
		$url = get_post_type_archive_link( PostTypes::COURSE );
		return array(
			'kind'  => 'archive',
			'label' => (string) $type->labels->name,
			'url'   => is_string( $url ) ? $url : '',
			'data'  => array(),
		);
	}

	private static function trail( array $nodes ): array {
		$out = array();
		foreach ( $nodes as $node ) {
			$out[] = array(
				'kind'  => 'category',
				'label' => $node->name,
				'url'   => $node->url,
				'data'  => array( 'category' => $node->category->id ),
				'lang'  => $node->lang,
			);
		}
		return $out;
	}

	private static function context_post( ?\WP_Block $block ): ?\WP_Post {
		$post_id = null !== $block && isset( $block->context['postId'] ) ? absint( $block->context['postId'] ) : 0;
		$global  = get_post();
		if ( $post_id <= 0 || ( $global instanceof \WP_Post && (int) $global->ID === $post_id ) ) {
			return $global instanceof \WP_Post ? $global : null;
		}
		$post = get_post( $post_id );
		return $post instanceof \WP_Post ? $post : null;
	}
}
