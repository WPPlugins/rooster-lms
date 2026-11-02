<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Domain\Actor;
use RoosterLMS\I18n\Names;

defined( 'ABSPATH' ) || exit;

final class TemplateMapping {

	public static function choices( string $key, string $lang ): array {
		$body = self::body( $key );
		if ( null === $body ) {
			return array();
		}
		$out = array();
		if ( self::is_v2( $body ) ) {
			foreach ( (array) ( $body['types'] ?? array() ) as $type ) {
				if ( is_array( $type ) && is_string( $type['key'] ?? null ) && '' !== $type['key'] ) {
					$out[ $type['key'] ] = Templates::text( $type['singular'] ?? null, $lang, $type['key'] );
				}
			}
			return $out;
		}
		$code   = Names::match( $lang );
		$plugin = null;
		foreach ( (array) ( $body['levels'] ?? array() ) as $row ) {
			$depth = is_array( $row ) ? (int) ( $row['depth'] ?? 0 ) : 0;
			if ( $depth < 1 ) {
				continue;
			}
			if ( ! empty( $row['default_labels'] ) ) {
				$plugin                 ??= Levels::default_labels_in( $lang );
				$out[ 'level_' . $depth ] = (string) ( $plugin[ $depth ][0] ?? $row['singular'] ?? '' );
			} else {
				$out[ 'level_' . $depth ] = (string) ( $row['i18n'][ $code ]['singular'] ?? $row['singular'] ?? '' );
			}
		}
		return $out;
	}

	private static function body( string $key ): ?array {
		$body = Templates::get( $key );
		if ( null === $body || ! self::is_v2( $body ) ) {
			$listed = Templates::v2()[ $key ] ?? null;
			$body   = is_array( $listed ) && self::is_v2( $listed ) ? $listed : $body;
		}
		return $body;
	}

	public static function summary( string $key, string $lang ): array {
		$all  = self::choices( $key, $lang );
		$body = self::body( $key );
		if ( null === $body || ! self::is_v2( $body ) ) {
			return $all;
		}
		$held     = array();
		$flagged  = array();
		$branches = false;
		foreach ( (array) ( $body['types'] ?? array() ) as $type ) {
			if ( ! is_array( $type ) ) {
				continue;
			}
			$children = array_values( array_filter( (array) ( $type['children'] ?? array() ), 'is_string' ) );
			$branches = $branches || count( $children ) > 1;
			foreach ( $children as $child ) {
				$held[ $child ] = true;
			}
			if ( ! empty( $type['top'] ) && is_string( $type['key'] ?? null ) ) {
				$flagged[ $type['key'] ] = true;
			}
		}
		$tops = array_filter( $all, static fn( string $type_key ): bool => isset( $flagged[ $type_key ] ) || ! isset( $held[ $type_key ] ), ARRAY_FILTER_USE_KEY );
		return $branches || count( $tops ) > 1 ? $tops : $all;
	}

	public static function steps( string $key, array $entry, string $lang ): string {
		$levels = (array) ( $entry['levels'] ?? array() );
		if ( 2 === (int) ( $entry['version'] ?? 1 ) && array() === $levels ) {
			return implode( ', ', self::summary( $key, $lang ) );
		}
		$code   = Names::match( $lang );
		$plugin = null;
		$steps  = array();
		foreach ( $levels as $row ) {
			$depth = (int) ( $row['depth'] ?? 0 );
			if ( ! empty( $row['default_labels'] ) ) {
				$plugin ??= Levels::default_labels_in( $lang );
				$steps[] = (string) ( $plugin[ $depth ][0] ?? $row['singular'] );
			} else {
				$steps[] = (string) ( $row['i18n'][ $code ]['singular'] ?? $row['singular'] );
			}
		}
		return implode( ' › ', $steps );
	}

