<?php

namespace RoosterLMS\Import\LearnPress;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\Lms\Group;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\TranslationGroups;

defined( 'ABSPATH' ) || exit;

final class Reader {

	public const SOURCE = 'learnpress';

	public const COURSE       = 'lp_course';
	public const LESSON       = 'lp_lesson';
	public const QUIZ         = 'lp_quiz';
	public const QUESTION     = 'lp_question';
	public const ORDER        = 'lp_order';
	public const ASSIGNMENT   = 'lp_assignment';
	public const CERT         = 'lp_cert';
	public const ANNOUNCEMENT = 'lp_announcements';
	public const PACKAGE      = 'lp_package';
	public const COLLECTION   = 'lp_collection';
	public const COUPON       = 'lp_coupon';

	public const CATEGORY = 'course_category';
	public const TAG      = 'course_tag';

	public const SECTIONS      = 'learnpress_sections';
	public const SECTION_ITEMS = 'learnpress_section_items';
	public const USER_ITEMS    = 'learnpress_user_items';
	public const USER_ITEMMETA = 'learnpress_user_itemmeta';
	public const RESULTS       = 'learnpress_user_item_results';
	public const QUIZ_Q        = 'learnpress_quiz_questions';
	public const ANSWERS       = 'learnpress_question_answers';
	public const ANSWERMETA    = 'learnpress_question_answermeta';
	public const ORDER_ITEMS   = 'learnpress_order_items';
	public const ORDER_ITEMETA = 'learnpress_order_itemmeta';
	public const FILES         = 'learnpress_files';

	public const COURSE_META = array( '_lp_regular_price', '_lp_price', '_lp_sale_price', '_lp_sale_start', '_lp_sale_end', '_lp_level', '_lp_duration', '_lp_block_expire_duration', '_lp_max_students', '_lp_retake_count', '_lp_featured', '_lp_external_link_buy_course', '_lp_course_result', '_lp_passing_condition', '_lp_no_required_enroll', '_lp_cert', '_lp_content_drip_enable', '_lp_content_drip_drip_type', '_lp_drip_items', '_lp_coming_soon', '_lp_coming_soon_msg', '_lp_coming_soon_end_time', '_lp_coming_soon_countdown', '_lp_coming_soon_details', '_lp_coming_soon_show_price', '_lp_key_features', '_lp_requirements', '_lp_target_audiences', '_lp_faqs' );

	private static array $groups = array();

	public static function groups( string $type, string $ours, array $options ): array {
		$memo = $type . '|' . wp_json_encode( array( $options['include_trash'] ?? false, $options['include_drafts'] ?? true, self::signature( $type, $ours ) ) );
		if ( isset( self::$groups[ $memo ] ) ) {
			return self::$groups[ $memo ];
		}
		$out = array();
		foreach ( TranslationGroups::posts( array( $type ), $ours, self::SOURCE, $options ) as $group ) {
			$original = self::original_types( $group->ids() );
			$members  = array();
			foreach ( $group->members as $lang => $id ) {
				if ( ( $original[ (int) $id ] ?? '' ) === $type ) {
					$members[ (string) $lang ] = (int) $id;
				}
			}
			if ( array() === $members ) {
				continue;
			}
			$home  = in_array( $group->home, $members, true ) ? $group->home : (int) min( $members );
			$out[] = new Group( $home, $members, $group->trid, 0, 0, $group->provider );
		}
		usort( $out, static fn( Group $a, Group $b ): int => $a->home <=> $b->home );
		self::$groups[ $memo ] = $out;
		return $out;
	}

	public static function forget(): void {
		self::$groups = array();
	}

	private static function signature( string $type, string $ours ): string {
		global $wpdb;
		$posts = Db::row( 'SELECT COUNT(*) AS n, COALESCE(MAX(ID), 0) AS m, COALESCE(SUM(CRC32(CONCAT(ID, post_type, post_status, post_modified_gmt))), 0) AS h FROM %i WHERE post_type IN (%s, %s)', $wpdb->posts, $type, $ours );
		$map   = Db::row( 'SELECT COUNT(*) AS n, COALESCE(MAX(object_id), 0) AS m FROM %i WHERE source_lms = %s AND source_type = %s', Db::table( 'import_map' ), self::SOURCE, 'post' );
		return implode( ':', array( $posts['n'] ?? 0, $posts['m'] ?? 0, $posts['h'] ?? 0, $map['n'] ?? 0, $map['m'] ?? 0 ) );
	}

