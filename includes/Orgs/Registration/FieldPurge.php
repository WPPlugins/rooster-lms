<?php

namespace RoosterLMS\Orgs\Registration;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Jobs\CallbackHandler;
use RoosterLMS\Jobs\Run;

defined( 'ABSPATH' ) || exit;

final class FieldPurge {

	public const RUN_KIND = 'regf_purge';

	public static function queue( int $org_id, array $field_ids ): void {
		$run = Services::runs()->create(
			self::RUN_KIND,
			array(
				'org'    => $org_id,
				'fields' => array_values( array_map( 'intval', $field_ids ) ),
			),
			Actor::system()
		);
		Services::runs()->enqueue( $run->id );
	}

	public static function handler(): CallbackHandler {
		return new CallbackHandler(
			self::RUN_KIND,
			static function ( Run $run, array $cursor, float $deadline ): ?array {
				unset( $deadline );
				$org_id = (int) ( $run->options['org'] ?? 0 );
				$fields = array_values( array_map( 'intval', (array) ( $run->options['fields'] ?? array() ) ) );
				$i      = max( 0, (int) ( $cursor['i'] ?? 0 ) );
				if ( $org_id <= 0 || $i >= count( $fields ) ) {
					return null;
				}
				Services::org_repo()->forget( $org_id );
				$org  = Services::org_repo()->get( $org_id );
				$rows = 0;
				if ( null !== $org && null === FieldSet::for_settings( $org->settings )->field( $fields[ $i ] ) ) {
					$rows = FieldValues::purge_field( $org_id, $fields[ $i ] );
				}
				Services::runs()->add_totals( $run->id, array( 'rows' => $rows ) );
				return $i + 1 >= count( $fields ) ? null : array( 'i' => $i + 1 );
			}
		);
	}
}
