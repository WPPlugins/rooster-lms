<?php

namespace RoosterLMS\Live\Calendar;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\UI\Theme;
use RoosterLMS\UI\Tokens;

defined( 'ABSPATH' ) || exit;

final class CalendarColours {

	public const PROVIDER = array(
		'link'      => '#1e63ce',
		'zoom'      => '#2d8cff',
		'eroom'     => '#6941c6',
		'in_person' => '#b54708',
		'stream'    => '#b42318',
		'meet'      => '#00897b',
		'teams'     => '#5b5fc7',
	);

	public const DELIVERY = array(
		'online'    => '#1e63ce',
		'in_person' => '#b54708',
		'hybrid'    => '#067647',
	);

	public const CANCELLED = '#71717a';

	public const BRAND = '#1e63ce';

	public static function palette(): array {
		$provider = self::PROVIDER;
		$brand    = self::BRAND;
		$accent   = Theme::designs() ? Tokens::theme_primary() : '';
		if ( '' !== $accent ) {
			$provider['link'] = $accent;
			$brand            = $accent;
		}
		$palette = apply_filters(
			'rooster_lms_calendar_palette',
			array(
				'provider'  => $provider,
				'delivery'  => self::DELIVERY,
				'brand'     => $brand,
				'cancelled' => self::CANCELLED,
			)
		);
		$clean   = static function ( $value, string $fallback ): string {
			$hex = is_string( $value ) ? (string) sanitize_hex_color( $value ) : '';
			return '' !== $hex ? $hex : $fallback;
		};
		$out     = array(
			'provider'  => array(),
			'delivery'  => array(),
			'brand'     => $clean( $palette['brand'] ?? '', self::BRAND ),
			'cancelled' => $clean( $palette['cancelled'] ?? '', self::CANCELLED ),
		);
		foreach ( self::PROVIDER as $slug => $hex ) {
			$out['provider'][ $slug ] = $clean( ( $palette['provider'] ?? array() )[ $slug ] ?? '', $hex );
		}
		foreach ( self::DELIVERY as $slug => $hex ) {
			$out['delivery'][ $slug ] = $clean( ( $palette['delivery'] ?? array() )[ $slug ] ?? '', $hex );
		}
		return $out;
	}

	public static function category_sql( string $session_alias = 's' ): SqlPart {
		global $wpdb;
		$alias = 1 === preg_match( '/^[a-z_]+$/', $session_alias ) ? $session_alias : 's';
		return SqlPart::of(
			"( SELECT CONCAT( cat.id, ':', cat.color ) FROM %i co JOIN %i cat ON cat.id = co.category_id AND cat.color <> '' AND cat.state = 1 WHERE co.object_type = %d AND co.object_id = %i.course_id ORDER BY cat.tree_rank, cat.id LIMIT 1 )",
			Db::table( 'category_objects' ),
			Db::table( 'categories' ),
			ObjectType::COURSE->value,
			$alias
		);
	}

	public static function category_of( $value ): ?array {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^(\d+):(#[0-9a-fA-F]{6})$/', $value, $m ) ) {
			return null;
		}
		return array(
			'id'     => (int) $m[1],
			'colour' => strtolower( $m[2] ),
		);
	}

	public static function luminance( string $hex ): float {
		$hex = ltrim( trim( $hex ), '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		if ( 1 !== preg_match( '/^[0-9a-fA-F]{6}$/', $hex ) ) {
			return 0.0;
		}
		$lin = array();
		foreach ( str_split( $hex, 2 ) as $part ) {
			$s     = hexdec( $part ) / 255;
			$lin[] = $s <= 0.04045 ? $s / 12.92 : ( ( $s + 0.055 ) / 1.055 ) ** 2.4;
		}
		return 0.2126 * $lin[0] + 0.7152 * $lin[1] + 0.0722 * $lin[2];
	}

	public static function contrast( string $a, string $b ): float {
		$la = self::luminance( $a );
		$lb = self::luminance( $b );
		return ( max( $la, $lb ) + 0.05 ) / ( min( $la, $lb ) + 0.05 );
	}

	public static function text_on( string $hex ): string {
		return self::contrast( $hex, '#000000' ) >= self::contrast( $hex, '#ffffff' ) ? '#000000' : '#ffffff';
	}
}
