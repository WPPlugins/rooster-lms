<?php

namespace RoosterLMS\Media;

use RoosterLMS\Data\Db;

defined( 'ABSPATH' ) || exit;

final class MediaRepository {

	private array $by_owner = array();

	private array $tracks = array();

	public function get( int $id ): ?Media {
		$row = $id > 0 ? Db::row( 'SELECT * FROM %i WHERE id = %d', Db::table( 'media' ), $id ) : null;
		return null === $row ? null : Media::from_row( $row );
	}

	public function for_owner( MediaOwner $owner, int $owner_id, MediaRole $role ): ?Media {
		return $this->for_owners( $owner, array( $owner_id ), $role )[ $owner_id ] ?? null;
	}

	public function for_owners( MediaOwner $owner, array $owner_ids, MediaRole $role ): array {
		$owner_ids = array_values( array_unique( array_filter( array_map( 'intval', $owner_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		$miss      = array();
		foreach ( $owner_ids as $id ) {
			if ( ! array_key_exists( self::key( $owner, $id, $role ), $this->by_owner ) ) {
				$miss[] = $id;
			}
		}
		if ( array() !== $miss ) {
			foreach ( $miss as $id ) {
				$this->by_owner[ self::key( $owner, $id, $role ) ] = null;
			}
			$rows = Db::rows(

					'SELECT * FROM %i WHERE owner_type = %d AND role = %d AND owner_id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ')',
					array_merge( array( Db::table( 'media' ), $owner->value, $role->value ), $miss )

			);
			foreach ( $rows as $row ) {
				$media = Media::from_row( $row );
				$this->by_owner[ self::key( $owner, $media->owner_id, $role ) ] = $media;
			}
		}
		$out = array();
		foreach ( $owner_ids as $id ) {
			$media = $this->by_owner[ self::key( $owner, $id, $role ) ] ?? null;
			if ( null !== $media ) {
				$out[ $id ] = $media;
			}
		}
		return $out;
	}

	public function tracks( int $media_id ): array {
		if ( ! isset( $this->tracks[ $media_id ] ) ) {
			$this->tracks[ $media_id ] = array_map( array( MediaTrack::class, 'from_row' ), Db::rows( 'SELECT * FROM %i WHERE media_id = %d ORDER BY sort, id', Db::table( 'media_tracks' ), $media_id ) );
		}
		return $this->tracks[ $media_id ];
	}

	public function forget(): void {
		$this->by_owner = array();
		$this->tracks   = array();
	}

	private static function key( MediaOwner $owner, int $owner_id, MediaRole $role ): string {
		return $owner->value . ':' . $owner_id . ':' . $role->value;
	}
}
