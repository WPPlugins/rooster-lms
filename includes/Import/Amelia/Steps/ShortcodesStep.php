<?php

namespace RoosterLMS\Import\Amelia\Steps;

use RoosterLMS\Data\Db;
use RoosterLMS\Import\Amelia\Config;
use RoosterLMS\Import\Amelia\EventMap;
use RoosterLMS\Import\Amelia\Tagdiv;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\StepCount;

defined( 'ABSPATH' ) || exit;

final class ShortcodesStep extends AmeliaStep {

	public const TDC_META = 'tdc_content';

	public const SHORTCODE = 'rooster_lms_live_sessions';

	public function key(): string {
		return 'amelia_shortcodes';
	}

	public static function candidates(): array {
		global $wpdb;
		$like = array( '%ameliaevents%', '%tdc_woo_shortcodes%', '%content_general=%' );
		$ids  = array();
		foreach ( Db::rows( "SELECT ID, post_content FROM %i WHERE post_type <> 'revision' AND post_status NOT IN ('auto-draft', 'inherit') AND (post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s) ORDER BY ID", $wpdb->posts, $like[0], $like[1], $like[2] ) as $row ) {
			if ( Tagdiv::has_amelia( (string) $row['post_content'] ) ) {
				$ids[ (int) $row['ID'] ] = true;
			}
		}
		foreach ( Db::rows( "SELECT m.post_id, m.meta_value FROM %i m JOIN %i p ON p.ID = m.post_id AND p.post_type <> 'revision' WHERE m.meta_key = %s AND (m.meta_value LIKE %s OR m.meta_value LIKE %s OR m.meta_value LIKE %s) ORDER BY m.post_id", $wpdb->postmeta, $wpdb->posts, self::TDC_META, $like[0], $like[1], $like[2] ) as $row ) {
			if ( Tagdiv::has_amelia( (string) $row['meta_value'] ) ) {
				$ids[ (int) $row['post_id'] ] = true;
			}
		}
		$ids = array_keys( $ids );
		sort( $ids );
		return $ids;
	}

	private static function replacement( array $events, int $event ): ?string {
		$post = (int) ( $events[ $event ]['course_post'] ?? 0 );
		return $post > 0 ? '[' . self::SHORTCODE . ' mode="series" course="' . $post . '"]' : null;
	}

