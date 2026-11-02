<?php

namespace RoosterLMS\Import\LearnDash;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Import\Lms\Group;
use RoosterLMS\Import\Lms\LmsSource;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\TranslationGroups;

defined( 'ABSPATH' ) || exit;

final class LdSite {

	public const SOURCE = 'learndash';

	public const COURSE      = 'sfwd-courses';
	public const LESSON      = 'sfwd-lessons';
	public const TOPIC       = 'sfwd-topic';
	public const QUIZ        = 'sfwd-quiz';
	public const QUESTION    = 'sfwd-question';
	public const CERTIFICATE = 'sfwd-certificates';
	public const ASSIGNMENT  = 'sfwd-assignment';
	public const ESSAY       = 'sfwd-essays';
	public const TRANSACTION = 'sfwd-transactions';
	public const GROUP       = 'groups';

	public const ACTIVITY      = 'learndash_user_activity';
	public const ACTIVITY_META = 'learndash_user_activity_meta';

	public const PRO_QUIZ = array(
		'master'        => array( 'learndash_pro_quiz_master', 'wp_pro_quiz_master', 'pro_quiz_master' ),
		'question'      => array( 'learndash_pro_quiz_question', 'wp_pro_quiz_question', 'pro_quiz_question' ),
		'statistic_ref' => array( 'learndash_pro_quiz_statistic_ref', 'wp_pro_quiz_statistic_ref', 'pro_quiz_statistic_ref' ),
		'statistic'     => array( 'learndash_pro_quiz_statistic', 'wp_pro_quiz_statistic', 'pro_quiz_statistic' ),
		'category'      => array( 'learndash_pro_quiz_category', 'wp_pro_quiz_category', 'pro_quiz_category' ),
	);

	private static ?self $instance = null;

	private array $memo = array();

	private string $run = '';

	public static function of( \RoosterLMS\Import\ImportContext $c ): self {
		$run = $c->run->id . ':' . ( $c->dry_run ? 'p' : 'r' );
		if ( null === self::$instance || self::$instance->run !== $run ) {
			self::$instance      = new self();
			self::$instance->run = $run;
		}
		return self::$instance;
	}

	public static function get(): self {
		self::$instance ??= new self();
		return self::$instance;
	}

	public static function reset(): void {
		self::$instance = null;
	}

	public function pro( string $logical ): string {
		$key = 'pro:' . $logical;
		if ( ! array_key_exists( $key, $this->memo ) ) {
			$this->memo[ $key ] = RawReader::first_table( self::PRO_QUIZ[ $logical ] ?? array() );
		}
		return (string) $this->memo[ $key ];
	}

	public function has( string $table ): bool {
		$key = 'has:' . $table;
		if ( ! array_key_exists( $key, $this->memo ) ) {
			$this->memo[ $key ] = '' !== $table && RawReader::has_table( $table );
		}
		return (bool) $this->memo[ $key ];
	}

	public static function full( string $table ): string {
		global $wpdb;
		return $wpdb->prefix . $table;
	}

	public static function settings( array $post_ids, string $type ): array {
		$out = array();
		foreach ( RawReader::post_meta( $post_ids, array( '_' . $type ) ) as $post_id => $meta ) {
			$raw = $meta[ '_' . $type ] ?? null;
			if ( ! is_array( $raw ) ) {
				continue;
			}
			$clean = array();
			foreach ( $raw as $key => $value ) {
				$key    = (string) $key;
				$prefix = $type . '_';
				$clean[ str_starts_with( $key, $prefix ) ? substr( $key, strlen( $prefix ) ) : $key ] = $value;
			}
			$out[ (int) $post_id ] = $clean;
		}
		return $out;
	}

	public function course_groups( array $options ): array {
		return $this->groups( 'courses', array( self::COURSE ), PostTypes::COURSE, $options );
	}

	public function lesson_groups( array $options ): array {
		return $this->groups( 'lessons', array( self::LESSON, self::TOPIC ), PostTypes::LESSON, $options );
	}

	public function quiz_groups( array $options ): array {
		return $this->groups( 'quizzes', array( self::QUIZ ), PostTypes::QUIZ, $options );
	}

	private function groups( string $memo, array $types, string $adopted, array $options ): array {
		$key = 'groups:' . $memo . ':' . md5( (string) wp_json_encode( LmsSource::options( $options ) ) );
		if ( ! isset( $this->memo[ $key ] ) ) {
			$this->memo[ $key ] = TranslationGroups::posts( $types, $adopted, self::SOURCE, LmsSource::options( $options ) );
		}
		return $this->memo[ $key ];
	}

