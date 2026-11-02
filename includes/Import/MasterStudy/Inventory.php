<?php

namespace RoosterLMS\Import\MasterStudy;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Jobs\Run;

defined( 'ABSPATH' ) || exit;

final class Inventory {

	public const FILE = 'data/inventory/MS-ALIGN-INVENTORY.json';

	private const OPTION_PREFIXES = array( 'stm_', 'masterstudy', 'ms_lms', 'ms-lms' );

	private const USERMETA_PREFIXES = array( 'stm_', 'masterstudy' );

	private const STEPS = array(
		'MG-1'         => 'assignments',
		'MG-2'         => 'points',
		'MG-3'         => 'wishlist',
		'MG-4'         => 'grade_scales',
		'MG-5'         => 'instructor_profiles',
		'MG-6'         => '',
		'MG-7'         => 'email_templates',
		'MG-9'         => 'courses',
		'MG-10'        => 'courses',
		'MG-11'        => 'settings',
		'MG-12'        => 'courses',
		'MG-13'        => 'settings',
		'MG-16'        => '',
		'MG-18'        => 'messages',
		'MQ-4'         => 'quizzes',
		'§4.1'         => 'faq',
		'§4.2'         => 'course_content',
		'§4.3'         => 'course_content',
		'§4.4'         => 'lesson_media',
		'§4.5'         => 'live_sessions',
		'§4.6'         => 'course_content',
		'§4.7'         => 'discussions',
		'§4.8'         => 'reviews',
		'§4.10'        => 'lessons',
		'§4.11'        => 'quizzes',
		'post_excerpt' => 'lesson_media',
		'MI-UD1'       => 'udemy',
	);

	private const STEP_PHRASES = array(
		'site quiz defaults' => 'quizzes',
		'media sources'      => 'lesson_media',
		'Q&A on/off'         => 'discussions',
		'reviews on/off'     => 'reviews',
		'course_waitlist'    => 'waitlist',
	);

	private static ?array $rows = null;

	public static function path(): string {
		return (string) apply_filters( 'rooster_lms_ms_inventory_file', ROOSTER_LMS_DIR . self::FILE );
	}

