<?php

namespace RoosterLMS\Import\Tutor;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\Lms\Group;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\TranslationGroups;

defined( 'ABSPATH' ) || exit;

final class Reader {

	public const KINDS = array(
		Schema::LESSON     => 'lesson',
		Schema::CB_LESSON  => 'lesson',
		Schema::QUIZ       => 'quiz',
		Schema::ASSIGNMENT => 'assignment',
		Schema::ZOOM       => 'zoom',
		Schema::MEET       => 'meet',
	);

	public static function course_groups( array $options ): array {
		return TranslationGroups::posts( array( Schema::COURSE ), PostTypes::COURSE, Schema::SOURCE, $options );
	}

	public static function course_posts( array $options ): array {
		$ids = array();
		foreach ( self::course_groups( $options ) as $group ) {
			$ids = array_merge( $ids, $group->ids() );
		}
		return RawReader::ids( $ids );
	}

	public static function topics( array $course_posts, array $options ): array {
		global $wpdb;
		$out      = array();
		$excluded = RawReader::excluded_statuses( $options );
		foreach ( array_chunk( RawReader::ids( $course_posts ), RawReader::CHUNK ) as $chunk ) {
			$rows = Db::rows(

					'SELECT ID, post_parent, post_title, post_status FROM %i WHERE post_type = %s AND post_parent IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') AND post_status NOT IN (' . implode( ',', array_fill( 0, count( $excluded ), '%s' ) ) . ') ORDER BY post_parent, menu_order, ID',
					array_merge( array( $wpdb->posts, Schema::TOPIC ), $chunk, $excluded )

			);
			foreach ( $rows as $row ) {
				$out[ (int) $row['post_parent'] ][] = array(
					'id'     => (int) $row['ID'],
					'title'  => (string) $row['post_title'],
					'status' => (string) $row['post_status'],
				);
			}
		}
		return $out;
	}

	public static function item_posts( array $options ): array {
		global $wpdb;
		$courses = self::course_posts( $options );
		if ( array() === $courses ) {
			return array();
		}
		$topics = array();
		foreach ( self::topics( $courses, $options ) as $list ) {
			foreach ( $list as $topic ) {
				$topics[] = $topic['id'];
			}
		}
		$excluded = RawReader::excluded_statuses( $options );
		$types    = array_merge( Schema::item_types(), array( PostTypes::LESSON, PostTypes::QUIZ ) );
		$out      = array();
		$parents  = array_merge( $topics, $courses );
		foreach ( array_chunk( RawReader::ids( $parents ), RawReader::CHUNK ) as $chunk ) {
			$rows = Db::rows(

					'SELECT ID, post_type, post_parent, menu_order, post_status FROM %i WHERE post_parent IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') AND post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') AND post_status NOT IN (' . implode( ',', array_fill( 0, count( $excluded ), '%s' ) ) . ') ORDER BY ID',
					array_merge( array( $wpdb->posts ), $chunk, $types, $excluded )

			);
			foreach ( $rows as $row ) {
				$out[ (int) $row['ID'] ] = array(
					'type'   => (string) $row['post_type'],
					'parent' => (int) $row['post_parent'],
					'order'  => (int) $row['menu_order'],
					'status' => (string) $row['post_status'],
				);
			}
		}
		foreach ( self::content_bank( $courses ) as $link ) {
			$id = $link['content'];
			if ( isset( $out[ $id ] ) ) {
				continue;
			}
			$row = Db::row( 'SELECT ID, post_type, post_status FROM %i WHERE ID = %d', $wpdb->posts, $id );
			if ( null !== $row && ! in_array( (string) $row['post_status'], $excluded, true ) ) {
				$out[ $id ] = array(
					'type'   => (string) $row['post_type'],
					'parent' => 0,
					'order'  => 0,
					'status' => (string) $row['post_status'],
				);
			}
		}
		$original = self::original_types( array_keys( $out ) );
		$courses  = array_flip( $courses );
		foreach ( $out as $id => $row ) {
			$type = $original[ $id ] ?? $row['type'];
			if ( isset( $courses[ $row['parent'] ] ) && ! in_array( $type, array( Schema::ZOOM, Schema::MEET ), true ) ) {
				unset( $out[ $id ] );
				continue;
			}
			if ( ! isset( self::KINDS[ $type ] ) ) {
				$type = Schema::LESSON;
			}
			$out[ $id ]['type'] = $type;
		}
		ksort( $out );
		return $out;
	}

	public static function content_bank( array $course_posts ): array {
		global $wpdb;
		if ( ! RawReader::has_table( Schema::T_CB_USAGE ) || array() === $course_posts ) {
			return array();
		}
		$out = array();
		foreach ( array_chunk( RawReader::ids( $course_posts ), RawReader::CHUNK ) as $chunk ) {
			$rows = Db::rows(

					'SELECT id, course_id, topic_id, content_id, content_order FROM %i WHERE course_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ") AND content_id > 0 AND object_type = 'lesson' AND ( copied_post_id IS NULL OR copied_post_id = 0 ) AND ( quiz_id IS NULL OR quiz_id = 0 ) ORDER BY content_order, id",
					array_merge( array( $wpdb->prefix . Schema::T_CB_USAGE ), $chunk )

			);
			foreach ( $rows as $row ) {
				$out[] = array(
					'course'  => (int) $row['course_id'],
					'topic'   => (int) $row['topic_id'],
					'content' => (int) $row['content_id'],
					'order'   => (int) $row['content_order'],
					'id'      => (int) $row['id'],
				);
			}
		}
		return $out;
	}

	public static function unit_groups( array $options ): array {
		$items = self::item_posts( $options );
		if ( array() === $items ) {
			return array();
		}
		$out = array();
		foreach ( array( array( array( Schema::QUIZ ), PostTypes::QUIZ ), array( array( Schema::LESSON, Schema::CB_LESSON, Schema::ASSIGNMENT, Schema::ZOOM, Schema::MEET ), PostTypes::LESSON ) ) as $pair ) {
			foreach ( TranslationGroups::posts( $pair[0], $pair[1], Schema::SOURCE, $options ) as $group ) {
				$members = array_filter( $group->members, static fn( int $id ): bool => isset( $items[ $id ] ) );
				if ( array() === $members ) {
					continue;
				}
				$home = isset( $members[ $group->home_lang() ] ) ? $group->home : (int) min( $members );
				$g    = count( $members ) === count( $group->members ) ? $group : new Group( $home, $members, $group->trid, 0, 0, $group->provider );
				if ( ! isset( $out[ $home ] ) ) {
					$out[ $home ] = array(
						'group' => $g,
						'kind'  => self::KINDS[ $items[ $home ]['type'] ] ?? 'lesson',
					);
				}
			}
		}
		ksort( $out );
		return $out;
	}

	public static function curriculum( Group $course, array $options, array $items ): array {
		$topics = self::topics( $course->ids(), $options );
		$source = isset( $topics[ $course->home ] ) ? $course->home : (int) ( array_key_first( $topics ) ?? 0 );
		$banks  = array();
		foreach ( self::content_bank( array( $source ) ) as $link ) {
			$banks[ $link['topic'] ][] = $link;
		}
		$children = array();
		$live     = array();
		$members  = array_flip( $course->ids() );
		foreach ( $items as $id => $row ) {
			if ( isset( $members[ $row['parent'] ] ) ) {
				$live[] = array( $row['order'], $id );
				continue;
			}
			$children[ $row['parent'] ][] = array( $row['order'], 0, $id, $id );
		}
		$out = array();
		foreach ( $topics[ $source ] ?? array() as $index => $topic ) {
			$list = $children[ $topic['id'] ] ?? array();
			foreach ( $banks[ $topic['id'] ] ?? array() as $link ) {
				if ( isset( $items[ $link['content'] ] ) ) {
					$list[] = array( $link['order'], 1, $link['id'], $link['content'] );
				}
			}
			usort( $list, static fn( array $a, array $b ): int => array( $a[0], $a[1], $a[2] ) <=> array( $b[0], $b[1], $b[2] ) );
			$titles = array();
			foreach ( $course->members as $lang => $post_id ) {
				if ( $post_id !== $source && isset( $topics[ $post_id ][ $index ] ) ) {
					$titles[ (string) $lang ] = trim( $topics[ $post_id ][ $index ]['title'] );
				}
			}
			$out[] = array(
				'topic'  => $topic['id'],
				'title'  => trim( $topic['title'] ),
				'titles' => array_filter( $titles ),
				'items'  => array_values( array_unique( array_column( $list, 3 ) ) ),
			);
		}
		if ( array() !== $live ) {
			sort( $live );
			$out[] = array(
				'topic'  => 0,
				'title'  => '',
				'titles' => array(),
				'items'  => array_column( $live, 1 ),
			);
		}
		return $out;
	}

	public static function original_types( array $post_ids ): array {
		$out = array();
		foreach ( array_chunk( RawReader::ids( $post_ids ), RawReader::CHUNK ) as $chunk ) {
			$keys = array_map( 'strval', $chunk );
			$rows = Db::rows(

					'SELECT source_key, prev_json FROM %i WHERE source_lms = %s AND source_type = %s AND source_key IN (' . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ')',
					array_merge( array( Db::table( 'import_map' ), Schema::SOURCE, 'post' ), $keys )

			);
			foreach ( $rows as $row ) {
				$prev = json_decode( (string) $row['prev_json'], true );
				if ( is_array( $prev ) && is_string( $prev['post_type'] ?? null ) ) {
					$out[ (int) $row['source_key'] ] = $prev['post_type'];
				}
			}
		}
		return $out;
	}

	public static function objects( ObjectType $type, array $post_ids ): array {
		$out = array();
		foreach ( array_chunk( RawReader::ids( $post_ids ), RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( 'SELECT post_id, object_id FROM %i WHERE object_type = %d AND post_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( Db::table( 'object_posts' ), $type->value ), $chunk ) ) as $row ) {
				$out[ (int) $row['post_id'] ] = (int) $row['object_id'];
			}
		}
		return $out;
	}

	public static function items( array $course_ids ): array {
		$out = array();
		foreach ( array_chunk( RawReader::ids( $course_ids ), RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( 'SELECT id, course_id, unit_id FROM %i WHERE state = 1 AND course_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY id', array_merge( array( Db::table( 'items' ) ), $chunk ) ) as $row ) {
				$out[ (int) $row['course_id'] . ':' . (int) $row['unit_id'] ] ??= (int) $row['id'];
			}
		}
		return $out;
	}

	public static function placements( array $unit_ids ): array {
		$out = array();
		foreach ( array_chunk( RawReader::ids( $unit_ids ), RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( 'SELECT id, course_id, unit_id FROM %i WHERE state = 1 AND unit_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY id', array_merge( array( Db::table( 'items' ) ), $chunk ) ) as $row ) {
				$out[ (int) $row['unit_id'] ] ??= array(
					'item'   => (int) $row['id'],
					'course' => (int) $row['course_id'],
				);
			}
		}
		return $out;
	}

	public static function cycles( array $user_ids, array $course_ids ): array {
		$out     = array();
		$courses = RawReader::ids( $course_ids );
		if ( array() === $courses ) {
			return $out;
		}
		foreach ( array_chunk( RawReader::ids( $user_ids ), RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( 'SELECT user_id, course_id, cycle FROM %i WHERE user_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') AND course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ')', array_merge( array( Db::table( 'enrolments' ) ), $chunk, $courses ) ) as $row ) {
				$out[ (int) $row['user_id'] . ':' . (int) $row['course_id'] ] = max( 1, (int) $row['cycle'] );
			}
		}
		return $out;
	}

	public static function langs( array $groups ): array {
		$out = array();
		foreach ( $groups as $group ) {
			foreach ( $group->members as $lang => $id ) {
				$out[ (int) $id ] = (string) $lang;
			}
		}
		return $out;
	}

	public static function post_langs( array $post_ids, array $types ): array {
		global $wpdb;
		$ids = RawReader::ids( $post_ids );
		$out = array();
		if ( array() === $ids ) {
			return $out;
		}
		if ( \RoosterLMS\Import\Lms\Adopter::has_icl() ) {
			foreach ( TranslationGroups::icl_rows( array_map( static fn( string $t ): string => 'post_' . $t, $types ), $ids ) as $id => $row ) {
				$out[ $id ] = \RoosterLMS\I18n\Language::normalize( $row['lang'] );
			}
		}
		$rest = array_values( array_diff( $ids, array_keys( $out ) ) );
		foreach ( array_chunk( $rest, RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( "SELECT tr.object_id, t.slug FROM %i tr JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'language' JOIN %i t ON t.term_id = tt.term_id WHERE tr.object_id IN (" . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms ), $chunk ) ) as $row ) {
				$out[ (int) $row['object_id'] ] = \RoosterLMS\I18n\Language::normalize( (string) $row['slug'] );
			}
		}
		return $out;
	}

	public static function option( string $key ) {
		$options = RawReader::option( Schema::OPT_OPTIONS );
		return is_array( $options ) ? ( $options[ $key ] ?? null ) : null;
	}

	public static function ledger( string $source_type, array $keys ): array {
		$out  = array();
		$keys = array_values( array_unique( array_map( 'strval', $keys ) ) );
		foreach ( array_chunk( $keys, RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( 'SELECT source_key, object_id FROM %i WHERE source_lms = %s AND source_type = %s AND source_key IN (' . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ')', array_merge( array( Db::table( 'import_map' ), Schema::SOURCE, $source_type ), $chunk ) ) as $row ) {
				$out[ (string) $row['source_key'] ] = (int) $row['object_id'];
			}
		}
		return $out;
	}

	public static function ledger_all( string $source_type, ImportObject $type ): array {
		$out = array();
		foreach ( Db::rows( 'SELECT source_key, object_id FROM %i WHERE source_lms = %s AND source_type = %s AND object_type = %d ORDER BY source_key', Db::table( 'import_map' ), Schema::SOURCE, $source_type, $type->value ) as $row ) {
			$out[ (string) $row['source_key'] ] = (int) $row['object_id'];
		}
		return $out;
	}
}
