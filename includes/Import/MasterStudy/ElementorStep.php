<?php

namespace RoosterLMS\Import\MasterStudy;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\Ledger;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\Steps\BaseStep;
use RoosterLMS\Import\StepCount;

defined( 'ABSPATH' ) || exit;

final class ElementorStep extends BaseStep {

	public const SOURCE_TYPE = 'elementor_data';

	public const DATA_KEY = '_elementor_data';

	public const CACHE_KEYS = array( '_elementor_css', '_elementor_element_cache' );

	public const POST_TYPES = array( 'page', 'post', 'elementor_library', 'elementor-hf' );

	public const REPORT_POSTS = 100;

	private const CHUNK = 50;

	private array $faq_groups = array();

	public function key(): string {
		return 'elementor';
	}

	public static function candidates( int $after, int $limit, string $source = '' ): array {
		global $wpdb;
		$like  = array();
		$args  = array( $wpdb->postmeta, $wpdb->posts, self::DATA_KEY );
		$types = implode( ',', array_fill( 0, count( self::POST_TYPES ), '%s' ) );
		foreach ( array( 'ms_lms_', 'stm_', 'masterstudy_' ) as $prefix ) {
			$like[] = 'pm.meta_value LIKE %s';
			$args[] = '%' . $wpdb->esc_like( '"widgetType":"' . $prefix ) . '%';
		}
		if ( '' !== $source ) {
			$like[] = 'EXISTS ( SELECT 1 FROM %i im WHERE im.object_type = %d AND im.object_id = pm.post_id AND im.source_lms = %s AND im.source_type = %s )';
			$args   = array_merge( $args, array( Db::table( 'import_map' ), ImportObject::ELEMENTOR->value, $source, self::SOURCE_TYPE ) );
		}
		$args = array_merge( $args, self::POST_TYPES, array( 'auto-draft', 'trash', $after, max( 1, $limit ) ) );
		$sql  = 'SELECT pm.post_id, pm.meta_id, pm.meta_value, p.post_type FROM %i pm JOIN %i p ON p.ID = pm.post_id
				WHERE pm.meta_key = %s AND ( ' . implode( ' OR ', $like ) . ' ) AND p.post_type IN (' . $types . ') AND p.post_status NOT IN (%s, %s) AND pm.post_id > %d
				ORDER BY pm.post_id, pm.meta_id LIMIT %d';
		$rows = Db::rows( $sql, $args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the query is built above from constant SQL and placeholder lists only; every value is a replacement.
		$out  = array();
		$seen = array();
		foreach ( $rows as $row ) {
			$post_id = (int) $row['post_id'];
			if ( isset( $seen[ $post_id ] ) ) {
				continue;
			}
			$seen[ $post_id ] = true;
			$out[]            = array(
				'post_id'   => $post_id,
				'post_type' => (string) $row['post_type'],
				'meta_id'   => (int) $row['meta_id'],
				'data'      => (string) $row['meta_value'],
			);
		}
		return $out;
	}

	public static function faq_groups( string $source, array $rows, array $entries = array() ): array {
		$posts = array();
		foreach ( $rows as $row ) {
			if ( isset( $entries[ (string) $row['post_id'] ] ) || str_contains( (string) $row['data'], '"widgetType":"masterstudy_lms_faq"' ) ) {
				$posts[ (int) $row['post_id'] ] = true;
			}
		}
		if ( '' === $source || array() === $posts ) {
			return array();
		}
		global $wpdb;
		$out = array();
		foreach ( Db::rows( 'SELECT source_key, object_id FROM %i WHERE source_lms = %s AND source_type = %s AND source_key LIKE %s', Db::table( 'import_map' ), $source, 'faq_group', $wpdb->esc_like( 'el:' ) . '%' ) as $row ) {
			$parts = explode( ':', (string) $row['source_key'], 3 );
			$post  = (int) ( $parts[1] ?? 0 );
			if ( isset( $posts[ $post ], $parts[2] ) ) {
				$out[ $post ][ $parts[2] ] = (int) $row['object_id'];
			}
		}
		return $out;
	}

	public static function converter_options(): array {
		$ms   = get_option( Schema::OPT_MS_SETTINGS, array() );
		$page = is_array( $ms ) ? Reader::int( $ms['courses_page'] ?? 0 ) : 0;
		return array( 'results_page' => $page > 0 && 'page' === get_post_type( $page ) ? $page : 0 );
	}

	public static function report( string $source = '' ): array {
		$out       = array(
			'posts'      => 0,
			'widgets'    => 0,
			'upgrades'   => 0,
			'post_types' => array(),
			'types'      => array(),
			'dropped'    => array(),
			'unknown'    => array(),
			'notes'      => array(),
		);
		$converter = new ElementorConverter( null, self::converter_options() );
		$after     = 0;
		do {
			$rows    = self::candidates( $after, self::CHUNK, $source );
			$count   = count( $rows );
			$entries = '' === $source ? array() : ( new Ledger( $source ) )->get_many( self::SOURCE_TYPE, array_map( static fn( array $r ): string => (string) $r['post_id'], $rows ) );
			$groups  = self::faq_groups( $source, $rows, $entries );
			foreach ( $rows as $row ) {
				$after  = $row['post_id'];
				$result = $converter->with_faq_groups( $groups[ $row['post_id'] ] ?? array() )->convert( $row['data'] );
				if ( ! $result['changed'] ) {
					$prev = isset( $entries[ (string) $row['post_id'] ] ) ? $entries[ (string) $row['post_id'] ]->prev : null;
					if ( is_array( $prev ) && is_string( $prev['data'] ?? null ) && $converter->convert( $prev['data'] )['json'] !== $row['data'] ) {
						++$out['upgrades'];
					}
					continue;
				}
				++$out['posts'];
				$out['post_types'][ $row['post_type'] ] = ( $out['post_types'][ $row['post_type'] ] ?? 0 ) + 1;
				$report                                 = $result['report'];
				foreach ( array( 'widgets', 'unknown' ) as $bucket ) {
					foreach ( $report[ $bucket ] as $type => $n ) {
						$entry           = $out['types'][ $type ] ?? array(
							'count'  => 0,
							'target' => 'unknown' === $bucket ? ElementorMap::HTML : (string) ( $report['targets'][ $type ] ?? '' ),
							'posts'  => array(),
						);
						$entry['count'] += (int) $n;
						if ( count( $entry['posts'] ) < self::REPORT_POSTS && ! in_array( $row['post_id'], $entry['posts'], true ) ) {
							$entry['posts'][] = $row['post_id'];
						}
						$out['types'][ $type ] = $entry;
						$out['widgets']       += (int) $n;
					}
				}
				foreach ( array( 'dropped', 'unknown' ) as $bucket ) {
					foreach ( $report[ $bucket ] as $type => $n ) {
						$out[ $bucket ][ $type ] = ( $out[ $bucket ][ $type ] ?? 0 ) + (int) $n;
					}
				}
				foreach ( $report['notes'] as $type => $notes ) {
					$out['notes'][ $type ] = array_values( array_unique( array_merge( $out['notes'][ $type ] ?? array(), $notes ) ) );
				}
			}
		} while ( self::CHUNK === $count );
		uasort( $out['types'], static fn( array $a, array $b ): int => $b['count'] <=> $a['count'] );
		ksort( $out['post_types'] );
		ksort( $out['dropped'] );
		ksort( $out['unknown'] );
		ksort( $out['notes'] );
		return $out;
	}

	public function count( ImportContext $c ): StepCount {
		$report = self::report( $c->ledger->source() );
		return new StepCount(
			$report['posts'] + $report['upgrades'],
			array(
				'widgets'  => $report['widgets'],
				'dropped'  => array_sum( $report['dropped'] ),
				'unknown'  => array_sum( $report['unknown'] ),
				'upgrades' => $report['upgrades'],
			),
			$report['posts'] + $report['upgrades'] > 0 ? $report : array()
		);
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		$rows = self::candidates( (int) $after, $limit, $c->ledger->source() );
		if ( array() === $rows ) {
			return null;
		}
		$ids     = array_map( static fn( array $r ): int => $r['post_id'], $rows );
		$entries = $this->entries( self::SOURCE_TYPE, array_map( 'strval', $ids ) );
		_prime_post_caches( $ids, false, false );
		$state = array(
			'last'    => 0,
			'done'    => 0,
			'changed' => array(),
			'totals'  => array(
				'converted' => 0,
				'refreshed' => 0,
				'upgraded'  => 0,
				'merged'    => 0,
				'unchanged' => 0,
			),
		);
		$this->faq_groups = self::faq_groups( $c->ledger->source(), $rows, $entries );
		$state            = (array) Transaction::run(
			function () use ( $c, $rows, $entries, $deadline, $state ): array {
				$converter = new ElementorConverter( null, self::converter_options() );
				$inserts   = array();
				foreach ( $rows as $row ) {
					if ( $state['done'] > 0 && ! self::in_time( $deadline ) ) {
						break;
					}
					$state['last'] = $row['post_id'];
					++$state['done'];
					$outcome = $this->convert_post( $c, $converter, $row['post_id'], $entries[ (string) $row['post_id'] ] ?? null, $inserts );
					++$state['totals'][ $outcome ];
					if ( 'unchanged' !== $outcome ) {
						$state['changed'][] = $row['post_id'];
					}
				}
				if ( array() !== $state['changed'] ) {
					global $wpdb;
					Db::query(

							'DELETE FROM %i WHERE meta_key IN (%s, %s) AND post_id IN (' . implode( ',', array_fill( 0, count( $state['changed'] ), '%d' ) ) . ')',
							array_merge( array( $wpdb->postmeta, self::CACHE_KEYS[0], self::CACHE_KEYS[1] ), $state['changed'] )

					);
				}
				$c->ledger->insert_many( $inserts, $c->run->id );
				return $state;
			}
		);
		foreach ( $state['changed'] as $post_id ) {
			clean_post_cache( (int) $post_id );
		}
		$this->totals( $c, $state['totals'] );
		if ( $state['done'] < count( $rows ) ) {
			return (string) $state['last'];
		}
		return count( $rows ) < $limit ? null : (string) $state['last'];
	}

	private function convert_post( ImportContext $c, ElementorConverter $converter, int $post_id, ?LedgerEntry $entry, array &$inserts ): string {
		$row = self::locked( $post_id );
		if ( null === $row ) {
			return 'unchanged';
		}
		$converter->with_faq_groups( $this->faq_groups[ $post_id ] ?? array() );
		$current = $row['data'];
		$sum     = sha1( $current );
		$prev    = null === $entry ? null : $entry->prev;
		global $wpdb;
		if ( is_array( $prev ) && is_string( $prev['data'] ?? null ) && ! ElementorConverter::mentions_masterstudy( $current ) ) {
			$fresh = $converter->convert( $prev['data'] );
			if ( ! $fresh['changed'] || $fresh['json'] === $current ) {
				return 'unchanged';
			}
			if ( ( $prev['after'] ?? '' ) === $sum ) {
				Db::query( 'UPDATE %i SET meta_value = %s WHERE meta_id = %d', $wpdb->postmeta, $fresh['json'], $row['meta_id'] );
				$c->ledger->refresh_prev(
					self::SOURCE_TYPE,
					(string) $post_id,
					array(
						'data'  => $prev['data'],
						'after' => sha1( $fresh['json'] ),
					),
					$c->run->id
				);
				return 'upgraded';
			}
			$merged = ElementorConverter::merge( $current, $fresh['produced'] );
			if ( $merged === $current ) {
				return 'unchanged';
			}
			Db::query( 'UPDATE %i SET meta_value = %s WHERE meta_id = %d', $wpdb->postmeta, $merged, $row['meta_id'] );
			return 'merged';
		}
		if ( is_array( $prev ) && ( $prev['after'] ?? '' ) === $sum ) {
			return 'unchanged';
		}
		$result = $converter->convert( $current );
		if ( ! $result['changed'] ) {
			return 'unchanged';
		}
		Db::query( 'UPDATE %i SET meta_value = %s WHERE meta_id = %d', $wpdb->postmeta, $result['json'], $row['meta_id'] );
		$after = sha1( $result['json'] );
		if ( null === $entry || ! is_array( $prev ) || ! is_string( $prev['data'] ?? null ) ) {
			$inserts[] = array(
				'source_type' => self::SOURCE_TYPE,
				'source_key'  => (string) $post_id,
				'object_type' => ImportObject::ELEMENTOR->value,
				'object_id'   => $post_id,
				'checksum'    => $sum,
				'mode'        => LedgerMode::ADOPTED->value,
				'prev'        => (string) wp_json_encode(
					array(
						'data'  => $current,
						'after' => $after,
					)
				),
			);
			return 'converted';
		}
		$c->ledger->refresh_prev(
			self::SOURCE_TYPE,
			(string) $post_id,
			array(
				'data'  => $prev['data'],
				'after' => $after,
			),
			$c->run->id
		);
		return 'refreshed';
	}

	private static function locked( int $post_id ): ?array {
		global $wpdb;
		$row = Db::row( 'SELECT meta_id, meta_value FROM %i WHERE post_id = %d AND meta_key = %s ORDER BY meta_id LIMIT 1 FOR UPDATE', $wpdb->postmeta, $post_id, self::DATA_KEY );
		return null === $row ? null : array(
			'meta_id' => (int) $row['meta_id'],
			'data'    => (string) $row['meta_value'],
		);
	}

	private static function write( int $post_id, int $meta_id, string $json ): void {
		global $wpdb;
		Db::query( 'UPDATE %i SET meta_value = %s WHERE meta_id = %d', $wpdb->postmeta, $json, $meta_id );
		Db::query( 'DELETE FROM %i WHERE post_id = %d AND meta_key IN (%s, %s)', $wpdb->postmeta, $post_id, self::CACHE_KEYS[0], self::CACHE_KEYS[1] );
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		$force = ! empty( $c->options['undo_force'] );
		return $this->walk(
			$c,
			ImportObject::ELEMENTOR,
			$cursor,
			$deadline,
			function ( array $entries ) use ( $c, $force ): array {
				$done = array();
				foreach ( $entries as $entry ) {
					if ( self::SOURCE_TYPE !== $entry->source_type || ! is_string( $entry->prev['data'] ?? null ) ) {
						$done[] = $entry->object_id;
						continue;
					}
					if ( $this->restore( $entry, $force ) ) {
						$done[] = $entry->object_id;
					} else {
						$c->findings->add( $c->run->id, 'elementor_edited', ImportObject::ELEMENTOR, $entry->object_id, array( 'post' => $entry->object_id ) );
					}
				}
				return $done;
			}
		);
	}

	private function restore( LedgerEntry $entry, bool $force ): bool {
		$post_id  = $entry->object_id;
		$original = (string) $entry->prev['data'];
		$after    = (string) ( $entry->prev['after'] ?? '' );
		$restored = (bool) Transaction::run(
			static function () use ( $post_id, $original, $after, $force ): bool {
				$row = self::locked( $post_id );
				if ( null === $row ) {
					return true;
				}
				if ( $row['data'] === $original ) {
					return true;
				}
				if ( ! $force && sha1( $row['data'] ) !== $after ) {
					return false;
				}
				self::write( $post_id, $row['meta_id'], $original );
				return true;
			}
		);
		clean_post_cache( $post_id );
		return $restored;
	}
}
