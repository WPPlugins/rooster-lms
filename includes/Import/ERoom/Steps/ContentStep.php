<?php

namespace RoosterLMS\Import\ERoom\Steps;

use RoosterLMS\Data\Db;
use RoosterLMS\Import\Amelia\Steps\AmeliaStep;
use RoosterLMS\Import\ERoom\Config;
use RoosterLMS\Import\ERoom\Tags;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\StepCount;

defined( 'ABSPATH' ) || exit;

final class ContentStep extends AmeliaStep {

	public const ELEMENTOR_META = '_elementor_data';

	public function key(): string {
		return 'eroom_content';
	}

	public static function candidates( bool $elementor = true ): array {
		global $wpdb;
		$ids = array();
		foreach ( Db::rows( "SELECT ID, post_content FROM %i WHERE post_type <> 'revision' AND post_status NOT IN ('auto-draft', 'inherit') AND post_content LIKE %s ORDER BY ID", $wpdb->posts, '%[stm\_%' ) as $row ) {
			if ( Tags::has_any( (string) $row['post_content'] ) ) {
				$ids[ (int) $row['ID'] ] = true;
			}
		}
		if ( $elementor ) {
			foreach ( Db::rows( "SELECT m.post_id, m.meta_value FROM %i m JOIN %i p ON p.ID = m.post_id AND p.post_type <> 'revision' AND p.post_status NOT IN ('auto-draft', 'inherit') WHERE m.meta_key = %s AND (m.meta_value LIKE %s OR m.meta_value LIKE %s) ORDER BY m.post_id", $wpdb->postmeta, $wpdb->posts, self::ELEMENTOR_META, '%stm\_zoom\_%', '%[stm\_%' ) as $row ) {
				$value = (string) $row['meta_value'];
				if ( array() !== Tags::widgets_in( $value ) || Tags::has_any( $value ) ) {
					$ids[ (int) $row['post_id'] ] = true;
				}
			}
		}
		$ids = array_keys( $ids );
		sort( $ids );
		return $ids;
	}

	private static function read( int $post_id ): array {
		global $wpdb;
		$meta = array();
		foreach ( Db::rows( 'SELECT meta_id, meta_value FROM %i WHERE post_id = %d AND meta_key = %s ORDER BY meta_id', $wpdb->postmeta, $post_id, self::ELEMENTOR_META ) as $row ) {
			$meta[] = array(
				'id'    => (int) $row['meta_id'],
				'value' => (string) $row['meta_value'],
			);
		}
		return array(
			'content' => (string) Db::value( 'SELECT post_content FROM %i WHERE ID = %d', $wpdb->posts, $post_id ),
			'meta'    => $meta,
		);
	}

	private static function transform( array $now, bool $elementor ): array {
		$stats   = array();
		$content = Tags::transform( $now['content'], $stats );
		$meta    = array();
		foreach ( $now['meta'] as $row ) {
			$meta[ $row['id'] ] = $elementor ? Tags::elementor( $row['value'], $stats ) : $row['value'];
		}
		return array(
			'content' => $content,
			'meta'    => $meta,
			'stats'   => $stats,
		);
	}

	public function count( ImportContext $c ): StepCount {
		$elementor = (bool) Config::for_context( $c )['elementor'];
		$posts     = self::candidates( $elementor );
		$out       = array_fill_keys( array( 'posts', 'replaced', 'grids', 'widgets', 'kept', 'widgets_kept', 'wpbakery' ), 0 );
		$details   = array();
		Tags::forget();
		foreach ( $posts as $post_id ) {
			$after = self::transform( self::read( $post_id ), $elementor );
			++$out['posts'];
			foreach ( $after['stats'] as $k => $n ) {
				$out[ $k ] = ( $out[ $k ] ?? 0 ) + $n;
			}
			$details[] = array(
				'post'      => $post_id,
				'type'      => (string) get_post_type( $post_id ),
				'status'    => (string) get_post_status( $post_id ),
				'replaced'  => (int) ( $after['stats']['replaced'] ?? 0 ) + (int) ( $after['stats']['grids'] ?? 0 ),
				'widgets'   => (int) ( $after['stats']['widgets'] ?? 0 ),
				'kept'      => (int) ( $after['stats']['kept'] ?? 0 ) + (int) ( $after['stats']['widgets_kept'] ?? 0 ),
				'wpbakery'  => (int) ( $after['stats']['wpbakery'] ?? 0 ),
				'elementor' => (int) ( $after['stats']['widgets'] ?? 0 ) + (int) ( $after['stats']['widgets_kept'] ?? 0 ),
			);
		}
		return new StepCount( count( $posts ), $out, $details );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		$elementor = (bool) Config::for_context( $c )['elementor'];
		$posts     = array_values( array_filter( self::candidates( $elementor ), static fn( int $id ): bool => $id > (int) $after ) );
		$page      = array_slice( $posts, 0, max( 1, min( $limit, 20 ) ) );
		if ( array() === $page ) {
			return null;
		}
		Tags::forget();
		$sum  = array();
		$last = null;
		foreach ( $page as $post_id ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$last = $post_id;
			foreach ( $this->one( $c, $post_id, $elementor ) as $k => $n ) {
				$sum[ $k ] = ( $sum[ $k ] ?? 0 ) + $n;
			}
		}
		$this->totals( $c, $sum );
		return null === $last ? null : (string) $last;
	}

