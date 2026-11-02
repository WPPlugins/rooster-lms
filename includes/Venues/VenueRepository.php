<?php

namespace RoosterLMS\Venues;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class VenueRepository {

	private array $memo = array();

	public function get( int $id ): ?Venue {
		return $this->get_many( array( $id ) )[ $id ] ?? null;
	}

	public function get_many( array $ids ): array {
		$ids  = CourseRepository::ids( $ids );
		$miss = array_values( array_filter( $ids, fn( int $id ): bool => ! array_key_exists( $id, $this->memo ) ) );
		if ( array() !== $miss ) {
			foreach ( $miss as $id ) {
				$this->memo[ $id ] = null;
			}
			foreach ( Db::rows( 'SELECT * FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ')', array_merge( array( Db::table( 'venues' ) ), $miss ) ) as $row ) {
				$venue                    = Venue::from_row( $row );
				$this->memo[ $venue->id ] = $venue;
			}
		}
		$out = array();
		foreach ( $ids as $id ) {
			if ( null !== ( $this->memo[ $id ] ?? null ) ) {
				$out[ $id ] = $this->memo[ $id ];
			}
		}
		return $out;
	}

	public function all( int $state = Venue::ACTIVE ): array {
		global $wpdb;
		$sql = 0 === $state
			? SqlPart::of( 'SELECT * FROM %i ORDER BY state, city, name, id', Db::table( 'venues' ) )
			: SqlPart::of( 'SELECT * FROM %i WHERE state = %d ORDER BY city, name, id', Db::table( 'venues' ), $state );
		$out = array();
		foreach ( Db::rows( $sql ) as $row ) {
			$venue                    = Venue::from_row( $row );
			$this->memo[ $venue->id ] = $venue;
			$out[]                    = $venue;
		}
		return $out;
	}

	public function page( int $state, string $orderby, string $order, int $limit, int $offset = 0 ): array {
		global $wpdb;
		$dir   = 'desc' === $order ? 'DESC' : 'ASC';
		$order = match ( $orderby ) {
			'name' => "name {$dir}, id {$dir}",
			'city' => "city {$dir}, name {$dir}, id {$dir}",
			default => 'city, name, id',
		};
		$out = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT * FROM %i WHERE state = %d ORDER BY ', Db::table( 'venues' ), $state )->add( $order )->add( SqlPart::of( ' LIMIT %d OFFSET %d', max( 1, $limit ), max( 0, $offset ) ) ) ) as $row ) {
			$venue                    = Venue::from_row( $row );
			$this->memo[ $venue->id ] = $venue;
			$out[]                    = $venue;
		}
		return $out;
	}

	public function count( int $state ): int {
		return (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE state = %d', Db::table( 'venues' ), $state );
	}

	public function names( array $ids, string $lang = '' ): array {
		$venues = $this->get_many( $ids );
		$lang   = '' !== $lang ? $lang : Names::display_language();
		$names  = array();
		$addr   = array();
		foreach ( $venues as $venue ) {
			$names[ $venue->id ] = $venue->name;
			$addr[ $venue->id ]  = $venue->address;
		}
		$names = Services::strings()->translate_many( TextObject::VENUE, $names, $lang, 'name' );
		$addr  = Services::strings()->translate_many( TextObject::VENUE, $addr, $lang, 'address' );
		$out   = array();
		foreach ( $venues as $venue ) {
			$out[ $venue->id ] = array(
				'name'    => (string) ( $names[ $venue->id ] ?? $venue->name ),
				'address' => (string) ( $addr[ $venue->id ] ?? $venue->address ),
			);
		}
		return $out;
	}

	public function forget(): void {
		$this->memo = array();
	}
}
