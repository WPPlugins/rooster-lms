<?php

namespace RoosterLMS\Import\Amelia\Steps;

use RoosterLMS\Content\Taxonomies;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\Amelia\Grouping;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\StepCount;

defined( 'ABSPATH' ) || exit;

final class TagsStep extends AmeliaStep {

	public function key(): string {
		return 'amelia_tags';
	}

	private function names( ImportContext $c ): array {
		$out = array();
		foreach ( $this->plan( $c )->courses as $course ) {
			foreach ( $course['tags'] as $tag ) {
				$key           = self::key_of( $tag );
				$out[ $key ] ??= $tag;
			}
		}
		ksort( $out );
		return $out;
	}

	public static function key_of( string $name ): string {
		$folded = Grouping::key( Grouping::words( $name ) );
		return strlen( $folded ) <= 60 ? $folded : 'h:' . sha1( $folded );
	}

	public function count( ImportContext $c ): StepCount {
		$names = $this->names( $c );
		$out   = array(
			'tags'     => count( $names ),
			'existing' => 0,
			'create'   => 0,
			'orphans'  => \RoosterLMS\Import\Amelia\Tables::orphan_tags(),
		);
		foreach ( $names as $name ) {
			++$out[ self::term( $name ) > 0 ? 'existing' : 'create' ];
		}
		return new StepCount( count( $names ), $out );
	}

	private static function term( string $name ): int {
		$term = get_term_by( 'name', $name, Taxonomies::COURSE_CATEGORY );
		return $term instanceof \WP_Term ? (int) $term->term_id : 0;
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		$names = $this->names( $c );
		$page  = self::page( array_map( 'strval', array_keys( $names ) ), $after, min( $limit, 50 ) );
		if ( array() === $page ) {
			return null;
		}
		$sum  = array();
		$last = null;
		foreach ( $page as $key ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$last  = $key;
			$entry = self::entry( $c, 'tag', $key );
			if ( null !== $entry && get_term( $entry->object_id, Taxonomies::COURSE_CATEGORY ) instanceof \WP_Term ) {
				$sum['unchanged'] = ( $sum['unchanged'] ?? 0 ) + 1;
				continue;
			}
			$name    = $names[ $key ];
			$term_id = self::term( $name );
			$mode    = LedgerMode::EXTERNAL;
			if ( 0 === $term_id ) {
				$made = wp_insert_term( $name, Taxonomies::COURSE_CATEGORY );
				if ( is_wp_error( $made ) ) {
					$this->finding( $c, 'tag_not_created', ImportObject::TERM, 0, array( 'code' => $made->get_error_code() ) );
					$sum['skipped'] = ( $sum['skipped'] ?? 0 ) + 1;
					continue;
				}
				$term_id = (int) $made['term_id'];
				$mode    = LedgerMode::COPIED;
			}
			Services::categories()->sync_term( $term_id, Taxonomies::COURSE_CATEGORY );
			$c->ledger->put( 'tag', $key, ImportObject::TERM, $term_id, self::checksum( $name ), $mode, null, $c->run->id );
			$out         = LedgerMode::COPIED === $mode ? 'created' : 'existing';
			$sum[ $out ] = ( $sum[ $out ] ?? 0 ) + 1;
		}
		$this->totals( $c, $sum );
		return $last;
	}

	public static function categories( ImportContext $c, array $tags ): array {
		$keys    = array_values( array_unique( array_map( array( self::class, 'key_of' ), $tags ) ) );
		$entries = array() === $keys ? array() : $c->ledger->get_many( 'tag', $keys );
		$out     = array();
		foreach ( $entries as $entry ) {
			$category = Services::category_repo()->for_term( $entry->object_id );
			if ( null !== $category ) {
				$out[] = $category->id;
			}
		}
		return array_values( array_unique( $out ) );
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return $this->walk(
			$c,
			ImportObject::TERM,
			$cursor,
			$deadline,
			static function ( array $entries ): array {
				$done = array();
				foreach ( $entries as $entry ) {
					$done[] = $entry->object_id;
					if ( LedgerMode::COPIED === $entry->mode && get_term( $entry->object_id, Taxonomies::COURSE_CATEGORY ) instanceof \WP_Term ) {
						wp_delete_term( $entry->object_id, Taxonomies::COURSE_CATEGORY );
					}
				}
				Services::category_repo()->forget();
				return $done;
			},
			50
		);
	}
}
