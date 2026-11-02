<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Content\PostTypes;
use RoosterLMS\CourseInfo\LookupService;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\GreekEntities;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\StepCount;

defined( 'ABSPATH' ) || exit;

abstract class CourseLookupStep extends BaseStep {

	abstract protected function source_type(): string;

	abstract protected function settings_key(): string;

	abstract protected function meta_key(): string;

	abstract protected function service(): LookupService;

	abstract protected function builtins(): array;

	abstract protected function unnamed_check(): string;

	public function source(): array {
		$ms  = get_option( Schema::OPT_MS_SETTINGS, array() );
		$raw = is_array( $ms ) ? ( $ms[ $this->settings_key() ] ?? array() ) : array();
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$label = trim( html_entity_decode( GreekEntities::decode( wp_unslash( (string) ( $row['label'] ?? '' ) ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			if ( '' === $label ) {
				continue;
			}
			$id = sanitize_key( (string) ( $row['id'] ?? '' ) );
			if ( '' === $id ) {
				$id = str_replace( '-', '_', sanitize_title( $label ) );
			}
			if ( '' === $id || isset( $out[ $id ] ) ) {
				continue;
			}
			$out[ $id ] = array(
				'label'  => $label,
				'color'  => self::hex( (string) ( $row['bg_color'] ?? '' ) ),
				'listed' => true,
			);
		}
		global $wpdb;
		$used = Db::rows( "SELECT pm.meta_value AS v, COUNT(DISTINCT pm.post_id) AS n FROM %i pm JOIN %i p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND pm.meta_value <> '' AND p.post_type IN (%s, %s) GROUP BY pm.meta_value ORDER BY pm.meta_value", $wpdb->postmeta, $wpdb->posts, $this->meta_key(), Schema::COURSE, PostTypes::COURSE );
		foreach ( $used as $row ) {
			$id = sanitize_key( (string) $row['v'] );
			if ( '' === $id ) {
				continue;
			}
			if ( ! isset( $out[ $id ] ) ) {
				$out[ $id ] = array(
					'label'   => '',
					'color'   => '',
					'listed'  => false,
					'courses' => 0,
				);
			}
			if ( ! $out[ $id ]['listed'] ) {
				$out[ $id ]['courses'] += (int) $row['n'];
			}
		}
		return $out;
	}

	private static function item_sum( array $item ): string {
		unset( $item['courses'] );
		return self::checksum( $item );
	}

	private function is_unnamed( string $id, array $item ): bool {
		return empty( $item['listed'] ) && ! isset( $this->builtins()[ $id ] );
	}

	public function named(): array {
		$out = array();
		foreach ( $this->source() as $id => $item ) {
			if ( ! $this->is_unnamed( (string) $id, $item ) ) {
				$out[ (string) $id ] = $item;
			}
		}
		return $out;
	}

	public function unnamed(): array {
		$out = array();
		foreach ( $this->source() as $id => $item ) {
			if ( $this->is_unnamed( (string) $id, $item ) ) {
				$out[ (string) $id ] = (int) ( $item['courses'] ?? 0 );
			}
		}
		return $out;
	}

	public function count( ImportContext $c ): StepCount {
		$items   = $this->named();
		$entries = $this->entries( $this->source_type(), array_keys( $items ) );
		$out     = array(
			'create'    => 0,
			'update'    => 0,
			'unchanged' => 0,
			'builtin'   => 0,
			'unnamed'   => count( $this->unnamed() ),
		);
		foreach ( $items as $id => $item ) {
			$entry           = $entries[ (string) $id ] ?? null;
			$out['builtin'] += isset( $this->builtins()[ $id ] ) ? 1 : 0;
			++$out[ null === $entry ? 'create' : ( self::item_sum( $item ) === $entry->checksum ? 'unchanged' : 'update' ) ];
		}
		return new StepCount( count( $items ), $out );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		unset( $after, $limit, $deadline );
		if ( $c->dry_run ) {
			return null;
		}
		$sum = array();
		foreach ( $this->source() as $id => $item ) {
			if ( $this->is_unnamed( (string) $id, $item ) ) {
				$this->finding(
					$c,
					$this->unnamed_check(),
					$this->service()->import_object(),
					0,
					array(
						'key'     => (string) $id,
						'courses' => (int) ( $item['courses'] ?? 0 ),
					)
				);
				$sum['unnamed'] = ( $sum['unnamed'] ?? 0 ) + 1;
				continue;
			}
			$outcome         = $this->one( $c, (string) $id, $item );
			$sum[ $outcome ] = ( $sum[ $outcome ] ?? 0 ) + 1;
		}
		$this->totals( $c, $sum );
		$this->service()->forget();
		return null;
	}

	private function one( ImportContext $c, string $id, array $item ): string {
		$service = $this->service();
		$sum     = self::item_sum( $item );
		$entry   = $this->entry( $this->source_type(), $id );
		$service->forget();
		$row = null === $entry ? null : $service->get( $entry->object_id );
		if ( null !== $entry && null !== $row && $entry->checksum === $sum ) {
			return 'unchanged';
		}
		$builtin = $this->builtins()[ $id ] ?? null;
		if ( null !== $builtin ) {
			$target = $service->by_slug( $id );
			if ( null === $target ) {
				$this->finding( $c, 'builtin_missing', $service->import_object(), 0, array( 'step' => $this->key() ) );
				return 'skipped';
			}
			$label = ( '' === $item['label'] || $item['label'] === $builtin ) ? '' : $item['label'];
			$color = '' !== $item['color'] ? $item['color'] : $target->color;
			$prev  = null === $entry ? array(
				'label' => $target->label,
				'color' => $target->color,
			) : null;
			$this->write( $target->id, $label, $color );
			$c->ledger->put( $this->source_type(), $id, $service->import_object(), $target->id, $sum, LedgerMode::ADOPTED, $prev, $c->run->id );
			return null === $entry ? 'created' : 'updated';
		}
		$label = $item['label'];
		if ( null === $row ) {
			$made = $service->create( $label, $c->actor, '', '', $item['color'] );
			$c->ledger->put( $this->source_type(), $id, $service->import_object(), $made->id, $sum, LedgerMode::COPIED, null, $c->run->id );
			return 'created';
		}
		$service->update( $row->id, $label, $c->actor, '', null, '' !== $item['color'] ? $item['color'] : null );
		$c->ledger->put( $this->source_type(), $id, $service->import_object(), $row->id, $sum, $entry->mode, null, $c->run->id );
		return 'updated';
	}

	private function write( int $id, string $label, string $color ): void {
		$table = $this->service()->import_object() === \RoosterLMS\Import\ImportObject::BADGE ? 'course_badges' : 'course_levels';
		Transaction::run(
			static function () use ( $table, $id, $label, $color ): void {
			if ( 'course_badges' === $table ) {
					Db::query( 'UPDATE %i SET label = %s, color = %s WHERE id = %d', Db::table( $table ), $label, $color, $id );
				} else {
					Db::query( 'UPDATE %i SET label = %s WHERE id = %d', Db::table( $table ), $label, $id );
				}
			}
		);
		$this->service()->forget();
		if ( '' !== $label ) {
			\RoosterLMS\Domain\Services::strings()->register( $this->service()->text_object(), $id, $label, 'label' );
		}
	}

	public function row_of( string $id ): int {
		$entry = '' === $id ? null : $this->entry( $this->source_type(), sanitize_key( $id ) );
		return null === $entry ? 0 : $entry->object_id;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		$service = $this->service();
		$table   = $service->import_object() === \RoosterLMS\Import\ImportObject::BADGE ? 'course_badges' : 'course_levels';
		$column  = 'course_badges' === $table ? 'badge_id' : 'level_id';
		$done    = $this->walk(
			$c,
			$service->import_object(),
			$cursor,
			$deadline,
			static function ( array $entries ) use ( $table, $column, $service ): array {
				return (array) Transaction::run(
					static function () use ( $entries, $table, $column, $service ): array {
				$done = array();
						foreach ( $entries as $entry ) {
							$done[] = $entry->object_id;
							if ( LedgerMode::ADOPTED === $entry->mode ) {
								if ( is_array( $entry->prev ) ) {
									Db::query( 'UPDATE %i SET label = %s WHERE id = %d', Db::table( $table ), (string) ( $entry->prev['label'] ?? '' ), $entry->object_id );
									if ( 'course_badges' === $table ) {
										Db::query( 'UPDATE %i SET color = %s WHERE id = %d', Db::table( $table ), (string) ( $entry->prev['color'] ?? '' ), $entry->object_id );
									}
								}
								continue;
							}
							Db::query( 'UPDATE %i SET %i = NULL WHERE %i = %d', Db::table( 'courses' ), $column, $column, $entry->object_id );
							Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( $table ), $entry->object_id );
							\RoosterLMS\Domain\Services::strings()->delete_objects( $service->text_object(), array( $entry->object_id ) );
						}
						return $done;
					}
				);
			}
		);
		$service->forget();
		return $done;
	}

	public static function hex( string $color ): string {
		$color = strtolower( trim( $color ) );
		if ( 1 === preg_match( '/^#[0-9a-f]{6}$/', $color ) ) {
			return $color;
		}
		if ( 1 === preg_match( '/^rgba?\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})/', $color, $m ) ) {
			return sprintf( '#%02x%02x%02x', min( 255, (int) $m[1] ), min( 255, (int) $m[2] ), min( 255, (int) $m[3] ) );
		}
		return '';
	}
}
