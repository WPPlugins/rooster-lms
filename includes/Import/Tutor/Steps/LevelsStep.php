<?php

namespace RoosterLMS\Import\Tutor\Steps;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Tutor\Reader;
use RoosterLMS\Import\Tutor\Schema;

defined( 'ABSPATH' ) || exit;

final class LevelsStep extends TutorStep {

	public const NO_LEVEL = array( '', 'all_levels', 'all_level', 'all' );

	public const BUILTIN = array(
		'beginner'     => 'beginner',
		'intermediate' => 'intermediate',
		'expert'       => 'advanced',
		'advanced'     => 'advanced',
	);

	public function key(): string {
		return 'levels';
	}

	protected function source_type(): string {
		return 'level';
	}

	protected function object_type(): ImportObject {
		return ImportObject::LEVEL;
	}

	public static function slug_of( $value ): string {
		$value = sanitize_key( RawReader::str( $value ) );
		if ( in_array( $value, self::NO_LEVEL, true ) ) {
			return '';
		}
		return self::BUILTIN[ $value ] ?? sanitize_title( $value );
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		global $wpdb;
		$posts = Reader::course_posts( $c->options );
		$out   = array();
		foreach ( array_chunk( $posts, RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::col( 'SELECT DISTINCT meta_value FROM %i WHERE meta_key = %s AND post_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( $wpdb->postmeta, Schema::M_LEVEL ), $chunk ) ) as $value ) {
				$value = sanitize_key( (string) $value );
				if ( '' !== self::slug_of( $value ) && $value > $after ) {
					$out[ $value ] = array( 'slug' => self::slug_of( $value ) );
				}
			}
		}
		ksort( $out, SORT_STRING );
		return array_slice( $out, 0, $limit, true );
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$levels = Services::course_levels();
		if ( null !== $entry && LedgerMode::COPIED === $entry->mode && null !== $levels->get( $entry->object_id ) ) {
			return new LmsWrite( ImportObject::LEVEL, $entry->object_id, LedgerMode::COPIED );
		}
		$found = $levels->by_slug( (string) $data['slug'] );
		if ( null !== $found ) {
			return new LmsWrite( ImportObject::LEVEL, $found->id, LedgerMode::ADOPTED, array( 'existing' => true ) );
		}
		$made = $levels->create( ucwords( str_replace( array( '_', '-' ), ' ', $key ) ), $c->actor, (string) $data['slug'] );
		return new LmsWrite( ImportObject::LEVEL, $made->id, LedgerMode::COPIED );
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		return null !== Services::course_levels()->get( $entry->object_id );
	}

	protected function unwrite( ImportContext $c, array $entries ): array {
		foreach ( $entries as $entry ) {
			if ( LedgerMode::COPIED === $entry->mode && 0 === Services::course_levels()->uses( $entry->object_id ) ) {
				self::delete_ids( 'course_levels', array( $entry->object_id ) );
				Services::strings()->delete_objects( Services::course_levels()->text_object(), array( $entry->object_id ) );
			}
		}
		Services::course_levels()->forget();
		return self::object_ids( $entries );
	}
}
