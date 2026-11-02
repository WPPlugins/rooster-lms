<?php

namespace RoosterLMS\Import\Tutor\Steps;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Tutor\Reader;
use RoosterLMS\Import\Tutor\Schema;
use RoosterLMS\Materials\MaterialRelease;

defined( 'ABSPATH' ) || exit;

final class AssignmentsStep extends TutorStep {

	public function key(): string {
		return 'assignments';
	}

	protected function source_type(): string {
		return 'assignment';
	}

	protected function object_type(): ImportObject {
		return ImportObject::ASSIGNMENT;
	}

	public static function marks( array $meta ): array {
		$o = is_array( $meta[ Schema::M_ASSIGN_OPTION ] ?? null ) ? $meta[ Schema::M_ASSIGN_OPTION ] : array();
		return array(
			'total' => (float) ( is_numeric( $o['total_mark'] ?? null ) ? $o['total_mark'] : RawReader::str( $meta[ Schema::M_ASSIGN_TOTAL ] ?? '0' ) ),
			'pass'  => (float) ( is_numeric( $o['pass_mark'] ?? null ) ? $o['pass_mark'] : RawReader::str( $meta[ Schema::M_ASSIGN_PASS ] ?? '0' ) ),
		);
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$homes = array();
		foreach ( Reader::unit_groups( $c->options ) as $home => $row ) {
			if ( 'assignment' === $row['kind'] && $home > self::after_id( $after ) ) {
				$homes[] = $home;
			}
			if ( count( $homes ) >= $limit ) {
				break;
			}
		}
		$meta = RawReader::post_meta( $homes, array( Schema::M_ASSIGN_OPTION, Schema::M_ASSIGN_FILES, Schema::M_ASSIGN_TOTAL, Schema::M_ASSIGN_PASS ) );
		$out  = array();
		foreach ( $homes as $home ) {
			$m            = $meta[ $home ] ?? array();
			$o            = is_array( $m[ Schema::M_ASSIGN_OPTION ] ?? null ) ? $m[ Schema::M_ASSIGN_OPTION ] : array();
			$time         = is_array( $o['time_duration'] ?? null ) ? $o['time_duration'] : array();
			$files        = $m[ Schema::M_ASSIGN_FILES ] ?? array();
			$out[ $home ] = array(
				'marks'    => self::marks( $m ),
				'value'    => RawReader::int( $time['value'] ?? 0 ),
				'unit'     => sanitize_key( RawReader::str( $time['time'] ?? '' ) ),
				'attempts' => RawReader::int( $o['attempts_allowed'] ?? 0 ),
				'limits'   => RawReader::int( $o['upload_files_limit'] ?? 0 ) > 0 || RawReader::int( $o['upload_file_size_limit'] ?? 0 ) > 0,
				'author'   => (int) get_post_field( 'post_author', $home, 'raw' ),
				'files'    => array_values( array_filter( array_map( array( RawReader::class, 'int' ), is_array( $files ) ? $files : ( is_numeric( $files ) ? array( $files ) : array() ) ) ) ),
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		unset( $entry );
		$unit = (int) ( Reader::objects( ObjectType::UNIT, array( (int) $key ) )[ (int) $key ] ?? 0 );
		if ( $unit <= 0 ) {
			$this->finding( $c, 'assignment_not_imported', ImportObject::POST, (int) $key );
			return null;
		}
		$marks   = (array) $data['marks'];
		$pass    = $marks['total'] > 0 ? (int) round( 100 * $marks['pass'] / $marks['total'] ) : null;
		$seconds = (int) $data['value'] * match ( (string) $data['unit'] ) {
			'weeks' => WEEK_IN_SECONDS,
			'days' => DAY_IN_SECONDS,
			'hours' => HOUR_IN_SECONDS,
			default => 0,
		};
		Services::assignments()->save_settings( $unit, (int) $data['attempts'] > 0 ? min( 65535, (int) $data['attempts'] ) : null, $seconds > 0 ? min( 30 * DAY_IN_SECONDS, $seconds ) : null, null === $pass ? null : max( 0, min( 100, $pass ) ), false, $c->actor );
		if ( ! empty( $data['limits'] ) ) {
			$this->finding( $c, 'assignment_upload_limits', ImportObject::UNIT, $unit );
		}
		$have = array_map( static fn( $m ): int => (int) $m->attachment_id, Services::materials()->for_unit( $unit ) );
		foreach ( (array) $data['files'] as $attachment ) {
			if ( 'attachment' !== get_post_type( $attachment ) ) {
				$this->finding( $c, 'assignment_file_missing', ImportObject::UNIT, $unit, array( 'attachment' => $attachment ) );
				continue;
			}
			if ( ! in_array( (int) $attachment, $have, true ) ) {
				if ( ! \RoosterLMS\Content\AttachmentAccess::can_use( max( 0, (int) ( $data['author'] ?? 0 ) ), (int) $attachment, true ) ) {
					$this->finding( $c, 'assignment_file_refused', ImportObject::UNIT, $unit, array( 'attachment' => $attachment ) );
					continue;
				}
				$material = Services::materials()->add( $unit, (int) $attachment, '', '', MaterialRelease::BEFORE, $c->actor );
				$this->put( $c, 'assign_material', $unit . ':' . $attachment, ImportObject::MATERIAL, $material->id );
			}
		}
		return new LmsWrite( ImportObject::ASSIGNMENT, $unit );
	}

	protected function undo_plan(): array {
		return array(
			array(
				'assign_material',
				static function ( ImportContext $c, array $entries ): void {
					unset( $c );
					self::delete_ids( 'unit_materials', self::object_ids( $entries ) );
					Services::strings()->delete_objects( \RoosterLMS\I18n\TextObject::MATERIAL, self::object_ids( $entries ) );
					Services::materials()->forget();
				},
			),
			array( 'assignment', static function (): void {} ),
		);
	}
}
