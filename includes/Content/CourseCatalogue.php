<?php

namespace RoosterLMS\Content;

use RoosterLMS\Categories\Category;
use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Categories\CourseOrder;
use RoosterLMS\Core\Clock;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\I18n\Words;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class CourseCatalogue {

	public const COUNTS_OPTION = 'rooster_lms_catalogue_counts';

	private const COUNTS_TTL = 600;

	public function page( int $user_id, CatalogueQuery $q ): CataloguePage {
		$per_page = max( 1, min( 100, $q->per_page ) );
		$page     = max( 1, $q->page );
		if ( $user_id <= 0 && ( $q->enrolled_only || $q->saved_only || Settings::get( 'private_catalogue' ) ) ) {
			return new CataloguePage( array(), 0, 0 );
		}
		$repo     = Services::category_repo();
		$category = null;
		if ( $q->with_facets ) {
			$repo->tree( CategoryTaxonomy::COURSE );
		}
		if ( $q->category_id > 0 ) {
			$category = $repo->get( $q->category_id );
			if ( null === $category || ! $category->is_active() || CategoryTaxonomy::COURSE !== $category->taxonomy ) {
				return new CataloguePage( array(), 0, 0, array(), null, self::order( $q->orderby, null ) );
			}
		}
		$order       = self::order( $q->orderby, $category );
		$show_counts = (bool) Settings::get( 'show_learner_counts' );
		$with_stats  = 'popularity' === $order || $show_counts;
		$viewer      = Services::visibility()->viewer( max( 0, $user_id ) );
		$visibility  = Services::visibility();
		$lang        = '' !== $q->lang ? $q->lang : Switcher::current();
		$default     = Providers::current()->default_language();
		global $wpdb;
		$join = SqlPart::of( '' );
		if ( null !== $category ) {
			$join = $join->add( SqlPart::of(
				' JOIN ( SELECT co.object_id AS course_id,
					MIN( CAST(cat.tree_rank AS UNSIGNED) * 4294967296 + IF( co.position = 0, 4294967295, co.position ) ) AS sort_key
					FROM %i p
					JOIN %i co ON co.category_id = p.descendant_id AND co.object_type = %d
					JOIN %i cat ON cat.id = p.descendant_id AND cat.state = 1
					WHERE p.ancestor_id = %d',
				Db::table( 'category_paths' ),
				Db::table( 'category_objects' ),
				ObjectType::COURSE->value,
				Db::table( 'categories' ),
				$category->id
			)->add( ( $q->include_subtree ? '' : ' AND p.depth = 0' ) . ' GROUP BY co.object_id ) k ON k.course_id = c.id' ) );
		}
		if ( 'arranged' === $order ) {
			$join = $join->add( SqlPart::of(
				' LEFT JOIN ( SELECT co.object_id AS course_id,
					MIN( CAST(cat.tree_rank AS UNSIGNED) * 4294967296 + IF( co.position = 0, 4294967295, co.position ) ) AS sort_key
					FROM %i co JOIN %i cat ON cat.id = co.category_id AND cat.state = 1
					WHERE co.object_type = %d GROUP BY co.object_id ) k ON k.course_id = c.id',
				Db::table( 'category_objects' ),
				Db::table( 'categories' ),
				ObjectType::COURSE->value
			) );
		}
		if ( 'code' === $order ) {
			$join = $join->add( SqlPart::of(
				' LEFT JOIN ( SELECT co.object_id AS course_id, MIN( CAST(dr.tree_rank AS UNSIGNED) ) AS dept_rank
					FROM %i co JOIN %i dc ON dc.id = co.category_id AND dc.state = 1
					JOIN %i dp ON dp.descendant_id = co.category_id
					JOIN %i dr ON dr.id = dp.ancestor_id AND dr.parent_id = 0 AND dr.state = 1
					WHERE co.object_type = %d GROUP BY co.object_id ) d ON d.course_id = c.id',
				Db::table( 'category_objects' ),
				Db::table( 'categories' ),
				Db::table( 'category_paths' ),
				Db::table( 'categories' ),
				ObjectType::COURSE->value
			) );
		}
		$join = $join->add( SqlPart::of( ' LEFT JOIN %i cs ON cs.course_id = c.id LEFT JOIN %i cb ON cb.id = c.badge_id AND cb.state = 1', Db::table( 'course_stats' ), Db::table( 'course_badges' ) ) );
		if ( $user_id > 0 ) {
			$join = $join->add( SqlPart::of( ' LEFT JOIN %i wl ON wl.user_id = %d AND wl.course_id = c.id', Db::table( 'wishlists' ), $user_id ) );
		}
		$held   = ( $q->enrolled_only || $q->saved_only ) && $user_id > 0 ? $visibility->enrolled_sql( $viewer, SqlPart::of( '%i', 'c' ) ) : null;
		$base   = self::from( $lang, $default, $join, $held );
		$listed = SqlPart::of( ' AND ' )->add( $visibility->course_sql( $viewer, 'c', false ) );
		$search = self::words( $q->search );
		$now    = Transaction::now();
		$soon   = self::upcoming_sql( $now );
		$where = $listed->add( $q->enrolled_only ? SqlPart::of( ' AND ' )->add( $visibility->enrolled_sql( $viewer, SqlPart::of( '%i', 'c' ) ) ) : SqlPart::of( '' ) )->add( ( $q->saved_only ? ' AND wl.course_id IS NOT NULL' : '' ) )->add( self::search_sql( $search, $lang, $default ) );
		$chosen = array_values( array_unique( array_filter( array_map( 'intval', $q->course_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() !== $chosen ) {
			$where = $where->add( SqlPart::of( ' AND c.id IN (' . implode( ',', array_fill( 0, count( $chosen ), '%d' ) ) . ')', $chosen ) );
		}
		$scope = $base->add( $where );
		$parts    = CatalogueGroups::where( $q, $now );
		$f_groups = SqlPart::join( '', array_values( $parts ) );
		$level_ids = array_values( array_unique( array_filter( array_map( 'intval', array_merge( $q->level_ids, array( $q->level_id ) ) ), static fn( int $id ): bool => $id > 0 ) ) );
		$f_cat     = self::subtree_sql( $q->category_ids );
		$f_level   = array() === $level_ids ? SqlPart::of( '' ) : SqlPart::of( ' AND c.level_id IN (' . implode( ',', array_fill( 0, count( $level_ids ), '%d' ) ) . ')', $level_ids );
		$f_avail   = match ( $q->availability ) {
			'upcoming' => SqlPart::of( ' AND ' )->add( $soon ),
			'now' => SqlPart::of( ' AND NOT ' )->add( $soon ),
			default => SqlPart::of( '' ),
		};
		$no_level = $scope->add( $f_cat )->add( $f_avail )->add( $f_groups );
		$from     = $no_level->add( $f_level );
		$by_facets = $q->enrolled_only || $q->saved_only || array() !== $level_ids || '' !== $q->availability || array() !== $search || CatalogueGroups::chosen( $q ) || array() !== $chosen;
		$by_rows   = $by_facets || ! $f_cat->is_empty();
		$post     = $lang === $default ? SqlPart::of( 'COALESCE(pl.ID, ph.ID, ' )->add( self::any_post_sql( 'ID' ) )->add( ')' ) : SqlPart::of( 'COALESCE(pl.ID, pd.ID, ph.ID, ' )->add( self::any_post_sql( 'ID' ) )->add( ')' );
		$order_by = match ( $order ) {
			'manual' => SqlPart::of( 'ORDER BY k.sort_key ASC, c.id DESC' ),
			'arranged' => SqlPart::of( 'ORDER BY k.sort_key IS NULL, k.sort_key ASC, c.id DESC' ),
			'code' => SqlPart::of( "ORDER BY d.dept_rank IS NULL, d.dept_rank ASC, c.code = '', c.code ASC, c.id DESC" ),
			'title' => $lang === $default ? SqlPart::of( 'ORDER BY COALESCE(pl.post_title, ph.post_title, ' )->add( self::any_post_sql( 'post_title' ) )->add( ') ASC, c.id DESC' ) : SqlPart::of( 'ORDER BY COALESCE(pl.post_title, pd.post_title, ph.post_title, ' )->add( self::any_post_sql( 'post_title' ) )->add( ') ASC, c.id DESC' ),
			'popularity' => SqlPart::of( 'ORDER BY COALESCE(cs.learners, 0) DESC, c.id DESC' ),
			'oldest' => SqlPart::of( 'ORDER BY c.id ASC' ),
			'featured' => SqlPart::of( 'ORDER BY c.is_featured DESC, c.id DESC' ),
			'rating' => SqlPart::of( 'ORDER BY COALESCE(cs.rating_avg, 0) DESC, COALESCE(cs.rating_count, 0) DESC, c.id DESC' ),
			default => SqlPart::of( 'ORDER BY c.id DESC' ),
		};
		if ( array() !== $chosen ) {
			$order_by = SqlPart::of( 'ORDER BY FIELD(c.id, ' . implode( ',', array_fill( 0, count( $chosen ), '%d' ) ) . ')', $chosen );
		}
		$select = SqlPart::of( 'SELECT c.id, c.state AS rl_state, c.prereq_count, ' )->add( $post )->add( ' AS post_id' . ( $with_stats ? ', cs.learners' : '' ) . ', c.level_id, c.is_featured, c.badge_from, c.badge_until, cs.rating_avg, cs.rating_count, cb.id AS badge_id, cb.slug AS badge_slug, cb.label AS badge_label, cb.color AS badge_color, cb.icon AS badge_icon' . ', c.duration_label, c.code, ' )->add( $soon )->add( ' AS soon, ' )->add( self::lessons_sql() )->add( ' AS lessons, ' )->add( self::category_name_sql( $lang, $default ) )->add( ' AS cat_name' . ', c.enrol_policy, ' )->add( self::offer_sql() )->add( ' AS offer_product' . ( $user_id > 0 ? ', wl.course_id AS saved' : '' ) . ' ' );
		$rows_from = $from;
		if ( $user_id > 0 ) {
			$select = $select->add( ', me.course_id AS e_course, me.status AS e_status, mp.status AS p_status, mp.percent AS p_percent ' );
			$rows_from = self::from( $lang, $default, $join->add( SqlPart::of( ' LEFT JOIN %i me ON me.user_id = %d AND me.course_id = c.id LEFT JOIN %i mp ON mp.user_id = me.user_id AND mp.course_id = me.course_id AND mp.cycle = me.cycle', Db::table( 'enrolments' ), $user_id, Db::table( 'progress' ) ) ), $held )->add( $where )->add( $f_cat )->add( $f_avail )->add( $f_level )->add( $f_groups );
		}
		$rows = Db::rows( $select->add( $rows_from )->add( ' ' )->add( $order_by )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $per_page, ( $page - 1 ) * $per_page ) ) );
		$count  = count( $rows );

		$children = array();
		if ( $q->with_facets ) {
			$children = array() !== $q->facet_ids
				? array_values( array_filter( $repo->get_many( $q->facet_ids ), static fn( ?Category $c ): bool => null !== $c && $c->is_active() && CategoryTaxonomy::COURSE === $c->taxonomy ) )
				: $repo->children( CategoryTaxonomy::COURSE, null === $category ? 0 : $category->id );
		}
		$counts = array();
		if ( ! $by_facets && ( ( ! $by_rows && null !== $category ) || array() !== $children ) ) {
			$ids = array_map( static fn( Category $c ): int => $c->id, $children );
			if ( ! $by_rows && null !== $category && ! ( 1 === $page && $count < $per_page ) ) {
				$ids[] = $category->id;
			}
			$counts = array() === $ids ? array() : Services::category_counts()->for_viewer( $viewer, CategoryTaxonomy::COURSE, $ids );
		}

		if ( 1 === $page && $count < $per_page ) {
			$total = $count;
		} elseif ( $by_rows || ( null === $category && ! $viewer->lists_public() ) ) {
			$total = (int) Db::value( SqlPart::of( 'SELECT COUNT(*) ' )->add( $from ) );
		} elseif ( null !== $category ) {
			$total = (int) ( $counts[ $category->id ][ $q->include_subtree ? 'subtree' : 'direct' ] ?? 0 );
		} else {
			$total = $this->public_count( $lang, self::from( $lang, $default )->add( SqlPart::of( ' AND c.visibility = %d', CourseVisibility::PUBLIC->value ) ) );
			$extra = $visibility->extra_listed_sql( $viewer, 'c' );
			if ( ! $extra->is_empty() ) {
				$total += (int) Db::value( SqlPart::of( 'SELECT COUNT(*) ' )->add( self::from( $lang, $default ) )->add( SqlPart::of( ' AND c.visibility <> %d AND ', CourseVisibility::PUBLIC->value ) )->add( $extra ) );
			}
		}
		$facets = array() === $children ? array() : $this->facets( $children, $counts, $by_facets, $scope->add( $f_level )->add( $f_avail )->add( $f_groups ), $lang );
		$levels       = array();
		$availability = array();
		if ( $q->with_availability ) {
			foreach ( Db::rows( SqlPart::of( 'SELECT c.level_id, ' )->add( $soon )->add( ' AS soon, COUNT(*) AS n ' )->add( $scope )->add( $f_cat )->add( $f_groups )->add( ' GROUP BY c.level_id, soon' ) ) as $row ) {
				$level = (int) $row['level_id'];
				$state = 1 === (int) $row['soon'] ? 'upcoming' : 'now';
				$n     = (int) $row['n'];
				if ( $q->with_levels && $level > 0 && ( '' === $q->availability || $state === $q->availability ) ) {
					$levels[ $level ] = ( $levels[ $level ] ?? 0 ) + $n;
				}
				if ( array() === $level_ids || in_array( $level, $level_ids, true ) ) {
					$availability[ $state ] = ( $availability[ $state ] ?? 0 ) + $n;
				}
			}
		} elseif ( $q->with_levels ) {
			foreach ( Db::rows( SqlPart::of( 'SELECT c.level_id, COUNT(*) AS n ' )->add( $no_level )->add( ' AND c.level_id IS NOT NULL GROUP BY c.level_id' ) ) as $row ) {
				$levels[ (int) $row['level_id'] ] = (int) $row['n'];
			}
		}
		$groups = array();
		$free   = array();
		foreach ( array_intersect( CatalogueGroups::SLUGS, $q->count ) as $slug ) {
			if ( $parts[ $slug ]->is_empty() ) {
				$free[] = $slug;
				continue;
			}
			$others = SqlPart::join( '', array_values( array_diff_key( $parts, array( $slug => true ) ) ) );
			$groups = CatalogueGroups::counts( array( $slug ), $scope->add( $f_cat )->add( $f_avail )->add( $f_level )->add( $others ), $now ) + $groups;
		}
		if ( array() !== $free ) {
			$groups += CatalogueGroups::counts( $free, $from, $now );
		}
		if ( array() === $rows ) {
			return new CataloguePage( array(), $total, (int) ceil( $total / $per_page ), $facets, $category, $order, $levels, $availability, $groups );
		}
		$post_ids = array();
		foreach ( $rows as $row ) {
			$post_ids[] = (int) $row['post_id'];
		}
		$mine = array();
		foreach ( $user_id > 0 ? $rows : array() as $row ) {
			if ( null !== ( $row['e_course'] ?? null ) ) {
				$mine[ (int) $row['id'] ] = array(
					'enrolment_status' => $row['e_status'],
					'status'           => $row['p_status'],
					'percent'          => $row['p_percent'],
				);
			}
		}
		_prime_post_caches( $post_ids, false, true );
		$thumbs = array();
		foreach ( $post_ids as $post_id ) {
			$thumb = (int) get_post_thumbnail_id( $post_id );
			if ( $thumb > 0 ) {
				$thumbs[] = $thumb;
			}
		}
		if ( array() !== $thumbs ) {
			_prime_post_caches( $thumbs, false, true );
		}
		$lengths = array();
		foreach ( $rows as $row ) {
			if ( '' !== (string) ( $row['duration_label'] ?? '' ) ) {
				$lengths[ (int) $row['id'] ] = array( 'duration_label' => (string) $row['duration_label'] );
			}
		}
		if ( array() !== $lengths ) {
			$lengths = Services::strings()->get_many_fields( TextObject::COURSE, $lengths, Names::display_language() );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$course_id = (int) $row['id'];
			$post_id   = (int) $row['post_id'];
			$post      = get_post( $post_id );
			$e         = $mine[ $course_id ] ?? null;
			$thumb     = (int) get_post_thumbnail_id( $post_id );
			$out[]     = new CatalogueRow(
				$course_id,
				$post_id,
				Services::posts()->title( $post_id ),
				Services::posts()->permalink( $post_id ),
				$post instanceof \WP_Post ? self::excerpt( $post ) : '',
				$thumb > 0 ? $thumb : null,
				null === $e ? null : EnrolmentStatus::tryFrom( (int) $e['enrolment_status'] ),
				null === $e || null === $e['status'] ? null : ProgressStatus::tryFrom( (int) $e['status'] ),
				null === $e ? 0 : (int) $e['percent'],
				$show_counts ? (int) ( $row['learners'] ?? 0 ) : null,
				(int) $row['prereq_count'],
				(int) ( $row['level_id'] ?? 0 ),
				1 === (int) ( $row['is_featured'] ?? 0 ),
				self::badge_now( $row, $now ),
				null === ( $row['rating_avg'] ?? null ) ? null : (float) $row['rating_avg'],
				(int) ( $row['rating_count'] ?? 0 ),
				$user_id > 0 ? null !== ( $row['saved'] ?? null ) : null,
				null === ( $row['cat_name'] ?? null ) ? '' : wp_specialchars_decode( (string) $row['cat_name'], ENT_QUOTES ),
				(string) ( $lengths[ $course_id ]['duration_label'] ?? ( $row['duration_label'] ?? '' ) ),
				(int) ( $row['lessons'] ?? 0 ),
				1 === (int) ( $row['soon'] ?? 0 ),
				(int) ( $row['enrol_policy'] ?? 0 ),
				(int) ( $row['offer_product'] ?? 0 ),
				$post instanceof \WP_Post ? (int) $post->post_author : 0,
				ObjectState::ARCHIVED->value === (int) ( $row['rl_state'] ?? 0 ),
				(string) ( $row['code'] ?? '' )
			);
		}
		return new CataloguePage( $out, $total, (int) ceil( $total / $per_page ), $facets, $category, $order, $levels, $availability, $groups );
	}

	private static function upcoming_sql( string $now ): SqlPart {
		global $wpdb;
		return SqlPart::of( '( ( c.coming_soon_flags & %d ) > 0 AND ( c.available_from IS NULL OR c.available_from > %s ) )', \RoosterLMS\CourseInfo\ComingSoonFlag::ON->value, $now );
	}

	private static function subtree_sql( array $ids ): SqlPart {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $ids ) {
			return SqlPart::of( '' );
		}
		global $wpdb;
		return SqlPart::of(
			' AND c.id IN ( SELECT fco.object_id FROM %i fp
				JOIN %i fco ON fco.category_id = fp.descendant_id AND fco.object_type = %d
				JOIN %i fcat ON fcat.id = fp.descendant_id AND fcat.state = 1
				WHERE fp.ancestor_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') )',
			array_merge( array( Db::table( 'category_paths' ), Db::table( 'category_objects' ), ObjectType::COURSE->value, Db::table( 'categories' ) ), $ids )
		);
	}

	private static function offer_sql(): SqlPart {
		global $wpdb;
		return SqlPart::of(
			'( SELECT IF( so.variation_id > 0, so.variation_id, so.product_id ) FROM %i so WHERE so.target_type = %d AND so.target_id = c.id AND so.state = %d ORDER BY so.id LIMIT 1 )',
			Db::table( 'offers' ),
			\RoosterLMS\Commerce\OfferTarget::COURSE->value,
			\RoosterLMS\Commerce\OfferState::ACTIVE->value
		);
	}

	private static function lessons_sql(): SqlPart {
		global $wpdb;
		return SqlPart::of(
			'( SELECT COUNT(lu.id) FROM %i li JOIN %i lu ON lu.id = li.unit_id AND lu.unit_type = %d AND lu.state = %d WHERE li.course_id = c.id AND li.state = %d )',
			Db::table( 'items' ),
			Db::table( 'units' ),
			\RoosterLMS\Content\UnitType::LESSON->value,
			ObjectState::ACTIVE->value,
			\RoosterLMS\Content\ItemState::ACTIVE->value
		);
	}

	private static function category_name_sql( string $lang, string $fallback ): SqlPart {
		global $wpdb;
		return SqlPart::of(
			'( SELECT nt.name FROM %i nco JOIN %i nk ON nk.id = nco.category_id AND nk.state = 1
				JOIN %i nct ON nct.category_id = nk.id JOIN %i nt ON nt.term_id = nct.term_id
				WHERE nco.object_type = %d AND nco.object_id = c.id
				ORDER BY nk.depth DESC, nk.tree_rank, nk.id, nct.lang = %s DESC, nct.lang = %s DESC, nct.term_id LIMIT 1 )',
			Db::table( 'category_objects' ),
			Db::table( 'categories' ),
			Db::table( 'category_terms' ),
			$wpdb->terms,
			ObjectType::COURSE->value,
			$lang,
			$fallback
		);
	}

	private function facets( array $children, array $counts, bool $by_rows, SqlPart $from, string $lang ): array {
		$ids = array_map( static fn( Category $c ): int => $c->id, $children );
		if ( $by_rows ) {
			global $wpdb;
			$counts = array();
			foreach ( Db::rows(
				SqlPart::of(
					'SELECT p.ancestor_id AS id, COUNT(DISTINCT co.object_id) AS n FROM %i p
					JOIN %i co ON co.category_id = p.descendant_id AND co.object_type = %d
					WHERE p.ancestor_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND co.object_id IN ( SELECT c.id ',
					array_merge( array( Db::table( 'category_paths' ), Db::table( 'category_objects' ), ObjectType::COURSE->value ), $ids )
				)->add( $from )->add( ' ) GROUP BY p.ancestor_id' )
			) as $row ) {
				$counts[ (int) $row['id'] ] = array(
					'direct'  => 0,
					'subtree' => (int) $row['n'],
				);
			}
		}
		$nodes = Services::category_resolver()->nodes( $ids, $lang );
		$out   = array();
		foreach ( $children as $child ) {
			$n = (int) ( $counts[ $child->id ]['subtree'] ?? 0 );
			if ( $n <= 0 || ! isset( $nodes[ $child->id ] ) ) {
				continue;
			}
			$out[] = new CatalogueFacet( $child->id, $nodes[ $child->id ]->name, $nodes[ $child->id ]->url, $n, $child->position, $nodes[ $child->id ]->lang );
		}
		return $out;
	}

	public static function words( string $search ): array {
		$search = trim( function_exists( 'mb_substr' ) ? mb_substr( $search, 0, 100 ) : substr( $search, 0, 100 ) );
		$out    = array();
		$split  = preg_split( '/\s+/u', $search );
		foreach ( is_array( $split ) ? $split : array() as $word ) {
			if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $word ) : strlen( $word ) ) >= 2 && ! in_array( $word, $out, true ) ) {
				$out[] = $word;
			}
		}
		return array_slice( $out, 0, 5 );
	}

	public static function posts_matching_any_language( string $search, int $limit ): array {
		$words = self::words( $search );
		if ( array() === $words ) {
			return array();
		}
		global $wpdb;
		$sql = SqlPart::of(
			'SELECT COALESCE( opl.post_id, opd.post_id, c.home_post_id ) FROM %i c
			LEFT JOIN %i opl ON opl.object_type = 1 AND opl.object_id = c.id AND opl.lang = %s
			LEFT JOIN %i opd ON opd.object_type = 1 AND opd.object_id = c.id AND opd.lang = %s
			WHERE c.state = %d',
			Db::table( 'courses' ),
			Db::table( 'object_posts' ),
			Switcher::current(),
			Db::table( 'object_posts' ),
			Providers::current()->default_language(),
			ObjectState::ACTIVE->value
		)->add( self::search_sql( $words, '', '', true ) )->add( SqlPart::of( ' LIMIT %d', max( 1, $limit ) ) );
		return array_values( array_filter( array_map( 'intval', Db::col( $sql ) ) ) );
	}

	private static function search_sql( array $words, string $lang, string $fallback, bool $any = false ): SqlPart {
		if ( array() === $words ) {
			return SqlPart::of( '' );
		}
		global $wpdb;
		$parts = array();
		foreach ( $words as $word ) {
			$like    = '%' . $wpdb->esc_like( $word ) . '%';
			$slug    = '%' . $wpdb->esc_like( strtolower( rawurlencode( $word ) ) ) . '%';
			$parts[] = SqlPart::of( '( ps.post_title LIKE %s OR ps.post_excerpt LIKE %s OR ps.post_content LIKE %s OR ps.post_name LIKE %s OR c.code LIKE %s )', $like, $like, $like, $slug, $like );
		}
		if ( $any || Settings::get( 'search_all_languages' ) ) {
			return SqlPart::of(
				' AND EXISTS ( SELECT 1 FROM %i ops JOIN %i ps ON ps.ID = ops.post_id AND ps.post_status = %s WHERE ops.object_type = %d AND ops.object_id = c.id AND ',
				Db::table( 'object_posts' ),
				$wpdb->posts,
				'publish',
				ObjectType::COURSE->value
			)->add( SqlPart::join( ' AND ', $parts ) )->add( ' )' );
		}
		return SqlPart::of(
			' AND EXISTS ( SELECT 1 FROM %i ops JOIN %i ps ON ps.ID = ops.post_id AND ps.post_status = %s WHERE ops.object_type = %d AND ops.object_id = c.id AND ops.lang IN ( %s, %s, %s ) AND ',
			Db::table( 'object_posts' ),
			$wpdb->posts,
			'publish',
			ObjectType::COURSE->value,
			$lang,
			$fallback,
			''
		)->add( SqlPart::join( ' AND ', $parts ) )->add( ' )' );
	}

	private static function order( string $orderby, ?Category $category ): string {
		if ( 'category' === $orderby ) {
			return null === $category ? 'newest' : $category->course_order->slug();
		}
		if ( 'manual' === $orderby && null !== $category ) {
			return CourseOrder::MANUAL->slug();
		}
		if ( 'arranged' === $orderby ) {
			return null !== $category ? CourseOrder::MANUAL->slug() : 'arranged';
		}
		return in_array( $orderby, array( 'title', 'newest', 'oldest', 'popularity', 'featured', 'rating', 'code' ), true ) ? $orderby : 'newest';
	}

	private static function badge_now( array $row, string $now ): ?array {
		if ( null === ( $row['badge_slug'] ?? null ) ) {
			return null;
		}
		$from  = $row['badge_from'] ?? null;
		$until = $row['badge_until'] ?? null;
		if ( ( null !== $from && (string) $from > $now ) || ( null !== $until && $now >= (string) $until ) ) {
			return null;
		}
		return array(
			'id'    => (int) $row['badge_id'],
			'slug'  => (string) $row['badge_slug'],
			'label' => (string) $row['badge_label'],
			'color' => (string) $row['badge_color'],
			'icon'  => (string) $row['badge_icon'],
		);
	}

	private static function any_post_sql( string $column ): SqlPart {
		global $wpdb;
		return SqlPart::of(
			'( SELECT pa.%i FROM %i opa JOIN %i pa ON pa.ID = opa.post_id AND pa.post_status = %s WHERE opa.object_type = 1 AND opa.object_id = c.id ORDER BY opa.post_id LIMIT 1 )',
			'ID' === $column ? 'ID' : 'post_title',
			Db::table( 'object_posts' ),
			$wpdb->posts,
			'publish'
		);
	}

	private static function from( string $lang, string $fallback, SqlPart|string $join = '', ?SqlPart $held = null ): SqlPart {
		global $wpdb;
		$head  = SqlPart::of( 'FROM %i c', Db::table( 'courses' ) )->add( $join );
		$state = null === $held
			? SqlPart::of( 'c.state = %d', ObjectState::ACTIVE->value )
			: SqlPart::of( '( c.state = %d OR ( c.state = %d AND ', ObjectState::ACTIVE->value, ObjectState::ARCHIVED->value )->add( $held )->add( ' ) )' );
		if ( $lang === $fallback ) {
			return $head->add( SqlPart::of(
				'
				LEFT JOIN %i opl ON opl.object_type = 1 AND opl.object_id = c.id AND opl.lang = %s
				LEFT JOIN %i pl ON pl.ID = opl.post_id AND pl.post_status = %s
				LEFT JOIN %i ph ON ph.ID = c.home_post_id AND ph.post_status = %s
				WHERE ',
				Db::table( 'object_posts' ),
				$lang,
				$wpdb->posts,
				'publish',
				$wpdb->posts,
				'publish'
			) )->add( $state )->add( ' AND COALESCE(pl.ID, ph.ID, ' )->add( self::any_post_sql( 'ID' ) )->add( ') IS NOT NULL' );
		}
		return $head->add( SqlPart::of(
			'
			LEFT JOIN %i opl ON opl.object_type = 1 AND opl.object_id = c.id AND opl.lang = %s
			LEFT JOIN %i pl ON pl.ID = opl.post_id AND pl.post_status = %s
			LEFT JOIN %i opd ON opd.object_type = 1 AND opd.object_id = c.id AND opd.lang = %s
			LEFT JOIN %i pd ON pd.ID = opd.post_id AND pd.post_status = %s
			LEFT JOIN %i ph ON ph.ID = c.home_post_id AND ph.post_status = %s
			WHERE ',
			Db::table( 'object_posts' ),
			$lang,
			$wpdb->posts,
			'publish',
			Db::table( 'object_posts' ),
			$fallback,
			$wpdb->posts,
			'publish',
			$wpdb->posts,
			'publish'
		) )->add( $state )->add( ' AND COALESCE(pl.ID, pd.ID, ph.ID, ' )->add( self::any_post_sql( 'ID' ) )->add( ') IS NOT NULL' );
	}

	private function public_count( string $lang, SqlPart $from ): int {
		$counts = get_option( self::COUNTS_OPTION, array() );
		$counts = is_array( $counts ) ? $counts : array();
		$entry  = $counts[ $lang ] ?? null;
		$now    = Clock::timestamp();
		if ( is_array( $entry ) && isset( $entry['n'], $entry['until'] ) && (int) $entry['until'] > $now ) {
			return (int) $entry['n'];
		}
		$n               = (int) Db::value( SqlPart::of( 'SELECT COUNT(*) ' )->add( $from ) );
		$counts[ $lang ] = array(
			'n'     => $n,
			'until' => $now + self::COUNTS_TTL,
		);
		update_option( self::COUNTS_OPTION, $counts, true );
		return $n;
	}

	public static function forget_counts(): void {
		Transaction::after_commit(
			static function (): void {
				if ( array() !== get_option( self::COUNTS_OPTION, array() ) ) {
					update_option( self::COUNTS_OPTION, array(), true );
				}
			}
		);
	}

	private static function excerpt( \WP_Post $post ): string {
		if ( post_password_required( $post ) ) {
			return '';
		}
		if ( '' !== trim( $post->post_excerpt ) ) {
			return wp_strip_all_tags( $post->post_excerpt );
		}
		return Words::whole_sentences( wp_strip_all_tags( excerpt_remove_blocks( strip_shortcodes( $post->post_content ) ) ), 30 );
	}
}
