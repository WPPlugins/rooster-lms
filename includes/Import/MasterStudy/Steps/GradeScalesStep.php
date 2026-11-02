<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\GreekEntities;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\StepCount;

defined( 'ABSPATH' ) || exit;

final class GradeScalesStep extends BaseStep {

	public function key(): string {
		return 'grade_scales';
	}

	public static function source(): array {
		$ms     = get_option( Schema::OPT_MS_SETTINGS, array() );
		$table  = is_array( $ms ) && is_array( $ms['grades_table'] ?? null ) ? $ms['grades_table'] : array();
		$addons = get_option( 'stm_lms_addons', array() );
		$bands  = array();
		$seen   = array();
		foreach ( $table as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$range = is_array( $row['range'] ?? null ) ? array_values( $row['range'] ) : array();
			$min   = is_numeric( $range[0] ?? null ) ? max( 0.0, min( 100.0, (float) $range[0] ) ) : null;
			$label = mb_substr( trim( wp_strip_all_tags( GreekEntities::decode( Reader::str( $row['grade'] ?? '' ) ) ) ), 0, 60 );
			if ( null === $min || '' === $label || isset( $seen[ (string) $min ] ) ) {
				continue;
			}
			$seen[ (string) $min ] = true;
			$bands[]               = array(
				'min_percent' => $min,
				'label'       => $label,
				'points'      => is_numeric( $row['point'] ?? null ) ? max( 0.0, (float) $row['point'] ) : null,
			);
		}
		return array(
			'bands'   => $bands,
			'enabled' => is_array( $addons ) && 'on' === ( $addons['grades'] ?? '' ),
		);
	}

	public function count( ImportContext $c ): StepCount {
		unset( $c );
		$s = self::source();
		return new StepCount(
			array() === $s['bands'] ? 0 : 1,
			array(
				'bands'   => count( $s['bands'] ),
				'default' => $s['enabled'] ? 1 : 0,
			)
		);
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		unset( $after, $limit, $deadline );
		if ( $c->dry_run ) {
			return null;
		}
		$s = self::source();
		if ( array() === $s['bands'] ) {
			return null;
		}
		$check  = self::checksum( $s );
		$entry  = $this->entry( 'grade_scale', 'grades_table' );
		$scales = Services::grade_scales();
		$scale  = null !== $entry ? $scales->get( $entry->object_id ) : null;
		if ( null !== $scale && $entry->checksum === $check ) {
			$this->totals( $c, array( 'unchanged' => 1 ) );
			return null;
		}
		try {
			$scale = null === $scale
				? $scales->create( __( 'Grades', 'rooster-lms' ), $s['bands'], $s['enabled'], $c->actor )
				: $scales->update( $scale->id, null, $s['bands'], $s['enabled'] ? true : null, null, $c->actor );
		} catch ( DomainError $e ) {
			$this->finding( $c, 'grade_scale_invalid', ImportObject::GRADE_SCALE, 0, array( 'code' => $e->error->value ) );
			return null;
		}
		$id = $scale->id;
		Transaction::run(
			static function () use ( $c, $id, $check ): void {
				$c->ledger->put( 'grade_scale', 'grades_table', ImportObject::GRADE_SCALE, $id, $check, LedgerMode::COPIED, null, $c->run->id );
			}
		);
		$this->totals(
			$c,
			array(
				null === $entry ? 'created' : 'updated' => 1,
				'bands'                                 => count( $s['bands'] ),
			)
		);
		return null;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return $this->walk(
			$c,
			ImportObject::GRADE_SCALE,
			$cursor,
			$deadline,
			static function ( array $entries ): array {
				return (array) Transaction::run(
					static function () use ( $entries ): array {
				$ids = array();
						foreach ( $entries as $entry ) {
							$id    = $entry->object_id;
							$ids[] = $id;
							$bands = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE scale_id = %d', Db::table( 'grade_bands' ), $id ) );
							Db::query( 'UPDATE %i SET grade_scale_id = NULL WHERE grade_scale_id = %d', Db::table( 'courses' ), $id );
							Db::query( 'DELETE FROM %i WHERE scale_id = %d', Db::table( 'grade_bands' ), $id );
							Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( 'grade_scales' ), $id );
							Services::strings()->delete_objects( TextObject::GRADE_SCALE, array( $id ) );
							if ( array() !== $bands ) {
								Services::strings()->delete_objects( TextObject::GRADE_BAND, $bands );
							}
						}
						Services::grade_scales()->forget();
						return $ids;
					}
				);
			}
		);
	}
}
