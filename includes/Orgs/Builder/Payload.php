<?php

namespace RoosterLMS\Orgs\Builder;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Providers;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\OrgUnit;
use RoosterLMS\Orgs\OrgUnitService;
use RoosterLMS\Orgs\UnitType;
use RoosterLMS\UI\Looks;

defined( 'ABSPATH' ) || exit;

final class Payload {

	public const API = 1;

	public const LIMITS = array(
		'max_types'   => UnitType::MAX_TYPES,
		'max_paste'   => 100,
		'max_ops'     => Ops::MAX_OPS,
		'max_cascade' => 100,
	);

	public const UNIT_CAN = array( 'add', 'rename', 'move_out', 'type', 'pool', 'archive', 'restore', 'delete', 'roles', 'look' );

	public const ORG_CAN = array( 'types', 'words', 'presets', 'template', 'look', 'managers' );

	public static function build( Org $org, Actor $actor, array $opts = array() ): array {
		$out = Tree::payload( $org, $actor, $opts );
		return ! empty( $out['unchanged'] ) ? $out : self::filter( $out, $org, $actor );
	}

	public static function filter( array $payload, Org $org, Actor $actor ): array {
		if ( ! has_filter( 'rooster_lms_builder_payload' ) ) {
			return $payload;
		}
		$filtered = apply_filters( 'rooster_lms_builder_payload', $payload, $org, $actor );
		if ( ! is_array( $filtered ) ) {
			return $payload;
		}
		$org_addons = self::addons( $filtered['org']['addons'] ?? null );
		if ( array() !== $org_addons ) {
			$payload['org']['addons'] = $org_addons;
		}
		$by_id = array();
		foreach ( is_array( $filtered['units'] ?? null ) ? $filtered['units'] : array() as $unit ) {
			if ( is_array( $unit ) && isset( $unit['id'], $unit['addons'] ) ) {
				$by_id[ (int) $unit['id'] ] = self::addons( $unit['addons'] );
			}
		}
		foreach ( $payload['units'] as $i => $unit ) {
			if ( ! empty( $by_id[ (int) $unit['id'] ] ) && empty( $unit['context'] ) ) {
				$payload['units'][ $i ]['addons'] = $by_id[ (int) $unit['id'] ];
			}
		}
		return $payload;
	}

	public static function addons( $raw ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$key   = sanitize_key( (string) ( $entry['key'] ?? '' ) );
			$label = sanitize_text_field( is_scalar( $entry['label'] ?? null ) ? (string) $entry['label'] : '' );
			if ( '' === $key || '' === $label ) {
				continue;
			}
			$clean = array(
				'key'   => $key,
				'label' => $label,
			);
			if ( isset( $entry['count'] ) && is_numeric( $entry['count'] ) ) {
				$clean['count'] = max( 0, (int) $entry['count'] );
			}
			$url = is_string( $entry['url'] ?? null ) ? esc_url_raw( $entry['url'] ) : '';
			if ( '' !== $url && ( str_starts_with( $url, home_url( '/' ) ) || str_starts_with( $url, admin_url() ) ) ) {
				$clean['url'] = $url;
			}
			$out[] = $clean;
			if ( count( $out ) >= 10 ) {
				break;
			}
		}
		return $out;
	}

	private static function unit_shape( OrgUnit $unit ): array {
		return array(
			'id'              => $unit->id,
			'parent_id'       => $unit->parent_id,
			'depth'           => $unit->depth,
			'position'        => $unit->position,
			'state'           => $unit->state,
			'name'            => $unit->name,
			'address'         => $unit->address,
			'type_id'         => $unit->type_id,
			'seat_limit'      => $unit->seat_limit,
			'members'         => 0,
			'members_subtree' => 0,
			'managers'        => array(),
			'can'             => array_fill_keys( self::UNIT_CAN, false ),
		);
	}
}
