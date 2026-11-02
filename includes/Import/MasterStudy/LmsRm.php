<?php

namespace RoosterLMS\Import\MasterStudy;

use RoosterLMS\Data\Db;

defined( 'ABSPATH' ) || exit;

final class LmsRm {

	public static function owner( int $hotel ): int {
		global $wpdb;
		if ( $hotel <= 0 ) {
			return 0;
		}
		$author = (int) Db::value( 'SELECT post_author FROM %i WHERE ID = %d', $wpdb->posts, $hotel );
		$pinned = Reader::int( Reader::post_meta( array( $hotel ), array( Schema::HOTEL_OWNER ) )[ $hotel ][ Schema::HOTEL_OWNER ] ?? 0 );
		$admins = Reader::administrators();
		$unused = 0;
		if ( $pinned > 0 && ( 1 === $pinned || $author === $pinned || in_array( $pinned, $admins, true ) ) && self::first_non_member( array( $pinned ), $hotel, $unused ) > 0 ) {
			return $pinned;
		}
		$last  = 0;
		$owner = self::first_non_member( array( $author, 1 ), $hotel, $last );
		if ( 0 === $owner ) {
			$owner = self::first_non_member( $admins, $hotel, $last );
		}
		return $owner > 0 ? $owner : $last;
	}

	public static function placeholder( int $hotel ): int {
		$owner = self::owner( $hotel );
		return $owner > 0 && self::company_of( array( $owner ) )[ $owner ] !== $hotel ? $owner : 0;
	}

	public static function purchased_courses( array $hotel_posts, array $post_types ): array {
		global $wpdb;
		$hotel_posts = Reader::ids( $hotel_posts );
		if ( array() === $hotel_posts ) {
			return array();
		}
		$rows         = Db::rows(

				'SELECT uc.course_id, uc.enterprise_id, uc.user_id FROM %i uc JOIN %i p ON p.ID = uc.course_id
				WHERE uc.enterprise_id IN (' . implode( ',', array_fill( 0, count( $hotel_posts ), '%d' ) ) . ") AND p.post_status = 'publish'
				AND p.post_type IN (" . implode( ',', array_fill( 0, count( $post_types ), '%s' ) ) . ')
				ORDER BY uc.course_id, uc.user_course_id',
				array_merge( array( Schema::table( Schema::USER_COURSES ), $wpdb->posts ), $hotel_posts, $post_types )

		);
		$placeholders = array();
		foreach ( $hotel_posts as $hotel ) {
			$placeholders[ $hotel ] = self::placeholder( $hotel );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$course = (int) $row['course_id'];
			$owner  = ( $placeholders[ (int) $row['enterprise_id'] ] ?? -1 ) === (int) $row['user_id'];
			if ( ! isset( $out[ $course ] ) ) {
				$out[ $course ] = $owner ? 1 : 0;
			} elseif ( ! $owner ) {
				$out[ $course ] = 0;
			} elseif ( $out[ $course ] > 0 ) {
				++$out[ $course ];
			}
		}
		return $out;
	}

	public static function feature( string $option, bool $default_on = true ): bool {
		return '0' !== (string) get_option( $option, $default_on ? '1' : '0' );
	}

	public static function company_of( array $user_ids ): array {
		$meta = Reader::user_meta( $user_ids, array( Schema::USER_COMPANY ) );
		$out  = array();
		foreach ( Reader::ids( $user_ids ) as $user_id ) {
			$out[ $user_id ] = Reader::int( $meta[ $user_id ][ Schema::USER_COMPANY ] ?? 0 );
		}
		return $out;
	}

	private static function first_non_member( array $ids, int $hotel, int &$first_existing ): int {
		$ids      = array_values( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) );
		$existing = Reader::existing_users( $ids );
		$company  = self::company_of( array_keys( $existing ) );
		foreach ( $ids as $id ) {
			if ( ! isset( $existing[ $id ] ) ) {
				continue;
			}
			if ( ( $company[ $id ] ?? 0 ) !== $hotel ) {
				return $id;
			}
			if ( 0 === $first_existing ) {
				$first_existing = $id;
			}
		}
		return 0;
	}
}
