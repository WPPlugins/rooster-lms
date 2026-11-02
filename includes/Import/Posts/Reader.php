<?php

namespace RoosterLMS\Import\Posts;

use RoosterLMS\Data\Db;
use RoosterLMS\I18n\Fold;
use RoosterLMS\Persons\PersonService;
use RoosterLMS\Persons\TextPosts;

defined( 'ABSPATH' ) || exit;

final class Reader {

	private const CATEGORY_ATTRIBUTES = 'cat|cat_id|cat_number|category|category_id|categories|term|term_id|terms';

	private const HONORIFICS = array( 'dr', 'prof', 'mr', 'mrs', 'ms', 'δρ', 'καθ', 'κ', 'κα' );

	private const ROLE_WORDS = array( 'προεδρ', 'αντιπροεδρ', 'γραμματ', 'συντονιστ', 'μελος', 'chair', 'president', 'secretary', 'coordinator', 'member' );

	public static function post_ids( array $terms, string $after = '', int $limit = 0 ): array {
		$terms = self::ints( $terms );
		if ( array() === $terms ) {
			return array();
		}
		global $wpdb;
		$where = '';
		$args  = array();
		if ( '' !== $after ) {
			list( $order, $id ) = self::cursor( $after );
			$where              = ' AND (p.menu_order > %d OR (p.menu_order = %d AND p.ID > %d))';
			$args               = array( $order, $order, $id );
		}
		$sql = "SELECT DISTINCT p.ID, p.menu_order FROM %i p JOIN %i tr ON tr.object_id = p.ID JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
			WHERE tt.taxonomy = 'category' AND tt.term_id IN (" . implode( ',', array_fill( 0, count( $terms ), '%d' ) ) . ") AND p.post_type = 'post'
			AND p.post_status IN (" . implode( ',', array_fill( 0, count( Options::STATUSES ), '%s' ) ) . ')' . $where . ' ORDER BY p.menu_order, p.ID';
		$all = array_merge( array( $wpdb->posts, $wpdb->term_relationships, $wpdb->term_taxonomy ), $terms, Options::STATUSES, $args );
		if ( $limit > 0 ) {
			$sql  .= ' LIMIT %d';
			$all[] = $limit;
		}
		return array_map( static fn( $row ): int => (int) $row['ID'], Db::rows( $sql, $all ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the query is built above from constant SQL and placeholder lists only; every value is a replacement.
	}

	public static function cursor_of( int $menu_order, int $id ): string {
		return $menu_order . ':' . $id;
	}

	public static function cursor( string $cursor ): array {
		$parts = explode( ':', $cursor, 2 );
		return array( (int) $parts[0], (int) ( $parts[1] ?? 0 ) );
	}

	public static function posts( array $ids, string $headline_key, string $email_key ): array {
		$ids = self::ints( $ids );
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;
		$out = array();
		foreach ( Db::rows( 'SELECT ID, post_title, post_name, post_excerpt, post_content, post_status, menu_order FROM %i WHERE ID IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $wpdb->posts ), $ids ) ) as $row ) {
			$out[ (int) $row['ID'] ] = array(
				'id'         => (int) $row['ID'],
				'title'      => (string) $row['post_title'],
				'name'       => (string) $row['post_name'],
				'excerpt'    => (string) $row['post_excerpt'],
				'content'    => (string) $row['post_content'],
				'status'     => (string) $row['post_status'],
				'menu_order' => (int) $row['menu_order'],
				'thumbnail'  => 0,
				'headline'   => '',
				'email'      => '',
				'terms'      => array(),
			);
		}
		$keys = array_values( array_filter( array_unique( array( '_thumbnail_id', $headline_key, $email_key ) ), static fn( string $k ): bool => '' !== $k ) );
		$meta = Db::rows(

				'SELECT post_id, meta_key, meta_value FROM %i WHERE post_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND meta_key IN (' . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ') ORDER BY meta_id',
				array_merge( array( $wpdb->postmeta ), $ids, $keys )

		);
		foreach ( $meta as $row ) {
			$id = (int) $row['post_id'];
			if ( ! isset( $out[ $id ] ) ) {
				continue;
			}
			$value = (string) $row['meta_value'];
			if ( '_thumbnail_id' === $row['meta_key'] && 0 === $out[ $id ]['thumbnail'] ) {
				$out[ $id ]['thumbnail'] = (int) $value;
			}
			if ( $headline_key === $row['meta_key'] && '' === $out[ $id ]['headline'] ) {
				$out[ $id ]['headline'] = $value;
			}
			if ( $email_key === $row['meta_key'] && '' === $out[ $id ]['email'] ) {
				$out[ $id ]['email'] = $value;
			}
		}
		foreach ( Db::rows( "SELECT tr.object_id, tt.term_id FROM %i tr JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tt.taxonomy = 'category' AND tr.object_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY tt.term_id', array_merge( array( $wpdb->term_relationships, $wpdb->term_taxonomy ), $ids ) ) as $row ) {
			$id = (int) $row['object_id'];
			if ( isset( $out[ $id ] ) ) {
				$out[ $id ]['terms'][] = (int) $row['term_id'];
			}
		}
		return $out;
	}

	public static function attachments( array $ids ): array {
		$ids = self::ints( $ids );
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;
		$out = array();
		foreach ( Db::col( "SELECT ID FROM %i WHERE post_type = 'attachment' AND ID IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $wpdb->posts ), $ids ) ) as $id ) {
			$out[ (int) $id ] = true;
		}
		return $out;
	}

	public static function person_data( array $post, array $choices, array $attachments ): array {
		list( $given, $family ) = PersonService::split_name( wp_strip_all_tags( html_entity_decode( (string) $post['title'], ENT_QUOTES, 'UTF-8' ) ) );
		$headline               = mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( html_entity_decode( (string) $post['headline'], ENT_QUOTES, 'UTF-8' ) ) ) ), 0, PersonService::HEADLINE_MAX );
		$summary                = TextPosts::clean_summary( wp_strip_all_tags( (string) $post['excerpt'] ) );
		if ( ! empty( $choices['drop_excerpt'] ) && '' !== $summary && TextPosts::repeats( $summary, $headline ) ) {
			$summary = '';
		}
		$content = (string) $post['content'];
		if ( '' !== trim( $content ) && ! str_contains( $content, '<!-- wp:' ) && ! preg_match( '/<p[\s>]/i', $content ) ) {
			$content = wpautop( $content );
		}
		$email = sanitize_email( (string) $post['email'] );
		$photo = (int) $post['thumbnail'];
		$state = 'draft' === ( $choices['state'] ?? 'source' ) || 'publish' !== $post['status'] ? 'draft' : 'published';
		return array(
			'given_name'  => mb_substr( $given, 0, PersonService::NAME_MAX ),
			'family_name' => mb_substr( $family, 0, PersonService::NAME_MAX ),
			'headline'    => $headline,
			'slug'        => self::slug( (string) $post['name'] ),
			'photo_id'    => $photo > 0 && isset( $attachments[ $photo ] ) ? $photo : 0,
			'email'       => '' !== $email && is_email( $email ) ? $email : '',
			'state'       => $state,
			'summary'     => $summary,
			'cv'          => TextPosts::clean_cv( $content ),
		);
	}

	public static function slug( string $slug, int $max = PersonService::SLUG_MAX ): string {
		$slug = rawurldecode( $slug );
		$slug = (string) preg_replace( '/__trashed(-\d+)?$/', '', $slug );
		return \RoosterLMS\I18n\Slug::clean( $slug, $max, '-' );
	}

	public static function name_needs_check( string $title ): bool {
		$words = preg_split( '/\s+/u', trim( wp_strip_all_tags( $title ) ), -1, PREG_SPLIT_NO_EMPTY );
		$words = is_array( $words ) ? $words : array();
		if ( 2 !== count( $words ) ) {
			return true;
		}
		return in_array( trim( Fold::fold( (string) $words[0] ), '. ' ), array_map( static fn( string $h ): string => Fold::fold( $h ), self::HONORIFICS ), true );
	}

	public static function summary_difference( string $summary, string $headline ): string {
		if ( '' === trim( $summary ) || '' === trim( $headline ) || TextPosts::repeats( $summary, $headline ) ) {
			return '';
		}
		$fold = static fn( string $text ): string => Fold::fold( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' ) );
		$s    = $fold( $summary );
		$h    = $fold( $headline );
		if ( self::role_stems( $s ) !== self::role_stems( $h ) ) {
			return 'role';
		}
		$s = str_replace( ' ', '', $s );
		$h = str_replace( ' ', '', $h );
		return str_contains( $s, $h ) || str_contains( $h, $s ) ? 'contains' : 'different';
	}

	private static function role_stems( string $folded ): array {
		$stems = array_map( static fn( string $stem ): string => Fold::fold( $stem ), self::ROLE_WORDS );
		usort( $stems, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		$out = array();
		foreach ( explode( ' ', $folded ) as $word ) {
			foreach ( $stems as $stem ) {
				if ( '' !== $stem && str_starts_with( $word, $stem ) ) {
					$out[ $stem ] = true;
					break;
				}
			}
		}
		$out = array_keys( $out );
		sort( $out );
		return $out;
	}

	public static function has_role_word( string $text ): bool {
		if ( '' === trim( $text ) ) {
			return false;
		}
		$folded = Fold::fold( wp_strip_all_tags( $text ) );
		foreach ( self::ROLE_WORDS as $stem ) {
			if ( str_contains( $folded, Fold::fold( $stem ) ) ) {
				return true;
			}
		}
		return false;
	}

	public static function account_matches( array $posts ): array {
		$names  = array();
		$emails = array();
		foreach ( $posts as $post ) {
			$title = trim( wp_strip_all_tags( html_entity_decode( (string) $post['title'], ENT_QUOTES, 'UTF-8' ) ) );
			if ( '' !== $title ) {
				$names[ $title ] = true;
			}
			if ( '' !== (string) $post['email'] ) {
				$emails[ strtolower( (string) $post['email'] ) ] = true;
			}
		}
		global $wpdb;
		$by_name  = array();
		$by_email = array();
		if ( array() !== $names ) {
			$list = array_keys( $names );
			foreach ( Db::rows( 'SELECT ID, display_name FROM %i WHERE display_name IN (' . implode( ',', array_fill( 0, count( $list ), '%s' ) ) . ') ORDER BY ID', array_merge( array( $wpdb->users ), $list ) ) as $row ) {
				$by_name[ (string) $row['display_name'] ][] = (int) $row['ID'];
			}
		}
		if ( array() !== $emails ) {
			$list = array_keys( $emails );
			foreach ( Db::rows( 'SELECT ID, user_email FROM %i WHERE user_email IN (' . implode( ',', array_fill( 0, count( $list ), '%s' ) ) . ') ORDER BY ID', array_merge( array( $wpdb->users ), $list ) ) as $row ) {
				$by_email[ strtolower( (string) $row['user_email'] ) ][] = (int) $row['ID'];
			}
		}
		$out = array();
		foreach ( $posts as $id => $post ) {
			$title = trim( wp_strip_all_tags( html_entity_decode( (string) $post['title'], ENT_QUOTES, 'UTF-8' ) ) );
			$found = $by_email[ strtolower( (string) $post['email'] ) ] ?? array();
			if ( 1 !== count( $found ) ) {
				$found = array_values( array_unique( array_merge( $found, $by_name[ $title ] ?? array() ) ) );
			}
			if ( array() !== $found ) {
				$out[ (int) $id ] = array_slice( $found, 0, 3 );
			}
		}
		return $out;
	}

	public static function listings( array $terms ): array {
		$terms = self::ints( $terms );
		if ( array() === $terms ) {
			return array();
		}
		global $wpdb;
		$found    = array();
		$statuses = array( 'publish', 'private', 'draft', 'pending', 'future' );
		$sources  = array();
		$likes    = array( '%' . $wpdb->esc_like( '[' ) . '%', '%' . $wpdb->esc_like( 'cat' ) . '%', '%' . $wpdb->esc_like( 'term' ) . '%' );
		foreach ( Db::rows( "SELECT ID, post_type, post_status, post_content FROM %i WHERE post_type NOT IN ('revision', 'attachment', 'nav_menu_item') AND post_status IN (" . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ') AND post_content LIKE %s AND (post_content LIKE %s OR post_content LIKE %s) ORDER BY ID', array_merge( array( $wpdb->posts ), $statuses, $likes ) ) as $row ) {
			$sources[] = array( (int) $row['ID'], (string) $row['post_type'], (string) $row['post_status'], (string) $row['post_content'] );
		}
		foreach ( Db::rows( "SELECT p.ID, p.post_type, p.post_status, m.meta_value FROM %i m JOIN %i p ON p.ID = m.post_id WHERE m.meta_key = '_elementor_data' AND p.post_type NOT IN ('revision', 'attachment') AND p.post_status IN (" . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ') AND m.meta_value LIKE %s AND (m.meta_value LIKE %s OR m.meta_value LIKE %s) ORDER BY p.ID', array_merge( array( $wpdb->postmeta, $wpdb->posts ), $statuses, $likes ) ) as $row ) {
			$sources[] = array( (int) $row['ID'], (string) $row['post_type'], (string) $row['post_status'], stripslashes( (string) $row['meta_value'] ), (string) $row['meta_value'] );
		}
		$wanted = array_fill_keys( $terms, true );
		foreach ( $sources as $source ) {
			list( $post, $type, $status, $text ) = $source;
			if ( isset( $source[4] ) && str_contains( $text, '"widgetType":"posts"' ) ) {
				foreach ( Listings::posts_widget_terms( $source[4] ) as $term ) {
					if ( isset( $wanted[ $term ] ) ) {
						$found[ $post . ':' . $term ] = array(
							'post'   => $post,
							'term'   => $term,
							'tag'    => 'elementor_posts',
							'type'   => $type,
							'status' => $status,
						);
					}
				}
			}
			if ( ! preg_match_all( '/\[([A-Za-z0-9_-]+)(\s[^\]]*)\]/', $text, $codes, PREG_SET_ORDER ) ) {
				continue;
			}
			foreach ( $codes as $code ) {
				$tag = strtolower( $code[1] );
				if ( str_starts_with( $tag, 'rooster_lms' ) ) {
					continue;
				}
				foreach ( self::listing_terms( $code[2] ) as $term ) {
					if ( isset( $wanted[ $term ] ) ) {
						$found[ $post . ':' . $term ] = array(
							'post'   => $post,
							'term'   => $term,
							'tag'    => substr( sanitize_key( $tag ), 0, 40 ),
							'type'   => $type,
							'status' => $status,
						);
					}
				}
			}
		}
		uasort( $found, static fn( array $a, array $b ): int => array( $a['post'], $a['term'] ) <=> array( $b['post'], $b['term'] ) );
		return array_values( $found );
	}

	public static function listing_terms( string $attrs ): array {
		if ( ! preg_match_all( '/\b(?:' . self::CATEGORY_ATTRIBUTES . ')\s*=\s*["\']?([0-9][0-9,\s]*)/i', $attrs, $found ) ) {
			return array();
		}
		$out = array();
		foreach ( $found[1] as $list ) {
			foreach ( preg_split( '/[\s,]+/', (string) $list, -1, PREG_SPLIT_NO_EMPTY ) as $term ) {
				if ( (int) $term > 0 && ! in_array( (int) $term, $out, true ) ) {
					$out[] = (int) $term;
				}
			}
		}
		return $out;
	}

	private static function ints( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $i ): bool => $i > 0 ) ) );
		sort( $ids );
		return $ids;
	}
}
