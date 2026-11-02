<?php

namespace RoosterLMS\Import\LearnPress\Steps;

use RoosterLMS\Content\PostTypes;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnPress\Reader;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;

defined( 'ABSPATH' ) || exit;

final class LevelsStep extends LpStep {

	public const MAP = array(
		'all'          => '',
		'all_levels'   => '',
		'beginner'     => 'beginner',
		'intermediate' => 'intermediate',
		'advanced'     => 'advanced',
		'expert'       => 'advanced',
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

	public static function slug( $value ): string {
		return sanitize_key( str_replace( ' ', '_', strtolower( RawReader::str( $value ) ) ) );
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$homes = array_map( static fn( $g ): int => $g->home, Reader::groups( Reader::COURSE, PostTypes::COURSE, $this->opts( $c ) ) );
		$slugs = array();
		foreach ( Reader::meta( $homes, array( '_lp_level' ) ) as $meta ) {
			$slug = self::slug( $meta['_lp_level'] ?? '' );
			if ( '' !== $slug ) {
				$slugs[ $slug ] = ( $slugs[ $slug ] ?? 0 ) + 1;
			}
		}
		ksort( $slugs, SORT_STRING );
		$out = array();
		foreach ( $slugs as $slug => $n ) {
			if ( strcmp( (string) $slug, $after ) > 0 ) {
				$out[ (string) $slug ] = array( 'courses' => $n );
				if ( count( $out ) >= $limit ) {
					break;
				}
			}
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$levels = Services::course_levels();
		if ( array_key_exists( $key, self::MAP ) ) {
			if ( '' === self::MAP[ $key ] ) {
				$this->totals( $c, array( 'no_level' => (int) $data['courses'] ) );
				return null;
			}
			$row = $levels->by_slug( self::MAP[ $key ] );
			if ( null === $row ) {
				$this->finding( $c, 'level_builtin_missing', ImportObject::LEVEL, 0, array( 'level' => $key ) );
				return null;
			}
			return new LmsWrite( ImportObject::LEVEL, $row->id, LedgerMode::EXTERNAL );
		}
		$known = null !== $entry ? $levels->get( $entry->object_id ) : $levels->by_slug( $key );
		if ( null !== $known ) {
			return new LmsWrite( ImportObject::LEVEL, $known->id, null !== $entry ? $entry->mode : LedgerMode::EXTERNAL );
		}
		return new LmsWrite( ImportObject::LEVEL, $levels->create( ucwords( str_replace( array( '_', '-' ), ' ', $key ) ), $c->actor, $key )->id );
	}

	protected function unwrite( ImportContext $c, array $entries ): array {
		$done = array();
		foreach ( $entries as $entry ) {
			if ( LedgerMode::COPIED === $entry->mode && null !== Services::course_levels()->get( $entry->object_id ) ) {
				Services::course_levels()->delete( $entry->object_id, $c->actor );
			}
			$done[] = $entry->object_id;
		}
		return $done;
	}
}
