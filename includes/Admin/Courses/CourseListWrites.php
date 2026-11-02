<?php

namespace RoosterLMS\Admin\Courses;

use RoosterLMS\Categories\CategoryAttributes;
use RoosterLMS\Categories\CourseOrder;
use RoosterLMS\Content\CurriculumLayout;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\CourseBuilder\Lessons\UnitFactory;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class CourseListWrites {

	public const MAX = 1000;

	public static function reorder_category( int $category_id, array $visible, Actor $actor, ?CourseOrder $order = null, ?CourseOrder &$was = null ): array {
		Authorize::manage_categories( $actor );
		$visible = array_values( array_unique( array_map( 'intval', $visible ) ) );
		if ( array() === $visible || count( $visible ) > self::MAX ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'order' ) );
		}
		$category = Services::category_repo()->get( $category_id );
		if ( null === $category || ! $category->is_active() || \RoosterLMS\Categories\CategoryTaxonomy::COURSE !== $category->taxonomy ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$was    = $category->course_order;
		$target = $order ?? CourseOrder::MANUAL;
		return (array) Transaction::run(
			static function () use ( $category_id, $visible, $category, $actor, $target ): array {
				\RoosterLMS\Data\Lock::shared( $category->taxonomy->lock_name() );
				$current = array_map( 'intval', Db::col( 'SELECT object_id FROM %i WHERE category_id = %d AND object_type = %d ORDER BY position = 0, position, object_id DESC', Db::table( 'category_objects' ), $category_id, ObjectType::COURSE->value ) );
				$full    = self::merge_order( $current, $visible );
				if ( null === $full ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'set_mismatch' ) );
				}
				Services::categories()->reorder_objects( $category_id, $full, $actor );
				if ( $target !== $category->course_order ) {
					Services::categories()->set_attributes( $category_id, CategoryAttributes::patch( array( 'course_order' => $target ) ), $actor );
				}
				return $full;
			}
		);
	}

	public static function rename_category( int $category_id, string $name, string $lang, Actor $actor ): string {
		Authorize::manage_categories( $actor );
		$name = sanitize_text_field( $name );
		if ( '' === $name ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'title' ) );
		}
		$term = self::category_term( $category_id, $lang );
		if ( $term <= 0 ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$taxonomy = \RoosterLMS\Content\Taxonomies::COURSE_CATEGORY;
		$current  = get_term( $term, $taxonomy );
		if ( ! $current instanceof \WP_Term ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( html_entity_decode( (string) $current->name, ENT_QUOTES, 'UTF-8' ) !== $name ) {
			$done = wp_update_term( $term, $taxonomy, array( 'name' => $name ) );
			if ( is_wp_error( $done ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'title' ) );
			}
		}
		$stored = get_term( $term, $taxonomy );
		return $stored instanceof \WP_Term ? html_entity_decode( (string) $stored->name, ENT_QUOTES, 'UTF-8' ) : $name;
	}

	public static function category_term( int $category_id, string $lang ): int {
		$category = Services::category_repo()->get( $category_id );
		if ( null === $category || ! $category->is_active() || \RoosterLMS\Categories\CategoryTaxonomy::COURSE !== $category->taxonomy ) {
			return 0;
		}
		$lang    = Language::normalize( $lang );
		$default = \RoosterLMS\I18n\Names::default_language();
		$best    = array( 99, 0 );
		foreach ( Db::rows( 'SELECT term_id, lang FROM %i WHERE category_id = %d ORDER BY term_id', Db::table( 'category_terms' ), $category_id ) as $row ) {
			$at   = Language::normalize( (string) $row['lang'] );
			$rank = $at === $lang ? 0 : ( $at === $default ? 1 : 2 );
			if ( $rank < $best[0] ) {
				$best = array( $rank, (int) $row['term_id'] );
			}
		}
		return $best[1];
	}

	public static function move_category( int $category_id, int $parent_id, array $visible, Actor $actor ): void {
		Authorize::manage_categories( $actor );
		$category = Services::category_repo()->get( $category_id );
		if ( null === $category || ! $category->is_active() || \RoosterLMS\Categories\CategoryTaxonomy::COURSE !== $category->taxonomy ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$visible = array_values( array_unique( array_map( 'intval', $visible ) ) );
		$at      = array_search( $category_id, $visible, true );
		if ( false === $at || count( $visible ) > self::MAX ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'order' ) );
		}
		$siblings = array_values(
			array_filter(
				array_map( static fn( \RoosterLMS\Categories\Category $c ): int => $c->id, Services::category_repo()->children( $category->taxonomy, $parent_id ) ),
				static fn( int $id ): bool => $id !== $category_id
			)
		);
		$position = 0;
		for ( $i = $at + 1; $i < count( $visible ) && 0 === $position; $i++ ) {
			$next = array_search( $visible[ $i ], $siblings, true );
			if ( false !== $next ) {
				$position = (int) $next + 1;
			}
		}
		for ( $i = $at - 1; $i >= 0 && 0 === $position; $i-- ) {
			$previous = array_search( $visible[ $i ], $siblings, true );
			if ( false !== $previous ) {
				$position = (int) $previous + 2;
			}
		}
		Services::categories()->move( $category_id, $parent_id, $position, $actor );
	}

	public static function set_course_order( int $category_id, CourseOrder $order, Actor $actor ): CourseOrder {
		Authorize::manage_categories( $actor );
		$category = Services::category_repo()->get( $category_id );
		if ( null === $category || ! $category->is_active() || \RoosterLMS\Categories\CategoryTaxonomy::COURSE !== $category->taxonomy ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( $order !== $category->course_order ) {
			Services::categories()->set_attributes( $category_id, CategoryAttributes::patch( array( 'course_order' => $order ) ), $actor );
		}
		return $category->course_order;
	}

	public static function merge_order( array $current, array $subset ): ?array {
		$in = array_flip( $subset );
		if ( count( array_intersect( $current, $subset ) ) !== count( $subset ) ) {
			return null;
		}
		$out  = array();
		$next = 0;
		foreach ( $current as $id ) {
			$out[] = isset( $in[ $id ] ) ? $subset[ $next++ ] : $id;
		}
		return $out;
	}

	public static function move_in_curriculum( int $course_id, string $kind, int $id, ?int $section, array $group, Actor $actor, string $rev = '' ): string {
		return (string) Transaction::run(
			static function () use ( $course_id, $kind, $id, $section, $group, $actor, $rev ): string {
				$current = Services::curriculum()->rev_for_update( $course_id, $actor );
				if ( '' !== $rev && ! hash_equals( $current, $rev ) ) {
					return $current;
				}
				Services::curriculum_repo()->forget();
				self::move_locked( $course_id, $kind, $id, $section, $group, $actor );
				return '';
			}
		);
	}

	private static function move_locked( int $course_id, string $kind, int $id, ?int $section, array $group, Actor $actor ): void {
		$repo     = Services::curriculum_repo();
		$sections = array();
		foreach ( $repo->sections_of_courses( array( $course_id ) )[ $course_id ] ?? array() as $s ) {
			$sections[] = $s->id;
		}
		$groups = array( 0 => array() );
		foreach ( $sections as $sid ) {
			$groups[ $sid ] = array();
		}
		foreach ( $repo->placements_of_course( $course_id ) as $p ) {
			$groups[ (int) ( $p->item->section_id ?? 0 ) ][] = $p->item->id;
		}
		$group = array_values( array_map( 'intval', $group ) );
		if ( CoursesTree::SECTION === $kind ) {
			if ( ! in_array( $id, $sections, true ) || self::sorted( $group ) !== self::sorted( $sections ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'set_mismatch' ) );
			}
			$sections = $group;
		} else {
			$from = null;
			foreach ( $groups as $key => $ids ) {
				if ( in_array( $id, $ids, true ) ) {
					$from = $key;
				}
			}
			$to = null === $section ? 0 : $section;
			if ( null === $from || ! isset( $groups[ $to ] ) ) {
				DomainError::raise( ErrorCode::NOT_FOUND );
			}
			$groups[ $from ] = array_values( array_diff( $groups[ $from ], array( $id ) ) );
			$expected        = array_merge( $groups[ $to ], array( $id ) );
			if ( self::sorted( $group ) !== self::sorted( $expected ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'set_mismatch' ) );
			}
			$groups[ $to ] = $group;
		}
		$items = array();
		foreach ( $groups[0] as $item ) {
			$items[] = array(
				'item_id'    => $item,
				'section_id' => null,
			);
		}
		foreach ( $sections as $sid ) {
			foreach ( $groups[ $sid ] ?? array() as $item ) {
				$items[] = array(
					'item_id'    => $item,
					'section_id' => $sid,
				);
			}
		}
		Services::curriculum()->apply_layout( $course_id, new CurriculumLayout( $sections, $items ), $actor );
	}

	private static function sorted( array $ids ): array {
		$ids = array_values( array_map( 'intval', $ids ) );
		sort( $ids );
		return $ids;
	}

	public static function post_in( ObjectType $type, int $object_id, string $lang ): int {
		$lang = Language::normalize( $lang );
		$rows = Db::rows( 'SELECT post_id, lang FROM %i WHERE object_type = %d AND object_id = %d', Db::table( 'object_posts' ), $type->value, $object_id );
		foreach ( $rows as $row ) {
			if ( '' !== $lang && Language::normalize( (string) $row['lang'] ) === $lang && 'trash' !== get_post_status( (int) $row['post_id'] ) ) {
				return (int) $row['post_id'];
			}
		}
		$home = ObjectType::COURSE === $type
			? (int) ( Services::course_repo()->get( $object_id )->home_post_id ?? 0 )
			: (int) ( Services::unit_repo()->get_many( array( $object_id ) )[ $object_id ]->home_post_id ?? 0 );
		return $home;
	}

	public static function rename_post( int $post_id, string $title, Actor $actor ): string {
		Authorize::edit_post( $actor, $post_id );
		$title = sanitize_text_field( $title );
		if ( '' === $title ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'title' ) );
		}
		if ( (string) get_post_field( 'post_title', $post_id, 'raw' ) !== $title ) {
			$done = wp_update_post(
				wp_slash(
					array(
						'ID'         => $post_id,
						'post_title' => $title,
					)
				),
				true
			);
			if ( is_wp_error( $done ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'title' ) );
			}
		}
		return (string) get_post_field( 'post_title', $post_id, 'raw' );
	}

	public static function rename_section( int $section_id, string $title, string $lang, Actor $actor ): string {
		$title = sanitize_text_field( $title );
		if ( '' === $title ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'title' ) );
		}
		if ( Strings::writes_stored( $lang ) ) {
			Services::curriculum()->rename_section( $section_id, $title, $actor );
			return $title;
		}
		$row = Db::row( 'SELECT course_id, title FROM %i WHERE id = %d', Db::table( 'sections' ), $section_id );
		if ( null === $row ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$course = Services::course_repo()->get( (int) $row['course_id'] );
		Authorize::edit_post( $actor, (int) ( $course->home_post_id ?? 0 ) );
		Services::strings()->save_translation( TextObject::SECTION, $section_id, (string) $row['title'], Strings::edit_language( $lang ), $title, $actor );
		return $title;
	}

	public static function quick_add( int $course_id, string $kind, string $title, ?int $section, array $unit_ids, string $lang, Actor $actor ): array {
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		Authorize::edit_post( $actor, $course->home_post_id );
		$out   = array(
			'placed'  => array(),
			'section' => 0,
			'post'    => 0,
			'unit'    => 0,
		);
		$title = sanitize_text_field( $title );
		if ( 'section' === $kind ) {
			if ( '' === $title ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'title' ) );
			}
			$added          = Services::curriculum()->add_section( $course_id, $title, $actor );
			$out['section'] = $added->id;
			Services::strings()->created_in( TextObject::SECTION, $added->id, $title, $lang, $actor );
			return $out;
		}
		if ( 'existing' === $kind ) {
			$units = array_values( array_unique( array_filter( array_map( 'intval', $unit_ids ) ) ) );
			if ( array() === $units ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'units' ) );
			}
			$out['placed'] = Services::curriculum()->add_units( $course_id, $units, $section, $actor );
			return $out;
		}
		$kind = 'lesson' === $kind ? 'text' : $kind;
		if ( ! UnitFactory::can_create( $kind, $actor->user_id ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		list( $unit, $item, $post ) = UnitFactory::create( $course_id, $kind, $title, (int) $section, PHP_INT_MAX, '', $actor );
		$out['placed']              = array( $unit => $item );
		$out['post']                = $post;
		$out['unit']                = $unit;
		return $out;
	}

	public static function quick_edit( int $course_id, int $post_id, array $changes, Actor $actor ): bool {
		if ( Services::course_repo()->id_for_post( $post_id ) !== $course_id ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		Authorize::edit_post( $actor, $post_id );
		$update = array( 'ID' => $post_id );
		if ( isset( $changes['title'] ) ) {
			$title = sanitize_text_field( (string) $changes['title'] );
			if ( '' === $title ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'title' ) );
			}
			$update['post_title'] = $title;
		}
		if ( isset( $changes['slug'] ) ) {
			$update['post_name'] = sanitize_title( (string) $changes['slug'] );
		}
		if ( isset( $changes['status'] ) ) {
			$status = (string) $changes['status'];
			if ( ! in_array( $status, array( 'publish', 'draft', 'pending', 'private' ), true ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'status' ) );
			}
			$was = (string) get_post_status( $post_id );
			if ( $status !== $was && in_array( $status, array( 'publish', 'private' ), true ) && ! \RoosterLMS\Domain\Users::can( $actor->user_id, 'publish_post', $post_id ) ) {
				DomainError::raise( ErrorCode::FORBIDDEN );
			}
			$update['post_status'] = $status;
		}
		if ( count( $update ) > 1 ) {
			$done = wp_update_post( wp_slash( $update ), true );
			if ( is_wp_error( $done ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'post' ) );
			}
		}
		if ( isset( $changes['categories'] ) && is_array( $changes['categories'] ) ) {
			return Services::categories()->set_filing( ObjectType::COURSE, $course_id, array_map( 'intval', $changes['categories'] ), $actor );
		}
		return false;
	}

	public static function item_flags( int $item_id, ?bool $required, ?bool $preview, Actor $actor ): bool {
		return Services::curriculum()->set_item_flags( $item_id, $required, $preview, $actor );
	}
}