	private static function read( int $post_id ): array {
		global $wpdb;
		$meta = array();
		foreach ( Db::rows( 'SELECT meta_id, meta_value FROM %i WHERE post_id = %d AND meta_key = %s ORDER BY meta_id', $wpdb->postmeta, $post_id, self::TDC_META ) as $row ) {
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

	private static function transform( array $now, array $events, bool $dedupe ): array {
		$map     = static fn( int $event ): ?string => self::replacement( $events, $event );
		$stats   = array();
		$content = Tagdiv::replace( $now['content'], $map, $dedupe, $stats );
		$meta    = array();
		foreach ( $now['meta'] as $row ) {
			$ignore             = array();
			$meta[ $row['id'] ] = Tagdiv::replace( $row['value'], $map, $dedupe, $ignore );
			if ( $now['content'] !== $row['value'] ) {
				foreach ( $ignore as $k => $n ) {
					$stats[ 'meta_' . $k ] = ( $stats[ 'meta_' . $k ] ?? 0 ) + $n;
				}
			}
		}
		return array(
			'content' => $content,
			'meta'    => $meta,
			'stats'   => $stats,
		);
	}

	private static function events_of( array $posts ): array {
		$events = array();
		foreach ( $posts as $post_id ) {
			$now = self::read( $post_id );
			foreach ( array_merge( array( $now['content'] ), array_column( $now['meta'], 'value' ) ) as $text ) {
				foreach ( Tagdiv::find( $text ) as $found ) {
					if ( $found['event'] > 0 ) {
						$events[] = $found['event'];
					}
				}
			}
		}
		return EventMap::of( $events );
	}

	public function count( ImportContext $c ): StepCount {
		$posts   = self::candidates();
		$events  = self::events_of( $posts );
		$dedupe  = (bool) Config::saved()['dedupe_blocks'];
		$out     = array(
			'posts'        => count( $posts ),
			'blocks'       => 0,
			'encoded'      => 0,
			'plain'        => 0,
			'tdc_copies'   => 0,
			'replaced'     => 0,
			'removed'      => 0,
			'kept'         => 0,
			'events'       => 0,
			'not_imported' => 0,
		);
		$seen    = array();
		$details = array();
		foreach ( $posts as $post_id ) {
			$now                = self::read( $post_id );
			$out['tdc_copies'] += count( $now['meta'] );
			$found              = Tagdiv::find( $now['content'] );
			foreach ( $found as $f ) {
				++$out['blocks'];
				++$out[ $f['encoded'] ? 'encoded' : 'plain' ];
				$seen[ $f['event'] ] = true;
				if ( $f['event'] <= 0 || null === self::replacement( $events, $f['event'] ) ) {
					++$out['not_imported'];
				}
			}
			$after = self::transform( $now, $events, $dedupe );
			foreach ( array( 'replaced', 'removed', 'kept' ) as $k ) {
				$out[ $k ] += (int) ( $after['stats'][ $k ] ?? 0 );
			}
			$details[] = array(
				'post'     => $post_id,
				'type'     => (string) get_post_type( $post_id ),
				'blocks'   => count( $found ),
				'tdc'      => count( $now['meta'] ),
				'replaced' => (int) ( $after['stats']['replaced'] ?? 0 ),
				'removed'  => (int) ( $after['stats']['removed'] ?? 0 ),
				'kept'     => (int) ( $after['stats']['kept'] ?? 0 ),
			);
		}
		unset( $seen[0] );
		$out['events'] = count( $seen );
		return new StepCount( count( $posts ), $out, $details );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		$posts = array_values( array_filter( self::candidates(), static fn( int $id ): bool => $id > (int) $after ) );
		$page  = array_slice( $posts, 0, max( 1, min( $limit, 20 ) ) );
		if ( array() === $page ) {
			return null;
		}
		$events = self::events_of( $page );
		$dedupe = (bool) ( is_array( $c->options['amelia'] ?? null ) ? Config::normalize( $c->options['amelia'] ) : Config::saved() )['dedupe_blocks'];
		$sum    = array();
		$last   = null;
		foreach ( $page as $post_id ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$last    = $post_id;
			$outcome = $this->one( $c, $post_id, $events, $dedupe );
			foreach ( $outcome as $k => $n ) {
				$sum[ $k ] = ( $sum[ $k ] ?? 0 ) + $n;
			}
		}
		$this->totals( $c, $sum );
		return null === $last ? null : (string) $last;
	}

	private function one( ImportContext $c, int $post_id, array $events, bool $dedupe ): array {
		global $wpdb;
		$now   = self::read( $post_id );
		$after = self::transform( $now, $events, $dedupe );
		$kept  = (int) ( $after['stats']['kept'] ?? 0 );
		if ( $kept > 0 ) {
			$this->finding( $c, 'shortcode_not_mapped', ImportObject::POST, $post_id, array( 'blocks' => $kept ) );
		}
		$changed = $after['content'] !== $now['content'];
		foreach ( $now['meta'] as $row ) {
			$changed = $changed || $after['meta'][ $row['id'] ] !== $row['value'];
		}
		if ( ! $changed ) {
			return array( 'nothing' => 1 );
		}
		$key                = (string) $post_id;
		$entry              = self::entry( $c, 'post', $key );
		$prev               = is_array( $entry?->prev ) ? $entry->prev : array(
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
			'replaced' => (int) ( $after['stats']['replaced'] ?? 0 ),
			'removed'  => (int) ( $after['stats']['removed'] ?? 0 ),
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

	private static function restore( LedgerEntry $entry, bool $force ): bool {
		global $wpdb;
		$prev = is_array( $entry->prev ) ? $entry->prev : array();
		if ( ! isset( $prev['content'] ) ) {
			return true;
		}
		$post_id = $entry->object_id;
		$now     = self::read( $post_id );
		if ( ! $force ) {
			if ( sha1( $now['content'] ) !== (string) ( $prev['after'] ?? '' ) ) {
				return false;
			}
			foreach ( $now['meta'] as $row ) {
				$expected = $prev['after_meta'][ $row['id'] ] ?? null;
				if ( null !== $expected && sha1( $row['value'] ) !== $expected ) {
					return false;
				}
			}
		}
		$present = array_column( $now['meta'], 'id' );
		Db::query( 'UPDATE %i SET post_content = %s WHERE ID = %d', $wpdb->posts, (string) base64_decode( (string) $prev['content'], true ), $post_id ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decodes the undo record's original bytes (not obfuscation).
		foreach ( (array) ( $prev['meta'] ?? array() ) as $row ) {
			$value = (string) base64_decode( (string) $row['value'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decodes the undo record's original bytes (not obfuscation).
			if ( in_array( (int) $row['id'], $present, true ) ) {
				Db::query( 'UPDATE %i SET meta_value = %s WHERE meta_id = %d', $wpdb->postmeta, $value, (int) $row['id'] );
			} else {
				Db::query( 'INSERT INTO %i (meta_id, post_id, meta_key, meta_value) VALUES (%d, %d, %s, %s)', $wpdb->postmeta, (int) $row['id'], $post_id, self::TDC_META, $value );
			}
		}
		self::clean( $post_id );
		return true;
	}
}