	public static function index( array $groups ): array {
		$out = array();
		foreach ( $groups as $group ) {
			foreach ( $group->members as $id ) {
				$out[ (int) $id ] = $group;
			}
		}
		return $out;
	}

	public static function original_types( array $ids ): array {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( RawReader::ids( $ids ), RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( 'SELECT ID, post_type FROM %i WHERE ID IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( $wpdb->posts ), $chunk ) ) as $row ) {
				$out[ (int) $row['ID'] ] = (string) $row['post_type'];
			}
			foreach ( Db::rows( 'SELECT source_key, prev_json FROM %i WHERE source_lms = %s AND source_type = %s AND object_type = %d AND object_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( Db::table( 'import_map' ), self::SOURCE, 'post', ImportObject::POST->value ), $chunk ) ) as $row ) {
				$prev = json_decode( (string) $row['prev_json'], true );
				if ( is_array( $prev ) && is_string( $prev['post_type'] ?? null ) ) {
					$out[ (int) $row['source_key'] ] = $prev['post_type'];
				}
			}
		}
		return $out;
	}

	public static function posts( array $ids ): array {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( RawReader::ids( $ids ), RawReader::CHUNK ) as $chunk ) {
			$rows = Db::rows( 'SELECT ID, post_type, post_status, post_author, post_parent, menu_order, post_title, post_content, post_excerpt, post_date_gmt FROM %i WHERE ID IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( $wpdb->posts ), $chunk ) );
			foreach ( $rows as $row ) {
				$out[ (int) $row['ID'] ] = array(
					'type'     => (string) $row['post_type'],
					'status'   => (string) $row['post_status'],
					'author'   => (int) $row['post_author'],
					'parent'   => (int) $row['post_parent'],
					'order'    => (int) $row['menu_order'],
					'title'    => (string) $row['post_title'],
					'content'  => (string) $row['post_content'],
					'excerpt'  => (string) $row['post_excerpt'],
					'date_gmt' => (string) $row['post_date_gmt'],
				);
			}
		}
		return $out;
	}

	public static function meta( array $ids, array $keys ): array {
		return RawReader::post_meta( $ids, $keys );
	}

	public static function meta_all( array $ids, array $keys ): array {
		global $wpdb;
		$out = array();
		$ids = RawReader::ids( $ids );
		if ( array() === $ids || array() === $keys ) {
			return $out;
		}
		foreach ( array_chunk( $ids, RawReader::CHUNK ) as $chunk ) {
			$rows = Db::rows( 'SELECT post_id, meta_key, meta_value FROM %i WHERE post_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') AND meta_key IN (' . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ') ORDER BY meta_id', array_merge( array( $wpdb->postmeta ), $chunk, array_values( $keys ) ) );
			foreach ( $rows as $row ) {
				$out[ (int) $row['post_id'] ][ (string) $row['meta_key'] ][] = RawReader::value( (string) $row['meta_value'] );
			}
		}
		return $out;
	}

	public static function meta_prefixed( array $ids, string $prefix ): array {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( RawReader::ids( $ids ), RawReader::CHUNK ) as $chunk ) {
			$rows = Db::rows( 'SELECT post_id, meta_key, meta_value FROM %i WHERE post_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') AND meta_key LIKE %s ORDER BY meta_id', array_merge( array( $wpdb->postmeta ), $chunk, array( $wpdb->esc_like( $prefix ) . '%' ) ) );
			foreach ( $rows as $row ) {
				$out[ (int) $row['post_id'] ][ substr( (string) $row['meta_key'], strlen( $prefix ) ) ] ??= RawReader::value( (string) $row['meta_value'] );
			}
		}
		return $out;
	}

