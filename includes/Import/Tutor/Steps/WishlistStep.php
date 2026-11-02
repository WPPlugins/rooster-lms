<?php

namespace RoosterLMS\Import\Tutor\Steps;

use RoosterLMS\Content\ObjectType;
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

final class WishlistStep extends TutorStep {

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
		unset( $c );
		$out = array();
		foreach ( RawReader::usermeta_like( Schema::U_WISHLIST, self::after_id( $after ), $limit ) as $row ) {
			$out[ $row['umeta_id'] ] = array(
				'user'   => $row['user_id'],
				'course' => Schema::U_WISHLIST === $row['key'] ? RawReader::int( $row['value'] ) : 0,
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		if ( (int) $data['course'] <= 0 ) {
			return null;
		}
		$user   = (int) $data['user'];
		$course = (int) ( Reader::objects( ObjectType::COURSE, array( (int) $data['course'] ) )[ (int) $data['course'] ] ?? 0 );
		if ( $course <= 0 || array() === RawReader::existing_users( array( $user ) ) ) {
			$this->finding( $c, 'wishlist_not_mapped', ImportObject::WISHLIST, (int) $key );
			return null;
		}
		if ( null !== $entry && $entry->object_id === $course ) {
			return new LmsWrite( ImportObject::WISHLIST, $course, $entry->mode, $entry->prev );
		}
		$had = Services::wishlist()->has( $user, $course );
		Services::wishlist()->put( $user, $course, $c->run->started_at );
		return new LmsWrite( ImportObject::WISHLIST, $course, $had ? LedgerMode::ADOPTED : LedgerMode::COPIED, array( 'user' => $user ) );
	}

	protected function unwrite( ImportContext $c, array $entries ): array {
		unset( $c );
		foreach ( $entries as $entry ) {
			if ( LedgerMode::COPIED === $entry->mode ) {
				Services::wishlist()->remove( (int) ( $entry->prev['user'] ?? 0 ), $entry->object_id );
			}
		}
		return self::object_ids( $entries );
	}
}
