<?php

namespace RoosterLMS\Venues;

use RoosterLMS\Data\Db;

defined( 'ABSPATH' ) || exit;

final class Stores {

	public const POST_TYPE = 'aieo_store';

	private static ?array $all = null;

	private static array $one = array();

	private static array $venues = array();

	public static function available(): bool {
		return function_exists( 'aieo_stores' ) && function_exists( 'aieo_store' );
	}

	public static function all(): array {
		if ( null !== self::$all ) {
			return self::$all;
		}
		self::$all = array();
		if ( ! self::available() ) {
			return self::$all;
		}
		$list = call_user_func( 'aieo_stores' );
		foreach ( is_array( $list ) ? $list : array() as $row ) {
			$shop = is_array( $row ) ? self::shape( $row ) : null;
			if ( null !== $shop ) {
				self::$all[ $shop['id'] ] = $shop;
			}
		}
		return self::$all;
	}

	public static function get( int $id ): ?array {
		if ( $id <= 0 || ! self::available() ) {
			return null;
		}
		if ( ! array_key_exists( $id, self::$one ) ) {
			$row              = call_user_func( 'aieo_store', $id );
			$shop             = is_array( $row ) ? self::shape( $row ) : null;
			self::$one[ $id ] = null === $shop ? null : $shop + array( 'phone' => is_scalar( $row['phone'] ?? null ) ? trim( (string) $row['phone'] ) : '' );
		}
		return self::$one[ $id ];
	}

	public static function by_slug( string $slug ): ?array {
		foreach ( self::all() as $shop ) {
			if ( $shop['slug'] === $slug ) {
				return self::get( $shop['id'] );
			}
		}
		return null;
	}

	public static function zone( ?array $shop ): \DateTimeZone {
		$name = is_array( $shop ) ? (string) ( $shop['timezone'] ?? '' ) : '';
		if ( '' !== $name && in_array( $name, timezone_identifiers_list(), true ) ) {
			return new \DateTimeZone( $name );
		}
		return wp_timezone();
	}

	public static function in_context( $attribute, ?\WP_Block $block = null ): int {
		if ( ! self::available() ) {
			return 0;
		}
		$id = is_numeric( $attribute ) ? (int) $attribute : 0;
		if ( $id <= 0 ) {
			$context = null !== $block && is_array( $block->context ) ? $block->context : array();
			if ( self::POST_TYPE === ( $context['postType'] ?? '' ) && (int) ( $context['postId'] ?? 0 ) > 0 ) {
				$id = (int) $context['postId'];
			} elseif ( is_singular( self::POST_TYPE ) ) {
				$id = (int) get_queried_object_id();
			}
		}
		return self::canonical( $id );
	}

	public static function canonical( int $id ): int {
		$shop = $id > 0 ? self::get( $id ) : null;
		return null === $shop ? 0 : (int) $shop['id'];
	}

	public static function venue_ids( int $store_id ): array {
		$store_id = self::canonical( $store_id );
		if ( $store_id <= 0 ) {
			return array();
		}
		if ( ! isset( self::$venues[ $store_id ] ) ) {
			self::$venues[ $store_id ] = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE store_id = %d AND state = %d ORDER BY id', Db::table( 'venues' ), $store_id, Venue::ACTIVE ) );
		}
		return self::$venues[ $store_id ];
	}

	public static function of_venues( array $venue_ids ): array {
		$out = array();
		foreach ( \RoosterLMS\Domain\Services::venue_repo()->get_many( $venue_ids ) as $venue ) {
			if ( $venue->store_id > 0 ) {
				$out[ $venue->id ] = $venue->store_id;
			}
		}
		return $out;
	}

	public static function forget(): void {
		self::$all    = null;
		self::$one    = array();
		self::$venues = array();
	}

	private static function shape( array $row ): ?array {
		$id   = (int) ( $row['id'] ?? 0 );
		$name = is_scalar( $row['name'] ?? null ) ? trim( (string) $row['name'] ) : '';
		if ( $id <= 0 || '' === $name ) {
			return null;
		}
		$text = static fn( string $key ): string => is_scalar( $row[ $key ] ?? null ) ? trim( (string) $row[ $key ] ) : '';
		$town = $text( 'town' );
		return array(
			'id'       => $id,
			'slug'     => $text( 'slug' ),
			'name'     => $name,
			'town'     => '' !== $town ? $town : $name,
			'timezone' => $text( 'timezone' ),
			'url'      => esc_url_raw( $text( 'url' ) ),
		);
	}
}
