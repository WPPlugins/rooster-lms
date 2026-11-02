<?php

namespace RoosterLMS\Orgs\Builder;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Orgs\Org;

defined( 'ABSPATH' ) || exit;

final class Impact {

	public const KINDS = array( 'unit.archive', 'unit.move', 'unit.type', 'type.update', 'type.remove', 'unit.delete', 'template.apply' );

	public static function of( Org $org, Actor $actor, array $op ): array {
		$name = is_string( $op['op'] ?? null ) ? $op['op'] : '';
		if ( ! in_array( $name, self::KINDS, true ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'op' ) );
		}
		return ImpactOf::run( $org, $actor, $op );
	}

	public static function addons( Org $org, array $op, array $unit_ids ): array {
		if ( ! has_filter( 'rooster_lms_unit_impact' ) ) {
			return array();
		}
		$lines = apply_filters( 'rooster_lms_unit_impact', array(), $org, $op, $unit_ids );
		$out   = array();
		foreach ( is_array( $lines ) ? $lines : array() as $line ) {
			if ( ! is_array( $line ) ) {
				continue;
			}
			$key   = sanitize_key( (string) ( $line['key'] ?? '' ) );
			$label = sanitize_text_field( is_scalar( $line['label'] ?? null ) ? (string) $line['label'] : '' );
			$count = is_numeric( $line['count'] ?? null ) ? (int) $line['count'] : 0;
			if ( '' === $key || '' === $label || $count <= 0 ) {
				continue;
			}
			$out[] = array(
				'key'   => $key,
				'label' => $label,
				'count' => $count,
			);
			if ( count( $out ) >= 10 ) {
				break;
			}
		}
		return $out;
	}
}