	public static function id_list( $value ): array {
		$out  = array();
		$list = is_array( $value ) ? $value : array( $value );
		foreach ( $list as $item ) {
			if ( is_array( $item ) ) {
				$out = array_merge( $out, self::id_list( $item ) );
				continue;
			}
			if ( is_string( $item ) && ( str_starts_with( trim( $item ), '[' ) || is_serialized( $item ) ) ) {
				$decoded = is_serialized( $item ) ? RawReader::value( $item ) : json_decode( $item, true );
				$out     = array_merge( $out, is_array( $decoded ) ? self::id_list( $decoded ) : array() );
				continue;
			}
			foreach ( is_string( $item ) ? explode( ',', $item ) : array( $item ) as $part ) {
				$id = RawReader::int( is_string( $part ) ? trim( $part ) : $part );
				if ( $id > 0 ) {
					$out[] = $id;
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	public static function sections( array $course_posts ): array {
		global $wpdb;
		$out = array();
		if ( ! RawReader::has_table( self::SECTIONS ) ) {
			return $out;
		}
		$desc = RawReader::has_column( self::SECTIONS, 'section_description' ) ? 'section_description' : "''";
		foreach ( array_chunk( RawReader::ids( $course_posts ), RawReader::CHUNK ) as $chunk ) {
			$sql = 'SELECT section_id, section_name, section_course_id, section_order, ' . $desc . ' AS section_description FROM %i WHERE section_course_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY section_course_id, section_order, section_id';
			foreach ( Db::rows( $sql, array_merge( array( $wpdb->prefix . self::SECTIONS ), $chunk ) ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the query is constant SQL (one of two column lists) with placeholders; every value is a replacement.
				$out[ (int) $row['section_course_id'] ][] = array(
					'id'          => (int) $row['section_id'],
					'name'        => (string) $row['section_name'],
					'description' => (string) $row['section_description'],
					'order'       => (int) $row['section_order'],
				);
			}
		}
		return $out;
	}

	public static function section_items( array $section_ids ): array {
		global $wpdb;
		$out = array();
		if ( ! RawReader::has_table( self::SECTION_ITEMS ) ) {
			return $out;
		}
		foreach ( array_chunk( RawReader::ids( $section_ids ), RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( 'SELECT section_item_id, section_id, item_id, item_order, item_type FROM %i WHERE section_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY section_id, item_order, section_item_id', array_merge( array( $wpdb->prefix . self::SECTION_ITEMS ), $chunk ) ) as $row ) {
				$out[ (int) $row['section_id'] ][] = array(
					'id'    => (int) $row['section_item_id'],
					'item'  => (int) $row['item_id'],
					'type'  => (string) $row['item_type'],
					'order' => (int) $row['item_order'],
				);
			}
		}
		return $out;
	}

	public static function courses_of_items( array $item_posts ): array {
		global $wpdb;
		$out = array();
		if ( ! RawReader::has_table( self::SECTION_ITEMS ) || ! RawReader::has_table( self::SECTIONS ) ) {
			return $out;
		}
		foreach ( array_chunk( RawReader::ids( $item_posts ), RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( 'SELECT DISTINCT si.item_id, s.section_course_id FROM %i si JOIN %i s ON s.section_id = si.section_id WHERE si.item_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY si.item_id, s.section_course_id', array_merge( array( $wpdb->prefix . self::SECTION_ITEMS, $wpdb->prefix . self::SECTIONS ), $chunk ) ) as $row ) {
				$out[ (int) $row['item_id'] ][] = (int) $row['section_course_id'];
			}
		}
		return $out;
	}

	public static function quiz_questions( array $quiz_posts ): array {
		global $wpdb;
		$out = array();
		if ( ! RawReader::has_table( self::QUIZ_Q ) ) {
			return $out;
		}
		foreach ( array_chunk( RawReader::ids( $quiz_posts ), RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( 'SELECT quiz_id, question_id FROM %i WHERE quiz_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY quiz_id, question_order, quiz_question_id', array_merge( array( $wpdb->prefix . self::QUIZ_Q ), $chunk ) ) as $row ) {
				$out[ (int) $row['quiz_id'] ][] = (int) $row['question_id'];
			}
		}
		return $out;
	}

	public static function lp4_answers(): bool {
		return RawReader::has_column( self::ANSWERS, 'title' );
	}

	public static function answers( array $question_posts ): array {
		global $wpdb;
		$out = array();
		if ( ! self::lp4_answers() ) {
			return $out;
		}
		foreach ( array_chunk( RawReader::ids( $question_posts ), RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( 'SELECT question_answer_id, question_id, title, value, is_true, `order` FROM %i WHERE question_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY question_id, `order`, question_answer_id', array_merge( array( $wpdb->prefix . self::ANSWERS ), $chunk ) ) as $row ) {
				$out[ (int) $row['question_id'] ][] = array(
					'id'      => (int) $row['question_answer_id'],
					'title'   => (string) $row['title'],
					'value'   => (string) $row['value'],
					'correct' => 'yes' === strtolower( trim( (string) $row['is_true'] ) ),
				);
			}
		}
		return $out;
	}

	public static function blanks( array $answer_ids ): array {
		global $wpdb;
		$out = array();
		if ( ! RawReader::has_table( self::ANSWERMETA ) ) {
			return $out;
		}
		foreach ( array_chunk( RawReader::ids( $answer_ids ), RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( 'SELECT learnpress_question_answer_id AS answer, meta_value FROM %i WHERE meta_key = %s AND learnpress_question_answer_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY meta_id', array_merge( array( $wpdb->prefix . self::ANSWERMETA, '_blanks' ), $chunk ) ) as $row ) {
				$raw = RawReader::value( (string) $row['meta_value'] );
				if ( is_string( $raw ) && '' !== $raw ) {
					$raw = json_decode( $raw, true );
				}
				$blanks = array();
				foreach ( is_array( $raw ) ? $raw : array() as $key => $blank ) {
					if ( is_array( $blank ) ) {
						$id            = isset( $blank['id'] ) && '' !== (string) $blank['id'] ? (string) $blank['id'] : ( is_int( $key ) ? 'blank-' . count( $blanks ) : (string) $key );
						$blanks[ $id ] = array( 'id' => $id ) + $blank;
					}
				}
				$out[ (int) $row['answer'] ] = $blanks;
			}
		}
		return $out;
	}

	public static function user_items( array $ids ): array {
		$out = array();
		if ( ! RawReader::has_table( self::USER_ITEMS ) ) {
			return $out;
		}
		foreach ( RawReader::rows_in( self::USER_ITEMS, 'user_item_id', $ids, 'user_item_id' ) as $row ) {
			$out[ (int) $row['user_item_id'] ] = self::user_item( $row );
		}
		return $out;
	}

	public static function user_items_of( array $users, array $types ): array {
		global $wpdb;
		$out = array();
		if ( ! RawReader::has_table( self::USER_ITEMS ) || array() === $types ) {
			return $out;
		}
		foreach ( array_chunk( RawReader::ids( $users ), RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( 'SELECT * FROM %i WHERE user_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') AND item_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') ORDER BY user_id, user_item_id', array_merge( array( $wpdb->prefix . self::USER_ITEMS ), $chunk, array_values( $types ) ) ) as $row ) {
				$out[ (int) $row['user_id'] ][] = self::user_item( $row );
			}
		}
		return $out;
	}

	public static function users_with_items( array $types, int $after, int $limit ): array {
		global $wpdb;
		if ( ! RawReader::has_table( self::USER_ITEMS ) || array() === $types ) {
			return array();
		}
		return array_map( 'intval', Db::col( 'SELECT DISTINCT user_id FROM %i WHERE item_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') AND user_id > %d ORDER BY user_id LIMIT %d', array_merge( array( $wpdb->prefix . self::USER_ITEMS ), array_values( $types ), array( $after, max( 1, $limit ) ) ) ) );
	}

	public static function user_items_page( string $type, int $after, int $limit ): array {
		global $wpdb;
		$out = array();
		if ( ! RawReader::has_table( self::USER_ITEMS ) ) {
			return $out;
		}
		foreach ( Db::rows( 'SELECT * FROM %i WHERE item_type = %s AND user_item_id > %d ORDER BY user_item_id LIMIT %d', $wpdb->prefix . self::USER_ITEMS, $type, $after, max( 1, $limit ) ) as $row ) {
			$out[ (int) $row['user_item_id'] ] = self::user_item( $row );
		}
		return $out;
	}

	private static function user_item( array $row ): array {
		return array(
			'id'         => (int) $row['user_item_id'],
			'user'       => (int) $row['user_id'],
			'item'       => (int) $row['item_id'],
			'type'       => (string) $row['item_type'],
			'status'     => strtolower( trim( (string) ( $row['status'] ?? '' ) ) ),
			'graduation' => strtolower( trim( (string) ( $row['graduation'] ?? '' ) ) ),
			'start'      => (string) ( $row['start_time'] ?? '' ),
			'end'        => (string) ( $row['end_time'] ?? '' ),
			'ref'        => (int) ( $row['ref_id'] ?? 0 ),
			'ref_type'   => (string) ( $row['ref_type'] ?? '' ),
			'parent'     => (int) ( $row['parent_id'] ?? 0 ),
		);
	}

	public static function user_item_meta( array $ids, array $keys ): array {
		global $wpdb;
		$out = array();
		$ids = RawReader::ids( $ids );
		if ( array() === $ids || array() === $keys || ! RawReader::has_table( self::USER_ITEMMETA ) ) {
			return $out;
		}
		foreach ( array_chunk( $ids, RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( 'SELECT learnpress_user_item_id AS item, meta_key, meta_value FROM %i WHERE learnpress_user_item_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') AND meta_key IN (' . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ') ORDER BY meta_id', array_merge( array( $wpdb->prefix . self::USER_ITEMMETA ), $chunk, array_values( $keys ) ) ) as $row ) {
				$out[ (int) $row['item'] ][ (string) $row['meta_key'] ] ??= RawReader::value( (string) $row['meta_value'] );
			}
		}
		return $out;
	}

	public static function results( array $user_item_ids ): array {
		$out = array();
		if ( ! RawReader::has_table( self::RESULTS ) ) {
			return $out;
		}
		foreach ( RawReader::rows_in( self::RESULTS, 'user_item_id', $user_item_ids, 'id' ) as $row ) {
			$data                                    = json_decode( (string) $row['result'], true );
			$out[ (int) $row['user_item_id'] ][] = array(
				'id'     => (int) $row['id'],
				'result' => is_array( $data ) ? $data : array(),
			);
		}
		return $out;
	}

	public static function files( array $item_posts, string $item_type ): array {
		global $wpdb;
		$out = array();
		if ( ! RawReader::has_table( self::FILES ) ) {
			return $out;
		}
		foreach ( array_chunk( RawReader::ids( $item_posts ), RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( 'SELECT file_id, file_name, method, file_path, item_id FROM %i WHERE item_type = %s AND item_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY item_id, orders, file_id', array_merge( array( $wpdb->prefix . self::FILES, $item_type ), $chunk ) ) as $row ) {
				$out[ (int) $row['item_id'] ][] = array(
					'id'     => (int) $row['file_id'],
					'name'   => (string) $row['file_name'],
					'method' => strtolower( (string) $row['method'] ),
					'path'   => (string) $row['file_path'],
				);
			}
		}
		return $out;
	}

	public static function order_lines( array $order_ids ): array {
		global $wpdb;
		$out = array();
		if ( ! RawReader::has_table( self::ORDER_ITEMS ) ) {
			return $out;
		}
		$has_item = RawReader::has_column( self::ORDER_ITEMS, 'item_id' );
		$lines    = array();
		foreach ( array_chunk( RawReader::ids( $order_ids ), RawReader::CHUNK ) as $chunk ) {
			$cols = $has_item ? 'order_item_id, order_item_name, order_id, item_id, item_type' : "order_item_id, order_item_name, order_id, 0 AS item_id, '' AS item_type";
			foreach ( Db::rows( SqlPart::of( 'SELECT ' . $cols )->add( SqlPart::of( ' FROM %i WHERE order_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY order_id, order_item_id', array_merge( array( $wpdb->prefix . self::ORDER_ITEMS ), $chunk ) ) ) ) as $row ) {
				$lines[ (int) $row['order_item_id'] ] = $row;
			}
		}
		$meta = array();
		if ( array() !== $lines && RawReader::has_table( self::ORDER_ITEMETA ) ) {
			foreach ( array_chunk( array_keys( $lines ), RawReader::CHUNK ) as $chunk ) {
				foreach ( Db::rows( 'SELECT learnpress_order_item_id AS line, meta_key, meta_value FROM %i WHERE learnpress_order_item_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY meta_id', array_merge( array( $wpdb->prefix . self::ORDER_ITEMETA ), $chunk ) ) as $row ) {
					$meta[ (int) $row['line'] ][ (string) $row['meta_key'] ] ??= (string) $row['meta_value'];
				}
			}
		}
		foreach ( $lines as $id => $row ) {
			$m      = $meta[ $id ] ?? array();
			$type   = (string) ( $row['item_type'] ?? '' );
			$from   = RawReader::int( $m['_course_id'] ?? 0 );
			$course = in_array( $type, array( '', self::COURSE ), true ) ? ( 0 !== $from ? $from : RawReader::int( $row['item_id'] ?? 0 ) ) : 0;
			$out[ (int) $row['order_id'] ][] = array(
				'id'       => $id,
				'name'     => (string) $row['order_item_name'],
				'type'     => '' === $type ? self::COURSE : $type,
				'item'     => RawReader::int( $row['item_id'] ?? 0 ),
				'course'   => $course,
				'total'    => isset( $m['_total'] ) && is_numeric( $m['_total'] ) ? (string) $m['_total'] : null,
				'subtotal' => isset( $m['_subtotal'] ) && is_numeric( $m['_subtotal'] ) ? (string) $m['_subtotal'] : null,
				'qty'      => max( 1, RawReader::int( $m['_quantity'] ?? 1 ) ),
			);
		}
		return $out;
	}

	public static function buyers( array $order_ids ): array {
		$out = array();
		foreach ( self::meta_all( $order_ids, array( '_user_id' ) ) as $order => $meta ) {
			$out[ $order ] = self::id_list( $meta['_user_id'] ?? array() );
		}
		return $out;
	}

	public static function wishlists( int $after, int $limit ): array {
		global $wpdb;
		$out = array();
		foreach ( Db::rows( 'SELECT user_id, meta_value FROM %i WHERE meta_key = %s AND user_id > %d ORDER BY user_id, umeta_id LIMIT %d', $wpdb->usermeta, '_lpr_wish_list', $after, max( 1, $limit ) ) as $row ) {
			$out[ (int) $row['user_id'] ] = array_values( array_unique( array_merge( $out[ (int) $row['user_id'] ] ?? array(), self::id_list( RawReader::value( (string) $row['meta_value'] ) ) ) ) );
		}
		return $out;
	}

	public static function earlier_rows( int $user, int $item, string $type, int $parent, int $before ): int {
		global $wpdb;
		return (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE user_id = %d AND item_id = %d AND item_type = %s AND parent_id = %d AND user_item_id < %d', $wpdb->prefix . self::USER_ITEMS, $user, $item, $type, $parent, $before );
	}

	public static function comments( array $types, array $posts, int $after, int $limit ): array {
		return RawReader::comments( $types, $posts, $after, $limit );
	}

	public static function seconds( $value ): ?int {
		$value = strtolower( trim( RawReader::str( $value ) ) );
		if ( '' === $value ) {
			return null;
		}
		if ( 1 !== preg_match( '/^(\d+(?:\.\d+)?)\s*([a-z]*)$/', $value, $m ) ) {
			return null;
		}
		$unit = rtrim( '' === $m[2] ? 'minute' : $m[2], 's' );
		$mult = array(
			'second' => 1,
			'minute' => 60,
			'hour'   => 3600,
			'day'    => 86400,
			'week'   => 604800,
		)[ $unit ] ?? null;
		if ( null === $mult ) {
			return null;
		}
		$sec = (int) round( (float) $m[1] * $mult );
		return $sec > 0 ? $sec : null;
	}

	public static function duration_label( $value ): string {
		$value = trim( RawReader::str( $value ) );
		if ( null === self::seconds( $value ) ) {
			return '';
		}
		$parts = preg_split( '/\s+/', $value );
		$n     = (int) ( $parts[0] ?? 0 );
		$unit  = rtrim( strtolower( (string) ( $parts[1] ?? 'minute' ) ), 's' );
		return mb_substr( $n . ' ' . $unit . ( 1 === $n ? '' : 's' ), 0, 100 );
	}

	public static function yes( $value ): bool {
		return RawReader::flag( $value );
	}
}