	public static function by_member( array $groups ): array {
		$out = array();
		foreach ( $groups as $group ) {
			foreach ( $group->ids() as $id ) {
				$out[ $id ] = $group;
			}
		}
		return $out;
	}

	public function forget_groups(): void {
		foreach ( array_keys( $this->memo ) as $key ) {
			if ( str_starts_with( (string) $key, 'groups:' ) || str_starts_with( (string) $key, 'tree:' ) ) {
				unset( $this->memo[ $key ] );
			}
		}
	}

	public static function objects_of( ObjectType $type, array $post_ids ): array {
		$out = array();
		foreach ( array_chunk( RawReader::ids( $post_ids ), RawReader::CHUNK ) as $chunk ) {
			$rows = Db::rows( 'SELECT post_id, object_id FROM %i WHERE object_type = %d AND post_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( Db::table( 'object_posts' ), $type->value ), $chunk ) );
			foreach ( $rows as $row ) {
				$out[ (int) $row['post_id'] ] = (int) $row['object_id'];
			}
		}
		return $out;
	}

	public static function posts( array $post_ids ): array {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( RawReader::ids( $post_ids ), RawReader::CHUNK ) as $chunk ) {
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

	public function tree( int $course_post ): array {
		$key = 'tree:' . $course_post;
		if ( isset( $this->memo[ $key ] ) ) {
			return $this->memo[ $key ];
		}
		$raw = RawReader::post_meta( array( $course_post ), array( 'ld_course_steps' ) )[ $course_post ]['ld_course_steps'] ?? null;
		$h   = null;
		if ( is_array( $raw ) ) {
			if ( isset( $raw['steps']['h'] ) && is_array( $raw['steps']['h'] ) ) {
				$h = $raw['steps']['h'];
			} elseif ( isset( $raw['h'] ) && is_array( $raw['h'] ) ) {
				$h = $raw['h'];
			} elseif ( isset( $raw[ self::LESSON ] ) || isset( $raw[ self::QUIZ ] ) ) {
				$h = $raw;
			}
		}
		$tree = null === $h ? $this->legacy_tree( $course_post ) : self::normalise_tree( $h );
		if ( null !== $h ) {
			$tree['legacy'] = false;
		}
		$this->memo[ $key ] = $tree;
		return $tree;
	}

	public static function normalise_tree( array $h ): array {
		$out = array(
			'lessons' => array(),
			'quizzes' => self::keys( $h[ self::QUIZ ] ?? array() ),
			'legacy'  => false,
		);
		foreach ( (array) ( $h[ self::LESSON ] ?? array() ) as $lesson => $children ) {
			$children = is_array( $children ) ? $children : array();
			$topics   = array();
			foreach ( (array) ( $children[ self::TOPIC ] ?? array() ) as $topic => $sub ) {
				$sub = is_array( $sub ) ? $sub : array();
				if ( (int) $topic > 0 ) {
					$topics[] = array(
						'id'      => (int) $topic,
						'quizzes' => self::keys( $sub[ self::QUIZ ] ?? array() ),
					);
				}
			}
			if ( (int) $lesson > 0 ) {
				$out['lessons'][] = array(
					'id'      => (int) $lesson,
					'topics'  => $topics,
					'quizzes' => self::keys( $children[ self::QUIZ ] ?? array() ),
				);
			}
		}
		return $out;
	}

	private static function keys( $level ): array {
		return array_values( array_filter( array_map( 'intval', array_keys( is_array( $level ) ? $level : array() ) ), static fn( int $id ): bool => $id > 0 ) );
	}

	private function legacy_tree( int $course_post ): array {
		global $wpdb;
		$rows  = Db::rows(

				"SELECT p.ID, p.post_type, COALESCE(CAST(l.meta_value AS UNSIGNED), 0) AS parent FROM %i p
				JOIN %i c ON c.post_id = p.ID AND c.meta_key = 'course_id' AND c.meta_value = %s
				LEFT JOIN %i l ON l.post_id = p.ID AND l.meta_key = 'lesson_id'
				WHERE p.post_status NOT IN ('trash', 'auto-draft') AND (p.post_type IN (%s, %s, %s)
					OR EXISTS (SELECT 1 FROM %i m WHERE m.source_lms = %s AND m.source_type = 'post' AND m.source_key = CAST(p.ID AS CHAR)))
				ORDER BY p.menu_order, p.ID",
				$wpdb->posts,
				$wpdb->postmeta,
				(string) $course_post,
				$wpdb->postmeta,
				self::LESSON,
				self::TOPIC,
				self::QUIZ,
				Db::table( 'import_map' ),
				self::SOURCE

		);
		$by    = array();
		$kinds = array(
			PostTypes::QUIZ => self::QUIZ,
		);
		foreach ( $rows as $row ) {
			$type = (string) $row['post_type'];
			$type                                  = $kinds[ $type ] ?? ( PostTypes::LESSON === $type ? ( (int) $row['parent'] > 0 ? self::TOPIC : self::LESSON ) : $type );
			$by[ $type ][ (int) $row['parent'] ][] = (int) $row['ID'];
		}
		$out = array(
			'lessons' => array(),
			'quizzes' => $by[ self::QUIZ ][0] ?? array(),
			'legacy'  => array() !== $rows,
		);
		foreach ( $by[ self::LESSON ][0] ?? array() as $lesson ) {
			$topics = array();
			foreach ( $by[ self::TOPIC ][ $lesson ] ?? array() as $topic ) {
				$topics[] = array(
					'id'      => $topic,
					'quizzes' => $by[ self::QUIZ ][ $topic ] ?? array(),
				);
			}
			$out['lessons'][] = array(
				'id'      => $lesson,
				'topics'  => $topics,
				'quizzes' => $by[ self::QUIZ ][ $lesson ] ?? array(),
			);
		}
		return $out;
	}

	public static function tree_posts( array $tree ): array {
		$out = array();
		foreach ( $tree['lessons'] as $lesson ) {
			$out[] = $lesson['id'];
			foreach ( $lesson['topics'] as $topic ) {
				$out[] = $topic['id'];
				foreach ( $topic['quizzes'] as $quiz ) {
					$out[] = $quiz;
				}
			}
			foreach ( $lesson['quizzes'] as $quiz ) {
				$out[] = $quiz;
			}
		}
		return array_merge( $out, $tree['quizzes'] );
	}

	public static function headings( int $course_post ): array {
		$raw  = RawReader::str( RawReader::post_meta( array( $course_post ), array( 'course_sections' ) )[ $course_post ]['course_sections'] ?? '' );
		$json = '' !== $raw ? json_decode( $raw, true ) : null;
		$list = array_values( array_filter( is_array( $json ) ? $json : array(), 'is_array' ) );
		usort( $list, static fn( array $a, array $b ): int => (int) ( $a['order'] ?? 0 ) <=> (int) ( $b['order'] ?? 0 ) );
		$out = array();
		foreach ( $list as $index => $heading ) {
			$at           = max( 0, (int) ( $heading['order'] ?? 0 ) - $index );
			$out[ $at ][] = trim( wp_strip_all_tags( (string) ( $heading['post_title'] ?? '' ) ) );
		}
		ksort( $out );
		return $out;
	}

	public static function price_type( array $s ): string {
		$type = strtolower( RawReader::str( $s['course_price_type'] ?? '' ) );
		return in_array( $type, array( 'open', 'free', 'paynow', 'subscribe', 'closed' ), true ) ? $type : 'open';
	}

	public static function amount_minor( $value ): ?int {
		$raw = preg_replace( '/[^0-9.,]/', '', RawReader::str( $value ) );
		if ( null === $raw || '' === $raw ) {
			return null;
		}
		$dot   = strrpos( $raw, '.' );
		$comma = strrpos( $raw, ',' );
		if ( false !== $dot && false !== $comma ) {
			$decimal = $dot > $comma ? '.' : ',';
		} elseif ( false !== $comma ) {
			$decimal = ( 1 === substr_count( $raw, ',' ) && 3 !== strlen( $raw ) - $comma - 1 ) ? ',' : '';
		} elseif ( false !== $dot ) {
			$decimal = 1 === substr_count( $raw, '.' ) ? '.' : '';
		} else {
			$decimal = '';
		}
		$thousands = ',' === $decimal ? '.' : ',';
		$raw       = str_replace( $thousands, '', $raw );
		if ( '' === $decimal ) {
			$raw = str_replace( array( '.', ',' ), '', $raw );
		} elseif ( ',' === $decimal ) {
			$raw = str_replace( ',', '.', $raw );
		}
		return is_numeric( $raw ) ? (int) round( (float) $raw * 100 ) : null;
	}

	public static function date( $value ): ?string {
		if ( is_array( $value ) ) {
			if ( empty( $value['aa'] ) || empty( $value['mm'] ) || empty( $value['jj'] ) ) {
				return null;
			}
			$value = sprintf( '%04d-%02d-%02d %02d:%02d:00', (int) $value['aa'], (int) $value['mm'], (int) $value['jj'], (int) ( $value['hh'] ?? 0 ), (int) ( $value['mn'] ?? 0 ) );
		}
		$value = RawReader::str( $value );
		if ( '' === $value || '0' === $value ) {
			return null;
		}
		if ( ctype_digit( $value ) ) {
			return \RoosterLMS\Import\Lms\TimeRules::from_unix( $value );
		}
		return \RoosterLMS\Import\Lms\TimeRules::from_local( $value );
	}

	public static function on( $value ): bool {
		return RawReader::flag( $value );
	}

	public static function quiz_pro_ids( array $quiz_posts ): array {
		$out = array();
		foreach ( RawReader::post_meta( $quiz_posts, array( 'quiz_pro_id' ) ) as $post => $meta ) {
			$id = RawReader::int( $meta['quiz_pro_id'] ?? 0 );
			if ( $id > 0 ) {
				$out[ (int) $post ] = $id;
			}
		}
		return $out;
	}

	public function quiz_posts_by_pro( array $options ): array {
		if ( ! isset( $this->memo['pro_to_quiz'] ) ) {
			$posts = array();
			foreach ( $this->quiz_groups( $options ) as $group ) {
				$posts = array_merge( $posts, $group->ids() );
			}
			$this->memo['pro_to_quiz'] = array_flip( self::quiz_pro_ids( $posts ) );
		}
		return $this->memo['pro_to_quiz'];
	}

	public function groups_all( array $options ): array {
		if ( ! isset( $this->memo['ldgroups'] ) ) {
			$out   = array();
			$after = 0;
			do {
				$page = RawReader::posts( array( self::GROUP ), LmsSource::options( $options ), $after, 1000, array( 'ID', 'post_parent', 'post_status', 'post_title', 'post_author', 'post_date_gmt' ) );
				foreach ( $page as $id => $row ) {
					$out[ $id ] = array(
						'id'       => (int) $id,
						'parent'   => (int) $row['post_parent'],
						'status'   => (string) $row['post_status'],
						'title'    => (string) $row['post_title'],
						'author'   => (int) $row['post_author'],
						'date_gmt' => (string) $row['post_date_gmt'],
					);
					$after      = (int) $id;
				}
				$more = count( $page ) >= 1000;
			} while ( $more );
			$this->memo['ldgroups'] = $out;
		}
		return $this->memo['ldgroups'];
	}

	public static function root_of( int $gid, array $groups ): int {
		$seen = array();
		while ( isset( $groups[ $gid ] ) && (int) $groups[ $gid ]['parent'] > 0 && isset( $groups[ (int) $groups[ $gid ]['parent'] ] ) && ! isset( $seen[ $gid ] ) ) {
			$seen[ $gid ] = true;
			$gid          = (int) $groups[ $gid ]['parent'];
		}
		return $gid;
	}

	public static function descendants( array $groups ): array {
		$children = array();
		foreach ( $groups as $gid => $g ) {
			if ( (int) $g['parent'] > 0 ) {
				$children[ (int) $g['parent'] ][] = (int) $gid;
			}
		}
		$out = array();
		foreach ( array_keys( $groups ) as $gid ) {
			$list  = array( (int) $gid );
			$queue = array( (int) $gid );
			$seen  = array( (int) $gid => true );
			while ( array() !== $queue ) {
				$next = array_shift( $queue );
				foreach ( $children[ $next ] ?? array() as $child ) {
					if ( ! isset( $seen[ $child ] ) ) {
						$seen[ $child ] = true;
						$list[]         = $child;
						$queue[]        = $child;
					}
				}
			}
			$out[ (int) $gid ] = $list;
		}
		return $out;
	}

	public function group_courses(): array {
		if ( ! isset( $this->memo['group_courses'] ) ) {
			global $wpdb;
			$out  = array();
			$rows = Db::rows( 'SELECT post_id, meta_key FROM %i WHERE meta_key LIKE %s ORDER BY meta_id', $wpdb->postmeta, $wpdb->esc_like( 'learndash_group_enrolled_' ) . '%' );
			foreach ( $rows as $row ) {
				$gid = (int) substr( (string) $row['meta_key'], strlen( 'learndash_group_enrolled_' ) );
				if ( $gid > 0 ) {
					$out[ $gid ][] = (int) $row['post_id'];
				}
			}
			foreach ( $out as $gid => $list ) {
				$out[ $gid ] = RawReader::ids( $list );
			}
			$this->memo['group_courses'] = $out;
		}
		return $this->memo['group_courses'];
	}

	public static function group_users( array $user_ids, string $kind ): array {
		global $wpdb;
		$prefix = 'leaders' === $kind ? 'learndash_group_leaders_' : 'learndash_group_users_';
		$out    = array();
		$sql    = SqlPart::of( 'SELECT user_id, meta_key FROM %i WHERE meta_key LIKE %s', $wpdb->usermeta, $wpdb->esc_like( $prefix ) . '%' );
		$ids    = RawReader::ids( $user_ids );
		$chunks = array() === $user_ids ? array( array() ) : array_chunk( $ids, RawReader::CHUNK );
		foreach ( $chunks as $chunk ) {
			if ( array() !== $user_ids && array() === $chunk ) {
				continue;
			}
			$where = array() === $chunk ? SqlPart::of( '' ) : SqlPart::and_in( 'user_id', $chunk );
			foreach ( Db::rows( $sql->add( $where )->add( ' ORDER BY umeta_id' ) ) as $row ) {
				$gid = (int) substr( (string) $row['meta_key'], strlen( $prefix ) );
				if ( $gid > 0 ) {
					$out[ (int) $row['user_id'] ][] = $gid;
				}
			}
		}
		return $out;
	}

	public function group_members( string $kind ): array {
		$key = 'gm:' . $kind;
		if ( ! isset( $this->memo[ $key ] ) ) {
			$out = array();
			foreach ( self::group_users( array(), $kind ) as $user => $gids ) {
				foreach ( $gids as $gid ) {
					$out[ $gid ][] = (int) $user;
				}
			}
			foreach ( $out as $gid => $users ) {
				$out[ $gid ] = RawReader::ids( $users );
			}
			$this->memo[ $key ] = $out;
		}
		return $this->memo[ $key ];
	}

	public function access_lists(): array {
		if ( ! isset( $this->memo['access_lists'] ) ) {
			global $wpdb;
			$out  = array();
			$rows = Db::rows( "SELECT post_id, meta_key, meta_value FROM %i WHERE (meta_key = %s AND meta_value LIKE %s) OR meta_key = 'course_access_list'", $wpdb->postmeta, '_' . self::COURSE, '%' . $wpdb->esc_like( 'course_access_list' ) . '%' );
			foreach ( $rows as $row ) {
				$value = RawReader::value( (string) $row['meta_value'] );
				if ( '_' . self::COURSE === (string) $row['meta_key'] ) {
					$value = is_array( $value ) ? ( $value[ self::COURSE . '_course_access_list' ] ?? '' ) : '';
				}
				$ids = RawReader::ids( is_array( $value ) ? $value : explode( ',', (string) ( is_scalar( $value ) ? $value : '' ) ) );
				if ( array() !== $ids ) {
					$out[ (int) $row['post_id'] ] = RawReader::ids( array_merge( $out[ (int) $row['post_id'] ] ?? array(), $ids ) );
				}
			}
			$this->memo['access_lists'] = $out;
		}
		return $this->memo['access_lists'];
	}

	public function course_settings( array $course_posts ): array {
		$missing = array_values( array_diff( RawReader::ids( $course_posts ), array_keys( $this->memo['course_settings'] ?? array() ) ) );
		if ( array() !== $missing ) {
			$read = self::settings( $missing, self::COURSE );
			foreach ( $missing as $id ) {
				$this->memo['course_settings'][ $id ] = $read[ $id ] ?? array();
			}
		}
		$out = array();
		foreach ( RawReader::ids( $course_posts ) as $id ) {
			$out[ $id ] = $this->memo['course_settings'][ $id ] ?? array();
		}
		return $out;
	}

	public function open_courses( array $options ): array {
		if ( ! isset( $this->memo['open'] ) ) {
			$posts = array();
			foreach ( $this->course_groups( $options ) as $group ) {
				$posts = array_merge( $posts, $group->ids() );
			}
			$out = array();
			foreach ( $this->course_settings( $posts ) as $post => $s ) {
				if ( 'open' === self::price_type( $s ) ) {
					$out[] = (int) $post;
				}
			}
			$this->memo['open'] = $out;
		}
		return $this->memo['open'];
	}

	public function course_map( array $options ): array {
		if ( ! isset( $this->memo['course_map'] ) ) {
			$posts = array();
			foreach ( $this->course_groups( $options ) as $group ) {
				$posts = array_merge( $posts, $group->ids() );
			}
			$this->memo['course_map'] = self::objects_of( ObjectType::COURSE, $posts );
		}
		return $this->memo['course_map'];
	}

	public function forget_courses(): void {
		unset( $this->memo['course_map'], $this->memo['open'] );
	}
}
