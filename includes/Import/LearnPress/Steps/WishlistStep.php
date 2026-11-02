<?php

namespace RoosterLMS\Import\LearnPress\Steps;

use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnPress\Maps;
use RoosterLMS\Import\LearnPress\Reader;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;

defined( 'ABSPATH' ) || exit;

final class WishlistStep extends LpStep {

	public function key(): string {
		return 'wishlist';
	}

	protected function source_type(): string {
		return 'wishlist';
	}

	protected function object_type(): ImportObject {
		return ImportObject::WISHLIST;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$out = array();
		foreach ( Reader::wishlists( self::after_id( $after ), $limit ) as $user => $posts ) {
			if ( array() !== $posts ) {
				$out[ $user ] = array( 'posts' => $posts );
			}
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$user = (int) $key;
		if ( array() === RawReader::existing_users( array( $user ) ) ) {
			$this->totals( $c, array( 'deleted_user' => 1 ) );
			return null;
		}
		$map  = Maps::courses( (array) $data['posts'] );
		$sum  = array();
		$seen = array();
		foreach ( (array) $data['posts'] as $post ) {
			$course = $map[ (int) $post ] ?? 0;
			if ( $course <= 0 ) {
				$this->finding( $c, 'wishlist_course_missing', ImportObject::WISHLIST, $user, array( 'post' => (int) $post ) );
				continue;
			}
			if ( isset( $seen[ $course ] ) ) {
				continue;
			}
			$seen[ $course ] = true;
			$row_key         = $user . ':' . $course;
			if ( Services::wishlist()->put( $user, $course ) ) {
				$this->put( $c, 'wish', $row_key, ImportObject::WISHLIST, $course );
				self::add( $sum, 'date_unknown' );
			} elseif ( null === $this->entry( $c, 'wish', $row_key ) ) {
				self::add( $sum, 'already_saved' );
			}
		}
		$this->totals( $c, $sum );
		return new LmsWrite( ImportObject::WISHLIST, $user );
	}

	protected function undo_plan(): array {
		return array(
			array(
				'wish',
				ImportObject::WISHLIST,
				static function ( ImportContext $c, array $entries ): array {
					foreach ( $entries as $entry ) {
						Services::wishlist()->remove( (int) strtok( $entry->source_key, ':' ), $entry->object_id );
					}
					return array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries );
				},
			),
			array( 'wishlist', ImportObject::WISHLIST, static fn( ImportContext $c, array $entries ): array => array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) ),
		);
	}
}