	private function one( ImportContext $c, int $post_id, bool $elementor ): array {
		global $wpdb;
		$now   = self::read( $post_id );
		$after = self::transform( $now, $elementor );
		$kept  = (int) ( $after['stats']['kept'] ?? 0 ) + (int) ( $after['stats']['widgets_kept'] ?? 0 );
		if ( $kept > 0 ) {
			$this->finding( $c, 'shortcode_not_mapped', ImportObject::POST, $post_id, array( 'count' => $kept ) );
		}
		if ( (int) ( $after['stats']['wpbakery'] ?? 0 ) > 0 ) {
			$this->finding( $c, 'wpbakery_element', ImportObject::POST, $post_id, array( 'count' => (int) $after['stats']['wpbakery'] ) );
		}
		$changed = $after['content'] !== $now['content'];
		foreach ( $now['meta'] as $row ) {
			$changed = $changed || $after['meta'][ $row['id'] ] !== $row['value'];
		}
		if ( ! $changed ) {
			return array( 'nothing' => 1 );
		}
		$key   = (string) $post_id;
		$entry = self::entry( $c, 'post', $key );
		$prev  = is_array( $entry?->prev ) ? $entry->prev : null;
		if ( null !== $prev && self::edited_since( $now, $prev ) ) {
			$prev = null;
		}
		$prev               = $prev ?? array(
			'content' => base64_encode( $now['content'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- keeps the original bytes exact inside the JSON undo record (not obfuscation).
			'meta'    => array_map(
				static fn( array $row ): array => array(
					'id'    => $row['id'],
					'value' => base64_encode( $row['value'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- keeps the original bytes exact inside the JSON undo record (not obfuscation).
				),
				$now['meta']
			),
		);
		$prev['after']      = sha1( $after['content'] );
		$prev['after_meta'] = array_map( 'sha1', $after['meta'] );
		Db::query( 'UPDATE %i SET post_content = %s WHERE ID = %d', $wpdb->posts, $after['content'], $post_id );
		foreach ( $after['meta'] as $meta_id => $value ) {
			Db::query( 'UPDATE %i SET meta_value = %s WHERE meta_id = %d', $wpdb->postmeta, $value, $meta_id );
		}
		self::clean( $post_id );
		$c->ledger->put( 'post', $key, ImportObject::POST, $post_id, (string) $prev['after'], LedgerMode::ADOPTED, $prev, $c->run->id );
		if ( null !== $entry ) {
			$c->ledger->refresh_prev( 'post', $key, $prev, $c->run->id );
		}
		return array(
			'posts'    => 1,
			'replaced' => (int) ( $after['stats']['replaced'] ?? 0 ) + (int) ( $after['stats']['grids'] ?? 0 ),
			'widgets'  => (int) ( $after['stats']['widgets'] ?? 0 ),
		);
	}

	private static function clean( int $post_id ): void {
		clean_post_cache( $post_id );
		wp_cache_delete( $post_id, 'post_meta' );
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		$force = ! empty( $c->options['undo_force'] );
		return $this->walk(
			$c,
			ImportObject::POST,
			$cursor,
			$deadline,
			function ( array $entries ) use ( $c, $force ): array {
				$done = array();
				foreach ( $entries as $entry ) {
					if ( self::restore( $entry, $force ) ) {
						$done[] = $entry->object_id;
					} else {
						$this->finding( $c, 'edited_since', ImportObject::POST, $entry->object_id );
					}
				}
				return $done;
			},
			20
		);
	}

	private static function edited_since( array $now, array $prev ): bool {
		if ( sha1( (string) $now['content'] ) !== (string) ( $prev['after'] ?? '' ) ) {
			return true;
		}
		foreach ( (array) $now['meta'] as $row ) {
			$expected = $prev['after_meta'][ $row['id'] ] ?? null;
			if ( null !== $expected && sha1( (string) $row['value'] ) !== $expected ) {
				return true;
			}
		}
		return false;
	}

	private static function restore( LedgerEntry $entry, bool $force ): bool {
		global $wpdb;
		$prev = is_array( $entry->prev ) ? $entry->prev : array();
		if ( ! isset( $prev['content'] ) ) {
			return true;
		}
		$post_id = $entry->object_id;
		$now     = self::read( $post_id );
		if ( ! $force && self::edited_since( $now, $prev ) ) {
			return false;
		}
		$present = array_column( $now['meta'], 'id' );
		Db::query( 'UPDATE %i SET post_content = %s WHERE ID = %d', $wpdb->posts, (string) base64_decode( (string) $prev['content'], true ), $post_id ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decodes the undo record's original bytes (not obfuscation).
		foreach ( (array) ( $prev['meta'] ?? array() ) as $row ) {
			$value = (string) base64_decode( (string) $row['value'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decodes the undo record's original bytes (not obfuscation).
			if ( in_array( (int) $row['id'], $present, true ) ) {
				Db::query( 'UPDATE %i SET meta_value = %s WHERE meta_id = %d', $wpdb->postmeta, $value, (int) $row['id'] );
			} else {
				Db::query( 'INSERT INTO %i (meta_id, post_id, meta_key, meta_value) VALUES (%d, %d, %s, %s)', $wpdb->postmeta, (int) $row['id'], $post_id, self::ELEMENTOR_META, $value );
			}
		}
		self::clean( $post_id );
		return true;
	}
}
