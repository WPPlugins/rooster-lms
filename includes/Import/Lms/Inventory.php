<?php

namespace RoosterLMS\Import\Lms;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class Inventory {

	private static array $rows = array();

	public function __construct( private readonly LmsSource $source ) {}

	public function path(): string {
		return (string) apply_filters( 'rooster_lms_lms_inventory_file', ROOSTER_LMS_DIR . 'data/inventory/MI-INVENTORY-' . $this->source->id() . '.json', $this->source->id() );
	}

	public function load(): ?array {
		$path = $this->path();
		if ( isset( self::$rows[ $path ] ) ) {
			return self::$rows[ $path ];
		}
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
				'step'        => (string) ( $row['step'] ?? '' ),
			);
		}
		self::$rows[ $path ] = $rows;
		return $rows;
	}

	public static function forget(): void {
		self::$rows = array();
	}

	public static function normalise( string $key ): string {
		return (string) preg_replace( '/(?<=_)\d+(?=_|$)/', 'N', $key );
	}

	public static function find( array $rows, string $area, string $object, string $key ): ?array {
		$norm = self::normalise( $key );
		foreach ( $rows as $row ) {
			if ( $row['area'] !== $area ) {
				continue;
			}
			if ( $row['object'] !== $object && ! ( 'postmeta' === $area && '(source)' === $row['object'] ) ) {
				continue;
			}
			if ( $row['key'] === $key || $row['key'] === $norm || ( str_ends_with( $row['key'], '*' ) && str_starts_with( $key, substr( $row['key'], 0, -1 ) ) ) ) {
				return $row;
			}
		}
		return null;
	}

	public function scan(): array {
		global $wpdb;
		$scope = $this->source->inventory_scope();
		$out   = array();
		$add   = static function ( string $area, string $object, string $key, int $n ) use ( &$out ): void {
			if ( $n > 0 ) {
				$out[] = array(
					'area'   => $area,
					'object' => $object,
					'key'    => $key,
					'count'  => $n,
				);
			}
		};
		$types = array_values( $scope['post_types'] ?? array() );
		if ( array() !== $types ) {
			foreach ( Db::rows( 'SELECT post_type, COUNT(*) AS n FROM %i WHERE post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') GROUP BY post_type', array_merge( array( $wpdb->posts ), $types ) ) as $row ) {
				$add( 'posttype', (string) $row['post_type'], '', (int) $row['n'] );
			}
			foreach ( Db::rows( "SELECT p.post_type, m.meta_key, COUNT(DISTINCT m.post_id) AS n FROM %i m JOIN %i p ON p.ID = m.post_id WHERE p.post_type IN (" . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ") AND m.meta_value <> '' GROUP BY p.post_type, m.meta_key", array_merge( array( $wpdb->postmeta, $wpdb->posts ), $types ) ) as $row ) {
				$add( 'postmeta', (string) $row['post_type'], (string) $row['meta_key'], (int) $row['n'] );
			}
		}
		$keys = array();
		foreach ( $scope['usermeta_prefixes'] ?? array() as $prefix ) {
			foreach ( Db::rows( "SELECT meta_key, COUNT(DISTINCT user_id) AS n FROM %i WHERE meta_key LIKE %s AND meta_value <> '' GROUP BY meta_key", $wpdb->usermeta, $wpdb->esc_like( (string) $prefix ) . '%' ) as $row ) {
				$key          = self::normalise( (string) $row['meta_key'] );
				$keys[ $key ] = max( $keys[ $key ] ?? 0, (int) $row['n'] );
			}
		}
		foreach ( $keys as $key => $n ) {
			$add( 'usermeta', '', (string) $key, $n );
		}
		$keys = array();
		foreach ( $scope['option_prefixes'] ?? array() as $prefix ) {
			foreach ( Db::col( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( (string) $prefix ) . '%' ) as $name ) {
				$key          = self::normalise( (string) $name );
				$keys[ $key ] = ( $keys[ $key ] ?? 0 ) + 1;
			}
		}
		foreach ( $keys as $key => $n ) {
			$add( 'option', '', (string) $key, $n );
		}
		$taxonomies = array_values( $scope['taxonomies'] ?? array() );
		if ( array() !== $taxonomies ) {
			foreach ( Db::rows( "SELECT tt.taxonomy, tm.meta_key, COUNT(DISTINCT tm.term_id) AS n FROM %i tm JOIN %i tt ON tt.term_id = tm.term_id WHERE tt.taxonomy IN (" . implode( ',', array_fill( 0, count( $taxonomies ), '%s' ) ) . ") AND tm.meta_value <> '' GROUP BY tt.taxonomy, tm.meta_key", array_merge( array( $wpdb->termmeta, $wpdb->term_taxonomy ), $taxonomies ) ) as $row ) {
				$add( 'termmeta', (string) $row['taxonomy'], (string) $row['meta_key'], (int) $row['n'] );
			}
		}
		$comments = array_values( $scope['comment_types'] ?? array() );
		if ( array() !== $comments ) {
			foreach ( Db::rows( 'SELECT comment_type, COUNT(*) AS n FROM %i WHERE comment_type IN (' . implode( ',', array_fill( 0, count( $comments ), '%s' ) ) . ') GROUP BY comment_type', array_merge( array( $wpdb->comments ), $comments ) ) as $row ) {
				$add( 'comment', (string) $row['comment_type'], '', (int) $row['n'] );
			}
		}
		foreach ( $scope['table_prefixes'] ?? array() as $prefix ) {
			foreach ( Db::col( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . $prefix ) . '%' ) as $table ) {
				$short = substr( (string) $table, strlen( $wpdb->prefix ) );
				$add( 'table', '', $short, RawReader::count( $short ) );
			}
		}
		return $out;
	}

	public function rows(): array {
		$rows = $this->load();
		if ( null === $rows ) {
			return array( Checker::row( 'inventory_file', 1, 0 ) );
		}
		$run      = Services::imports()->undoable( $this->source->id() );
		$totals   = null === $run ? array() : $run->totals;
		$unknown  = array();
		$coverage = array();
		foreach ( $this->scan() as $found ) {
			$row = self::find( $rows, $found['area'], $found['object'], $found['key'] );
			$id  = $found['area'] . '/' . $found['object'] . '/' . $found['key'];
			if ( null === $row ) {
				$unknown[] = Checker::row( 'unknown:' . $id, 0, $found['count'] );
				continue;
			}
			if ( in_array( $row['disposition'], array( 'MAP', 'GAP' ), true ) ) {
				$step               = '' === $row['step'] ? array() : (array) ( $totals[ $row['step'] ] ?? array() );
				$imported           = (int) ( $step['created'] ?? 0 ) + (int) ( $step['updated'] ?? 0 ) + (int) ( $step['unchanged'] ?? 0 );
				$label              = 'inventory:' . $row['disposition'] . ':' . $row['area'] . '/' . $row['object'] . '/' . $row['key'];
				$expected           = ( $coverage[ $label ]['expected'] ?? 0 ) + $found['count'];
				$coverage[ $label ] = Checker::row( $label, $expected, $imported > 0 ? max( 0, $expected - (int) ( $step['failed'] ?? 0 ) ) : 0 );
			}
		}
		return array_merge( array( Checker::row( 'inventory_file', 1, 1 ), Checker::row( 'inventory_unknown_fields', 0, count( $unknown ) ) ), $unknown, array_values( $coverage ), self::outcomes( $totals ) );
	}

	private static function outcomes( array $totals ): array {
		$out = array();
		foreach ( $totals as $step => $counts ) {
			if ( ! is_array( $counts ) ) {
				continue;
			}
			$failed  = (int) ( $counts['failed'] ?? 0 );
			$skipped = (int) ( $counts['skipped'] ?? 0 );
			if ( $failed > 0 ) {
				$out[] = Checker::row( 'step_failed:' . $step, 0, $failed );
			}
			if ( $skipped > 0 ) {
				$out[] = array(
					'check'    => 'step_skipped:' . $step,
					'expected' => 0,
					'actual'   => $skipped,
					'ok'       => 'warn',
				);
			}
		}
		return $out;
	}
}
