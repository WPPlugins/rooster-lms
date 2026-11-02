<?php

namespace RoosterLMS\Orgs\Wizard;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\Levels;
use RoosterLMS\Orgs\Templates;

defined( 'ABSPATH' ) || exit;

final class StructureFit {

	public const SAME = 'same';

	public const APPLIED = 'applied';

	public const KEPT = 'kept';

	public const SKIPPED = 'skipped';

	public static function plan( int $org_id, string $key, Actor $actor ): array {
		$org = Services::org_repo()->get( $org_id );
		if ( null === $org ) {
			return self::outcome( self::SKIPPED );
		}
		if ( $org->settings->template === $key || self::has_v1_levels( $org->settings, $key ) ) {
			return self::outcome( self::SAME );
		}
		$units = array_values( array_filter( Services::org_unit_repo()->for_org( $org_id ), static fn( $u ): bool => $u->depth > 0 ) );
		if ( array() === $units ) {
			return self::outcome( self::APPLIED );
		}
		$graph = self::graph( $key );
		if ( null === $graph ) {
			return self::outcome( self::SKIPPED );
		}
		if ( ! $graph['v2'] && ! $org->settings->type_mode() ) {
			$levels = count( (array) ( Templates::get( $key )['levels'] ?? array() ) ) - 1;
			$deep   = max( array_map( static fn( $u ): int => $u->depth, $units ) );
			return self::outcome( $deep <= $levels ? self::APPLIED : self::SKIPPED );
		}
		try {
			$preview = Templates::preview( $org_id, $key, $actor );
		} catch ( DomainError $e ) {
			unset( $e );
			return self::outcome( self::SKIPPED );
		}
		$proposal = (array) $preview['proposal'];
		$types    = $graph['types'];
		$keys     = array();
		$kept     = 0;
		usort( $units, static fn( $a, $b ): int => array( $a->depth, $a->id ) <=> array( $b->depth, $b->id ) );
		foreach ( $units as $unit ) {
			if ( $org->settings->type_mode() ) {
				$old      = $org->settings->type( (int) $unit->type_id )?->key ?? '';
				$proposed = (string) ( $proposal['types'][ $old ] ?? '' );
			} else {
				$proposed = (string) ( $proposal['levels'][ 'level_' . $unit->depth ] ?? '' );
			}
			$parent  = $keys[ $unit->parent_id ] ?? null;
			$allowed = null === $parent
				? array_keys( array_filter( $types, static fn( array $t ): bool => $t['top'] ) )
				: (array) ( $types[ $parent ]['children'] ?? array() );
			if ( $unit->depth > 1 && null === $parent ) {
				return self::outcome( self::SKIPPED );
			}
			if ( '' !== $proposed && in_array( $proposed, $allowed, true ) ) {
				$keys[ $unit->id ] = $proposed;
				continue;
			}
			if ( array() === $allowed ) {
				return self::outcome( self::SKIPPED );
			}
			$keys[ $unit->id ] = (string) $allowed[0];
			++$kept;
		}
		$map          = $proposal;
		$map['units'] = array_map( 'strval', $keys );
		try {
			$check = Templates::preview( $org_id, $key, $actor, $map );
		} catch ( DomainError $e ) {
			unset( $e );
			return self::outcome( self::SKIPPED );
		}
		if ( array() !== (array) $check['violations'] ) {
			return self::outcome( self::SKIPPED );
		}
		return array(
			'status' => $kept > 0 ? self::KEPT : self::APPLIED,
			'units'  => $kept,
			'map'    => $map,
		);
	}

	public static function apply( int $org_id, string $key, Actor $actor ): array {
		$plan = self::plan( $org_id, $key, $actor );
		if ( self::SAME === $plan['status'] || self::SKIPPED === $plan['status'] ) {
			return $plan;
		}
		try {
			Templates::apply( $org_id, $key, $actor, $plan['map'] );
		} catch ( DomainError $e ) {
			unset( $e );
			return self::outcome( self::SKIPPED );
		}
		Services::org_repo()->forget( $org_id );
		Levels::forget();
		return $plan;
	}

	public static function graph( string $key ): ?array {
		$body   = Templates::v2()[ $key ] ?? null;
		$filter = Templates::get( $key );
		if ( is_array( $filter ) && ( 2 === (int) ( $filter['version'] ?? 0 ) || ( isset( $filter['types'] ) && ! isset( $filter['levels'] ) ) ) ) {
			$body = $filter;
		}
		if ( is_array( $body ) ) {
			$types = array();
			foreach ( (array) ( $body['types'] ?? array() ) as $type ) {
				if ( is_array( $type ) && is_string( $type['key'] ?? null ) ) {
					$types[ $type['key'] ] = array(
						'top'      => ! empty( $type['top'] ),
						'children' => array_values( array_map( 'strval', (array) ( $type['children'] ?? array() ) ) ),
					);
				}
			}
			return array(
				'v2'    => true,
				'types' => $types,
			);
		}
		if ( ! is_array( $filter ) ) {
			return null;
		}
		$levels = array_values( array_filter( (array) ( $filter['levels'] ?? array() ), static fn( $l ): bool => is_array( $l ) && (int) ( $l['depth'] ?? 0 ) >= 1 ) );
		$types  = array();
		$count  = count( $levels );
		foreach ( $levels as $i => $level ) {
			$depth                       = (int) $level['depth'];
			$types[ 'level_' . $depth ] = array(
				'top'      => 0 === $i,
				'children' => $i + 1 < $count ? array( 'level_' . ( $depth + 1 ) ) : array(),
			);
		}
		return array(
			'v2'    => false,
			'types' => $types,
		);
	}

	private static function has_v1_levels( \RoosterLMS\Orgs\OrgSettings $settings, string $key ): bool {
		$entry = Levels::v1_templates()[ $key ] ?? null;
		if ( null === $entry || $settings->type_mode() || isset( Templates::v2()[ $key ] ) ) {
			return false;
		}
		if ( ! empty( $entry['defaults'] ) ) {
			return $settings->default_levels();
		}
		$levels = $settings->levels();
		if ( $settings->default_levels() || count( $levels ) !== count( (array) $entry['levels'] ) ) {
			return false;
		}
		foreach ( (array) $entry['levels'] as $level ) {
			$depth = (int) ( $level['depth'] ?? 0 );
			if ( $depth > 0 && ( $levels[ $depth ]->label_singular ?? '' ) !== (string) ( $level['singular'] ?? '' ) ) {
				return false;
			}
		}
		return true;
	}

	private static function outcome( string $status ): array {
		return array(
			'status' => $status,
			'units'  => 0,
			'map'    => null,
		);
	}
}
