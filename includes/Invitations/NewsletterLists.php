<?php

namespace RoosterLMS\Invitations;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;

defined( 'ABSPATH' ) || exit;

final class NewsletterLists {

	public const CONFIRMED = 'C';

	public static function available(): bool {
		return class_exists( '\Newsletter' ) && method_exists( '\Newsletter', 'instance' ) && defined( 'NEWSLETTER_USERS_TABLE' ) && defined( 'NEWSLETTER_LIST_MAX' );
	}

	public static function lists(): array {
		if ( ! self::available() ) {
			return array();
		}
		$plugin = \Newsletter::instance();
		$lists  = is_object( $plugin ) && method_exists( $plugin, 'get_lists' ) ? $plugin->get_lists() : array();
		$out    = array();
		foreach ( is_array( $lists ) ? $lists : array() as $list ) {
			$id = is_object( $list ) && isset( $list->id ) ? (int) $list->id : 0;
			if ( $id >= 1 && $id <= (int) NEWSLETTER_LIST_MAX ) {
				$name       = isset( $list->name ) ? trim( wp_strip_all_tags( (string) $list->name ) ) : '';
				$out[ $id ] = '' !== $name ? $name : sprintf(
					/* translators: %d: list number. */
					__( 'List %d', 'rooster-lms' ),
					$id
				);
			}
		}
		ksort( $out );
		return $out;
	}

	public static function table(): string {
		return self::available() ? (string) NEWSLETTER_USERS_TABLE : '';
	}

	public static function column( int $list_id ): string {
		return isset( self::lists()[ $list_id ] ) ? 'list_' . $list_id : '';
	}

	public static function where( int $list_id ): SqlPart {
		global $wpdb;
		return SqlPart::of( 'n.status = %s AND n.%i = 1', self::CONFIRMED, self::column( $list_id ) );
	}

	public static function count( int $list_id ): array {
		if ( '' === self::column( $list_id ) ) {
			return array(
				'members' => 0,
				'invalid' => 0,
			);
		}
		global $wpdb;
		$row = Db::row( SqlPart::of( 'SELECT /* outside-tx */ COUNT(*) AS members, SUM( n.email NOT LIKE %s ) AS invalid FROM %i n WHERE ', '%_@_%._%', self::table() )->add( self::where( $list_id ) ) );
		return array(
			'members' => (int) ( $row['members'] ?? 0 ),
			'invalid' => (int) ( $row['invalid'] ?? 0 ),
		);
	}
}