	public static function load(): ?array {
		if ( null !== self::$rows ) {
			return self::$rows;
		}
		$path = self::path();
		$data = is_readable( $path ) ? wp_json_file_decode( $path, array( 'associative' => true ) ) : null;
		if ( ! is_array( $data ) ) {
			return null;
		}
		$rows = array();
		foreach ( $data as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['area'], $row['disposition'] ) ) {
				continue;
			}
			$rows[] = array(
				'area'        => (string) $row['area'],
				'object'      => (string) ( $row['object'] ?? '' ),
				'key'         => (string) ( $row['key'] ?? '' ),
				'disposition' => (string) $row['disposition'],
				'target'      => (string) ( $row['target_or_reason'] ?? '' ),
			);
		}
		self::$rows = $rows;
		return $rows;
	}

	public static function forget(): void {
		self::$rows = null;
	}

	public static function normalise( string $key ): string {
		return (string) preg_replace( '/(?<=_)\d+(?=_|$)/', 'N', $key );
	}

	public static function known( array $rows, string $area, string $object, string $key ): bool {
		return null !== self::find( $rows, $area, $object, $key );
	}

	public static function find( array $rows, string $area, string $object, string $key ): ?array {
		static $index = array();
		$id = count( $rows ) . ':' . ( $rows[0]['key'] ?? '' ) . ':' . ( $rows[ count( $rows ) - 1 ]['key'] ?? '' );
		if ( ! isset( $index[ $id ] ) ) {
			$index[ $id ] = array();
			foreach ( $rows as $row ) {
				$index[ $id ][ implode( '|', array( $row['area'], $row['object'], $row['key'] ) ) ] ??= $row;
			}
		}
		$map  = $index[ $id ];
		$norm = self::normalise( $key );
		foreach ( array( $object, '(source)' ) as $obj ) {
			foreach ( array( $key, $norm ) as $k ) {
				$at = implode( '|', array( $area, $obj, $k ) );
				if ( isset( $map[ $at ] ) ) {
					return $map[ $at ];
				}
			}
			if ( 'postmeta' !== $area ) {
				break;
			}
		}
		if ( 'option' === $area ) {
			foreach ( $rows as $row ) {
				if ( 'option' === $row['area'] && str_ends_with( $row['key'], '*' ) && str_starts_with( $key, substr( $row['key'], 0, -1 ) ) ) {
					return $row;
				}
			}
		}
		return null;
	}

	public static function scan( Site $site ): array {
		global $wpdb;
		$out   = array();
		$types = array_map( 'strval', Db::col( "SELECT DISTINCT post_type FROM %i WHERE post_type LIKE %s OR post_type LIKE %s ORDER BY post_type /* outside-tx */", $wpdb->posts, $wpdb->esc_like( 'stm-' ) . '%', $wpdb->esc_like( 'ms-' ) . '%' ) );
		if ( array() !== $types ) {
			foreach ( Db::rows( 'SELECT post_type, COUNT(*) AS n FROM %i WHERE post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') GROUP BY post_type /* outside-tx */', array_merge( array( $wpdb->posts ), $types ) ) as $row ) {
				$out[] = array(
					'area'   => 'posttype',
					'object' => (string) $row['post_type'],
					'key'    => '',
					'count'  => (int) $row['n'],
				);
			}
			foreach ( Db::rows( "SELECT p.post_type, m.meta_key, COUNT(DISTINCT m.post_id) AS n FROM %i m JOIN %i p ON p.ID = m.post_id WHERE p.post_type IN (" . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ") AND m.meta_value <> '' GROUP BY p.post_type, m.meta_key /* outside-tx */", array_merge( array( $wpdb->postmeta, $wpdb->posts ), $types ) ) as $row ) {
				$out[] = array(
					'area'   => 'postmeta',
					'object' => (string) $row['post_type'],
					'key'    => (string) $row['meta_key'],
					'count'  => (int) $row['n'],
				);
			}
		}
		$like = static fn( array $prefixes, string $column ): SqlPart => SqlPart::of( '(' )->add( SqlPart::join( ' OR ', array_map( static fn( string $p ): SqlPart => SqlPart::of( '%i LIKE %s', $column, $wpdb->esc_like( $p ) . '%' ), $prefixes ) ) )->add( ')' );
		$user = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT meta_key, COUNT(DISTINCT user_id) AS n FROM %i WHERE ', $wpdb->usermeta )->add( $like( self::USERMETA_PREFIXES, 'meta_key' ) )->add( " AND meta_value <> '' GROUP BY meta_key /* outside-tx */" ) ) as $row ) {
			$key          = self::normalise( (string) $row['meta_key'] );
			$user[ $key ] = max( $user[ $key ] ?? 0, (int) $row['n'] );
		}
		foreach ( $user as $key => $n ) {
			$out[] = array(
				'area'   => 'usermeta',
				'object' => '',
				'key'    => (string) $key,
				'count'  => $n,
			);
		}
		$options = array();
		foreach ( Db::col( SqlPart::of( 'SELECT option_name FROM %i WHERE ', $wpdb->options )->add( $like( self::OPTION_PREFIXES, 'option_name' ) )->add( ' /* outside-tx */' ) ) as $name ) {
			$key             = self::normalise( (string) $name );
			$options[ $key ] = ( $options[ $key ] ?? 0 ) + 1;
		}
		foreach ( $options as $key => $n ) {
			$out[] = array(
				'area'   => 'option',
				'object' => '',
				'key'    => (string) $key,
				'count'  => $n,
			);
		}
		foreach ( Db::rows( "SELECT tt.taxonomy, tm.meta_key, COUNT(DISTINCT tm.term_id) AS n FROM %i tm JOIN %i tt ON tt.term_id = tm.term_id WHERE tt.taxonomy IN (%s, %s) AND tm.meta_value <> '' GROUP BY tt.taxonomy, tm.meta_key /* outside-tx */", $wpdb->termmeta, $wpdb->term_taxonomy, 'stm_lms_course_taxonomy', 'stm_lms_question_taxonomy' ) as $row ) {
			$out[] = array(
				'area'   => 'termmeta',
				'object' => (string) $row['taxonomy'],
				'key'    => (string) $row['meta_key'],
				'count'  => (int) $row['n'],
			);
		}
		foreach ( array( 'stm_lms_', 'masterstudy_' ) as $prefix ) {
			foreach ( Db::col( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . $prefix ) . '%' ) as $table ) {
				$n = (int) Db::value( 'SELECT COUNT(*) FROM %i /* outside-tx */', (string) $table );
				if ( $n > 0 ) {
					$out[] = array(
						'area'   => 'table',
						'object' => '',
						'key'    => 'wp_' . substr( (string) $table, strlen( $wpdb->prefix ) ),
						'count'  => $n,
					);
				}
			}
		}
		$ms = get_option( Schema::OPT_MS_SETTINGS, array() );
		foreach ( is_array( $ms ) ? $ms : array() as $key => $value ) {
			if ( null !== $value && '' !== $value && array() !== $value ) {
				$out[] = array(
					'area'   => 'setting',
					'object' => Schema::OPT_MS_SETTINGS,
					'key'    => (string) $key,
					'count'  => 1,
				);
			}
		}
		unset( $site );
		return $out;
	}

	public static function step_of( string $target ): string {
		if ( 1 !== preg_match( '/^(MG-\d+|MQ-\d+|§[\d.]*\d|post_excerpt|MI-UD1)/u', $target, $m ) ) {
			return '';
		}
		if ( in_array( $m[1], array( 'MG-11', '§4.6' ), true ) ) {
			foreach ( self::STEP_PHRASES as $phrase => $step ) {
				if ( str_contains( $target, $phrase ) ) {
					return $step;
				}
			}
		}
		return self::STEPS[ $m[1] ] ?? '';
	}

	public static function rows( Site $site, ?Run $run = null ): array {
		$rows = self::load();
		if ( null === $rows ) {
			return array( self::row( 'inventory_file', 1, 0 ) );
		}
		$run     ??= Services::imports()->undoable( Schema::SOURCE );
		$totals    = null === $run ? array() : $run->totals;
		$unknown   = array();
		$coverage  = array();
		foreach ( self::scan( $site ) as $found ) {
			$row = self::find( $rows, $found['area'], $found['object'], $found['key'] );
			$id  = $found['area'] . '/' . $found['object'] . '/' . $found['key'];
			if ( null === $row ) {
				$unknown[] = self::row( 'unknown:' . $id, 0, $found['count'] );
				continue;
			}
			if ( in_array( $row['disposition'], array( 'MAP', 'GAP' ), true ) ) {
				$step  = self::step_of( $row['target'] );
				$done  = '' !== $step && array() !== array_filter( (array) ( $totals[ $step ] ?? array() ) );
				$label = 'inventory:' . $row['disposition'] . ':' . $row['area'] . '/' . $row['object'] . '/' . $row['key'];
				$coverage[ $label ] = self::row( $label, ( $coverage[ $label ]['expected'] ?? 0 ) + $found['count'], $done ? ( $coverage[ $label ]['expected'] ?? 0 ) + $found['count'] : 0 );
			}
		}
		return array_merge( array( self::row( 'inventory_file', 1, 1 ), self::row( 'inventory_unknown_fields', 0, count( $unknown ) ) ), $unknown, array_values( $coverage ) );
	}

	private static function row( string $check, int $expected, int $actual ): array {
		return array(
			'check'    => $check,
			'expected' => $expected,
			'actual'   => $actual,
			'ok'       => $expected === $actual ? 'yes' : 'no',
		);
	}
}
