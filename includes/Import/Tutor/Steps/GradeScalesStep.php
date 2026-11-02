<?php

namespace RoosterLMS\Import\Tutor\Steps;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Tutor\Schema;

defined( 'ABSPATH' ) || exit;

final class GradeScalesStep extends TutorStep {

	public function key(): string {
		return 'grade_scales';
	}

	protected function source_type(): string {
		return 'grade_scale';
	}

	protected function object_type(): ImportObject {
		return ImportObject::GRADE_SCALE;
	}

	public static function addon_on(): bool {
		$config = RawReader::option( Schema::OPT_ADDONS );
		if ( ! is_array( $config ) ) {
			return false;
		}
		foreach ( $config as $file => $row ) {
			if ( str_contains( (string) $file, 'gradebook' ) && is_array( $row ) && RawReader::flag( $row['is_enable'] ?? false ) ) {
				return true;
			}
		}
		return false;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		global $wpdb;
		unset( $c, $limit );
		if ( '' !== $after || ! RawReader::has_table( Schema::T_GRADEBOOKS ) ) {
			return array();
		}
		$bands = array();
		$seen  = array();
		foreach ( Db::rows( 'SELECT grade_name, grade_point, percent_from FROM %i ORDER BY percent_from, percent_to', $wpdb->prefix . Schema::T_GRADEBOOKS ) as $row ) {
			$min   = is_numeric( $row['percent_from'] ) ? max( 0.0, min( 100.0, (float) $row['percent_from'] ) ) : null;
			$label = self::line( $row['grade_name'], 60 );
			if ( null === $min || '' === $label || isset( $seen[ (string) $min ] ) ) {
				continue;
			}
			$seen[ (string) $min ] = true;
			$bands[]               = array(
				'min_percent' => $min,
				'label'       => $label,
				'points'      => is_numeric( $row['grade_point'] ) ? max( 0.0, (float) $row['grade_point'] ) : null,
			);
		}
		if ( array() === $bands ) {
			return array();
		}
		return array(
			'gradebook' => array(
				'bands'   => $bands,
				'default' => self::addon_on(),
			),
		);
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		unset( $key );
		$scales = Services::grade_scales();
		$scale  = null !== $entry ? $scales->get( $entry->object_id ) : null;
		$scale  = null === $scale
			? $scales->create( __( 'Grades', 'rooster-lms' ), (array) $data['bands'], (bool) $data['default'], $c->actor )
			: $scales->update( $scale->id, null, (array) $data['bands'], $data['default'] ? true : null, null, $c->actor );
		return new LmsWrite( ImportObject::GRADE_SCALE, $scale->id );
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		return null !== Services::grade_scales()->get( $entry->object_id );
	}

	protected function unwrite( ImportContext $c, array $entries ): array {
		foreach ( self::object_ids( $entries ) as $id ) {
			$bands = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE scale_id = %d', Db::table( 'grade_bands' ), $id ) );
			Db::query( 'UPDATE %i SET grade_scale_id = NULL WHERE grade_scale_id = %d', Db::table( 'courses' ), $id );
			Db::query( 'DELETE FROM %i WHERE scale_id = %d', Db::table( 'grade_bands' ), $id );
			self::delete_ids( 'grade_scales', array( $id ) );
			Services::strings()->delete_objects( TextObject::GRADE_SCALE, array( $id ) );
			if ( array() !== $bands ) {
				Services::strings()->delete_objects( TextObject::GRADE_BAND, $bands );
			}
		}
		Services::grade_scales()->forget();
		return self::object_ids( $entries );
	}
}