	public static function option_label( string $key, array $entry, string $lang ): string {
		$label = (string) ( $entry['label'] ?? $key );
		if ( 2 !== (int) ( $entry['version'] ?? 1 ) ) {
			return $label;
		}
		$steps = self::steps( $key, $entry, $lang );
		/* translators: 1: a structure template's name, e.g. "Fraternal organisation"; 2: its types, e.g. "Craft, Royal Arch, Scottish Rite". */
		return '' === $steps ? $label : sprintf( _x( '%1$s (%2$s)', 'a structure template and its types', 'rooster-lms' ), $label, $steps );
	}

	public static function needs_map( Org $org, int $version, bool $has_units ): bool {
		return $has_units && ( $org->settings->type_mode() || 2 === $version );
	}

	public static function step( Org $org, string $key, Actor $actor, string $lang, ?array $map = null ): array {
		$preview  = Templates::preview( $org->id, $key, $actor, $map );
		$types    = $org->settings->type_mode();
		$side     = $types ? 'types' : 'levels';
		$proposal = (array) ( $preview['proposal'] ?? array() );
		$units    = UnitLabels::units( $org->id );
		$used     = array();
		foreach ( $units as $unit ) {
			$used[ UnitLabels::type_of( $org, $unit ) ] = true;
		}
		ksort( $used );
		$rows = array();
		foreach ( array_keys( $used ) as $id ) {
			$old    = $types ? (string) ( $org->settings->type( $id )?->key ?? '' ) : 'level_' . $id;
			$rows[] = array(
				'key'    => $old,
				'label'  => UnitLabels::label( $org, $id, false, $lang ),
				'chosen' => (string) ( $proposal[ $side ][ $old ] ?? '' ),
			);
		}
		$names = UnitLabels::names( $units, $lang );
		$out   = array();
		foreach ( (array) ( $preview['violations'] ?? array() ) as $violation ) {
			$id = (int) ( $violation['unit_id'] ?? 0 );
			if ( $id <= 0 || isset( $out[ $id ] ) ) {
				continue;
			}
			$out[ $id ] = array(
				'id'     => $id,
				'name'   => (string) ( $names[ $id ] ?? '' ),
				'reason' => (string) ( $violation['reason'] ?? '' ),
				'chosen' => (string) ( $proposal['units'][ $id ] ?? '' ),
			);
		}
		return array(
			'template' => $key,
			'side'     => $side,
			'rows'     => $rows,
			'units'    => array_values( $out ),
			'choices'  => self::choices( $key, $lang ),
			'counts'   => array_map( 'intval', (array) ( $preview['counts'] ?? array() ) ),
		);
	}

	public static function clean( $raw, bool $types ): array {
		$raw  = is_array( $raw ) ? $raw : array();
		$side = $types ? 'types' : 'levels';
		$out  = array();
		foreach ( is_array( $raw[ $side ] ?? null ) ? $raw[ $side ] : array() as $old => $new ) {
			$old = sanitize_key( (string) $old );
			$new = is_scalar( $new ) ? sanitize_key( (string) $new ) : '';
			if ( '' !== $old && '' !== $new ) {
				$out[ $side ][ $old ] = $new;
			}
		}
		foreach ( is_array( $raw['units'] ?? null ) ? $raw['units'] : array() as $id => $new ) {
			$new = is_scalar( $new ) ? sanitize_key( (string) $new ) : '';
			if ( (int) $id > 0 && '' !== $new ) {
				$out['units'][ (int) $id ] = $new;
			}
		}
		return $out;
	}

	public static function refused_units( array $data ): array {
		$ids = array();
		foreach ( (array) ( $data['violations'] ?? array() ) as $violation ) {
			$id = is_array( $violation ) ? (int) ( $violation['unit_id'] ?? 0 ) : 0;
			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}
		ksort( $ids );
		return array_values( $ids );
	}

	private static function is_v2( array $body ): bool {
		return 2 === (int) ( $body['version'] ?? 0 ) || ( isset( $body['types'] ) && ! isset( $body['levels'] ) );
	}
}
